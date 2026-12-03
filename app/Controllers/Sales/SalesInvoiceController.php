<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Paginator;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\HttpException;
use App\Services\Export\TableExport;
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\InvoiceTemplateService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Sales invoices (Phase 9B): dashboard, list and export, create from an order, invoice page, approval, posting,
 * cancellation, reversal, PDF preview / download, invoice series and templates. Every action checks its
 * permission (routes) and the record scope (404 outside it).
 */
final class SalesInvoiceController extends SalesBaseController
{
    private const I = 'sales_invoices.';

    private InvoiceService $svc;

    public function __construct()
    {
        $this->svc = new InvoiceService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $me = $this->user();
        [$w, $p] = App::dataAccess()->constrain($me, InvoiceService::MODULE, 'i');
        $db = App::db();
        $month = substr(BusinessDate::today(), 0, 8) . '01';
        $byStatus = array_fill_keys(array_keys(InvoiceService::STATUSES), 0);
        foreach ($db->select("SELECT i.status, COUNT(*) AS n FROM sales_invoices i WHERE {$w} GROUP BY i.status", $p) as $r) {
            $byStatus[$r['status']] = (int) $r['n'];
        }
        $posted = $db->first("SELECT COUNT(*) AS n, COALESCE(SUM(i.taxable_total), 0) AS taxable, COALESCE(SUM(i.tax_total), 0) AS tax, COALESCE(SUM(i.grand_total), 0) AS total
            FROM sales_invoices i WHERE {$w} AND i.status = 'posted' AND i.invoice_date >= ?", array_merge($p, [$month]));
        [$ow, $op] = App::dataAccess()->constrain($me, 'sales_orders', 'o');
        $awaiting = $db->select("SELECT o.id, o.order_number, o.order_date, o.grand_total, o.currency, c.name AS customer_name FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id
            WHERE {$ow} AND o.status IN ('confirmed', 'processing', 'ready_for_fulfillment', 'partially_fulfilled', 'fulfilled') AND o.tax_status <> 'review_required'
            AND EXISTS (SELECT 1 FROM sales_order_items oi WHERE oi.order_id = o.id AND oi.quantity > (SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id
                WHERE ii.order_item_id = oi.id AND v.status IN ('draft', 'pending_approval', 'approved', 'posted'))) ORDER BY o.order_date, o.id LIMIT 15", $op);
        return $this->view('sales/invoices/dashboard', ['title' => 'Invoice dashboard', 'breadcrumbs' => self::CRUMB + ['Invoices' => null], 'byStatus' => $byStatus, 'posted' => $posted,
            'awaiting' => can('sales_orders.view') ? $awaiting : [], 'recent' => $this->svc->list($me, [], 1, 10)['rows'], 'reviews' => (int) $db->scalar("SELECT COUNT(*) FROM sales_invoices i WHERE {$w} AND i.tax_status = 'review_required' AND i.status = 'draft'", $p),
            'series' => (int) $db->scalar("SELECT COUNT(*) FROM sales_invoice_series WHERE status = 'active'")]);
    }

    public function index(Request $request): Response
    {
        $f = $this->listFilters($request);
        $page = $this->page($request);
        $per = $this->perPage() * 2;
        $r = $this->svc->list($this->user(), $f, $page, $per);
        return $this->view('sales/invoices/index', ['title' => 'Invoices', 'breadcrumbs' => self::CRUMB + ['Invoices' => route('sales.invoices.dashboard'), 'All invoices' => null], 'f' => $f,
            'rows' => new Paginator($r['rows'], $r['total'], $page, $per), 'gsts' => $this->options()['gsts']]);
    }

    public function export(Request $request): Response
    {
        $f = $this->listFilters($request);
        $me = $this->user();
        $amount = App::fields()->access($me, InvoiceService::MODULE, 'invoice_amount');
        $rows = [];
        foreach ($this->svc->list($me, $f, 1, 5000)['rows'] as $r) {
            $rows[] = ['number' => $r['invoice_number'] ?? '(draft)', 'date' => $r['invoice_date'], 'status' => InvoiceService::STATUSES[$r['status']], 'order' => $r['order_number'], 'customer' => $r['customer_name'] ?? '',
                'gstin' => $r['gstin'], 'taxable' => $amount->showsRealValue() ? Money::fromDb($r['taxable_total']) : '•••', 'tax' => $amount->showsRealValue() ? Money::fromDb($r['tax_total']) : '•••',
                'total' => $amount->showsRealValue() ? Money::fromDb($r['grand_total']) : '•••'];
        }
        $cols = ['number' => ['label' => 'Invoice'], 'date' => ['label' => 'Date', 'type' => 'date'], 'status' => ['label' => 'Status'], 'order' => ['label' => 'Order'], 'customer' => ['label' => 'Customer'],
            'gstin' => ['label' => 'Supplier GSTIN']];
        if ($amount->canView()) {
            $cols += ['taxable' => ['label' => 'Taxable value', 'type' => 'money'], 'tax' => ['label' => 'Tax', 'type' => 'money'], 'total' => ['label' => 'Invoice total', 'type' => 'money']];
        }
        App::activity()->log('sales.invoices_exported', 'Exported ' . count($rows) . ' invoices', module: InvoiceService::MODULE, newValues: ['filters' => array_filter($f)]);
        return (new TableExport('Sales invoices', $cols, $rows, ['Invoice data for review — not a GST return (Phase 13).']))->response($request->string('format', 'csv') === 'xlsx' ? 'xlsx' : 'csv', 'sales-invoices');
    }

    public function create(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam((string) $request->input('order', '0')), $this->user());
        return $this->form($order, null);
    }

    public function store(Request $request): Response
    {
        $order = (new SalesOrderService(App::db()))->findFor($this->intParam((string) $request->input('order_id', '0')), $this->user());
        $id = $this->svc->create($order, $this->input($request), $this->user());
        $inv = $this->svc->find($id);
        return $this->redirectRoute('sales.invoices.show', ['id' => $id])->with($inv['tax_status'] === 'review_required' ? 'error' : 'success',
            $inv['tax_status'] === 'review_required' ? 'Draft saved, but the tax needs review before it can be approved.' : 'Draft invoice saved. Send it for approval, then post it to assign the number.');
    }

    public function show(Request $request, string $id): Response
    {
        $inv = $this->find($id);
        return $this->view('sales/invoices/show', ['title' => $inv['invoice_number'] ?? 'Draft invoice', 'breadcrumbs' => self::CRUMB + ['Invoices' => route('sales.invoices.index'), ($inv['invoice_number'] ?? 'Draft #' . $inv['id']) => null],
            'inv' => $inv, 'items' => $this->svc->items((int) $inv['id']), 'taxes' => $this->svc->itemTaxes((int) $inv['id']), 'history' => can(self::I . 'view_history') ? $this->svc->history((int) $inv['id']) : [],
            'tpl' => $this->svc->template($inv), 'dispatches' => App::db()->select('SELECT id, dispatch_no, status FROM sales_dispatches WHERE invoice_id = ? ORDER BY id', [$inv['id']]),
            'pending' => App::db()->first("SELECT id FROM approval_requests WHERE subject_type IN ('sales_invoice', 'sales_invoice_cancel', 'sales_invoice_reverse') AND subject_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$inv['id']])]);
    }

    public function edit(Request $request, string $id): Response
    {
        $inv = $this->find($id);
        if ($inv['status'] !== 'draft') {
            return $this->back(route('sales.invoices.show', ['id' => $inv['id']]), 'Only draft invoices can be edited.', 'error');
        }
        return $this->form((new SalesOrderService(App::db()))->find((int) $inv['order_id']), $inv);
    }

    public function update(Request $request, string $id): Response
    {
        $inv = $this->find($id);
        $this->svc->updateDraft($inv, $this->input($request) + ['version' => $request->input('version')], $this->user());
        return $this->redirectRoute('sales.invoices.show', ['id' => $inv['id']])->with('success', 'Draft updated and recalculated.');
    }

    public function submit(Request $request, string $id): Response
    {
        $inv = $this->svc->submit($this->find($id), $this->user());
        return $this->back(route('sales.invoices.show', ['id' => $inv['id']]), $inv['status'] === 'approved' ? 'Approved. Post it to assign the invoice number.' : 'Sent for approval.');
    }

    public function post(Request $request, string $id): Response
    {
        $inv = $this->svc->post($this->find($id), $this->user());
        return $this->back(route('sales.invoices.show', ['id' => $inv['id']]), "Posted as {$inv['invoice_number']}. The invoice and its PDF can no longer change.");
    }

    public function cancel(Request $request, string $id): Response
    {
        $r = $this->svc->cancel($this->find($id), $request->string('reason'), $this->user());
        return $this->back(route('sales.invoices.show', ['id' => $id]), $r === 'pending' ? 'Cancellation sent for approval.' : 'Invoice cancelled. It is kept with its number; the quantities can be invoiced again.');
    }

    public function reverse(Request $request, string $id): Response
    {
        $r = $this->svc->reverse($this->find($id), $request->string('reason'), $this->user());
        return $this->back(route('sales.invoices.show', ['id' => $id]), $r === 'pending' ? 'Reversal sent for approval.' : 'Invoice reversed. The credit note reference is recorded for Phase 10.');
    }

    /** PDF: inline for print / preview, attachment for download. Drafts are marked "DRAFT". */
    public function pdf(Request $request, string $id): Response
    {
        $inv = $this->find($id);
        $bytes = $this->svc->pdf($inv);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($inv['invoice_number'] ?? 'draft-invoice-' . $inv['id'])) . '.pdf';
        $inline = $request->string('inline') === '1';
        $this->svc->log((int) $inv['id'], $inline ? 'pdf_viewed' : 'pdf_downloaded', null, null, ($inline ? 'PDF opened' : 'PDF downloaded') . ($inv['pdf_stored_name'] === null ? ' (preview)' : ''), $this->user());
        App::activity()->log('sales.invoice_pdf', ($inline ? 'Viewed' : 'Downloaded') . ' invoice PDF ' . ($inv['invoice_number'] ?? '#' . $inv['id']), 'sales_invoice', (int) $inv['id'], module: InvoiceService::MODULE);
        return new Response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes), 'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store, max-age=0']);
    }

    // ---------------------------------------------------------------- series and templates

    public function series(Request $request): Response
    {
        $ss = new InvoiceSeriesService(App::db());
        $edit = $request->input('edit') !== null ? $ss->find($this->intParam((string) $request->input('edit'))) : null;
        return $this->view('sales/invoices/series', ['title' => 'Invoice series', 'breadcrumbs' => self::CRUMB + ['Invoices' => route('sales.invoices.dashboard'), 'Invoice series' => null],
            'series' => $ss->list(), 'edit' => $edit, 'history' => $edit !== null ? $ss->history((int) $edit['id']) : [], 'counters' => $edit !== null ? $ss->counters((int) $edit['id']) : [],
            'gsts' => $this->options()['gsts'], 'ss' => $ss]);
    }

    public function saveSeries(Request $request): Response
    {
        $ss = new InvoiceSeriesService(App::db());
        $id = (int) $request->input('id', 0);
        if ($id > 0) {
            $s = $ss->find($id) ?? throw new HttpException(404, 'Series not found.');
            $r = $ss->update($s, $request->all(), $this->user());
            return $this->back(route('sales.invoices.series', ['edit' => $id]), $r === 'pending' ? 'The numbering change is waiting for approval; the series keeps numbering as before until then.' : 'Series saved.');
        }
        $id = $ss->create($request->all(), $this->user());
        return $this->back(route('sales.invoices.series', ['edit' => $id]), 'Series created.');
    }

    public function templates(Request $request): Response
    {
        $ts = new InvoiceTemplateService(App::db());
        $edit = $request->input('edit') !== null ? $ts->find($this->intParam((string) $request->input('edit'))) : null;
        return $this->view('sales/invoices/templates', ['title' => 'Invoice templates', 'breadcrumbs' => self::CRUMB + ['Invoices' => route('sales.invoices.dashboard'), 'Templates' => null],
            'templates' => $ts->list(), 'edit' => $edit, 'new' => $request->string('new') === '1',
            'banks' => App::db()->select("SELECT id, display_name, bank_name, account_number_last4 FROM bank_accounts WHERE status = 'active' AND is_archived = 0 ORDER BY display_name")]);
    }

    public function saveTemplate(Request $request): Response
    {
        $ts = new InvoiceTemplateService(App::db());
        $id = (int) $request->input('id', 0);
        $tpl = $id > 0 ? ($ts->find($id) ?? throw new HttpException(404, 'Template not found.')) : null;
        $id = $ts->save($tpl, $request->all(), $this->user());
        return $this->back(route('sales.invoices.templates', ['edit' => $id]), 'Template saved. It applies to invoices created from now on; posted invoices keep their layout.');
    }

    // ---------------------------------------------------------------- internals

    /** @return array<string, mixed> */
    private function find(string $id): array
    {
        return $this->svc->findFor($this->intParam($id), $this->user());
    }

    /** @return array<string, mixed> */
    private function listFilters(Request $request): array
    {
        $f = ['q' => mb_substr($request->string('q'), 0, 100), 'status' => $request->string('status'), 'gst' => max(0, (int) $request->input('gst', 0)) ?: '',
            'from' => $request->string('from'), 'to' => $request->string('to'), 'order' => ''];
        $f['status'] = isset(InvoiceService::STATUSES[$f['status']]) ? $f['status'] : '';
        foreach (['from', 'to'] as $k) {
            $f[$k] = BusinessDate::isValid($f[$k]) ? $f[$k] : '';
        }
        return $f;
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        $items = [];
        foreach ((array) $request->input('items', []) as $k => $raw) {
            if (is_array($raw)) {
                $items[(int) $k] = array_intersect_key($raw, array_flip(['quantity', 'tax_rate_override', 'tax_override_reason']));
            }
        }
        return ['series_id' => $request->input('series_id'), 'template_id' => $request->input('template_id'), 'invoice_date' => $request->string('invoice_date'),
            'notes' => $request->string('notes'), 'terms' => $request->string('terms'), 'items' => $items];
    }

    /** @param array<string, mixed> $order @param array<string, mixed>|null $inv */
    private function form(array $order, ?array $inv): Response
    {
        $why = $this->svc->ineligibility($order);
        $avail = $this->svc->invoiceable((int) $order['id'], $inv !== null ? (int) $inv['id'] : null);
        $current = [];
        if ($inv !== null) {
            foreach ($this->svc->items((int) $inv['id']) as $it) {
                $current[(int) $it['order_item_id']] = $it;
            }
        }
        return $this->view('sales/invoices/form', ['title' => $inv === null ? 'New invoice for ' . $order['order_number'] : 'Edit draft invoice', 'breadcrumbs' => self::CRUMB + ['Invoices' => route('sales.invoices.index'),
            ($inv === null ? 'New invoice' : 'Edit draft') => null], 'order' => $order, 'inv' => $inv, 'why' => $why, 'avail' => $avail, 'current' => $current,
            'series' => (new InvoiceSeriesService(App::db()))->forRegistration((int) ($order['gst_registration_id'] ?? 0)), 'templates' => App::db()->select("SELECT id, name, is_default FROM sales_invoice_templates WHERE status = 'active' ORDER BY is_default DESC, name"),
            'partial' => (bool) App::settings()->get('sales_invoice_allow_partial', false), 'qtyFormat' => static fn (int $q): string => Qty::toInput($q)]);
    }
}
