<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Sales\Refunds\RefundReportService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use Tests\Support\ReturnsFixture;

/**
 * Phase 10B through real HTTP requests: every refund and note screen renders; a refund goes from the request form
 * through approval, payment recording and confirmation; a credit note is numbered, posted and downloaded; exports and
 * screens are permission-controlled and masked; CSRF and record scope are enforced.
 */
final class SalesRefundHttpTest extends HttpTestCase
{
    use ReturnsFixture;

    private int $return;

    public function setUp(): void
    {
        parent::setUp();
        $this->buildReturnsFixture();
        // An inspected return: 2 lamps accepted.
        $rs = new SalesReturnService(App::db());
        $id = $rs->create((new SalesOrderService(App::db()))->find($this->order), ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'customer_drop_off',
            'items' => [$this->orderItem($this->order, $this->p1) => ['quantity' => '2']], 'submit' => '1'], $this->root);
        $rs->approve($rs->find($id), $this->root);
        $rid = $rs->receive($rs->find($id), ['warehouse_id' => $this->wh, 'received_date' => '2026-11-25', 'items' => [(int) $rs->items($id)[0]['id'] => ['quantity' => '2']]], $this->root);
        $rs->saveInspection($rs->find($id), $rs->receipt($rid), ['inspection_date' => '2026-11-26', 'quarantine_location_id' => $this->loc['QUAR'],
            'items' => [(int) $rs->receiptItems($rid)[0]['id'] => ['sellable' => ['quantity' => '2']]]], $this->root, true);
        $this->return = $id;
    }

    private function grant(array $user, array $slugs): void
    {
        foreach ($slugs as $s) {
            App::db()->insert('user_permission_overrides', ['user_id' => $user['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$s]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    private function clean(array $r, string $url): void
    {
        $this->assertSame(200, $r['status'], $url . ' → ' . mb_substr(strip_tags($r['body']), 0, 600));
        foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace'] as $bad) {
            $this->assertNotContains($bad, $r['body'], "{$url} contains {$bad}");
        }
    }

    public function testRefundAndCreditNoteThroughTheForms(): void
    {
        $db = App::db();
        $inv = (int) $db->scalar("SELECT id FROM sales_invoices WHERE order_id = ? AND status = 'posted'", [$this->order]);
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $urls = ['/sales/refunds/dashboard', '/sales/refunds', '/sales/refunds/payments', '/sales/refunds/payments?status=failed', '/sales/refunds/create', '/sales/refunds/create?q=AMZ',
            '/sales/refunds/create?order_id=' . $this->order, '/sales/refunds/create?order_id=' . $this->order . '&type=adjustment', '/sales/refunds/create?order_id=' . $this->order . '&type=cancellation',
            '/sales/refunds/reports', '/sales/refunds/methods', '/sales/refunds/methods?edit=2', '/sales/notes', '/sales/notes/create?type=credit', '/sales/notes/create?type=debit',
            '/sales/notes/create?type=credit&invoice_id=' . $inv, '/sales/notes/create?type=credit&invoice_id=' . $inv . '&return_id=' . $this->return, '/sales/notes/create?type=debit&invoice_id=' . $inv,
            '/sales/notes/series', '/sales/orders/' . $this->order . '?tab=refunds', '/sales/invoices/' . $inv, '/sales/returns/' . $this->return];
        foreach (array_keys(RefundReportService::REPORTS) as $k) {
            $urls[] = '/sales/refunds/reports/' . $k;
        }
        foreach ($urls as $url) {
            $this->clean($b->get($url), $url);
        }
        $this->assertSame(419, $b->post('/sales/refunds', ['order_id' => $this->order], false)['status']);
        $ri = (int) $db->scalar('SELECT id FROM sales_return_items WHERE return_id = ?', [$this->return]);
        $neft = (int) $db->scalar("SELECT id FROM sales_refund_methods WHERE code = 'NEFT'");
        $this->clean($b->get('/sales/refunds/create?order_id=' . $this->order . '&return_id=' . $this->return), 'form');
        $base = ['order_id' => $this->order, 'refund_type' => 'return', 'return_id' => $this->return, 'invoice_id' => $inv, 'reason' => 'Accepted lamps', 'request_date' => '2026-11-27',
            'requested_method_id' => $neft, 'action' => 'submit'];
        $tooMany = $b->post('/sales/refunds', $base + ['items' => [$ri => ['quantity' => '3']], 'total_amount' => '1', 'idempotency_key' => 'rk-1']);
        $this->assertSame(302, $tooMany['status']);
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM sales_refunds'));
        $this->assertContains('at most 2 can be refunded', $b->get('/sales/refunds/create?order_id=' . $this->order . '&return_id=' . $this->return)['body']);
        $r = $b->post('/sales/refunds', $base + ['items' => [$ri => ['quantity' => '2']], 'total_amount' => '99999', 'idempotency_key' => 'rk-2']);
        $this->assertSame(302, $r['status']);
        $refund = $db->first('SELECT * FROM sales_refunds');
        $this->assertSame(['requested', '2360.00'], [$refund['status'], number_format((float) $refund['total_amount'], 2, '.', '')], 'the browser total is ignored');
        // Approve as another user, then record a marketplace payment and confirm it as a third.
        $approver = $this->makeUser('approver@example.com', [], name: 'Approver');
        $this->grant($approver, ['sales_refunds.view', 'sales_refunds.view_all', 'sales_refunds.approve', 'sales_refunds.reject']);
        $b2 = $this->browser();
        $this->signIn($b2, 'approver@example.com');
        $this->clean($b2->get('/sales/refunds/' . $refund['id']), 'approver show');
        $this->assertSame(302, $b2->post('/sales/refunds/' . $refund['id'] . '/approve', ['comment' => 'Checked'])['status']);
        $this->assertSame('approved', $db->scalar('SELECT status FROM sales_refunds'));
        $this->assertSame(403, $b2->post('/sales/refunds/' . $refund['id'] . '/payments', ['amount' => '1'])['status'], 'approver cannot record payments');
        $mkt = (int) $db->scalar("SELECT id FROM sales_refund_methods WHERE code = 'MARKETPLACE'");
        $this->clean($b->get('/sales/refunds/' . $refund['id']), 'show approved');
        $pay = $b->upload('/sales/refunds/' . $refund['id'] . '/payments', ['method_id' => (string) $mkt, 'amount' => '2360', 'transaction_date' => '2026-11-28', 'external_transaction_id' => 'AMZ-R-77',
            'payment_provider' => 'Amazon'], ['proof' => [__FILE__, 'proof.pdf', 'application/pdf']]);
        $this->assertSame(302, $pay['status']);
        $t = $db->first('SELECT * FROM sales_refund_transactions');
        $this->assertSame(['recorded', null], [$t['status'], $t['bank_transaction_id']]);
        $show = $b->get('/sales/refunds/' . $refund['id']);
        $this->clean($show, 'show processing');
        $this->assertContains('Awaiting confirmation', $show['body']);
        $checker = $this->makeUser('checker@example.com', [], name: 'Checker');
        $this->grant($checker, ['sales_refunds.view', 'sales_refunds.view_all', 'sales_refunds.confirm_payment']);
        $b3 = $this->browser();
        $this->signIn($b3, 'checker@example.com');
        $b3->get('/sales/refunds/' . $refund['id']);
        $this->assertSame(302, $b3->post('/sales/refund-payments/' . $t['id'] . '/confirm', ['confirmation_note' => 'Amazon settlement report line 14'])['status']);
        $this->assertSame(['refunded', 'confirmed'], [$db->scalar('SELECT status FROM sales_refunds'), $db->scalar('SELECT status FROM sales_refund_transactions')]);
        $this->clean($b->get('/sales/refunds/' . $refund['id']), 'show refunded');
        $this->clean($b->get('/sales/refunds/dashboard'), 'dashboard after');

        // Credit note: series, draft, submit (auto-approved), post, PDF.
        $this->assertSame(302, $b->post('/sales/notes/series', ['gst_registration_id' => (string) $this->gst, 'note_type' => 'credit', 'name' => 'GJ credit notes', 'prefix' => 'CN/{FY2}/', 'number_padding' => '4', 'is_default' => '1'])['status']);
        $ii = (int) $db->scalar('SELECT id FROM sales_invoice_items WHERE invoice_id = ? AND product_id = ?', [$inv, $this->p1]);
        $this->assertSame(302, $b->post('/sales/notes', ['invoice_id' => (string) $inv, 'note_type' => 'credit', 'return_id' => (string) $this->return, 'note_date' => '2026-11-27', 'reason_type' => 'sales_return',
            'reason' => 'Lamps returned and accepted', 'items' => [$ii => ['quantity' => '2']], 'action' => 'submit', 'idempotency_key' => 'nk-1'])['status']);
        $note = $db->first('SELECT * FROM sales_adjustment_notes');
        $this->assertSame('approved', $note['status']);
        $this->clean($b->get('/sales/notes/' . $note['id']), 'note approved');
        $this->assertSame(302, $b->post('/sales/notes/' . $note['id'] . '/post', [])['status']);
        $this->assertSame('CN/2627/0001', $db->scalar('SELECT note_number FROM sales_adjustment_notes'));
        $posted = $b->get('/sales/notes/' . $note['id']);
        $this->clean($posted, 'note posted');
        // Whole-rupee DECIMALs come back from SQLite as integers: they must still show as rupees, not paise.
        $this->assertContains('₹2,000.00', $posted['body'], 'taxable value of 2 lamps');
        $this->assertNotContains('₹20.00', $posted['body']);
        $this->assertContains('₹2,360.00', $b->get('/sales/refunds')['body']);
        $this->assertContains('₹2,360.00', $b->get('/sales/returns')['body'], 'return values (10A) too');
        $pdf = $b->get('/sales/notes/' . $note['id'] . '/pdf');
        $this->assertSame(200, $pdf['status']);
        $this->assertContains('application/pdf', strtolower($pdf['headers']));
        $this->assertSame('%PDF', substr($pdf['body'], 0, 4));
        foreach (['credit_notes', 'tax', 'register', 'failed', 'bank'] as $k) {
            $this->clean($b->get('/sales/refunds/reports/' . $k), 'report ' . $k);
        }
        $csv = $b->get('/sales/refunds/reports/credit_notes/export?format=csv');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('CN/2627/0001', $csv['body']);
    }

    public function testPermissionsScopeMaskingAndExports(): void
    {
        $db = App::db();
        $clerk = $this->makeUser('clerk@example.com', [], name: 'Clerk');
        $this->grant($clerk, ['sales_refunds.view', 'sales_refunds.view_own', 'sales_refunds.create', 'sales_refunds.view_reports', 'sales_orders.view', 'sales_orders.view_all', 'sales_returns.view', 'sales_returns.view_all']);
        $b = $this->browser();
        $this->signIn($b, 'clerk@example.com');
        $this->assertSame(403, $b->get('/sales/refunds/dashboard')['status']);
        $this->assertSame(403, $b->get('/sales/notes')['status'], 'notes need their own permission');
        $this->assertSame(403, $b->get('/sales/refunds/reports/register/export?format=csv')['status'], 'no export permission');
        // A refund created by root is out of the clerk's view_own scope.
        $ri = (int) $db->scalar('SELECT id FROM sales_return_items WHERE return_id = ?', [$this->return]);
        $id = (new \App\Services\Sales\Refunds\SalesRefundService($db))->create((new SalesOrderService($db))->find($this->order), ['refund_type' => 'return', 'return_id' => $this->return,
            'reason' => 'Accepted', 'request_date' => '2026-11-27', 'requested_method_id' => (int) $db->scalar("SELECT id FROM sales_refund_methods WHERE code = 'UPI'"), 'items' => [$ri => ['quantity' => '1']]], $this->root);
        $this->assertSame(404, $b->get('/sales/refunds/' . $id)['status']);
        $list = $b->get('/sales/refunds');
        $this->clean($list, 'clerk list');
        $this->assertNotContains('RFD-000001', $list['body']);
        $this->assertSame(403, $b->post('/sales/refunds/' . $id . '/approve', [])['status']);
        // Masked customer names in reports and exports.
        $root = $this->browser();
        $this->signIn($root, 'root@example.com');
        $viewer = $this->makeUser('viewer2@example.com', [], name: 'Viewer');
        $this->grant($viewer, ['sales_refunds.view', 'sales_refunds.view_all', 'sales_refunds.view_reports', 'sales_refunds.export_csv']);
        $fid = (int) $db->scalar("SELECT f.id FROM module_fields f JOIN modules m ON m.id = f.module_id WHERE m.module_key = 'sales_refunds' AND f.field_key = 'customer_name'");
        $db->insert('user_field_overrides', ['user_id' => $viewer['id'], 'field_id' => $fid, 'access' => 'masked', 'created_at' => now(), 'updated_at' => now()]);
        App::flushAuthorization();
        (new \App\Services\Sales\Refunds\SalesRefundService($db))->submit((new \App\Services\Sales\Refunds\SalesRefundService($db))->find($id), $this->root);
        $v = $this->browser();
        $this->signIn($v, 'viewer2@example.com');
        $rep = $v->get('/sales/refunds/reports/register?from=2026-11-01&to=2026-12-31');
        $this->clean($rep, 'masked report');
        $this->assertContains('RFD-000001', $rep['body']);
        $this->assertNotContains('Asha Patel', $rep['body']);
        $csv = $v->get('/sales/refunds/reports/register/export?format=csv&from=2026-11-01&to=2026-12-31');
        $this->assertSame(200, $csv['status']);
        $this->assertNotContains('Asha Patel', $csv['body']);
        $this->assertSame(403, $v->get('/sales/refunds/reports/register/export?format=xlsx')['status']);
        $this->assertTrue((int) $db->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'sales.refund_report_exported'") === 1, 'exports are audited');
    }
}
