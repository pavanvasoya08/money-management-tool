<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\ValidationException;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\Analytics\Integration\NoVerifiedMarketplaceCharges;
use App\Services\Sales\Analytics\Integration\SalesAnalyticsIntegration;
use App\Services\Sales\Analytics\ReportScheduleService;
use App\Services\Sales\Analytics\SalesAnalyticsService;
use App\Services\Sales\Analytics\SalesReconciliationService;
use App\Services\Sales\Analytics\SalesReportService;
use App\Services\Sales\Analytics\SavedReportService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Services\Export\TableExport;
use App\Support\Money;
use App\Support\Qty;
use Tests\TestCase;

/**
 * Phase 9C: every analytics figure checked against a small fixture with hand-calculated values (intra-state,
 * P1 ₹1,000 @ 18 %, P2 ₹500 @ 5 %, opening cost ₹100 per unit):
 *   O1 2026-10-05 Amazon / A1, cust X: P1×2                       taxable 2,000  tax 360  total 2,360  confirmed
 *   O2 2026-10-20 Website / W1, cust Y: P2×4 + ₹50 shipping        taxable 2,000  tax 100  total 2,150  invoiced, dispatched, delivered, paid
 *   O3 2026-11-03 manual, cust X: P1×1 + P2×2                      taxable 2,000  tax 230  total 2,230  cancelled
 *   O4 2026-11-15 Amazon / A1, cust Z: P1×3, ₹100 line discount    taxable 2,900  tax 522  total 3,422  invoiced, 2 of 3 dispatched
 *   O5 2026-03-31 manual, cust Y: P2×1 (FY 2025-26)                taxable 500    tax 25   total 525
 *   O6 2026-04-01 manual, cust Y: P2×2 (FY 2026-27)                taxable 1,000  tax 50   total 1,050  confirmed
 *   O7 2026-11-20 draft: P1×1
 */
final class SalesAnalyticsTest extends TestCase
{
    private array $root;
    private int $wh;
    private int $gst;
    private int $p1;
    private int $p2;
    private int $amazon;
    private int $a1;
    private int $web;
    private int $w1;
    private array $cust = [];
    private array $o = [];
    private int $catParent;
    private int $brand;
    private SalesReportService $reports;
    private SalesAnalyticsService $analytics;

    public function setUp(): void
    {
        $this->freshDatabase();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $state = (int) $db->scalar("SELECT id FROM gst_states WHERE code = '24'");
        $this->wh = (new WarehouseService($db))->create(['name' => 'Main', 'warehouse_type_id' => (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'"), 'city' => 'Ahmedabad', 'state_id' => $state], $this->root);
        $first = '24AAACM1234M1Z';
        $this->gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first . GstinValidator::checksum($first), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road', 'addr_city' => 'Ahmedabad',
            'addr_state_id' => $state, 'addr_pin_code' => '380001'], $this->root)[0];
        (new \App\Services\Sales\InvoiceSeriesService($db))->create(['gst_registration_id' => $this->gst, 'name' => 'GJ', 'prefix' => 'MT/{FY2}/', 'number_padding' => 4, 'is_default' => 1], $this->root);
        $this->catParent = $db->insert('product_categories', ['code' => 'HOME', 'name' => 'Home', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $catChild = $db->insert('product_categories', ['code' => 'LAMPS', 'name' => 'Lamps', 'parent_id' => $this->catParent, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $catGifts = $db->insert('product_categories', ['code' => 'GIFTS', 'name' => 'Gifts', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->brand = $db->insert('product_brands', ['code' => 'GLOW', 'name' => 'Glow', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->p1 = $this->product('Lamp', 'LAMP-1', '1000', 'GST18', $catChild, $this->brand);
        $this->p2 = $this->product('Gift box', 'GIFT-1', '500', 'GST5', $catGifts, null);
        $cat = (int) $db->scalar('SELECT id FROM ecommerce_platform_categories ORDER BY id LIMIT 1');
        $this->amazon = $db->insert('ecommerce_platforms', ['uuid' => 'p-amz', 'platform_code' => 'AMZ', 'name' => 'Amazon', 'category_id' => $cat, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->web = $db->insert('ecommerce_platforms', ['uuid' => 'p-web', 'platform_code' => 'WEB', 'name' => 'Webshop', 'category_id' => $cat, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $this->a1 = $db->insert('ecommerce_seller_accounts', ['uuid' => 'a1', 'account_code' => 'SA-1', 'platform_id' => $this->amazon, 'name' => 'Amazon Main', 'account_status' => 'active',
            'default_gst_registration_id' => $this->gst, 'default_warehouse_id' => $this->wh, 'created_at' => now(), 'updated_at' => now()]);
        $this->w1 = $db->insert('ecommerce_seller_accounts', ['uuid' => 'w1', 'account_code' => 'SA-2', 'platform_id' => $this->web, 'name' => 'Web Store', 'account_status' => 'active',
            'default_gst_registration_id' => $this->gst, 'default_warehouse_id' => $this->wh, 'created_at' => now(), 'updated_at' => now()]);
        $cs = new CustomerService($db);
        foreach (['X' => 'Asha Patel', 'Y' => 'Bimal Shah', 'Z' => 'Chirag Rao'] as $k => $name) {
            $this->cust[$k] = $cs->create(['name' => $name, 'customer_type' => 'individual', 'mobile' => '98250 1234' . ord($k) % 10, 'email' => strtolower($k) . '@example.com',
                'shipping' => ['line1' => '1 Road', 'city' => 'Ahmedabad', 'state_id' => $state, 'pin_code' => '380001'], 'confirm_not_duplicate' => '1'], $this->root);
        }
        $so = new SalesOrderService($db);
        $mk = function (string $date, string $cust, array $items, array $extra = [], bool $confirm = true) use ($so): int {
            $id = $so->create($extra + ['order_date' => $date, 'customer_id' => $this->cust[$cust], 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => $items], $this->root);
            if ($confirm) {
                $so->confirm($so->find($id), $this->root);
            }
            return $id;
        };
        $amz = ['order_source' => 'website', 'platform_id' => $this->amazon, 'seller_account_id' => $this->a1];
        $this->o[1] = $mk('2026-10-05', 'X', [['product_id' => $this->p1, 'quantity' => '2']], $amz + ['external_order_id' => 'AMZ-1']);
        $this->o[2] = $mk('2026-10-20', 'Y', [['product_id' => $this->p2, 'quantity' => '4']], ['order_source' => 'website', 'platform_id' => $this->web, 'seller_account_id' => $this->w1, 'shipping_charges' => '50']);
        $this->o[3] = $mk('2026-11-03', 'X', [['product_id' => $this->p1, 'quantity' => '1'], ['product_id' => $this->p2, 'quantity' => '2']]);
        $this->o[4] = $mk('2026-11-15', 'Z', [['product_id' => $this->p1, 'quantity' => '3', 'discount_type' => 'amount', 'discount_value' => '100']], $amz + ['external_order_id' => 'AMZ-2']);
        $this->o[5] = $mk('2026-03-31', 'Y', [['product_id' => $this->p2, 'quantity' => '1']]);
        $this->o[6] = $mk('2026-04-01', 'Y', [['product_id' => $this->p2, 'quantity' => '2']]);
        $this->o[7] = $mk('2026-11-20', 'X', [['product_id' => $this->p1, 'quantity' => '1']], [], false);
        $so->cancel($so->find($this->o[3]), 'Customer changed mind', $this->root);
        // O2: invoiced, picked, packed, dispatched, delivered, paid. O4: invoiced, 3 picked, 2 packed and dispatched.
        $this->fulfil($this->o[2], '2026-10-21', '2026-10-22', null, true);
        $this->fulfil($this->o[4], '2026-11-16', '2026-11-17', '2', false);
        $so->setPaymentStatus($so->find($this->o[2]), 'paid', 'UPI', $this->root);
        $this->reports = new SalesReportService($db);
        $this->analytics = new SalesAnalyticsService($db);
    }

    private function product(string $name, string $sku, string $price, string $rate, int $cat, ?int $brand): int
    {
        $db = App::db();
        [$id] = (new ProductService($db))->create(['name' => $name, 'sku' => $sku, 'product_type_id' => (int) $db->scalar("SELECT id FROM product_types WHERE code = 'physical'"), 'unit' => 'pcs'], $this->root, true);
        $db->update('products', ['category_id' => $cat, 'brand_id' => $brand], ['id' => $id]);
        $p = (new ProductService($db))->find($id);
        (new PricingService($db))->add($p, ['price_type' => 'standard_selling', 'amount' => $price, 'effective_from' => '2020-01-01'], $this->root);
        (new TaxConfigService($db))->add($p, ['tax_category_id' => (int) $db->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
            'gst_rate_id' => (int) $db->scalar('SELECT id FROM gst_tax_rates WHERE code = ?', [$rate]), 'hsn_code' => $sku === 'LAMP-1' ? '9405' : '4819', 'effective_from' => '2020-01-01'], $this->root);
        $es = new EntryService($db);
        $eid = $es->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $this->wh, 'entry_date' => '2026-01-01', 'reason' => 'Opening', 'lines' => [['product_id' => $id, 'quantity' => '50', 'unit_cost' => '100']]], null, $this->root);
        $es->submit($es->find($eid), $this->root);
        return $id;
    }

    private function fulfil(int $orderId, string $invoiceDate, string $dispatchDate, ?string $packQty, bool $deliver): void
    {
        $db = App::db();
        $so = new SalesOrderService($db);
        $inv = new InvoiceService($db);
        $iid = $inv->create($so->find($orderId), ['invoice_date' => $invoiceDate], $this->root);
        $inv->submit($inv->find($iid), $this->root);
        $inv->post($inv->find($iid), $this->root);
        $ful = new FulfillmentService($db);
        $t = $ful->createPicking($so->find($orderId), $this->wh, null, $this->root);
        $lines = [];
        foreach ($ful->taskItems($t) as $it) {
            $lines[$it['id']] = ['picked_quantity' => Qty::toInput(Qty::fromDb($it['required_quantity']))];
        }
        $ful->recordPick($ful->task($t), $lines, $this->root);
        $ful->verify($ful->task($t), $this->root);
        $items = [];
        foreach ($ful->packable($orderId, $this->wh) as $r) {
            $items[$r['id']] = ['quantity' => $packQty ?? Qty::toInput($r['left'])];
        }
        $pk = $ful->savePackage($so->find($orderId), null, ['warehouse_id' => $this->wh, 'package_type' => 'box', 'items' => $items], $this->root);
        $ful->confirmPackage($ful->package($pk), $this->root);
        $ds = new DispatchService($db);
        $did = $ds->create($so->find($orderId), ['package_ids' => [$pk], 'shipping_mode' => 'hand_delivery', 'dispatch_date' => $dispatchDate, 'expected_delivery_date' => date('Y-m-d', strtotime($dispatchDate . ' +3 days')), 'invoice_id' => $iid], $this->root);
        $ds->confirm($ds->find($did), $this->root);
        if ($deliver) {
            $ds->confirmDelivery($ds->find($did), ['delivered_date' => '2026-10-24', 'receiver_name' => 'Bimal'], $this->root);
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function row(array $rows, string $col, string $value): array
    {
        foreach ($rows as $r) {
            if ((string) ($r[$col] ?? '') === $value) {
                return $r;
            }
        }
        $this->fail("No row with {$col} = {$value}");
    }

    public function testDashboardCalculations(): void
    {
        $d = $this->analytics->dashboard($this->root, AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-03']));
        $o = $d['orders'];
        $this->assertSame([6, 1, 2, 1, 1, 1, 4], [$o['total'], $o['new'], $o['confirmed'], $o['fulfilled'], $o['partially'], $o['cancelled'], $o['committed']]);
        $s = $d['sales'];
        $this->assertSame(['800000', '10000', '790000', '103200', '5000', '898200', '224550', '11'], array_map('strval', [$s['gross'], $s['discount'], $s['taxable'], $s['tax'], $s['shipping'], $s['total'], $s['aov'], $s['qty'] / Qty::SCALE]));
        $this->assertSame([2, 557200, 70000], [$d['invoices']['count'], $d['invoices']['value'], $d['invoices']['qty']]);
        $this->assertSame(['20.0%', '25.0%', '50.0%'], [$d['rates']['cancellation'], $d['rates']['fulfillment'], $d['rates']['invoicing']]);
        $this->assertSame(['n' => 1, 'value' => 215000], $d['payments']['by_status']['paid']);
        $this->assertSame(['n' => 3, 'value' => 683200], $d['payments']['by_status']['unpaid']);
        $this->assertSame([1, 342200], [$d['payments']['outstanding_n'], $d['payments']['outstanding']], 'posted invoice of an order not marked paid; the paid order\'s invoice is not outstanding');
        $fu = $d['fulfillment'];
        $this->assertSame([1, 1, 2, 1, 2, 1, 0], [$fu['fully'], $fu['partially'], $fu['pending'], $fu['delivered_orders'], $fu['dispatches'], $fu['delivered'], $fu['failed']]);
        $this->assertSame(2.0, $fu['avg_delivery_days'], 'dispatched 22 Oct, delivered 24 Oct');
        $this->assertSame('100.0%', $fu['on_time']);
        $this->assertTrue($fu['avg_fulfil_days'] !== null && $fu['fulfil_sample'] === 1);
    }

    public function testPeriodReportsAndFinancialYearBoundary(): void
    {
        $m = $this->reports->run($this->root, 'monthly', AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']));
        $this->assertSame(9, count($m['rows']), 'April – December, empty months included');
        $oct = $this->row($m['rows'], 'period', 'Oct 2026');
        $this->assertSame([2, 2, 0, 451000, 215000, 1, 1], [$oct['orders'], $oct['committed'], $oct['cancelled'], $oct['total'], $oct['invoiced'], $oct['invoices'], $oct['dispatches']]);
        $nov = $this->row($m['rows'], 'period', 'Nov 2026');
        $this->assertSame([2, 1, 1, 342200, 342200, 1], [$nov['orders'], $nov['committed'], $nov['cancelled'], $nov['total'], $nov['invoiced'], $nov['dispatches']]);
        $this->assertSame([898200, 557200, 4], [$m['totals']['total'], $m['totals']['invoiced'], $m['totals']['committed']]);
        $this->assertSame('224550', (string) $m['totals']['aov']);
        $d = $this->reports->run($this->root, 'daily', AnalyticsFilter::normalize(['from' => '2026-10-01', 'to' => '2026-10-31']));
        $this->assertSame(31, count($d['rows']));
        $this->assertSame(236000, $this->row($d['rows'], 'period', '05 Oct 2026')['total']);
        $q = $this->reports->run($this->root, 'quarterly', AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']));
        $this->assertSame(['Q1 FY 2026-27', 'Q2 FY 2026-27', 'Q3 FY 2026-27'], array_column($q['rows'], 'period'));
        $this->assertSame([105000, 0, 793200], array_column($q['rows'], 'total'));
        $fy = $this->reports->run($this->root, 'fy', AnalyticsFilter::normalize(['from' => '2025-04-01', 'to' => '2026-12-31']));
        $this->assertSame(['FY 2025-26', 'FY 2026-27'], array_column($fy['rows'], 'period'));
        $this->assertSame([52500, 898200], array_column($fy['rows'], 'total'), '31 March belongs to FY 2025-26, 1 April to FY 2026-27');
        $prev = $this->analytics->dashboard($this->root, AnalyticsFilter::normalize(['fy' => '2025-26']));
        $this->assertSame([1, 52500], [$prev['orders']['committed'], $prev['sales']['total']]);
        $this->assertSame(['2025-04-01', '2026-03-31'], [AnalyticsFilter::normalize(['fy' => '2025-26'])['from'], AnalyticsFilter::normalize(['fy' => '2025-26'])['to']]);
        $w = $this->reports->run($this->root, 'weekly', AnalyticsFilter::normalize(['from' => '2026-10-01', 'to' => '2026-10-31']));
        $this->assertSame('Week of 28 Sep 2026', $w['rows'][0]['period'], 'weeks start on Monday');
        $this->assertSame(236000, $this->row($w['rows'], 'period', 'Week of 05 Oct 2026')['total']);
    }

    public function testPlatformSellerAndGstAnalytics(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $p = $this->reports->run($this->root, 'platform', $f);
        $amz = $this->row($p['rows'], 'name', 'Amazon');
        $this->assertSame([2, 2, 0, 578200, 342200, 289100, '64.4%'], [$amz['orders'], $amz['committed'], $amz['cancelled'], $amz['total'], $amz['invoiced'], $amz['aov'], $amz['share']]);
        $web = $this->row($p['rows'], 'name', 'Webshop');
        $this->assertSame([1, 1, 215000, 215000, 5000], [$web['orders'], $web['fulfilled'], $web['total'], $web['invoiced'], $web['shipping']]);
        $man = $this->row($p['rows'], 'name', 'Manual ERP order (no platform)');
        $this->assertSame([2, 1, 1, 105000, '50.0%'], [$man['orders'], $man['committed'], $man['cancelled'], $man['total'], $man['cancel_rate']], 'the draft is not counted');
        $this->assertSame([898200, '100.0%'], [$p['totals']['total'], $p['totals']['share']]);
        $acc = $this->reports->run($this->root, 'account', $f);
        $this->assertSame(578200, $this->row($acc['rows'], 'name', 'Amazon Main')['total']);
        $this->assertSame('Amazon', $this->row($acc['rows'], 'name', 'Amazon Main')['platform']);
        $drill = $this->reports->run($this->root, 'orders', AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31', 'account' => $this->a1]), 1);
        $this->assertSame(2, $drill['total']);
        $this->assertSame(['AMZ-2', 'AMZ-1'], array_column($drill['rows'], 'external'));
        $gst = $this->reports->run($this->root, 'gst', $f);
        $this->assertSame(898200, $gst['rows'][0]['total']);
        $series = $this->analytics->platformSeries($this->root, $f, 'month');
        $this->assertSame(['Amazon', 'Webshop', 'Manual ERP order (no platform)'], array_column($series['series'], 'label'));
        $this->assertSame(23.6, $series['series'][0]['values'][6] / 100, 'Amazon October = ₹2,360');
    }

    public function testProductCategoryBrandAndCustomerAnalytics(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $p = $this->reports->run($this->root, 'product', $f);
        $lamp = $this->row($p['rows'], 'name', 'Lamp');
        $this->assertSame(['5', '3', '2', '1', 490000, 10000, 500000, 'Glow', 'Lamps'], [$lamp['qty'], $lamp['invoiced'], $lamp['dispatched'], $lamp['cancelled_qty'], $lamp['taxable'], $lamp['discount'], $lamp['gross'], $lamp['brand'], $lamp['category']]);
        $gift = $this->row($p['rows'], 'name', 'Gift box');
        $this->assertSame(['6', '4', '4', '2', 300000], [$gift['qty'], $gift['invoiced'], $gift['dispatched'], $gift['cancelled_qty'], $gift['taxable']]);
        $this->assertSame([790000, '11'], [$p['totals']['taxable'], $p['totals']['qty']]);
        $cat = $this->reports->run($this->root, 'category', $f);
        $this->assertSame(490000, $this->row($cat['rows'], 'name', 'Home')['taxable'], 'the subcategory "Lamps" rolls up to "Home"');
        $brand = $this->reports->run($this->root, 'brand', $f);
        $this->assertSame([490000, 300000], [$this->row($brand['rows'], 'name', 'Glow')['taxable'], $this->row($brand['rows'], 'name', 'No brand')['taxable']]);
        $byCat = $this->analytics->dashboard($this->root, AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31', 'category' => $this->catParent]));
        $this->assertSame([490000, 1, 290000 + 52200], [$byCat['sales']['taxable'], $byCat['invoices']['count'], $byCat['invoices']['value']], 'category filter keeps only matching lines (O4 invoice line)');
        $byBrand = $this->reports->run($this->root, 'orders', AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31', 'brand' => $this->brand]), 1);
        $this->assertSame(4, $byBrand['total'], 'orders containing a Glow product (O1, O3, O4, draft O7)');
        App::settings()->update(['sales_segment_high_value' => '3000', 'sales_segment_frequent_orders' => '3', 'sales_segment_dormant_days' => '90', 'sales_slow_moving_quantity' => '5'], (int) $this->root['id'], ['sales_analytics']);
        $c = $this->analytics->customers($this->root, $f);
        $this->assertSame([3, 2, 1, 1], [$c['total'], $c['new'], $c['returning'], $c['with_cancellations']], 'Y ordered in FY 2025-26, so returning');
        $this->assertSame(['high_value' => 2, 'frequent' => 0, 'one_time' => 2, 'new' => 2, 'dormant' => 0], $c['segments']);
        $this->assertSame(1.33, $c['frequency']);
        $cr = $this->reports->run($this->root, 'customer', $f);
        $this->assertSame([2, 1, 1], [$this->row($cr['rows'], 'name', 'Asha Patel')['orders'], $this->row($cr['rows'], 'name', 'Asha Patel')['committed'], $this->row($cr['rows'], 'name', 'Asha Patel')['cancelled']]);
        $slow = $this->analytics->slowProducts($this->root, $f);
        $this->assertSame(['Lamp'], array_column($slow, 'name'), 'Lamp sold 5 (≤ 5); Gift box sold 6');
        $v = $this->reports->run($this->root, 'variant', $f);
        $this->assertSame([], $v['rows'], 'no variant sales');
    }

    public function testInvoiceTaxDiscountAndOutstanding(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $i = $this->analytics->invoices($this->root, $f);
        $this->assertSame([2, 557200, 490000, 62200, 278600, 2, 0, 2], [$i['count'], $i['value'], $i['taxable'], $i['tax'], $i['avg'], $i['orders_invoiced'], $i['orders_partly'], $i['orders_uninvoiced']]);
        $reg = $this->reports->run($this->root, 'invoices', $f, 1);
        $this->assertSame(2, $reg['total']);
        $this->assertSame([490000, 31100, 31100, 0, 557200], [$reg['totals']['taxable'], $reg['totals']['cgst'], $reg['totals']['sgst'], $reg['totals']['igst'], $reg['totals']['total']]);
        $tax = $this->reports->run($this->root, 'tax', $f);
        $this->assertSame([490000, 31100, 31100, 0, 62200, 2], [$tax['rows'][0]['taxable'], $tax['rows'][0]['cgst'], $tax['rows'][0]['sgst'], $tax['rows'][0]['igst'], $tax['rows'][0]['tax'], $tax['rows'][0]['docs']]);
        $rate = $this->reports->run($this->root, 'tax', array_merge($f, ['group' => 'rate']));
        $byRate = array_combine(array_column($rate['rows'], 'rate'), array_column($rate['rows'], 'tax'));
        ksort($byRate);
        $this->assertSame(['18%' => 52200, '5%' => 10000], $byRate);
        $orders = $this->reports->run($this->root, 'tax', array_merge($f, ['group' => 'orders']));
        $this->assertSame([790000, 103200], [$orders['totals']['taxable'], $orders['totals']['tax']]);
        $hsn = $this->reports->run($this->root, 'hsn', $f);
        $this->assertSame(['4819' => 200000, '9405' => 290000], array_combine(array_column($hsn['rows'], 'hsn'), array_column($hsn['rows'], 'taxable')), 'posted invoices only: O2 gift boxes, O4 lamps');
        // Changing today's tax configuration never changes stored invoice taxes.
        App::db()->update('product_tax_configs', ['gst_rate_id' => (int) App::db()->scalar("SELECT id FROM gst_tax_rates WHERE code = 'GST28'")], ['product_id' => $this->p1]);
        $this->assertSame(62200, $this->reports->run($this->root, 'tax', $f)['totals']['tax']);
        $disc = $this->reports->run($this->root, 'discounts', $f);
        $lamp = $this->row($disc['rows'], 'name', 'Lamp');
        $this->assertSame([500000, 10000, 0, 10000, '2.0%', 2, 1], [$lamp['gross'], $lamp['item'], $lamp['order'], $lamp['discount'], $lamp['rate'], $lamp['lines'], $lamp['discounted']]);
        $byPlatform = $this->reports->run($this->root, 'discounts', array_merge($f, ['group' => 'platform']));
        $this->assertSame(10000, $this->row($byPlatform['rows'], 'name', 'Amazon')['discount']);
        $out = $this->reports->run($this->root, 'outstanding', $f, 1);
        $this->assertSame(1, $out['total']);
        $this->assertSame([342200, 'Unpaid'], [$out['rows'][0]['total'], $out['rows'][0]['payment']]);
    }

    public function testEstimatedProfitabilityUsesInventoryCostOfDispatchedGoods(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $r = $this->reports->run($this->root, 'profitability', $f);
        $gift = $this->row($r['rows'], 'name', 'Gift box');
        $this->assertSame(['4', 200000, 40000, 160000, '80.0%', '0'], [$gift['qty'], $gift['sales'], $gift['cost'], $gift['profit'], $gift['margin'], $gift['uncosted']]);
        $lamp = $this->row($r['rows'], 'name', 'Lamp');
        $this->assertSame(['2', 193333, 20000, 173333], [$lamp['qty'], $lamp['sales'], $lamp['cost'], $lamp['profit']], '2 of 3 lamps: ₹2,900 × 2/3 sales value; cost 2 × ₹100');
        $this->assertSame([393333, 60000, 333333, '84.7%'], [$r['totals']['sales'], $r['totals']['cost'], $r['totals']['profit'], $r['totals']['margin']]);
        $this->assertContains('ESTIMATE', (string) $r['notice']);
        $byPlatform = $this->reports->run($this->root, 'profitability', array_merge($f, ['group' => 'platform']));
        $this->assertSame([173333, 160000], [$this->row($byPlatform['rows'], 'name', 'Amazon')['profit'], $this->row($byPlatform['rows'], 'name', 'Webshop')['profit']]);
        // Cost and margin columns need their own permissions.
        $u = $this->makeUser('analyst@example.com', [], name: 'Analyst');
        $this->grant($u, ['view', 'view_all', 'view_reports', 'view_profitability', 'view_sales_values']);
        $limited = $this->reports->run($u, 'profitability', $f);
        $this->assertSame(false, isset($limited['columns']['cost']) || isset($limited['columns']['profit']) || isset($limited['columns']['margin']));
        $this->assertTrue(isset($limited['columns']['sales']));
    }

    private function grant(array $user, array $actions): void
    {
        foreach ($actions as $a) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', ['sales_analytics.' . $a]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    public function testFulfillmentDispatchDeliveryAndStatusReports(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $ful = $this->reports->run($this->root, 'fulfillment', $f, 1);
        $this->assertSame(4, $ful['total']);
        $o4 = $this->row($ful['rows'], 'ordered', '3');
        $this->assertSame(['3', '3', '2', '2', '0', '1', '1'], [$o4['ordered'], $o4['picked'], $o4['packed'], $o4['dispatched'], $o4['delivered'], $o4['pending'], $o4['reserved']]);
        $dl = $this->reports->run($this->root, 'delivery', $f, 1);
        $this->assertSame(2, $dl['total']);
        $done = $this->row($dl['rows'], 'delivered', '2026-10-24');
        $this->assertSame(['2', 'On time'], [$done['days'], $done['on_time']]);
        $disp = $this->reports->run($this->root, 'dispatch', $f, 1);
        $this->assertSame(2, $disp['total']);
        $st = $this->reports->run($this->root, 'status', $f);
        $this->assertSame(1, $this->row($st['rows'], 'status', 'Paid')['orders']);
        $this->assertSame(2, $this->row($st['rows'], 'status', 'Confirmed')['orders']);
        $c = $this->reports->run($this->root, 'cancellations', $f, 1);
        $this->assertSame([1, 'Customer changed mind', 223000], [$c['total'], $c['rows'][0]['reason'], $c['rows'][0]['total']]);
        $this->assertContains('20.0%', (string) $c['notice']);
        $w = $this->analytics->warehouseKpis($this->root, AnalyticsFilter::normalize(['from' => '2020-01-01', 'to' => '2026-12-31']));
        $this->assertSame([2, 2, 0, 2], [$w['picking_lists'], $w['verified'], $w['short_picks'], $w['packages']]);
    }

    public function testTrendsAndComparison(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-10-01', 'to' => '2026-11-30', 'compare_from' => '2026-04-01', 'compare_to' => '2026-05-31']);
        $t = $this->analytics->trend($this->root, $f, 'month');
        $this->assertSame(['Oct 2026', 'Nov 2026'], $t['labels']);
        $this->assertSame([4510.0, 3422.0], $t['total']);
        $this->assertSame([2150.0, 3422.0], $t['invoiced']);
        $this->assertSame([0, 1], $t['cancelled']);
        $c = $this->analytics->compare($this->root, $f, 'month');
        $total = $this->row($c['rows'], 'key', 'total');
        $this->assertSame([793200, 105000, '+655.4%'], [$total['a'], $total['b'], $total['change']]);
        $this->assertSame([1050.0, 0.0], $c['b']['total']);
        $g = $this->analytics->customers($this->root, $f)['growth'];
        $this->assertSame(['2026-10-05' => 1, '2026-11-15' => 1], $g, 'first committed orders of X and Z');
    }

    public function testRecordScopeColumnPermissionsAndCustomerMasking(): void
    {
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        // Seller-account scope: only orders of the assigned Amazon account.
        $op = $this->makeUser('op@example.com', [], name: 'Operator');
        $this->grant($op, ['view', 'view_assigned', 'view_dashboard', 'view_reports', 'view_product_analytics']);
        App::db()->insert('user_resource_assignments', ['user_id' => $op['id'], 'resource_type' => 'seller_account', 'resource_id' => $this->a1, 'created_at' => now()]);
        App::flushAuthorization();
        $d = $this->analytics->dashboard($op, $f);
        $this->assertSame([2, 2], [$d['orders']['total'], $d['orders']['committed']]);
        $p = $this->reports->run($op, 'product', $f);
        $this->assertSame(['Lamp'], array_column($p['rows'], 'name'));
        $this->assertSame(false, isset($p['columns']['taxable']) || isset($p['columns']['tax']), 'no sales or tax values without view_sales_values / view_tax_values');
        $this->assertTrue(isset($p['columns']['qty']));
        $this->assertSame(false, $this->reports->allowed($op, 'customer'));
        $this->assertSame(false, $this->reports->allowed($op, 'tax'));
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $this->reports->run($op, 'platform', $f));
        $reg = $this->reports->run($op, 'orders', $f, 1);
        $this->assertSame(false, isset($reg['columns']['customer']) || isset($reg['columns']['code']), 'customer columns need customer analytics');
        // Customer names follow the customer_name field rule.
        $mgr = $this->makeUser('mgr@example.com', [], name: 'Manager');
        $this->grant($mgr, ['view', 'view_all', 'view_reports', 'view_customer_analytics', 'view_sales_values']);
        $field = (int) App::db()->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_analytics' AND f.field_key = 'customer_name'");
        App::db()->insert('user_field_overrides', ['user_id' => $mgr['id'], 'field_id' => $field, 'access' => 'masked', 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        $cr = $this->reports->run($mgr, 'customer', $f);
        $names = array_column($cr['rows'], 'name');
        $this->assertSame(0, count(array_filter($names, static fn ($n) => in_array($n, ['Asha Patel', 'Bimal Shah', 'Chirag Rao'], true))));
        $this->assertSame(3, count(array_filter(array_column($cr['rows'], 'code'))), 'customer codes stay visible');
        $csv = (new TableExport($cr['title'], $cr['columns'], $cr['rows'], $cr['meta'], $cr['totals']))->csv();
        $this->assertNotContains('Asha Patel', $csv);
        $this->assertNotContains('98250', $csv, 'contact details are never part of a report');
        $this->assertNotContains('@example.com', $csv);
    }

    public function testCsvFormulaInjectionIsNeutralised(): void
    {
        App::db()->update('sales_customers', ['name' => '=HYPERLINK("http://evil")', 'business_name' => null], ['id' => $this->cust['X']]);
        $cr = $this->reports->run($this->root, 'customer', AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']));
        $csv = (new TableExport($cr['title'], $cr['columns'], $cr['rows'], $cr['meta'], $cr['totals']))->csv();
        $this->assertContains("\"'=HYPERLINK", $csv);
        $this->assertNotContains(',"=HYPERLINK', $csv);
    }

    public function testReconciliationFindsInconsistencies(): void
    {
        $svc = new SalesReconciliationService(App::db());
        $f = AnalyticsFilter::normalize(['from' => '2020-01-01', 'to' => '2026-12-31']);
        $clean = $svc->run($this->root, $f);
        $this->assertSame(0, array_sum(array_column($clean, 'count')), json_encode(array_map(static fn ($c) => $c['rows'], $clean)));
        $db = App::db();
        $db->update('sales_orders', ['taxable_total' => '1999.00'], ['id' => $this->o[1]]);
        $db->update('sales_invoices', ['grand_total' => '9999.00'], ['order_id' => $this->o[4]]);
        $item4 = (int) $db->scalar('SELECT id FROM sales_order_items WHERE order_id = ?', [$this->o[4]]);
        $db->update('sales_order_items', ['fulfilled_quantity' => '3.0000'], ['id' => $item4]);
        $d2 = (int) $db->scalar('SELECT id FROM sales_dispatches WHERE order_id = ?', [$this->o[2]]);
        $db->update('sales_dispatches', ['inventory_entry_id' => null], ['id' => $d2]);
        $db->update('sales_dispatch_items', ['delivered_quantity' => '9.0000'], ['dispatch_id' => $d2]);
        $db->execute("UPDATE sales_invoices SET status = 'cancelled' WHERE order_id = ?", [$this->o[2]]);
        $r = $svc->run($this->root, $f);
        $this->assertSame(1, $r['order_totals']['count']);
        $this->assertContains('taxable', $r['order_totals']['rows'][0]['detail']);
        $this->assertSame(1, $r['invoice_totals']['count']);
        $this->assertSame(1, $r['over_dispatched']['count']);
        $this->assertSame(1, $r['over_delivered']['count']);
        $this->assertSame(1, $r['unlinked_dispatches']['count']);
        $this->assertContains('no stock document', $r['unlinked_dispatches']['rows'][0]['detail']);
        $this->assertContains('is cancelled', $r['unlinked_dispatches']['rows'][0]['detail']);
        $this->assertSame(1, $r['missing_invoices']['count'], 'O2 dispatched but its invoice is no longer posted');
        $this->assertSame(1, $r['incomplete_fulfillment']['count'], 'O4: everything marked dispatched on the line but still partly fulfilled');
        $id = $svc->log($this->root, $f, $r);
        $this->assertSame('issues', $db->scalar('SELECT status FROM sales_data_reconciliation_logs WHERE id = ?', [$id]));
        // Over-invoicing (an extra active invoice of the same line) and duplicate numbers are found too.
        $inv = $db->first('SELECT * FROM sales_invoices WHERE order_id = ?', [$this->o[4]]);
        $copy = $inv;
        unset($copy['id']);
        $copy['uuid'] = 'dup';
        $copy['sequence_no'] = 99;
        $copy['status'] = 'posted';
        $copy['invoice_number'] .= '-X';
        $newId = $db->insert('sales_invoices', $copy);
        foreach ($db->select('SELECT * FROM sales_invoice_items WHERE invoice_id = ?', [$inv['id']]) as $it) {
            unset($it['id']);
            $it['invoice_id'] = $newId;
            $db->insert('sales_invoice_items', $it);
        }
        $r = $svc->run($this->root, $f);
        $this->assertSame(1, $r['over_invoiced']['count']);
        $this->assertSame(0, $r['duplicate_invoices']['count'], 'the unique index already prevents duplicate numbers per GSTIN');
    }

    public function testSavedFiltersAndScheduledReports(): void
    {
        $saved = new SavedReportService(App::db());
        $sid = $saved->save($this->root, 'platform', 'Amazon Q3', ['platform' => (string) $this->amazon, 'preset' => 'this_quarter', 'evil' => 'DROP'], true);
        $def = $saved->defaultFor($this->root, 'platform');
        ksort($def);
        $this->assertSame(['platform' => $this->amazon, 'preset' => 'this_quarter'], $def);
        $this->assertThrows(ValidationException::class, fn () => $saved->save($this->root, 'unknown', 'x', [], false));
        $other = $this->makeUser('other@example.com', [], name: 'Other');
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $saved->find($sid, $other));

        $svc = new ReportScheduleService(App::db());
        $viewer = $this->makeUser('viewer2@example.com', ['viewer'], name: 'Viewer');
        $analyst = $this->makeUser('analyst2@example.com', [], name: 'Analyst');
        $this->grant($analyst, ['view', 'view_all', 'view_reports', 'export_pdf', 'view_sales_values']);
        $this->assertThrows(ValidationException::class, fn () => $svc->save(null, ['name' => 'Monthly', 'report_key' => 'monthly', 'period' => 'previous_month', 'frequency' => 'monthly', 'run_day' => '1',
            'run_hour' => '7', 'format' => 'pdf', 'recipients' => [$viewer['id']]], $this->root), 'cannot receive this report');
        $id = $svc->save(null, ['name' => 'Monthly sales', 'report_key' => 'monthly', 'period' => 'previous_month', 'frequency' => 'monthly', 'run_day' => '1', 'run_hour' => '7', 'format' => 'pdf',
            'recipients' => [$this->root['id'], $analyst['id']], 'filters' => ['platform' => (string) $this->amazon]], $this->root);
        $s = App::db()->first('SELECT * FROM sales_report_schedules WHERE id = ?', [$id]);
        $this->assertSame('{"platform":' . $this->amazon . '}', $s['filters']);
        $this->assertSame('2027-01-01 01:30:00', ReportScheduleService::nextRun('monthly', 1, 7, '2026-12-03 10:00:00'), '1 Jan 07:00 IST = 01:30 UTC');
        $this->assertSame('2026-12-07 01:30:00', ReportScheduleService::nextRun('weekly', 1, 7, '2026-12-03 10:00:00'), 'next Monday');
        $this->assertSame('2027-01-05 01:30:00', ReportScheduleService::nextRun('quarterly', 5, 7, '2026-12-03 10:00:00'));
        $this->assertSame(['2026-11-01', '2026-11-30'], ReportScheduleService::periodRange('previous_month', '2026-12-03'));
        $this->assertSame(['2026-11-23', '2026-11-29'], ReportScheduleService::periodRange('previous_week', '2026-12-03'));
        $this->assertSame(['2026-07-01', '2026-09-30'], ReportScheduleService::periodRange('previous_quarter', '2026-12-03'));
        // Due: runs once for every recipient with their own permissions; a recipient who lost access is skipped.
        App::db()->update('sales_report_schedules', ['next_run_at' => '2026-01-01 00:00:00'], ['id' => $id]);
        App::db()->execute("DELETE FROM user_permission_overrides WHERE user_id = ? AND permission_id = (SELECT id FROM permissions WHERE slug = 'sales_analytics.export_pdf')", [$analyst['id']]);
        App::flushAuthorization();
        $this->assertSame(1, $svc->runDue('2026-12-03 10:00:00'));
        $this->assertSame(0, $svc->runDue('2026-12-03 10:00:00'), 'not due again');
        $logs = App::db()->select('SELECT * FROM sales_report_execution_logs WHERE schedule_id = ? ORDER BY user_id', [$id]);
        $this->assertSame(2, count($logs));
        $mine = $logs[0]['user_id'] == $this->root['id'] ? $logs[0] : $logs[1];
        $theirs = $logs[0]['user_id'] == $this->root['id'] ? $logs[1] : $logs[0];
        $this->assertSame(['success', 'skipped'], [$mine['status'], $theirs['status']]);
        $this->assertContains('no permission to export PDF', (string) $theirs['message']);
        $this->assertSame('%PDF', substr(ReportScheduleService::store()->read((string) $mine['stored_name']), 0, 4));
        $this->assertSame(0, (int) $mine['email_sent'], 'no real mail service is configured');
        $this->assertSame(['2026-11-01', '2026-11-30'], [$mine['period_from'], $mine['period_to']]);
        $this->assertSame((int) $mine['id'], (int) $svc->downloadable((int) $mine['id'], $this->root)['id']);
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $svc->downloadable((int) $mine['id'], $analyst), 'not found');
        $this->assertSame('2027-01-01 01:30:00', App::db()->scalar('SELECT next_run_at FROM sales_report_schedules WHERE id = ?', [$id]));
    }

    public function testIntegrationHooksForLaterPhasesAreReadOnlyAndConsistent(): void
    {
        $db = App::db();
        $before = [(int) $db->scalar('SELECT COUNT(*) FROM sales_orders'), (int) $db->scalar('SELECT COUNT(*) FROM sales_invoices'), (int) $db->scalar('SELECT COUNT(*) FROM inventory_stock_movements')];
        $i = new SalesAnalyticsIntegration($db);
        $s = $i->periodSummary($this->root, '2026-04-01', '2026-12-31');
        $this->assertSame([4, 790000, 898200, 490000, 62200, 557200, 2], [$s['committed_orders'], $s['order_taxable'], $s['order_value'], $s['invoiced_taxable'], $s['invoiced_tax'], $s['invoiced_value'], $s['invoice_count']]);
        $this->assertSame([393333, 60000, null, 'paise'], [$s['dispatched_sales_value'], $s['dispatched_cost_estimate'], $s['marketplace_charges'], $s['money_unit']], 'no verified marketplace charges before Phase 10');
        $this->assertSame(null, (new NoVerifiedMarketplaceCharges())->verifiedCharges($this->root, AnalyticsFilter::normalize([]), 'platform'));
        $tax = $i->outputTax($this->root, '2026-04-01', '2026-12-31', $this->gst);
        $byRate = array_combine(array_column($tax, 'rate'), array_column($tax, 'tax'));
        ksort($byRate);
        $this->assertSame(['18%' => 52200, '5%' => 10000], $byRate);
        $this->assertSame(2, count($i->hsnSummary($this->root, '2026-04-01', '2026-12-31')));
        $this->assertSame($before, [(int) $db->scalar('SELECT COUNT(*) FROM sales_orders'), (int) $db->scalar('SELECT COUNT(*) FROM sales_invoices'), (int) $db->scalar('SELECT COUNT(*) FROM inventory_stock_movements')]);
        $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM sqlite_master WHERE name = 'journal_entries'") > 0 ? (int) $db->scalar('SELECT COUNT(*) FROM journal_entries') : 0, 'no journal entries');
        $u = $this->makeUser('noval@example.com', [], name: 'No values');
        $this->grant($u, ['view', 'view_all', 'view_dashboard']);
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $i->periodSummary($u, '2026-04-01', '2026-12-31'));
    }

    public function testLargeDatasetPerformance(): void
    {
        $db = App::db();
        $order = $db->first('SELECT * FROM sales_orders WHERE id = ?', [$this->o[1]]);
        $item = $db->first('SELECT * FROM sales_order_items WHERE order_id = ?', [$this->o[1]]);
        $db->transaction(function () use ($db, $order, $item): void {
            for ($n = 0; $n < 3000; $n++) {
                $o = $order;
                unset($o['id']);
                $o['uuid'] = 'perf-' . $n;
                $o['order_number'] = 'PERF-' . $n;
                $o['idempotency_key'] = null;
                $o['external_order_id'] = null;
                $o['order_date'] = date('Y-m-d', strtotime('2026-04-01 +' . ($n % 240) . ' days'));
                $o['status'] = $n % 10 === 0 ? 'cancelled' : 'confirmed';
                $id = $db->insert('sales_orders', $o);
                $i = $item;
                unset($i['id']);
                $i['order_id'] = $id;
                $db->insert('sales_order_items', $i);
            }
        });
        $f = AnalyticsFilter::normalize(['from' => '2026-04-01', 'to' => '2026-12-31']);
        $start = microtime(true);
        $mem = memory_get_usage();
        $d = $this->analytics->dashboard($this->root, $f);
        $this->analytics->trend($this->root, $f, 'week');
        $m = $this->reports->run($this->root, 'monthly', $f);
        $p = $this->reports->run($this->root, 'product', $f);
        $reg = $this->reports->run($this->root, 'orders', $f, 3, 50);
        $this->reports->run($this->root, 'platform', $f);
        $elapsed = microtime(true) - $start;
        $this->assertSame(3006, $d['orders']['total']);
        $this->assertSame(2700 + 4, $d['orders']['committed']);
        $this->assertSame(50, count($reg['rows']), 'registers are paginated in SQL');
        $this->assertSame(3006, $reg['total']);
        $this->assertSame((string) (2700 * 2 + 5), $this->row($p['rows'], 'name', 'Lamp')['qty']);
        $this->assertSame(898200 + 2700 * 236000, $m['totals']['total']);
        $this->assertTrue($elapsed < 10.0, sprintf('analytics over 3,000 orders took %.2fs', $elapsed));
        $this->assertTrue(memory_get_usage() - $mem < 30 * 1024 * 1024, 'aggregated in SQL, not loaded into PHP');
    }
}
