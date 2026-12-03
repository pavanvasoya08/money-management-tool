<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\Analytics\SalesReportService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;

/**
 * Phase 9C through real HTTP requests: every analytics screen and report renders, exports (CSV / Excel / PDF) and
 * print work and are logged, saved filters and schedules work from the forms (CSRF enforced), permissions return 403
 * and customer names are masked for users with a masked field rule.
 */
final class SalesAnalyticsHttpTest extends HttpTestCase
{
    private array $root;
    private int $order;

    public function setUp(): void
    {
        parent::setUp();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $state = (int) $db->scalar("SELECT id FROM gst_states WHERE code = '24'");
        $wh = (new WarehouseService($db))->create(['name' => 'Main', 'warehouse_type_id' => (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'"), 'city' => 'Ahmedabad', 'state_id' => $state], $this->root);
        $first = '24AAACM1234M1Z';
        $gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first . GstinValidator::checksum($first), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'Ahmedabad', 'addr_state_id' => $state, 'addr_pin_code' => '380001'], $this->root)[0];
        (new InvoiceSeriesService($db))->create(['gst_registration_id' => $gst, 'name' => 'GJ', 'prefix' => 'MT/{FY2}/', 'number_padding' => 4, 'is_default' => 1], $this->root);
        $ps = new ProductService($db);
        $product = $ps->create(['name' => 'Brass Diya', 'sku' => 'DIYA-1', 'product_type_id' => (int) $db->scalar("SELECT id FROM product_types WHERE code = 'physical'"), 'unit' => 'pcs'], $this->root, true)[0];
        $p = $ps->find($product);
        (new PricingService($db))->add($p, ['price_type' => 'standard_selling', 'amount' => '500', 'effective_from' => '2020-01-01'], $this->root);
        (new TaxConfigService($db))->add($p, ['tax_category_id' => (int) $db->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
            'gst_rate_id' => (int) $db->scalar("SELECT id FROM gst_tax_rates WHERE code = 'GST5'"), 'hsn_code' => '7419', 'effective_from' => '2020-01-01'], $this->root);
        $es = new EntryService($db);
        $eid = $es->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $wh, 'entry_date' => BusinessDate::today(), 'reason' => 'Opening', 'lines' => [['product_id' => $product, 'quantity' => '50', 'unit_cost' => '200']]], null, $this->root);
        $es->submit($es->find($eid), $this->root);
        $customer = (new CustomerService($db))->create(['name' => 'Kavita Shah', 'customer_type' => 'individual', 'mobile' => '9876543210', 'email' => 'kavita@example.com',
            'shipping' => ['line1' => '7 Lake Road', 'city' => 'Vadodara', 'state_id' => $state, 'pin_code' => '390001']], $this->root);
        $orders = new SalesOrderService($db);
        $this->order = $orders->create(['customer_id' => $customer, 'gst_registration_id' => $gst, 'warehouse_id' => $wh, 'items' => [['product_id' => $product, 'quantity' => '4']]], $this->root);
        $orders->confirm($orders->find($this->order), $this->root);
        $inv = new InvoiceService($db);
        $iid = $inv->create($orders->find($this->order), [], $this->root);
        $inv->submit($inv->find($iid), $this->root);
        $inv->post($inv->find($iid), $this->root);
        $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
    }

    private function grant(array $user, array $actions): void
    {
        foreach ($actions as $a) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', ['sales_analytics.' . $a]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    private function clean(array $r, string $url): void
    {
        $this->assertSame(200, $r['status'], $url . ' → ' . mb_substr(strip_tags($r['body']), 0, 400));
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "{$url} contains {$bad}");
        }
    }

    public function testEveryScreenAndReportRendersForSuperAdmin(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $pages = ['/sales/analytics', '/sales/analytics?preset=last_30_days', '/sales/analytics/overview', '/sales/analytics/trends', '/sales/analytics/trends?granularity=week&compare_from=2025-04-01&compare_to=2025-12-31',
            '/sales/analytics/platforms', '/sales/analytics/seller-accounts', '/sales/analytics/products', '/sales/analytics/categories', '/sales/analytics/customers',
            '/sales/analytics/invoices', '/sales/analytics/discounts', '/sales/analytics/discounts?group=platform', '/sales/analytics/tax', '/sales/analytics/fulfillment',
            '/sales/analytics/dispatch', '/sales/analytics/profitability', '/sales/analytics/profitability?group=category', '/sales/analytics/reconciliation', '/sales/analytics/reconciliation?run=1',
            '/sales/analytics/reports', '/sales/analytics/saved', '/sales/analytics/schedules', '/sales/analytics/schedules?new=1', '/sales/analytics/history'];
        foreach (array_keys(SalesReportService::REPORTS) as $key) {
            $pages[] = '/sales/analytics/reports/' . $key;
        }
        foreach ($pages as $url) {
            $this->clean($b->get($url), $url);
        }
        $dash = $b->get('/sales/analytics?fy=' . \App\Services\Sales\InvoiceSeriesService::financialYear(BusinessDate::today()));
        $this->assertContains('2,100.00', $dash['body'], 'order value ₹2,000 + 5 % GST');
        $this->assertContains('Kavita Shah', $b->get('/sales/analytics/reports/customer')['body']);
        $this->assertSame(404, $b->get('/sales/analytics/reports/unknown')['status']);
        $this->assertSame(400, $b->get('/sales/analytics/reports/orders/export?format=exe')['status']);
    }

    public function testExportsAndPrintAreLoggedAndAudited(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $csv = $b->get('/sales/analytics/reports/invoices/export?format=csv&preset=this_fy');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('text/csv', strtolower($csv['headers']));
        $this->assertContains('MT/', $csv['body']);
        $this->assertNotContains('9876543210', $csv['body']);
        $x = $b->get('/sales/analytics/reports/product/export?format=xlsx');
        $this->assertSame([200, 'PK'], [$x['status'], substr($x['body'], 0, 2)]);
        $pdf = $b->get('/sales/analytics/reports/monthly/export?format=pdf');
        $this->assertSame([200, '%PDF'], [$pdf['status'], substr($pdf['body'], 0, 4)]);
        $this->assertContains('application/pdf', strtolower($pdf['headers']), 'the export content type is not overridden by the HTML default');
        $this->assertContains('spreadsheetml', strtolower($x['headers']));
        $this->assertNotContains('text/html', strtolower($pdf['headers']));
        $pr = $b->get('/sales/analytics/reports/tax/print');
        $this->clean($pr, 'print');
        $this->assertContains('CGST', $pr['body']);
        $logs = App::db()->select("SELECT trigger_type, format, report_key FROM sales_report_execution_logs ORDER BY id");
        $this->assertSame([['export', 'csv', 'invoices'], ['export', 'xlsx', 'product'], ['export', 'pdf', 'monthly'], ['print', 'html', 'tax']],
            array_map(static fn ($l) => [$l['trigger_type'], $l['format'], $l['report_key']], $logs));
        $this->assertSame(3, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.report_exported'"));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.report_printed'"));
    }

    public function testSavedFiltersAndSchedulesFromTheForms(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $this->assertSame(419, $b->post('/sales/analytics/saved', ['report' => 'products', 'name' => 'No token'], false)['status']);
        $this->clean($b->get('/sales/analytics/saved'), 'saved reports');
        $r = $b->post('/sales/analytics/saved', ['report' => 'products', 'name' => 'This FY products', 'filters' => ['preset' => 'this_fy', 'status' => 'confirmed'], 'is_default' => '1',
            'back' => 'https://evil.example/']);
        $this->assertSame(302, $r['status']);
        $this->assertNotContains('evil.example', $r['location']);
        $id = (int) App::db()->scalar("SELECT id FROM sales_report_saved_filters WHERE name = 'This FY products'");
        $this->assertTrue($id > 0);
        $open = $b->get('/sales/analytics/saved/' . $id . '/open');
        $this->assertSame(302, $open['status']);
        $this->assertContains('/sales/analytics/products?', $open['location']);
        $this->assertContains('preset=this_fy', $open['location']);
        $this->clean($b->get('/sales/analytics/products'), 'products with default filters');
        // Schedule: saved, run now, file downloadable by the recipient.
        $s = $b->post('/sales/analytics/schedules', ['name' => 'Weekly invoices', 'report_key' => 'invoices', 'period' => 'previous_week', 'frequency' => 'weekly', 'run_day' => '1',
            'run_hour' => '8', 'format' => 'csv', 'status' => 'active', 'recipients' => [$this->root['id']]]);
        $this->assertSame(302, $s['status'], strip_tags($b->get('/sales/analytics/schedules?new=1')['body']));
        $sid = (int) App::db()->scalar("SELECT id FROM sales_report_schedules WHERE name = 'Weekly invoices'");
        $this->assertTrue($sid > 0);
        $this->assertSame(302, $b->post('/sales/analytics/schedules/' . $sid, ['action' => 'run'])['status']);
        $log = App::db()->first("SELECT * FROM sales_report_execution_logs WHERE schedule_id = ? AND trigger_type = 'run_now'", [$sid]);
        $this->assertSame('success', $log['status']);
        $dl = $b->get('/sales/analytics/history/' . $log['id'] . '/download');
        $this->assertSame(200, $dl['status']);
        $this->assertContains('text/csv', strtolower($dl['headers']));
        $this->assertContains('Weekly invoices', $b->get('/sales/analytics/history')['body']);
        // Another user cannot open the saved filter, the schedule or the file.
        $other = $this->makeUser('other@example.com', [], name: 'Other');
        $this->grant($other, ['view', 'view_all', 'view_reports', 'schedule_reports', 'manage_saved_reports']);
        $c = $this->browser();
        $this->signIn($c, 'other@example.com');
        $this->assertSame(404, $c->get('/sales/analytics/saved/' . $id . '/open')['status']);
        $this->assertSame(404, $c->get('/sales/analytics/schedules?edit=' . $sid)['status']);
        $this->assertSame(404, $c->get('/sales/analytics/history/' . $log['id'] . '/download')['status']);
        $this->assertNotContains('Weekly invoices', $c->get('/sales/analytics/history')['body']);
    }

    public function testPermissionsAndMasking(): void
    {
        $v = $this->browser();
        $this->signIn($v, 'viewer@example.com');
        foreach (['/sales/analytics', '/sales/analytics/reports', '/sales/analytics/reports/orders/export?format=csv', '/sales/analytics/profitability', '/sales/analytics/schedules'] as $url) {
            $this->assertSame(403, $v->get($url)['status'], $url);
        }
        $u = $this->makeUser('analyst@example.com', [], name: 'Analyst');
        $this->grant($u, ['view', 'view_all', 'view_dashboard', 'view_reports', 'view_customer_analytics', 'export_csv']);
        $field = (int) App::db()->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_analytics' AND f.field_key = 'customer_name'");
        App::db()->insert('user_field_overrides', ['user_id' => $u['id'], 'field_id' => $field, 'access' => 'masked', 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        $b = $this->browser();
        $this->signIn($b, 'analyst@example.com');
        $this->clean($b->get('/sales/analytics'), 'dashboard');
        $cust = $b->get('/sales/analytics/reports/customer');
        $this->clean($cust, 'customer report');
        $this->assertNotContains('Kavita Shah', $cust['body']);
        $csv = $b->get('/sales/analytics/reports/customer/export?format=csv');
        $this->assertSame(200, $csv['status']);
        $this->assertNotContains('Kavita Shah', $csv['body']);
        $this->assertSame(403, $b->get('/sales/analytics/reports/customer/export?format=xlsx')['status'], 'no Excel permission');
        $this->assertSame(403, $b->get('/sales/analytics/reports/customer/print')['status']);
        $this->assertSame(403, $b->get('/sales/analytics/reports/tax')['status'], 'tax report needs view_tax_values');
        $this->assertSame(403, $b->get('/sales/analytics/profitability')['status']);
        $this->assertSame(403, $b->get('/sales/analytics/reconciliation')['status']);
        $inv = $b->get('/sales/analytics/reports/invoices');
        $this->clean($inv, 'invoice register');
        $this->assertNotContains('2,100.00', $inv['body'], 'no sales values without view_sales_values');
    }
}
