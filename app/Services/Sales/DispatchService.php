<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\ProductInventoryService;
use App\Services\Sales\Shipping\ShippingAdapters;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Dispatch, shipments, tracking and delivery.
 *
 * A dispatch ships packed packages of one order from one warehouse. Confirming it runs the configured approvals
 * (stock dispatch exception → manual dispatch → shipping charges; inactive workflows approve at once) and then
 * POSTS it in one transaction:
 *   1. the dispatch is claimed with a unique posting key (a second click or retry fails cleanly — idempotent);
 *   2. order, packages and quantities are checked again under a lock on the order;
 *   3. a Phase 7 outward "sales dispatch" document is recorded and posted through EntryService — the only place
 *      stock balances change: batch / serial / location rules, the stock ledger, and fulfilment of exactly the
 *      dispatched quantity of the order's reservation (the rest stays reserved);
 *   4. the order items' fulfilled (dispatched) quantities, packages, allocations, order status and stage update.
 * Any failure rolls the whole posting back. Delivered is set only by an authorised delivery confirmation (or, in
 * the future, real courier events through an adapter) — never automatically.
 */
final class DispatchService
{
    public const MODULE = 'sales_dispatch';
    public const SUBJECT = 'sales_dispatch';
    public const STATUSES = ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'approved' => 'Approved — not dispatched', 'dispatched' => 'Dispatched', 'delivered' => 'Delivered',
        'failed' => 'Delivery failed', 'cancelled' => 'Cancelled'];
    public const MODES = ['surface' => 'Surface', 'air' => 'Air', 'express' => 'Express', 'hand_delivery' => 'Hand delivery (own staff)', 'customer_pickup' => 'Customer pickup', 'other' => 'Other'];
    public const TRACKING = ['label_created' => 'Label created', 'ready_for_pickup' => 'Ready for pickup', 'picked_up' => 'Picked up', 'in_transit' => 'In transit', 'out_for_delivery' => 'Out for delivery',
        'delivered' => 'Delivered', 'delivery_failed' => 'Delivery attempt failed', 'rto_initiated' => 'RTO initiated', 'returned_to_origin' => 'Returned to origin', 'lost' => 'Lost', 'cancelled' => 'Cancelled'];
    /** Statuses a person may record as tracking events (delivery is confirmed separately). */
    public const MANUAL_TRACKING = ['label_created', 'ready_for_pickup', 'picked_up', 'in_transit', 'out_for_delivery', 'delivery_failed', 'rto_initiated', 'returned_to_origin', 'lost'];
    public const FAILED = ['delivery_failed', 'rto_initiated', 'returned_to_origin', 'lost'];
    public const PROVIDER_TYPES = ['courier' => 'Courier', 'aggregator' => 'Shipping aggregator', 'logistics' => 'Logistics / transporter', 'postal' => 'Postal service', 'own_fleet' => 'Own fleet', 'other' => 'Other'];
    private const STAGES = ['exception' => 'sales_dispatch_exception', 'approval' => 'sales_dispatch_approval', 'shipping' => 'sales_shipping_adjustment'];

    public static ?string $lastFailure = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** Registered once per process, even when the approval engine is rebuilt. */
    private static bool $listening = false;

    public static function registerApprovalListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        ApprovalEngine::onDecision(self::SUBJECT, static function (array $request, string $status): void {
            (new self(App::db()))->applyDecision($request, $status);
        });
    }

    // ================================================================ reading

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT d.*, o.order_number, o.status AS order_status, o.customer_id, o.currency, w.code AS warehouse_code, w.name AS warehouse_name, sp.name AS provider_name,
                sp.code AS provider_code, sp.adapter, i.invoice_number, i.status AS invoice_status, s.id AS shipment_id, s.tracking_status, s.tracking_url, s.last_event_at,
                cu.name AS created_by_name, pu.name AS posted_by_name, du.name AS delivered_by_name, e.entry_no
            FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN sales_shipping_providers sp ON sp.id = d.provider_id
            LEFT JOIN sales_invoices i ON i.id = d.invoice_id LEFT JOIN sales_shipments s ON s.dispatch_id = d.id LEFT JOIN users cu ON cu.id = d.created_by LEFT JOIN users pu ON pu.id = d.posted_by
            LEFT JOIN users du ON du.id = d.delivered_confirmed_by LEFT JOIN inventory_entries e ON e.id = d.inventory_entry_id WHERE d.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $d = $this->find($id) ?? throw new HttpException(404, 'Dispatch not found.');
        FulfillmentService::assertWarehouse($user, (int) $d['warehouse_id'], self::MODULE);
        return $d;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $dispatchId): array
    {
        return $this->db->select('SELECT di.*, oi.line_no, oi.product_name, oi.sku, oi.unit, oi.unit_price, b.batch_no, l.code AS location_code, p.package_ref, p.package_no
            FROM sales_dispatch_items di JOIN sales_order_items oi ON oi.id = di.order_item_id JOIN sales_packing_records p ON p.id = di.package_id
            LEFT JOIN inventory_batches b ON b.id = di.batch_id LEFT JOIN warehouse_locations l ON l.id = di.location_id WHERE di.dispatch_id = ? ORDER BY p.package_no, oi.line_no', [$dispatchId]);
    }

    /** @return list<array<string, mixed>> */
    public function packagesOf(int $dispatchId): array
    {
        return $this->db->select('SELECT p.* FROM sales_dispatch_packages dp JOIN sales_packing_records p ON p.id = dp.package_id WHERE dp.dispatch_id = ? ORDER BY p.package_no', [$dispatchId]);
    }

    /** @return list<array<string, mixed>> */
    public function tracking(int $shipmentId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_shipment_tracking_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.shipment_id = ? ORDER BY h.event_at DESC, h.id DESC', [$shipmentId]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = FulfillmentService::scopeSql($user, 'd.warehouse_id', self::MODULE);
        foreach (['status' => 'd.status', 'warehouse' => 'd.warehouse_id', 'provider' => 'd.provider_id', 'order' => 'd.order_id', 'tracking' => 's.tracking_status'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (($f[$k] ?? '') !== '' && BusinessDate::isValid((string) $f[$k])) {
                $w .= " AND d.dispatch_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        if (($f['q'] ?? '') !== '') {
            $like = '%' . trim((string) $f['q']) . '%';
            $w .= ' AND (d.dispatch_no LIKE ? OR d.awb_number LIKE ? OR d.tracking_number LIKE ? OR o.order_number LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }
        if (!empty($f['awaiting_delivery'])) {
            $w .= " AND d.status IN ('dispatched', 'failed')";
        }
        return $this->db->select("SELECT d.*, o.order_number, w.code AS warehouse_code, sp.name AS provider_name, s.tracking_status, s.last_event_at,
                (SELECT COALESCE(SUM(quantity), 0) FROM sales_dispatch_items x WHERE x.dispatch_id = d.id) AS quantity,
                (SELECT COUNT(*) FROM sales_dispatch_packages x WHERE x.dispatch_id = d.id) AS package_count
            FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN sales_shipping_providers sp ON sp.id = d.provider_id
            LEFT JOIN sales_shipments s ON s.dispatch_id = d.id WHERE {$w} ORDER BY d.id DESC LIMIT " . (int) $limit, $p);
    }

    /** Packed packages of an order not on any active dispatch. @return list<array<string, mixed>> */
    public function dispatchablePackages(int $orderId, ?int $warehouseId = null): array
    {
        return $this->db->select("SELECT p.*, w.code AS warehouse_code, (SELECT COALESCE(SUM(quantity), 0) FROM sales_packing_items k WHERE k.package_id = p.id) AS quantity
            FROM sales_packing_records p JOIN warehouses w ON w.id = p.warehouse_id WHERE p.order_id = ? AND p.status = 'packed'" . ($warehouseId !== null ? ' AND p.warehouse_id = ?' : '') . "
            AND NOT EXISTS (SELECT 1 FROM sales_dispatch_packages dp WHERE dp.package_id = p.id AND dp.active_key IS NOT NULL) ORDER BY p.package_no",
            $warehouseId !== null ? [$orderId, $warehouseId] : [$orderId]);
    }

    // ================================================================ creating

    /**
     * Create a draft dispatch. $data: package_ids[], provider_id, shipping_mode, tracking_number, awb_number,
     * dispatch_date, expected_delivery_date, shipping_charges, invoice_id, notes.
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function create(array $order, array $data, array $user): int
    {
        if (!in_array($order['status'], FulfillmentService::FULFILLABLE, true)) {
            throw new DomainRuleException('Only confirmed orders that are not on hold can be dispatched.');
        }
        $ids = array_values(array_unique(array_map('intval', (array) ($data['package_ids'] ?? []))));
        $avail = [];
        foreach ($this->dispatchablePackages((int) $order['id']) as $p) {
            $avail[(int) $p['id']] = $p;
        }
        $chosen = array_values(array_filter($ids, static fn ($id) => isset($avail[$id])));
        if ($chosen === [] || count($chosen) !== count($ids)) {
            throw ValidationException::withMessage('package_ids', 'Choose packed packages of this order that are not on another dispatch.');
        }
        $wh = (int) $avail[$chosen[0]]['warehouse_id'];
        foreach ($chosen as $id) {
            if ((int) $avail[$id]['warehouse_id'] !== $wh) {
                throw ValidationException::withMessage('package_ids', 'All packages of a dispatch must leave from the same warehouse.');
            }
        }
        FulfillmentService::assertWarehouse($user, $wh, self::MODULE);
        $v = $this->validateHeader($order, $data);
        $id = $this->db->transaction(function () use ($order, $chosen, $wh, $v, $user): int {
            $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$order['id']]);
            $id = $this->db->insert('sales_dispatches', $v + ['dispatch_no' => (new FulfillmentService($this->db))->nextRef('sales_dispatches', 'dispatch_no', 'DSP'), 'order_id' => $order['id'],
                'warehouse_id' => $wh, 'status' => 'draft', 'created_by' => $user['id'] ?? null, 'updated_by' => $user['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            $pis = new ProductInventoryService($this->db);
            foreach ($chosen as $pkg) {
                try {
                    $this->db->insert('sales_dispatch_packages', ['dispatch_id' => $id, 'package_id' => $pkg, 'active_key' => (string) $pkg]);
                } catch (\PDOException) {
                    throw new DomainRuleException('A package was put on another dispatch at the same time.');
                }
                foreach ($this->db->select('SELECT k.*, pi.product_id, pi.variant_id, pi.location_id, pi.batch_id, pi.tracks_inventory, a.reservation_item_id
                    FROM sales_packing_items k JOIN sales_picking_items pi ON pi.id = k.picking_item_id LEFT JOIN sales_order_warehouse_allocations a ON a.id = pi.allocation_id WHERE k.package_id = ?', [$pkg]) as $k) {
                    $cfg = $pis->config((int) $k['product_id']);
                    $this->db->insert('sales_dispatch_items', ['dispatch_id' => $id, 'order_item_id' => $k['order_item_id'], 'package_id' => $pkg, 'picking_item_id' => $k['picking_item_id'],
                        'product_id' => $k['product_id'], 'variant_id' => $cfg['track_level'] === 'variant' ? $k['variant_id'] : null, 'location_id' => $k['location_id'], 'batch_id' => $k['batch_id'],
                        'serial_numbers' => $k['serial_numbers'], 'quantity' => $k['quantity'], 'tracks_inventory' => (int) $k['tracks_inventory'], 'reservation_item_id' => $k['reservation_item_id']]);
                }
            }
            $prov = $v['provider_id'] !== null ? $this->db->first('SELECT * FROM sales_shipping_providers WHERE id = ?', [$v['provider_id']]) : null;
            $sid = $this->db->insert('sales_shipments', ['dispatch_id' => $id, 'provider_id' => $v['provider_id'], 'awb_number' => $v['awb_number'], 'tracking_number' => $v['tracking_number'],
                'tracking_url' => self::trackingUrl($prov, $v['awb_number'] ?? $v['tracking_number']), 'tracking_status' => $v['awb_number'] !== null ? 'label_created' : 'ready_for_pickup', 'source' => 'manual',
                'expected_delivery_date' => $v['expected_delivery_date'], 'last_event_at' => now(), 'created_by' => $user['id'] ?? null, 'updated_by' => $user['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            $this->event($sid, $v['awb_number'] !== null ? 'label_created' : 'ready_for_pickup', now(), null, 'Dispatch created', 'system', $user);
            return $id;
        });
        $d = $this->find($id);
        $f = new FulfillmentService($this->db);
        $f->history((int) $order['id'], 'dispatch', $id, 'created', 'Dispatch ' . $d['dispatch_no'] . ' created with ' . count($chosen) . ' package(s)' . ($d['provider_name'] ? ' via ' . $d['provider_name'] : '') . '.', $user);
        App::activity()->log('sales.dispatch_created', 'Created dispatch ' . $d['dispatch_no'] . ' for ' . $order['order_number'], 'sales_dispatch', $id, module: self::MODULE);
        $f->refresh((int) $order['id']);
        return $id;
    }

    /** Edit shipping details of a dispatch that is not posted yet. @param array<string, mixed> $dispatch @param array<string, mixed> $data @param array<string, mixed> $user */
    public function update(array $dispatch, array $data, array $user): void
    {
        if ($dispatch['status'] !== 'draft') {
            throw new DomainRuleException('Only draft dispatches can be edited.');
        }
        $order = (new SalesOrderService($this->db))->find((int) $dispatch['order_id']);
        $v = $this->validateHeader($order, $data);
        $this->db->update('sales_dispatches', $v + ['updated_by' => $user['id'] ?? null, 'updated_at' => now()], ['id' => $dispatch['id']]);
        $prov = $v['provider_id'] !== null ? $this->db->first('SELECT * FROM sales_shipping_providers WHERE id = ?', [$v['provider_id']]) : null;
        $this->db->update('sales_shipments', ['provider_id' => $v['provider_id'], 'awb_number' => $v['awb_number'], 'tracking_number' => $v['tracking_number'],
            'tracking_url' => self::trackingUrl($prov, $v['awb_number'] ?? $v['tracking_number']), 'expected_delivery_date' => $v['expected_delivery_date'], 'updated_at' => now()], ['dispatch_id' => $dispatch['id']]);
        (new FulfillmentService($this->db))->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], 'edited', 'Shipping details of ' . $dispatch['dispatch_no'] . ' edited.', $user);
    }

    // ================================================================ confirming and posting

    /**
     * Confirm a draft: run the approval stages, then post. Returns 'dispatched' or 'pending'.
     * @param array<string, mixed> $dispatch @param array<string, mixed> $user
     */
    public function confirm(array $dispatch, array $user): string
    {
        if ($dispatch['status'] === 'approved') {
            $this->post($dispatch, $user);
            return 'dispatched';
        }
        if ($dispatch['status'] !== 'draft') {
            throw new DomainRuleException('Only draft dispatches can be confirmed.');
        }
        $this->precheck($dispatch);
        self::$lastFailure = null;
        $this->nextStage($dispatch, null, $user);
        $after = $this->find((int) $dispatch['id']);
        if ($after['status'] === 'approved' && self::$lastFailure !== null) {
            throw new DomainRuleException(self::$lastFailure);
        }
        return $after['status'] === 'dispatched' ? 'dispatched' : 'pending';
    }

    /** Move to the next approval stage after $done, or post when none is left. @param array<string, mixed> $dispatch @param array<string, mixed> $user */
    private function nextStage(array $dispatch, ?string $done, array $user): void
    {
        $stages = [];
        if ($this->needsException($dispatch)) {
            $stages[] = 'exception';
        }
        $stages[] = 'approval';
        if (Money::fromDb($dispatch['shipping_charges']) > 0) {
            $stages[] = 'shipping';
        }
        $next = $done === null ? $stages[0] : ($stages[array_search($done, $stages, true) + 1] ?? null);
        if ($next === null) {
            $this->db->update('sales_dispatches', ['status' => 'approved', 'approval_stage' => null, 'approval_request_id' => null, 'updated_at' => now()], ['id' => $dispatch['id']]);
            try {
                $this->post($this->find((int) $dispatch['id']), $user);
            } catch (DomainRuleException | ValidationException $e) {
                self::$lastFailure = 'Approved, but not dispatched: ' . ($e instanceof ValidationException ? (array_values($e->errors)[0][0] ?? $e->getMessage()) : $e->getMessage());
                (new FulfillmentService($this->db))->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], 'posting_failed', mb_substr(self::$lastFailure, 0, 500), $user);
            }
            return;
        }
        $this->db->update('sales_dispatches', ['status' => 'pending_approval', 'approval_stage' => $next, 'reservation_override' => $next === 'exception' ? 0 : $dispatch['reservation_override'], 'updated_at' => now()], ['id' => $dispatch['id']]);
        $amount = $next === 'shipping' ? Money::toFloat(Money::fromDb($dispatch['shipping_charges'])) : Money::toFloat($this->goodsValue((int) $dispatch['id']));
        $title = ['exception' => 'Stock dispatch exception', 'approval' => 'Dispatch', 'shipping' => 'Shipping charges of'][$next] . ' ' . $dispatch['dispatch_no'] . ' (' . $dispatch['order_number'] . ')';
        try {
            $req = App::approvals()->submit(self::STAGES[$next], self::SUBJECT, (int) $dispatch['id'], $amount, $title, $user, self::MODULE . '.post_dispatch');
        } catch (\Throwable $e) {
            $this->db->update('sales_dispatches', ['status' => 'draft', 'approval_stage' => null], ['id' => $dispatch['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_dispatches', ['approval_request_id' => (int) $req['id']], ['id' => $dispatch['id']]);
            (new FulfillmentService($this->db))->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], $next . '_requested', $title . ' sent for approval.', $user);
        }
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $d = $this->find((int) $request['subject_id']);
        if ($d === null || $d['status'] !== 'pending_approval' || $d['approval_stage'] === null) {
            return;
        }
        $actor = $this->db->first('SELECT * FROM users WHERE id = ?', [(int) $request['requested_by']]) ?? ['id' => null];
        $stage = (string) $d['approval_stage'];
        if (self::workflowOf($this->db, $request) !== (self::STAGES[$stage] ?? null)) {
            return; // a decision on an earlier stage, already handled
        }
        if ($status !== 'approved') {
            $this->db->update('sales_dispatches', ['status' => 'draft', 'approval_stage' => null, 'approval_request_id' => null, 'reservation_override' => 0, 'updated_at' => now()], ['id' => $d['id']]);
            (new FulfillmentService($this->db))->history((int) $d['order_id'], 'dispatch', (int) $d['id'], $stage . '_' . $status, ucfirst($stage) . ' approval ' . $status . ' — the dispatch is a draft again.', $actor);
            return;
        }
        if ($stage === 'exception') {
            $this->db->update('sales_dispatches', ['reservation_override' => 1], ['id' => $d['id']]);
        }
        (new FulfillmentService($this->db))->history((int) $d['order_id'], 'dispatch', (int) $d['id'], $stage . '_approved', ucfirst($stage) . ' approved (request #' . $request['id'] . ').', $actor);
        $this->nextStage($this->find((int) $d['id']), $stage, $actor);
    }

    /**
     * Post the dispatch: deduct stock through the Phase 7 outward document and update the order. Atomic and idempotent.
     * @param array<string, mixed> $dispatch @param array<string, mixed> $actor
     */
    public function post(array $dispatch, array $actor): void
    {
        if (in_array($dispatch['status'], ['dispatched', 'delivered', 'failed'], true) || $dispatch['posting_key'] !== null) {
            throw new DomainRuleException('Dispatch ' . $dispatch['dispatch_no'] . ' has already been dispatched.');
        }
        if ($dispatch['status'] !== 'approved') {
            throw new DomainRuleException('Only approved dispatches can be posted.');
        }
        $date = (string) $dispatch['dispatch_date'] > BusinessDate::today() ? BusinessDate::today() : (string) $dispatch['dispatch_date'];
        $this->db->transaction(function () use ($dispatch, $actor, $date): void {
            $claimed = $this->db->execute("UPDATE sales_dispatches SET status = 'dispatched', posting_key = ?, posted_by = ?, posted_at = ?, dispatch_date = ?, updated_at = ?
                WHERE id = ? AND status = 'approved' AND posting_key IS NULL", ['dsp:' . $dispatch['id'], $actor['id'] ?? null, now(), $date, now(), $dispatch['id']]);
            if ($claimed !== 1) {
                throw new DomainRuleException('Dispatch ' . $dispatch['dispatch_no'] . ' has already been dispatched.');
            }
            $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$dispatch['order_id']]);
            $order = (new SalesOrderService($this->db))->find((int) $dispatch['order_id']);
            if (!in_array($order['status'], FulfillmentService::FULFILLABLE, true)) {
                throw new DomainRuleException('The order is ' . str_replace('_', ' ', (string) $order['status']) . ' — it cannot be dispatched now.');
            }
            if ((bool) App::settings()->get('sales_dispatch_requires_invoice', false)
                && ($dispatch['invoice_id'] === null || $this->db->scalar('SELECT status FROM sales_invoices WHERE id = ?', [$dispatch['invoice_id']]) !== 'posted')) {
                throw new DomainRuleException('A posted invoice must be linked before dispatch (Sales settings).');
            }
            foreach ($this->packagesOf((int) $dispatch['id']) as $p) {
                if ($p['status'] !== 'packed') {
                    throw new DomainRuleException('Package ' . $p['package_ref'] . ' is no longer packed.');
                }
            }
            $items = $this->items((int) $dispatch['id']);
            $byItem = [];
            foreach ($items as $it) {
                $byItem[(int) $it['order_item_id']] = ($byItem[(int) $it['order_item_id']] ?? 0) + Qty::fromDb($it['quantity']);
            }
            foreach ((new SalesOrderService($this->db))->items((int) $order['id']) as $oi) {
                if (isset($byItem[(int) $oi['id']]) && Qty::fromDb($oi['fulfilled_quantity']) + $byItem[(int) $oi['id']] > Qty::fromDb($oi['quantity'])) {
                    throw new DomainRuleException("Line {$oi['line_no']}: dispatching more than ordered.");
                }
            }
            // Stock: one Phase 7 outward document for the tracked lines.
            $stockLines = [];
            $map = [];
            $expired = false;
            foreach ($items as $it) {
                if (!(int) $it['tracks_inventory']) {
                    continue;
                }
                $pick = $this->db->first('SELECT exception FROM sales_picking_items WHERE id = ?', [$it['picking_item_id']]);
                $expired = $expired || ($pick['exception'] ?? '') === 'expired_approved';
                $reservation = $it['reservation_item_id'] !== null && $this->reservationOpen((int) $it['reservation_item_id']) ? (int) $it['reservation_item_id'] : null;
                if ($reservation === null && !(int) $dispatch['reservation_override']) {
                    throw new DomainRuleException("Line {$it['line_no']} ({$it['product_name']}): its stock reservation is no longer open — this needs the stock dispatch exception approval.");
                }
                $stockLines[] = ['product_id' => $it['product_id'], 'variant_id' => $it['variant_id'], 'location_id' => $it['location_id'], 'batch_id' => $it['batch_id'],
                    'serial_numbers' => (string) ($it['serial_numbers'] ?? ''), 'quantity' => Qty::toInput(Qty::fromDb($it['quantity'])), 'stock_state' => 'sellable', 'reservation_item_id' => $reservation];
                $map[count($stockLines)] = (int) $it['id'];
            }
            if ($stockLines !== []) {
                $entries = new EntryService($this->db);
                $entryId = $entries->postFromSource(['entry_type' => 'sales_dispatch', 'warehouse_id' => (int) $dispatch['warehouse_id'], 'entry_date' => $date,
                    'source_reference' => $dispatch['dispatch_no'], 'reason' => 'Sales order ' . $order['order_number'], 'notes' => 'Posted by dispatch ' . $dispatch['dispatch_no'], 'lines' => $stockLines],
                    $actor, 'sales_dispatch', (int) $dispatch['id'], 'Approved through sales dispatch ' . $dispatch['dispatch_no'],
                    ['reservation_override' => (bool) (int) $dispatch['reservation_override'], 'expired_override' => $expired]);
                $this->db->update('sales_dispatches', ['inventory_entry_id' => $entryId], ['id' => $dispatch['id']]);
                foreach ($entries->lines($entryId) as $l) {
                    if (isset($map[(int) $l['line_no']])) {
                        $this->db->update('sales_dispatch_items', ['entry_item_id' => $l['id']], ['id' => $map[(int) $l['line_no']]]);
                    }
                }
            }
            foreach ($byItem as $oid => $q) {
                $this->db->execute('UPDATE sales_order_items SET fulfilled_quantity = fulfilled_quantity + ?, updated_at = ? WHERE id = ?', [Qty::toDb($q), now(), $oid]);
            }
            $this->db->execute("UPDATE sales_packing_records SET status = 'dispatched', updated_at = ? WHERE id IN (SELECT package_id FROM sales_dispatch_packages WHERE dispatch_id = ?)", [now(), $dispatch['id']]);
            $this->syncAllocations((int) $order['id']);
            $sid = (int) $this->db->scalar('SELECT id FROM sales_shipments WHERE dispatch_id = ?', [$dispatch['id']]);
            $this->db->update('sales_shipments', ['tracking_status' => 'picked_up', 'last_event_at' => now(), 'updated_at' => now()], ['id' => $sid]);
            $this->event($sid, 'picked_up', now(), $dispatch['warehouse_code'] ?? null, 'Dispatched from the warehouse', 'system', $actor);
            $this->syncOrderStatus($order, $actor);
        });
        $f = new FulfillmentService($this->db);
        $f->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], 'dispatched', 'Dispatch ' . $dispatch['dispatch_no'] . ' posted: stock deducted' . ($this->db->scalar('SELECT entry_no FROM inventory_entries WHERE id = (SELECT inventory_entry_id FROM sales_dispatches WHERE id = ?)', [$dispatch['id']]) ? ' (' . $this->db->scalar('SELECT entry_no FROM inventory_entries WHERE id = (SELECT inventory_entry_id FROM sales_dispatches WHERE id = ?)', [$dispatch['id']]) . ')' : '') . ' and the reservation fulfilled for the dispatched quantity.', $actor);
        (new SalesOrderService($this->db))->activityLog((int) $dispatch['order_id'], 'dispatched', 'Dispatch ' . $dispatch['dispatch_no'] . ' left ' . ($dispatch['warehouse_code'] ?? 'the warehouse') . '.', $actor);
        App::activity()->log('sales.dispatch_posted', 'Dispatched ' . $dispatch['dispatch_no'] . ' (stock deducted)', 'sales_dispatch', (int) $dispatch['id'], module: self::MODULE, userId: isset($actor['id']) ? (int) $actor['id'] : null);
        $f->refresh((int) $dispatch['order_id']);
    }

    // ================================================================ tracking and delivery

    /**
     * Record a tracking event entered by a person. "Delivered" is not accepted here — use delivery confirmation.
     * @param array<string, mixed> $dispatch @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function addTracking(array $dispatch, array $data, array $user): void
    {
        if (!in_array($dispatch['status'], ['dispatched', 'failed'], true)) {
            throw new DomainRuleException('Tracking is updated after the goods are dispatched.');
        }
        $status = (string) ($data['tracking_status'] ?? '');
        if (!in_array($status, self::MANUAL_TRACKING, true)) {
            throw ValidationException::withMessage('tracking_status', 'Choose a tracking status. Delivery is recorded with "Confirm delivery".');
        }
        $at = trim((string) ($data['event_at'] ?? ''));
        $at = $at === '' ? now() : BusinessDate::localToUtc($at);   // entered in business time, stored in UTC like every timestamp
        if ($at === null || strtotime($at . ' UTC') > time() + 300) {
            throw ValidationException::withMessage('event_at', 'Enter when it happened (not in the future).');
        }
        $exp = trim((string) ($data['expected_delivery_date'] ?? ''));
        if ($exp !== '' && !BusinessDate::isValid($exp)) {
            throw ValidationException::withMessage('expected_delivery_date', 'Enter a valid date.');
        }
        $sid = (int) $dispatch['shipment_id'];
        $this->db->transaction(function () use ($dispatch, $status, $at, $data, $exp, $sid, $user): void {
            $this->db->update('sales_shipments', ['tracking_status' => $status, 'last_event_at' => $at, 'expected_delivery_date' => $exp !== '' ? $exp : $this->db->scalar('SELECT expected_delivery_date FROM sales_shipments WHERE id = ?', [$sid]),
                'updated_by' => $user['id'] ?? null, 'updated_at' => now()], ['id' => $sid]);
            if ($exp !== '') {
                $this->db->update('sales_dispatches', ['expected_delivery_date' => $exp], ['id' => $dispatch['id']]);
            }
            $this->event($sid, $status, $at, self::text($data['location'] ?? null, 150), self::text($data['notes'] ?? null, 500), 'manual', $user);
            $this->db->update('sales_dispatches', ['status' => in_array($status, self::FAILED, true) ? 'failed' : 'dispatched', 'updated_at' => now()], ['id' => $dispatch['id']]);
        });
        (new FulfillmentService($this->db))->history((int) $dispatch['order_id'], 'shipment', $sid, 'tracking', 'Tracking of ' . $dispatch['dispatch_no'] . ': ' . self::TRACKING[$status] . '.', $user);
        (new FulfillmentService($this->db))->refresh((int) $dispatch['order_id']);
    }

    /**
     * Authorised manual delivery confirmation (date, receiver, notes). Proof of delivery files are uploaded as
     * dispatch documents. @param array<string, mixed> $dispatch @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function confirmDelivery(array $dispatch, array $data, array $user): void
    {
        if (!in_array($dispatch['status'], ['dispatched', 'failed'], true)) {
            throw new DomainRuleException('Only dispatched shipments can be confirmed as delivered.');
        }
        if (in_array($dispatch['tracking_status'], ['returned_to_origin', 'lost'], true)) {
            throw new DomainRuleException('This shipment is ' . strtolower(self::TRACKING[$dispatch['tracking_status']]) . '.');
        }
        $date = trim((string) ($data['delivered_date'] ?? ''));
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < (string) $dispatch['dispatch_date']) {
            throw ValidationException::withMessage('delivered_date', 'Enter the delivery date (between the dispatch date and today).');
        }
        $receiver = self::text($data['receiver_name'] ?? null, 150);
        $notes = self::text($data['delivery_notes'] ?? null, 2000);
        // The event time: now for today's deliveries, otherwise the end of that business day (only the date is known).
        $deliveredAt = $date === BusinessDate::today() ? now() : (BusinessDate::localToUtc($date . ' 18:00') ?? now());
        $this->db->transaction(function () use ($dispatch, $date, $receiver, $notes, $user, $deliveredAt): void {
            $n = $this->db->execute("UPDATE sales_dispatches SET status = 'delivered', actual_delivery_date = ?, receiver_name = ?, delivery_notes = ?, delivered_confirmed_by = ?, updated_at = ?
                WHERE id = ? AND status IN ('dispatched', 'failed')", [$date, $receiver, $notes, $user['id'] ?? null, now(), $dispatch['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This dispatch was changed by someone else.');
            }
            $this->db->execute('UPDATE sales_dispatch_items SET delivered_quantity = quantity WHERE dispatch_id = ?', [$dispatch['id']]);
            $this->db->update('sales_shipments', ['tracking_status' => 'delivered', 'actual_delivery_date' => $date, 'last_event_at' => $deliveredAt, 'updated_at' => now()], ['id' => $dispatch['shipment_id']]);
            $this->event((int) $dispatch['shipment_id'], 'delivered', $deliveredAt, null, 'Delivery confirmed by ' . ($user['name'] ?? 'user'), 'manual', $user);
        });
        $f = new FulfillmentService($this->db);
        $f->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], 'delivered', 'Delivery of ' . $dispatch['dispatch_no'] . ' confirmed for ' . $date . '.', $user);
        (new SalesOrderService($this->db))->activityLog((int) $dispatch['order_id'], 'delivered', 'Dispatch ' . $dispatch['dispatch_no'] . ' delivered on ' . $date . '.', $user);
        App::activity()->log('sales.delivery_confirmed', 'Confirmed delivery of ' . $dispatch['dispatch_no'], 'sales_dispatch', (int) $dispatch['id'], module: self::MODULE);
        $f->refresh((int) $dispatch['order_id']);
    }

    // ================================================================ cancellation

    /**
     * Cancel a dispatch. Before posting: the packages become free again. After posting, only while the goods have
     * not left with the courier (label created / ready / picked up): the stock document is reversed (stock and the
     * reservation are restored) and the order quantities go back. Later, returns are Phase 10.
     * @param array<string, mixed> $dispatch @param array<string, mixed> $user
     */
    public function cancel(array $dispatch, string $reason, array $user): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        if (in_array($dispatch['status'], ['cancelled', 'delivered'], true)) {
            throw new DomainRuleException('A ' . $dispatch['status'] . ' dispatch cannot be cancelled' . ($dispatch['status'] === 'delivered' ? ' — returns are handled in Phase 10.' : '.'));
        }
        $posted = $dispatch['posting_key'] !== null;
        if ($posted && !in_array($dispatch['tracking_status'], ['label_created', 'ready_for_pickup', 'picked_up'], true)) {
            throw new DomainRuleException('The shipment is ' . strtolower(self::TRACKING[$dispatch['tracking_status']] ?? '') . '. Goods already on the way come back through returns (Phase 10).');
        }
        if ($dispatch['status'] === 'pending_approval' && $dispatch['approval_request_id'] !== null) {
            $req = $this->db->first('SELECT * FROM approval_requests WHERE id = ?', [$dispatch['approval_request_id']]);
            if ($req !== null && $req['status'] === 'pending') {
                $this->db->update('approval_requests', ['status' => 'cancelled', 'completed_at' => now(), 'updated_at' => now()], ['id' => $req['id']]);
                $this->db->insert('approval_actions', ['request_id' => $req['id'], 'step_order' => null, 'action' => 'cancelled', 'acted_by' => (int) $user['id'], 'comment' => mb_substr($reason, 0, 500), 'created_at' => now()]);
            }
        }
        $this->db->transaction(function () use ($dispatch, $reason, $user, $posted): void {
            $n = $this->db->execute("UPDATE sales_dispatches SET status = 'cancelled', approval_stage = NULL, cancel_reason = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = ?",
                [mb_substr($reason, 0, 255), $user['id'] ?? null, now(), $dispatch['id'], $dispatch['status']]);
            if ($n !== 1) {
                throw new DomainRuleException('This dispatch was changed by someone else.');
            }
            $this->db->execute('UPDATE sales_dispatch_packages SET active_key = NULL WHERE dispatch_id = ?', [$dispatch['id']]);
            $this->db->update('sales_shipments', ['tracking_status' => 'cancelled', 'last_event_at' => now(), 'updated_at' => now()], ['dispatch_id' => $dispatch['id']]);
            $this->event((int) $dispatch['shipment_id'], 'cancelled', now(), null, 'Dispatch cancelled: ' . $reason, 'manual', $user);
            if ($posted) {
                $entries = new EntryService($this->db);
                if ($dispatch['inventory_entry_id'] !== null) {
                    $entries->reverse($entries->find((int) $dispatch['inventory_entry_id']), 'Dispatch ' . $dispatch['dispatch_no'] . ' cancelled: ' . $reason, $user);
                }
                foreach ($this->items((int) $dispatch['id']) as $it) {
                    $this->db->execute('UPDATE sales_order_items SET fulfilled_quantity = fulfilled_quantity - ?, updated_at = ? WHERE id = ?', [Qty::toDb(Qty::fromDb($it['quantity'])), now(), $it['order_item_id']]);
                }
                $this->db->execute("UPDATE sales_packing_records SET status = 'packed', updated_at = ? WHERE id IN (SELECT package_id FROM sales_dispatch_packages WHERE dispatch_id = ?)", [now(), $dispatch['id']]);
                $this->syncAllocations((int) $dispatch['order_id']);
                $this->syncOrderStatus((new SalesOrderService($this->db))->find((int) $dispatch['order_id']), $user);
            }
        });
        $f = new FulfillmentService($this->db);
        $f->history((int) $dispatch['order_id'], 'dispatch', (int) $dispatch['id'], 'cancelled', 'Dispatch ' . $dispatch['dispatch_no'] . ' cancelled: ' . $reason . ($posted ? ' — stock document reversed, stock and reservation restored.' : '.'), $user);
        App::activity()->log('sales.dispatch_cancelled', 'Cancelled dispatch ' . $dispatch['dispatch_no'], 'sales_dispatch', (int) $dispatch['id'], module: self::MODULE, newValues: ['reason' => $reason, 'stock_reversed' => $posted]);
        $f->refresh((int) $dispatch['order_id']);
    }

    // ================================================================ shipping providers

    /** @return list<array<string, mixed>> */
    public function providers(bool $activeOnly = false): array
    {
        return $this->db->select('SELECT p.*, (SELECT COUNT(*) FROM sales_dispatches d WHERE d.provider_id = p.id) AS dispatches FROM sales_shipping_providers p'
            . ($activeOnly ? " WHERE p.status = 'active'" : '') . ' ORDER BY p.name');
    }

    /** @param array<string, mixed>|null $provider @param array<string, mixed> $data @param array<string, mixed> $user */
    public function saveProvider(?array $provider, array $data, array $user): int
    {
        $code = strtoupper(trim((string) ($data['code'] ?? $provider['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9][A-Z0-9_-]{1,19}$/', $code)) {
            throw ValidationException::withMessage('code', 'Use 2–20 letters, digits, "-" or "_".');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Enter the provider name.');
        }
        $type = (string) ($data['provider_type'] ?? 'courier');
        if (!isset(self::PROVIDER_TYPES[$type])) {
            throw ValidationException::withMessage('provider_type', 'Choose the type.');
        }
        $url = trim((string) ($data['tracking_url_template'] ?? ''));
        if ($url !== '' && (!preg_match('#^https://[^\s]+$#i', $url) || !str_contains($url, '{awb}'))) {
            throw ValidationException::withMessage('tracking_url_template', 'Use an https address containing {awb}, e.g. https://example.com/track?awb={awb}.');
        }
        $email = trim((string) ($data['contact_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw ValidationException::withMessage('contact_email', 'Enter a valid e-mail address.');
        }
        $row = ['code' => $code, 'name' => mb_substr($name, 0, 100), 'provider_type' => $type, 'adapter' => 'manual', 'tracking_url_template' => $url !== '' ? mb_substr($url, 0, 255) : null,
            'contact_name' => self::text($data['contact_name'] ?? null, 100), 'contact_phone' => self::text($data['contact_phone'] ?? null, 20), 'contact_email' => $email !== '' ? mb_substr($email, 0, 190) : null,
            'notes' => self::text($data['notes'] ?? null, 2000), 'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active', 'updated_by' => $user['id'] ?? null, 'updated_at' => now()];
        try {
            if ($provider === null) {
                $id = $this->db->insert('sales_shipping_providers', $row + ['created_by' => $user['id'] ?? null, 'created_at' => now()]);
            } else {
                $this->db->update('sales_shipping_providers', $row, ['id' => $provider['id']]);
                $id = (int) $provider['id'];
            }
        } catch (\PDOException) {
            throw ValidationException::withMessage('code', 'Another provider already uses this code.');
        }
        App::activity()->log($provider === null ? 'sales.provider_created' : 'sales.provider_updated', ($provider === null ? 'Added' : 'Updated') . ' shipping provider ' . $row['name'], 'sales_shipping_provider', $id, module: self::MODULE);
        return $id;
    }

    // ================================================================ internals

    /** @param array<string, mixed> $order @param array<string, mixed> $data @return array<string, mixed> */
    private function validateHeader(array $order, array $data): array
    {
        $prov = (int) ($data['provider_id'] ?? 0) ?: null;
        if ($prov !== null && !$this->db->scalar("SELECT 1 FROM sales_shipping_providers WHERE id = ? AND status = 'active'", [$prov])) {
            throw ValidationException::withMessage('provider_id', 'Choose an active shipping provider.');
        }
        $mode = (string) ($data['shipping_mode'] ?? 'surface');
        if (!isset(self::MODES[$mode])) {
            throw ValidationException::withMessage('shipping_mode', 'Choose the shipping mode.');
        }
        if ($prov === null && !in_array($mode, ['hand_delivery', 'customer_pickup'], true)) {
            throw ValidationException::withMessage('provider_id', 'Choose the courier, or use hand delivery / customer pickup.');
        }
        $date = trim((string) ($data['dispatch_date'] ?? '')) ?: BusinessDate::today();
        if (!BusinessDate::isValid($date) || $date < (string) $order['order_date'] || $date > BusinessDate::addDays(BusinessDate::today(), 30)) {
            throw ValidationException::withMessage('dispatch_date', 'Enter a dispatch date from the order date up to 30 days ahead.');
        }
        $exp = trim((string) ($data['expected_delivery_date'] ?? ''));
        if ($exp !== '' && (!BusinessDate::isValid($exp) || $exp < $date)) {
            throw ValidationException::withMessage('expected_delivery_date', 'The expected delivery date must be on or after the dispatch date.');
        }
        $awb = strtoupper(trim((string) ($data['awb_number'] ?? '')));
        $trk = strtoupper(trim((string) ($data['tracking_number'] ?? '')));
        foreach (['awb_number' => $awb, 'tracking_number' => $trk] as $k => $v) {
            if ($v !== '' && !preg_match('/^[A-Z0-9][A-Z0-9-]{3,59}$/', $v)) {
                throw ValidationException::withMessage($k, 'Use 4–60 letters, digits or "-".');
            }
        }
        $chg = trim((string) ($data['shipping_charges'] ?? ''));
        if ($chg !== '' && !Money::isValidInput($chg)) {
            throw ValidationException::withMessage('shipping_charges', 'Enter an amount (up to 2 decimals).');
        }
        $inv = (int) ($data['invoice_id'] ?? 0) ?: null;
        if ($inv !== null && !$this->db->scalar("SELECT 1 FROM sales_invoices WHERE id = ? AND order_id = ? AND status IN ('approved', 'posted')", [$inv, $order['id']])) {
            throw ValidationException::withMessage('invoice_id', 'Choose an approved or posted invoice of this order.');
        }
        return ['provider_id' => $prov, 'shipping_mode' => $mode, 'tracking_number' => $trk !== '' ? $trk : null, 'awb_number' => $awb !== '' ? $awb : null, 'dispatch_date' => $date,
            'expected_delivery_date' => $exp !== '' ? $exp : null, 'shipping_charges' => Money::toDb($chg !== '' ? Money::parse($chg) : 0), 'invoice_id' => $inv,
            'notes' => self::text($data['notes'] ?? null, 2000)];
    }

    /** @param array<string, mixed> $dispatch */
    private function precheck(array $dispatch): void
    {
        $order = (new SalesOrderService($this->db))->find((int) $dispatch['order_id']);
        if (!in_array($order['status'], FulfillmentService::FULFILLABLE, true)) {
            throw new DomainRuleException('The order is ' . str_replace('_', ' ', (string) $order['status']) . ' — it cannot be dispatched now.');
        }
        if ((bool) App::settings()->get('sales_dispatch_requires_invoice', false)
            && ($dispatch['invoice_id'] === null || $this->db->scalar('SELECT status FROM sales_invoices WHERE id = ?', [$dispatch['invoice_id']]) !== 'posted')) {
            throw new DomainRuleException('Link a posted invoice of the order first (required by Sales settings).');
        }
    }

    /** @param array<string, mixed> $dispatch */
    private function needsException(array $dispatch): bool
    {
        foreach ($this->items((int) $dispatch['id']) as $it) {
            if ((int) $it['tracks_inventory'] && ($it['reservation_item_id'] === null || !$this->reservationOpen((int) $it['reservation_item_id']))) {
                return true;
            }
        }
        return false;
    }

    private function reservationOpen(int $itemId): bool
    {
        return (bool) $this->db->scalar("SELECT 1 FROM inventory_reservation_items ri JOIN inventory_reservations r ON r.id = ri.reservation_id
            WHERE ri.id = ? AND r.status IN ('active', 'partially_fulfilled') AND ri.quantity - ri.qty_fulfilled - ri.qty_released > 0", [$itemId]);
    }

    private function goodsValue(int $dispatchId): int
    {
        $v = 0;
        foreach ($this->items($dispatchId) as $it) {
            $v += Qty::mulDiv(Qty::fromDb($it['quantity']), Money::fromDb($it['unit_price']), Qty::SCALE);
        }
        return $v;
    }

    /** Allocation status follows its reservation line: fully fulfilled → fulfilled; fulfilment reversed → reserved again. */
    private function syncAllocations(int $orderId): void
    {
        foreach ($this->db->select("SELECT a.id, a.status, ri.quantity, ri.qty_fulfilled, ri.qty_released FROM sales_order_warehouse_allocations a
            JOIN inventory_reservation_items ri ON ri.id = a.reservation_item_id WHERE a.order_id = ? AND a.status IN ('reserved', 'fulfilled')", [$orderId]) as $a) {
            $done = Qty::fromDb($a['qty_fulfilled']) >= Qty::fromDb($a['quantity']) - Qty::fromDb($a['qty_released']);
            $to = $done ? 'fulfilled' : 'reserved';
            if ($to !== $a['status']) {
                $this->db->update('sales_order_warehouse_allocations', ['status' => $to, 'updated_at' => now()], ['id' => $a['id']]);
            }
        }
    }

    /** Order status and fulfillment status from the dispatched quantities. @param array<string, mixed> $order @param array<string, mixed> $actor */
    private function syncOrderStatus(array $order, array $actor): void
    {
        $ordered = 0;
        $done = 0;
        foreach ((new SalesOrderService($this->db))->items((int) $order['id']) as $i) {
            $ordered += Qty::fromDb($i['quantity']);
            $done += Qty::fromDb($i['fulfilled_quantity']);
        }
        $fs = $done === 0 ? 'pending' : ($done >= $ordered ? 'fulfilled' : 'partially_fulfilled');
        $os = $done === 0 ? ($order['status'] === 'partially_fulfilled' || $order['status'] === 'fulfilled' ? 'processing' : (string) $order['status']) : ($done >= $ordered ? 'fulfilled' : 'partially_fulfilled');
        $svc = new SalesOrderService($this->db);
        if ($fs !== $order['fulfillment_status']) {
            $this->db->update('sales_orders', ['fulfillment_status' => $fs, 'updated_at' => now()], ['id' => $order['id']]);
            $svc->statusLog((int) $order['id'], 'fulfillment', (string) $order['fulfillment_status'], $fs, 'Dispatch', $actor);
        }
        if ($os !== $order['status']) {
            $this->db->execute('UPDATE sales_orders SET status = ?, updated_at = ?, version = version + 1 WHERE id = ?', [$os, now(), $order['id']]);
            $svc->statusLog((int) $order['id'], 'order', (string) $order['status'], $os, $done === 0 ? 'Dispatch cancelled' : 'Dispatch', $actor);
        }
    }

    /** @param array<string, mixed>|null $user */
    private function event(int $shipmentId, string $status, string $at, ?string $location, ?string $notes, string $source, ?array $user): void
    {
        $this->db->insert('sales_shipment_tracking_history', ['shipment_id' => $shipmentId, 'status' => $status, 'event_at' => $at, 'location' => $location, 'notes' => $notes !== null ? mb_substr($notes, 0, 500) : null,
            'source' => $source, 'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** @param array<string, mixed> $request */
    public static function workflowOf(Database $db, array $request): ?string
    {
        $key = $db->scalar('SELECT workflow_key FROM approval_workflows WHERE id = ?', [(int) ($request['workflow_id'] ?? 0)]);
        return $key !== null ? (string) $key : null;
    }

    /** @param array<string, mixed>|null $provider */
    public static function trackingUrl(?array $provider, ?string $awb): ?string
    {
        if ($provider === null || $awb === null || $awb === '' || empty($provider['tracking_url_template'])) {
            return null;
        }
        return str_replace('{awb}', rawurlencode($awb), (string) $provider['tracking_url_template']);
    }

    private static function text(mixed $v, int $len): ?string
    {
        $v = trim((string) ($v ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $len);
    }

    /** Adapter of a provider (only "manual" exists). @param array<string, mixed>|null $provider */
    public static function adapterLabel(?array $provider): string
    {
        return ShippingAdapters::for((string) ($provider['adapter'] ?? 'manual'))->label();
    }
}
