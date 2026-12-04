<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthorizationException;
use App\Exceptions\HttpException;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Services\Sales\Notes\NoteSeriesService;
use App\Services\Sales\Returns\SalesReturnService;

/** Phase 10B — credit and debit notes against posted invoices, and their numbering series. */
final class AdjustmentNoteController extends SalesBaseController
{
    private const RC = ['Sales' => '/sales', 'Credit & debit notes' => '/sales/notes'];
    private AdjustmentNoteService $svc;

    public function __construct()
    {
        $this->svc = new AdjustmentNoteService(App::db());
    }

    private function note(string $id): array
    {
        return $this->svc->findFor($this->intParam($id), $this->user());
    }

    private function show_(int $id, string $message, string $type = 'success'): Response
    {
        return $this->back(route('sales.notes.show', ['id' => $id]), $message, $type);
    }

    public function index(Request $request): Response
    {
        $f = ['note_type' => $request->string('note_type'), 'status' => $request->string('status'), 'q' => mb_substr($request->string('q'), 0, 100), 'from' => $request->string('from'),
            'to' => $request->string('to'), 'invoice_id' => (int) $request->input('invoice_id', 0)];
        return $this->view('sales/notes/index', ['title' => 'Credit & debit notes', 'breadcrumbs' => self::RC + ['Notes' => null], 'f' => $f,
            'rows' => $this->svc->paginate($this->user(), $f, $this->page($request), $this->perPage())]);
    }

    public function create(Request $request): Response
    {
        $type = $request->string('type') === 'debit' ? 'debit' : 'credit';
        if (!can('sales_adjustment_notes.create_' . $type)) {
            throw new AuthorizationException('sales_adjustment_notes.create_' . $type, 'You may not create ' . $type . ' notes.');
        }
        $invoiceId = (int) $request->input('invoice_id', 0);
        if ($invoiceId <= 0) {
            return $this->view('sales/notes/pick', ['title' => 'New ' . $type . ' note', 'breadcrumbs' => self::RC + ['New ' . $type . ' note' => null], 'type' => $type, 'q' => $request->string('q'),
                'invoices' => $this->postedInvoices(mb_substr($request->string('q'), 0, 100))]);
        }
        $invoice = (new InvoiceService(App::db()))->findFor($invoiceId, $this->user());
        return $this->form($invoice, $type, null, [], (int) $request->input('return_id', 0), (int) $request->input('refund_id', 0));
    }

    /** @param array<string, mixed> $invoice @param array<string, mixed>|null $n @param list<array<string, mixed>> $items */
    private function form(array $invoice, string $type, ?array $n, array $items, int $returnId = 0, int $refundId = 0): Response
    {
        $db = App::db();
        $returnId = (int) ($n['return_id'] ?? $returnId);
        $returns = $type === 'credit' ? $db->select("SELECT id, return_no, status FROM sales_returns WHERE order_id = ? AND status IN ('" . implode("','", SalesReturnService::INSPECTED) . "') ORDER BY id DESC", [$invoice['order_id']]) : [];
        $return = $returnId > 0 ? $db->first('SELECT * FROM sales_returns WHERE id = ? AND order_id = ?', [$returnId, $invoice['order_id']]) : null;
        $saved = [];
        foreach ($items as $it) {
            $saved[$it['line_kind'] === 'charge' ? 'charge' : (int) $it['invoice_item_id']] = $it;
        }
        $title = $n !== null ? 'Edit draft ' . $type . ' note' : 'New ' . $type . ' note';
        return $this->view('sales/notes/form', ['title' => $title, 'breadcrumbs' => self::RC + [$title => null], 'invoice' => $invoice, 'type' => $type, 'n' => $n, 'saved' => $saved,
            'cr' => $this->svc->creditable($invoice, $n !== null ? (int) $n['id'] : null, $return), 'returns' => $returns, 'return' => $return, 'refundId' => (int) ($n['refund_id'] ?? $refundId),
            'series' => (new NoteSeriesService($db))->forRegistration((int) $invoice['gst_registration_id'], $type)]);
    }

    public function store(Request $request): Response
    {
        $invoice = (new InvoiceService(App::db()))->findFor((int) $request->input('invoice_id', 0), $this->user());
        $type = $request->string('note_type') === 'debit' ? 'debit' : 'credit';
        $id = $this->svc->create($invoice, $type, $request->all(), $this->user());
        if ($request->input('action') === 'submit') {
            $this->svc->submit($this->svc->find($id), $this->user());
        }
        return $this->show_($id, $this->statusMessage($this->svc->find($id)));
    }

    public function edit(Request $request, string $id): Response
    {
        $n = $this->note($id);
        if ($n['status'] !== 'draft') {
            return $this->show_((int) $n['id'], 'Only drafts can be edited. Posted notes are cancelled and re-issued, never edited.', 'error');
        }
        return $this->form((new InvoiceService(App::db()))->find((int) $n['invoice_id']), (string) $n['note_type'], $n, $this->svc->items((int) $n['id']));
    }

    public function update(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $this->svc->update($n, $request->all(), $this->user());
        if ($request->input('action') === 'submit') {
            $this->svc->submit($this->svc->find((int) $n['id']), $this->user());
        }
        return $this->show_((int) $n['id'], $this->statusMessage($this->svc->find((int) $n['id'])));
    }

    public function show(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $nid = (int) $n['id'];
        $pending = $n['approval_request_id'] !== null ? App::db()->first('SELECT * FROM approval_requests WHERE id = ?', [$n['approval_request_id']]) : null;
        return $this->view('sales/notes/show', ['title' => $n['note_number'] ?? ucfirst((string) $n['note_type']) . ' note (draft)', 'breadcrumbs' => self::RC + ['Notes' => route('sales.notes.index'), ($n['note_number'] ?? 'Draft #' . $nid) => null],
            'n' => $n, 'items' => $this->svc->items($nid), 'taxes' => $this->svc->taxes($nid), 'history' => $this->svc->history($nid), 'pending' => $pending,
            'canDecide' => $pending !== null && $pending['status'] === 'pending' ? App::approvals()->whyNot($this->user(), $pending) === null : null,
            'refunds' => can('sales_refunds.view') ? App::db()->select('SELECT id, refund_no, status, total_amount FROM sales_refunds WHERE credit_note_id = ? ORDER BY id', [$nid]) : []]);
    }

    public function submit(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $this->svc->submit($n, $this->user());
        return $this->show_((int) $n['id'], $this->statusMessage($this->svc->find((int) $n['id'])));
    }

    public function approve(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $this->svc->approve($n, $this->user(), mb_substr($request->string('comment'), 0, 500) ?: null);
        return $this->show_((int) $n['id'], $this->svc->find((int) $n['id'])['status'] === 'approved' ? 'Note approved. It can now be posted.' : 'Your approval was recorded; further steps follow.');
    }

    public function reject(Request $request, string $id): Response
    {
        $this->svc->reject($this->note($id), $this->user(), $request->string('reason'));
        return $this->show_($this->intParam($id), 'Note rejected — it is back in draft.');
    }

    public function post(Request $request, string $id): Response
    {
        $posted = $this->svc->post($this->note($id), $this->user());
        return $this->show_((int) $posted['id'], ucfirst((string) $posted['note_type']) . ' note posted as ' . $posted['note_number'] . '.');
    }

    public function cancel(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $this->svc->cancel($n, $this->user(), $request->string('reason'));
        return $this->show_((int) $n['id'], 'Note cancelled' . ($n['note_number'] ? ' — number ' . $n['note_number'] . ' stays used.' : '.'));
    }

    public function pdf(Request $request, string $id): Response
    {
        $n = $this->note($id);
        $bytes = $this->svc->pdf($n);
        App::activity()->log('sales.note_pdf_downloaded', 'Downloaded the PDF of ' . ($n['note_number'] ?? 'draft note #' . $n['id']), AdjustmentNoteService::SUBJECT, (int) $n['id'], module: AdjustmentNoteService::MODULE);
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) ($n['note_number'] ?? 'draft-' . $n['note_type'] . '-note-' . $n['id'])) . '.pdf';
        return (new Response($bytes, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => ($request->input('download') === '1' ? 'attachment' : 'inline') . '; filename="' . $name . '"',
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']));
    }

    // ================================================================ series

    public function series(Request $request): Response
    {
        $svc = new NoteSeriesService(App::db());
        $edit = (int) $request->input('edit', 0);
        return $this->view('sales/notes/series', ['title' => 'Note numbering', 'breadcrumbs' => self::RC + ['Numbering' => null], 'series' => $svc->list(), 'edit' => $edit > 0 ? $svc->find($edit) : null,
            'gsts' => $this->options()['gsts']]);
    }

    public function saveSeries(Request $request): Response
    {
        $svc = new NoteSeriesService(App::db());
        $id = (int) $request->input('id', 0);
        if ($id > 0) {
            $svc->update($svc->find($id) ?? throw new HttpException(404, 'Series not found.'), $request->all(), $this->user());
        } else {
            $svc->create($request->all(), $this->user());
        }
        return $this->back(route('sales.notes.series'), 'Note series saved.');
    }

    // ================================================================ helpers

    /** @param array<string, mixed> $n */
    private function statusMessage(array $n): string
    {
        return match ($n['status']) {
            'draft' => 'Draft saved. Submit it for approval when it is complete.',
            'pending_approval' => 'Submitted — waiting for the approval workflow.',
            'approved' => 'Approved. Post it to give it its number.',
            default => 'Saved.',
        };
    }

    /** Posted / reversed invoices the user can see, newest first. @return list<array<string, mixed>> */
    private function postedInvoices(string $q): array
    {
        [$w, $p] = App::dataAccess()->constrain($this->user(), InvoiceService::MODULE, 'i');
        $sql = "SELECT i.id, i.invoice_number, i.invoice_date, i.status, i.grand_total, o.order_number, COALESCE(c.business_name, c.name) AS customer_name, g.gstin,
                (SELECT COUNT(*) FROM sales_adjustment_notes n WHERE n.invoice_id = i.id AND n.status = 'posted') AS notes
            FROM sales_invoices i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN sales_customers c ON c.id = i.customer_id JOIN gst_registrations g ON g.id = i.gst_registration_id
            WHERE {$w} AND i.status IN ('posted', 'reversed')";
        if (trim($q) !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], trim($q)) . '%';
            $sql .= ' AND (i.invoice_number LIKE ? OR o.order_number LIKE ?)';
            array_push($p, $like, $like);
        }
        return App::db()->select($sql . ' ORDER BY i.invoice_date DESC, i.id DESC LIMIT 25', $p);
    }
}
