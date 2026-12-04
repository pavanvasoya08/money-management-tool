<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Support\Qty;
use Tests\Support\ReturnsFixture;

/**
 * Phase 10A through real HTTP requests: every returns screen renders; a return goes from the request form through
 * approval, pickup, receiving (with a document), inspection and restocking to completion using the forms; exports
 * are permission-controlled, masked and formula-safe; CSRF, record scope and permissions are enforced.
 */
final class SalesReturnHttpTest extends HttpTestCase
{
    use ReturnsFixture;

    public function setUp(): void
    {
        parent::setUp();
        $this->buildReturnsFixture();
    }

    private function grant(array $user, array $actions): void
    {
        foreach ($actions as $a) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$a]),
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

    /** @param array<string, mixed> $data @return array<string, string> */
    private static function flat(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            $key = $prefix === '' ? (string) $k : $prefix . '[' . $k . ']';
            if (is_array($v)) {
                $out += self::flat($v, $key);
            } else {
                $out[$key] = (string) $v;
            }
        }
        return $out;
    }

    public function testFullReturnThroughTheForms(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        foreach (['/sales/returns/dashboard', '/sales/returns', '/sales/returns/create', '/sales/returns/create?q=AMZ', '/sales/returns/create?order_id=' . $this->order, '/sales/returns/receiving',
            '/sales/returns/inspection', '/sales/returns/reports', '/sales/returns/reasons', '/sales/returns/reasons?edit=1', '/sales/orders/' . $this->order . '?tab=returns'] as $url) {
            $this->clean($b->get($url), $url);
        }
        $this->assertSame(419, $b->post('/sales/returns', ['order_id' => $this->order], false)['status']);
        $this->clean($b->get('/sales/returns/create?order_id=' . $this->order), 'form');
        $lamp = $this->orderItem($this->order, $this->p1);
        $gift = $this->orderItem($this->order, $this->p2);
        $tooMany = $b->post('/sales/returns', ['order_id' => $this->order, 'reason_id' => $this->reasonId('DEFECTIVE'), 'request_date' => '2026-11-20', 'pickup_method' => 'courier_pickup',
            'items' => [$lamp => ['quantity' => '9']], 'action' => 'submit', 'idempotency_key' => 'k-1']);
        $this->assertSame(302, $tooMany['status']);
        $this->assertSame(0, (int) App::db()->scalar('SELECT COUNT(*) FROM sales_returns'), 'nine lamps cannot be returned');
        $this->assertContains('at most 3 can be returned', $b->get('/sales/returns/create?order_id=' . $this->order)['body']);
        $r = $b->post('/sales/returns', ['order_id' => $this->order, 'reason_id' => $this->reasonId('DEFECTIVE'), 'request_date' => '2026-11-20', 'pickup_method' => 'courier_pickup',
            'items' => [$lamp => ['quantity' => '2'], $gift => ['quantity' => '1']], 'customer_comments' => 'Lamp flickers', 'action' => 'submit', 'idempotency_key' => 'k-2']);
        $this->assertSame(302, $r['status']);
        $id = (int) App::db()->scalar('SELECT id FROM sales_returns');
        $this->assertSame('requested', App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]));
        // An approver who did not request it approves; then pickup, transit, receipt with a file.
        $appr = $this->makeUser('approver@example.com', [], name: 'Approver');
        $this->grant($appr, ['sales_returns.view', 'sales_returns.view_all', 'sales_returns.approve', 'sales_returns.reject']);
        $a = $this->browser();
        $this->signIn($a, 'approver@example.com');
        $this->clean($a->get('/sales/returns/' . $id), 'approver view');
        $this->assertSame(302, $a->post('/sales/returns/' . $id . '/approve', ['comment' => 'OK'])['status']);
        $this->assertSame('approved', App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]));
        $this->clean($b->get('/sales/returns/' . $id), 'show');
        $b->post('/sales/returns/' . $id . '/pickup', ['pickup_method' => 'courier_pickup', 'carrier_name' => 'Delhivery', 'tracking_number' => 'RV-77', 'pickup_date' => '2026-11-21']);
        $b->post('/sales/returns/' . $id . '/pickup/transit', ['picked_up_date' => '2026-11-21']);
        $this->assertSame('in_transit', App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]));
        $this->clean($b->get('/sales/returns/' . $id . '/receive'), 'receive form');
        $items = App::db()->select('SELECT id, product_id FROM sales_return_items WHERE return_id = ?', [$id]);
        $in = [];
        foreach ($items as $it) {
            $in[$it['id']] = ['quantity' => (int) $it['product_id'] === $this->p1 ? '2' : '1'];
        }
        $pdf = tempnam(sys_get_temp_dir(), 'rcpt');
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
        $rv = $b->upload('/sales/returns/' . $id . '/receive', self::flat(['warehouse_id' => $this->wh, 'received_date' => '2026-11-24', 'package_condition' => 'intact', 'document_type' => 'return_receipt', 'items' => $in]),
            ['file' => [$pdf, 'receipt.pdf', 'application/pdf']]);
        $this->assertSame(302, $rv['status']);
        $this->assertSame(['received', '1'], [App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]), (string) App::db()->scalar('SELECT COUNT(*) FROM sales_return_documents')]);
        $doc = (int) App::db()->scalar('SELECT id FROM sales_return_documents');
        $dl = $b->get('/sales/return-documents/' . $doc);
        $this->assertSame([200, '%PDF'], [$dl['status'], substr($dl['body'], 0, 4)]);
        // Inspect: draft first, then complete.
        $rc = (int) App::db()->scalar('SELECT id FROM sales_return_receipts');
        $this->clean($b->get('/sales/returns/' . $id . '/receipts/' . $rc . '/inspect'), 'inspect form');
        $rx = [];
        foreach (App::db()->select('SELECT x.id, ri.product_id FROM sales_return_receipt_items x JOIN sales_return_items ri ON ri.id = x.return_item_id WHERE x.receipt_id = ?', [$rc]) as $x) {
            $rx[(int) $x['product_id']] = (int) $x['id'];
        }
        $form = ['inspection_date' => '2026-11-25', 'quarantine_location_id' => $this->loc['QUAR'], 'damaged_location_id' => $this->loc['DMG'], 'defective_location_id' => $this->loc['DEF'],
            'items' => [$rx[$this->p1] => ['sellable' => ['quantity' => '1'], 'defective' => ['quantity' => '1', 'notes' => 'Flickers']], $rx[$this->p2] => ['sellable' => ['quantity' => '1']]]];
        $this->assertSame(302, $b->post('/sales/returns/' . $id . '/receipts/' . $rc . '/inspect', $form + ['action' => 'save'])['status']);
        $this->assertSame(['under_inspection', '0'], [App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]), $this->stock($this->p1, 'quarantine')]);
        $this->clean($b->get('/sales/returns/' . $id . '/receipts/' . $rc . '/inspect'), 'inspect draft');
        $this->assertSame(302, $b->post('/sales/returns/' . $id . '/receipts/' . $rc . '/inspect', $form + ['action' => 'complete'])['status']);
        $this->assertSame(['accepted', '1', '1', '47', '46'], [App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]), $this->stock($this->p1, 'quarantine'),
            $this->stock($this->p1, 'damaged', $this->loc['DEF']), $this->stock($this->p1, 'sellable'), $this->stock($this->p2, 'sellable')]);
        $show = $b->get('/sales/returns/' . $id);
        $this->clean($show, 'show after inspection');
        $this->assertContains('Quarantine — restock pending', $show['body']);
        $ins = (int) App::db()->scalar('SELECT id FROM sales_return_inspections');
        $this->assertSame(302, $b->post('/sales/returns/' . $id . '/inspections/' . $ins . '/restock')['status']);
        $this->assertSame(['48', '47', '0'], [$this->stock($this->p1, 'sellable'), $this->stock($this->p2, 'sellable'), $this->stock($this->p1, 'quarantine')]);
        $this->assertSame(302, $b->post('/sales/returns/' . $id . '/complete', ['note' => 'Done'])['status']);
        $done = $b->get('/sales/returns/' . $id);
        $this->clean($done, 'completed');
        $this->assertContains('cannot be changed', $done['body']);
        $this->assertSame(302, $b->post('/sales/returns/' . $id . '/cancel', ['reason' => 'late'])['status']);
        $this->assertSame('completed', App::db()->scalar('SELECT status FROM sales_returns WHERE id = ?', [$id]), 'a completed return is not changed');
        foreach (array_keys(\App\Services\Sales\Returns\SalesReturnReportService::REPORTS) as $k) {
            $this->clean($b->get('/sales/returns/reports/' . $k . '?from=2026-11-01&to=2026-11-30'), $k);
        }
        $dash = $b->get('/sales/returns/dashboard?from=2026-11-01&to=2026-11-30');
        $this->clean($dash, 'dashboard');
        $this->assertContains('Lamp', $dash['body']);
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.return_completed'"));
    }

    public function testExportsPermissionsMaskingAndScope(): void
    {
        $svc = new \App\Services\Sales\Returns\SalesReturnService(App::db());
        App::db()->update('sales_customers', ['name' => '=HYPERLINK("http://evil")'], ['id' => $this->customer]);
        $id = $svc->create((new \App\Services\Sales\SalesOrderService(App::db()))->find($this->order), ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'courier_pickup',
            'items' => [$this->orderItem($this->order, $this->p1) => ['quantity' => '1']], 'submit' => '1'], $this->root);
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $csv = $b->get('/sales/returns/reports/register/export?format=csv&from=2026-11-01&to=2026-11-30');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('text/csv', strtolower($csv['headers']));
        $this->assertContains("'=HYPERLINK", $csv['body']);
        $this->assertNotContains('9825012345', $csv['body']);
        $x = $b->get('/sales/returns/reports/product/export?format=xlsx&from=2026-11-01&to=2026-11-30');
        $this->assertSame([200, 'PK'], [$x['status'], substr($x['body'], 0, 2)]);
        $this->assertSame(400, $b->get('/sales/returns/reports/register/export?format=pdf')['status']);
        $this->assertSame(2, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.return_report_exported'"));
        // A reports user without values, without Excel, with masked customer names.
        $u = $this->makeUser('analyst@example.com', [], name: 'Analyst');
        $this->grant($u, ['sales_returns.view', 'sales_returns.view_all', 'sales_returns.view_reports', 'sales_returns.export_csv', 'sales_returns.view_dashboard']);
        $field = (int) App::db()->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_returns' AND f.field_key = 'customer_name'");
        App::db()->insert('user_field_overrides', ['user_id' => $u['id'], 'field_id' => $field, 'access' => 'masked', 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        App::db()->update('sales_customers', ['name' => 'Asha Patel'], ['id' => $this->customer]);
        $c = $this->browser();
        $this->signIn($c, 'analyst@example.com');
        $rep = $c->get('/sales/returns/reports/register?from=2026-11-01&to=2026-11-30');
        $this->clean($rep, 'register');
        $this->assertNotContains('Asha Patel', $rep['body']);
        $this->assertNotContains('Est. value', $rep['body'], 'no values without view_values');
        $this->assertNotContains('Asha Patel', $c->get('/sales/returns/reports/register/export?format=csv&from=2026-11-01&to=2026-11-30')['body']);
        $this->assertSame(403, $c->get('/sales/returns/reports/register/export?format=xlsx')['status']);
        $this->clean($c->get('/sales/returns/dashboard'), 'dashboard without values');
        foreach (['/sales/returns/create', '/sales/returns/' . $id . '/receive'] as $url) {
            $this->assertSame(403, $c->get($url)['status'], $url);
        }
        $this->assertSame(403, $c->post('/sales/returns/' . $id . '/approve', [])['status']);
        $this->assertSame(403, $c->post('/sales/returns/reasons', ['code' => 'X1', 'name' => 'X'])['status']);
        // Record scope: a seller-account operator of another account sees nothing and gets 404 on the return.
        $op = $this->makeUser('op@example.com', [], name: 'Operator');
        $this->grant($op, ['sales_returns.view', 'sales_returns.view_assigned']);
        $o = $this->browser();
        $this->signIn($o, 'op@example.com');
        $this->assertNotContains('RET-000001', $o->get('/sales/returns')['body']);
        $this->assertSame(404, $o->get('/sales/returns/' . $id)['status']);
        $v = $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
        $w = $this->browser();
        $this->signIn($w, 'viewer@example.com');
        $this->assertSame(403, $w->get('/sales/returns')['status']);
        $this->assertSame((string) Qty::format(Qty::fromDb(App::db()->scalar('SELECT quantity FROM sales_return_items WHERE return_id = ?', [$id]))), '1');
    }
}
