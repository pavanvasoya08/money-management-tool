<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Export\TableExport;
use App\Services\Sales\Returns\ReturnDocumentService;
use App\Services\Sales\Returns\ReturnReasonService;
use App\Services\Sales\Returns\SalesReturnReportService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;

/** Phase 10A — sales returns: requests, approvals, pickup, receiving, inspection, restocking, dashboard, reports and reasons. */
final class SalesReturnController extends SalesBaseController
{
    private const RC = ['Sales' => '/sales', 'Returns' => '/sales/returns'];
    private SalesReturnService $svc;

    public function __construct()
    {
        $this->svc = new SalesReturnService(App::db());
    }

    private function ret(string $id): array
    {
        return $this->svc->findFor($this->intParam($id), $this->user());
    }

    private function show_(int $id, string $message, string $type = 'success'): Response
    {
        return $this->back(route('sales.returns.show', ['id' => $id]), $message, $type);
    }

    // ================================================================ lists, dashboard

    public function dashboard(Request $request): Response
    {
        $f = SalesReturnReportService::normalize($request->all());
        $reports = new SalesReturnReportService(App::db());
        return $this->view('sales/returns/dashboard', ['title' => 'Returns dashboard', 'breadcrumbs' => self::RC + ['Dashboard' => null], 'd' => $reports->dashboard($this->user(), $f), 'f' => $f,
            'opts' => $this->filterOptions(), 'recent' => $this->svc->paginate($this->user(), ['queue' => 'approval'], 1, 8)->items]);
    }

    public function index(Request $request): Response
    {
        $f = ['status' => $request->string('status'), 'q' => mb_substr($request->string('q'), 0, 100), 'from' => $request->string('from'), 'to' => $request->string('to'),
            'order_id' => (int) $request->input('order_id', 0), 'queue' => ''];
        return $this->view('sales/returns/index', ['title' => 'Return requests', 'breadcrumbs' => self::RC + ['Requests' => null], 'rows' => $this->svc->paginate($this->user(), $f, $this->page($request), $this->perPage()),
            'f' => $f, 'queue' => null]);
    }

    public function receiving(Request $request): Response
    {
        return $this->queue($request, 'receiving', 'Pickups & receiving', 'Approved returns waiting for pickup, on their way, or ready to be received.');
    }

    public function inspection(Request $request): Response
    {
        return $this->queue($request, 'inspection', 'Inspection queue', 'Received goods waiting for inspection, and inspected returns waiting for restocking or completion.');
    }

    private function queue(Request $request, string $queue, string $title, string $intro): Response
    {
        $f = ['status' => '', 'q' => mb_substr($request->string('q'), 0, 100), 'queue' => $queue];
        return $this->view('sales/returns/index', ['title' => $title, 'breadcrumbs' => self::RC + [$title => null], 'rows' => $this->svc->paginate($this->user(), $f, $this->page($request), $this->perPage()),
            'f' => $f, 'queue' => $queue, 'intro' => $intro]);
    }

    // ================================================================ request

    public function create(Request $request): Response
    {
        $orderId = (int) $request->input('order_id', 0);
        $order = null;
        $lines = [];
        if ($orderId > 0) {
            $order = (new SalesOrderService(App::db()))->findFor($orderId, $this->user());
            $this->svc->assertOrderReturnable($order);
            $lines = $this->svc->eligibleLines($order);
        }
        return $this->view('sales/returns/form', ['title' => 'New return request', 'breadcrumbs' => self::RC + ['New request' => null], 'order' => $order, 'lines' => $lines, 'r' => null, 'items' => [],
            'orders' => $order === null ? $this->returnableOrders(mb_substr($request->string('q'), 0, 100)) : [], 'q' => $request->string('q'), 'reasons' => (new ReturnReasonService(App::db()))->list(true),
            'warehouses' => $this->options()['warehouses']]);
    }

    public function store(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor((int) $request->input('order_id', 0), $this->user());
        $data = $request->all();
        $data['submit'] = $request->input('action') === 'submit' ? '1' : '';
        $id = $this->svc->create($order, $data, $this->user());
        $r = $this->svc->find($id);
        return $this->show_($id, $r['status'] === 'draft' ? 'Draft saved. Submit it when it is complete.' : ($r['status'] === 'pending_approval' ? 'Submitted — waiting for the return approval workflow.' : 'Return requested. A returns approver can now approve or reject it.'));
    }

    public function edit(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        if ($r['status'] !== 'draft') {
            return $this->show_((int) $r['id'], 'Only drafts can be edited.', 'error');
        }
        $order = (new SalesOrderService(App::db()))->find((int) $r['order_id']);
        $items = [];
        foreach ($this->svc->items((int) $r['id']) as $it) {
            $items[(int) $it['order_item_id']] = $it;
        }
        return $this->view('sales/returns/form', ['title' => 'Edit ' . $r['return_no'], 'breadcrumbs' => self::RC + [$r['return_no'] => route('sales.returns.show', ['id' => $r['id']]), 'Edit' => null],
            'order' => $order, 'lines' => $this->svc->eligibleLines($order, (int) $r['id']), 'r' => $r, 'items' => $items, 'orders' => [], 'q' => '',
            'reasons' => (new ReturnReasonService(App::db()))->list(true), 'warehouses' => $this->options()['warehouses']]);
    }

    public function update(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $this->svc->update($r, $request->all(), $this->user());
        if ($request->input('action') === 'submit') {
            $this->svc->submit($this->svc->find((int) $r['id']), $this->user());
            return $this->show_((int) $r['id'], 'Return submitted.');
        }
        return $this->show_((int) $r['id'], 'Draft saved.');
    }

    public function show(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $rid = (int) $r['id'];
        $me = $this->user();
        $receipts = $this->svc->receipts($rid);
        foreach ($receipts as &$rc) {
            $rc['items'] = $this->svc->receiptItems((int) $rc['id']);
        }
        unset($rc);
        $inspections = $this->svc->inspections($rid);
        foreach ($inspections as &$ins) {
            $ins['items'] = $this->svc->inspectionItems((int) $ins['id']);
            $ins['restockable'] = $this->svc->restockable((int) $ins['id']);
        }
        unset($ins);
        $pending = $r['approval_request_id'] !== null ? App::db()->first('SELECT * FROM approval_requests WHERE id = ?', [$r['approval_request_id']]) : null;
        return $this->view('sales/returns/show', ['title' => $r['return_no'], 'breadcrumbs' => self::RC + ['Requests' => route('sales.returns.index'), $r['return_no'] => null],
            'r' => $r, 'items' => $this->svc->items($rid), 'values' => $this->svc->values($r), 'pickup' => $this->svc->activePickup($rid), 'receipts' => $receipts, 'inspections' => $inspections,
            'documents' => (new ReturnDocumentService(App::db()))->list($rid), 'notes' => $this->svc->notes($rid), 'history' => $this->svc->statusHistory($rid),
            'providers' => App::db()->select("SELECT id, name FROM sales_shipping_providers WHERE status = 'active' ORDER BY name"), 'pending' => $pending,
            'canDecide' => $pending !== null && $pending['status'] === 'pending' ? App::approvals()->whyNot($me, $pending) === null : null]);
    }

    public function submit(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $this->svc->submit($r, $this->user());
        $r = $this->svc->find((int) $r['id']);
        return $this->show_((int) $r['id'], $r['status'] === 'pending_approval' ? 'Submitted — waiting for the return approval workflow.' : 'Return requested.');
    }

    public function approve(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $this->svc->approve($r, $this->user(), mb_substr($request->string('comment'), 0, 500) ?: null);
        $after = $this->svc->find((int) $r['id']);
        return $this->show_((int) $r['id'], $after['status'] === 'approved' ? 'Return approved. Arrange the pickup or receive the goods.' : 'Your approval was recorded; further approval steps follow.');
    }

    public function reject(Request $request, string $id): Response
    {
        $this->svc->reject($this->ret($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Return rejected.');
    }

    public function cancel(Request $request, string $id): Response
    {
        $this->svc->cancel($this->ret($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Return cancelled.');
    }

    // ================================================================ pickup, receiving, inspection

    public function pickup(Request $request, string $id): Response
    {
        $this->svc->schedulePickup($this->ret($id), $request->all(), $this->user());
        return $this->show_($this->intParam($id), 'Pickup details saved. No courier was booked — this records what you arranged.');
    }

    public function transit(Request $request, string $id): Response
    {
        $this->svc->markInTransit($this->ret($id), $this->user(), $request->string('picked_up_date'));
        return $this->show_($this->intParam($id), 'Marked as picked up and in transit.');
    }

    public function cancelPickup(Request $request, string $id): Response
    {
        $this->svc->cancelPickup($this->ret($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Pickup cancelled.');
    }

    public function receiveForm(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        return $this->view('sales/returns/receive', ['title' => 'Receive ' . $r['return_no'], 'breadcrumbs' => self::RC + [$r['return_no'] => route('sales.returns.show', ['id' => $r['id']]), 'Receive' => null],
            'r' => $r, 'items' => $this->svc->items((int) $r['id']), 'warehouses' => $this->options()['warehouses'], 'prefill' => $this->prefill((int) $r['id'])]);
    }

    public function receive(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $rid = $this->svc->receive($r, $request->all(), $this->user());
        $file = $request->file('file');
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && can('sales_returns.manage_documents')) {
            (new ReturnDocumentService(App::db()))->upload($this->svc->find((int) $r['id']), $file, ['document_type' => (string) $request->input('document_type', 'return_receipt'), 'title' => 'Receipt ' . $this->svc->receipt($rid)['receipt_no'],
                'owner_type' => 'receipt', 'owner_id' => $rid], $this->user());
        }
        return $this->show_((int) $r['id'], 'Goods received. No stock was posted — inspect them next.');
    }

    public function inspectForm(Request $request, string $id, string $receipt): Response
    {
        $r = $this->ret($id);
        $rc = $this->svc->receipt($this->intParam($receipt));
        if ($rc === null || (int) $rc['return_id'] !== (int) $r['id']) {
            throw new HttpException(404, 'Receipt not found.');
        }
        $draft = App::db()->first("SELECT * FROM sales_return_inspections WHERE receipt_id = ? AND status <> 'reversed'", [$rc['id']]);
        $saved = [];
        if ($draft !== null) {
            if ($draft['status'] === 'completed') {
                return $this->show_((int) $r['id'], 'This receipt has already been inspected.', 'error');
            }
            foreach ($this->svc->inspectionItems((int) $draft['id']) as $ii) {
                $saved[(int) $ii['receipt_item_id']][$ii['outcome']] = $ii;
            }
        }
        if ($draft === null) {
            // Suggest the locations used by the last inspection at this warehouse.
            $draft = App::db()->first("SELECT NULL AS inspection_date, NULL AS notes, ins.quarantine_location_id, ins.damaged_location_id, ins.defective_location_id FROM sales_return_inspections ins
                JOIN sales_return_receipts x ON x.id = ins.receipt_id WHERE x.warehouse_id = ? AND ins.status = 'completed' ORDER BY ins.id DESC LIMIT 1", [$rc['warehouse_id']]);
        }
        $pis = new \App\Services\Inventory\ProductInventoryService(App::db());
        $items = $this->svc->receiptItems((int) $rc['id']);
        foreach ($items as &$it) {
            $it['serial_tracked'] = (int) $it['tracks_inventory'] && $pis->config((int) $it['product_id'])['serial_tracking'];
        }
        unset($it);
        return $this->view('sales/returns/inspect', ['title' => 'Inspect ' . $rc['receipt_no'], 'breadcrumbs' => self::RC + [$r['return_no'] => route('sales.returns.show', ['id' => $r['id']]), 'Inspect ' . $rc['receipt_no'] => null],
            'r' => $r, 'rc' => $rc, 'items' => $items, 'draft' => $draft, 'saved' => $saved,
            'locations' => App::db()->select("SELECT id, code, name FROM warehouse_locations WHERE warehouse_id = ? AND status = 'active' ORDER BY sort_order, code", [$rc['warehouse_id']])]);
    }

    public function inspect(Request $request, string $id, string $receipt): Response
    {
        $r = $this->ret($id);
        $rc = $this->svc->receipt($this->intParam($receipt));
        if ($rc === null) {
            throw new HttpException(404, 'Receipt not found.');
        }
        $complete = $request->input('action') === 'complete';
        $insId = $this->svc->saveInspection($r, $rc, $request->all(), $this->user(), $complete);
        $file = $request->file('file');
        if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && can('sales_returns.manage_documents')) {
            (new ReturnDocumentService(App::db()))->upload($this->svc->find((int) $r['id']), $file, ['document_type' => 'inspection_images', 'title' => 'Inspection ' . $this->svc->inspection($insId)['inspection_no'],
                'owner_type' => 'inspection', 'owner_id' => $insId], $this->user());
        }
        if (!$complete) {
            return $this->back(route('sales.returns.inspect', ['id' => $r['id'], 'receipt' => $rc['id']]), 'Inspection saved as a draft. Nothing is posted to stock until it is completed.');
        }
        return $this->show_((int) $r['id'], 'Inspection completed. The customer-return stock document was posted: sellable goods wait in quarantine until restocked; damaged goods are in damaged stock; rejected goods were not taken into stock.');
    }

    public function restock(Request $request, string $id, string $inspection): Response
    {
        $r = $this->ret($id);
        $ins = $this->inspectionOf($r, $inspection);
        $this->svc->requestRestock($r, $ins, $this->user());
        $after = $this->svc->inspection((int) $ins['id']);
        return $this->show_((int) $r['id'], $after['restock_status'] === 'restocked' ? 'Restocked: the sellable goods moved from quarantine to available stock.' : 'Restocking sent for approval. The goods stay in quarantine until it is approved.');
    }

    public function reverseInspection(Request $request, string $id, string $inspection): Response
    {
        $r = $this->ret($id);
        $this->svc->reverseInspection($r, $this->inspectionOf($r, $inspection), $this->user(), $request->string('reason'));
        return $this->show_((int) $r['id'], 'Inspection reversed: its stock document was reversed (nothing deleted). Inspect the receipt again.');
    }

    public function complete(Request $request, string $id): Response
    {
        $this->svc->complete($this->ret($id), $this->user(), mb_substr($request->string('note'), 0, 500));
        return $this->show_($this->intParam($id), 'Return completed. No refund or credit note was created — those are handled separately.');
    }

    public function note(Request $request, string $id): Response
    {
        $this->svc->addNote($this->ret($id), $request->string('note'), $this->user());
        return $this->show_($this->intParam($id), 'Note added.');
    }

    public function upload(Request $request, string $id): Response
    {
        $r = $this->ret($id);
        $file = $request->file('file');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return $this->show_((int) $r['id'], 'Choose a file to upload.', 'error');
        }
        (new ReturnDocumentService(App::db()))->upload($r, $file, $request->all(), $this->user());
        return $this->show_((int) $r['id'], 'Document uploaded.');
    }

    public function document(Request $request, string $doc): Response
    {
        $docs = new ReturnDocumentService(App::db());
        $d = $docs->find($this->intParam($doc));
        if ($d === null || $d['status'] !== 'active') {
            throw new HttpException(404, 'Document not found.');
        }
        $this->svc->findFor((int) $d['return_id'], $this->user());
        return $docs->response($d, $request->input('inline') === '1', $this->user());
    }

    public function archiveDocument(Request $request, string $doc): Response
    {
        $docs = new ReturnDocumentService(App::db());
        $d = $docs->find($this->intParam($doc)) ?? throw new HttpException(404, 'Document not found.');
        $this->svc->findFor((int) $d['return_id'], $this->user());
        $docs->archive($d, $request->string('reason'), $this->user());
        return $this->show_((int) $d['return_id'], 'Document archived.');
    }

    // ================================================================ reports

    public function reports(Request $request): Response
    {
        return $this->view('sales/returns/reports', ['title' => 'Return reports', 'breadcrumbs' => self::RC + ['Reports' => null], 'f' => SalesReturnReportService::normalize($request->all())]);
    }

    public function report(Request $request, string $report): Response
    {
        $f = SalesReturnReportService::normalize($request->all());
        $res = (new SalesReturnReportService(App::db()))->run($this->user(), $report, $f);
        return $this->view('sales/returns/report', ['title' => $res['title'], 'breadcrumbs' => self::RC + ['Reports' => route('sales.returns.reports'), $res['title'] => null], 'res' => $res, 'key' => $report,
            'f' => $f, 'opts' => $this->filterOptions()]);
    }

    public function export(Request $request, string $report): Response
    {
        $format = (string) $request->input('format', 'csv');
        $perm = ['csv' => 'export_csv', 'xlsx' => 'export_excel'][$format] ?? null;
        if ($perm === null) {
            throw new HttpException(400, 'Choose CSV or Excel.');
        }
        if (!can('sales_returns.' . $perm)) {
            throw new HttpException(403, 'You are not allowed to export in this format.');
        }
        $f = SalesReturnReportService::normalize($request->all());
        $res = (new SalesReturnReportService(App::db()))->run($this->user(), $report, $f);
        $rows = array_map(static function (array $r): array {
            unset($r['_links']);
            return $r;
        }, $res['rows']);
        App::activity()->log('sales.return_report_exported', 'Exported the ' . strtolower($res['title']) . ' (' . strtoupper($format) . ')', null, null, module: SalesReturnService::MODULE,
            newValues: ['report' => $report, 'format' => $format, 'rows' => count($rows), 'filters' => SalesReturnReportService::query($f), 'columns' => array_keys($res['columns'])], userId: (int) $this->user()['id']);
        return (new TableExport($res['title'], $res['columns'], $rows, $res['meta'], $res['totals']))->response($format, 'returns-' . $report . '-' . BusinessDate::today());
    }

    // ================================================================ reasons

    public function reasons(Request $request): Response
    {
        $svc = new ReturnReasonService(App::db());
        $edit = (int) $request->input('edit', 0);
        return $this->view('sales/returns/reasons', ['title' => 'Return reasons', 'breadcrumbs' => self::RC + ['Reasons' => null], 'reasons' => $svc->list(), 'edit' => $edit > 0 ? $svc->find($edit) : null]);
    }

    public function saveReason(Request $request): Response
    {
        $svc = new ReturnReasonService(App::db());
        $id = (int) $request->input('id', 0);
        $svc->save($id > 0 ? ($svc->find($id) ?? throw new HttpException(404, 'Reason not found.')) : null, $request->all(), $this->user());
        return $this->back(route('sales.returns.reasons'), 'Return reason saved.');
    }

    public function reasonStatus(Request $request, string $id): Response
    {
        $svc = new ReturnReasonService(App::db());
        $reason = $svc->find($this->intParam($id)) ?? throw new HttpException(404, 'Reason not found.');
        $svc->setStatus($reason, $request->input('status') === 'active', $this->user());
        return $this->back(route('sales.returns.reasons'), 'Reason ' . ($request->input('status') === 'active' ? 'activated' : 'deactivated') . '.');
    }

    // ================================================================ helpers

    private function inspectionOf(array $r, string $inspection): array
    {
        $ins = $this->svc->inspection($this->intParam($inspection));
        if ($ins === null || (int) $ins['return_id'] !== (int) $r['id']) {
            throw new HttpException(404, 'Inspection not found.');
        }
        return $ins;
    }

    /** Batch numbers and serials of the original dispatch, offered when receiving. @return array<int, array{batch: string, serials: string}> */
    private function prefill(int $returnId): array
    {
        $out = [];
        foreach (App::db()->select('SELECT ri.id, b.batch_no, di.serial_numbers FROM sales_return_items ri LEFT JOIN sales_dispatch_items di ON di.id = ri.dispatch_item_id
            LEFT JOIN inventory_batches b ON b.id = di.batch_id WHERE ri.return_id = ?', [$returnId]) as $x) {
            $out[(int) $x['id']] = ['batch' => (string) ($x['batch_no'] ?? ''), 'serials' => (string) ($x['serial_numbers'] ?? '')];
        }
        return $out;
    }

    /** Orders the user can see that have dispatched goods (for starting a return). @return list<array<string, mixed>> */
    private function returnableOrders(string $q): array
    {
        [$w, $p] = App::dataAccess()->constrain($this->user(), SalesOrderService::MODULE, 'o');
        $sql = "SELECT o.id, o.order_number, o.order_date, o.external_order_id, o.order_source, pf.name AS platform_name, COALESCE(c.business_name, c.name) AS customer_name, o.status,
                (SELECT COUNT(*) FROM sales_returns r WHERE r.order_id = o.id AND r.status NOT IN ('cancelled', 'rejected')) AS returns
            FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id
            WHERE {$w} AND o.status NOT IN ('draft', 'pending_confirmation', 'cancelled', 'rejected') AND EXISTS (SELECT 1 FROM sales_order_items oi WHERE oi.order_id = o.id AND oi.fulfilled_quantity > 0)";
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
        $o = $this->options();
        $db = App::db();
        return $o + ['customers' => $this->customerOptions(), 'products' => $db->select("SELECT DISTINCT p.id, p.name, p.sku FROM products p JOIN sales_return_items ri ON ri.product_id = p.id ORDER BY p.name LIMIT 1000"),
            'partners' => $db->select("SELECT id, name FROM partners ORDER BY name")];
    }
}
