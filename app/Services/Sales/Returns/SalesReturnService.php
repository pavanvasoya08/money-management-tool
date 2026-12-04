<?php

declare(strict_types=1);

namespace App\Services\Sales\Returns;

use App\Core\App;
use App\Core\Database;
use App\Core\Paginator;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Inventory\AdjustmentService;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\ProductInventoryService;
use App\Services\Inventory\StockLineService;
use App\Services\Inventory\WarehouseService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 10A — customer returns against existing sales orders.
 *
 * Request (draft → requested) → approval (direct by a returns approver, or through the "sales_return" approval
 * workflow when its amount steps apply → pending approval) → pickup (scheduled → in transit) → receipt(s) into a
 * warehouse → inspection per receipt → completion. Stock moves only when an inspection is completed: one Phase 7
 * inward "customer return" document per inspection, posted through EntryService::postFromSource and linked to the
 * inspection (unique), so the same inspection can never post twice. Sellable goods enter QUARANTINE (restock
 * pending) and become available only through an authorised restock — a Phase 7 condition-change adjustment
 * (quarantine → sellable), unique per inspection. Damaged, defective, missing-parts and non-resellable goods go to
 * damaged stock (defective in their own location when one is chosen); rejected quantities never enter stock.
 * Reversal of an inspection reverses its stock document (never deleted).
 *
 * Nothing here refunds money, issues credit notes or posts accounting entries (Phase 10B / 12). An accepted return
 * is not proof of a refund.
 */
final class SalesReturnService
{
    public const MODULE = 'sales_returns';
    public const SUBJECT = 'sales_return';
    public const SUBJECT_RESTOCK = 'sales_return_restock';
    public const STATUSES = ['draft' => 'Draft', 'requested' => 'Requested', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'rejected' => 'Rejected',
        'pickup_scheduled' => 'Pickup scheduled', 'in_transit' => 'In transit', 'received' => 'Received', 'under_inspection' => 'Under inspection', 'accepted' => 'Accepted',
        'partially_accepted' => 'Partially accepted', 'rejected_after_inspection' => 'Rejected after inspection', 'completed' => 'Completed', 'cancelled' => 'Cancelled'];
    /** Allowed status changes — every change is checked against this map on the server. */
    public const TRANSITIONS = [
        'draft' => ['requested', 'cancelled'],
        'requested' => ['pending_approval', 'approved', 'rejected', 'cancelled'],
        'pending_approval' => ['approved', 'rejected', 'cancelled'],
        'approved' => ['pickup_scheduled', 'received', 'cancelled'],
        'pickup_scheduled' => ['in_transit', 'received', 'approved', 'cancelled'],
        'in_transit' => ['received'],
        'received' => ['under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection'],
        'under_inspection' => ['received', 'accepted', 'partially_accepted', 'rejected_after_inspection'],
        'accepted' => ['received', 'under_inspection', 'completed'],
        'partially_accepted' => ['received', 'under_inspection', 'completed'],
        'rejected_after_inspection' => ['received', 'under_inspection', 'completed'],
        'rejected' => [], 'completed' => [], 'cancelled' => [],
    ];
    /** Returns whose requested quantity still counts against the order line. */
    public const OPEN = ['requested', 'pending_approval', 'approved', 'pickup_scheduled', 'in_transit', 'received', 'under_inspection'];
    /** Returns whose accepted quantity counts against the order line. */
    public const INSPECTED = ['accepted', 'partially_accepted', 'rejected_after_inspection', 'completed'];
    public const RECEIVABLE = ['approved', 'pickup_scheduled', 'in_transit', 'received', 'under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection'];
    public const PICKUP_METHODS = ['courier_pickup' => 'Courier pickup', 'marketplace_pickup' => 'Marketplace-arranged pickup', 'seller_pickup' => 'Collected by our staff', 'customer_drop_off' => 'Customer drops off / ships it'];
    /** outcome => [label, stock state (null = not taken into stock), Phase 7 return condition, counts as damaged] */
    public const OUTCOMES = [
        'sellable' => ['Sellable', 'quarantine', 'restock_pending', false],
        'damaged' => ['Damaged', 'damaged', 'damaged', true],
        'defective' => ['Defective', 'damaged', 'damaged', true],
        'missing_parts' => ['Missing parts', 'damaged', 'damaged', true],
        'needs_repair' => ['Needs repair', 'quarantine', 'inspection', false],
        'further_inspection' => ['Requires further inspection', 'quarantine', 'inspection', false],
        'non_resellable' => ['Non-resellable', 'damaged', 'damaged', true],
        'rejected' => ['Rejected — not accepted', null, 'rejected', false],
    ];
    public const PACKAGE_CONDITIONS = ['intact' => 'Package intact', 'damaged_package' => 'Package damaged', 'opened' => 'Package opened / tampered', 'missing_items' => 'Items missing from the package'];

    public function __construct(private readonly Database $db)
    {
    }

    private static bool $listening = false;

    public static function registerApprovalListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        foreach ([self::SUBJECT, self::SUBJECT_RESTOCK] as $subject) {
            ApprovalEngine::onDecision($subject, static function (array $request, string $status): void {
                (new self(App::db()))->applyDecision($request, $status);
            });
        }
    }

    // ================================================================ reading

    private const SELECT = 'SELECT r.*, o.order_number, o.order_date, o.status AS order_status, o.grand_total AS order_total, o.shipping_charges AS order_shipping,
        o.taxable_total AS order_taxable, o.tax_total AS order_tax, (o.item_discount_total + o.order_discount_amount) AS order_discount, o.external_order_id,
        c.name AS customer_name, c.customer_code, c.business_name AS customer_business, rr.name AS reason_name, rr.code AS reason_code,
        pf.name AS platform_name, sa.name AS account_name, w.code AS warehouse_code, w.name AS warehouse_name, g.gstin, i.invoice_number, u.name AS created_by_name, ap.name AS approved_by_name
        FROM sales_returns r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id JOIN sales_return_reasons rr ON rr.id = r.reason_id
        LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id LEFT JOIN ecommerce_seller_accounts sa ON sa.id = r.seller_account_id LEFT JOIN warehouses w ON w.id = r.warehouse_id
        LEFT JOIN gst_registrations g ON g.id = r.gst_registration_id LEFT JOIN sales_invoices i ON i.id = r.invoice_id LEFT JOIN users u ON u.id = r.created_by LEFT JOIN users ap ON ap.id = r.approved_by';

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first(self::SELECT . ' WHERE r.id = ?', [$id]);
    }

    /** Within the user's return scope (404 otherwise). @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $r = $this->find($id);
        if ($r === null || !App::dataAccess()->canAccess($user, self::MODULE, $id)) {
            throw new HttpException(404, 'Return not found.');
        }
        return $r;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $returnId): array
    {
        return $this->db->select('SELECT ri.*, oi.quantity AS order_quantity, oi.fulfilled_quantity, rr.name AS line_reason FROM sales_return_items ri
            JOIN sales_order_items oi ON oi.id = ri.order_item_id LEFT JOIN sales_return_reasons rr ON rr.id = ri.reason_id WHERE ri.return_id = ? ORDER BY ri.line_no', [$returnId]);
    }

    /**
     * @param array<string, mixed> $user @param array<string, mixed> $f status, q, order_id, queue (receiving / inspection), from, to
     */
    public function paginate(array $user, array $f, int $page, int $perPage): Paginator
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        if (($f['status'] ?? '') !== '' && isset(self::STATUSES[$f['status']])) {
            $w .= ' AND r.status = ?';
            $p[] = $f['status'];
        }
        $queues = ['receiving' => ['approved', 'pickup_scheduled', 'in_transit'], 'inspection' => ['received', 'under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection'],
            'approval' => ['requested', 'pending_approval']];
        if (isset($queues[$f['queue'] ?? ''])) {
            $w .= ' AND r.status IN (' . implode(',', array_fill(0, count($queues[$f['queue']]), '?')) . ')';
            array_push($p, ...$queues[$f['queue']]);
        }
        if ((int) ($f['order_id'] ?? 0) > 0) {
            $w .= ' AND r.order_id = ?';
            $p[] = (int) $f['order_id'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (BusinessDate::isValid((string) ($f[$k] ?? ''))) {
                $w .= " AND r.request_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        if (trim((string) ($f['q'] ?? '')) !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim((string) $f['q'])) . '%';
            $w .= ' AND (r.return_no LIKE ? OR o.order_number LIKE ? OR r.external_return_id LIKE ? OR o.external_order_id LIKE ?)';
            array_push($p, $like, $like, $like, $like);
        }
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_returns r JOIN sales_orders o ON o.id = r.order_id WHERE {$w}", $p);
        $rows = $this->db->select(self::SELECT . " WHERE {$w} ORDER BY r.id DESC LIMIT " . $perPage . ' OFFSET ' . (($page - 1) * $perPage), $p);
        return new Paginator($rows, $total, $page, $perPage);
    }

    /** @return list<array<string, mixed>> */
    public function returnsOfOrder(int $orderId, array $user): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        return $this->db->select(self::SELECT . " WHERE r.order_id = ? AND {$w} ORDER BY r.id DESC", array_merge([$orderId], $p));
    }

    /** @return list<array<string, mixed>> */
    public function statusHistory(int $returnId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_return_status_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.return_id = ? ORDER BY h.id', [$returnId]);
    }

    /** @return list<array<string, mixed>> */
    public function notes(int $returnId): array
    {
        return $this->db->select('SELECT n.*, u.name AS user_name FROM sales_return_notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.return_id = ? ORDER BY n.id DESC', [$returnId]);
    }

    /** @return array<string, mixed>|null */
    public function activePickup(int $returnId): ?array
    {
        return $this->db->first('SELECT p.*, sp.name AS provider_name, sp.tracking_url_template FROM sales_return_pickups p LEFT JOIN sales_shipping_providers sp ON sp.id = p.provider_id
            WHERE p.return_id = ? ORDER BY (p.status = \'cancelled\'), p.id DESC LIMIT 1', [$returnId]);
    }

    /** @return list<array<string, mixed>> */
    public function receipts(int $returnId): array
    {
        return $this->db->select('SELECT rc.*, w.code AS warehouse_code, w.name AS warehouse_name, u.name AS received_by_name,
                (SELECT ins.id FROM sales_return_inspections ins WHERE ins.receipt_id = rc.id AND ins.status <> \'reversed\') AS inspection_id
            FROM sales_return_receipts rc JOIN warehouses w ON w.id = rc.warehouse_id LEFT JOIN users u ON u.id = rc.received_by WHERE rc.return_id = ? ORDER BY rc.id', [$returnId]);
    }

    /** @return array<string, mixed>|null */
    public function receipt(int $id): ?array
    {
        return $this->db->first('SELECT rc.*, w.code AS warehouse_code, w.name AS warehouse_name FROM sales_return_receipts rc JOIN warehouses w ON w.id = rc.warehouse_id WHERE rc.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function receiptItems(int $receiptId): array
    {
        return $this->db->select('SELECT x.*, ri.product_name, ri.sku, ri.product_id, ri.variant_id, ri.unit, ri.tracks_inventory, ri.line_no FROM sales_return_receipt_items x
            JOIN sales_return_items ri ON ri.id = x.return_item_id WHERE x.receipt_id = ? ORDER BY ri.line_no', [$receiptId]);
    }

    /** @return list<array<string, mixed>> */
    public function inspections(int $returnId): array
    {
        return $this->db->select('SELECT ins.*, rc.receipt_no, rc.warehouse_id, u.name AS inspector_name, e.entry_no, a.adjustment_no FROM sales_return_inspections ins
            JOIN sales_return_receipts rc ON rc.id = ins.receipt_id LEFT JOIN users u ON u.id = ins.inspector_id LEFT JOIN inventory_entries e ON e.id = ins.inventory_entry_id
            LEFT JOIN inventory_adjustments a ON a.id = ins.restock_adjustment_id WHERE ins.return_id = ? ORDER BY ins.id', [$returnId]);
    }

    /** @return array<string, mixed>|null */
    public function inspection(int $id): ?array
    {
        return $this->db->first('SELECT ins.*, rc.receipt_no, rc.warehouse_id, r.return_no FROM sales_return_inspections ins JOIN sales_return_receipts rc ON rc.id = ins.receipt_id
            JOIN sales_returns r ON r.id = ins.return_id WHERE ins.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function inspectionItems(int $inspectionId): array
    {
        return $this->db->select('SELECT ii.*, ri.product_name, ri.sku, ri.product_id, ri.variant_id, ri.line_no, ri.unit, l.code AS location_code FROM sales_return_inspection_items ii
            JOIN sales_return_items ri ON ri.id = ii.return_item_id LEFT JOIN warehouse_locations l ON l.id = ii.location_id WHERE ii.inspection_id = ? ORDER BY ri.line_no, ii.id', [$inspectionId]);
    }

    // ================================================================ eligibility

    /**
     * Quantity of an order line already taken by other returns: requested quantity of returns still open, accepted
     * quantity of inspected returns. Drafts, rejected and cancelled returns, rejected-after-inspection quantities and
     * quantities that were never received free the line again.
     */
    public function returnedQuantity(int $orderItemId, ?int $exceptReturnId = null): int
    {
        $open = implode(',', array_map(static fn (string $s): string => "'{$s}'", self::OPEN));
        $done = implode(',', array_map(static fn (string $s): string => "'{$s}'", self::INSPECTED));
        $v = $this->db->scalar("SELECT COALESCE(SUM(CASE WHEN r.status IN ({$open}) THEN ri.quantity WHEN r.status IN ({$done}) THEN ri.accepted_quantity ELSE 0 END), 0)
            FROM sales_return_items ri JOIN sales_returns r ON r.id = ri.return_id WHERE ri.order_item_id = ? AND r.id <> ?", [$orderItemId, $exceptReturnId ?? 0]);
        return Qty::fromDb($v);
    }

    /**
     * Every line of the order with what can still be returned: dispatched quantity (posted dispatches) minus other
     * returns. @return array<int, array<string, mixed>> keyed by order item id
     */
    public function eligibleLines(array $order, ?int $exceptReturnId = null): array
    {
        $out = [];
        $window = (int) App::settings()->get('sales_return_window_days', 0);
        foreach ((new SalesOrderService($this->db))->items((int) $order['id']) as $oi) {
            $id = (int) $oi['id'];
            $dispatched = Qty::fromDb($oi['fulfilled_quantity']);
            $returned = $this->returnedQuantity($id, $exceptReturnId);
            $last = $this->db->first("SELECT di.id, d.dispatch_date FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id
                WHERE di.order_item_id = ? AND d.status IN ('dispatched', 'delivered', 'failed') ORDER BY d.dispatch_date DESC, di.id DESC LIMIT 1", [$id]);
            $inv = $this->db->first("SELECT ii.id FROM sales_invoice_items ii JOIN sales_invoices i ON i.id = ii.invoice_id WHERE ii.order_item_id = ? AND i.status = 'posted' ORDER BY i.id DESC LIMIT 1", [$id]);
            $closed = $window > 0 && $last !== null && BusinessDate::today() > date('Y-m-d', strtotime($last['dispatch_date'] . ' +' . $window . ' days'));
            $out[$id] = ['item' => $oi, 'ordered' => Qty::fromDb($oi['quantity']), 'dispatched' => $dispatched, 'returned' => $returned,
                'eligible' => $closed ? 0 : max(0, $dispatched - $returned), 'window_closed' => $closed, 'last_dispatch' => $last['dispatch_date'] ?? null,
                'dispatch_item_id' => $last !== null ? (int) $last['id'] : null, 'invoice_item_id' => $inv !== null ? (int) $inv['id'] : null];
        }
        return $out;
    }

    /** @param array<string, mixed> $order */
    public function assertOrderReturnable(array $order): void
    {
        if (in_array($order['status'], ['draft', 'pending_confirmation', 'cancelled', 'rejected'], true)) {
            throw new DomainRuleException('Returns can only be requested for confirmed orders whose goods were dispatched.');
        }
        if (!$this->db->scalar('SELECT 1 FROM sales_order_items WHERE order_id = ? AND fulfilled_quantity > 0', [$order['id']])) {
            throw new DomainRuleException('Nothing has been dispatched on this order yet, so there is nothing to return.');
        }
    }

    // ================================================================ request

    /**
     * Create a return request (draft, or submitted at once with $data['submit']).
     * $data: reason_id, customer_comments, request_date, expected_return_date, pickup_method, warehouse_id, external_return_id,
     * idempotency_key, items[order_item_id] => [quantity, reason_id, notes].
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function create(array $order, array $data, array $user): int
    {
        $this->assertOrderReturnable($order);
        $key = trim((string) ($data['idempotency_key'] ?? ''));
        if ($key !== '' && ($existing = $this->db->scalar('SELECT id FROM sales_returns WHERE idempotency_key = ?', [mb_substr($key, 0, 64)]))) {
            return (int) $existing; // the same form was submitted twice
        }
        [$header, $lines] = $this->validate($order, $data, null);
        $id = $this->db->transaction(function () use ($order, $header, $lines, $user, $key): int {
            $this->lockOrder((int) $order['id']);
            $this->recheck($order, $lines, null);
            $id = $this->db->insert('sales_returns', $header + ['return_no' => $this->nextNumber(), 'order_id' => (int) $order['id'],
                'invoice_id' => $this->postedInvoice((int) $order['id']), 'customer_id' => $order['customer_id'], 'order_source' => (string) $order['order_source'],
                'platform_id' => $order['platform_id'], 'seller_account_id' => $order['seller_account_id'], 'gst_registration_id' => $order['gst_registration_id'],
                'status' => 'draft', 'idempotency_key' => $key !== '' ? mb_substr($key, 0, 64) : null, 'created_by' => (int) $user['id'], 'updated_by' => (int) $user['id'],
                'created_at' => now(), 'updated_at' => now()]);
            $this->writeLines($id, $lines);
            $this->statusLog($id, null, 'draft', 'Return request created', $user);
            return $id;
        });
        $r = $this->find($id);
        App::activity()->log('sales.return_created', "Created return {$r['return_no']} for order {$order['order_number']}", self::SUBJECT, $id, module: self::MODULE,
            newValues: self::auditView($r) + ['lines' => count($lines)], userId: (int) $user['id']);
        (new SalesOrderService($this->db))->activityLog((int) $order['id'], 'return_created', 'Return ' . $r['return_no'] . ' requested (' . count($lines) . ' line(s)).', $user);
        if (!empty($data['submit'])) {
            $this->submit($r, $user);
        }
        return $id;
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $data @param array<string, mixed> $user */
    public function update(array $ret, array $data, array $user): void
    {
        if ($ret['status'] !== 'draft') {
            throw new DomainRuleException('Only draft return requests can be edited.');
        }
        $order = (new SalesOrderService($this->db))->find((int) $ret['order_id']);
        [$header, $lines] = $this->validate($order, $data, (int) $ret['id']);
        $old = self::auditView($ret);
        $this->db->transaction(function () use ($ret, $order, $header, $lines, $user): void {
            $this->lockOrder((int) $order['id']);
            $this->recheck($order, $lines, (int) $ret['id']);
            $n = $this->db->execute("UPDATE sales_returns SET reason_id = ?, customer_comments = ?, request_date = ?, expected_return_date = ?, pickup_method = ?, warehouse_id = ?,
                external_return_id = ?, return_type = ?, items_taxable = ?, items_tax = ?, items_discount = ?, return_value = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = 'draft'",
                [$header['reason_id'], $header['customer_comments'], $header['request_date'], $header['expected_return_date'], $header['pickup_method'], $header['warehouse_id'],
                    $header['external_return_id'], $header['return_type'], $header['items_taxable'], $header['items_tax'], $header['items_discount'], $header['return_value'], (int) $user['id'], now(), $ret['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This return was changed by someone else. Please refresh.');
            }
            $this->db->execute('DELETE FROM sales_return_items WHERE return_id = ?', [$ret['id']]);
            $this->writeLines((int) $ret['id'], $lines);
        });
        App::activity()->log('sales.return_edited', "Edited draft return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            oldValues: $old, newValues: self::auditView($this->find((int) $ret['id'])), userId: (int) $user['id']);
    }

    /**
     * Submit a draft. The "sales_return" approval workflow decides: when it is active and a step applies to the
     * estimated return value, the return waits in Pending approval; otherwise it is Requested and a returns approver
     * approves or rejects it directly.
     * @param array<string, mixed> $ret @param array<string, mixed> $user
     */
    public function submit(array $ret, array $user): void
    {
        if ($ret['status'] !== 'draft') {
            throw new DomainRuleException('Only draft return requests can be submitted.');
        }
        $order = (new SalesOrderService($this->db))->find((int) $ret['order_id']);
        $lines = [];
        foreach ($this->items((int) $ret['id']) as $it) {
            $lines[(int) $it['order_item_id']] = ['quantity' => Qty::fromDb($it['quantity']), 'line_no' => (int) $it['line_no']];
        }
        $this->db->transaction(function () use ($ret, $order, $lines, $user): void {
            $this->lockOrder((int) $order['id']);
            $this->recheck($order, $lines, (int) $ret['id']);
            $this->transition($ret, 'requested', 'Submitted', $user);
        });
        $request = App::approvals()->submit('sales_return', self::SUBJECT, (int) $ret['id'], Money::fromDb($ret['return_value']) / 100, 'Sales return ' . $ret['return_no'], $user, self::MODULE . '.create');
        if ($request['status'] === 'pending') {
            $this->db->update('sales_returns', ['approval_request_id' => $request['id']], ['id' => $ret['id']]);
            $this->transition($this->find((int) $ret['id']), 'pending_approval', 'Waiting for the return approval workflow', $user, 'requested');
        }
        App::activity()->log('sales.return_submitted', "Submitted return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE, userId: (int) $user['id']);
    }

    /**
     * Approve. Requested returns are approved directly by a user with sales_returns.approve (not the requester while
     * self-approval is blocked); returns in the approval workflow are approved through the engine, step by step.
     * @param array<string, mixed> $ret @param array<string, mixed> $user
     */
    public function approve(array $ret, array $user, ?string $comment = null): void
    {
        if ($ret['status'] === 'pending_approval' && $ret['approval_request_id'] !== null) {
            App::approvals()->approve((int) $ret['approval_request_id'], $user, $comment);
            return;
        }
        if ($ret['status'] !== 'requested') {
            throw new DomainRuleException('Only requested returns can be approved.');
        }
        $this->assertNotOwn($ret, $user);
        $this->db->transaction(function () use ($ret, $user, $comment): void {
            $this->db->update('sales_returns', ['approved_by' => (int) $user['id'], 'approved_at' => now()], ['id' => $ret['id']]);
            $this->transition($ret, 'approved', $comment ?: 'Approved', $user);
        });
        App::activity()->log('sales.return_approved', "Approved return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            newValues: ['comment' => $comment], userId: (int) $user['id']);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function reject(array $ret, array $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for rejecting the return.');
        }
        if ($ret['status'] === 'pending_approval' && $ret['approval_request_id'] !== null) {
            App::approvals()->reject((int) $ret['approval_request_id'], $user, $reason);
            return;
        }
        if ($ret['status'] !== 'requested') {
            throw new DomainRuleException('Only requested returns can be rejected.');
        }
        $this->assertNotOwn($ret, $user);
        $this->db->transaction(function () use ($ret, $user, $reason): void {
            $this->db->update('sales_returns', ['rejection_reason' => mb_substr($reason, 0, 500)], ['id' => $ret['id']]);
            $this->transition($ret, 'rejected', $reason, $user);
        });
        App::activity()->log('sales.return_rejected', "Rejected return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE, newValues: ['reason' => $reason], userId: (int) $user['id']);
    }

    /** Approval engine decisions (return approval and restock approval). @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $last = $this->db->first('SELECT * FROM approval_actions WHERE request_id = ? ORDER BY id DESC LIMIT 1', [$request['id']]);
        $by = $last !== null ? $this->db->first('SELECT * FROM users WHERE id = ?', [$last['acted_by']]) : null;
        if ($request['subject_type'] === self::SUBJECT_RESTOCK) {
            $ins = $this->inspection((int) $request['subject_id']);
            if ($ins === null || $ins['restock_status'] !== 'pending_approval') {
                return;
            }
            if ($status === 'approved') {
                $this->postRestock($ins, $by ?? ['id' => $request['requested_by']]);
            } else {
                $this->db->update('sales_return_inspections', ['restock_status' => 'rejected', 'restock_request_id' => null, 'updated_at' => now()], ['id' => $ins['id']]);
                $this->note((int) $ins['return_id'], 'Restocking of ' . $ins['inspection_no'] . ' rejected: ' . ($last['comment'] ?? 'no reason given'), $by);
            }
            return;
        }
        $ret = $this->find((int) $request['subject_id']);
        if ($ret === null || $ret['status'] !== 'pending_approval') {
            return;
        }
        if ($status === 'approved') {
            $this->db->update('sales_returns', ['approved_by' => $by['id'] ?? null, 'approved_at' => now(), 'approval_request_id' => null], ['id' => $ret['id']]);
            $this->transition($ret, 'approved', 'Approved through the approval workflow', $by);
        } elseif ($status === 'rejected') {
            $this->db->update('sales_returns', ['rejection_reason' => mb_substr((string) ($last['comment'] ?? 'Rejected'), 0, 500), 'approval_request_id' => null], ['id' => $ret['id']]);
            $this->transition($ret, 'rejected', (string) ($last['comment'] ?? 'Rejected in the approval workflow'), $by);
        }
        App::activity()->log('sales.return_' . ($status === 'approved' ? 'approved' : 'rejected'), ucfirst($status) . " return {$ret['return_no']} (approval workflow)", self::SUBJECT,
            (int) $ret['id'], module: self::MODULE, userId: isset($by['id']) ? (int) $by['id'] : null);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function cancel(array $ret, array $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for cancelling.');
        }
        if (!in_array('cancelled', self::TRANSITIONS[$ret['status']], true)) {
            throw new DomainRuleException('A return can be cancelled only before any goods are received.');
        }
        $this->db->transaction(function () use ($ret, $user, $reason): void {
            if ($ret['approval_request_id'] !== null) {
                $req = $this->db->first('SELECT * FROM approval_requests WHERE id = ?', [$ret['approval_request_id']]);
                if ($req !== null && $req['status'] === 'pending') {
                    $this->db->update('approval_requests', ['status' => 'cancelled', 'completed_at' => now(), 'updated_at' => now()], ['id' => $req['id']]);
                    $this->db->insert('approval_actions', ['request_id' => $req['id'], 'step_order' => null, 'action' => 'cancelled', 'acted_by' => (int) $user['id'], 'comment' => mb_substr($reason, 0, 500), 'created_at' => now()]);
                }
            }
            $this->db->execute("UPDATE sales_return_pickups SET status = 'cancelled', active_key = NULL, updated_by = ?, updated_at = ? WHERE return_id = ? AND status <> 'cancelled'", [(int) $user['id'], now(), $ret['id']]);
            $this->db->update('sales_returns', ['cancel_reason' => mb_substr($reason, 0, 500), 'approval_request_id' => null], ['id' => $ret['id']]);
            $this->transition($ret, 'cancelled', $reason, $user);
        });
        App::activity()->log('sales.return_cancelled', "Cancelled return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE, newValues: ['reason' => $reason], userId: (int) $user['id']);
    }

    // ================================================================ pickup

    /**
     * Schedule (or re-schedule) the pickup. Manual only: the carrier, tracking number and dates are typed in —
     * no courier is booked and nothing is tracked automatically.
     * @param array<string, mixed> $ret @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function schedulePickup(array $ret, array $data, array $user): void
    {
        if (!in_array($ret['status'], ['approved', 'pickup_scheduled'], true)) {
            throw new DomainRuleException('A pickup is scheduled after the return is approved and before the goods are on their way.');
        }
        $method = (string) ($data['pickup_method'] ?? $ret['pickup_method']);
        if (!isset(self::PICKUP_METHODS[$method])) {
            throw ValidationException::withMessage('pickup_method', 'Choose how the goods come back.');
        }
        $provider = (int) ($data['provider_id'] ?? 0) ?: null;
        if ($provider !== null && !$this->db->scalar("SELECT 1 FROM sales_shipping_providers WHERE id = ? AND status = 'active'", [$provider])) {
            throw ValidationException::withMessage('provider_id', 'Choose an active shipping provider.');
        }
        $carrier = mb_substr(trim((string) ($data['carrier_name'] ?? '')), 0, 100);
        $tracking = mb_substr(trim((string) ($data['tracking_number'] ?? '')), 0, 100);
        if ($tracking !== '' && !preg_match('/^[A-Za-z0-9\-\/ ]{3,100}$/', $tracking)) {
            throw ValidationException::withMessage('tracking_number', 'Use letters, digits, - and / only.');
        }
        $pickupDate = trim((string) ($data['pickup_date'] ?? ''));
        $expected = trim((string) ($data['expected_delivery_date'] ?? ''));
        foreach (['pickup_date' => $pickupDate, 'expected_delivery_date' => $expected] as $k => $v) {
            if ($v !== '' && (!BusinessDate::isValid($v) || $v < $ret['request_date'])) {
                throw ValidationException::withMessage($k, 'Enter a valid date on or after the request date.');
            }
        }
        if ($pickupDate !== '' && $expected !== '' && $expected < $pickupDate) {
            throw ValidationException::withMessage('expected_delivery_date', 'The expected delivery cannot be before the pickup.');
        }
        $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 500);
        $row = ['pickup_method' => $method, 'provider_id' => $provider, 'carrier_name' => $carrier !== '' ? $carrier : null, 'tracking_number' => $tracking !== '' ? $tracking : null,
            'pickup_date' => $pickupDate !== '' ? $pickupDate : null, 'expected_delivery_date' => $expected !== '' ? $expected : null, 'notes' => $notes !== '' ? $notes : null,
            'updated_by' => (int) $user['id'], 'updated_at' => now()];
        $this->db->transaction(function () use ($ret, $row, $user, $method): void {
            $current = $this->db->first("SELECT * FROM sales_return_pickups WHERE return_id = ? AND status = 'scheduled'", [$ret['id']]);
            if ($current !== null) {
                $this->db->update('sales_return_pickups', $row, ['id' => $current['id']]);
            } else {
                $this->db->insert('sales_return_pickups', $row + ['return_id' => (int) $ret['id'], 'status' => 'scheduled', 'active_key' => (int) $ret['id'],
                    'created_by' => (int) $user['id'], 'created_at' => now()]);
            }
            $this->db->update('sales_returns', ['pickup_method' => $method, 'expected_return_date' => $row['expected_delivery_date'] ?? $ret['expected_return_date']], ['id' => $ret['id']]);
            if ($ret['status'] === 'approved') {
                $this->transition($ret, 'pickup_scheduled', self::PICKUP_METHODS[$method] . ($row['tracking_number'] ? ' · ' . $row['tracking_number'] : ''), $user);
            } else {
                $this->note((int) $ret['id'], 'Pickup details updated' . ($row['tracking_number'] ? ' (tracking ' . $row['tracking_number'] . ')' : ''), $user);
            }
        });
        App::activity()->log('sales.return_pickup_scheduled', "Pickup scheduled for return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            newValues: array_intersect_key($row, array_flip(['pickup_method', 'provider_id', 'carrier_name', 'tracking_number', 'pickup_date', 'expected_delivery_date'])), userId: (int) $user['id']);
    }

    /** The goods were picked up and are on their way. @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function markInTransit(array $ret, array $user, string $date = ''): void
    {
        if ($ret['status'] !== 'pickup_scheduled') {
            throw new DomainRuleException('Only a scheduled pickup can be marked as picked up.');
        }
        $date = $date !== '' ? $date : BusinessDate::today();
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $ret['request_date']) {
            throw ValidationException::withMessage('picked_up_date', 'Enter the pickup date (not in the future, not before the request).');
        }
        $this->db->transaction(function () use ($ret, $user, $date): void {
            $this->db->execute("UPDATE sales_return_pickups SET status = 'in_transit', picked_up_at = ?, pickup_date = COALESCE(pickup_date, ?), updated_by = ?, updated_at = ? WHERE return_id = ? AND status = 'scheduled'",
                [$date . ' 00:00:00', $date, (int) $user['id'], now(), $ret['id']]);
            $this->transition($ret, 'in_transit', 'Picked up on ' . $date, $user);
        });
        App::activity()->log('sales.return_in_transit', "Return {$ret['return_no']} picked up", self::SUBJECT, (int) $ret['id'], module: self::MODULE, userId: (int) $user['id']);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function cancelPickup(array $ret, array $user, string $reason): void
    {
        if ($ret['status'] !== 'pickup_scheduled') {
            throw new DomainRuleException('Only a scheduled pickup can be cancelled.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason.');
        }
        $this->db->transaction(function () use ($ret, $user, $reason): void {
            $this->db->execute("UPDATE sales_return_pickups SET status = 'cancelled', active_key = NULL, updated_by = ?, updated_at = ? WHERE return_id = ? AND status = 'scheduled'", [(int) $user['id'], now(), $ret['id']]);
            $this->transition($ret, 'approved', 'Pickup cancelled: ' . $reason, $user);
        });
    }

    // ================================================================ receiving

    /**
     * Record goods received at a warehouse. No stock is posted here: received goods wait for inspection.
     * $data: warehouse_id, received_date, package_condition, notes, items[return_item_id] => [quantity, batch_no, serial_numbers, notes].
     * @param array<string, mixed> $ret @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function receive(array $ret, array $data, array $user): int
    {
        if (!in_array($ret['status'], self::RECEIVABLE, true)) {
            throw new DomainRuleException('Goods can be received once the return is approved.');
        }
        $wh = (new WarehouseService($this->db))->find((int) ($data['warehouse_id'] ?? $ret['warehouse_id'] ?? 0));
        if ($wh === null) {
            throw ValidationException::withMessage('warehouse_id', 'Choose the receiving warehouse.');
        }
        try {
            WarehouseService::assertUsable($wh);
        } catch (DomainRuleException $e) {
            throw ValidationException::withMessage('warehouse_id', $e->getMessage());
        }
        $date = trim((string) ($data['received_date'] ?? ''));
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $ret['request_date']) {
            throw ValidationException::withMessage('received_date', 'Enter the receiving date (not in the future, not before the request).');
        }
        $cond = (string) ($data['package_condition'] ?? 'intact');
        if (!isset(self::PACKAGE_CONDITIONS[$cond])) {
            throw ValidationException::withMessage('package_condition', 'Choose the package condition.');
        }
        $pis = new ProductInventoryService($this->db);
        $lines = [];
        foreach ($this->items((int) $ret['id']) as $it) {
            $in = (array) (($data['items'] ?? [])[$it['id']] ?? []);
            $raw = trim((string) ($in['quantity'] ?? ''));
            if ($raw === '' || $raw === '0') {
                continue;
            }
            $q = Qty::parse($raw);
            $left = Qty::fromDb($it['quantity']) - Qty::fromDb($it['received_quantity']);
            if ($q === null || $q <= 0) {
                throw ValidationException::withMessage("items.{$it['id']}.quantity", "Line {$it['line_no']}: enter the quantity received.");
            }
            if ($q > $left) {
                throw ValidationException::withMessage("items.{$it['id']}.quantity", "Line {$it['line_no']}: only " . Qty::format($left) . ' still expected on this return.');
            }
            $serials = StockLineService::serialList((string) ($in['serial_numbers'] ?? ''));
            $batch = mb_substr(trim((string) ($in['batch_no'] ?? '')), 0, 60);
            if ((int) $it['tracks_inventory']) {
                $cfg = $pis->config((int) $it['product_id']);
                if ($cfg['serial_tracking'] && count($serials) * Qty::SCALE !== $q) {
                    throw ValidationException::withMessage("items.{$it['id']}.serial_numbers", "Line {$it['line_no']}: list the " . Qty::format($q) . ' serial numbers received.');
                }
                if ($cfg['batch_tracking'] && $batch === '') {
                    throw ValidationException::withMessage("items.{$it['id']}.batch_no", "Line {$it['line_no']}: enter the batch number on the returned goods.");
                }
            }
            $lines[(int) $it['id']] = ['quantity' => $q, 'batch_no' => $batch !== '' ? $batch : null, 'serials' => $serials, 'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 255) ?: null, 'item' => $it];
        }
        if ($lines === []) {
            throw ValidationException::withMessage('items', 'Enter the quantity received for at least one line.');
        }
        $id = $this->db->transaction(function () use ($ret, $wh, $date, $cond, $data, $lines, $user): int {
            $fresh = $this->lockReturn((int) $ret['id'], $ret['status']);
            foreach ($lines as $itemId => $l) {
                $n = $this->db->execute('UPDATE sales_return_items SET received_quantity = received_quantity + ? WHERE id = ? AND received_quantity + ? <= quantity',
                    [Qty::toDb($l['quantity']), $itemId, Qty::toDb($l['quantity'])]);
                if ($n !== 1) {
                    throw new DomainRuleException("Line {$l['item']['line_no']}: more than requested would be received — someone else recorded a receipt. Please refresh.");
                }
            }
            $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 500);
            $id = $this->db->insert('sales_return_receipts', ['receipt_no' => $this->nextRef('sales_return_receipts', 'receipt_no', 'RRC'), 'return_id' => (int) $ret['id'], 'warehouse_id' => (int) $wh['id'],
                'received_date' => $date, 'received_by' => (int) $user['id'], 'package_condition' => $cond, 'notes' => $notes !== '' ? $notes : null,
                'created_by' => (int) $user['id'], 'updated_by' => (int) $user['id'], 'created_at' => now(), 'updated_at' => now()]);
            foreach ($lines as $itemId => $l) {
                $this->db->insert('sales_return_receipt_items', ['receipt_id' => $id, 'return_item_id' => $itemId, 'quantity' => Qty::toDb($l['quantity']), 'batch_no' => $l['batch_no'],
                    'serial_numbers' => $l['serials'] !== [] ? implode("\n", $l['serials']) : null, 'notes' => $l['notes']]);
            }
            $this->db->execute("UPDATE sales_return_pickups SET status = 'delivered', active_key = NULL, updated_at = ? WHERE return_id = ? AND status IN ('scheduled', 'in_transit')", [now(), $ret['id']]);
            if ($fresh['warehouse_id'] === null) {
                $this->db->update('sales_returns', ['warehouse_id' => (int) $wh['id']], ['id' => $ret['id']]);
            }
            if ($fresh['status'] !== 'received') {
                $this->transition($fresh, 'received', 'Received at ' . $wh['code'] . ' (' . self::PACKAGE_CONDITIONS[$cond] . ')', $user);
            } else {
                $this->note((int) $ret['id'], 'Further goods received at ' . $wh['code'], $user);
            }
            return $id;
        });
        $rc = $this->receipt($id);
        App::activity()->log('sales.return_received', "Received {$rc['receipt_no']} for return {$ret['return_no']} at {$wh['code']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            newValues: ['receipt' => $rc['receipt_no'], 'warehouse' => $wh['code'], 'date' => $date, 'lines' => count($lines), 'package' => $cond], userId: (int) $user['id']);
        return $id;
    }

    // ================================================================ inspection

    /**
     * Save (draft) or complete the inspection of one receipt.
     * $data: inspection_date, notes, quarantine_location_id, damaged_location_id, defective_location_id,
     * items[receipt_item_id][outcome] => [quantity, serial_numbers, notes].
     * Completing it posts the Phase 7 customer-return document (sellable → quarantine, damaged kinds → damaged, rejected → not taken into stock).
     * @param array<string, mixed> $ret @param array<string, mixed> $receipt @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function saveInspection(array $ret, array $receipt, array $data, array $user, bool $complete): int
    {
        if ((int) $receipt['return_id'] !== (int) $ret['id']) {
            throw new HttpException(404, 'Receipt not found.');
        }
        if (!in_array($ret['status'], ['received', 'under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection'], true)) {
            throw new DomainRuleException('Goods are inspected after they are received.');
        }
        $existing = $this->db->first("SELECT * FROM sales_return_inspections WHERE receipt_id = ? AND status <> 'reversed'", [$receipt['id']]);
        if ($existing !== null && $existing['status'] === 'completed') {
            throw new DomainRuleException('This receipt has already been inspected.');
        }
        $date = trim((string) ($data['inspection_date'] ?? ''));
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $receipt['received_date']) {
            throw ValidationException::withMessage('inspection_date', 'Enter the inspection date (not in the future, not before the goods were received).');
        }
        $locs = [];
        foreach (['quarantine_location_id', 'damaged_location_id', 'defective_location_id'] as $k) {
            $locs[$k] = (int) ($data[$k] ?? 0) ?: null;
            if ($locs[$k] !== null && !$this->db->scalar("SELECT 1 FROM warehouse_locations WHERE id = ? AND warehouse_id = ? AND status = 'active'", [$locs[$k], $receipt['warehouse_id']])) {
                throw ValidationException::withMessage($k, 'Choose an active location of ' . $receipt['warehouse_code'] . '.');
            }
        }
        $pis = new ProductInventoryService($this->db);
        $usesLocations = (int) $this->db->scalar('SELECT uses_locations FROM warehouses WHERE id = ?', [$receipt['warehouse_id']]) === 1;
        $rows = [];
        $complete_ok = true;
        foreach ($this->receiptItems((int) $receipt['id']) as $rx) {
            $in = (array) (($data['items'] ?? [])[$rx['id']] ?? []);
            $received = Qty::fromDb($rx['quantity']);
            $receivedSerials = StockLineService::serialList((string) ($rx['serial_numbers'] ?? ''));
            $serialTracked = (int) $rx['tracks_inventory'] && $pis->config((int) $rx['product_id'])['serial_tracking'];
            $sum = 0;
            $used = [];
            foreach (self::OUTCOMES as $outcome => [$label, $state]) {
                $o = (array) ($in[$outcome] ?? []);
                $raw = trim((string) ($o['quantity'] ?? ''));
                if ($raw === '' || $raw === '0') {
                    continue;
                }
                $q = Qty::parse($raw);
                if ($q === null || $q <= 0) {
                    throw ValidationException::withMessage("items.{$rx['id']}.{$outcome}.quantity", "Line {$rx['line_no']}: enter a valid {$label} quantity.");
                }
                $serials = $serialTracked ? StockLineService::serialList((string) ($o['serial_numbers'] ?? '')) : [];
                if ($serialTracked) {
                    if (count($serials) * Qty::SCALE !== $q) {
                        throw ValidationException::withMessage("items.{$rx['id']}.{$outcome}.serial_numbers", "Line {$rx['line_no']}: list the " . Qty::format($q) . " serial numbers that are {$label}.");
                    }
                    foreach ($serials as $s) {
                        if (!in_array($s, $receivedSerials, true) || isset($used[$s])) {
                            throw ValidationException::withMessage("items.{$rx['id']}.{$outcome}.serial_numbers", "Line {$rx['line_no']}: serial {$s} was not received on this receipt or is listed twice.");
                        }
                        $used[$s] = true;
                    }
                }
                $notes = mb_substr(trim((string) ($o['notes'] ?? '')), 0, 500);
                if ($outcome === 'rejected' && $notes === '' && $complete) {
                    throw ValidationException::withMessage("items.{$rx['id']}.rejected.notes", "Line {$rx['line_no']}: explain why the goods are rejected.");
                }
                $sum += $q;
                $loc = match ($outcome) {
                    'defective' => $locs['defective_location_id'] ?? $locs['damaged_location_id'],
                    'damaged', 'missing_parts', 'non_resellable' => $locs['damaged_location_id'],
                    // Rejected goods are only recorded on the stock document (never stocked); a location satisfies its line check.
                    'rejected' => $locs['quarantine_location_id'] ?? $locs['damaged_location_id'] ?? $locs['defective_location_id'],
                    default => $locs['quarantine_location_id'],
                };
                if ($complete && $usesLocations && (int) $rx['tracks_inventory'] && $loc === null) {
                    $field = $state === 'quarantine' ? 'quarantine_location_id' : ($outcome === 'defective' ? 'defective_location_id' : 'damaged_location_id');
                    throw ValidationException::withMessage($outcome === 'rejected' ? 'quarantine_location_id' : $field, $receipt['warehouse_code'] . ' keeps stock by location — choose where ' . strtolower($label) . ' goods are put.');
                }
                $rows[] = ['receipt_item_id' => (int) $rx['id'], 'return_item_id' => (int) $rx['return_item_id'], 'outcome' => $outcome, 'quantity' => $q, 'serials' => $serials,
                    'stock_state' => (int) $rx['tracks_inventory'] ? $state : null, 'location_id' => (int) $rx['tracks_inventory'] ? $loc : null, 'notes' => $notes !== '' ? $notes : null, 'rx' => $rx];
            }
            if ($sum > $received) {
                throw ValidationException::withMessage("items.{$rx['id']}", "Line {$rx['line_no']}: " . Qty::format($sum) . ' inspected but only ' . Qty::format($received) . ' received.');
            }
            if ($sum !== $received) {
                $complete_ok = false;
                if ($complete) {
                    throw ValidationException::withMessage("items.{$rx['id']}", "Line {$rx['line_no']}: classify all " . Qty::format($received) . ' received (' . Qty::format($sum) . ' so far).');
                }
            }
        }
        if ($rows === [] && $complete) {
            throw ValidationException::withMessage('items', 'Classify the received goods.');
        }
        $notes = mb_substr(trim((string) ($data['notes'] ?? '')), 0, 5000);
        $id = $this->db->transaction(function () use ($ret, $receipt, $existing, $date, $locs, $rows, $notes, $user, $complete): int {
            $fresh = $this->lockReturn((int) $ret['id'], $ret['status']);
            $header = ['inspection_date' => $date, 'inspector_id' => (int) $user['id'], 'notes' => $notes !== '' ? $notes : null, 'updated_by' => (int) $user['id'], 'updated_at' => now()] + $locs;
            if ($existing === null) {
                try {
                    $id = $this->db->insert('sales_return_inspections', $header + ['inspection_no' => $this->nextRef('sales_return_inspections', 'inspection_no', 'RIN'), 'return_id' => (int) $ret['id'],
                        'receipt_id' => (int) $receipt['id'], 'active_key' => (int) $receipt['id'], 'status' => 'draft', 'created_by' => (int) $user['id'], 'created_at' => now()]);
                } catch (\PDOException) {
                    throw new DomainRuleException('This receipt is already being inspected. Please refresh.');
                }
            } else {
                $id = (int) $existing['id'];
                $this->db->update('sales_return_inspections', $header, ['id' => $id]);
                $this->db->execute('DELETE FROM sales_return_inspection_items WHERE inspection_id = ?', [$id]);
            }
            foreach ($rows as $r) {
                $this->db->insert('sales_return_inspection_items', ['inspection_id' => $id, 'receipt_item_id' => $r['receipt_item_id'], 'return_item_id' => $r['return_item_id'],
                    'outcome' => $r['outcome'], 'quantity' => Qty::toDb($r['quantity']), 'serial_numbers' => $r['serials'] !== [] ? implode("\n", $r['serials']) : null,
                    'stock_state' => $r['stock_state'], 'location_id' => $r['location_id'], 'notes' => $r['notes']]);
            }
            if (!$complete) {
                if ($fresh['status'] !== 'under_inspection') {
                    $this->transition($fresh, 'under_inspection', 'Inspection of ' . $receipt['receipt_no'] . ' started', $user);
                }
                return $id;
            }
            $this->completeInspection($fresh, $this->inspection($id), $user);
            return $id;
        });
        $ins = $this->inspection($id);
        App::activity()->log($complete ? 'sales.return_inspected' : 'sales.return_inspection_saved', ($complete ? 'Completed' : 'Saved') . " inspection {$ins['inspection_no']} of return {$ret['return_no']}",
            self::SUBJECT, (int) $ret['id'], module: self::MODULE, newValues: ['inspection' => $ins['inspection_no'], 'receipt' => $receipt['receipt_no'], 'lines' => count($rows),
                'stock_document' => $ins['inventory_entry_id'], 'outcomes' => array_count_values(array_column($rows, 'outcome'))], userId: (int) $user['id']);
        return $id;
    }

    /**
     * Inside the caller's transaction: mark the inspection completed exactly once, post the customer-return stock
     * document through the Phase 7 entry service and update the return quantities and status.
     * @param array<string, mixed> $ret @param array<string, mixed> $ins @param array<string, mixed> $user
     */
    private function completeInspection(array $ret, array $ins, array $user): void
    {
        $n = $this->db->execute("UPDATE sales_return_inspections SET status = 'completed', completed_by = ?, completed_at = ?, updated_at = ? WHERE id = ? AND status = 'draft'",
            [(int) $user['id'], now(), now(), $ins['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('This inspection has already been completed.');
        }
        $pis = new ProductInventoryService($this->db);
        $lines = [];
        $map = [];
        foreach ($this->inspectionItems((int) $ins['id']) as $ii) {
            $ri = $this->db->first('SELECT * FROM sales_return_items WHERE id = ?', [$ii['return_item_id']]);
            if (!(int) $ri['tracks_inventory']) {
                continue;
            }
            $rx = $this->db->first('SELECT * FROM sales_return_receipt_items WHERE id = ?', [$ii['receipt_item_id']]);
            $cfg = $pis->config((int) $ri['product_id']);
            $lines[] = ['product_id' => (int) $ri['product_id'], 'variant_id' => $cfg['track_level'] === 'variant' ? $ri['variant_id'] : null, 'quantity' => Qty::toInput(Qty::fromDb($ii['quantity'])),
                'return_condition' => self::OUTCOMES[$ii['outcome']][2], 'location_id' => $ii['location_id'], 'batch_no' => $rx['batch_no'] ?? '',
                'serial_numbers' => (string) ($ii['serial_numbers'] ?? ''), 'unit_cost' => $this->originalUnitCost($ri), 'notes' => mb_substr(self::OUTCOMES[$ii['outcome']][0] . ($ii['notes'] ? ': ' . $ii['notes'] : ''), 0, 255)];
            $map[count($lines)] = (int) $ii['id'];
        }
        $entryId = null;
        if ($lines !== []) {
            $order = $this->db->first('SELECT order_number FROM sales_orders WHERE id = ?', [$ret['order_id']]);
            $entries = new EntryService($this->db);
            $entryId = $entries->postFromSource(['entry_type' => 'customer_return', 'warehouse_id' => (int) $ins['warehouse_id'], 'entry_date' => (string) $ins['inspection_date'],
                'source_reference' => $ret['return_no'], 'reason' => 'Customer return ' . $ret['return_no'] . ' of order ' . $order['order_number'],
                'notes' => 'Posted by inspection ' . $ins['inspection_no'] . ' (receipt ' . $ins['receipt_no'] . ')', 'lines' => $lines],
                $user, 'customer_return', (int) $ins['id'], 'Approved through return inspection ' . $ins['inspection_no'], [], 'inward');
            foreach ($entries->lines($entryId) as $l) {
                if (isset($map[(int) $l['line_no']])) {
                    $this->db->update('sales_return_inspection_items', ['entry_item_id' => $l['id']], ['id' => $map[(int) $l['line_no']]]);
                }
            }
            $this->db->update('sales_return_inspections', ['inventory_entry_id' => $entryId], ['id' => $ins['id']]);
        }
        $this->applyInspectionTotals((int) $ins['id'], 1);
        $this->note((int) $ret['id'], 'Inspection ' . $ins['inspection_no'] . ' completed' . ($entryId !== null ? ' — stock document ' . $this->db->scalar('SELECT entry_no FROM inventory_entries WHERE id = ?', [$entryId]) . ' posted (sellable goods in quarantine until restocked).' : ' — no stock-tracked goods.'), $user);
        $this->syncAfterInspection((int) $ret['id'], $user);
    }

    /** Add (+1) or remove (−1) an inspection's quantities on the return lines. */
    private function applyInspectionTotals(int $inspectionId, int $sign): void
    {
        foreach ($this->inspectionItems($inspectionId) as $ii) {
            $q = Qty::fromDb($ii['quantity']) * $sign;
            $damaged = self::OUTCOMES[$ii['outcome']][3];
            $col = $ii['outcome'] === 'rejected' ? 'rejected_quantity' : 'accepted_quantity';
            $this->db->execute("UPDATE sales_return_items SET {$col} = {$col} + ?" . ($damaged ? ', damaged_quantity = damaged_quantity + ?' : '') . ' WHERE id = ?',
                $damaged ? [Qty::toDb($q), Qty::toDb($q), $ii['return_item_id']] : [Qty::toDb($q), $ii['return_item_id']]);
        }
    }

    /** After an inspection: once every receipt is inspected the return is accepted, partially accepted or rejected. */
    private function syncAfterInspection(int $returnId, array $user): void
    {
        $ret = $this->find($returnId);
        $pending = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_return_receipts rc WHERE rc.return_id = ? AND NOT EXISTS
            (SELECT 1 FROM sales_return_inspections ins WHERE ins.receipt_id = rc.id AND ins.status = 'completed')", [$returnId]);
        if ($pending > 0) {
            if (!in_array($ret['status'], ['received', 'under_inspection'], true)) {
                $this->transition($ret, 'received', 'More received goods wait for inspection', $user);
            }
            return;
        }
        $t = $this->db->first('SELECT SUM(quantity) AS q, SUM(accepted_quantity) AS a FROM sales_return_items WHERE return_id = ?', [$returnId]);
        $requested = Qty::fromDb($t['q'] ?? 0);
        $accepted = Qty::fromDb($t['a'] ?? 0);
        $to = $accepted === 0 ? 'rejected_after_inspection' : ($accepted >= $requested ? 'accepted' : 'partially_accepted');
        if ($ret['status'] !== $to) {
            $this->transition($ret, $to, Qty::format($accepted) . ' of ' . Qty::format($requested) . ' accepted', $user);
        }
    }

    /**
     * Reverse a completed inspection: its stock document is reversed through the Phase 7 entry service (the
     * movements get opposite movements — nothing is deleted) and the receipt can be inspected again.
     * @param array<string, mixed> $ret @param array<string, mixed> $ins @param array<string, mixed> $user
     */
    public function reverseInspection(array $ret, array $ins, array $user, string $reason): void
    {
        if ((int) $ins['return_id'] !== (int) $ret['id'] || $ins['status'] !== 'completed') {
            throw new DomainRuleException('Only a completed inspection can be reversed.');
        }
        if ($ret['status'] === 'completed') {
            throw new DomainRuleException('The return is completed; its inspections can no longer be reversed.');
        }
        if (in_array($ins['restock_status'], ['restocked', 'pending_approval'], true)) {
            throw new DomainRuleException('Goods from this inspection have been restocked (or restocking is waiting for approval). Reverse the restock in Inventory first.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for the reversal.');
        }
        $this->db->transaction(function () use ($ret, $ins, $user, $reason): void {
            $this->lockReturn((int) $ret['id'], $ret['status']);
            $n = $this->db->execute("UPDATE sales_return_inspections SET status = 'reversed', active_key = NULL, reversed_by = ?, reversed_at = ?, reversal_reason = ?, updated_at = ? WHERE id = ? AND status = 'completed'",
                [(int) $user['id'], now(), mb_substr($reason, 0, 500), now(), $ins['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This inspection has already been reversed.');
            }
            if ($ins['inventory_entry_id'] !== null) {
                $entries = new EntryService($this->db);
                $entries->reverse($entries->find((int) $ins['inventory_entry_id']), 'Return inspection ' . $ins['inspection_no'] . ' reversed: ' . $reason, $user);
            }
            $this->applyInspectionTotals((int) $ins['id'], -1);
            $fresh = $this->find((int) $ret['id']);
            if ($fresh['status'] !== 'received') {
                $this->transition($fresh, 'received', 'Inspection ' . $ins['inspection_no'] . ' reversed: ' . $reason, $user);
            }
        });
        App::activity()->log('sales.return_inspection_reversed', "Reversed inspection {$ins['inspection_no']} of return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            oldValues: ['status' => 'completed', 'stock_document' => $ins['inventory_entry_id']], newValues: ['status' => 'reversed', 'reason' => $reason], userId: (int) $user['id']);
    }

    // ================================================================ restocking

    /** Sellable quantity of an inspection still waiting in quarantine. */
    public function restockable(int $inspectionId): int
    {
        return Qty::fromDb($this->db->scalar("SELECT COALESCE(SUM(quantity - restocked_quantity), 0) FROM sales_return_inspection_items WHERE inspection_id = ? AND outcome = 'sellable' AND stock_state IS NOT NULL", [$inspectionId]));
    }

    /**
     * Ask to move an inspection's sellable goods from quarantine into available stock. When the
     * "sales_return_restock" workflow is active and a step applies (stock value), it waits for approval; otherwise
     * the user's restock permission is the authorisation and the stock moves at once.
     * @param array<string, mixed> $ret @param array<string, mixed> $ins @param array<string, mixed> $user
     */
    public function requestRestock(array $ret, array $ins, array $user): void
    {
        if ((int) $ins['return_id'] !== (int) $ret['id'] || $ins['status'] !== 'completed') {
            throw new DomainRuleException('Goods are restocked after their inspection is completed.');
        }
        if ($ret['status'] === 'completed' || $ret['status'] === 'cancelled') {
            throw new DomainRuleException('This return is closed.');
        }
        if (!in_array($ins['restock_status'], ['none', 'rejected'], true)) {
            throw new DomainRuleException($ins['restock_status'] === 'restocked' ? 'These goods have already been restocked.' : 'Restocking is already waiting for approval.');
        }
        $qty = $this->restockable((int) $ins['id']);
        if ($qty <= 0) {
            throw new DomainRuleException('There are no sellable goods on this inspection to restock.');
        }
        $value = $this->db->scalar("SELECT COALESCE(SUM(ei.total_cost), 0) FROM sales_return_inspection_items ii JOIN inventory_entry_items ei ON ei.id = ii.entry_item_id
            WHERE ii.inspection_id = ? AND ii.outcome = 'sellable'", [$ins['id']]);
        // The engine notifies listeners of an immediate approval too; the inspection only listens while it is pending_approval.
        $request = App::approvals()->submit('sales_return_restock', self::SUBJECT_RESTOCK, (int) $ins['id'], Money::fromDb($value) / 100, 'Restock returned goods ' . $ins['inspection_no'] . ' (' . $ret['return_no'] . ')', $user, self::MODULE . '.restock');
        if ($request['status'] === 'approved') {
            $this->postRestock($this->inspection((int) $ins['id']), $user);
        } else {
            $this->db->update('sales_return_inspections', ['restock_status' => 'pending_approval', 'restock_request_id' => $request['id'], 'updated_at' => now()], ['id' => $ins['id']]);
            $this->note((int) $ret['id'], 'Restocking of ' . $ins['inspection_no'] . ' (' . Qty::format($qty) . ') sent for approval.', $user);
        }
    }

    /**
     * Post the restock exactly once: a Phase 7 condition-change adjustment (quarantine → sellable) linked to the
     * inspection. @param array<string, mixed> $ins @param array<string, mixed> $actor
     */
    private function postRestock(array $ins, array $actor): void
    {
        $this->db->transaction(function () use ($ins, $actor): void {
            $n = $this->db->execute("UPDATE sales_return_inspections SET restock_status = 'restocked', restock_request_id = NULL, updated_at = ? WHERE id = ? AND restock_status IN ('none', 'pending_approval', 'rejected')",
                [now(), $ins['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('These goods have already been restocked.');
            }
            $pis = new ProductInventoryService($this->db);
            $lines = [];
            $rows = $this->db->select("SELECT ii.*, ri.product_id, ri.variant_id, ei.batch_id FROM sales_return_inspection_items ii JOIN sales_return_items ri ON ri.id = ii.return_item_id
                LEFT JOIN inventory_entry_items ei ON ei.id = ii.entry_item_id WHERE ii.inspection_id = ? AND ii.outcome = 'sellable' AND ii.stock_state IS NOT NULL AND ii.quantity > ii.restocked_quantity", [$ins['id']]);
            foreach ($rows as $ii) {
                $cfg = $pis->config((int) $ii['product_id']);
                $batchNo = $ii['batch_id'] !== null ? (string) $this->db->scalar('SELECT batch_no FROM inventory_batches WHERE id = ?', [$ii['batch_id']]) : '';
                $lines[] = ['line_type' => 'condition', 'product_id' => (int) $ii['product_id'], 'variant_id' => $cfg['track_level'] === 'variant' ? $ii['variant_id'] : null,
                    'location_id' => $ii['location_id'], 'batch_no' => $batchNo, 'stock_state' => 'quarantine', 'to_state' => 'sellable',
                    'quantity' => Qty::toInput(Qty::fromDb($ii['quantity']) - Qty::fromDb($ii['restocked_quantity'])), 'serial_numbers' => (string) ($ii['serial_numbers'] ?? ''),
                    'notes' => 'Restock of returned goods ' . $ins['inspection_no']];
            }
            if ($lines === []) {
                throw new DomainRuleException('There are no sellable goods on this inspection to restock.');
            }
            $adj = (new AdjustmentService($this->db))->postFromSource(['warehouse_id' => (int) $ins['warehouse_id'], 'reason' => 'condition_change', 'adjustment_date' => BusinessDate::today(),
                'notes' => 'Restock of inspected sellable returns — ' . $ins['return_no'] . ' / ' . $ins['inspection_no'], 'lines' => $lines],
                $actor, 'sales_return_restock', (int) $ins['id'], 'Approved through return restock ' . $ins['inspection_no']);
            $this->db->update('sales_return_inspections', ['restock_adjustment_id' => $adj], ['id' => $ins['id']]);
            foreach ($rows as $ii) {
                $q = Qty::fromDb($ii['quantity']) - Qty::fromDb($ii['restocked_quantity']);
                $this->db->execute('UPDATE sales_return_inspection_items SET restocked_quantity = restocked_quantity + ? WHERE id = ?', [Qty::toDb($q), $ii['id']]);
                $this->db->execute('UPDATE sales_return_items SET restocked_quantity = restocked_quantity + ? WHERE id = ?', [Qty::toDb($q), $ii['return_item_id']]);
            }
            $this->note((int) $ins['return_id'], 'Sellable goods of ' . $ins['inspection_no'] . ' restocked — adjustment ' . $this->db->scalar('SELECT adjustment_no FROM inventory_adjustments WHERE id = ?', [$adj]) . ' moved them from quarantine to available stock.', $actor);
        });
        App::activity()->log('sales.return_restocked', "Restocked sellable goods of inspection {$ins['inspection_no']}", self::SUBJECT, (int) $ins['return_id'], module: self::MODULE,
            newValues: ['inspection' => $ins['inspection_no']], userId: isset($actor['id']) ? (int) $actor['id'] : null);
    }

    // ================================================================ completion and notes

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function complete(array $ret, array $user, string $note = ''): void
    {
        if (!in_array($ret['status'], ['accepted', 'partially_accepted', 'rejected_after_inspection'], true)) {
            throw new DomainRuleException('A return is completed after all received goods are inspected.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_return_inspections WHERE return_id = ? AND (status = 'draft' OR restock_status = 'pending_approval')", [$ret['id']])) {
            throw new DomainRuleException('An inspection or a restock approval is still open.');
        }
        $this->db->transaction(function () use ($ret, $user, $note): void {
            $this->db->update('sales_returns', ['completed_by' => (int) $user['id'], 'completed_at' => now()], ['id' => $ret['id']]);
            $this->transition($ret, 'completed', $note !== '' ? $note : 'Completed', $user);
        });
        App::activity()->log('sales.return_completed', "Completed return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE,
            oldValues: ['status' => $ret['status']], newValues: ['status' => 'completed'], userId: (int) $user['id']);
        (new SalesOrderService($this->db))->activityLog((int) $ret['order_id'], 'return_completed', 'Return ' . $ret['return_no'] . ' completed.', $user);
    }

    /** @param array<string, mixed>|null $user */
    public function note(int $returnId, string $text, ?array $user): void
    {
        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withMessage('note', 'Write the note.');
        }
        $this->db->insert('sales_return_notes', ['return_id' => $returnId, 'note' => mb_substr($text, 0, 5000), 'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    public function addNote(array $ret, string $text, array $user): void
    {
        $this->note((int) $ret['id'], $text, $user);
        App::activity()->log('sales.return_note_added', "Note added to return {$ret['return_no']}", self::SUBJECT, (int) $ret['id'], module: self::MODULE, userId: (int) $user['id']);
    }

    /**
     * Values shown with a return (estimates — no refund is calculated or paid here).
     * @param array<string, mixed> $ret @return array<string, int>
     */
    public function values(array $ret): array
    {
        $acc = $this->db->first('SELECT SUM(CASE WHEN quantity > 0 THEN taxable_value * 1.0 * accepted_quantity / quantity ELSE 0 END) AS t,
            SUM(CASE WHEN quantity > 0 THEN tax_value * 1.0 * accepted_quantity / quantity ELSE 0 END) AS x FROM sales_return_items WHERE return_id = ?', [$ret['id']]);
        return ['order_total' => Money::fromDb($ret['order_total']), 'order_taxable' => Money::fromDb($ret['order_taxable']), 'order_tax' => Money::fromDb($ret['order_tax']),
            'order_discount' => Money::fromDb($ret['order_discount']), 'order_shipping' => Money::fromDb($ret['order_shipping']),
            'items_taxable' => Money::fromDb($ret['items_taxable']), 'items_tax' => Money::fromDb($ret['items_tax']), 'items_discount' => Money::fromDb($ret['items_discount']),
            'return_value' => Money::fromDb($ret['return_value']), 'accepted_value' => (int) round((float) ($acc['t'] ?? 0) * 100 + (float) ($acc['x'] ?? 0) * 100)];
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    public static function auditView(array $r): array
    {
        return array_intersect_key($r, array_flip(['return_no', 'order_id', 'status', 'reason_id', 'request_date', 'expected_return_date', 'pickup_method', 'warehouse_id', 'return_type', 'return_value', 'external_return_id']));
    }

    // ================================================================ internals

    /**
     * @param array<string, mixed> $order @param array<string, mixed> $data
     * @return array{0: array<string, mixed>, 1: array<int, array<string, mixed>>}
     */
    private function validate(array $order, array $data, ?int $returnId): array
    {
        $reason = $this->db->first("SELECT * FROM sales_return_reasons WHERE id = ? AND status = 'active'", [(int) ($data['reason_id'] ?? 0)]);
        if ($reason === null) {
            throw ValidationException::withMessage('reason_id', 'Choose an active return reason.');
        }
        $comments = trim((string) ($data['customer_comments'] ?? ''));
        if ((int) $reason['requires_comment'] && $comments === '') {
            throw ValidationException::withMessage('customer_comments', 'Describe the problem — the reason "' . $reason['name'] . '" needs comments.');
        }
        $date = trim((string) ($data['request_date'] ?? ''));
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $order['order_date']) {
            throw ValidationException::withMessage('request_date', 'Enter the request date (not in the future, not before the order).');
        }
        $expected = trim((string) ($data['expected_return_date'] ?? ''));
        if ($expected !== '' && (!BusinessDate::isValid($expected) || $expected < $date)) {
            throw ValidationException::withMessage('expected_return_date', 'The expected return date cannot be before the request.');
        }
        $method = (string) ($data['pickup_method'] ?? '');
        if (!isset(self::PICKUP_METHODS[$method])) {
            throw ValidationException::withMessage('pickup_method', 'Choose how the goods come back.');
        }
        $wh = (int) ($data['warehouse_id'] ?? 0) ?: ($order['warehouse_id'] !== null ? (int) $order['warehouse_id'] : null);
        if ($wh !== null) {
            $w = (new WarehouseService($this->db))->find($wh);
            if ($w === null || $w['status'] !== 'active') {
                throw ValidationException::withMessage('warehouse_id', 'Choose an active receiving warehouse.');
            }
        }
        $external = mb_substr(trim((string) ($data['external_return_id'] ?? '')), 0, 100);
        $eligible = $this->eligibleLines($order, $returnId);
        $lines = [];
        $n = 0;
        $totals = ['items_taxable' => 0, 'items_tax' => 0, 'items_discount' => 0, 'return_value' => 0];
        $allFull = true;
        foreach ($eligible as $oid => $e) {
            $in = (array) (($data['items'] ?? [])[$oid] ?? []);
            $raw = trim((string) ($in['quantity'] ?? ''));
            if ($raw === '' || $raw === '0') {
                if ($e['dispatched'] > 0) {
                    $allFull = false;
                }
                continue;
            }
            $q = Qty::parse($raw);
            $oi = $e['item'];
            if ($q === null || $q <= 0) {
                throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$oi['line_no']}: enter a quantity greater than 0.");
            }
            if (!Qty::isWhole($q) && Qty::isWhole(Qty::fromDb($oi['quantity']))) {
                throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$oi['line_no']}: return whole units.");
            }
            if ($e['window_closed']) {
                throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$oi['line_no']}: the return window for this item has closed.");
            }
            if ($q > $e['eligible']) {
                throw ValidationException::withMessage("items.{$oid}.quantity", "Line {$oi['line_no']} ({$oi['product_name']}): at most " . Qty::format($e['eligible']) . ' can be returned (dispatched '
                    . Qty::format($e['dispatched']) . ', already returned or requested ' . Qty::format($e['returned']) . ').');
            }
            if ($q < $e['dispatched']) {
                $allFull = false;
            }
            $lineReason = (int) ($in['reason_id'] ?? 0) ?: null;
            if ($lineReason !== null && !$this->db->scalar("SELECT 1 FROM sales_return_reasons WHERE id = ? AND status = 'active'", [$lineReason])) {
                throw ValidationException::withMessage("items.{$oid}.reason_id", "Line {$oi['line_no']}: choose an active reason.");
            }
            $src = $e['invoice_item_id'] !== null ? $this->db->first('SELECT quantity, unit_price, discount_amount, taxable_value, tax_amount FROM sales_invoice_items WHERE id = ?', [$e['invoice_item_id']]) : null;
            $base = $src ?? ['quantity' => $oi['quantity'], 'unit_price' => $oi['unit_price'], 'discount_amount' => Money::toDb(Money::fromDb($oi['discount_amount']) + Money::fromDb($oi['order_discount_share'])),
                'taxable_value' => $oi['taxable_value'], 'tax_amount' => $oi['tax_amount']];
            $bq = Qty::fromDb($base['quantity']);
            $share = static fn (mixed $v): int => $bq > 0 ? (int) round(Money::fromDb($v) * $q / $bq) : 0;
            $taxable = $share($base['taxable_value']);
            $tax = $share($base['tax_amount']);
            $disc = $share($base['discount_amount']);
            $n++;
            $lines[$oid] = ['line_no' => $n, 'order_item' => $oi, 'quantity' => $q, 'eligible' => $e, 'reason_id' => $lineReason, 'notes' => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 500) ?: null,
                'unit_price' => Money::fromDb($base['unit_price']), 'taxable' => $taxable, 'tax' => $tax, 'discount' => $disc];
            $totals['items_taxable'] += $taxable;
            $totals['items_tax'] += $tax;
            $totals['items_discount'] += $disc;
            $totals['return_value'] += $taxable + $tax;
        }
        if ($lines === []) {
            throw ValidationException::withMessage('items', 'Enter the quantity to return on at least one line.');
        }
        $header = ['reason_id' => (int) $reason['id'], 'customer_comments' => $comments !== '' ? mb_substr($comments, 0, 5000) : null, 'request_date' => $date,
            'expected_return_date' => $expected !== '' ? $expected : null, 'pickup_method' => $method, 'warehouse_id' => $wh, 'external_return_id' => $external !== '' ? $external : null,
            'return_type' => $allFull ? 'full' : 'partial'] + array_map(static fn (int $v): string => Money::toDb($v), $totals);
        return [$header, $lines];
    }

    /** Re-check the quantities inside the transaction (after the order lock). @param array<int, array<string, mixed>> $lines */
    private function recheck(array $order, array $lines, ?int $returnId): void
    {
        $eligible = $this->eligibleLines($order, $returnId);
        foreach ($lines as $oid => $l) {
            if (!isset($eligible[$oid]) || $l['quantity'] > $eligible[$oid]['eligible']) {
                throw new DomainRuleException('Line ' . $l['line_no'] . ': the quantity is no longer returnable — another return was recorded meanwhile. Please review the request.');
            }
        }
    }

    /** @param array<int, array<string, mixed>> $lines */
    private function writeLines(int $returnId, array $lines): void
    {
        foreach ($lines as $oid => $l) {
            $oi = $l['order_item'];
            $e = $l['eligible'];
            $this->db->insert('sales_return_items', ['return_id' => $returnId, 'line_no' => $l['line_no'], 'order_item_id' => $oid, 'invoice_item_id' => $e['invoice_item_id'],
                'dispatch_item_id' => $e['dispatch_item_id'], 'product_id' => (int) $oi['product_id'], 'variant_id' => $oi['variant_id'], 'sku' => $oi['sku'], 'product_name' => $oi['product_name'],
                'unit' => (string) $oi['unit'], 'tracks_inventory' => (int) $oi['tracks_inventory'], 'ordered_quantity' => $oi['quantity'], 'dispatched_quantity' => Qty::toDb($e['dispatched']),
                'previously_returned' => Qty::toDb($e['returned']), 'quantity' => Qty::toDb($l['quantity']), 'unit_price' => Money::toDb($l['unit_price']),
                'discount_value' => Money::toDb($l['discount']), 'taxable_value' => Money::toDb($l['taxable']), 'tax_value' => Money::toDb($l['tax']),
                'line_value' => Money::toDb($l['taxable'] + $l['tax']), 'reason_id' => $l['reason_id'], 'notes' => $l['notes']]);
        }
    }

    /** Server-side status change: checked against TRANSITIONS, guarded against concurrent changes, logged. @param array<string, mixed> $ret @param array<string, mixed>|null $user */
    private function transition(array $ret, string $to, ?string $note, ?array $user, ?string $from = null): void
    {
        $from ??= (string) $ret['status'];
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new DomainRuleException('A return cannot go from "' . (self::STATUSES[$from] ?? $from) . '" to "' . (self::STATUSES[$to] ?? $to) . '".');
        }
        $n = $this->db->execute('UPDATE sales_returns SET status = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = ?', [$to, $user['id'] ?? null, now(), $ret['id'], $from]);
        if ($n !== 1) {
            throw new DomainRuleException('This return was changed by someone else. Please refresh.');
        }
        $this->statusLog((int) $ret['id'], $from, $to, $note, $user);
    }

    /** @param array<string, mixed>|null $user */
    private function statusLog(int $returnId, ?string $from, string $to, ?string $note, ?array $user): void
    {
        $this->db->insert('sales_return_status_history', ['return_id' => $returnId, 'from_status' => $from, 'to_status' => $to, 'note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** Row lock on the return (MySQL) / write lock (SQLite); fails when the status changed meanwhile. @return array<string, mixed> */
    private function lockReturn(int $id, string $expectedStatus): array
    {
        $n = $this->db->execute('UPDATE sales_returns SET updated_at = updated_at WHERE id = ? AND status = ?', [$id, $expectedStatus]);
        if ($n !== 1) {
            throw new DomainRuleException('This return was changed by someone else. Please refresh.');
        }
        return $this->find($id);
    }

    private function lockOrder(int $orderId): void
    {
        $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$orderId]);
    }

    /** @param array<string, mixed> $ret @param array<string, mixed> $user */
    private function assertNotOwn(array $ret, array $user): void
    {
        if ((int) $ret['created_by'] === (int) $user['id'] && (bool) App::settings()->get('block_self_approval', true) && !App::gate()->isSuperAdmin($user)) {
            throw new AuthorizationException(self::MODULE . '.approve', 'You cannot approve or reject a return you requested.');
        }
    }

    private function postedInvoice(int $orderId): ?int
    {
        $v = $this->db->scalar("SELECT id FROM sales_invoices WHERE order_id = ? AND status = 'posted' ORDER BY id DESC LIMIT 1", [$orderId]);
        return $v !== null ? (int) $v : null;
    }

    /** Unit cost the goods left the warehouse with (original dispatch line), so the return carries the same cost. @param array<string, mixed> $ri */
    private function originalUnitCost(array $ri): string
    {
        if ($ri['dispatch_item_id'] === null) {
            return '';
        }
        $c = $this->db->scalar('SELECT ei.unit_cost FROM sales_dispatch_items di JOIN inventory_entry_items ei ON ei.id = di.entry_item_id WHERE di.id = ?', [$ri['dispatch_item_id']]);
        return $c !== null ? Qty::toInput(Qty::fromDb($c)) : '';
    }

    private function nextNumber(): string
    {
        $prefix = (string) App::settings()->get('sales_return_prefix', 'RET') ?: 'RET';
        return $this->nextRef('sales_returns', 'return_no', $prefix);
    }

    private function nextRef(string $table, string $column, string $prefix): string
    {
        $max = 0;
        foreach ($this->db->select("SELECT {$column} AS n FROM {$table} WHERE {$column} LIKE ? ORDER BY id DESC LIMIT 50", [$prefix . '-%']) as $r) {
            $max = max($max, (int) substr((string) $r['n'], strlen($prefix) + 1));
        }
        return $prefix . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }
}
