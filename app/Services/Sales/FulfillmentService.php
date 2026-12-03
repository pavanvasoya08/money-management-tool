<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Inventory\BatchSerialService;
use App\Services\Inventory\InventoryLedger;
use App\Services\Inventory\ProductInventoryService;
use App\Services\Inventory\StockLineService;
use App\Support\BusinessDate;
use App\Support\Qty;

/**
 * Warehouse fulfillment of confirmed Phase 9A orders: picking lists and packages, plus the order's fulfillment
 * quantities and stage.
 *
 * Picking:  a list per order and warehouse, only for quantities whose stock is reserved (Phase 7 reservations).
 *           Batches and locations are suggested by the inventory removal policy (FEFO / FIFO); the picker records
 *           what was actually taken: quantity, batch, location and — for serial-tracked items — the exact serial
 *           numbers. Expired or on-hold batches cannot be picked; an expired batch needs the expired-batch override
 *           approval. Short picks need a reason, and verifying a list with discrepancies needs approval.
 * Packing:  packages hold verified picked quantities (with their batch and serials); one order can have many
 *           packages and can be packed partly.
 * Nothing here moves stock: stock is deducted only when a dispatch is confirmed (DispatchService).
 *
 * Records are scoped by warehouse (Phase 2 record scope of sales_fulfillment / sales_dispatch: all, own or
 * assigned warehouses) — warehouse operators only reach their warehouses.
 */
final class FulfillmentService
{
    public const MODULE = 'sales_fulfillment';
    public const SUBJECT = 'sales_picking_task';
    public const TASK_STATUSES = ['open' => 'Open', 'picking' => 'Picking', 'partially_picked' => 'Partially picked', 'picked' => 'Picked', 'verified' => 'Verified', 'cancelled' => 'Cancelled'];
    public const PACKAGE_STATUSES = ['open' => 'Packing', 'packed' => 'Packed', 'dispatched' => 'Dispatched', 'cancelled' => 'Cancelled'];
    public const PACKAGE_TYPES = ['box' => 'Box', 'envelope' => 'Envelope', 'pouch' => 'Pouch / polybag', 'pallet' => 'Pallet', 'crate' => 'Crate', 'other' => 'Other'];
    public const STAGES = ['not_started' => 'Not started', 'pending' => 'Pending', 'picking' => 'Picking', 'partially_picked' => 'Partially picked', 'picked' => 'Picked', 'packing' => 'Packing',
        'packed' => 'Packed', 'ready_for_dispatch' => 'Ready for dispatch', 'partially_dispatched' => 'Partially dispatched', 'dispatched' => 'Dispatched', 'delivered' => 'Delivered',
        'failed' => 'Failed', 'cancelled' => 'Cancelled'];
    public const FULFILLABLE = ['confirmed', 'processing', 'ready_for_fulfillment', 'partially_fulfilled'];

    /** @var array<string, list<int>|null> */
    private static array $scopeCache = [];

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

    // ================================================================ warehouse scope

    /** Warehouses the user may work in for a module (sales_fulfillment / sales_dispatch); null = all. @param array<string, mixed> $user @return list<int>|null */
    public static function warehouseIds(array $user, string $module = self::MODULE): ?array
    {
        $key = $module . ':' . (int) ($user['id'] ?? 0);
        if (array_key_exists($key, self::$scopeCache)) {
            return self::$scopeCache[$key];
        }
        if (!App::gate()->allows($user, $module . '.view')) {
            return self::$scopeCache[$key] = [];
        }
        [$w, $p] = App::dataAccess()->constrain($user, $module, 'w');
        if ($w === '1 = 1') {
            return self::$scopeCache[$key] = null;
        }
        return self::$scopeCache[$key] = array_map('intval', array_column(App::db()->select("SELECT w.id FROM warehouses w WHERE {$w}", $p), 'id'));
    }

    public static function flushScope(): void
    {
        self::$scopeCache = [];
    }

    /** @param array<string, mixed> $user @return array{0: string, 1: list<int>} */
    public static function scopeSql(array $user, string $column, string $module = self::MODULE): array
    {
        $ids = self::warehouseIds($user, $module);
        if ($ids === null) {
            return ['1 = 1', []];
        }
        return $ids === [] ? ['1 = 0', []] : [$column . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    /** 404 outside the user's warehouses. @param array<string, mixed> $user */
    public static function assertWarehouse(array $user, int $warehouseId, string $module = self::MODULE): void
    {
        $ids = self::warehouseIds($user, $module);
        if ($ids !== null && !in_array($warehouseId, $ids, true)) {
            throw new HttpException(404, 'Record not found.');
        }
    }

    // ================================================================ quantities and stage

    /**
     * Per order item: ordered, reserved (open reservation), picked, packed, dispatched, delivered and pending —
     * always reconciling (ordered ≥ picked ≥ packed ≥ dispatched ≥ delivered).
     * @return array<int, array<string, mixed>>
     */
    public function quantities(int $orderId): array
    {
        $out = [];
        foreach ((new SalesOrderService($this->db))->items($orderId) as $i) {
            $out[(int) $i['id']] = ['item' => $i, 'ordered' => Qty::fromDb($i['quantity']), 'reserved' => 0, 'picked' => 0, 'packed' => 0, 'dispatched' => Qty::fromDb($i['fulfilled_quantity']), 'delivered' => 0];
        }
        $add = function (string $sql, string $key) use (&$out, $orderId): void {
            foreach ($this->db->select($sql, [$orderId]) as $r) {
                if (isset($out[(int) $r['oi']])) {
                    $out[(int) $r['oi']][$key] += Qty::fromDb($r['q']);
                }
            }
        };
        $add("SELECT a.item_id AS oi, SUM(ri.quantity - ri.qty_fulfilled - ri.qty_released) AS q FROM sales_order_warehouse_allocations a
            JOIN inventory_reservation_items ri ON ri.id = a.reservation_item_id JOIN inventory_reservations r ON r.id = ri.reservation_id
            WHERE a.order_id = ? AND a.status = 'reserved' AND r.status IN ('active', 'partially_fulfilled') GROUP BY a.item_id", 'reserved');
        $add("SELECT pi.order_item_id AS oi, SUM(pi.picked_quantity) AS q FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id
            WHERE t.order_id = ? AND t.status <> 'cancelled' GROUP BY pi.order_item_id", 'picked');
        $add("SELECT k.order_item_id AS oi, SUM(k.quantity) AS q FROM sales_packing_items k JOIN sales_packing_records p ON p.id = k.package_id
            WHERE p.order_id = ? AND p.status IN ('packed', 'dispatched') GROUP BY k.order_item_id", 'packed');
        $add("SELECT di.order_item_id AS oi, SUM(di.delivered_quantity) AS q FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id
            WHERE d.order_id = ? AND d.status = 'delivered' GROUP BY di.order_item_id", 'delivered');
        foreach ($out as &$q) {
            $q['pending'] = $q['ordered'] - $q['dispatched'];
        }
        return $out;
    }

    /** Recalculate the order's detailed fulfillment stage from its records. */
    public function refresh(int $orderId): string
    {
        $o = $this->db->first('SELECT status, fulfillment_stage FROM sales_orders WHERE id = ?', [$orderId]);
        if ($o === null) {
            return 'not_started';
        }
        $sum = ['ordered' => 0, 'picked' => 0, 'packed' => 0, 'dispatched' => 0, 'delivered' => 0];
        foreach ($this->quantities($orderId) as $q) {
            foreach ($sum as $k => $_) {
                $sum[$k] += $q[$k];
            }
        }
        $openTask = (bool) $this->db->scalar("SELECT 1 FROM sales_picking_tasks WHERE order_id = ? AND status IN ('open', 'picking', 'partially_picked', 'picked')", [$orderId]);
        $openDispatch = (bool) $this->db->scalar("SELECT 1 FROM sales_dispatches WHERE order_id = ? AND status IN ('draft', 'pending_approval', 'approved')", [$orderId]);
        $failed = (bool) $this->db->scalar("SELECT 1 FROM sales_dispatches WHERE order_id = ? AND status = 'failed'", [$orderId]);
        $stage = match (true) {
            $o['status'] === 'cancelled' => 'cancelled',
            in_array($o['status'], ['draft', 'pending_confirmation', 'rejected'], true) => 'not_started',
            $failed => 'failed',
            $sum['dispatched'] > 0 && $sum['dispatched'] >= $sum['ordered'] => $sum['delivered'] >= $sum['ordered'] ? 'delivered' : 'dispatched',
            $sum['dispatched'] > 0 => 'partially_dispatched',
            $openDispatch => 'ready_for_dispatch',
            $sum['packed'] > 0 => $sum['packed'] >= $sum['ordered'] ? 'packed' : 'packing',
            $sum['picked'] > 0 => $sum['picked'] >= $sum['ordered'] && !$openTask ? 'picked' : ($openTask ? 'picking' : 'partially_picked'),
            $openTask => 'picking',
            default => 'pending',
        };
        if ($stage !== $o['fulfillment_stage']) {
            $this->db->update('sales_orders', ['fulfillment_stage' => $stage, 'updated_at' => now()], ['id' => $orderId]);
        }
        return $stage;
    }

    // ================================================================ picking

    /** @return array<string, mixed>|null */
    public function task(int $id): ?array
    {
        return $this->db->first('SELECT t.*, o.order_number, o.status AS order_status, o.customer_id, w.code AS warehouse_code, w.name AS warehouse_name, u.name AS assigned_name, vu.name AS verified_by_name,
                cu.name AS created_by_name FROM sales_picking_tasks t JOIN sales_orders o ON o.id = t.order_id JOIN warehouses w ON w.id = t.warehouse_id
            LEFT JOIN users u ON u.id = t.assigned_to LEFT JOIN users vu ON vu.id = t.verified_by LEFT JOIN users cu ON cu.id = t.created_by WHERE t.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function taskFor(int $id, array $user): array
    {
        $t = $this->task($id) ?? throw new HttpException(404, 'Picking list not found.');
        self::assertWarehouse($user, (int) $t['warehouse_id']);
        return $t;
    }

    /** @return list<array<string, mixed>> */
    public function taskItems(int $taskId): array
    {
        return $this->db->select('SELECT pi.*, oi.line_no, oi.sku, oi.product_name, oi.unit, l.code AS location_code, l.name AS location_name, b.batch_no, b.expiry_date, b.status AS batch_status
            FROM sales_picking_items pi JOIN sales_order_items oi ON oi.id = pi.order_item_id LEFT JOIN warehouse_locations l ON l.id = pi.location_id LEFT JOIN inventory_batches b ON b.id = pi.batch_id
            WHERE pi.task_id = ? ORDER BY l.code, oi.line_no, pi.id', [$taskId]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function tasks(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = self::scopeSql($user, 't.warehouse_id');
        foreach (['status' => 't.status', 'warehouse' => 't.warehouse_id', 'order' => 't.order_id', 'assigned' => 't.assigned_to'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['open'] ?? false) === true) {
            $w .= " AND t.status IN ('open', 'picking', 'partially_picked', 'picked')";
        }
        return $this->db->select("SELECT t.*, o.order_number, w.code AS warehouse_code, u.name AS assigned_name,
                (SELECT COALESCE(SUM(required_quantity), 0) FROM sales_picking_items x WHERE x.task_id = t.id) AS required_total,
                (SELECT COALESCE(SUM(picked_quantity), 0) FROM sales_picking_items x WHERE x.task_id = t.id) AS picked_total
            FROM sales_picking_tasks t JOIN sales_orders o ON o.id = t.order_id JOIN warehouses w ON w.id = t.warehouse_id LEFT JOIN users u ON u.id = t.assigned_to
            WHERE {$w} ORDER BY t.id DESC LIMIT " . (int) $limit, $p);
    }

    /**
     * What is still to be picked per allocation in a warehouse (reserved quantity not yet on a picking list).
     * @return list<array<string, mixed>>
     */
    public function pickable(array $order, int $warehouseId): array
    {
        $rows = $this->db->select("SELECT a.*, oi.product_id, oi.variant_id, oi.tracks_inventory, oi.line_no, oi.product_name, oi.quantity AS ordered, oi.fulfilled_quantity
            FROM sales_order_warehouse_allocations a JOIN sales_order_items oi ON oi.id = a.item_id WHERE a.order_id = ? AND a.warehouse_id = ? AND a.status IN ('reserved', 'not_reserved', 'planned', 'released', 'fulfilled')
            ORDER BY oi.line_no", [$order['id'], $warehouseId]);
        $out = [];
        foreach ($rows as $a) {
            $taken = 0;
            foreach ($this->db->select("SELECT pi.required_quantity, pi.picked_quantity, t.status FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id
                WHERE pi.allocation_id = ? AND t.status <> 'cancelled'", [$a['id']]) as $r) {
                $taken += $r['status'] === 'verified' ? Qty::fromDb($r['picked_quantity']) : Qty::fromDb($r['required_quantity']);
            }
            $need = Qty::fromDb($a['quantity']) - $taken;
            if ($need > 0) {
                $out[] = $a + ['need' => $need];
            }
        }
        return $out;
    }

    /**
     * Create a picking list for an order in one warehouse. Stock must be reserved; batch and location lines follow
     * the removal policy (suggestions — the picker confirms the actual batch).
     * @param array<string, mixed> $order @param array<string, mixed> $user
     */
    public function createPicking(array $order, int $warehouseId, ?int $assignTo, array $user, ?string $notes = null): int
    {
        if (!in_array($order['status'], self::FULFILLABLE, true)) {
            throw new DomainRuleException('Only confirmed orders that are not on hold can be picked (this one is ' . str_replace('_', ' ', (string) $order['status']) . ').');
        }
        if ($order['approval_stage'] !== null) {
            throw new DomainRuleException('A change or cancellation of this order is waiting for approval.');
        }
        $lines = $this->pickable($order, $warehouseId);
        if ($lines === []) {
            throw new DomainRuleException('Nothing is left to pick for this order in this warehouse.');
        }
        foreach ($lines as $a) {
            if ((int) $a['tracks_inventory'] && $a['status'] !== 'reserved') {
                throw new DomainRuleException("Line {$a['line_no']} ({$a['product_name']}) has no stock reservation in this warehouse — reserve the stock on the order first.");
            }
        }
        if ($assignTo !== null) {
            $this->assertAssignable($assignTo, $warehouseId);
        }
        $ledger = new InventoryLedger($this->db);
        $stock = new StockLineService($this->db);
        $pis = new ProductInventoryService($this->db);
        $id = $this->db->transaction(function () use ($order, $warehouseId, $assignTo, $user, $notes, $lines, $ledger, $stock, $pis): int {
            $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$order['id']]);
            $id = $this->db->insert('sales_picking_tasks', ['picking_no' => $this->nextRef('sales_picking_tasks', 'picking_no', 'PK'), 'order_id' => $order['id'], 'warehouse_id' => $warehouseId,
                'assigned_to' => $assignTo, 'status' => 'open', 'picking_date' => BusinessDate::today(), 'notes' => $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 2000) : null,
                'created_by' => $user['id'] ?? null, 'updated_by' => $user['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            foreach ($lines as $a) {
                $base = ['task_id' => $id, 'order_item_id' => $a['item_id'], 'allocation_id' => $a['id'], 'product_id' => $a['product_id'], 'variant_id' => $a['variant_id'],
                    'tracks_inventory' => (int) $a['tracks_inventory'], 'created_at' => now(), 'updated_at' => now()];
                if (!(int) $a['tracks_inventory']) {
                    $this->db->insert('sales_picking_items', $base + ['required_quantity' => Qty::toDb($a['need']), 'suggestion' => 'Not stocked — nothing to take from stock']);
                    continue;
                }
                $reserved = $this->openReserved($a);
                $cfg = $pis->config((int) $a['product_id']);
                $item = $ledger->item($warehouseId, (int) $a['product_id'], $cfg['track_level'] === 'variant' && $a['variant_id'] !== null ? (int) $a['variant_id'] : null);
                try {
                    $chunks = $stock->allocate((int) $item['id'], 'sellable', $a['need'], null, null, false, false);
                } catch (DomainRuleException $e) {
                    $chunks = [['location_id' => null, 'batch_id' => null, 'qty' => $a['need'], 'short' => $e->getMessage()]];
                }
                foreach ($chunks as $ch) {
                    $this->db->insert('sales_picking_items', $base + ['location_id' => $ch['location_id'], 'batch_id' => $ch['batch_id'], 'required_quantity' => Qty::toDb($ch['qty']),
                        'reserved_quantity' => Qty::toDb(min($reserved, $ch['qty'])), 'suggestion' => mb_substr($ch['short'] ?? $this->suggestion($ch, $cfg), 0, 255)]);
                    $reserved = max(0, $reserved - $ch['qty']);
                }
            }
            return $id;
        });
        $t = $this->task($id);
        $this->history((int) $order['id'], 'picking', $id, 'created', 'Picking list ' . $t['picking_no'] . ' created for ' . $t['warehouse_code'] . ($assignTo !== null ? ', assigned to ' . $t['assigned_name'] : '') . '.', $user);
        (new SalesOrderService($this->db))->activityLog((int) $order['id'], 'picking_created', 'Picking list ' . $t['picking_no'] . ' created (' . $t['warehouse_code'] . ').', $user);
        App::activity()->log('sales.picking_created', 'Created picking list ' . $t['picking_no'] . ' for ' . $order['order_number'], 'sales_picking_task', $id, module: self::MODULE);
        $this->refresh((int) $order['id']);
        return $id;
    }

    /** @param array<string, mixed> $task @param array<string, mixed> $user */
    public function assign(array $task, ?int $userId, array $user): void
    {
        if (!in_array($task['status'], ['open', 'picking', 'partially_picked'], true)) {
            throw new DomainRuleException('Only open picking lists can be reassigned.');
        }
        if ($userId !== null) {
            $this->assertAssignable($userId, (int) $task['warehouse_id']);
        }
        $this->db->update('sales_picking_tasks', ['assigned_to' => $userId, 'updated_by' => $user['id'] ?? null, 'updated_at' => now()], ['id' => $task['id']]);
        $name = $userId !== null ? (string) $this->db->scalar('SELECT name FROM users WHERE id = ?', [$userId]) : 'nobody';
        $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'assigned', 'Assigned to ' . $name . '.', $user);
    }

    /**
     * Record what was picked. $lines[picking item id] = {picked_quantity, batch_id, location_id, serial_numbers,
     * verify_sku, discrepancy_reason}. Partial picks are allowed (with a reason).
     * @param array<string, mixed> $task @param array<string, array<string, mixed>> $lines @param array<string, mixed> $user
     */
    public function recordPick(array $task, array $lines, array $user): void
    {
        if (!in_array($task['status'], ['open', 'picking', 'partially_picked', 'picked'], true) || $task['approval_stage'] !== null) {
            throw new DomainRuleException('This picking list can no longer be changed.');
        }
        if ($task['assigned_to'] !== null && (int) $task['assigned_to'] !== (int) $user['id'] && !App::gate()->allows($user, self::MODULE . '.assign_picking')) {
            throw new DomainRuleException('This picking list is assigned to ' . ($task['assigned_name'] ?? 'someone else') . '.');
        }
        $items = $this->taskItems((int) $task['id']);
        $pis = new ProductInventoryService($this->db);
        $ledger = new InventoryLedger($this->db);
        $today = BusinessDate::today();
        $updates = [];
        $expired = [];
        foreach ($items as $it) {
            $in = (array) ($lines[$it['id']] ?? $lines[(string) $it['id']] ?? []);
            $n = 'Line ' . $it['line_no'] . ' (' . $it['product_name'] . ')';
            $qIn = trim((string) ($in['picked_quantity'] ?? ''));
            $q = $qIn === '' ? Qty::fromDb($it['picked_quantity']) : Qty::parse($qIn, 4);
            $req = Qty::fromDb($it['required_quantity']);
            if ($q === null || $q < 0 || $q > $req) {
                throw ValidationException::withMessage("lines.{$it['id']}.picked_quantity", "{$n}: enter a picked quantity from 0 to " . Qty::format($req) . '.');
            }
            $sku = trim((string) ($in['verify_sku'] ?? ''));
            if ($sku !== '' && $q > 0 && !$this->skuMatches((int) $it['product_id'], $it['variant_id'] !== null ? (int) $it['variant_id'] : null, $sku)) {
                throw ValidationException::withMessage("lines.{$it['id']}.verify_sku", "{$n}: the scanned code {$sku} is not this product or variant.");
            }
            $u = ['picked_quantity' => Qty::toDb($q), 'discrepancy_reason' => null, 'exception' => $it['exception'] === 'expired_approved' ? 'expired_approved' : 'none', 'updated_at' => now()];
            if ($q < $req) {
                $why = trim((string) ($in['discrepancy_reason'] ?? $it['discrepancy_reason'] ?? ''));
                if ($q > 0 || $qIn !== '') {
                    if ($why === '') {
                        throw ValidationException::withMessage("lines.{$it['id']}.discrepancy_reason", "{$n}: say why less than " . Qty::format($req) . ' was picked.');
                    }
                    $u['discrepancy_reason'] = mb_substr($why, 0, 255);
                }
            }
            if ((int) $it['tracks_inventory'] && $q > 0) {
                $cfg = $pis->config((int) $it['product_id']);
                $batchId = ($in['batch_id'] ?? '') !== '' && $in['batch_id'] !== null ? (int) $in['batch_id'] : ($it['batch_id'] !== null ? (int) $it['batch_id'] : null);
                $locId = ($in['location_id'] ?? '') !== '' && $in['location_id'] !== null ? (int) $in['location_id'] : ($it['location_id'] !== null ? (int) $it['location_id'] : null);
                if ($cfg['batch_tracking']) {
                    $b = $batchId !== null ? $this->db->first('SELECT * FROM inventory_batches WHERE id = ?', [$batchId]) : null;
                    if ($b === null || (int) $b['product_id'] !== (int) $it['product_id'] || ($cfg['track_level'] === 'variant' && (int) ($b['variant_id'] ?? 0) !== (int) ($it['variant_id'] ?? 0))) {
                        throw ValidationException::withMessage("lines.{$it['id']}.batch_id", "{$n}: choose the batch that was picked.");
                    }
                    if ($b['status'] === 'on_hold') {
                        throw ValidationException::withMessage("lines.{$it['id']}.batch_id", "{$n}: batch {$b['batch_no']} is on hold and cannot be dispatched.");
                    }
                    if ($b['expiry_date'] !== null && $b['expiry_date'] < $today) {
                        if (!($it['exception'] === 'expired_approved' && (int) $it['batch_id'] === $batchId)) {
                            if (empty($in['expired_override'])) {
                                throw ValidationException::withMessage("lines.{$it['id']}.batch_id", "{$n}: batch {$b['batch_no']} expired on {$b['expiry_date']}. Pick another batch, or request the expired-batch override.");
                            }
                            $u['exception'] = 'expired_pending';
                            $expired[] = "{$n}: batch {$b['batch_no']} (expired {$b['expiry_date']})";
                        }
                    }
                } elseif ($batchId !== null) {
                    throw ValidationException::withMessage("lines.{$it['id']}.batch_id", "{$n}: this product does not track batches.");
                }
                $stockItem = $ledger->item((int) $task['warehouse_id'], (int) $it['product_id'], $cfg['track_level'] === 'variant' && $it['variant_id'] !== null ? (int) $it['variant_id'] : null);
                $serials = $cfg['serial_tracking'] ? StockLineService::serialList((string) ($in['serial_numbers'] ?? $it['serial_numbers'] ?? '')) : [];
                if ($cfg['serial_tracking']) {
                    if (!Qty::isWhole($q) || count($serials) !== intdiv($q, Qty::SCALE)) {
                        throw ValidationException::withMessage("lines.{$it['id']}.serial_numbers", "{$n}: enter exactly " . Qty::format($q) . ' serial numbers, one per unit picked.');
                    }
                    try {
                        (new StockLineService($this->db))->serialAllocation((int) $it['product_id'], $cfg['track_level'] === 'variant' ? ($it['variant_id'] !== null ? (int) $it['variant_id'] : null) : null,
                            (int) $task['warehouse_id'], 'sellable', $serials, $locId, $batchId);
                    } catch (DomainRuleException $e) {
                        throw ValidationException::withMessage("lines.{$it['id']}.serial_numbers", "{$n}: " . $e->getMessage());
                    }
                    foreach ($serials as $s) {
                        if ($this->serialInOtherPick($s, (int) $it['product_id'], (int) $it['id'])) {
                            throw ValidationException::withMessage("lines.{$it['id']}.serial_numbers", "{$n}: serial {$s} is already on another open picking list.");
                        }
                    }
                } elseif (trim((string) ($in['serial_numbers'] ?? '')) !== '') {
                    throw ValidationException::withMessage("lines.{$it['id']}.serial_numbers", "{$n}: this product does not track serial numbers.");
                } else {
                    if ($locId === null && $batchId === null) {
                        $have = (new StockLineService($this->db))->issuable((int) $stockItem['id'], $u['exception'] !== 'none');
                    } else {
                        $have = Qty::fromDb($this->db->scalar('SELECT COALESCE(SUM(quantity), 0) FROM inventory_stock_balances WHERE stock_item_id = ? AND stock_state = ?'
                            . ($locId !== null ? ' AND location_id = ?' : '') . ($batchId !== null ? ' AND batch_id = ?' : ''),
                            array_values(array_filter([(int) $stockItem['id'], 'sellable', $locId, $batchId], static fn ($v) => $v !== null))));
                    }
                    if ($have < $q && !$cfg['allow_negative']) {
                        throw ValidationException::withMessage("lines.{$it['id']}.picked_quantity", "{$n}: only " . Qty::format(max(0, $have)) . ' is in stock' . ($batchId !== null || $locId !== null ? ' in that batch / location' : '') . '.');
                    }
                }
                $u += ['batch_id' => $batchId, 'location_id' => $locId, 'serial_numbers' => $serials !== [] ? implode("\n", $serials) : null];
            }
            $updates[(int) $it['id']] = $u;
        }
        $this->db->transaction(function () use ($task, $updates, $user, $items): void {
            $n = $this->db->execute("UPDATE sales_picking_tasks SET updated_at = ? WHERE id = ? AND status IN ('open', 'picking', 'partially_picked', 'picked') AND approval_stage IS NULL", [now(), $task['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This picking list was changed by someone else.');
            }
            foreach ($updates as $id => $u) {
                $this->db->update('sales_picking_items', $u, ['id' => $id]);
            }
            $req = 0;
            $picked = 0;
            $short = false;
            foreach ($items as $it) {
                $req += Qty::fromDb($it['required_quantity']);
                $p = Qty::fromDb($updates[(int) $it['id']]['picked_quantity']);
                $picked += $p;
                $short = $short || $p < Qty::fromDb($it['required_quantity']);
            }
            $status = $picked === 0 ? 'picking' : ($picked >= $req ? 'picked' : 'partially_picked');
            $this->db->update('sales_picking_tasks', ['status' => $status, 'has_discrepancy' => $short && $picked > 0 ? 1 : 0, 'updated_by' => $user['id'] ?? null], ['id' => $task['id']]);
            $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'picked', 'Picked ' . Qty::format($picked) . ' of ' . Qty::format($req) . ($short && $picked > 0 ? ' — short pick recorded' : '') . '.', $user);
        });
        if ($expired !== []) {
            $this->submitException($this->task((int) $task['id']), 'expired_override', 'Expired batch picked: ' . implode('; ', $expired), $user);
        }
        $this->refresh((int) $task['order_id']);
    }

    /**
     * Verify the picked quantities. With short picks, the discrepancy approval runs first (inactive workflow =
     * approved at once). Verified lists are ready for packing; their short quantities can be picked again.
     * @param array<string, mixed> $task @param array<string, mixed> $user
     */
    public function verify(array $task, array $user): string
    {
        if (!in_array($task['status'], ['picked', 'partially_picked'], true) || $task['approval_stage'] !== null) {
            throw new DomainRuleException('Only picked lists that are not waiting for approval can be verified.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_picking_items WHERE task_id = ? AND exception = 'expired_pending'", [$task['id']])) {
            throw new DomainRuleException('An expired-batch override is still waiting for approval.');
        }
        if ((int) $task['has_discrepancy']) {
            $this->submitException($task, 'discrepancy', 'Short pick on ' . $task['picking_no'], $user);
            $t = $this->task((int) $task['id']);
            return $t['status'] === 'verified' ? 'verified' : 'pending';
        }
        $this->finalizeVerify($task, $user);
        return 'verified';
    }

    /** @param array<string, mixed> $task @param array<string, mixed> $user */
    public function cancelPicking(array $task, string $reason, array $user): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        if ($task['status'] === 'cancelled') {
            throw new DomainRuleException('Already cancelled.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_packing_items k JOIN sales_picking_items pi ON pi.id = k.picking_item_id JOIN sales_packing_records p ON p.id = k.package_id
            WHERE pi.task_id = ? AND p.status <> 'cancelled'", [$task['id']])) {
            throw new DomainRuleException('Items of this picking list are packed. Cancel those packages first.');
        }
        if ($task['approval_request_id'] !== null && $task['approval_stage'] !== null) {
            $req = $this->db->first('SELECT * FROM approval_requests WHERE id = ?', [$task['approval_request_id']]);
            if ($req !== null && $req['status'] === 'pending') {
                $this->db->update('approval_requests', ['status' => 'cancelled', 'completed_at' => now(), 'updated_at' => now()], ['id' => $req['id']]);
            }
        }
        $this->db->update('sales_picking_tasks', ['status' => 'cancelled', 'approval_stage' => null, 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_by' => $user['id'] ?? null, 'updated_at' => now()], ['id' => $task['id']]);
        $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'cancelled', 'Picking list ' . $task['picking_no'] . ' cancelled: ' . $reason . '. Picked goods go back to their location; no stock moved.', $user);
        $this->refresh((int) $task['order_id']);
    }

    /** @param array<string, mixed> $task @param array<string, mixed> $user */
    private function submitException(array $task, string $stage, string $title, array $user): void
    {
        $this->db->update('sales_picking_tasks', ['approval_stage' => $stage], ['id' => $task['id']]);
        $workflow = $stage === 'expired_override' ? 'sales_expired_dispatch_override' : 'sales_fulfillment_discrepancy';
        try {
            $req = App::approvals()->submit($workflow, self::SUBJECT, (int) $task['id'], 0.0, $title, $user, self::MODULE . '.confirm_picking');
        } catch (\Throwable $e) {
            $this->db->update('sales_picking_tasks', ['approval_stage' => null], ['id' => $task['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_picking_tasks', ['approval_request_id' => (int) $req['id']], ['id' => $task['id']]);
            $this->history((int) $task['order_id'], 'picking', (int) $task['id'], $stage . '_requested', ($stage === 'expired_override' ? 'Expired-batch override' : 'Discrepancy') . ' sent for approval.', $user);
        }
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $task = $this->task((int) $request['subject_id']);
        if ($task === null || $task['approval_stage'] === null) {
            return;
        }
        $actor = $this->db->first('SELECT * FROM users WHERE id = ?', [(int) $request['requested_by']]) ?? ['id' => null];
        $stage = (string) $task['approval_stage'];
        if (DispatchService::workflowOf($this->db, $request) !== ($stage === 'expired_override' ? 'sales_expired_dispatch_override' : 'sales_fulfillment_discrepancy')) {
            return;
        }
        $this->db->update('sales_picking_tasks', ['approval_stage' => null, 'approval_request_id' => null], ['id' => $task['id']]);
        if ($stage === 'expired_override') {
            if ($status === 'approved') {
                $this->db->execute("UPDATE sales_picking_items SET exception = 'expired_approved' WHERE task_id = ? AND exception = 'expired_pending'", [$task['id']]);
                $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'expired_override_approved', 'Expired-batch override approved.', $actor);
            } else {
                $this->db->execute("UPDATE sales_picking_items SET exception = 'none', picked_quantity = 0, serial_numbers = NULL WHERE task_id = ? AND exception = 'expired_pending'", [$task['id']]);
                $this->db->update('sales_picking_tasks', ['status' => 'picking'], ['id' => $task['id']]);
                $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'expired_override_rejected', 'Expired-batch override ' . $status . ' — pick another batch.', $actor);
            }
            return;
        }
        if ($status === 'approved') {
            $this->finalizeVerify($this->task((int) $task['id']), $actor);
        } else {
            $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'discrepancy_' . $status, 'Discrepancy ' . $status . ' — pick the missing quantity or correct the list.', $actor);
        }
    }

    /** @param array<string, mixed> $task @param array<string, mixed> $user */
    private function finalizeVerify(array $task, array $user): void
    {
        $n = $this->db->execute("UPDATE sales_picking_tasks SET status = 'verified', verified_by = ?, verified_at = ?, updated_at = ? WHERE id = ? AND status IN ('picked', 'partially_picked')",
            [$user['id'] ?? null, now(), now(), $task['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('This picking list was changed by someone else.');
        }
        $this->history((int) $task['order_id'], 'picking', (int) $task['id'], 'verified', 'Picking list ' . $task['picking_no'] . ' verified' . ((int) $task['has_discrepancy'] ? ' with a short pick (the rest can be picked again)' : '') . '.', $user);
        App::activity()->log('sales.picking_verified', 'Verified picking list ' . $task['picking_no'], 'sales_picking_task', (int) $task['id'], module: self::MODULE);
        $this->refresh((int) $task['order_id']);
    }

    // ================================================================ packing

    /** @return array<string, mixed>|null */
    public function package(int $id): ?array
    {
        return $this->db->first('SELECT p.*, o.order_number, o.status AS order_status, w.code AS warehouse_code, w.name AS warehouse_name, t.picking_no, u.name AS packed_by_name, cu.name AS created_by_name,
                (SELECT d.dispatch_no FROM sales_dispatch_packages dp JOIN sales_dispatches d ON d.id = dp.dispatch_id WHERE dp.package_id = p.id AND d.status <> \'cancelled\' ORDER BY d.id DESC LIMIT 1) AS dispatch_no,
                (SELECT d.id FROM sales_dispatch_packages dp JOIN sales_dispatches d ON d.id = dp.dispatch_id WHERE dp.package_id = p.id AND d.status <> \'cancelled\' ORDER BY d.id DESC LIMIT 1) AS dispatch_id
            FROM sales_packing_records p JOIN sales_orders o ON o.id = p.order_id JOIN warehouses w ON w.id = p.warehouse_id LEFT JOIN sales_picking_tasks t ON t.id = p.picking_task_id
            LEFT JOIN users u ON u.id = p.packed_by LEFT JOIN users cu ON cu.id = p.created_by WHERE p.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function packageFor(int $id, array $user): array
    {
        $p = $this->package($id) ?? throw new HttpException(404, 'Package not found.');
        self::assertWarehouse($user, (int) $p['warehouse_id']);
        return $p;
    }

    /** @return list<array<string, mixed>> */
    public function packageItems(int $packageId): array
    {
        return $this->db->select('SELECT k.*, oi.line_no, oi.product_name, oi.sku, oi.unit, b.batch_no, pi.location_id FROM sales_packing_items k JOIN sales_order_items oi ON oi.id = k.order_item_id
            JOIN sales_picking_items pi ON pi.id = k.picking_item_id LEFT JOIN inventory_batches b ON b.id = pi.batch_id WHERE k.package_id = ? ORDER BY oi.line_no', [$packageId]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function packages(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = self::scopeSql($user, 'p.warehouse_id');
        foreach (['status' => 'p.status', 'warehouse' => 'p.warehouse_id', 'order' => 'p.order_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        return $this->db->select("SELECT p.*, o.order_number, w.code AS warehouse_code, (SELECT COALESCE(SUM(quantity), 0) FROM sales_packing_items k WHERE k.package_id = p.id) AS quantity,
                (SELECT COUNT(*) FROM sales_packing_items k WHERE k.package_id = p.id) AS lines
            FROM sales_packing_records p JOIN sales_orders o ON o.id = p.order_id JOIN warehouses w ON w.id = p.warehouse_id WHERE {$w} ORDER BY p.id DESC LIMIT " . (int) $limit, $p);
    }

    /**
     * Picked quantities (of verified picking lists) not yet in a package, per picking line.
     * @return list<array<string, mixed>>
     */
    public function packable(int $orderId, ?int $warehouseId = null, ?int $exceptPackage = null): array
    {
        $rows = $this->db->select("SELECT pi.*, t.warehouse_id, t.picking_no, oi.line_no, oi.product_name, oi.sku, oi.unit, b.batch_no, l.code AS location_code,
                (SELECT COALESCE(SUM(k.quantity), 0) FROM sales_packing_items k JOIN sales_packing_records p ON p.id = k.package_id WHERE k.picking_item_id = pi.id AND p.status <> 'cancelled'"
                . ($exceptPackage !== null ? ' AND p.id <> ' . (int) $exceptPackage : '') . ") AS packed
            FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id JOIN sales_order_items oi ON oi.id = pi.order_item_id
            LEFT JOIN inventory_batches b ON b.id = pi.batch_id LEFT JOIN warehouse_locations l ON l.id = pi.location_id
            WHERE t.order_id = ? AND t.status = 'verified' AND pi.picked_quantity > 0" . ($warehouseId !== null ? ' AND t.warehouse_id = ?' : '') . ' ORDER BY oi.line_no, pi.id',
            $warehouseId !== null ? [$orderId, $warehouseId] : [$orderId]);
        $out = [];
        foreach ($rows as $r) {
            $left = Qty::fromDb($r['picked_quantity']) - Qty::fromDb($r['packed']);
            if ($left > 0) {
                $out[] = $r + ['left' => $left];
            }
        }
        return $out;
    }

    /**
     * Create (or edit, while open) a package. $data: warehouse_id, package_type, weight_kg, length_cm, width_cm,
     * height_cm, notes, items[picking item id] = {quantity, serial_numbers}.
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function savePackage(array $order, ?array $package, array $data, array $user): int
    {
        if ($package !== null && $package['status'] !== 'open') {
            throw new DomainRuleException('Only packages that are still being packed can be edited.');
        }
        if (!in_array($order['status'], self::FULFILLABLE, true)) {
            throw new DomainRuleException('The order is not open for fulfillment.');
        }
        $wh = $package !== null ? (int) $package['warehouse_id'] : (int) ($data['warehouse_id'] ?? 0);
        $avail = [];
        foreach ($this->packable((int) $order['id'], $wh, $package !== null ? (int) $package['id'] : null) as $r) {
            $avail[(int) $r['id']] = $r;
        }
        if ($avail === []) {
            throw new DomainRuleException('Nothing picked and verified is waiting to be packed in this warehouse.');
        }
        $type = (string) ($data['package_type'] ?? 'box');
        if (!isset(self::PACKAGE_TYPES[$type])) {
            throw ValidationException::withMessage('package_type', 'Choose the package type.');
        }
        $dim = [];
        foreach (['weight_kg' => 'Weight', 'length_cm' => 'Length', 'width_cm' => 'Width', 'height_cm' => 'Height'] as $k => $label) {
            $v = trim((string) ($data[$k] ?? ''));
            if ($v === '') {
                $dim[$k] = null;
                continue;
            }
            if (!preg_match('/^\d{1,6}(\.\d{1,3})?$/', $v) || (float) $v <= 0) {
                throw ValidationException::withMessage($k, "{$label}: enter a positive number (up to 3 decimals).");
            }
            $dim[$k] = $v;
        }
        $lines = [];
        foreach ((array) ($data['items'] ?? []) as $pid => $in) {
            if (!is_array($in) || !isset($avail[(int) $pid])) {
                continue;
            }
            $a = $avail[(int) $pid];
            $q = trim((string) ($in['quantity'] ?? '')) === '' ? 0 : Qty::parse(trim((string) $in['quantity']), 4);
            if ($q === null || $q < 0 || $q > $a['left']) {
                throw ValidationException::withMessage("items.{$pid}.quantity", "Line {$a['line_no']}: pack 0 to " . Qty::format($a['left']) . '.');
            }
            if ($q === 0) {
                continue;
            }
            $serials = null;
            if ($a['serial_numbers'] !== null) {
                $picked = StockLineService::serialList((string) $a['serial_numbers']);
                $packedElsewhere = [];
                foreach ($this->db->select("SELECT k.serial_numbers FROM sales_packing_items k JOIN sales_packing_records p ON p.id = k.package_id WHERE k.picking_item_id = ? AND p.status <> 'cancelled'"
                    . ($package !== null ? ' AND p.id <> ?' : ''), $package !== null ? [$pid, $package['id']] : [$pid]) as $r) {
                    $packedElsewhere = array_merge($packedElsewhere, StockLineService::serialList((string) $r['serial_numbers']));
                }
                $free = array_values(array_udiff($picked, $packedElsewhere, 'strcasecmp'));
                $chosen = StockLineService::serialList((string) ($in['serial_numbers'] ?? ''));
                if ($chosen === []) {
                    $chosen = array_slice($free, 0, intdiv($q, Qty::SCALE));
                }
                if (count($chosen) !== intdiv($q, Qty::SCALE) || array_udiff($chosen, $free, 'strcasecmp') !== []) {
                    throw ValidationException::withMessage("items.{$pid}.serial_numbers", "Line {$a['line_no']}: choose " . Qty::format($q) . ' of the picked serial numbers that are not packed yet.');
                }
                $serials = implode("\n", $chosen);
            }
            $lines[] = ['picking_item_id' => (int) $pid, 'order_item_id' => (int) $a['order_item_id'], 'quantity' => Qty::toDb($q), 'serial_numbers' => $serials];
        }
        if ($lines === []) {
            throw ValidationException::withMessage('items', 'Put at least one item in the package.');
        }
        $taskId = $avail[$lines[0]['picking_item_id']]['task_id'];
        $id = $this->db->transaction(function () use ($order, $package, $wh, $type, $dim, $data, $lines, $user, $taskId): int {
            $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$order['id']]);
            $row = $dim + ['package_type' => $type, 'notes' => mb_substr(trim((string) ($data['notes'] ?? '')), 0, 2000) ?: null, 'updated_by' => $user['id'] ?? null, 'updated_at' => now()];
            if ($package === null) {
                $no = (int) $this->db->scalar('SELECT COALESCE(MAX(package_no), 0) FROM sales_packing_records WHERE order_id = ?', [$order['id']]) + 1;
                $id = $this->db->insert('sales_packing_records', $row + ['package_ref' => $this->nextRef('sales_packing_records', 'package_ref', 'PKG'), 'order_id' => $order['id'], 'picking_task_id' => $taskId,
                    'warehouse_id' => $wh, 'package_no' => $no, 'status' => 'open', 'packing_date' => BusinessDate::today(), 'created_by' => $user['id'] ?? null, 'created_at' => now()]);
            } else {
                $id = (int) $package['id'];
                $this->db->update('sales_packing_records', $row, ['id' => $id]);
                $this->db->execute('DELETE FROM sales_packing_items WHERE package_id = ?', [$id]);
            }
            foreach ($lines as $l) {
                $this->db->insert('sales_packing_items', $l + ['package_id' => $id]);
            }
            return $id;
        });
        $p = $this->package($id);
        $this->history((int) $order['id'], 'package', $id, $package === null ? 'created' : 'edited', 'Package ' . $p['package_ref'] . ' (#' . $p['package_no'] . ') ' . ($package === null ? 'started' : 'edited') . ' with ' . count($lines) . ' line(s).', $user);
        $this->refresh((int) $order['id']);
        return $id;
    }

    /** Mark a package packed (sealed). @param array<string, mixed> $package @param array<string, mixed> $user */
    public function confirmPackage(array $package, array $user): void
    {
        if ($package['status'] !== 'open') {
            throw new DomainRuleException('Only packages being packed can be confirmed.');
        }
        if (!$this->db->scalar('SELECT 1 FROM sales_packing_items WHERE package_id = ?', [$package['id']])) {
            throw new DomainRuleException('The package is empty.');
        }
        $n = $this->db->execute("UPDATE sales_packing_records SET status = 'packed', packed_by = ?, packed_at = ?, updated_at = ? WHERE id = ? AND status = 'open'", [$user['id'] ?? null, now(), now(), $package['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('This package was changed by someone else.');
        }
        $this->history((int) $package['order_id'], 'package', (int) $package['id'], 'packed', 'Package ' . $package['package_ref'] . ' packed' . ($package['weight_kg'] !== null ? ' (' . rtrim(rtrim((string) $package['weight_kg'], '0'), '.') . ' kg)' : '') . '.', $user);
        App::activity()->log('sales.package_packed', 'Packed package ' . $package['package_ref'], 'sales_packing_record', (int) $package['id'], module: self::MODULE);
        $this->refresh((int) $package['order_id']);
    }

    /** @param array<string, mixed> $package @param array<string, mixed> $user */
    public function cancelPackage(array $package, string $reason, array $user): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        if (!in_array($package['status'], ['open', 'packed'], true)) {
            throw new DomainRuleException('Dispatched packages cannot be cancelled here.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_dispatch_packages dp JOIN sales_dispatches d ON d.id = dp.dispatch_id WHERE dp.package_id = ? AND d.status <> 'cancelled'", [$package['id']])) {
            throw new DomainRuleException('The package is on a dispatch. Cancel the dispatch first.');
        }
        $this->db->update('sales_packing_records', ['status' => 'cancelled', 'cancel_reason' => mb_substr($reason, 0, 255), 'updated_by' => $user['id'] ?? null, 'updated_at' => now()], ['id' => $package['id']]);
        $this->history((int) $package['order_id'], 'package', (int) $package['id'], 'cancelled', 'Package ' . $package['package_ref'] . ' unpacked: ' . $reason . '.', $user);
        $this->refresh((int) $package['order_id']);
    }

    // ================================================================ history and helpers

    /** @return list<array<string, mixed>> */
    public function orderHistory(int $orderId, ?string $type = null, ?int $recordId = null): array
    {
        $sql = 'SELECT h.*, u.name AS user_name FROM sales_fulfillment_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.order_id = ?';
        $p = [$orderId];
        if ($type !== null) {
            $sql .= ' AND h.record_type = ? AND h.record_id = ?';
            array_push($p, $type, (int) $recordId);
        }
        return $this->db->select($sql . ' ORDER BY h.id DESC LIMIT 500', $p);
    }

    /** @param array<string, mixed>|null $user */
    public function history(int $orderId, string $type, int $recordId, string $event, string $description, ?array $user): void
    {
        $this->db->insert('sales_fulfillment_history', ['order_id' => $orderId, 'record_type' => $type, 'record_id' => $recordId, 'event' => $event, 'description' => mb_substr($description, 0, 500),
            'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    public function nextRef(string $table, string $column, string $prefix): string
    {
        $max = 0;
        foreach ($this->db->select('SELECT ' . $this->db->identifier($column) . ' AS r FROM ' . $this->db->identifier($table) . ' ORDER BY id DESC LIMIT 20') as $r) {
            $max = max($max, (int) substr((string) $r['r'], strlen($prefix) + 1));
        }
        return $prefix . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }

    /** Users who may pick in a warehouse. @return list<array<string, mixed>> */
    public function pickers(int $warehouseId): array
    {
        $out = [];
        foreach ($this->db->select("SELECT * FROM users WHERE status = 'active' AND deleted_at IS NULL ORDER BY name") as $u) {
            if (App::gate()->allows($u, self::MODULE . '.confirm_picking') && (($ids = self::warehouseIds($u)) === null || in_array($warehouseId, $ids, true))) {
                $out[] = $u;
            }
        }
        return $out;
    }

    private function assertAssignable(int $userId, int $warehouseId): void
    {
        if (!in_array($userId, array_map(static fn ($u) => (int) $u['id'], $this->pickers($warehouseId)), true)) {
            throw ValidationException::withMessage('assigned_to', 'Choose someone who may pick in this warehouse.');
        }
    }

    /** @param array<string, mixed> $a */
    private function openReserved(array $a): int
    {
        if ($a['reservation_item_id'] === null) {
            return 0;
        }
        $ri = $this->db->first('SELECT ri.*, r.status FROM inventory_reservation_items ri JOIN inventory_reservations r ON r.id = ri.reservation_id WHERE ri.id = ?', [$a['reservation_item_id']]);
        if ($ri === null || !in_array($ri['status'], ['active', 'partially_fulfilled'], true)) {
            return 0;
        }
        return max(0, Qty::fromDb($ri['quantity']) - Qty::fromDb($ri['qty_fulfilled']) - Qty::fromDb($ri['qty_released']));
    }

    /** @param array<string, mixed> $ch @param array<string, mixed> $cfg */
    private function suggestion(array $ch, array $cfg): string
    {
        $parts = [];
        if ($ch['batch_id'] !== null) {
            $b = $this->db->first('SELECT batch_no, expiry_date FROM inventory_batches WHERE id = ?', [$ch['batch_id']]);
            $parts[] = 'Batch ' . ($b['batch_no'] ?? '?') . (!empty($b['expiry_date']) ? ' (expires ' . $b['expiry_date'] . ', ' . BatchSerialService::expiryStatus($b['expiry_date']) . ')' : '');
        }
        if ($ch['location_id'] !== null) {
            $parts[] = 'at ' . $this->db->scalar('SELECT code FROM warehouse_locations WHERE id = ?', [$ch['location_id']]);
        }
        if ($cfg['serial_tracking']) {
            $parts[] = 'scan the serial numbers';
        }
        $policy = (string) App::settings()->get('inventory_removal_method', 'fefo') === 'fifo' ? 'FIFO' : 'FEFO';
        return $parts === [] ? 'Any location' : implode(' ', $parts) . ' — ' . $policy;
    }

    private function skuMatches(int $productId, ?int $variantId, string $code): bool
    {
        $code = strtoupper($code);
        $p = $this->db->first('SELECT sku, product_code, barcode FROM products WHERE id = ?', [$productId]);
        $v = $variantId !== null ? $this->db->first('SELECT sku, barcode FROM product_variants WHERE id = ?', [$variantId]) : null;
        $codes = array_map(static fn ($c) => strtoupper((string) $c), array_filter([$v['sku'] ?? null, $v['barcode'] ?? null, $variantId === null ? ($p['sku'] ?? null) : null,
            $variantId === null ? ($p['barcode'] ?? null) : null, $variantId === null ? ($p['product_code'] ?? null) : null]));
        return in_array($code, $codes, true);
    }

    private function serialInOtherPick(string $serial, int $productId, int $exceptItem): bool
    {
        foreach ($this->db->select("SELECT pi.id, pi.serial_numbers FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id
            WHERE pi.product_id = ? AND pi.id <> ? AND pi.serial_numbers IS NOT NULL AND t.status <> 'cancelled'
            AND NOT EXISTS (SELECT 1 FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE di.picking_item_id = pi.id AND d.status IN ('dispatched', 'delivered', 'failed'))", [$productId, $exceptItem]) as $r) {
            if (in_array(strtoupper($serial), array_map('strtoupper', StockLineService::serialList((string) $r['serial_numbers'])), true)) {
                return true;
            }
        }
        return false;
    }
}
