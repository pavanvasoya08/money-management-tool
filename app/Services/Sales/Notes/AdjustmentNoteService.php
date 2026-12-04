<?php

declare(strict_types=1);

namespace App\Services\Sales\Notes;

use App\Core\App;
use App\Core\Database;
use App\Core\Paginator;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Files\SecureFileStore;
use App\Services\Sales\InvoicePdf;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\Refunds\RefundBalanceService;
use App\Services\Sales\Refunds\SalesRefundService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 10B — credit notes and debit notes against posted invoices.
 *
 * A note copies the invoice's supplier / customer / billing snapshots, place of supply and supply type, and takes
 * tax from the invoice lines' stored tax rows (never from today's rates, never hardcoded):
 *  - quantity lines (credit): part of an invoice line's quantity — values and each tax row are split from the stored
 *    line amounts with cumulative rounding, so crediting a whole line returns exactly its tax;
 *  - value lines: a price / discount correction of an invoice line (taxable amount); tax = taxable × the line's
 *    stored rate for each tax row (CGST + SGST or IGST, and cess);
 *  - charge lines: shipping / other charges, untaxed as on the invoice.
 * Credit notes never exceed what is still on the invoice (quantity, line value, charges and total, after other
 * credit notes and posted debit notes). Debit notes are only for legitimate sales adjustments (additional charge,
 * price correction) and carry a reference that is unique per invoice, so the same adjustment cannot be billed twice.
 *
 * Draft → submit (approval workflow "sales_credit_note" / "sales_debit_note") → approved → posted: the number is
 * drawn in the posting transaction (NoteSeriesService) and the PDF is stored. Posted notes are never edited or
 * deleted; they can only be cancelled (the number stays used). No GST return or accounting entry is made (13 / 12).
 */
final class AdjustmentNoteService
{
    public const MODULE = 'sales_adjustment_notes';
    public const SUBJECT = 'sales_adjustment_note';
    public const STATUSES = ['draft' => 'Draft', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'posted' => 'Posted', 'cancelled' => 'Cancelled'];
    public const REASONS = [
        'credit' => ['sales_return' => 'Sales return', 'quantity_adjustment' => 'Quantity adjustment', 'price_adjustment' => 'Price adjustment', 'discount_adjustment' => 'Discount adjustment',
            'tax_adjustment' => 'Tax adjustment', 'invoice_cancellation' => 'Cancellation / reversal of the invoice', 'other' => 'Other approved adjustment'],
        'debit' => ['additional_charge' => 'Additional charge', 'price_correction' => 'Price correction (under-billed)', 'tax_adjustment' => 'Tax adjustment', 'other' => 'Other approved adjustment'],
    ];
    /** Notes whose lines count against the invoice (drafts are re-checked on submit and post). */
    public const COUNTED = ['pending_approval', 'approved', 'posted'];
    private static bool $listening = false;

    public function __construct(private readonly Database $db)
    {
    }

    public static function registerApprovalListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        ApprovalEngine::onDecision(self::SUBJECT, static function (array $request, string $status): void {
            (new self(App::db()))->applyDecision($request, $status);
        });
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-notes'));
    }

    // ================================================================ reading

    private const SELECT = 'SELECT n.*, o.order_number, o.external_order_id, c.name AS customer_name, c.customer_code, pf.name AS platform_name, sa.name AS account_name, g.gstin,
        i.invoice_number, i.status AS invoice_status, i.grand_total AS invoice_total, rt.return_no, rf.refund_no, s.name AS series_name, u.name AS created_by_name, ap.name AS approved_by_name
        FROM sales_adjustment_notes n JOIN sales_orders o ON o.id = n.order_id JOIN sales_invoices i ON i.id = n.invoice_id LEFT JOIN sales_customers c ON c.id = n.customer_id
        LEFT JOIN ecommerce_platforms pf ON pf.id = n.platform_id LEFT JOIN ecommerce_seller_accounts sa ON sa.id = n.seller_account_id JOIN gst_registrations g ON g.id = n.gst_registration_id
        LEFT JOIN sales_returns rt ON rt.id = n.return_id LEFT JOIN sales_refunds rf ON rf.id = n.refund_id LEFT JOIN sales_adjustment_note_series s ON s.id = n.series_id
        LEFT JOIN users u ON u.id = n.created_by LEFT JOIN users ap ON ap.id = n.approved_by';

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first(self::SELECT . ' WHERE n.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $n = $this->find($id);
        if ($n === null || !App::dataAccess()->canAccess($user, self::MODULE, $id)) {
            throw new HttpException(404, 'Note not found.');
        }
        return $n;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $noteId): array
    {
        return $this->db->select('SELECT * FROM sales_adjustment_note_items WHERE note_id = ? ORDER BY line_no', [$noteId]);
    }

    /** @return array<int, list<array<string, mixed>>> item id => tax rows */
    public function taxes(int $noteId): array
    {
        $out = [];
        foreach ($this->db->select('SELECT t.* FROM sales_adjustment_note_taxes t JOIN sales_adjustment_note_items i ON i.id = t.item_id WHERE i.note_id = ? ORDER BY t.id', [$noteId]) as $t) {
            $out[(int) $t['item_id']][] = $t;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function history(int $noteId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_adjustment_note_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.note_id = ? ORDER BY h.id', [$noteId]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f */
    public function paginate(array $user, array $f, int $page, int $perPage): Paginator
    {
        [$w, $p] = $this->where($user, $f);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_adjustment_notes n JOIN sales_orders o ON o.id = n.order_id JOIN sales_invoices i ON i.id = n.invoice_id WHERE {$w}", $p);
        return new Paginator($this->db->select(self::SELECT . " WHERE {$w} ORDER BY n.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage), $p), $total, $page, $perPage);
    }

    /** Notes of an invoice the user may see. @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function forInvoice(int $invoiceId, array $user): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'n');
        return $this->db->select(self::SELECT . " WHERE n.invoice_id = ? AND {$w} ORDER BY n.id DESC", array_merge([$invoiceId], $p));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public function where(array $user, array $f): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'n');
        $c = [$w];
        if (in_array($f['note_type'] ?? '', ['credit', 'debit'], true)) {
            $c[] = 'n.note_type = ?';
            $p[] = $f['note_type'];
        }
        if (isset(self::STATUSES[$f['status'] ?? ''])) {
            $c[] = 'n.status = ?';
            $p[] = $f['status'];
        }
        foreach (['platform_id', 'seller_account_id', 'gst_registration_id', 'customer_id', 'invoice_id', 'order_id', 'return_id'] as $k) {
            if ((int) ($f[$k] ?? 0) > 0) {
                $c[] = "n.{$k} = ?";
                $p[] = (int) $f[$k];
            }
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (BusinessDate::isValid((string) ($f[$k] ?? ''))) {
                $c[] = "n.note_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $c[] = '(n.note_number LIKE ? OR i.invoice_number LIKE ? OR o.order_number LIKE ?)';
            array_push($p, "%{$q}%", "%{$q}%", "%{$q}%");
        }
        return [implode(' AND ', $c), $p];
    }

    /**
     * What is still on an invoice for a new note: per invoice line the quantity and taxable value not yet credited,
     * charges left and the invoice balance, plus the accepted quantities of a return.
     * @param array<string, mixed> $invoice @return array<string, mixed>
     */
    public function creditable(array $invoice, ?int $exceptNoteId = null, ?array $return = null): array
    {
        $in = "'" . implode("','", self::COUNTED) . "'";
        $ex = $exceptNoteId !== null ? ' AND n.id <> ' . (int) $exceptNoteId : '';
        $done = [];
        foreach ($this->db->select("SELECT ni.invoice_item_id, ni.return_item_id, ni.line_kind, ni.quantity, ni.taxable_value, n.note_type, n.status FROM sales_adjustment_note_items ni
            JOIN sales_adjustment_notes n ON n.id = ni.note_id WHERE n.invoice_id = ? AND n.status IN ({$in}){$ex}", [$invoice['id']]) as $r) {
            $k = $r['invoice_item_id'] !== null ? (int) $r['invoice_item_id'] : 'charges';
            $done[$k] ??= ['credit_qty' => 0, 'credit_value' => 0, 'debit_value' => 0];
            if ($r['note_type'] === 'credit') {
                $done[$k]['credit_value'] += Money::fromDb($r['taxable_value']);
                if ($r['line_kind'] === 'quantity') {
                    $done[$k]['credit_qty'] += Qty::fromDb($r['quantity']);
                    if ($r['return_item_id'] !== null) {
                        $done['ret'][(int) $r['return_item_id']] = ($done['ret'][(int) $r['return_item_id']] ?? 0) + Qty::fromDb($r['quantity']);
                    }
                }
            } elseif ($r['status'] === 'posted') {
                $done[$k]['debit_value'] += Money::fromDb($r['taxable_value']);
            }
        }
        $lines = [];
        foreach ((new InvoiceService($this->db))->items((int) $invoice['id']) as $it) {
            $d = $done[(int) $it['id']] ?? ['credit_qty' => 0, 'credit_value' => 0, 'debit_value' => 0];
            $qty = Qty::fromDb($it['quantity']);
            $taxable = Money::fromDb($it['taxable_value']);
            $lines[(int) $it['id']] = ['item' => $it, 'qty' => $qty, 'taxable' => $taxable, 'tax' => Money::fromDb($it['tax_amount']),
                'credited_qty' => $d['credit_qty'], 'qty_left' => max(0, $qty - $d['credit_qty']), 'credited_value' => $d['credit_value'],
                'value_left' => max(0, $taxable + $d['debit_value'] - $d['credit_value'])];
        }
        $c = $done['charges'] ?? ['credit_qty' => 0, 'credit_value' => 0, 'debit_value' => 0];
        $charges = Money::fromDb($invoice['shipping_charges']) + Money::fromDb($invoice['other_charges']);
        $credited = Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(grand_total), 0) FROM sales_adjustment_notes n WHERE n.invoice_id = ? AND n.note_type = 'credit' AND n.status IN ({$in}){$ex}", [$invoice['id']]));
        $debited = (new RefundBalanceService($this->db))->debitNotes((int) $invoice['id']);
        $returnLines = [];
        if ($return !== null) {
            foreach ((new SalesReturnService($this->db))->items((int) $return['id']) as $ri) {
                $iiId = $ri['invoice_item_id'] !== null ? (int) $ri['invoice_item_id'] : (int) $this->db->scalar('SELECT id FROM sales_invoice_items WHERE invoice_id = ? AND order_item_id = ?', [$invoice['id'], $ri['order_item_id']]);
                $accepted = Qty::fromDb($ri['accepted_quantity']);
                $returnLines[(int) $ri['id']] = ['return_item' => $ri, 'invoice_item_id' => $iiId ?: null, 'accepted' => $accepted, 'credited' => $done['ret'][(int) $ri['id']] ?? 0,
                    'left' => max(0, min($accepted - ($done['ret'][(int) $ri['id']] ?? 0), $lines[$iiId]['qty_left'] ?? 0))];
            }
        }
        return ['lines' => $lines, 'charges_left' => max(0, $charges + $c['debit_value'] - $c['credit_value']), 'invoice_total' => Money::fromDb($invoice['grand_total']),
            'credited' => $credited, 'debited' => $debited, 'balance' => max(0, Money::fromDb($invoice['grand_total']) + $debited - $credited), 'return_lines' => $returnLines];
    }

    // ================================================================ create / edit

    /**
     * Create a draft note. $data: note_date, reason_type, reason, return_id (credit), refund_id (credit), adjustment_reference (debit),
     * items[invoice_item_id] => {quantity} (credit) / {taxable} (value change, excl. tax), charge_amount, charge_description, idempotency_key.
     * @param array<string, mixed> $invoice @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function create(array $invoice, string $type, array $data, array $user): int
    {
        $this->assertCanCreate($type, $user);
        $key = trim((string) ($data['idempotency_key'] ?? ''));
        if ($key !== '' && ($existing = $this->db->scalar('SELECT id FROM sales_adjustment_notes WHERE idempotency_key = ?', [$key]))) {
            return (int) $existing;
        }
        $id = $this->db->transaction(function () use ($invoice, $type, $data, $user, $key): int {
            $this->lockInvoice((int) $invoice['id']);
            [$header, $lines] = $this->validate($invoice, $type, $data, null);
            try {
                $id = $this->db->insert('sales_adjustment_notes', $header + ['status' => 'draft', 'idempotency_key' => $key !== '' ? mb_substr($key, 0, 64) : null,
                    'created_by' => $user['id'], 'updated_by' => $user['id'], 'created_at' => now(), 'updated_at' => now()]);
            } catch (\PDOException $e) {
                throw $this->duplicateReference($e);
            }
            $this->saveLines($id, $lines);
            $this->log($id, 'created', null, 'draft', ucfirst($type) . ' note drafted against invoice ' . $invoice['invoice_number'], $user);
            return $id;
        });
        $n = $this->find($id);
        App::activity()->log("sales.{$type}_note_created", ucfirst($type) . " note draft #{$id} for invoice {$invoice['invoice_number']} (" . Money::format(Money::fromDb($n['grand_total'])) . ')',
            self::SUBJECT, $id, module: self::MODULE, newValues: self::auditView($n), userId: (int) $user['id']);
        return $id;
    }

    /** @param array<string, mixed> $note @param array<string, mixed> $data @param array<string, mixed> $user */
    public function update(array $note, array $data, array $user): void
    {
        if ($note['status'] !== 'draft') {
            throw new DomainRuleException('Only draft notes can be edited. Posted notes are never edited — cancel it and issue a new note.');
        }
        $this->assertCanCreate((string) $note['note_type'], $user);
        $invoice = (new InvoiceService($this->db))->find((int) $note['invoice_id']);
        $this->db->transaction(function () use ($note, $invoice, $data, $user): void {
            $this->lockInvoice((int) $invoice['id']);
            [$header, $lines] = $this->validate($invoice, (string) $note['note_type'], $data, (int) $note['id']);
            try {
                $n = $this->db->execute('UPDATE sales_adjustment_notes SET ' . implode(', ', array_map(static fn (string $k): string => "{$k} = ?", array_keys($header)))
                    . ", updated_by = ?, updated_at = ? WHERE id = ? AND status = 'draft'", array_merge(array_values($header), [$user['id'], now(), $note['id']]));
            } catch (\PDOException $e) {
                throw $this->duplicateReference($e);
            }
            if ($n !== 1) {
                throw new DomainRuleException('This note was changed by someone else. Please refresh.');
            }
            $this->db->execute('DELETE FROM sales_adjustment_note_taxes WHERE item_id IN (SELECT id FROM sales_adjustment_note_items WHERE note_id = ?)', [$note['id']]);
            $this->db->execute('DELETE FROM sales_adjustment_note_items WHERE note_id = ?', [$note['id']]);
            $this->saveLines((int) $note['id'], $lines);
            $this->log((int) $note['id'], 'edited', 'draft', 'draft', 'Draft edited', $user);
        });
        App::activity()->log("sales.{$note['note_type']}_note_updated", 'Edited draft ' . $note['note_type'] . " note #{$note['id']}", self::SUBJECT, (int) $note['id'], module: self::MODULE,
            oldValues: self::auditView($note), newValues: self::auditView($this->find((int) $note['id'])), userId: (int) $user['id']);
    }

    /** @param array<string, mixed> $note @param array<string, mixed> $user */
    public function submit(array $note, array $user): void
    {
        if ($note['status'] !== 'draft') {
            throw new DomainRuleException('Only draft notes can be submitted.');
        }
        $this->assertCanCreate((string) $note['note_type'], $user);
        $this->db->transaction(function () use ($note, $user): void {
            $this->lockInvoice((int) $note['invoice_id']);
            $this->recheck($note);
            $this->guarded($note, 'draft', ['status' => 'pending_approval']);
            $this->log((int) $note['id'], 'submitted', 'draft', 'pending_approval', 'Submitted for approval', $user);
        });
        $type = (string) $note['note_type'];
        try {
            $req = App::approvals()->submit("sales_{$type}_note", self::SUBJECT, (int) $note['id'], Money::toFloat(Money::fromDb($note['grand_total'])),
                ucfirst($type) . ' note for invoice ' . $note['invoice_number'] . ' — ' . Money::format(Money::fromDb($note['grand_total'])), $user, self::MODULE . '.create_' . $type);
        } catch (\Throwable $e) {
            $this->db->execute("UPDATE sales_adjustment_notes SET status = 'draft' WHERE id = ? AND status = 'pending_approval'", [$note['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_adjustment_notes', ['approval_request_id' => (int) $req['id']], ['id' => $note['id']]);
        }
        App::activity()->log("sales.{$type}_note_submitted", 'Submitted ' . $type . " note #{$note['id']}", self::SUBJECT, (int) $note['id'], module: self::MODULE, userId: (int) $user['id']);
    }

    /** @param array<string, mixed> $note @param array<string, mixed> $user */
    public function approve(array $note, array $user, ?string $comment = null): void
    {
        if ($note['status'] !== 'pending_approval' || $note['approval_request_id'] === null) {
            throw new DomainRuleException('Only notes waiting for approval can be approved.');
        }
        App::approvals()->approve((int) $note['approval_request_id'], $user, $comment);
    }

    /** @param array<string, mixed> $note @param array<string, mixed> $user */
    public function reject(array $note, array $user, string $reason): void
    {
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for rejecting the note.');
        }
        if ($note['status'] !== 'pending_approval' || $note['approval_request_id'] === null) {
            throw new DomainRuleException('Only notes waiting for approval can be rejected.');
        }
        App::approvals()->reject((int) $note['approval_request_id'], $user, $reason);
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $note = $this->find((int) $request['subject_id']);
        if ($note === null || $note['status'] !== 'pending_approval') {
            return;
        }
        $last = $this->db->first('SELECT * FROM approval_actions WHERE request_id = ? ORDER BY id DESC LIMIT 1', [$request['id']]);
        $by = $last !== null ? $this->db->first('SELECT * FROM users WHERE id = ?', [$last['acted_by']]) : $this->db->first('SELECT * FROM users WHERE id = ?', [$request['requested_by']]);
        if ($status === 'approved') {
            $this->guarded($note, 'pending_approval', ['status' => 'approved', 'approved_by' => $by['id'] ?? null, 'approved_at' => now(), 'approval_request_id' => null]);
            $this->log((int) $note['id'], 'approved', 'pending_approval', 'approved', $last !== null ? 'Approved' . (!empty($last['comment']) ? ': ' . $last['comment'] : '') : 'Approved (no approval steps apply)', $by);
        } elseif (in_array($status, ['rejected', 'cancelled'], true)) {
            $this->guarded($note, 'pending_approval', ['status' => 'draft', 'approval_request_id' => null]);
            $this->log((int) $note['id'], $status, 'pending_approval', 'draft', ($status === 'rejected' ? 'Rejected: ' : 'Withdrawn: ') . ($last['comment'] ?? '') . ' — back to draft', $by);
        }
    }

    /**
     * Post an approved note: re-check the invoice balance, draw the next number of the GSTIN's credit / debit series
     * and store the PDF, all in one transaction.
     * @param array<string, mixed> $note @param array<string, mixed> $user
     */
    public function post(array $note, array $user): array
    {
        if ($note['status'] === 'posted') {
            throw new DomainRuleException('This note is already posted as ' . $note['note_number'] . '.');
        }
        if ($note['status'] !== 'approved') {
            throw new DomainRuleException('Only approved notes can be posted.');
        }
        $this->assertCanCreate((string) $note['note_type'], $user);
        $this->db->transaction(function () use ($note, $user): void {
            $this->lockInvoice((int) $note['invoice_id']);
            $fresh = $this->find((int) $note['id']);
            if ($fresh['status'] !== 'approved') {
                throw new DomainRuleException('This note was posted or changed by someone else.');
            }
            $this->recheck($fresh);
            $seriesSvc = new NoteSeriesService($this->db);
            $series = $seriesSvc->forRegistration((int) $fresh['gst_registration_id'], (string) $fresh['note_type'])
                ?? throw new DomainRuleException('Set up a ' . $fresh['note_type'] . ' note series for GSTIN ' . $fresh['gstin'] . ' first (Credit & Debit Notes → Note Numbering).');
            [$number, $seq, $fy] = $seriesSvc->next($series, (string) $fresh['note_date']);
            $n = $this->db->execute("UPDATE sales_adjustment_notes SET status = 'posted', series_id = ?, note_number = ?, sequence_no = ?, financial_year = ?, posted_by = ?, posted_at = ?, updated_at = ?
                WHERE id = ? AND status = 'approved'", [$series['id'], $number, $seq, $fy, $user['id'], now(), now(), $note['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This note was posted by someone else.');
            }
            $this->log((int) $note['id'], 'posted', 'approved', 'posted', "Posted as {$number}. The note can no longer be edited.", $user);
            $posted = $this->find((int) $note['id']);
            $stored = self::store()->saveContent($this->renderPdf($posted, false), 'pdf');
            $this->db->update('sales_adjustment_notes', ['pdf_stored_name' => $stored['stored'], 'pdf_sha256' => $stored['sha256']], ['id' => $note['id']]);
            $inv = $this->db->first('SELECT id, status, grand_total, credit_note_reference FROM sales_invoices WHERE id = ?', [$note['invoice_id']]);
            if ($posted['note_type'] === 'credit' && $inv['status'] === 'reversed' && str_starts_with((string) $inv['credit_note_reference'], 'CN-PENDING/')
                && Money::fromDb($posted['grand_total']) >= Money::fromDb($inv['grand_total'])) {
                $this->db->update('sales_invoices', ['credit_note_reference' => $number], ['id' => $inv['id']]);
                (new InvoiceService($this->db))->log((int) $inv['id'], 'credit_note', 'reversed', 'reversed', "Credit note {$number} issued for the reversed invoice.", $user);
            }
        });
        $posted = $this->find((int) $note['id']);
        (new SalesOrderService($this->db))->activityLog((int) $posted['order_id'], $posted['note_type'] . '_note_posted', ucfirst((string) $posted['note_type']) . ' note ' . $posted['note_number']
            . ' posted against invoice ' . $posted['invoice_number'] . ' (' . Money::format(Money::fromDb($posted['grand_total'])) . ')', $user);
        App::activity()->log("sales.{$posted['note_type']}_note_posted", 'Posted ' . $posted['note_type'] . ' note ' . $posted['note_number'], self::SUBJECT, (int) $posted['id'], module: self::MODULE,
            newValues: ['number' => $posted['note_number'], 'invoice' => $posted['invoice_number'], 'total' => $posted['grand_total']], userId: (int) $user['id']);
        return $posted;
    }

    /**
     * Cancel. Drafts / approved notes are simply cancelled; a posted note is cancelled with a reason and keeps its
     * number (never reused). A credit note that a refund pays out cannot be cancelled while that refund is open.
     * @param array<string, mixed> $note @param array<string, mixed> $user
     */
    public function cancel(array $note, array $user, string $reason): void
    {
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessage('reason', 'Give the cancellation reason (at least 5 characters).');
        }
        if (!in_array($note['status'], ['draft', 'approved', 'posted'], true)) {
            throw new DomainRuleException($note['status'] === 'pending_approval' ? 'Reject or withdraw the approval request first.' : 'This note is already cancelled.');
        }
        $in = "'" . implode("','", RefundBalanceService::COUNTED) . "'";
        if ($ref = $this->db->scalar("SELECT refund_no FROM sales_refunds WHERE credit_note_id = ? AND status IN ({$in})", [$note['id']])) {
            throw new DomainRuleException("Refund {$ref} pays out this credit note. Cancel that refund first.");
        }
        $this->db->transaction(function () use ($note, $user, $reason): void {
            $this->guarded($note, (string) $note['status'], ['status' => 'cancelled', 'cancelled_by' => $user['id'], 'cancelled_at' => now(), 'cancel_reason' => mb_substr($reason, 0, 500), 'active_reference_key' => null]);
            $this->log((int) $note['id'], 'cancelled', (string) $note['status'], 'cancelled', 'Cancelled: ' . $reason . ($note['note_number'] ? ' — number ' . $note['note_number'] . ' stays used.' : ''), $user);
        });
        App::activity()->log("sales.{$note['note_type']}_note_cancelled", 'Cancelled ' . $note['note_type'] . ' note ' . ($note['note_number'] ?? '#' . $note['id']), self::SUBJECT, (int) $note['id'],
            module: self::MODULE, oldValues: ['status' => $note['status']], newValues: ['status' => 'cancelled', 'reason' => $reason], userId: (int) $user['id']);
    }

    /** PDF bytes: the stored file of a posted note (checksum verified), or a draft preview. @param array<string, mixed> $note */
    public function pdf(array $note): string
    {
        if ($note['pdf_stored_name'] !== null) {
            $bytes = self::store()->read((string) $note['pdf_stored_name']);
            if (hash('sha256', $bytes) !== $note['pdf_sha256']) {
                throw new DomainRuleException('The stored note PDF does not match its checksum.');
            }
            return $bytes;
        }
        return $this->renderPdf($note, true);
    }

    /** @param array<string, mixed> $n @return array<string, mixed> */
    public static function auditView(array $n): array
    {
        return array_intersect_key($n, array_flip(['note_type', 'note_number', 'invoice_id', 'return_id', 'refund_id', 'note_date', 'reason_type', 'reason', 'adjustment_reference',
            'taxable_total', 'tax_total', 'other_amount', 'grand_total', 'status']));
    }

    // ================================================================ internals

    /** @param array<string, mixed> $invoice @param array<string, mixed> $data @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function validate(array $invoice, string $type, array $data, ?int $noteId): array
    {
        if (!in_array($invoice['status'], ['posted', 'reversed'], true)) {
            throw new DomainRuleException('Credit and debit notes are issued against posted invoices only.');
        }
        $errors = [];
        $date = (string) ($data['note_date'] ?? '') ?: BusinessDate::today();
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $invoice['invoice_date']) {
            $errors['note_date'] = ['The note date must be between the invoice date and today.'];
        }
        $reasonType = (string) ($data['reason_type'] ?? '');
        if (!isset(self::REASONS[$type][$reasonType])) {
            $errors['reason_type'] = ['Choose the reason for the ' . $type . ' note.'];
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) < 5) {
            $errors['reason'] = ['Describe the adjustment (at least 5 characters).'];
        }
        $reference = trim((string) ($data['adjustment_reference'] ?? ''));
        if ($type === 'debit' && $reference === '') {
            $errors['adjustment_reference'] = ['Enter the reference of the adjustment (e.g. the agreement or price-revision number) — one debit note per reference and invoice.'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $return = null;
        if ($type === 'credit' && (int) ($data['return_id'] ?? 0) > 0) {
            $return = $this->db->first('SELECT * FROM sales_returns WHERE id = ? AND order_id = ?', [(int) $data['return_id'], $invoice['order_id']]);
            if ($return === null || !in_array($return['status'], SalesReturnService::INSPECTED, true)) {
                throw ValidationException::withMessage('return_id', 'Choose an inspected return of this order (only accepted quantities are credited).');
            }
        }
        $refundId = $type === 'credit' && (int) ($data['refund_id'] ?? 0) > 0 ? (int) $data['refund_id'] : null;
        if ($refundId !== null && !$this->db->scalar('SELECT 1 FROM sales_refunds WHERE id = ? AND order_id = ?', [$refundId, $invoice['order_id']])) {
            throw ValidationException::withMessage('refund_id', 'The refund must belong to this order.');
        }
        $cr = $this->creditable($invoice, $noteId, $return);
        $itemTaxes = (new InvoiceService($this->db))->itemTaxes((int) $invoice['id']);
        $lines = [];
        $items = (array) ($data['items'] ?? []);
        foreach ($cr['lines'] as $iiId => $l) {
            $it = $l['item'];
            $label = "Line {$it['line_no']}";
            $rawQ = trim((string) ($items[$iiId]['quantity'] ?? ''));
            $rawV = trim((string) ($items[$iiId]['taxable'] ?? ''));
            if ($type === 'credit' && $rawQ !== '' && $rawQ !== '0') {
                $q = Qty::parse($rawQ);
                if ($q === null || $q <= 0) {
                    throw ValidationException::withMessage("items.{$iiId}.quantity", "{$label}: enter a quantity greater than zero.");
                }
                $cap = $l['qty_left'];
                $retItem = null;
                if ($return !== null) {
                    foreach ($cr['return_lines'] as $riId => $rl) {
                        if ($rl['invoice_item_id'] === $iiId) {
                            $retItem = $riId;
                            $cap = min($cap, $rl['left']);
                        }
                    }
                    if ($retItem === null) {
                        throw ValidationException::withMessage("items.{$iiId}.quantity", "{$label}: this line is not part of return {$return['return_no']}.");
                    }
                }
                if ($q > $cap) {
                    throw ValidationException::withMessage("items.{$iiId}.quantity", "{$label}: at most " . Qty::format($cap) . ' can be credited' . ($return !== null ? ' (accepted in the return and not yet credited)' : ' (invoiced and not yet credited)') . '.');
                }
                $line = ['taxable' => $l['taxable'], 'tax' => $l['tax'], 'qty' => $l['qty']];
                $v = RefundBalanceService::portion($line, $l['credited_qty'], $q);
                if ($v['taxable'] > $l['value_left']) {
                    throw ValidationException::withMessage("items.{$iiId}.quantity", "{$label}: the line's remaining value is " . Money::format($l['value_left']) . ' after earlier credit notes.');
                }
                $taxes = [];
                foreach ($itemTaxes[$iiId] ?? [] as $t) {
                    $total = Money::fromDb($t['amount']);
                    $qty = max(1, $l['qty']);
                    $taxes[] = ['tax_type' => $t['tax_type'], 'rate' => (string) $t['rate'], 'taxable' => $v['taxable'],
                        'amount' => (int) round($total * ($l['credited_qty'] + $q) / $qty) - (int) round($total * $l['credited_qty'] / $qty)];
                }
                $lines[] = $this->noteLine('quantity', $it, $q, $v['taxable'], $taxes, $retItem !== null ? $retItem : null);
            } elseif ($rawV !== '' && $rawV !== '0') {
                $taxable = SalesRefundService::money($rawV, "items.{$iiId}.taxable", $label);
                if ($taxable <= 0) {
                    throw ValidationException::withMessage("items.{$iiId}.taxable", "{$label}: enter a value greater than zero.");
                }
                if ($type === 'credit' && $taxable > $l['value_left']) {
                    throw ValidationException::withMessage("items.{$iiId}.taxable", "{$label}: at most " . Money::format($l['value_left']) . ' of taxable value is left on this line.');
                }
                $taxes = [];
                foreach ($itemTaxes[$iiId] ?? [] as $t) {
                    $taxes[] = ['tax_type' => $t['tax_type'], 'rate' => (string) $t['rate'], 'taxable' => $taxable, 'amount' => (int) round($taxable * (float) $t['rate'] / 100)];
                }
                $lines[] = $this->noteLine('value', $it, 0, $taxable, $taxes, null);
            }
        }
        $charge = trim((string) ($data['charge_amount'] ?? ''));
        if ($charge !== '' && ($c = SalesRefundService::money($charge, 'charge_amount', 'Charges')) > 0) {
            if ($type === 'credit' && $c > $cr['charges_left']) {
                throw ValidationException::withMessage('charge_amount', 'At most ' . Money::format($cr['charges_left']) . ' of shipping and other charges can be credited.');
            }
            $desc = trim((string) ($data['charge_description'] ?? '')) ?: ($type === 'credit' ? 'Shipping and other charges' : 'Additional charge');
            $lines[] = ['line_kind' => 'charge', 'invoice_item_id' => null, 'return_item_id' => null, 'product_id' => null, 'sku' => null, 'description' => mb_substr($desc, 0, 255), 'hsn_code' => null,
                'unit' => null, 'quantity' => 0, 'unit_price' => 0, 'taxable' => $c, 'tax_rate' => '0', 'tax' => 0, 'total' => $c, 'taxes' => []];
        }
        if ($lines === []) {
            throw ValidationException::withMessage('items', 'Enter at least one quantity, value or charge.');
        }
        $t = ['taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0, 'other' => 0];
        foreach ($lines as $l) {
            if ($l['line_kind'] === 'charge') {
                $t['other'] += $l['total'];
                continue;
            }
            $t['taxable'] += $l['taxable'];
            foreach ($l['taxes'] as $x) {
                $t[$x['tax_type']] += $x['amount'];
            }
        }
        $tax = $t['cgst'] + $t['sgst'] + $t['igst'] + $t['cess'];
        $grand = $t['taxable'] + $tax + $t['other'];
        if ($type === 'credit' && $grand > $cr['balance']) {
            throw ValidationException::withMessage('items', 'The credit note of ' . Money::format($grand) . ' is more than what is left on the invoice (' . Money::format($cr['balance']) . ').');
        }
        $order = $this->db->first('SELECT * FROM sales_orders WHERE id = ?', [$invoice['order_id']]);
        $header = ['note_type' => $type, 'gst_registration_id' => (int) $invoice['gst_registration_id'], 'invoice_id' => (int) $invoice['id'], 'order_id' => (int) $invoice['order_id'],
            'return_id' => $return !== null ? (int) $return['id'] : null, 'refund_id' => $refundId, 'customer_id' => $invoice['customer_id'], 'platform_id' => $invoice['platform_id'],
            'seller_account_id' => $invoice['seller_account_id'] ?? $order['seller_account_id'], 'note_date' => $date, 'reason_type' => $reasonType, 'reason' => mb_substr($reason, 0, 500),
            'adjustment_reference' => $reference !== '' ? mb_substr($reference, 0, 60) : null,
            'active_reference_key' => $type === 'debit' ? $invoice['id'] . ':' . mb_strtolower(mb_substr($reference, 0, 60)) : null,
            'original_invoice_number' => (string) $invoice['invoice_number'], 'original_invoice_date' => $invoice['invoice_date'],
            'supplier_snapshot' => $invoice['supplier_snapshot'], 'customer_snapshot' => $invoice['customer_snapshot'], 'billing_snapshot' => $invoice['billing_snapshot'],
            'place_of_supply_state_id' => $invoice['place_of_supply_state_id'], 'place_of_supply' => $invoice['place_of_supply'], 'supply_type' => $invoice['supply_type'], 'currency' => $invoice['currency'],
            'taxable_total' => Money::toDb($t['taxable']), 'cgst_total' => Money::toDb($t['cgst']), 'sgst_total' => Money::toDb($t['sgst']), 'igst_total' => Money::toDb($t['igst']),
            'cess_total' => Money::toDb($t['cess']), 'tax_total' => Money::toDb($tax), 'other_amount' => Money::toDb($t['other']), 'grand_total' => Money::toDb($grand)];
        return [$header, $lines];
    }

    /** @param array<string, mixed> $it @param list<array<string, mixed>> $taxes @return array<string, mixed> */
    private function noteLine(string $kind, array $it, int $q, int $taxable, array $taxes, ?int $returnItemId): array
    {
        $tax = array_sum(array_column($taxes, 'amount'));
        return ['line_kind' => $kind, 'invoice_item_id' => (int) $it['id'], 'return_item_id' => $returnItemId, 'product_id' => $it['product_id'], 'sku' => $it['sku'],
            'description' => $it['product_name'] . ($kind === 'value' ? ' — value adjustment' : ''), 'hsn_code' => $it['hsn_code'], 'unit' => $it['unit'], 'quantity' => $q,
            'unit_price' => $kind === 'quantity' ? Money::fromDb($it['unit_price']) : 0, 'taxable' => $taxable, 'tax_rate' => (string) $it['tax_rate'], 'tax' => $tax,
            'total' => $taxable + $tax, 'taxes' => $taxes];
    }

    /** @param list<array<string, mixed>> $lines */
    private function saveLines(int $noteId, array $lines): void
    {
        foreach (array_values($lines) as $i => $l) {
            $itemId = $this->db->insert('sales_adjustment_note_items', ['note_id' => $noteId, 'line_no' => $i + 1, 'line_kind' => $l['line_kind'], 'invoice_item_id' => $l['invoice_item_id'],
                'return_item_id' => $l['return_item_id'], 'product_id' => $l['product_id'], 'sku' => $l['sku'], 'description' => $l['description'], 'hsn_code' => $l['hsn_code'], 'unit' => $l['unit'],
                'quantity' => Qty::toDb((int) $l['quantity']), 'unit_price' => Money::toDb((int) $l['unit_price']), 'taxable_value' => Money::toDb($l['taxable']), 'tax_rate' => $l['tax_rate'],
                'tax_amount' => Money::toDb($l['tax']), 'line_total' => Money::toDb($l['total'])]);
            foreach ($l['taxes'] as $t) {
                $this->db->insert('sales_adjustment_note_taxes', ['item_id' => $itemId, 'tax_type' => $t['tax_type'], 'rate' => $t['rate'], 'taxable_value' => Money::toDb($t['taxable']), 'amount' => Money::toDb($t['amount'])]);
            }
        }
    }

    /** Re-check stored lines against the invoice (another note may have been posted meanwhile). @param array<string, mixed> $note */
    private function recheck(array $note): void
    {
        $invoice = (new InvoiceService($this->db))->find((int) $note['invoice_id']);
        if (!in_array($invoice['status'], ['posted', 'reversed'], true)) {
            throw new DomainRuleException('The invoice is no longer posted.');
        }
        if ($note['note_type'] !== 'credit') {
            return;
        }
        $return = $note['return_id'] !== null ? $this->db->first('SELECT * FROM sales_returns WHERE id = ?', [$note['return_id']]) : null;
        $cr = $this->creditable($invoice, (int) $note['id'], $return);
        $charges = 0;
        foreach ($this->items((int) $note['id']) as $it) {
            if ($it['line_kind'] === 'charge') {
                $charges += Money::fromDb($it['taxable_value']);
                continue;
            }
            $l = $cr['lines'][(int) $it['invoice_item_id']] ?? null;
            if ($l === null || Money::fromDb($it['taxable_value']) > $l['value_left'] || ($it['line_kind'] === 'quantity' && Qty::fromDb($it['quantity']) > $l['qty_left'])) {
                throw new DomainRuleException("Line {$it['line_no']} is now more than what is left on the invoice — another credit note covers part of it.");
            }
            if ($it['return_item_id'] !== null && Qty::fromDb($it['quantity']) > ($cr['return_lines'][(int) $it['return_item_id']]['left'] ?? 0)) {
                throw new DomainRuleException("Line {$it['line_no']} is now more than the accepted, uncredited return quantity.");
            }
        }
        if ($charges > $cr['charges_left'] || Money::fromDb($note['grand_total']) > $cr['balance']) {
            throw new DomainRuleException('The credit note is now more than what is left on the invoice (' . Money::format($cr['balance']) . ').');
        }
    }

    /** @param array<string, mixed> $note */
    private function renderPdf(array $note, bool $draft): string
    {
        $credit = $note['note_type'] === 'credit';
        $inv = $note + ['invoice_number' => $note['note_number'], 'invoice_date' => $note['note_date'], 'shipping_snapshot' => null, 'shipping_charges' => $note['other_amount'],
            'other_charges' => '0.00', 'round_off' => '0.00', 'terms' => 'Reason: ' . (self::REASONS[$note['note_type']][$note['reason_type']] ?? $note['reason_type']) . ' — ' . $note['reason']];
        $inv['invoice_number'] = $note['note_number'];
        $items = [];
        foreach ($this->items((int) $note['id']) as $it) {
            $items[] = $it + ['product_name' => $it['description'], 'discount_amount' => '0.00', 'tax_applicability' => 'taxable'];
        }
        $tpl = (new InvoiceService($this->db))->template((new InvoiceService($this->db))->find((int) $note['invoice_id']));
        $tpl['title'] = $credit ? 'Credit Note' : 'Debit Note';
        $tpl['bank'] = null;
        $tpl['header_note'] = 'Issued against invoice ' . $note['original_invoice_number'];
        $tpl['labels'] = ['number' => $credit ? 'Credit note No.' : 'Debit note No.', 'date' => 'Note date', 'total' => ($credit ? 'Credit' : 'Debit') . ' note total (Rs.)',
            'doc' => $credit ? 'Credit note' : 'Debit note', 'draft' => 'DRAFT - NOT A VALID ' . ($credit ? 'CREDIT' : 'DEBIT') . ' NOTE'];
        $tpl['extra_rows'] = array_values(array_filter([['Original invoice', $note['original_invoice_number'] . ' dated ' . date('d-m-Y', strtotime((string) $note['original_invoice_date']))],
            $note['adjustment_reference'] ? ['Adjustment reference', (string) $note['adjustment_reference']] : null]));
        return (new InvoicePdf())->render($inv, $items, $this->taxes((int) $note['id']), $tpl, $draft);
    }

    /** @param array<string, mixed> $user */
    private function assertCanCreate(string $type, array $user): void
    {
        if (!in_array($type, ['credit', 'debit'], true)) {
            throw new DomainRuleException('Unknown note type.');
        }
        if (!App::gate()->allows($user, self::MODULE . '.create_' . $type)) {
            throw new \App\Exceptions\AuthorizationException(self::MODULE . '.create_' . $type, 'You may not create or post ' . $type . ' notes.');
        }
    }

    private function duplicateReference(\PDOException $e): \Throwable
    {
        return str_contains($e->getMessage(), 'active_reference_key') || str_contains($e->getMessage(), 'ux_sales_note_active_ref')
            ? ValidationException::withMessage('adjustment_reference', 'A debit note with this reference already exists for this invoice — the same adjustment cannot be billed twice.')
            : $e;
    }

    /** @param array<string, mixed> $note @param array<string, mixed> $set */
    private function guarded(array $note, string $from, array $set): void
    {
        $n = $this->db->execute('UPDATE sales_adjustment_notes SET ' . implode(', ', array_map(static fn (string $k): string => "{$k} = ?", array_keys($set))) . ', updated_at = ? WHERE id = ? AND status = ?',
            array_merge(array_values($set), [now(), $note['id'], $from]));
        if ($n !== 1) {
            throw new DomainRuleException('This note was changed by someone else. Please refresh.');
        }
    }

    private function lockInvoice(int $invoiceId): void
    {
        $this->db->execute('UPDATE sales_invoices SET updated_at = updated_at WHERE id = ?', [$invoiceId]);
    }

    /** @param array<string, mixed>|null $user */
    public function log(int $noteId, string $event, ?string $from, ?string $to, string $description, ?array $user): void
    {
        $this->db->insert('sales_adjustment_note_history', ['note_id' => $noteId, 'event' => $event, 'from_status' => $from, 'to_status' => $to, 'description' => mb_substr($description, 0, 500),
            'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }
}
