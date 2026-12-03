<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Admin\PermissionService;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;

/** Phase 9A through real HTTP requests: every page renders, permissions, record scope, customer data masking, server-side totals, export and CSRF. */
final class SalesSecurityTest extends HttpTestCase
{
    private array $root;
    private int $wh;
    private int $gst;
    private int $product;
    private int $customer;
    private int $order;
    private int $confirmed;

    public function setUp(): void
    {
        parent::setUp();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $state = static fn (string $c): int => (int) $db->scalar('SELECT id FROM gst_states WHERE code = ?', [$c]);
        $this->wh = (new WarehouseService($db))->create(['name' => 'Main', 'warehouse_type_id' => (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'")], $this->root);
        $first = '24AAACM1234M1Z';
        $this->gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first . GstinValidator::checksum($first), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'Ahmedabad', 'addr_state_id' => $state('24'), 'addr_pin_code' => '380001'], $this->root)[0];
        $ps = new ProductService($db);
        $this->product = $ps->create(['name' => 'Brass Diya', 'product_type_id' => (int) $db->scalar("SELECT id FROM product_types WHERE code = 'physical'"), 'unit' => 'pcs'], $this->root, true)[0];
        $p = $ps->find($this->product);
        (new PricingService($db))->add($p, ['price_type' => 'standard_selling', 'amount' => '500', 'effective_from' => '2020-01-01'], $this->root);
        (new TaxConfigService($db))->add($p, ['tax_category_id' => (int) $db->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
            'gst_rate_id' => (int) $db->scalar("SELECT id FROM gst_tax_rates WHERE code = 'GST5'"), 'hsn_code' => '7419', 'effective_from' => '2020-01-01'], $this->root);
        $es = new EntryService($db);
        $eid = $es->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $this->wh, 'entry_date' => BusinessDate::today(), 'reason' => 'Opening', 'lines' => [['product_id' => $this->product, 'quantity' => '50', 'unit_cost' => '200']]], null, $this->root);
        $es->submit($es->find($eid), $this->root);
        $this->customer = (new CustomerService($db))->create(['name' => 'Kavita Shah', 'customer_type' => 'individual', 'mobile' => '9876543210', 'email' => 'kavita@example.com',
            'shipping' => ['line1' => '7 Lake Road', 'city' => 'Vadodara', 'state_id' => $state('24'), 'pin_code' => '390001']], $this->root);
        $orders = new SalesOrderService($db);
        $this->order = $orders->create(['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => [['product_id' => $this->product, 'quantity' => '2']]], $this->root);
        $this->confirmed = $orders->create(['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'items' => [['product_id' => $this->product, 'quantity' => '3']]], $this->root);
        $orders->confirm($orders->find($this->confirmed), $this->root);
        $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
        $mgr = $this->makeUser('manager@example.com', ['manager'], name: 'Manager');
        $this->makeUser('acct@example.com', ['accountant'], name: 'Accountant');
        unset($mgr);
    }

    /** @return list<string> */
    private function pages(): array
    {
        $pages = ['/sales', '/sales?status=confirmed&from=2020-01-01', '/sales/orders', '/sales/orders?q=Brass', '/sales/orders?q=9876543210&status=draft', '/sales/orders/create',
            '/sales/orders/create?customer=' . $this->customer, '/sales/orders/' . $this->order . '/edit', '/sales/orders/' . $this->confirmed . '/change', '/sales/customers', '/sales/customers/create',
            '/sales/customers/' . $this->customer, '/sales/customers/' . $this->customer . '/edit', '/sales/imports', '/sales/imports?status=resolved', '/sales/settings'];
        foreach (array_keys(\App\Controllers\Sales\SalesOrderController::TABS) as $tab) {
            $pages[] = '/sales/orders/' . $this->order . '?tab=' . $tab;
            $pages[] = '/sales/orders/' . $this->confirmed . '?tab=' . $tab;
        }
        return $pages;
    }

    public function testEveryPageRendersForSuperAdmin(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        foreach ($this->pages() as $url) {
            $r = $b->get($url);
            $this->assertSame(200, $r['status'], $url . ' → ' . mb_substr(strip_tags($r['body']), 0, 400));
            foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace'] as $bad) {
                $this->assertNotContains($bad, $r['body'], "{$url} contains {$bad}");
            }
        }
        $this->assertContains('not revenue', $b->get('/sales')['body']);
        $this->assertContains('Create picking list', $b->get('/sales/orders/' . $this->confirmed . '?tab=fulfillment')['body']);
        $this->assertContains('9876543210', $b->get('/sales/customers/' . $this->customer)['body'], 'super admin sees contact data');
        $csv = $b->get('/sales/orders/export');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('Kavita Shah', $csv['body']);
        $this->assertContains('9876543210', $csv['body']);
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.orders_exported'"));
    }

    public function testCreateOrderOverHttpIgnoresBrowserTotalsAndNeedsCsrf(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $b->get('/sales/orders/create');
        $form = ['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $this->wh, 'order_source' => 'manual', 'order_date' => BusinessDate::today(),
            'items' => [1 => ['item' => $this->product . ':0', 'quantity' => '4']], 'grand_total' => '1.00', 'taxable_total' => '1.00'];
        $this->assertSame(419, $b->post('/sales/orders', $form + ['_csrf' => 'bad'], false)['status']);
        $r = $b->post('/sales/orders', $form);
        $this->assertSame(302, $r['status'], mb_substr(strip_tags($r['body']), 0, 300));
        $o = App::db()->first('SELECT * FROM sales_orders ORDER BY id DESC LIMIT 1');
        $this->assertSame('2100.00', \App\Support\Money::toDb(\App\Support\Money::fromDb($o['grand_total'])), '4 × 500 + 5% GST, never the posted 1.00');
        // marketplace source cannot be chosen manually
        $b->get('/sales/orders/create');
        $r = $b->post('/sales/orders', ['order_source' => 'marketplace'] + $form);
        $this->assertSame(302, $r['status']);
        $this->assertSame(0, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_orders WHERE id > ?', [$o['id']]), 'no marketplace order created by hand');
        // confirm over HTTP reserves stock
        $b->get('/sales/orders/' . $o['id']);
        $this->assertSame(302, $b->post('/sales/orders/' . $o['id'] . '/confirm')['status']);
        $this->assertSame('confirmed', App::db()->scalar('SELECT status FROM sales_orders WHERE id = ?', [$o['id']]));
    }

    public function testPermissionsScopeAndCustomerMasking(): void
    {
        $v = $this->browser();
        $this->signIn($v, 'viewer@example.com');
        foreach (['/sales', '/sales/orders', '/sales/orders/' . $this->order, '/sales/customers', '/sales/imports', '/sales/orders/export'] as $url) {
            $this->assertSame(403, $v->get($url)['status'], $url);
        }
        // The accountant may view and export, but not create or see contact details.
        $a = $this->browser();
        $this->signIn($a, 'acct@example.com');
        $this->assertSame(200, $a->get('/sales/orders')['status']);
        $this->assertSame(403, $a->get('/sales/orders/create')['status']);
        $this->assertSame(403, $a->get('/sales/customers/' . $this->customer . '/edit')['status']);
        $page = $a->get('/sales/orders/' . $this->order . '?tab=customer')['body'];
        $this->assertContains('Kavita Shah', $page, 'customer details permission');
        $this->assertNotContains('9876543210', $page, 'mobile masked without the sensitive-field permission');
        $this->assertNotContains('kavita@example.com', $page);
        $csv = $a->get('/sales/orders/export')['body'];
        $this->assertNotContains('9876543210', $csv);
        $a->get('/sales/orders/' . $this->order);
        $this->assertSame(403, $a->post('/sales/orders/' . $this->order . '/confirm')['status']);
        $this->assertSame(403, $a->post('/sales/orders/' . $this->confirmed . '/cancel', ['reason' => 'x'])['status']);
        // The manager sees only own and assigned orders: orders created by root are not visible.
        $m = $this->browser();
        $this->signIn($m, 'manager@example.com');
        $this->assertSame(404, $m->get('/sales/orders/' . $this->order)['status'], 'outside the record scope');
        $this->assertNotContains('SO-000001', $m->get('/sales/orders')['body']);
        // Deny override wins.
        (new PermissionService(App::db()))->setUserOverrides((int) App::db()->scalar("SELECT id FROM users WHERE email = 'acct@example.com'"),
            [(int) App::db()->scalar("SELECT id FROM permissions WHERE slug = 'sales_orders.export'") => 'deny'], $this->root, null, 'No exports');
        $this->assertSame(403, $a->get('/sales/orders/export')['status']);
    }
}
