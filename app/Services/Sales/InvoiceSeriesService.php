<?php

declare(strict_types=1);

namespace App\Services\Sales;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;

/**
 * Invoice series and numbering. Every GST registration has its own series (never one global sequence); a series
 * numbers per financial year (April–March) or continuously. Numbers are drawn inside the posting transaction with
 * an atomic counter update (row lock on MySQL, write lock on SQLite), so concurrent postings can never get the
 * same number, and a posted number is never reused — cancelled and reversed invoices keep theirs.
 *
 * Invoice numbers follow the GST rule: at most 16 characters of letters, digits, "-" and "/". Changing a series
 * that already numbered invoices waits for the numbering approval workflow.
 */
final class InvoiceSeriesService
{
    public const SUBJECT = 'sales_invoice_series';
    public const DOCUMENT_TYPES = ['tax_invoice' => 'Tax invoice', 'bill_of_supply' => 'Bill of supply'];
    public const RESET = ['financial_year' => 'Restart every financial year (1 April)', 'never' => 'Never restart'];
    private const KEY_FIELDS = ['prefix', 'suffix', 'number_padding', 'reset_policy', 'start_number', 'document_type'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Registered once per process, even when the approval engine is rebuilt. */
    private static bool $listening = false;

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

    /** Financial year label of a date, e.g. 2026-11-30 → 2026-27, 2027-02-10 → 2026-27. */
    public static function financialYear(string $date): string
    {
        $y = (int) substr($date, 0, 4);
        $m = (int) substr($date, 5, 2);
        $start = $m >= 4 ? $y : $y - 1;
        return $start . '-' . substr((string) ($start + 1), 2);
    }

    /** @param array<string, mixed> $series */
    public static function format(array $series, string $financialYear, int $n): string
    {
        $fy2 = substr($financialYear, 2, 2) . substr($financialYear, 5, 2);
        $prefix = str_replace(['{FY}', '{FY2}'], [$financialYear, $fy2], (string) $series['prefix']);
        return $prefix . str_pad((string) $n, max(1, (int) $series['number_padding']), '0', STR_PAD_LEFT) . (string) $series['suffix'];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT s.*, g.gstin, g.legal_name, g.trade_name FROM sales_invoice_series s JOIN gst_registrations g ON g.id = s.gst_registration_id WHERE s.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $gstId = null): array
    {
        return $this->db->select('SELECT s.*, g.gstin, g.legal_name, g.trade_name,
                (SELECT COUNT(*) FROM sales_invoices i WHERE i.series_id = s.id AND i.invoice_number IS NOT NULL) AS numbered,
                (SELECT MAX(c.last_number) FROM sales_invoice_series_counters c WHERE c.series_id = s.id) AS last_number
            FROM sales_invoice_series s JOIN gst_registrations g ON g.id = s.gst_registration_id' . ($gstId !== null ? ' WHERE s.gst_registration_id = ?' : '')
            . ' ORDER BY g.gstin, s.is_default DESC, s.name', $gstId !== null ? [$gstId] : []);
    }

    /** Active series usable for a GST registration, default first. @return list<array<string, mixed>> */
    public function forRegistration(int $gstId): array
    {
        return $this->db->select("SELECT * FROM sales_invoice_series WHERE gst_registration_id = ? AND status = 'active' ORDER BY is_default DESC, name", [$gstId]);
    }

    /** @return list<array<string, mixed>> */
    public function history(int $seriesId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_invoice_series_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.series_id = ? ORDER BY h.id DESC', [$seriesId]);
    }

    /** @return list<array<string, mixed>> */
    public function counters(int $seriesId): array
    {
        return $this->db->select('SELECT * FROM sales_invoice_series_counters WHERE series_id = ? ORDER BY period DESC', [$seriesId]);
    }

    /** Preview of the next number for a date (does not reserve it). @param array<string, mixed> $series */
    public function preview(array $series, string $date): string
    {
        $period = $series['reset_policy'] === 'never' ? 'ALL' : self::financialYear($date);
        $last = (int) ($this->db->scalar('SELECT last_number FROM sales_invoice_series_counters WHERE series_id = ? AND period = ?', [$series['id'], $period]) ?? 0);
        return self::format($series, self::financialYear($date), max($last + 1, (int) $series['start_number']));
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function create(array $data, array $actor): int
    {
        $v = $this->validate($data, null);
        $id = $this->db->transaction(function () use ($v, $actor): int {
            if ($v['is_default']) {
                $this->db->execute('UPDATE sales_invoice_series SET is_default = 0 WHERE gst_registration_id = ? AND document_type = ?', [$v['gst_registration_id'], $v['document_type']]);
            }
            $id = $this->db->insert('sales_invoice_series', $v + ['status' => 'active', 'created_by' => $actor['id'] ?? null, 'updated_by' => $actor['id'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
            $this->log($id, 'created', null, $v, null, $actor);
            return $id;
        });
        App::activity()->log('sales.invoice_series_created', 'Created invoice series ' . $v['name'], 'sales_invoice_series', $id, module: 'sales_invoices', newValues: $v);
        return $id;
    }

    /**
     * Change a series. Name, default and status change at once; numbering fields of a series that already numbered
     * invoices wait for the numbering approval. @param array<string, mixed> $series @param array<string, mixed> $data @param array<string, mixed> $actor
     */
    public function update(array $series, array $data, array $actor): string
    {
        if ($series['pending_change'] !== null) {
            throw new DomainRuleException('A numbering change for this series is waiting for approval.');
        }
        $v = $this->validate($data + ['gst_registration_id' => $series['gst_registration_id']], $series);
        $status = in_array($data['status'] ?? $series['status'], ['active', 'inactive'], true) ? (string) ($data['status'] ?? $series['status']) : 'active';
        $key = array_intersect_key($v, array_flip(self::KEY_FIELDS));
        $changedKey = array_filter($key, static fn ($val, $k) => (string) $val !== (string) $series[$k], ARRAY_FILTER_USE_BOTH);
        $used = (bool) $this->db->scalar('SELECT 1 FROM sales_invoices WHERE series_id = ? AND invoice_number IS NOT NULL', [$series['id']]);
        $direct = ['name' => $v['name'], 'is_default' => $v['is_default'], 'status' => $status];
        $this->db->transaction(function () use ($series, $direct, $changedKey, $used, $actor): void {
            if ($direct['is_default']) {
                $this->db->execute('UPDATE sales_invoice_series SET is_default = 0 WHERE gst_registration_id = ? AND document_type = ? AND id <> ?', [$series['gst_registration_id'], $series['document_type'], $series['id']]);
            }
            $this->db->update('sales_invoice_series', $direct + ($used ? [] : $changedKey) + ['updated_by' => $actor['id'] ?? null, 'updated_at' => now()], ['id' => $series['id']]);
            $old = array_intersect_key($series, $direct + ($used ? [] : $changedKey));
            $this->log((int) $series['id'], 'updated', $old, $direct + ($used ? [] : $changedKey), null, $actor);
        });
        if ($changedKey === [] || !$used) {
            App::activity()->log('sales.invoice_series_updated', 'Updated invoice series ' . $v['name'], 'sales_invoice_series', (int) $series['id'], module: 'sales_invoices', newValues: $direct + $changedKey);
            return 'saved';
        }
        $reason = trim((string) ($data['change_reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessage('change_reason', 'This series already numbered invoices — say why the numbering changes.');
        }
        $this->db->update('sales_invoice_series', ['pending_change' => json_encode($changedKey + ['_reason' => $reason, '_by' => (int) $actor['id']])], ['id' => $series['id']]);
        $this->log((int) $series['id'], 'change_requested', array_intersect_key($series, $changedKey), $changedKey, $reason, $actor);
        try {
            $req = App::approvals()->submit('sales_invoice_numbering', self::SUBJECT, (int) $series['id'], 0.0, 'Change invoice numbering of ' . $series['name'], $actor, 'sales_invoices.manage_numbering');
        } catch (\Throwable $e) {
            $this->db->update('sales_invoice_series', ['pending_change' => null], ['id' => $series['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('sales_invoice_series', ['approval_request_id' => (int) $req['id']], ['id' => $series['id']]);
            return 'pending';
        }
        return 'saved';
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $series = $this->find((int) $request['subject_id']);
        if ($series === null || $series['pending_change'] === null || !in_array($status, ['approved', 'rejected', 'cancelled'], true)) {
            return;
        }
        $change = (array) json_decode((string) $series['pending_change'], true);
        $actor = ['id' => (int) ($change['_by'] ?? $request['requested_by'])];
        $data = array_intersect_key($change, array_flip(self::KEY_FIELDS));
        if ($status === 'approved') {
            $this->db->update('sales_invoice_series', $data + ['pending_change' => null, 'approval_request_id' => null, 'updated_at' => now()], ['id' => $series['id']]);
            $this->log((int) $series['id'], 'change_approved', array_intersect_key($series, $data), $data, (string) ($change['_reason'] ?? ''), $actor);
            App::activity()->log('sales.invoice_series_numbering_changed', 'Numbering of invoice series ' . $series['name'] . ' changed after approval', 'sales_invoice_series', (int) $series['id'], module: 'sales_invoices', newValues: $data);
        } else {
            $this->db->update('sales_invoice_series', ['pending_change' => null, 'approval_request_id' => null], ['id' => $series['id']]);
            $this->log((int) $series['id'], $status === 'rejected' ? 'change_rejected' : 'change_withdrawn', null, null, null, $actor);
        }
    }

    /**
     * Draw the next number. Must run inside the posting transaction: the counter update locks the counter row, so a
     * concurrent posting waits and then gets the following number. @param array<string, mixed> $series
     * @return array{0: string, 1: int, 2: string} number, sequence, financial year
     */
    public function next(array $series, string $invoiceDate): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Invoice numbers are drawn inside the posting transaction only.');
        }
        $fy = self::financialYear($invoiceDate);
        $period = $series['reset_policy'] === 'never' ? 'ALL' : $fy;
        $start = max(1, (int) $series['start_number']);
        if ($this->db->execute('UPDATE sales_invoice_series_counters SET last_number = last_number + 1, updated_at = ? WHERE series_id = ? AND period = ?', [now(), $series['id'], $period]) === 0) {
            try {
                $this->db->insert('sales_invoice_series_counters', ['series_id' => $series['id'], 'period' => $period, 'last_number' => $start, 'created_at' => now(), 'updated_at' => now()]);
            } catch (\PDOException) {
                $this->db->execute('UPDATE sales_invoice_series_counters SET last_number = last_number + 1, updated_at = ? WHERE series_id = ? AND period = ?', [now(), $series['id'], $period]);
            }
        }
        $n = (int) $this->db->scalar('SELECT last_number FROM sales_invoice_series_counters WHERE series_id = ? AND period = ?', [$series['id'], $period]);
        if ($n < $start) {
            $this->db->execute('UPDATE sales_invoice_series_counters SET last_number = ? WHERE series_id = ? AND period = ?', [$start, $series['id'], $period]);
            $n = $start;
        }
        $number = self::format($series, $fy, $n);
        if ($this->db->scalar('SELECT 1 FROM sales_invoices WHERE gst_registration_id = ? AND invoice_number = ?', [$series['gst_registration_id'], $number])) {
            throw new DomainRuleException("Invoice number {$number} already exists for this GSTIN. Check the series prefix and start number.");
        }
        return [$number, $n, $fy];
    }

    // ---------------------------------------------------------------- internals

    /** @param array<string, mixed> $data @param array<string, mixed>|null $series @return array<string, mixed> */
    private function validate(array $data, ?array $series): array
    {
        $gst = (int) ($data['gst_registration_id'] ?? 0);
        if (!$this->db->scalar("SELECT 1 FROM gst_registrations WHERE id = ? AND is_archived = 0", [$gst])) {
            throw ValidationException::withMessage('gst_registration_id', 'Choose the GST registration this series belongs to.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Name the series.');
        }
        $type = (string) ($data['document_type'] ?? $series['document_type'] ?? 'tax_invoice');
        if (!isset(self::DOCUMENT_TYPES[$type])) {
            throw ValidationException::withMessage('document_type', 'Choose the document type.');
        }
        $prefix = strtoupper(trim((string) ($data['prefix'] ?? '')));
        $suffix = strtoupper(trim((string) ($data['suffix'] ?? '')));
        if (!preg_match('#^([A-Z0-9/-]|\{FY\}|\{FY2\})*$#', $prefix)) {
            throw ValidationException::withMessage('prefix', 'Use letters, digits, "-", "/" and {FY} or {FY2} only.');
        }
        if (!preg_match('#^[A-Z0-9/-]*$#', $suffix)) {
            throw ValidationException::withMessage('suffix', 'Use letters, digits, "-" and "/" only.');
        }
        $pad = (int) ($data['number_padding'] ?? 4);
        if ($pad < 1 || $pad > 8) {
            throw ValidationException::withMessage('number_padding', 'Use 1 to 8 digits.');
        }
        $reset = (string) ($data['reset_policy'] ?? 'financial_year');
        if (!isset(self::RESET[$reset])) {
            throw ValidationException::withMessage('reset_policy', 'Choose when numbering restarts.');
        }
        $start = (int) ($data['start_number'] ?? 1);
        if ($start < 1 || $start > 99999999) {
            throw ValidationException::withMessage('start_number', 'Start at 1 or more.');
        }
        $sample = self::format(['prefix' => $prefix, 'suffix' => $suffix, 'number_padding' => $pad], '2026-27', max($start, 10 ** ($pad - 1) > 0 ? $start : 1));
        $longest = self::format(['prefix' => $prefix, 'suffix' => $suffix, 'number_padding' => $pad], '2026-27', max($start, (int) str_repeat('9', $pad)));
        if (strlen($longest) > 16) {
            throw ValidationException::withMessage('prefix', 'Invoice numbers may have at most 16 characters (GST rule). "' . $longest . '" is ' . strlen($longest) . ' long — shorten the prefix, suffix or digits.');
        }
        unset($sample);
        return ['gst_registration_id' => $gst, 'name' => mb_substr($name, 0, 100), 'document_type' => $type, 'prefix' => $prefix, 'suffix' => $suffix, 'number_padding' => $pad,
            'reset_policy' => $reset, 'start_number' => $start, 'is_default' => !empty($data['is_default']) ? 1 : 0];
    }

    /** @param array<string, mixed>|null $old @param array<string, mixed>|null $new @param array<string, mixed>|null $actor */
    private function log(int $seriesId, string $event, ?array $old, ?array $new, ?string $note, ?array $actor): void
    {
        $this->db->insert('sales_invoice_series_history', ['series_id' => $seriesId, 'event' => $event, 'old_values' => $old !== null ? json_encode($old) : null,
            'new_values' => $new !== null ? json_encode($new) : null, 'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'user_id' => $actor['id'] ?? null, 'created_at' => now()]);
    }
}
