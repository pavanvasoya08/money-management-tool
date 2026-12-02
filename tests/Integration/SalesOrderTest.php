<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Admin\WorkflowService;
use App\Services\Approval\ApprovalEngine;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\ReservationService;
use App\Services\Inventory\StockQueryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Product\VariantService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\OrderCalculator;
use App\Services\Sales\SalesDashboardService;
use App\Services\Sales\SalesOrderImportService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Services\Gst\GstinValidator;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\SalesView;
use Tests\TestCase;

/** Phase 9A: customers, manual orders, pricing, tax, statuses, approvals, reservations, cancellation, imports and scope at the service layer. */
final class SalesOrderTest extends TestCase
{
    private array $root;
    private int $wh;
    private int $wh2;
    private int $gst;
    private SalesOrderService $orders;
    private CustomerService $customers;

    public function setUp(): void
    {
        $this->freshDatabase();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $ws = new WarehouseService(App::db());
        $type = (int) App::db()->scalar("SELECT id FROM warehouse_types WHERE code = 'main'");
        $this->wh = $ws->create(['name' => 'Main Warehouse', 'warehouse_type_id' => $type, 'city' => 'Ahmedabad', 'state_id' => $this->state('24')], $this->root);
        $this->wh2 = $ws->create(['name' => 'Surat Store', 'warehouse_type_id' => $type, 'city' => 'Surat', 'state_id' => $this->state('24')], $this->root);
        $this->gst = $this->gstReg('24AAACM1234M1Z', '24');
        $this->orders = new SalesOrderService(App::db());
        $this->customers = new CustomerService(App::db());
    }

    private function state(string $code): int
    {
        return (int) App::db()->scalar('SELECT id FROM gst_states WHERE code = ?', [$code]);
    }

    private function gstReg(string $first14, string $state): int
    {
        return (new \App\Services\Gst\GstRegistrationService(App::db()))->create(['gstin' => $first14 . GstinValidator::checksum($first14), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) App::db()->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'City', 'addr_state_id' => $this->state($state), 'addr_pin_code' => '380001'], $this->root)[0];
    }

    /** A stock-tracked product with a selling price, an optional minimum price and a GST rate. */
    private function product(string $name, string $price = '1000', ?string $rate = 'GST18', ?string $min = null, string $stock = '20'): array
    {
        $type = (int) App::db()->scalar("SELECT id FROM product_types WHERE code = 'physical'");
        [$id] = (new ProductService(App::db()))->create(['name' => $name, 'product_type_id' => $type, 'unit' => 'pcs'], $this->root, true);
        $p = (new ProductService(App::db()))->find($id);
        (new PricingService(App::db()))->add($p, ['price_type' => 'standard_selling', 'amount' => $price, 'effective_from' => '2020-01-01'], $this->root);
        if ($min !== null) {
            (new PricingService(App::db()))->add($p, ['price_type' => 'minimum_selling', 'amount' => $min, 'effective_from' => '2020-01-01'], $this->root);
        }
        if ($rate !== null) {
            (new TaxConfigService(App::db()))->add($p, ['tax_category_id' => (int) App::db()->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
                'gst_rate_id' => (int) App::db()->scalar('SELECT id FROM gst_tax_rates WHERE code = ?', [$rate]), 'hsn_code' => '9503', 'effective_from' => '2020-01-01'], $this->root);
        }
        if ($stock !== '0') {
            $this->stock($id, $stock, $this->wh);
        }
        return (new ProductService(App::db()))->find($id);
    }

    private function stock(int $productId, string $qty, int $wh, ?int $variant = null): void
    {
        $svc = new EntryService(App::db());
        $eid = $svc->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $wh, 'entry_date' => BusinessDate::today(), 'reason' => 'Opening',
            'lines' => [['product_id' => $productId, 'variant_id' => $variant, 'quantity' => $qty, 'unit_cost' => '100']]], null, $this->root);
        $svc->submit($svc->find($eid), $this->root);
    }

    private function customer(string $name = 'Asha Patel', string $state = '24', array $extra = []): array
    {
        $id = $this->customers->create($extra + ['name' => $name, 'customer_type' => 'individual', 'mobile' => '98250 12345', 'email' => 'asha@example.com',
            'billing' => ['line1' => '12 MG Road', 'city' => 'Ahmedabad', 'state_id' => $this->state($state), 'pin_code' => '380009'],
            'shipping' => ['line1' => '12 MG Road', 'city' => 'Ahmedabad', 'state_id' => $this->state($state), 'pin_code' => '380009'], 'confirm_not_duplicate' => '1'], $this->root);
        return $this->customers->find($id);
    }

    /** @param list<array<string, mixed>> $items */
    private function draft(array $items, array $extra = [], ?array $user = null, ?array $customer = null): array
    {
        $customer ??= $this->customer();
        $id = $this->orders->create($extra + ['customer_id' => $customer['id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => $items], $user ?? $this->root);
        return $this->orders->find($id);
    }

    /** @param list<string> $slugs */
    private function grant(array $user, array $slugs): void
    {
        foreach ($slugs as $slug) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$slug]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    private function workflow(string $key, string $min = '0'): void
    {
        $wf = (int) App::db()->scalar('SELECT id FROM approval_workflows WHERE workflow_key = ?', [$key]);
        (new WorkflowService(App::db()))->saveSteps($wf, [['name' => 'Review', 'approver_type' => 'permission', 'min_amount' => $min]], $this->root);
        (new WorkflowService(App::db()))->update($wf, true, null, $this->root);
    }

    private function approve(int $requestId, array $user): void
    {
        App::approvals()->approve($requestId, $user, 'OK');
    }

    private function m(mixed $v): string
    {
        return Money::toDb(Money::fromDb($v));
    }

    private function reserved(int $productId): string
    {
        return Qty::format((new StockQueryService(App::db()))->availableFor($productId, null, [$this->wh])['reserved']);
    }

    public function testCalculatorUsesExactIntegerArithmeticAndReconciles(): void
    {
        $r = OrderCalculator::calculate([
            ['quantity' => Qty::parse('3', 0), 'unit_price' => Money::parse('333.33'), 'discount_type' => 'percent', 'discount_percent' => Percent::parse('10'), 'discount_amount' => 0,
                'applicability' => 'taxable', 'rate' => Percent::parse('18'), 'cess' => 0, 'inclusion' => 'exclusive'],
            ['quantity' => Qty::parse('1', 0), 'unit_price' => Money::parse('118'), 'discount_type' => 'none', 'discount_percent' => null, 'discount_amount' => 0,
                'applicability' => 'taxable', 'rate' => Percent::parse('18'), 'cess' => 0, 'inclusion' => 'inclusive'],
        ], ['discount_type' => 'amount', 'discount_percent' => null, 'discount_amount' => Money::parse('50'), 'shipping' => Money::parse('40'), 'other' => 0, 'supply' => 'intra_state', 'rounding' => 'nearest_rupee']);
        $t = $r['totals'];
        $this->assertSame(Money::parse('999.99') + Money::parse('118'), $t['items_gross']);
        $this->assertSame(Money::parse('100.00'), $t['item_discount_total'], '10% of 999.99 = 99.999 → 100.00 (half away from zero)');
        $this->assertSame(Money::parse('50'), $t['order_discount_amount']);
        $this->assertSame($t['cgst_total'] + $t['sgst_total'], $t['tax_total']);
        $this->assertSame(0, $t['igst_total']);
        $sumLines = array_sum(array_column($r['lines'], 'total'));
        $this->assertSame($sumLines, $t['lines_total']);
        $this->assertSame($t['lines_total'] + $t['shipping_charges'] + $t['other_charges'] + $t['round_off'], $t['grand_total']);
        $this->assertSame(0, $t['grand_total'] % 100, 'rounded to the rupee');
        // inter-state → IGST only
        $r2 = OrderCalculator::calculate([['quantity' => Qty::parse('1', 0), 'unit_price' => Money::parse('100'), 'discount_type' => 'none', 'discount_percent' => null, 'discount_amount' => 0,
            'applicability' => 'taxable', 'rate' => Percent::parse('18'), 'cess' => 0, 'inclusion' => 'exclusive']], ['discount_type' => 'none', 'discount_percent' => null, 'discount_amount' => 0,
            'shipping' => 0, 'other' => 0, 'supply' => 'inter_state', 'rounding' => 'none']);
        $this->assertSame([Money::parse('18'), 0, 0], [$r2['totals']['igst_total'], $r2['totals']['cgst_total'], $r2['totals']['sgst_total']]);
        $this->assertThrows(ValidationException::class, fn () => OrderCalculator::calculate([['quantity' => Qty::parse('1', 0), 'unit_price' => Money::parse('100'), 'discount_type' => 'amount',
            'discount_percent' => null, 'discount_amount' => Money::parse('150'), 'applicability' => 'taxable', 'rate' => 0, 'cess' => 0, 'inclusion' => 'exclusive']],
            ['discount_type' => 'none', 'discount_percent' => null, 'discount_amount' => 0, 'shipping' => 0, 'other' => 0, 'supply' => 'intra_state', 'rounding' => 'none']), 'discount');
    }

    public function testCustomersAddressesDuplicatesAndMerge(): void
    {
        $a = $this->customer();
        $this->assertTrue(preg_match('/^CUS-\d{6}$/', (string) $a['customer_code']) === 1);
        $this->assertSame(2, count($this->customers->addresses((int) $a['id'])));
        // duplicate by mobile → asked to confirm, never merged automatically
        $this->assertThrows(ValidationException::class, fn () => $this->customers->create(['name' => 'A. Patel', 'customer_type' => 'individual', 'mobile' => '+91 9825012345'], $this->root), $a['customer_code']);
        $b = $this->customers->find($this->customers->create(['name' => 'A. Patel', 'customer_type' => 'individual', 'mobile' => '+91 9825012345', 'confirm_not_duplicate' => '1'], $this->root));
        $this->assertThrows(ValidationException::class, fn () => $this->customers->create(['name' => 'Firm', 'customer_type' => 'business', 'gstin' => '24AAACM1234M1Z9', 'confirm_not_duplicate' => '1'], $this->root), 'GSTIN');
        $this->assertThrows(ValidationException::class, fn () => $this->customers->merge($b, $a, false, $this->root));
        $p = $this->product('Hamper');
        $o = $this->draft([['product_id' => $p['id'], 'quantity' => '1']], customer: $b);
        $this->customers->merge($b, $a, true, $this->root);
        $this->assertSame('merged', $this->customers->find((int) $b['id'])['status']);
        $this->assertSame((int) $a['id'], (int) $this->orders->find((int) $o['id'])['customer_id'], 'orders move to the kept customer');
    }

    public function testManualOrderWithItemsVariantsSnapshotsTaxAndReconciliation(): void
    {
        $p = $this->product('Gift Hamper', '1000');
        $q = $this->product('Tea Box', '250', 'GST5');
        $draft = $this->draft([['product_id' => $p['id'], 'quantity' => '2'], ['item' => $q['id'] . ':0', 'quantity' => '4', 'discount_type' => 'percent', 'discount_value' => '5']],
            ['shipping_charges' => '50', 'order_discount_type' => 'amount', 'order_discount_value' => '100', 'grand_total' => '1']);
        $this->assertTrue(preg_match('/^SO-\d{6}$/', (string) $draft['order_number']) === 1);
        $this->assertSame(['draft', 'unpaid', 'not_started', 'intra_state', 'calculated'], [$draft['status'], $draft['payment_status'], $draft['fulfillment_status'], $draft['supply_type'], $draft['tax_status']]);
        $items = $this->orders->items((int) $draft['id']);
        $this->assertSame(2, count($items));
        $this->assertSame([$p['name'], '9503', '1000.00'], [$items[0]['product_name'], (string) $items[0]['hsn_code'], $this->m($items[0]['unit_price'])]);
        // totals: items 2000 + 1000 - 50 (5%) - 100 (order) ; tax on the net
        $this->assertSame('3000.00', $this->m($draft['items_gross']));
        $this->assertSame('50.00', $this->m($draft['item_discount_total']));
        $this->assertSame('100.00', $this->m($draft['order_discount_amount']));
        $taxes = $this->orders->itemTaxes((int) $draft['id']);
        $this->assertSame(['cgst', 'sgst'], array_column($taxes[(int) $items[0]['id']], 'tax_type'));
        $sum = 0;
        foreach ($items as $i) {
            $sum += Money::fromDb($i['line_total']);
        }
        $this->assertSame(Money::fromDb($draft['grand_total']), $sum + Money::fromDb($draft['shipping_charges']) + Money::fromDb($draft['round_off']), 'header reconciles with items');
        $this->assertNotSame('1.00', $this->m($draft['grand_total']), 'browser totals are ignored');
        // the snapshot is kept when the product is renamed
        (new ProductService(App::db()))->update((new ProductService(App::db()))->find((int) $p['id']), ['name' => 'Renamed Hamper', 'product_type_id' => $p['product_type_id'], 'unit' => 'pcs'], $this->root, 'Rename');
        $this->assertSame('Gift Hamper', $this->orders->items((int) $draft['id'])[0]['product_name']);
        // inter-state customer → IGST
        $far = $this->customer('Ravi Kumar', '27', ['mobile' => '9000000001', 'email' => 'ravi@example.com']);
        $o2 = $this->draft([['product_id' => $q['id'], 'quantity' => '1']], [], null, $far);
        $this->assertSame('inter_state', $o2['supply_type']);
        $this->assertSame('12.50', $this->m($o2['igst_total']));
        // a product with variants needs the variant
        $vs = new VariantService(App::db());
        $vid = $vs->create((new ProductService(App::db()))->find((int) $q['id']), ['name' => 'Large', 'sku' => 'TEA-L'], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $q['id'], 'quantity' => '1']]), 'variants');
        $o3 = $this->draft([['item' => $q['id'] . ':' . $vid, 'quantity' => '1']]);
        $this->assertSame('TEA-L', $this->orders->items((int) $o3['id'])[0]['sku']);
        // without manage_order_items the lines of a draft stay as they are (header changes are allowed)
        $clerk = $this->makeUser('clerk@example.com', [], name: 'Clerk');
        $this->grant($clerk, ['sales_orders.view', 'sales_orders.view_all', 'sales_orders.edit_draft']);
        $this->orders->updateDraft($o3, ['customer_id' => $o3['customer_id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'customer_notes' => 'Ring the bell',
            'items' => [['item' => $q['id'] . ':' . $vid, 'quantity' => '99']]], $clerk);
        $this->assertSame('1', Qty::format(Qty::fromDb($this->orders->items((int) $o3['id'])[0]['quantity'])));
        $this->assertSame('Ring the bell', $this->orders->find((int) $o3['id'])['customer_notes']);
        // validation
        $this->assertThrows(ValidationException::class, fn () => $this->draft([]), 'at least one item');
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $p['id'], 'quantity' => '0']]), 'quantity');
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $p['id'], 'quantity' => '1.5']]), 'quantity');
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $p['id'], 'quantity' => '1', 'unit_price' => '-5']]), 'price');
    }

    public function testMissingTaxBlocksConfirmationAndOverrideNeedsPermissionReasonAndApproval(): void
    {
        $p = $this->product('Untaxed Widget', '500', null);
        $o = $this->draft([['product_id' => $p['id'], 'quantity' => '1']]);
        $this->assertSame('review_required', $o['tax_status']);
        $this->assertSame('unknown', $this->orders->items((int) $o['id'])[0]['tax_applicability']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->confirm($o, $this->root), 'tax');
        $clerk = $this->makeUser('clerk@example.com', [], name: 'Clerk');
        $this->grant($clerk, ['sales_orders.view', 'sales_orders.view_all', 'sales_orders.create', 'sales_orders.edit_draft', 'sales_orders.manage_order_items', 'sales_orders.confirm']);
        $this->assertThrows(ValidationException::class, fn () => $this->orders->updateDraft($o, ['customer_id' => $o['customer_id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh,
            'items' => [['product_id' => $p['id'], 'quantity' => '1', 'tax_rate_override' => '18', 'tax_override_reason' => 'x']]], $clerk), 'override tax');
        $this->assertThrows(ValidationException::class, fn () => $this->orders->updateDraft($o, ['customer_id' => $o['customer_id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh,
            'items' => [['product_id' => $p['id'], 'quantity' => '1', 'tax_rate_override' => '18']]], $this->root), 'reason');
        $this->orders->updateDraft($o, ['customer_id' => $o['customer_id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh,
            'items' => [['product_id' => $p['id'], 'quantity' => '1', 'tax_rate_override' => '18', 'tax_override_reason' => 'HSN confirmed by CA']]], $this->root);
        $o = $this->orders->find((int) $o['id']);
        $this->assertSame('overridden', $o['tax_status']);
        $this->assertSame('90.00', $this->m($o['tax_total']));
        $this->assertSame(['tax_override'], json_decode($o['approval_reasons'], true));
        // the exception workflow is active: the override needs another person's approval, then confirmation follows
        $this->workflow('sales_order_exception');
        $after = $this->orders->confirm($o, $this->root);
        $this->assertSame(['pending_confirmation', 'exception'], [$after['status'], $after['approval_stage']]);
        $this->assertThrows(\Throwable::class, fn () => $this->approve((int) $after['approval_request_id'], $this->root), 'own');
        $boss = $this->makeUser('boss@example.com', ['super-admin'], name: 'Boss');
        $this->approve((int) $after['approval_request_id'], $boss);
        $done = $this->orders->find((int) $o['id']);
        $this->assertSame('confirmed', $done['status']);
        $this->assertSame('1', $this->reserved((int) $p['id']));
    }

    public function testDiscountLimitAndPriceRulesRequireApprovalOrPermission(): void
    {
        $p = $this->product('Speaker', '1000', 'GST18', '800');
        $sales = $this->makeUser('sales@example.com', [], name: 'Sales');
        $this->grant($sales, ['sales_orders.view', 'sales_orders.view_own', 'sales_orders.create', 'sales_orders.edit_draft', 'sales_orders.confirm']);
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $p['id'], 'quantity' => '1', 'discount_type' => 'percent', 'discount_value' => '5']], [], $sales), 'manage discounts');
        $this->assertThrows(ValidationException::class, fn () => $this->draft([['product_id' => $p['id'], 'quantity' => '1', 'unit_price' => '900']], [], $sales), 'override pricing');
        $o = $this->draft([['product_id' => $p['id'], 'quantity' => '1', 'discount_type' => 'percent', 'discount_value' => '15']]);
        $this->assertContains('discount_limit', (string) $o['approval_reasons']);
        $o2 = $this->draft([['product_id' => $p['id'], 'quantity' => '1', 'unit_price' => '700']]);
        $this->assertSame(['price_override', 'below_minimum_price'], json_decode($o2['approval_reasons'], true));
        $this->assertSame('1', (string) $this->orders->items((int) $o2['id'])[0]['price_overridden']);
        // inactive exception workflow → approved at once (no step configured), order confirms
        $this->assertSame('confirmed', $this->orders->confirm($o2, $this->root)['status']);
    }

    public function testConfirmationReservesStockOnceAndHighValueNeedsApproval(): void
    {
        $p = $this->product('Hamper', '1000', 'GST18', null, '10');
        $o = $this->draft([['product_id' => $p['id'], 'quantity' => '4']]);
        $this->workflow('sales_order_confirmation', '5000');
        $c = $this->orders->confirm($o, $this->root);
        $this->assertSame('confirmed', $c['status'], 'below the threshold: no approval');
        $this->assertSame('pending', $c['fulfillment_status']);
        $this->assertSame('4', $this->reserved((int) $p['id']));
        $allocs = $this->orders->allocations((int) $o['id']);
        $this->assertSame(['reserved', $c['order_number']], [$allocs[0]['status'], App::db()->scalar('SELECT reference_no FROM inventory_reservations WHERE id = ?', [$allocs[0]['reservation_id']])]);
        // reserving again never duplicates
        $this->assertSame(0, $this->orders->reserve($this->orders->find((int) $o['id']), $this->root));
        $this->assertSame('4', $this->reserved((int) $p['id']));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM inventory_reservations WHERE reference_type = 'sales_order' AND status = 'active'"));
        // no stock was deducted (that is dispatch, Phase 9B)
        $this->assertSame('10', Qty::format((new StockQueryService(App::db()))->availableFor((int) $p['id'], null, [$this->wh])['sellable']));
        // high value → approval; not enough free stock → stays a draft with the reason
        $big = $this->draft([['product_id' => $p['id'], 'quantity' => '8']]);
        $pend = $this->orders->confirm($big, $this->root);
        $this->assertSame(['pending_confirmation', 'value'], [$pend['status'], $pend['approval_stage']]);
        $boss = $this->makeUser('boss@example.com', ['super-admin'], name: 'Boss');
        $this->approve((int) $pend['approval_request_id'], $boss);
        $back = $this->orders->find((int) $big['id']);
        $this->assertSame('draft', $back['status'], 'only 6 free: reservation failed, order back to draft');
        $this->assertContains('reserve', strtolower((string) SalesOrderService::$lastFailure));
        $this->assertSame('4', $this->reserved((int) $p['id']));
        // withdrawing the request returns the order to draft; cancelling a pending order withdraws it
        $w = $this->orders->confirm($this->draft([['product_id' => $p['id'], 'quantity' => '1'], ['product_id' => $p['id'], 'quantity' => '6']]), $this->root);
        $this->assertSame('pending_confirmation', $w['status']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->cancel($w, 'Not mine', $boss), 'requester');
        $this->assertSame('cancelled', $this->orders->cancel($w, 'Customer withdrew', $this->root));
        $this->assertSame('cancelled', App::db()->scalar('SELECT status FROM approval_requests WHERE id = ?', [$w['approval_request_id']]));
        // rejection
        $small = $this->draft([['product_id' => $p['id'], 'quantity' => '6']]);
        $this->workflow('sales_order_confirmation', '0');
        $pend = $this->orders->confirm($small, $this->root);
        App::approvals()->reject((int) $pend['approval_request_id'], $boss, 'Customer credit check failed');
        $rej = $this->orders->find((int) $small['id']);
        $this->assertSame('rejected', $rej['status']);
        $this->orders->reopen($rej, $this->root);
        $this->assertSame('draft', $this->orders->find((int) $small['id'])['status']);
    }

    public function testMultiWarehouseAllocationAndRelease(): void
    {
        $p = $this->product('Lamp', '500', 'GST18', null, '3');
        $this->stock((int) $p['id'], '5', $this->wh2);
        $o = $this->draft([['product_id' => $p['id'], 'quantity' => '6']]);
        $item = $this->orders->items((int) $o['id'])[0];
        $this->assertThrows(ValidationException::class, fn () => $this->orders->setAllocations($o, (int) $item['id'], [$this->wh => '3', $this->wh2 => '2'], $this->root), 'add up');
        $this->orders->setAllocations($o, (int) $item['id'], [$this->wh => '3', $this->wh2 => '3'], $this->root);
        $c = $this->orders->confirm($this->orders->find((int) $o['id']), $this->root);
        $this->assertSame('confirmed', $c['status']);
        $this->assertSame(2, (int) App::db()->scalar("SELECT COUNT(*) FROM inventory_reservations WHERE reference_no = ? AND status = 'active'", [$c['order_number']]));
        $stock = $this->orders->stock($c)[0];
        $this->assertSame(Qty::parse('6', 0), $stock['held_by_order']);
        $this->assertSame(Qty::parse('6', 0), $stock['pending']);
        $this->assertSame(2, $this->orders->releaseReservations($c, 'Customer asked to wait', $this->root));
        $this->assertSame('0', $this->reserved((int) $p['id']));
        $this->assertSame(2, $this->orders->reserve($this->orders->find((int) $o['id']), $this->root), 'reserved again after the release');
    }

    public function testStatusTransitionsHoldPaymentAndHistory(): void
    {
        $p = $this->product('Mug', '200');
        $o = $this->orders->confirm($this->draft([['product_id' => $p['id'], 'quantity' => '1']]), $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->transition($this->orders->find((int) $o['id']), 'draft', null, $this->root), 'cannot become');
        $this->orders->advance($this->orders->find((int) $o['id']), 'processing', $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->orders->hold($this->orders->find((int) $o['id']), '', $this->root), 'reason');
        $this->orders->hold($this->orders->find((int) $o['id']), 'Address check', $this->root);
        $this->assertSame('on_hold', $this->orders->find((int) $o['id'])['status']);
        $this->orders->releaseHold($this->orders->find((int) $o['id']), '', $this->root);
        $this->assertSame('processing', $this->orders->find((int) $o['id'])['status'], 'back to the status before the hold');
        $this->assertThrows(ValidationException::class, fn () => $this->orders->setPaymentStatus($this->orders->find((int) $o['id']), 'refunded', 'x', $this->root), 'Phase 10');
        $this->orders->setPaymentStatus($this->orders->find((int) $o['id']), 'paid', 'UPI ref 1234', $this->root);
        $kinds = array_map(static fn ($h) => $h['status_kind'] . ':' . $h['to_status'], $this->orders->statusHistory((int) $o['id']));
        $this->assertSame(['order:draft', 'order:pending_confirmation', 'order:confirmed', 'fulfillment:pending', 'order:processing', 'order:on_hold', 'order:processing', 'payment:paid'], $kinds);
        // stale update (optimistic check)
        $stale = $o;
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->transition($stale, 'processing', null, $this->root), 'changed');
    }

    public function testCancellationReleasesReservationsNeedsApprovalAndNeverDeletes(): void
    {
        $p = $this->product('Clock', '700', 'GST18', null, '5');
        $d = $this->draft([['product_id' => $p['id'], 'quantity' => '1']]);
        $this->assertThrows(ValidationException::class, fn () => $this->orders->cancel($d, '', $this->root), 'reason');
        $this->assertSame('cancelled', $this->orders->cancel($d, 'Duplicate entry', $this->root));
        $o = $this->orders->confirm($this->draft([['product_id' => $p['id'], 'quantity' => '3']]), $this->root);
        $this->assertSame('3', $this->reserved((int) $p['id']));
        $this->workflow('sales_order_cancellation');
        $this->assertSame('pending', $this->orders->cancel($o, 'Customer changed mind', $this->root));
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->cancel($this->orders->find((int) $o['id']), 'again', $this->root), 'already');
        $this->assertSame('3', $this->reserved((int) $p['id']), 'reserved until approved');
        $boss = $this->makeUser('boss@example.com', ['super-admin'], name: 'Boss');
        $req = (int) App::db()->scalar("SELECT id FROM approval_requests WHERE subject_type = 'sales_order_cancel' AND subject_id = ? AND status = 'pending'", [$o['id']]);
        $this->approve($req, $boss);
        $c = $this->orders->find((int) $o['id']);
        $this->assertSame(['cancelled', 'cancelled', 'Customer changed mind'], [$c['status'], $c['fulfillment_status'], $c['cancel_reason']]);
        $this->assertSame('0', $this->reserved((int) $p['id']));
        $this->assertSame(2, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_orders'), 'nothing deleted');
        $this->assertThrows(\PDOException::class, fn () => App::db()->execute('DELETE FROM sales_customers WHERE id = ?', [$c['customer_id']]));
    }

    public function testChangingAConfirmedOrderNeedsApprovalAndReReserves(): void
    {
        $p = $this->product('Plate', '300', 'GST18', null, '10');
        $o = $this->orders->confirm($this->draft([['product_id' => $p['id'], 'quantity' => '2']]), $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->updateDraft($o, [], $this->root), 'change request');
        $this->workflow('sales_order_modification');
        $data = ['customer_id' => $o['customer_id'], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => [['product_id' => $p['id'], 'quantity' => '5']]];
        $this->assertThrows(ValidationException::class, fn () => $this->orders->requestChange($o, $data, $this->root), 'why');
        $this->assertSame('pending', $this->orders->requestChange($o, $data + ['change_reason' => 'Customer added 3'], $this->root));
        $this->assertSame('2.00', Qty::format(Qty::fromDb($this->orders->find((int) $o['id'])['total_quantity']), 2));
        $boss = $this->makeUser('boss@example.com', ['super-admin'], name: 'Boss');
        $req = (int) App::db()->scalar("SELECT id FROM approval_requests WHERE subject_type = 'sales_order_change' AND status = 'pending'");
        $this->approve($req, $boss);
        $n = $this->orders->find((int) $o['id']);
        $this->assertSame(['confirmed', '1'], [$n['status'], (string) $n['manually_modified']]);
        $this->assertSame('5', $this->reserved((int) $p['id']));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM inventory_reservations WHERE reference_no = ? AND status = 'active'", [$n['order_number']]));
    }

    public function testRecordScopeAndCustomerFieldProtection(): void
    {
        $p = $this->product('Pen', '50');
        $own = $this->makeUser('own@example.com', [], name: 'Own');
        $this->grant($own, ['sales_orders.view', 'sales_orders.view_own', 'sales_orders.create', 'sales_orders.edit_draft']);
        $mine = $this->draft([['product_id' => $p['id'], 'quantity' => '1']], [], $own);
        $other = $this->draft([['product_id' => $p['id'], 'quantity' => '1']]);
        $this->assertSame([$mine['order_number']], array_column($this->orders->list($own, [])['rows'], 'order_number'));
        $this->assertThrows(HttpException::class, fn () => $this->orders->findFor((int) $other['id'], $own));
        // no customer permissions: names hidden, phone / e-mail masked
        $this->assertSame('Customer (hidden)', SalesView::customer($own, 'customer_name', 'Asha Patel'));
        $this->assertNotSame('98250 12345', SalesView::customer($own, 'customer_phone', '98250 12345'));
        $this->assertSame('98250 12345', SalesView::customer($this->root, 'customer_phone', '98250 12345'));
        // searching by mobile only for users who may see it
        $this->assertSame(0, $this->orders->list($own, ['q' => '9825012345'])['total']);
        $this->assertSame(2, $this->orders->list($this->root, ['q' => '9825012345'])['total']);
    }

    public function testDashboardKeepsOrderValueSeparateFromRevenue(): void
    {
        $p = $this->product('Bowl', '100');
        $this->orders->confirm($this->draft([['product_id' => $p['id'], 'quantity' => '2']]), $this->root);
        $c = $this->draft([['product_id' => $p['id'], 'quantity' => '1']]);
        $this->orders->cancel($c, 'Test', $this->root);
        $s = (new SalesDashboardService(App::db()))->summary($this->root, []);
        $this->assertSame([2, 1, 1], [$s['counts']['total'], $s['status']['confirmed'], $s['status']['cancelled']]);
        $this->assertSame(Money::parse('236'), $s['totals']['value'], 'cancelled orders are not counted');
        $this->assertFalse(isset($s['totals']['revenue']));
    }

    public function testMarketplaceImportIsIdempotentAndUnmappedItemsGoToTheExceptionQueue(): void
    {
        $p = $this->product('Runner', '400');
        $platform = (int) App::db()->insert('ecommerce_platforms', ['uuid' => 'p1', 'platform_code' => 'WOO', 'name' => 'WooCommerce shop', 'category_id' => (int) App::db()->scalar('SELECT id FROM ecommerce_platform_categories ORDER BY id LIMIT 1'), 'status' => 'active',
            'created_at' => now(), 'updated_at' => now()]);
        $acc = (int) App::db()->insert('ecommerce_seller_accounts', ['uuid' => 'a1', 'account_code' => 'SA-0001', 'platform_id' => $platform, 'name' => 'Woo Main', 'account_status' => 'active',
            'default_gst_registration_id' => $this->gst, 'default_warehouse_id' => $this->wh, 'created_at' => now(), 'updated_at' => now()]);
        $int = (int) App::db()->insert('ecommerce_integrations', ['uuid' => 'i1', 'seller_account_id' => $acc, 'name' => 'Woo store', 'adapter' => 'woocommerce', 'environment' => 'production',
            'status' => 'active', 'webhook_token' => str_repeat('a', 40), 'created_at' => now(), 'updated_at' => now()]);
        $mk = static fn (string $ext) => (int) App::db()->insert('ecommerce_order_imports', ['uuid' => 'u-' . $ext, 'integration_id' => $int, 'seller_account_id' => $acc, 'platform_id' => $platform,
            'external_order_id' => $ext, 'idempotency_key' => 'woocommerce:' . $acc . ':' . $ext, 'raw_ciphertext' => 'x', 'payload_hash' => str_repeat('0', 64), 'import_status' => 'pending_ingestion',
            'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $import = ['id' => $mk('7001'), 'uuid' => 'imp-1', 'integration_id' => $int, 'seller_account_id' => $acc, 'platform_id' => $platform, 'external_order_id' => '7001', 'idempotency_key' => 'woocommerce:' . $acc . ':7001',
            'order_date' => BusinessDate::today() . ' 10:00:00', 'order_status' => 'processing', 'payment_status' => 'paid', 'currency' => 'INR', 'shipping_total' => '0.00', 'grand_total' => '944.00',
            'ship_city' => 'Ahmedabad', 'ship_state' => 'Gujarat', 'ship_postal_code' => '380001', 'ship_country' => 'IN', 'revision' => 1, 'customer' => ['name' => 'Woo Buyer']];
        $items = [['external_item_id' => '1', 'sku' => 'RUN-1', 'product_id' => $p['id'], 'variant_id' => null, 'quantity' => '2.0000', 'unit_price' => '400.00', 'discount' => '0.00', 'tax' => '144.00', 'title' => 'Runner']];
        $svc = new SalesOrderImportService(App::db());
        $ref = $svc->asUser($this->root)->ingest($import, $items);
        $o = App::db()->first('SELECT * FROM sales_orders WHERE order_number = ?', [$ref]);
        $this->assertSame(['marketplace', '7001', 'paid', '944.00', 'intra_state'], [$o['order_source'], (string) $o['external_order_id'], $o['payment_status'], $this->m($o['source_grand_total']), $o['supply_type']]);
        $this->assertSame('marketplace', App::db()->scalar('SELECT customer_type FROM sales_customers WHERE id = ?', [$o['customer_id']]));
        // the same import again, and a revision: never a second order, the ERP order is not overwritten
        $this->assertSame($ref, $svc->ingest($import, $items));
        $this->assertSame($ref, $svc->ingest(['revision' => 2, 'order_status' => 'cancelled'] + $import, $items));
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_orders'));
        $o2 = App::db()->first('SELECT * FROM sales_orders WHERE id = ?', [$o['id']]);
        $this->assertSame(['draft', '1'], [$o2['status'], (string) $o2['external_cancelled']]);
        $this->assertSame(['created', 'already_imported', 'update_recorded'], array_column(App::db()->select('SELECT outcome FROM sales_order_imports ORDER BY id'), 'outcome'));
        // unmapped SKU → exception, not discarded, no order
        $bad = ['id' => $mk('7002'), 'external_order_id' => '7002', 'idempotency_key' => 'woocommerce:' . $acc . ':7002', 'uuid' => 'imp-2'] + $import;
        $this->assertThrows(DomainRuleException::class, fn () => $svc->ingest($bad, [['sku' => 'NOPE', 'product_id' => null] + $items[0]]), 'NOPE');
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_orders'));
        $err = $svc->errors()[0];
        $this->assertSame(['unmapped_sku', 'NOPE', 'open'], [$err['error_type'], $err['sku'], $err['status']]);
        // the same failure again does not duplicate the exception
        $this->assertThrows(DomainRuleException::class, fn () => $svc->ingest($bad, [['sku' => 'NOPE', 'product_id' => null] + $items[0]]));
        $this->assertSame(1, count($svc->errors()));
        // after mapping, it imports and the exception resolves
        $svc->ingest($bad, $items);
        $this->assertSame(0, count($svc->errors()));
        $this->assertSame(2, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_orders'));        // the queue: validated Phase 8C imports become orders, "needs review" imports become exceptions (never silently dropped)
        $q1 = $mk('7003');
        App::db()->update('ecommerce_order_imports', ['order_date' => BusinessDate::today() . ' 09:00:00', 'currency' => 'INR', 'grand_total' => '472.00', 'shipping_total' => '0.00', 'order_status' => 'processing'], ['id' => $q1]);
        App::db()->insert('ecommerce_order_import_items', ['order_import_id' => $q1, 'external_item_id' => '9', 'sku' => 'RUN-1', 'product_id' => $p['id'], 'title' => 'Runner', 'quantity' => '1.0000',
            'unit_price' => '400.00', 'discount' => '0.00', 'tax' => '72.00', 'shipping' => '0.00', 'line_total' => '472.00']);
        $q2 = $mk('7004');
        App::db()->update('ecommerce_order_imports', ['import_status' => 'needs_review', 'validation_errors' => 'Item "MYSTERY-1" has no approved product mapping.'], ['id' => $q2]);
        $r = $svc->processQueue($this->root);
        $this->assertSame(['created' => 1, 'exceptions' => 1], $r);
        $this->assertSame('ingested', App::db()->scalar('SELECT import_status FROM ecommerce_order_imports WHERE id = ?', [$q1]));
        $this->assertSame(['created' => 0, 'exceptions' => 0], $svc->processQueue($this->root), 'running again creates nothing new');
        $e = $svc->errors()[0];
        $this->assertSame(['unmapped_sku', 'MYSTERY-1'], [$e['error_type'], $e['sku']]);
        $this->assertThrows(ValidationException::class, fn () => $svc->ignore($e, '', $this->root), 'why');
        $svc->ignore($e, 'Test order from the marketplace', $this->root);
        $this->assertSame(0, count($svc->errors()));
        $this->assertSame(1, count($svc->errors(['status' => 'ignored'])));
    }

    public function testConcurrentConfirmationsCannotOverReserve(): void
    {
        $p = $this->product('Vase', '100', 'GST18', null, '5');
        $a = $this->draft([['product_id' => $p['id'], 'quantity' => '3']]);
        $b = $this->draft([['product_id' => $p['id'], 'quantity' => '3']]);
        $this->orders->confirm($a, $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->orders->confirm($b, $this->root), 'reserve');
        $this->assertSame('draft', $this->orders->find((int) $b['id'])['status']);
        $this->assertSame('3', $this->reserved((int) $p['id']));
        unset($a);
    }
}
