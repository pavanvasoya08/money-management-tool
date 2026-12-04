<?php

declare(strict_types=1);

namespace App\Services\Sales\Notes;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Sales\InvoiceSeriesService;

/**
 * Phase 10B — credit / debit note numbering per GST registration, note type and financial year.
 *
 * Numbers follow the invoice rules (≤ 16 characters of letters, digits, "-" and "/"; {FY} / {FY2} tokens) and are
 * drawn only inside the posting transaction from an atomic counter row, so two notes posted at the same moment can
 * never get the same number, and a cancelled note's number is never reused. A number must not clash with an
 * invoice or another note of the same GSTIN. Series that have numbered notes keep their prefix, suffix, digits and
 * reset rule — create a new series instead.
 */
final class NoteSeriesService
{
    public const TYPES = ['credit' => 'Credit note', 'debit' => 'Debit note'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT s.*, g.gstin, g.legal_name, g.trade_name, (SELECT COUNT(*) FROM sales_adjustment_notes n WHERE n.series_id = s.id AND n.note_number IS NOT NULL) AS used
            FROM sales_adjustment_note_series s JOIN gst_registrations g ON g.id = s.gst_registration_id WHERE s.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function list(?int $gstId = null): array
    {
        $sql = 'SELECT s.*, g.gstin, g.legal_name, g.trade_name, (SELECT COUNT(*) FROM sales_adjustment_notes n WHERE n.series_id = s.id AND n.note_number IS NOT NULL) AS used,
            (SELECT MAX(c.last_number) FROM sales_adjustment_note_series_counters c WHERE c.series_id = s.id) AS last_number
            FROM sales_adjustment_note_series s JOIN gst_registrations g ON g.id = s.gst_registration_id';
        return $gstId !== null ? $this->db->select($sql . ' WHERE s.gst_registration_id = ? ORDER BY s.note_type, s.id', [$gstId]) : $this->db->select($sql . ' ORDER BY g.gstin, s.note_type, s.id');
    }

    /** The series a new note of this type uses: the default active series of the GSTIN, else its first active one. @return array<string, mixed>|null */
    public function forRegistration(int $gstId, string $type): ?array
    {
        return $this->db->first("SELECT * FROM sales_adjustment_note_series WHERE gst_registration_id = ? AND note_type = ? AND status = 'active' ORDER BY is_default DESC, id LIMIT 1", [$gstId, $type]);
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function create(array $data, array $actor): int
    {
        $clean = $this->validate($data, null);
        $id = $this->db->transaction(function (Database $db) use ($clean, $actor): int {
            if ($clean['is_default']) {
                $db->execute('UPDATE sales_adjustment_note_series SET is_default = 0 WHERE gst_registration_id = ? AND note_type = ?', [$clean['gst_registration_id'], $clean['note_type']]);
            }
            return $db->insert('sales_adjustment_note_series', $clean + ['status' => 'active', 'created_by' => $actor['id'], 'updated_by' => $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
        });
        App::activity()->log('sales.note_series_created', ucfirst($clean['note_type']) . " note series \"{$clean['name']}\" created", 'sales_note_series', $id, module: AdjustmentNoteService::MODULE, newValues: $clean);
        return $id;
    }

    /** @param array<string, mixed> $series @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function update(array $series, array $data, array $actor): void
    {
        $clean = $this->validate($data + ['gst_registration_id' => $series['gst_registration_id'], 'note_type' => $series['note_type']], $series);
        if ((int) $series['used'] > 0) {
            foreach (['prefix', 'suffix', 'number_padding', 'reset_policy', 'start_number', 'note_type', 'gst_registration_id'] as $k) {
                if ((string) $clean[$k] !== (string) $series[$k]) {
                    throw new DomainRuleException('This series has numbered notes, so its numbering cannot change. Create a new series and make it the default.');
                }
            }
        }
        $status = in_array($data['status'] ?? $series['status'], ['active', 'inactive'], true) ? (string) ($data['status'] ?? $series['status']) : 'active';
        $this->db->transaction(function (Database $db) use ($series, $clean, $status, $actor): void {
            if ($clean['is_default']) {
                $db->execute('UPDATE sales_adjustment_note_series SET is_default = 0 WHERE gst_registration_id = ? AND note_type = ? AND id <> ?', [$series['gst_registration_id'], $series['note_type'], $series['id']]);
            }
            $db->update('sales_adjustment_note_series', $clean + ['status' => $status, 'updated_by' => $actor['id'], 'updated_at' => now()], ['id' => $series['id']]);
        });
        App::activity()->log('sales.note_series_updated', "Note series \"{$series['name']}\" updated", 'sales_note_series', (int) $series['id'], module: AdjustmentNoteService::MODULE,
            oldValues: array_intersect_key($series, $clean + ['status' => 1]), newValues: $clean + ['status' => $status]);
    }

    /**
     * Draw the next number. Must run inside the posting transaction: the counter row is incremented atomically
     * (UPDATE … SET last_number = last_number + 1), which also serialises concurrent posts on that row.
     * @param array<string, mixed> $series @return array{0: string, 1: int, 2: string}
     */
    public function next(array $series, string $date): array
    {
        if (!$this->db->inTransaction()) {
            throw new \LogicException('Note numbers are drawn inside the posting transaction only.');
        }
        $fy = InvoiceSeriesService::financialYear($date);
        $period = $series['reset_policy'] === 'never' ? 'ALL' : $fy;
        $start = max(1, (int) $series['start_number']);
        if ($this->db->execute('UPDATE sales_adjustment_note_series_counters SET last_number = last_number + 1, updated_at = ? WHERE series_id = ? AND period = ?', [now(), $series['id'], $period]) === 0) {
            try {
                $this->db->insert('sales_adjustment_note_series_counters', ['series_id' => $series['id'], 'period' => $period, 'last_number' => $start, 'created_at' => now(), 'updated_at' => now()]);
            } catch (\PDOException) {
                $this->db->execute('UPDATE sales_adjustment_note_series_counters SET last_number = last_number + 1, updated_at = ? WHERE series_id = ? AND period = ?', [now(), $series['id'], $period]);
            }
        }
        $n = (int) $this->db->scalar('SELECT last_number FROM sales_adjustment_note_series_counters WHERE series_id = ? AND period = ?', [$series['id'], $period]);
        if ($n < $start) {
            $this->db->execute('UPDATE sales_adjustment_note_series_counters SET last_number = ? WHERE series_id = ? AND period = ?', [$start, $series['id'], $period]);
            $n = $start;
        }
        $number = InvoiceSeriesService::format($series, $fy, $n);
        $gst = (int) $series['gst_registration_id'];
        if ($this->db->scalar('SELECT 1 FROM sales_adjustment_notes WHERE gst_registration_id = ? AND note_number = ?', [$gst, $number])
            || $this->db->scalar('SELECT 1 FROM sales_invoices WHERE gst_registration_id = ? AND invoice_number = ?', [$gst, $number])) {
            throw new DomainRuleException("Number {$number} is already used by an invoice or note of this GSTIN. Check the series prefix and start number.");
        }
        return [$number, $n, $fy];
    }

    /** @param array<string, mixed> $data @param array<string, mixed>|null $series @return array<string, mixed> */
    private function validate(array $data, ?array $series): array
    {
        $gst = (int) ($data['gst_registration_id'] ?? 0);
        if (!$this->db->scalar('SELECT 1 FROM gst_registrations WHERE id = ? AND is_archived = 0', [$gst])) {
            throw ValidationException::withMessage('gst_registration_id', 'Choose the GST registration this series belongs to.');
        }
        $type = (string) ($data['note_type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('note_type', 'Choose credit or debit notes.');
        }
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessage('name', 'Name the series.');
        }
        $prefix = strtoupper(trim((string) ($data['prefix'] ?? '')));
        $suffix = strtoupper(trim((string) ($data['suffix'] ?? '')));
        if (!preg_match('#^([A-Z0-9/-]|\{FY\}|\{FY2\})*$#', $prefix)) {
            throw ValidationException::withMessage('prefix', 'Use letters, digits, "-", "/" and {FY} or {FY2} only.');
        }
        if (!preg_match('#^[A-Z0-9/-]*$#', $suffix)) {
            throw ValidationException::withMessage('suffix', 'Use letters, digits, "-" and "/" only.');
        }
        if ($prefix === '' && $suffix === '') {
            throw ValidationException::withMessage('prefix', 'Give note numbers a prefix (for example CN/{FY2}/) so they cannot be confused with invoice numbers.');
        }
        $pad = (int) ($data['number_padding'] ?? 4);
        if ($pad < 1 || $pad > 8) {
            throw ValidationException::withMessage('number_padding', 'Use 1 to 8 digits.');
        }
        $reset = (string) ($data['reset_policy'] ?? 'financial_year');
        if (!isset(InvoiceSeriesService::RESET[$reset])) {
            throw ValidationException::withMessage('reset_policy', 'Choose when numbering restarts.');
        }
        $start = (int) ($data['start_number'] ?? 1);
        if ($start < 1 || $start > 99999999) {
            throw ValidationException::withMessage('start_number', 'Start at 1 or more.');
        }
        $longest = InvoiceSeriesService::format(['prefix' => $prefix, 'suffix' => $suffix, 'number_padding' => $pad], '2026-27', max($start, (int) str_repeat('9', $pad)));
        if (strlen($longest) > 16) {
            throw ValidationException::withMessage('prefix', 'Note numbers may have at most 16 characters (GST rule). "' . $longest . '" is ' . strlen($longest) . ' long — shorten the prefix, suffix or digits.');
        }
        unset($series);
        return ['gst_registration_id' => $gst, 'note_type' => $type, 'name' => mb_substr($name, 0, 100), 'prefix' => $prefix, 'suffix' => $suffix, 'number_padding' => $pad,
            'reset_policy' => $reset, 'start_number' => $start, 'is_default' => !empty($data['is_default']) ? 1 : 0];
    }
}
