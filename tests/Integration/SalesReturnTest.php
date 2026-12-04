<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Inventory\EntryService;
use App\Services\Sales\Returns\ReturnReasonService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Qty;
use Tests\Support\ReturnsFixture;
use Tests\TestCase;

/**
 * Phase 10A: return requests, eligibility, approvals, pickup, receiving, inspection, stock treatment through the
 * Phase 7 services, restocking, reversal, duplicate prevention, permissions and audit — on a real dispatched order
 * (Lamp ×3 at ₹1,000 + 18 %, Gift box ×4 at ₹500 + 5 %; stock cost ₹100 each).
 */
final class SalesReturnTest extends TestCase
{
    use ReturnsFixture;

    private SalesReturnService $svc;

    public function setUp(): void
    {
        $this->freshDatabase();
        $this->buildReturnsFixture();
        $this->svc = new SalesReturnService(App::db());
    }

    /** @param array<int, string> $qty product id => quantity */
    private function ret(array $qty, bool $submit = true, ?int $orderId = null, array $extra = []): array
    {
        $orderId ??= $this->order;
        $items = [];
        foreach ($qty as $pid => $q) {
            $items[$this->orderItem($orderId, $pid)] = ['quantity' => $q];
        }
        $id = $this->svc->create((new SalesOrderService(App::db()))->find($orderId), $extra + ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'courier_pickup',
            'items' => $items, 'submit' => $submit ? '1' : ''], $this->root);
        return $this->svc->find($id);
    }

    private function approved(array $qty): array
    {
        $r = $this->ret($qty);
        $this->svc->approve($r, $this->root, 'OK');
        return $this->svc->find((int) $r['id']);
    }

    private function receive(array $ret, array $qty, array $extra = []): array
    {
        $items = [];
        foreach ($this->svc->items((int) $ret['id']) as $it) {
            if (isset($qty[(int) $it['product_id']])) {
                $items[$it['id']] = ['quantity' => $qty[(int) $it['product_id']]];
            }
        }
        $id = $this->svc->receive($this->svc->find((int) $ret['id']), $extra + ['warehouse_id' => $this->wh, 'received_date' => '2026-11-25', 'items' => $items], $this->root);
        return $this->svc->receipt($id);
    }

    /** @param array<int, array<string, string>> $outcomes product id => [outcome => qty] */
    private function inspect(array $ret, array $receipt, array $outcomes, bool $complete = true): array
    {
        $items = [];
        foreach ($this->svc->receiptItems((int) $receipt['id']) as $rx) {
            foreach ($outcomes[(int) $rx['product_id']] ?? [] as $o => $q) {
                $items[$rx['id']][$o] = ['quantity' => $q, 'notes' => $o === 'rejected' ? 'Not our product' : ''];
            }
        }
        $id = $this->svc->saveInspection($this->svc->find((int) $ret['id']), $receipt, ['inspection_date' => '2026-11-26', 'quarantine_location_id' => $this->loc['QUAR'],
            'damaged_location_id' => $this->loc['DMG'], 'defective_location_id' => $this->loc['DEF'], 'items' => $items], $this->root, $complete);
        return $this->svc->inspection($id);
    }

    public function testFullOrderReturnFlowsToAvailableStockOnlyAfterRestock(): void
    {
        $sellableBefore = [$this->stock($this->p1, 'sellable'), $this->stock($this->p2, 'sellable')];
        $this->assertSame(['47', '46'], $sellableBefore);
        $r = $this->ret([$this->p1 => '3', $this->p2 => '4']);
        $this->assertSame(['requested', 'full', 'RET-000001'], [$r['status'], $r['return_type'], $r['return_no']]);
        $this->assertSame([500000, 0, 64000, 564000], [Money::fromDb($r['items_taxable']), Money::fromDb($r['items_discount']), Money::fromDb($r['items_tax']), Money::fromDb($r['return_value'])],
            'value from the posted invoice: ₹3,000 + ₹540 and ₹2,000 + ₹100');
        $this->assertTrue($r['invoice_id'] !== null);
        $this->svc->approve($r, $this->root);
        $this->svc->schedulePickup($this->svc->find((int) $r['id']), ['pickup_method' => 'courier_pickup', 'carrier_name' => 'Delhivery', 'tracking_number' => 'RV12345', 'pickup_date' => '2026-11-22',
            'expected_delivery_date' => '2026-11-25'], $this->root);
        $this->svc->markInTransit($this->svc->find((int) $r['id']), $this->root, '2026-11-22');
        $this->assertSame('in_transit', $this->svc->find((int) $r['id'])['status']);
        $rc = $this->receive($r, [$this->p1 => '3', $this->p2 => '4']);
        $this->assertSame('received', $this->svc->find((int) $r['id'])['status']);
        $this->assertSame(['47', '46', '0'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p2, 'sellable'), $this->stock($this->p1, 'quarantine')], 'receiving posts no stock');
        $ins = $this->inspect($r, $rc, [$this->p1 => ['sellable' => '3'], $this->p2 => ['sellable' => '4']]);
        $this->assertSame('completed', $ins['status']);
        $this->assertSame('accepted', $this->svc->find((int) $r['id'])['status']);
        $this->assertSame(['47', '3', '3'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p1, 'quarantine'), $this->stock($this->p1, 'quarantine', $this->loc['QUAR'])],
            'sellable returns wait in quarantine — not available');
        $entry = App::db()->first('SELECT * FROM inventory_entries WHERE id = ?', [$ins['inventory_entry_id']]);
        $this->assertSame(['inward', 'customer_return', 'posted', 'customer_return', (string) $ins['id'], 'RET-000001'],
            [$entry['direction'], $entry['entry_type'], $entry['status'], $entry['source_document_type'], (string) $entry['source_document_id'], $entry['source_reference']]);
        $this->assertSame('100.0000', number_format((float) App::db()->scalar('SELECT unit_cost FROM inventory_entry_items WHERE entry_id = ? LIMIT 1', [$entry['id']]), 4, '.', ''), 'original dispatch cost carried back');
        $this->svc->requestRestock($this->svc->find((int) $r['id']), $ins, $this->root);
        $ins = $this->svc->inspection((int) $ins['id']);
        $this->assertSame('restocked', $ins['restock_status']);
        $this->assertSame(['50', '0', '50', '0'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p1, 'quarantine'), $this->stock($this->p2, 'sellable'), $this->stock($this->p2, 'quarantine')]);
        $adj = App::db()->first('SELECT * FROM inventory_adjustments WHERE id = ?', [$ins['restock_adjustment_id']]);
        $this->assertSame(['condition_change', 'posted', 'sales_return_restock', (string) $ins['id']], [$adj['reason'], $adj['status'], $adj['source_document_type'], (string) $adj['source_document_id']]);
        $this->svc->complete($this->svc->find((int) $r['id']), $this->root, 'Closed');
        $done = $this->svc->find((int) $r['id']);
        $this->assertSame('completed', $done['status']);
        $this->assertSame(['3', '3', '0', '3'], array_map(static fn ($v) => Qty::format(Qty::fromDb($v)), array_values(array_intersect_key($this->svc->items((int) $r['id'])[0], array_flip(['received_quantity', 'accepted_quantity', 'rejected_quantity', 'restocked_quantity'])))));
        $this->assertSame(['draft', 'requested', 'approved', 'pickup_scheduled', 'in_transit', 'received', 'accepted', 'completed'], array_column($this->svc->statusHistory((int) $r['id']), 'to_status'));
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->cancel($done, $this->root, 'late'), 'cancelled only before');
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->reverseInspection($done, $ins, $this->root, 'oops'), 'return is completed');
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->complete($done, $this->root), 'after all received goods');
    }

    public function testPartialAndMultipleReturnsNeverExceedTheDispatchedQuantity(): void
    {
        $first = $this->ret([$this->p1 => '1']);
        $this->assertSame('partial', $first['return_type']);
        $this->assertSame([118000], [Money::fromDb($first['return_value'])]);
        $second = $this->ret([$this->p1 => '2', $this->p2 => '1']);
        $lines = $this->svc->eligibleLines((new SalesOrderService(App::db()))->find($this->order));
        $this->assertSame(['0', '3'], [Qty::format($lines[$this->orderItem($this->order, $this->p1)]['eligible']), Qty::format($lines[$this->orderItem($this->order, $this->p2)]['eligible'])]);
        $this->assertThrows(ValidationException::class, fn () => $this->ret([$this->p1 => '1']), 'at most 0 can be returned');
        $this->assertThrows(ValidationException::class, fn () => $this->ret([$this->p2 => '4']), 'at most 3');
        $this->assertSame('1', Qty::format(Qty::fromDb($this->svc->items((int) $second['id'])[0]['previously_returned'])));
        // A rejected or cancelled return frees its quantity again.
        $this->svc->reject($first, $this->makeUser('appr@example.com', ['super-admin'], name: 'Approver'), 'Outside policy');
        $this->assertSame('rejected', $this->svc->find((int) $first['id'])['status']);
        $third = $this->ret([$this->p1 => '1']);
        $this->assertSame('requested', $third['status']);
        $this->svc->cancel($third, $this->root, 'Customer withdrew');
        $this->assertSame('1', Qty::format($this->svc->eligibleLines((new SalesOrderService(App::db()))->find($this->order))[$this->orderItem($this->order, $this->p1)]['eligible']));
        // Goods never sent back and goods rejected at inspection free the line too; accepted goods do not.
        $r = $this->svc->find((int) $second['id']);
        $this->svc->approve($r, $this->root);
        $rc = $this->receive($r, [$this->p1 => '2']);
        $this->inspect($r, $rc, [$this->p1 => ['sellable' => '1', 'rejected' => '1']]);
        $this->assertSame('partially_accepted', $this->svc->find((int) $r['id'])['status']);
        $e = $this->svc->eligibleLines((new SalesOrderService(App::db()))->find($this->order));
        $this->assertSame(['2', '4'], [Qty::format($e[$this->orderItem($this->order, $this->p1)]['eligible']), Qty::format($e[$this->orderItem($this->order, $this->p2)]['eligible'])],
            'Lamp: 3 dispatched − 1 accepted; Gift box: the requested 1 never arrived');
        // An undispatched order cannot be returned; the draft quantity is validated against the line.
        $open = $this->returnsOrder([[$this->p1, '1']], false);
        $this->assertThrows(DomainRuleException::class, fn () => $this->ret([$this->p1 => '1'], true, $open), 'Nothing has been dispatched');
        $this->assertThrows(ValidationException::class, fn () => $this->ret([$this->p1 => '0']), 'at least one line');
    }

    public function testApprovalWorkflowRejectionAndServerSideTransitions(): void
    {
        $db = App::db();
        $wf = (int) $db->scalar("SELECT id FROM approval_workflows WHERE workflow_key = 'sales_return'");
        $db->update('approval_workflows', ['is_active' => 1], ['id' => $wf]);
        $db->insert('approval_workflow_steps', ['workflow_id' => $wf, 'step_order' => 1, 'name' => 'Returns head', 'approver_type' => 'permission', 'min_amount' => '2000.00', 'created_at' => now(), 'updated_at' => now()]);
        $small = $this->ret([$this->p2 => '1']);
        $this->assertSame('requested', $small['status'], '₹525 is below the ₹2,000 step: a direct decision');
        $big = $this->ret([$this->p1 => '3']);
        $this->assertSame('pending_approval', $big['status'], '₹3,540 needs the workflow');
        $this->assertTrue($big['approval_request_id'] !== null);
        $this->assertThrows(\App\Exceptions\AuthorizationException::class, fn () => $this->svc->approve($big, $this->root) ?? null, 'own request');
        $head = $this->makeUser('head@example.com', [], name: 'Returns head');
        $this->grant($head, ['view', 'view_all', 'approve', 'reject']);
        $this->svc->approve($this->svc->find((int) $big['id']), $head, 'Fine');
        $this->assertSame(['approved', (string) $head['id']], [$this->svc->find((int) $big['id'])['status'], (string) $this->svc->find((int) $big['id'])['approved_by']]);
        $this->svc->reject($this->svc->find((int) $small['id']), $head, 'Damage caused by the customer');
        $s = $this->svc->find((int) $small['id']);
        $this->assertSame(['rejected', 'Damage caused by the customer'], [$s['status'], $s['rejection_reason']]);
        // Status changes are validated on the server.
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->approve($s, $this->root), 'Only requested returns');
        $this->assertThrows(DomainRuleException::class, fn () => $this->receive($s, [$this->p2 => '1']), 'once the return is approved');
        $draft = $this->ret([$this->p2 => '1'], false);
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->schedulePickup($draft, ['pickup_method' => 'courier_pickup'], $this->root), 'after the return is approved');
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->markInTransit($this->svc->find((int) $big['id']), $this->root), 'scheduled pickup');
        $this->assertThrows(ValidationException::class, fn () => $this->svc->reject($this->svc->find((int) $draft['id']), $head, ''), 'reason');
    }

    private function grant(array $user, array $actions): void
    {
        foreach ($actions as $a) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', ['sales_returns.' . $a]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    public function testPartialInspectionDamagedDefectiveAndRejectedStock(): void
    {
        $r = $this->approved([$this->p1 => '3', $this->p2 => '4']);
        $this->assertThrows(ValidationException::class, fn () => $this->receive($r, [$this->p1 => '4']), 'still expected');
        $rc = $this->receive($r, [$this->p1 => '3', $this->p2 => '4']);
        $this->assertThrows(ValidationException::class, fn () => $this->inspect($r, $rc, [$this->p1 => ['sellable' => '2', 'damaged' => '2']]), 'only 3 received');
        $this->assertThrows(ValidationException::class, fn () => $this->inspect($r, $rc, [$this->p1 => ['sellable' => '1']]), 'classify all 3');
        $draft = $this->inspect($r, $rc, [$this->p1 => ['sellable' => '1']], false);
        $this->assertSame(['draft', 'under_inspection'], [$draft['status'], $this->svc->find((int) $r['id'])['status']]);
        $this->assertSame('0', $this->stock($this->p1, 'quarantine'), 'a draft inspection posts nothing');
        $ins = $this->inspect($r, $rc, [$this->p1 => ['sellable' => '1', 'damaged' => '1', 'defective' => '1'], $this->p2 => ['needs_repair' => '1', 'non_resellable' => '1', 'rejected' => '2']]);
        $this->assertSame((int) $draft['id'], (int) $ins['id'], 'the draft is completed, not duplicated');
        $this->assertSame('partially_accepted', $this->svc->find((int) $r['id'])['status']);
        $this->assertSame(['47', '1', '2', '1', '1'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p1, 'quarantine'), $this->stock($this->p1, 'damaged'),
            $this->stock($this->p1, 'damaged', $this->loc['DMG']), $this->stock($this->p1, 'damaged', $this->loc['DEF'])], 'defective goods kept in their own location');
        $this->assertSame(['46', '1', '1'], [$this->stock($this->p2, 'sellable'), $this->stock($this->p2, 'quarantine'), $this->stock($this->p2, 'damaged')], 'rejected 2 never enter stock');
        $items = $this->svc->items((int) $r['id']);
        $q = static fn (array $it, string $k): string => Qty::format(Qty::fromDb($it[$k]));
        $this->assertSame(['3', '0', '2'], [$q($items[0], 'accepted_quantity'), $q($items[0], 'rejected_quantity'), $q($items[0], 'damaged_quantity')]);
        $this->assertSame(['2', '2', '1'], [$q($items[1], 'accepted_quantity'), $q($items[1], 'rejected_quantity'), $q($items[1], 'damaged_quantity')]);
        $lines = App::db()->select('SELECT return_condition, stock_state, quantity FROM inventory_entry_items WHERE entry_id = ? ORDER BY line_no', [$ins['inventory_entry_id']]);
        $this->assertSame(['restock_pending', 'damaged', 'damaged', 'inspection', 'damaged', 'rejected'], array_column($lines, 'return_condition'));
        // Restocking moves only the sellable lamp; needs-repair stock stays in quarantine.
        $this->svc->requestRestock($this->svc->find((int) $r['id']), $ins, $this->root);
        $this->assertSame(['48', '0', '46', '1'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p1, 'quarantine'), $this->stock($this->p2, 'sellable'), $this->stock($this->p2, 'quarantine')]);
    }

    public function testDuplicateStockMovementsArePrevented(): void
    {
        $r = $this->approved([$this->p1 => '2']);
        $rc = $this->receive($r, [$this->p1 => '2']);
        $ins = $this->inspect($r, $rc, [$this->p1 => ['sellable' => '2']]);
        $moves = (int) App::db()->scalar('SELECT COUNT(*) FROM inventory_stock_movements');
        $this->assertThrows(DomainRuleException::class, fn () => $this->inspect($r, $rc, [$this->p1 => ['sellable' => '2']]), 'already been inspected');
        $this->assertThrows(DomainRuleException::class, fn () => App::db()->transaction(fn () => (new EntryService(App::db()))->linkSource((new EntryService(App::db()))->find(
            (new EntryService(App::db()))->postFromSource(['entry_type' => 'customer_return', 'warehouse_id' => $this->wh, 'entry_date' => '2026-11-26', 'lines' => [['product_id' => $this->p1, 'quantity' => '1',
                'return_condition' => 'sellable']]], $this->root, 'customer_return', (int) $ins['id'], 'dup', [], 'inward')), 'customer_return', (int) $ins['id'], $this->root)), 'already linked');
        $this->assertSame($moves, (int) App::db()->scalar('SELECT COUNT(*) FROM inventory_stock_movements'), 'the duplicate posting was rolled back');
        $this->svc->requestRestock($this->svc->find((int) $r['id']), $ins, $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->requestRestock($this->svc->find((int) $r['id']), $this->svc->inspection((int) $ins['id']), $this->root), 'already been restocked');
        $this->assertThrows(DomainRuleException::class, fn () => App::db()->transaction(fn () => (new \App\Services\Inventory\AdjustmentService(App::db()))->postFromSource(['warehouse_id' => $this->wh,
            'reason' => 'condition_change', 'adjustment_date' => '2026-11-27', 'lines' => []], $this->root, 'sales_return_restock', (int) $ins['id'], 'dup')), 'already posted a stock adjustment');
        $this->assertSame('49', $this->stock($this->p1, 'sellable'));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM inventory_adjustments WHERE source_document_type = 'sales_return_restock'"));
        // The same form submitted twice creates one return.
        $order = (new SalesOrderService(App::db()))->find($this->order);
        $data = ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'courier_pickup', 'idempotency_key' => 'form-123', 'items' => [$this->orderItem($this->order, $this->p2) => ['quantity' => '1']]];
        $this->assertSame($this->svc->create($order, $data, $this->root), $this->svc->create($order, $data, $this->root));
    }

    public function testReversingAnInspectionReversesItsStockDocument(): void
    {
        $r = $this->approved([$this->p1 => '2']);
        $rc = $this->receive($r, [$this->p1 => '2']);
        $ins = $this->inspect($r, $rc, [$this->p1 => ['damaged' => '2']]);
        $this->assertSame('2', $this->stock($this->p1, 'damaged'));
        $this->svc->reverseInspection($this->svc->find((int) $r['id']), $ins, $this->root, 'Wrong classification');
        $this->assertSame(['0', 'received', 'reversed'], [$this->stock($this->p1, 'damaged'), $this->svc->find((int) $r['id'])['status'], $this->svc->inspection((int) $ins['id'])['status']]);
        $this->assertSame('reversed', App::db()->scalar('SELECT status FROM inventory_entries WHERE id = ?', [$ins['inventory_entry_id']]));
        $this->assertTrue((int) App::db()->scalar("SELECT COUNT(*) FROM inventory_stock_movements WHERE source_type = 'inward' AND source_id = ?", [$ins['inventory_entry_id']]) >= 2, 'movements kept, reversal added');
        $again = $this->inspect($r, $rc, [$this->p1 => ['sellable' => '2']]);
        $this->assertSame(['2', '0', 'accepted'], [$this->stock($this->p1, 'quarantine'), $this->stock($this->p1, 'damaged'), $this->svc->find((int) $r['id'])['status']]);
        $this->assertSame('0', Qty::format(Qty::fromDb($this->svc->items((int) $r['id'])[0]['damaged_quantity'])));
        $this->assertTrue((int) $again['id'] !== (int) $ins['id']);
    }

    public function testRestockApprovalWorkflowAndRejection(): void
    {
        $db = App::db();
        $wf = (int) $db->scalar("SELECT id FROM approval_workflows WHERE workflow_key = 'sales_return_restock'");
        $db->update('approval_workflows', ['is_active' => 1], ['id' => $wf]);
        $db->insert('approval_workflow_steps', ['workflow_id' => $wf, 'step_order' => 1, 'name' => 'Stock controller', 'approver_type' => 'permission', 'min_amount' => '0.00', 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->approved([$this->p1 => '2']);
        $ins = $this->inspect($r, $this->receive($r, [$this->p1 => '2']), [$this->p1 => ['sellable' => '2']]);
        $this->svc->requestRestock($this->svc->find((int) $r['id']), $ins, $this->root);
        $ins = $this->svc->inspection((int) $ins['id']);
        $this->assertSame(['pending_approval', '2', '47'], [$ins['restock_status'], $this->stock($this->p1, 'quarantine'), $this->stock($this->p1, 'sellable')]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->complete($this->svc->find((int) $r['id']), $this->root), 'still open');
        $ctrl = $this->makeUser('ctrl@example.com', [], name: 'Stock controller');
        $this->grant($ctrl, ['view', 'view_all', 'approve', 'reject']);
        App::approvals()->reject((int) $ins['restock_request_id'], $ctrl, 'Repack first');
        $this->assertSame(['rejected', '2'], [$this->svc->inspection((int) $ins['id'])['restock_status'], $this->stock($this->p1, 'quarantine')]);
        $this->svc->requestRestock($this->svc->find((int) $r['id']), $this->svc->inspection((int) $ins['id']), $this->root);
        App::approvals()->approve((int) $this->svc->inspection((int) $ins['id'])['restock_request_id'], $ctrl, 'Repacked');
        $this->assertSame(['restocked', '0', '49'], [$this->svc->inspection((int) $ins['id'])['restock_status'], $this->stock($this->p1, 'quarantine'), $this->stock($this->p1, 'sellable')]);
    }

    public function testScopeReasonsAndAudit(): void
    {
        $r = $this->ret([$this->p1 => '1']);
        $other = $this->returnsOrder([[$this->p2, '2']], true);
        App::db()->update('sales_orders', ['seller_account_id' => null, 'platform_id' => null, 'order_source' => 'manual'], ['id' => $other]);
        $r2 = $this->ret([$this->p2 => '1'], true, $other);
        $op = $this->makeUser('op@example.com', [], name: 'Operator');
        $this->grant($op, ['view', 'view_assigned']);
        App::db()->insert('user_resource_assignments', ['user_id' => $op['id'], 'resource_type' => 'seller_account', 'resource_id' => $this->account, 'created_at' => now()]);
        App::flushAuthorization();
        $this->assertSame([$r['return_no']], array_column($this->svc->paginate($op, [], 1, 50)->items, 'return_no'));
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $this->svc->findFor((int) $r2['id'], $op), 'not found');
        $this->assertSame((int) $r['id'], (int) $this->svc->findFor((int) $r['id'], $op)['id']);
        // Warehouse staff see the returns received at their assigned warehouses; selected-partner scope works through the GSTIN.
        $whUser = $this->makeUser('wh@example.com', [], name: 'Warehouse');
        $this->grant($whUser, ['view', 'view_assigned']);
        $this->assertSame(0, $this->svc->paginate($whUser, [], 1, 50)->total);
        App::db()->insert('user_resource_assignments', ['user_id' => $whUser['id'], 'resource_type' => 'warehouse', 'resource_id' => $this->wh, 'created_at' => now()]);
        App::flushAuthorization();
        $this->assertSame(2, $this->svc->paginate($whUser, [], 1, 50)->total);
        $partnerUser = $this->makeUser('pv@example.com', [], name: 'Partner view');
        $this->grant($partnerUser, ['view']);
        App::db()->insert('user_data_scope_overrides', ['user_id' => $partnerUser['id'], 'module_id' => (int) App::db()->scalar("SELECT id FROM modules WHERE module_key = 'sales_returns'"),
            'scope' => 'selected_partners', 'resource_ids' => json_encode([999]), 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        $this->assertSame(0, $this->svc->paginate($partnerUser, [], 1, 50)->total);
        // Reasons are a managed master, never hardcoded.
        $rs = new ReturnReasonService(App::db());
        $id = $rs->save(null, ['code' => 'LATE', 'name' => 'Arrived too late', 'responsibility' => 'logistics', 'sort_order' => '95'], $this->root);
        $rs->setStatus($rs->find($this->reasonId('CHANGED_MIND')), false, $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->ret([$this->p2 => '1'], true, null, ['reason_id' => $this->reasonId('CHANGED_MIND')]), 'active return reason');
        $this->assertThrows(ValidationException::class, fn () => $this->ret([$this->p2 => '1'], true, null, ['reason_id' => $this->reasonId('OTHER')]), 'needs comments');
        $this->assertSame('requested', $this->ret([$this->p2 => '1'], true, null, ['reason_id' => $id])['status']);
        $this->assertSame(10, count($rs->list()));
        // Audit trail with old and new values.
        $this->svc->addNote($this->svc->find((int) $r['id']), 'Customer called', $this->root);
        $logs = App::db()->select("SELECT action FROM activity_logs WHERE module = 'sales_returns' ORDER BY id");
        foreach (['sales.return_created', 'sales.return_submitted', 'sales.return_reason_created', 'sales.return_reason_deactivated', 'sales.return_note_added'] as $a) {
            $this->assertTrue(in_array($a, array_column($logs, 'action'), true), $a);
        }
        $deact = App::db()->first("SELECT old_values, new_values FROM activity_logs WHERE action = 'sales.return_reason_deactivated'");
        $this->assertContains('active', (string) $deact['old_values']);
        $this->assertContains('inactive', (string) $deact['new_values']);
    }

    public function testDashboardAndReportFigures(): void
    {
        $a = $this->approved([$this->p1 => '2', $this->p2 => '2']);
        $this->inspect($a, $this->receive($a, [$this->p1 => '2', $this->p2 => '2']), [$this->p1 => ['sellable' => '1', 'defective' => '1'], $this->p2 => ['rejected' => '2']]);
        $b = $this->ret([$this->p1 => '1'], true, null, ['reason_id' => $this->reasonId('CHANGED_MIND')]);
        $this->svc->cancel($this->ret([$this->p2 => '1']), $this->root, 'No longer needed');
        $rep = new \App\Services\Sales\Returns\SalesReturnReportService(App::db());
        $f = \App\Services\Sales\Returns\SalesReturnReportService::normalize(['from' => '2026-11-01', 'to' => '2026-11-30']);
        $d = $rep->dashboard($this->root, $f);
        $this->assertSame([3, 1, 1, 1, 1, 0], [$d['counts']['total'], $d['counts']['pending_approval'], $d['counts']['accepted'], $d['counts']['cancelled'], $d['counts']['received'], $d['counts']['completed']]);
        $this->assertSame(['5', '4', '2', '2', '1', '0'], array_map(static fn (int $v): string => Qty::format($v), array_values($d['qty'])), 'requested 2+2+1, received 4, accepted 1+1, rejected 2, damaged 1');
        $this->assertSame([459000, 236000], [$d['values']['requested'], $d['values']['accepted']], 'requested: lamps 2 × ₹1,180 + gift boxes 2 × ₹525 + lamp ₹1,180; accepted: the 2 lamps');
        $this->assertSame(['Lamp', 'Gift box'], array_column($d['by_product'], 'name'));
        $this->assertSame([['Customer changed mind', 1], ['Damaged product', 1]], array_map(static fn ($r) => [$r['name'], (int) $r['n']], $d['by_reason']), 'cancelled returns are not counted');
        $p = $rep->run($this->root, 'product', $f);
        $lamp = $p['rows'][0];
        $this->assertSame(['Lamp', 2, '3', '2', '2', '0', '1', '0'], [$lamp['name'], $lamp['returns'], $lamp['qty'], $lamp['received'], $lamp['accepted'], $lamp['rejected'], $lamp['damaged'], $lamp['restocked']]);
        $acc = $rep->run($this->root, 'acceptance', $f);
        $this->assertSame(['100.0%', '0.0%'], array_column($acc['rows'], 'rate'));
        $pl = $rep->run($this->root, 'platform', $f);
        $this->assertSame([['Amazon', 2, '5', '100.0%']], array_map(static fn ($r) => [$r['name'], $r['returns'], $r['qty'], $r['share']], $pl['rows']));
        $dm = $rep->run($this->root, 'damaged', $f);
        $this->assertSame([['Defective', '1', 'Damaged']], array_map(static fn ($r) => [$r['outcome'], $r['qty'], $r['stock']], $dm['rows']));
        $wh = $rep->run($this->root, 'warehouse', $f);
        $this->assertSame(['Damaged stock', 'Not taken into stock', 'Quarantine — restock pending'], array_column($wh['rows'], 'stock'));
        $reg = $rep->run($this->root, 'register', $f);
        $this->assertSame(3, count($reg['rows']));
        $this->assertTrue(isset($reg['columns']['value']));
        $u = $this->makeUser('nv@example.com', [], name: 'No values');
        $this->grant($u, ['view', 'view_all', 'view_reports']);
        $this->assertSame(false, isset($rep->run($u, 'register', $f)['columns']['value']), 'values need view_values');
        $this->assertSame(null, $rep->dashboard($u, $f)['values']);
        $this->assertSame(2, count($rep->run($this->root, 'register', \App\Services\Sales\Returns\SalesReturnReportService::normalize(['from' => '2026-11-01', 'to' => '2026-11-30', 'product' => (string) $this->p1]))['rows']));
        $this->assertSame(0, count($rep->run($this->root, 'register', \App\Services\Sales\Returns\SalesReturnReportService::normalize(['from' => '2026-12-01', 'to' => '2026-12-31']))['rows']));
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $rep->run($this->makeUser('nr@example.com', [], name: 'No reports'), 'register', $f));
    }

}
