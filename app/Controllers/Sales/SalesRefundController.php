<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Export\TableExport;
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Services\Sales\Refunds\RefundDocumentService;
use App\Services\Sales\Refunds\RefundMethodService;
use App\Services\Sales\Refunds\RefundPaymentService;
use App\Services\Sales\Refunds\RefundReportService;
use App\Services\Sales\Refunds\SalesRefundService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;

/** Phase 10B — refund requests, approvals, payments (execution and confirmation), documents, dashboard, reports and methods. */
final class SalesRefundController extends SalesBaseController
{
    private const RC = ['Sales' => '/sales', 'Refunds' => '/sales/refunds'];
    private SalesRefundService $svc;

    public function __construct()
    {
        $this->svc = new SalesRefundService(App::db());
    }

    private function refund(string $id): array
    {
        return $this->svc->findFor($this->intParam($id), $this->user());
    }

    private function show_(int $id, string $message, string $type = 'success'): Response
    {
        return $this->back(route('sales.refunds.show', ['id' => $id]), $message, $type);
    }

    // ================================================================ lists and dashboard

    public function dashboard(Request $request): Response
    {
        $f = RefundReportService::normalize($request->all());
        return $this->view('sales/refunds/dashboard', ['title' => 'Refunds dashboard', 'breadcrumbs' => self::RC + ['Dashboard' => null], 'f' => $f, 'opts' => $this->filterOptions(),
            'd' => (new RefundReportService(App::db()))->dashboard($this->user(), $f), 'waiting' => $this->svc->paginate($this->user(), ['status' => 'requested'], 1, 6)->items,
            'awaiting' => $this->paymentRows(['recorded'], 6)]);
    }

    public function index(Request $request): Response
    {
        $f = ['status' => $request->string('status'), 'type' => $request->string('type'), 'q' => mb_substr($request->string('q'), 0, 100), 'from' => $request->string('from'), 'to' => $request->string('to'),
            'order_id' => (int) $request->input('order_id', 0), 'return_id' => (int) $request->input('return_id', 0)];
        return $this->view('sales/refunds/index', ['title' => 'Refund requests', 'breadcrumbs' => self::RC + ['Requests' => null], 'f' => $f,
            'rows' => $this->svc->paginate($this->user(), $f, $this->page($request), $this->perPage())]);
    }

    public function payments(Request $request): Response
    {
        $status = in_array($request->string('status'), ['recorded', 'confirmed', 'failed', 'reversed'], true) ? $request->string('status') : 'recorded';
        return $this->view('sales/refunds/payments', ['title' => 'Refund payments', 'breadcrumbs' => self::RC + ['Payments' => null], 'status' => $status, 'rows' => $this->paymentRows([$status], 200)]);
    }

    // ================================================================ request

    public function create(Request $request): Response
    {
        $orderId = (int) $request->input('order_id', 0);
        if ($orderId <= 0) {
            return $this->view('sales/refunds/pick', ['title' => 'New refund request', 'breadcrumbs' => self::RC + ['New request' => null], 'q' => $request->string('q'),
                'orders' => $this->refundableOrders(mb_substr($request->string('q'), 0, 100))]);
        }
        $order = (new SalesOrderService(App::db()))->findFor($orderId, $this->user());
        return $this->form($order, $request->all(), null, []);
    }

    /** @param array<string, mixed> $order @param array<string, mixed> $in @param array<string, mixed>|null $r @param list<array<string, mixed>> $items */
    private function form(array $order, array $in, ?array $r, array $items): Response
    {
        $db = App::db();
        $type = (string) ($r['refund_type'] ?? $in['type'] ?? '');
        $returns = $db->select("SELECT id, return_no, status, request_date FROM sales_returns WHERE order_id = ? AND status IN ('" . implode("','", SalesReturnService::INSPECTED) . "') ORDER BY id DESC", [$order['id']]);
        if ($type === '') {
            $type = $returns !== [] ? 'return' : ($order['status'] === 'cancelled' ? 'cancellation' : 'adjustment');
        }
        $returnId = (int) ($r['return_id'] ?? $in['return_id'] ?? ($returns[0]['id'] ?? 0));
        $return = $type === 'return' && $returnId > 0 ? $db->first('SELECT * FROM sales_returns WHERE id = ? AND order_id = ?', [$returnId, $order['id']]) : null;
        $invoiceId = (int) ($r['invoice_id'] ?? $in['invoice_id'] ?? 0) ?: null;
        $noteId = (int) ($r['credit_note_id'] ?? $in['credit_note_id'] ?? 0) ?: null;
        $el = null;
        $error = null;
        try {
            $el = $this->svc->eligibility($order, $invoiceId, $return, $r !== null ? (int) $r['id'] : null, $noteId);
        } catch (\App\Exceptions\DomainRuleException $e) {
            $error = $e->getMessage();
        }
        $saved = [];
        foreach ($items as $it) {
            $saved[$it['kind'] === 'returned_goods' ? (int) $it['return_item_id'] : ($it['kind'] === 'shipping' ? 'shipping' : (int) $it['order_item_id'])] = $it;
        }
        $notes = $el !== null && $el['basis']['invoice'] !== null ? $db->select("SELECT id, note_number, grand_total FROM sales_adjustment_notes WHERE invoice_id = ? AND note_type = 'credit' AND status = 'posted' ORDER BY id DESC",
            [$el['basis']['invoice']['id']]) : [];
        $title = $r !== null ? 'Edit ' . $r['refund_no'] : 'New refund request';
        return $this->view('sales/refunds/form', ['title' => $title, 'breadcrumbs' => self::RC + [$title => null], 'order' => $order, 'type' => $type, 'returns' => $returns, 'return' => $return,
            'el' => $el, 'error' => $error, 'r' => $r, 'saved' => $saved, 'notes' => $notes, 'noteId' => $noteId,
            'invoices' => $db->select("SELECT id, invoice_number, grand_total, status FROM sales_invoices WHERE order_id = ? AND status IN ('posted', 'reversed') ORDER BY id DESC", [$order['id']]),
            'methods' => (new RefundMethodService($db))->list(true)]);
    }

    public function store(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor((int) $request->input('order_id', 0), $this->user());
        $id = $this->svc->create($order, $request->all(), $this->user(), $request->input('action') === 'submit');
        $r = $this->svc->find($id);
        return $this->show_($id, match ($r['status']) { 'draft' => 'Draft saved. Submit it when it is complete.', 'pending_approval' => 'Submitted — waiting for the refund approval workflow.',
            default => 'Refund requested. A refund approver can now approve or reject it.' });
    }

    public function edit(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        if ($r['status'] !== 'draft') {
            return $this->show_((int) $r['id'], 'Only drafts can be edited.', 'error');
        }
        return $this->form((new SalesOrderService(App::db()))->find((int) $r['order_id']), [], $r, $this->svc->items((int) $r['id']));
    }

    public function update(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $this->svc->update($r, $request->all(), $this->user());
        if ($request->input('action') === 'submit') {
            $this->svc->submit($this->svc->find((int) $r['id']), $this->user());
            return $this->show_((int) $r['id'], 'Refund request submitted.');
        }
        return $this->show_((int) $r['id'], 'Draft saved.');
    }

    public function show(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $rid = (int) $r['id'];
        $me = $this->user();
        $db = App::db();
        $pending = $r['approval_request_id'] !== null ? $db->first('SELECT * FROM approval_requests WHERE id = ?', [$r['approval_request_id']]) : null;
        $order = (new SalesOrderService($db))->find((int) $r['order_id']);
        $balance = null;
        try {
            $balance = $this->svc->eligibility($order, $r['invoice_id'] !== null ? (int) $r['invoice_id'] : null, null, null)['balance'];
        } catch (\App\Exceptions\DomainRuleException) {
        }
        $bankScope = App::dataAccess()->constrain($me, 'bank_accounts', 'b');
        return $this->view('sales/refunds/show', ['title' => $r['refund_no'], 'breadcrumbs' => self::RC + ['Requests' => route('sales.refunds.index'), $r['refund_no'] => null],
            'r' => $r, 'items' => $this->svc->items($rid), 'payments' => (new RefundPaymentService($db))->forRefund($rid), 'payable' => (new RefundPaymentService($db))->payable($r),
            'history' => $this->svc->history($rid), 'documents' => (new RefundDocumentService($db))->list($rid), 'pending' => $pending, 'balance' => $balance,
            'canDecide' => $pending !== null && $pending['status'] === 'pending' ? App::approvals()->whyNot($me, $pending) === null : null,
            'methods' => (new RefundMethodService($db))->list(true),
            'banks' => $db->select("SELECT b.id, b.display_name, b.bank_name, b.account_number_last4 FROM bank_accounts b WHERE {$bankScope[0]} AND b.status = 'active' AND b.is_archived = 0 ORDER BY b.display_name", $bankScope[1]),
            'notes' => App::gate()->allows($me, AdjustmentNoteService::MODULE . '.view') ? $db->select('SELECT id, note_number, note_type, status, grand_total FROM sales_adjustment_notes WHERE refund_id = ? OR id = ? ORDER BY id', [$rid, (int) $r['credit_note_id']]) : []]);
    }

    public function submit(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $this->svc->submit($r, $this->user());
        $r = $this->svc->find((int) $r['id']);
        return $this->show_((int) $r['id'], $r['status'] === 'pending_approval' ? 'Submitted — waiting for the refund approval workflow.' : 'Refund requested.');
    }

    public function approve(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $this->svc->approve($r, $this->user(), mb_substr($request->string('comment'), 0, 500) ?: null);
        $after = $this->svc->find((int) $r['id']);
        return $this->show_((int) $r['id'], match ($after['status']) { 'approved' => 'Refund approved. Record the payment once the money has been sent.',
            'rejected' => 'The refund no longer fits the refundable balance and was rejected.', default => 'Your approval was recorded; further approval steps follow.' });
    }

    public function reject(Request $request, string $id): Response
    {
        $this->svc->reject($this->refund($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Refund rejected.');
    }

    public function cancel(Request $request, string $id): Response
    {
        $this->svc->cancel($this->refund($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Refund request cancelled.');
    }

    // ================================================================ payments

    public function recordPayment(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $file = $request->file('proof');
        $tid = (new RefundPaymentService(App::db()))->record($r, $request->all(), $this->user());
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && can('sales_refunds.manage_documents')) {
            (new RefundDocumentService(App::db()))->upload($r, $file, ['document_type' => 'payment_proof', 'transaction_id' => $tid, 'title' => 'Payment proof'], $this->user());
        }
        $t = (new RefundPaymentService(App::db()))->find($tid);
        return $this->show_((int) $r['id'], $t['bank_transaction_id'] !== null
            ? "Payment {$t['transaction_no']} recorded with bank entry {$t['bank_transaction_no']} (" . str_replace('_', ' ', (string) $t['bank_status']) . '). It counts as refunded only after the bank entry is posted and someone else confirms it.'
            : "Payment {$t['transaction_no']} recorded. It counts as refunded only after someone else confirms it.");
    }

    private function payment(string $txn): array
    {
        $t = (new RefundPaymentService(App::db()))->find($this->intParam($txn)) ?? throw new HttpException(404, 'Payment not found.');
        $this->svc->findFor((int) $t['refund_id'], $this->user());
        return $t;
    }

    public function confirmPayment(Request $request, string $txn): Response
    {
        $t = $this->payment($txn);
        (new RefundPaymentService(App::db()))->confirm($t, $this->user(), $request->string('confirmation_note'));
        return $this->show_((int) $t['refund_id'], "Payment {$t['transaction_no']} confirmed.");
    }

    public function failPayment(Request $request, string $txn): Response
    {
        $t = $this->payment($txn);
        (new RefundPaymentService(App::db()))->markFailed($t, $this->user(), $request->string('reason'));
        return $this->show_((int) $t['refund_id'], "Payment {$t['transaction_no']} marked as failed. Record a new payment to retry.");
    }

    public function reversePayment(Request $request, string $txn): Response
    {
        $t = $this->payment($txn);
        (new RefundPaymentService(App::db()))->reverse($t, $this->user(), $request->string('reason'));
        return $this->show_((int) $t['refund_id'], "Payment {$t['transaction_no']} reversed.");
    }

    // ================================================================ documents

    public function upload(Request $request, string $id): Response
    {
        $r = $this->refund($id);
        $file = $request->file('file') ?? throw new HttpException(400, 'Choose a file.');
        (new RefundDocumentService(App::db()))->upload($r, $file, $request->all(), $this->user());
        return $this->show_((int) $r['id'], 'Document uploaded.');
    }

    public function document(Request $request, string $doc): Response
    {
        $svc = new RefundDocumentService(App::db());
        $d = $svc->find($this->intParam($doc)) ?? throw new HttpException(404, 'Document not found.');
        $this->svc->findFor((int) $d['refund_id'], $this->user());
        if ($d['status'] !== 'active') {
            throw new HttpException(404, 'Document not found.');
        }
        App::activity()->log('sales.refund_document_downloaded', "Downloaded \"{$d['original_name']}\"", SalesRefundService::SUBJECT, (int) $d['refund_id'], module: SalesRefundService::MODULE);
        return RefundDocumentService::store()->response((string) $d['stored_name'], (string) $d['mime_type'], (string) $d['original_name'], $request->input('inline') === '1');
    }

    public function archiveDocument(Request $request, string $doc): Response
    {
        $svc = new RefundDocumentService(App::db());
        $d = $svc->find($this->intParam($doc)) ?? throw new HttpException(404, 'Document not found.');
        $r = $this->svc->findFor((int) $d['refund_id'], $this->user());
        $svc->archive($d, $r, $this->user());
        return $this->show_((int) $r['id'], 'Document archived.');
    }

    // ================================================================ reports

    public function reports(Request $request): Response
    {
        return $this->view('sales/refunds/reports', ['title' => 'Refund reports', 'breadcrumbs' => self::RC + ['Reports' => null], 'f' => RefundReportService::normalize($request->all())]);
    }

    public function report(Request $request, string $report): Response
    {
        $f = RefundReportService::normalize($request->all());
        $res = (new RefundReportService(App::db()))->run($this->user(), $report, $f);
        return $this->view('sales/refunds/report', ['title' => $res['title'], 'breadcrumbs' => self::RC + ['Reports' => route('sales.refunds.reports'), $res['title'] => null], 'res' => $res, 'key' => $report,
            'f' => $f, 'opts' => $this->filterOptions()]);
    }

    public function export(Request $request, string $report): Response
    {
        $format = (string) $request->input('format', 'csv');
        $perm = ['csv' => 'export_csv', 'xlsx' => 'export_excel'][$format] ?? throw new HttpException(400, 'Choose CSV or Excel.');
        if (!can('sales_refunds.' . $perm)) {
            throw new HttpException(403, 'You are not allowed to export in this format.');
        }
        $f = RefundReportService::normalize($request->all());
        $res = (new RefundReportService(App::db()))->run($this->user(), $report, $f);
        $rows = array_map(static function (array $r): array {
            unset($r['_links']);
            return $r;
        }, $res['rows']);
        App::activity()->log('sales.refund_report_exported', 'Exported the ' . strtolower($res['title']) . ' (' . strtoupper($format) . ')', null, null, module: SalesRefundService::MODULE,
            newValues: ['report' => $report, 'format' => $format, 'rows' => count($rows), 'filters' => RefundReportService::query($f), 'columns' => array_keys($res['columns'])], userId: (int) $this->user()['id']);
        return (new TableExport($res['title'], $res['columns'], $rows, $res['meta'], $res['totals']))->response($format, 'refunds-' . $report . '-' . BusinessDate::today());
    }

    // ================================================================ methods

    public function methods(Request $request): Response
    {
        $svc = new RefundMethodService(App::db());
        $edit = (int) $request->input('edit', 0);
        return $this->view('sales/refunds/methods', ['title' => 'Refund methods', 'breadcrumbs' => self::RC + ['Methods' => null], 'methods' => $svc->list(), 'edit' => $edit > 0 ? $svc->find($edit) : null]);
    }

    public function saveMethod(Request $request): Response
    {
        $svc = new RefundMethodService(App::db());
        $id = (int) $request->input('id', 0);
        $svc->save($id > 0 ? ($svc->find($id) ?? throw new HttpException(404, 'Method not found.')) : null, $request->all(), $this->user());
        return $this->back(route('sales.refunds.methods'), 'Refund method saved.');
    }

    // ================================================================ helpers

    /** @param list<string> $statuses @return list<array<string, mixed>> */
    private function paymentRows(array $statuses, int $limit): array
    {
        [$w, $p] = App::dataAccess()->constrain($this->user(), SalesRefundService::MODULE, 'r');
        $in = implode(',', array_fill(0, count($statuses), '?'));
        return App::db()->select("SELECT t.*, r.refund_no, r.id AS rid, o.order_number, COALESCE(c.business_name, c.name) AS customer_name, m.name AS method_name, ba.display_name AS bank_account_name,
                ba.account_number_last4, bt.transaction_no AS bank_transaction_no, bt.status AS bank_status, u.name AS created_by_name
            FROM sales_refund_transactions t JOIN sales_refunds r ON r.id = t.refund_id JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id
            JOIN sales_refund_methods m ON m.id = t.method_id LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id LEFT JOIN bank_transactions bt ON bt.id = t.bank_transaction_id
            LEFT JOIN users u ON u.id = t.created_by WHERE {$w} AND t.status IN ({$in}) ORDER BY t.transaction_date DESC, t.id DESC LIMIT " . $limit, array_merge($p, $statuses));
    }

    /** Orders the user can see that can have a refund: inspected returns, a posted invoice, or cancelled after payment. @return list<array<string, mixed>> */
    private function refundableOrders(string $q): array
    {
        [$w, $p] = App::dataAccess()->constrain($this->user(), SalesOrderService::MODULE, 'o');
        $ins = "'" . implode("','", SalesReturnService::INSPECTED) . "'";
        $sql = "SELECT o.id, o.order_number, o.order_date, o.external_order_id, o.order_source, o.status, o.payment_status, o.grand_total, pf.name AS platform_name, COALESCE(c.business_name, c.name) AS customer_name,
                (SELECT COUNT(*) FROM sales_returns r WHERE r.order_id = o.id AND r.status IN ({$ins})) AS inspected_returns,
                (SELECT COUNT(*) FROM sales_refunds f WHERE f.order_id = o.id AND f.status NOT IN ('rejected', 'cancelled')) AS refunds
            FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id
            WHERE {$w} AND (EXISTS (SELECT 1 FROM sales_returns r WHERE r.order_id = o.id AND r.status IN ({$ins}))
                OR EXISTS (SELECT 1 FROM sales_invoices i WHERE i.order_id = o.id AND i.status IN ('posted', 'reversed'))
                OR (o.status = 'cancelled' AND o.payment_status IN ('paid', 'partially_paid', 'partially_refunded')))";
        if (trim($q) !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($q)) . '%';
            $sql .= ' AND (o.order_number LIKE ? OR o.external_order_id LIKE ?)';
            array_push($p, $like, $like);
        }
        return App::db()->select($sql . ' ORDER BY o.order_date DESC, o.id DESC LIMIT 25', $p);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function filterOptions(): array
    {
        $db = App::db();
        [$bw, $bp] = App::dataAccess()->constrain($this->user(), 'bank_accounts', 'b');
        return $this->options() + ['customers' => $this->customerOptions(), 'partners' => $db->select('SELECT id, name FROM partners ORDER BY name'),
            'banks' => $db->select("SELECT b.id, b.display_name, b.account_number_last4 FROM bank_accounts b WHERE {$bw} ORDER BY b.display_name", $bp),
            'methods' => (new RefundMethodService($db))->list()];
    }
}
