<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\InventoryLedger;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\PricingService;
use App\Services\Product\ProductService;
use App\Services\Product\TaxConfigService;
use App\Services\Sales\CustomerService;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Qty;

/**
 * Phase 9B through real HTTP requests: every invoicing, fulfillment and dispatch page renders, the whole flow works
 * from the forms (CSRF enforced), stock is deducted once, permissions, warehouse scope, field masking and PDFs.
 */
final class InvoicingSecurityTest extends HttpTestCase
{
    private array $root;
    private int $wh;
    private int $wh2;
    private int $gst;
    private int $series;
    private int $product;
    private int $customer;
    private int $order;
    private int $order2;
    private int $invoice;
    private int $task;
    private int $package;
    private int $dispatch;
    private int $provider;

    public function setUp(): void
    {
        parent::setUp();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $state = static fn (string $c): int => (int) $db->scalar('SELECT id FROM gst_states WHERE code = ?', [$c]);
        $type = (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'");
        $this->wh = (new WarehouseService($db))->create(['name' => 'Main', 'warehouse_type_id' => $type, 'city' => 'Ahmedabad', 'state_id' => $state('24')], $this->root);
        $this->wh2 = (new WarehouseService($db))->create(['name' => 'Surat', 'warehouse_type_id' => $type, 'city' => 'Surat', 'state_id' => $state('24')], $this->root);
        $first = '24AAACM1234M1Z';
        $this->gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first . GstinValidator::checksum($first), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'Ahmedabad', 'addr_state_id' => $state('24'), 'addr_pin_code' => '380001'], $this->root)[0];
        $this->series = (new InvoiceSeriesService($db))->create(['gst_registration_id' => $this->gst, 'name' => 'GJ', 'prefix' => 'MT/{FY2}/', 'number_padding' => 4, 'is_default' => 1], $this->root);
        $ps = new ProductService($db);
        $this->product = $ps->create(['name' => 'Brass Diya', 'sku' => 'DIYA-1', 'product_type_id' => (int) $db->scalar("SELECT id FROM product_types WHERE code = 'physical'"), 'unit' => 'pcs'], $this->root, true)[0];
        $p = $ps->find($this->product);
        (new PricingService($db))->add($p, ['price_type' => 'standard_selling', 'amount' => '500', 'effective_from' => '2020-01-01'], $this->root);
        (new TaxConfigService($db))->add($p, ['tax_category_id' => (int) $db->scalar("SELECT id FROM product_tax_categories WHERE code = 'goods'"),
            'gst_rate_id' => (int) $db->scalar("SELECT id FROM gst_tax_rates WHERE code = 'GST5'"), 'hsn_code' => '7419', 'effective_from' => '2020-01-01'], $this->root);
        $es = new EntryService($db);
        foreach ([$this->wh, $this->wh2] as $w) {
            $eid = $es->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $w, 'entry_date' => BusinessDate::today(), 'reason' => 'Opening', 'lines' => [['product_id' => $this->product, 'quantity' => '50', 'unit_cost' => '200']]], null, $this->root);
            $es->submit($es->find($eid), $this->root);
        }
        $this->customer = (new CustomerService($db))->create(['name' => 'Kavita Shah', 'customer_type' => 'individual', 'mobile' => '9876543210', 'email' => 'kavita@example.com',
            'shipping' => ['line1' => '7 Lake Road', 'city' => 'Vadodara', 'state_id' => $state('24'), 'pin_code' => '390001']], $this->root);
        $orders = new SalesOrderService($db);
        $mk = function (int $wh, string $qty) use ($orders): int {
            $id = $orders->create(['customer_id' => $this->customer, 'gst_registration_id' => $this->gst, 'warehouse_id' => $wh, 'shipping_charges' => '40', 'items' => [['product_id' => $this->product, 'quantity' => $qty]]], $this->root);
            $orders->confirm($orders->find($id), $this->root);
            return $id;
        };
        $this->order = $mk($this->wh, '4');
        $this->order2 = $mk($this->wh2, '2');
        // A posted invoice, a verified pick, a packed package and a draft dispatch on order 1 for the page tour.
        $inv = new InvoiceService($db);
        $this->invoice = $inv->create($orders->find($this->order), [], $this->root);
        $inv->submit($inv->find($this->invoice), $this->root);
        $inv->post($inv->find($this->invoice), $this->root);
        $ful = new FulfillmentService($db);
        $this->task = $ful->createPicking($orders->find($this->order), $this->wh, null, $this->root);
        $lines = [];
        foreach ($ful->taskItems($this->task) as $it) {
            $lines[$it['id']] = ['picked_quantity' => '4'];
        }
        $ful->recordPick($ful->task($this->task), $lines, $this->root);
        $ful->verify($ful->task($this->task), $this->root);
        $items = [];
        foreach ($ful->packable($this->order, $this->wh) as $r) {
            $items[$r['id']] = ['quantity' => Qty::toInput($r['left'])];
        }
        $this->package = $ful->savePackage($orders->find($this->order), null, ['warehouse_id' => $this->wh, 'package_type' => 'box', 'weight_kg' => '2', 'items' => $items], $this->root);
        $ful->confirmPackage($ful->package($this->package), $this->root);
        $dsp = new DispatchService($db);
        $this->provider = $dsp->saveProvider(null, ['code' => 'BLUEDART', 'name' => 'Blue Dart', 'provider_type' => 'courier', 'tracking_url_template' => 'https://track.example/?awb={awb}', 'status' => 'active'], $this->root);
        $this->dispatch = $dsp->create($orders->find($this->order), ['package_ids' => [$this->package], 'provider_id' => $this->provider, 'awb_number' => 'AWB123456', 'shipping_charges' => '80',
            'dispatch_date' => BusinessDate::today(), 'invoice_id' => $this->invoice], $this->root);
        $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
        $this->makeUser('acct@example.com', ['accountant'], name: 'Accountant');
    }

    private function grant(array $user, array $slugs): void
    {
        foreach ($slugs as $slug) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$slug]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
        FulfillmentService::flushScope();
    }

    private function onHand(int $wh): string
    {
        $item = App::db()->first('SELECT id FROM inventory_stock_items WHERE item_key = ?', [$wh . ':' . $this->product . ':0']);
        return Qty::format((new InventoryLedger(App::db()))->stateQty((int) $item['id'], 'sellable'));
    }

    private function clean(array $r, string $url): void
    {
        $this->assertSame(200, $r['status'], $url . ' → ' . mb_substr(strip_tags($r['body']), 0, 400));
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "{$url} contains {$bad}");
        }
    }

    public function testEveryPageRendersForSuperAdmin(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $pages = ['/sales/invoices', '/sales/invoices/all', '/sales/invoices/all?status=posted&q=MT', '/sales/invoices/create?order=' . $this->order2, '/sales/invoices/' . $this->invoice,
            '/sales/invoices/series', '/sales/invoices/series?edit=' . $this->series, '/sales/invoices/templates', '/sales/invoices/templates?new=1',
            '/sales/fulfillment', '/sales/picking', '/sales/picking?status=verified', '/sales/picking/' . $this->task, '/sales/picking/' . $this->task . '/print', '/sales/packing', '/sales/packing?status=packed',
            '/sales/packages/' . $this->package, '/sales/fulfillment/reports', '/sales/fulfillment/reports?from=2020-01-01',
            '/sales/dispatch', '/sales/dispatches', '/sales/dispatches?view=tracking', '/sales/dispatches?view=delivery', '/sales/dispatches?status=draft&q=AWB', '/sales/dispatches/create?order=' . $this->order,
            '/sales/dispatches/' . $this->dispatch, '/sales/dispatches/' . $this->dispatch . '/labels', '/sales/shipping-providers', '/sales/shipping-providers?new=1', '/sales/shipping-providers?edit=' . $this->provider,
            '/sales/settings', '/sales'];
        foreach (array_keys(\App\Controllers\Sales\SalesOrderController::TABS) as $tab) {
            $pages[] = '/sales/orders/' . $this->order . '?tab=' . $tab;
            $pages[] = '/sales/orders/' . $this->order2 . '?tab=' . $tab;
        }
        foreach ($pages as $url) {
            $this->clean($b->get($url), $url);
        }
        $this->assertContains('MT/', $b->get('/sales/invoices/' . $this->invoice)['body']);
        $this->assertContains('Create picking list', $b->get('/sales/orders/' . $this->order2 . '?tab=picking')['body']);
        $this->assertContains('no live courier', strtolower($b->get('/sales/shipping-providers')['body']));
        $this->assertContains('Allow partial invoicing', $b->get('/sales/settings')['body']);
        $pdf = $b->get('/sales/invoices/' . $this->invoice . '/pdf');
        $this->assertSame(200, $pdf['status']);
        $this->assertSame('%PDF', substr($pdf['body'], 0, 4));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM sales_invoice_history WHERE invoice_id = ? AND event = 'pdf_downloaded'", [$this->invoice]));
        $csv = $b->get('/sales/invoices/export');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('MT/', $csv['body']);
        $this->clean($b->get('/sales/fulfillment/reports?export=csv'), 'report csv');
        $this->assertContains('AWB123456', $b->get('/sales/dispatches?export=csv')['body']);
    }

    public function testWholeFlowOverHttpDeductsStockOnceAndNeedsCsrf(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $db = App::db();
        // invoice
        $b->get('/sales/invoices/create?order=' . $this->order2);
        $this->assertSame(419, $b->post('/sales/invoices', ['order_id' => $this->order2, '_csrf' => 'bad'], false)['status']);
        $r = $b->post('/sales/invoices', ['order_id' => $this->order2, 'invoice_date' => BusinessDate::today(), 'series_id' => $this->series, 'grand_total' => '1.00']);
        $this->assertSame(302, $r['status'], mb_substr(strip_tags($r['body']), 0, 300));
        $inv = $db->first('SELECT * FROM sales_invoices WHERE order_id = ?', [$this->order2]);
        $this->assertSame('1090.00', number_format((float) $inv['grand_total'], 2, '.', ''), '2 × 500 + 5% GST + 40 shipping — never the posted 1.00');
        $b->get('/sales/invoices/' . $inv['id']);
        $this->assertSame(302, $b->post('/sales/invoices/' . $inv['id'] . '/submit')['status']);
        $this->assertSame(302, $b->post('/sales/invoices/' . $inv['id'] . '/post')['status']);
        $this->assertSame('MT/' . substr(str_replace('-', '', InvoiceSeriesService::financialYear(BusinessDate::today())), 2) . '/0002', $db->scalar('SELECT invoice_number FROM sales_invoices WHERE id = ?', [$inv['id']]));
        // a second invoice for the same quantity is refused
        $b->get('/sales/invoices/create?order=' . $this->order2);
        $b->post('/sales/invoices', ['order_id' => $this->order2, 'invoice_date' => BusinessDate::today()]);
        $this->assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM sales_invoices WHERE order_id = ? AND status <> 'cancelled'", [$this->order2]));
        // picking
        $b->get('/sales/orders/' . $this->order2 . '?tab=picking');
        $this->assertSame(302, $b->post('/sales/orders/' . $this->order2 . '/picking', ['warehouse_id' => $this->wh2])['status']);
        $task = $db->first('SELECT * FROM sales_picking_tasks WHERE order_id = ?', [$this->order2]);
        $item = $db->first('SELECT * FROM sales_picking_items WHERE task_id = ?', [$task['id']]);
        $b->get('/sales/picking/' . $task['id']);
        $r = $b->post('/sales/picking/' . $task['id'] . '/pick', ['lines' => [$item['id'] => ['picked_quantity' => '2', 'verify_sku' => 'WRONG-SKU']]]);
        $this->assertSame('0.0000', number_format((float) $db->scalar('SELECT picked_quantity FROM sales_picking_items WHERE id = ?', [$item['id']]), 4, '.', ''), 'wrong SKU refused');
        $b->post('/sales/picking/' . $task['id'] . '/pick', ['lines' => [$item['id'] => ['picked_quantity' => '2', 'verify_sku' => 'DIYA-1']]]);
        $this->assertSame('picked', $db->scalar('SELECT status FROM sales_picking_tasks WHERE id = ?', [$task['id']]));
        $b->post('/sales/picking/' . $task['id'] . '/verify');
        $this->assertSame('verified', $db->scalar('SELECT status FROM sales_picking_tasks WHERE id = ?', [$task['id']]));
        // packing
        $b->get('/sales/orders/' . $this->order2 . '/packages/create?warehouse=' . $this->wh2);
        $r = $b->post('/sales/orders/' . $this->order2 . '/packages', ['warehouse_id' => $this->wh2, 'package_type' => 'box', 'weight_kg' => '1.5', 'items' => [$item['id'] => ['quantity' => '2']]]);
        $this->assertSame(302, $r['status']);
        $pkg = $db->first('SELECT * FROM sales_packing_records WHERE order_id = ?', [$this->order2]);
        $b->get('/sales/packages/' . $pkg['id']);
        $b->post('/sales/packages/' . $pkg['id'] . '/confirm');
        $this->assertSame('packed', $db->scalar('SELECT status FROM sales_packing_records WHERE id = ?', [$pkg['id']]));
        // dispatch: draft, then confirm (deducts once), duplicate confirm refused
        $this->assertSame('50', $this->onHand($this->wh2));
        $b->get('/sales/dispatches/create?order=' . $this->order2);
        $r = $b->post('/sales/dispatches', ['order_id' => $this->order2, 'package_ids' => [$pkg['id']], 'provider_id' => $this->provider, 'awb_number' => 'AWB-777', 'shipping_mode' => 'surface',
            'dispatch_date' => BusinessDate::today(), 'invoice_id' => $inv['id']]);
        $this->assertSame(302, $r['status'], mb_substr(strip_tags($r['body']), 0, 300));
        $d = $db->first('SELECT * FROM sales_dispatches WHERE order_id = ?', [$this->order2]);
        $b->get('/sales/dispatches/' . $d['id']);
        $this->assertSame(302, $b->post('/sales/dispatches/' . $d['id'] . '/confirm')['status']);
        $this->assertSame('dispatched', $db->scalar('SELECT status FROM sales_dispatches WHERE id = ?', [$d['id']]));
        $this->assertSame('48', $this->onHand($this->wh2));
        $b->post('/sales/dispatches/' . $d['id'] . '/confirm');
        $this->assertSame('48', $this->onHand($this->wh2), 'a second confirm does not deduct again');
        $this->assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM inventory_entries WHERE source_document_type = 'sales_dispatch' AND source_document_id = ?", [$d['id']]));
        $this->assertSame('fulfilled', $db->scalar('SELECT status FROM sales_orders WHERE id = ?', [$this->order2]));
        // tracking and delivery with proof of delivery
        $b->post('/sales/dispatches/' . $d['id'] . '/tracking', ['tracking_status' => 'in_transit', 'location' => 'Surat hub']);
        $b->post('/sales/dispatches/' . $d['id'] . '/tracking', ['tracking_status' => 'delivered']);
        $this->assertSame('in_transit', $db->scalar('SELECT tracking_status FROM sales_shipments WHERE dispatch_id = ?', [$d['id']]), 'delivery is not a free tracking status');
        $pod = sys_get_temp_dir() . '/pod-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents($pod, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
        $b->get('/sales/dispatches/' . $d['id']);
        $r = $b->upload('/sales/dispatches/' . $d['id'] . '/deliver', ['delivered_date' => BusinessDate::today(), 'receiver_name' => 'Kavita Shah', 'document_type' => 'proof_of_delivery'], ['file' => [$pod, 'pod.png', 'image/png']]);
        @unlink($pod);
        $this->assertSame(302, $r['status']);
        $this->assertSame('delivered', $db->scalar('SELECT status FROM sales_dispatches WHERE id = ?', [$d['id']]));
        $doc = $db->first("SELECT * FROM sales_fulfillment_documents WHERE owner_type = 'dispatch' AND owner_id = ?", [$d['id']]);
        $this->assertSame('proof_of_delivery', $doc['document_type']);
        $this->assertSame(200, $b->get('/sales/dispatch-documents/' . $doc['id'])['status']);
        $this->assertContains('Delivered', $b->get('/sales/orders/' . $this->order2 . '?tab=tracking')['body']);
    }

    public function testPermissionsWarehouseScopeAndMasking(): void
    {
        $v = $this->browser();
        $this->signIn($v, 'viewer@example.com');
        foreach (['/sales/invoices', '/sales/invoices/' . $this->invoice, '/sales/invoices/' . $this->invoice . '/pdf', '/sales/fulfillment', '/sales/picking/' . $this->task, '/sales/dispatch',
            '/sales/dispatches/' . $this->dispatch, '/sales/shipping-providers'] as $url) {
            $this->assertSame(403, $v->get($url)['status'], $url);
        }
        // accountant: read invoices and dispatches, no changes, no warehouse work, no numbering
        $a = $this->browser();
        $this->signIn($a, 'acct@example.com');
        $this->assertSame(200, $a->get('/sales/invoices/' . $this->invoice)['status']);
        $this->assertSame(200, $a->get('/sales/dispatches/' . $this->dispatch)['status']);
        foreach (['/sales/invoices/create?order=' . $this->order2, '/sales/invoices/series', '/sales/invoices/templates', '/sales/fulfillment', '/sales/picking/' . $this->task, '/sales/dispatches/create?order=' . $this->order] as $url) {
            $this->assertSame(403, $a->get($url)['status'], $url);
        }
        $a->get('/sales/dispatches/' . $this->dispatch);
        $this->assertSame(403, $a->post('/sales/dispatches/' . $this->dispatch . '/confirm')['status']);
        $this->assertSame(403, $a->post('/sales/invoices/' . $this->invoice . '/cancel', ['reason' => 'x'])['status']);
        $this->assertSame('draft', App::db()->scalar('SELECT status FROM sales_dispatches WHERE id = ?', [$this->dispatch]));
        // warehouse operator for Surat only: sees Surat work, gets 404 for Main
        $op = $this->makeUser('picker@example.com', [], name: 'Picker');
        $this->grant($op, ['sales_fulfillment.view', 'sales_fulfillment.view_assigned', 'sales_fulfillment.confirm_picking', 'sales_fulfillment.create_picking',
            'sales_dispatch.view', 'sales_dispatch.view_assigned']);
        App::db()->insert('user_resource_assignments', ['user_id' => $op['id'], 'resource_type' => 'warehouse', 'resource_id' => $this->wh2, 'created_at' => now()]);
        App::flushAuthorization();
        $o = $this->browser();
        $this->signIn($o, 'picker@example.com');
        $this->assertSame(200, $o->get('/sales/fulfillment')['status']);
        $this->assertSame(404, $o->get('/sales/picking/' . $this->task)['status']);
        $this->assertSame(404, $o->get('/sales/packages/' . $this->package)['status']);
        $this->assertSame(404, $o->get('/sales/dispatches/' . $this->dispatch)['status']);
        $this->assertNotContains('AWB123456', $o->get('/sales/dispatches')['body']);
        $this->assertSame(403, $o->get('/sales/invoices')['status']);
        // shipping charge field hidden for one user
        $acct = App::db()->first("SELECT id FROM users WHERE email = 'acct@example.com'");
        $field = (int) App::db()->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_dispatch' AND f.field_key = 'shipping_charges'");
        App::db()->insert('user_field_overrides', ['user_id' => $acct['id'], 'field_id' => $field, 'access' => 'hidden', 'created_at' => now(), 'updated_at' => now()]);
        $ifield = (int) App::db()->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_invoices' AND f.field_key = 'invoice_amount'");
        App::db()->insert('user_field_overrides', ['user_id' => $acct['id'], 'field_id' => $ifield, 'access' => 'masked', 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        $page = $a->get('/sales/dispatches/' . $this->dispatch)['body'];
        $this->assertNotContains('Shipping charges', $page);
        $this->assertNotContains('80.00', $page);
        $inv = $a->get('/sales/invoices/' . $this->invoice)['body'];
        $this->assertContains('••••', $inv);
        $this->assertNotContains('2,140', $inv);
        $this->assertNotContains('2140', $a->get('/sales/invoices/export')['body']);
    }
}
