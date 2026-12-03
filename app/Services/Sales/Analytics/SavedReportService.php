<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;

/**
 * Saved report filters (Phase 9C). Each user keeps named filter sets per report; one can be the default that is
 * applied when the report is opened without filters. Only known filter keys are stored, and the saved filters
 * are re-validated and re-scoped on every use — saving never widens what the user may see.
 */
final class SavedReportService
{
    /** Screens that accept saved filters besides the reports. */
    public const SCREENS = ['dashboard' => 'Analytics dashboard', 'overview' => 'Sales overview', 'trends' => 'Sales trends', 'platforms' => 'Platform performance',
        'accounts' => 'Seller account performance', 'products' => 'Product performance', 'categories' => 'Category performance', 'customers' => 'Customer analytics',
        'invoices_screen' => 'Invoice analytics', 'discounts_screen' => 'Discount analytics', 'tax_screen' => 'Tax summary', 'fulfillment_screen' => 'Fulfillment analytics',
        'dispatch_screen' => 'Dispatch analytics', 'profitability_screen' => 'Profitability analysis'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function label(string $key): string
    {
        return self::SCREENS[$key] ?? (SalesReportService::REPORTS[$key][0] ?? $key);
    }

    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function list(array $user, ?string $report = null): array
    {
        return $this->db->select('SELECT * FROM sales_report_saved_filters WHERE user_id = ?' . ($report !== null ? ' AND report_key = ?' : '') . ' ORDER BY report_key, name',
            $report !== null ? [(int) $user['id'], $report] : [(int) $user['id']]);
    }

    /** The user's default filters for a report, or null. @param array<string, mixed> $user @return array<string, mixed>|null */
    public function defaultFor(array $user, string $report): ?array
    {
        $r = $this->db->first('SELECT filters FROM sales_report_saved_filters WHERE user_id = ? AND report_key = ? AND is_default = 1', [(int) $user['id'], $report]);
        return $r === null ? null : (array) json_decode((string) $r['filters'], true);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $filters */
    public function save(array $user, string $report, string $name, array $filters, bool $default): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) {
            throw ValidationException::withMessage('name', 'Enter a name (up to 100 characters).');
        }
        if (!isset(self::SCREENS[$report]) && !isset(SalesReportService::REPORTS[$report])) {
            throw ValidationException::withMessage('name', 'Unknown report.');
        }
        $q = AnalyticsFilter::query(AnalyticsFilter::normalize($filters));
        if (($q['preset'] ?? '') === '' && ($q['fy'] ?? '') === '' && ($filters['keep_dates'] ?? '') !== '1') {
            unset($q['from'], $q['to']);   // without fixed dates the saved view opens on the default period
        }
        $json = json_encode($q, JSON_THROW_ON_ERROR);
        return $this->db->transaction(function () use ($user, $report, $name, $json, $default): int {
            if ($default) {
                $this->db->execute('UPDATE sales_report_saved_filters SET is_default = 0 WHERE user_id = ? AND report_key = ?', [(int) $user['id'], $report]);
            }
            $existing = $this->db->scalar('SELECT id FROM sales_report_saved_filters WHERE user_id = ? AND report_key = ? AND name = ?', [(int) $user['id'], $report, $name]);
            if ($existing !== null) {
                $this->db->update('sales_report_saved_filters', ['filters' => $json, 'is_default' => $default ? 1 : 0, 'updated_at' => now()], ['id' => $existing]);
                return (int) $existing;
            }
            $id = $this->db->insert('sales_report_saved_filters', ['user_id' => (int) $user['id'], 'report_key' => $report, 'name' => $name, 'filters' => $json, 'is_default' => $default ? 1 : 0,
                'created_at' => now(), 'updated_at' => now()]);
            App::activity()->log('sales.report_filter_saved', 'Saved report filters "' . $name . '" for ' . self::label($report), 'sales_report_saved_filter', $id, module: AnalyticsFilter::MODULE);
            return $id;
        });
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function find(int $id, array $user): array
    {
        return $this->db->first('SELECT * FROM sales_report_saved_filters WHERE id = ? AND user_id = ?', [$id, (int) $user['id']]) ?? throw new HttpException(404, 'Saved report not found.');
    }

    /** @param array<string, mixed> $user */
    public function delete(int $id, array $user): void
    {
        $r = $this->find($id, $user);
        $this->db->execute('DELETE FROM sales_report_saved_filters WHERE id = ?', [$r['id']]);
    }

    /** @param array<string, mixed> $user */
    public function makeDefault(int $id, array $user): void
    {
        $r = $this->find($id, $user);
        $this->db->transaction(function () use ($r, $user): void {
            $this->db->execute('UPDATE sales_report_saved_filters SET is_default = 0 WHERE user_id = ? AND report_key = ?', [(int) $user['id'], $r['report_key']]);
            $this->db->update('sales_report_saved_filters', ['is_default' => $r['is_default'] ? 0 : 1, 'updated_at' => now()], ['id' => $r['id']]);
        });
    }
}
