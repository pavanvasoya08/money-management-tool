<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Core\Config;
use App\Core\Database;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Models\User;
use App\Services\Export\TableExport;
use App\Services\Files\SecureFileStore;
use App\Services\Mailer;
use App\Support\BusinessDate;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Scheduled sales reports (Phase 9C) and the report execution history.
 *
 * - A schedule names a report, a reporting period (e.g. previous month), filters, a frequency, a format and
 *   internal recipients (users). Run by `php bin/console reports:run` from cron, or "Run now".
 * - Each recipient gets the report built with THEIR OWN permissions, scope and field rules (so a schedule can
 *   never disclose more than the recipient could see). Recipients without access are skipped and logged.
 * - The file is kept in the secure store and only that recipient can download it from the execution history.
 * - E-mail: only a notice without data, and only when a real mail service is configured (MAIL_DRIVER=mail);
 *   the default "log" driver never sends.
 */
final class ReportScheduleService
{
    public const PERIODS = ['previous_day' => 'Previous day', 'previous_week' => 'Previous week (Mon – Sun)', 'previous_month' => 'Previous month', 'previous_quarter' => 'Previous quarter',
        'previous_fy' => 'Previous financial year', 'last_7_days' => 'Last 7 days', 'last_30_days' => 'Last 30 days', 'month_to_date' => 'Month to date'];
    public const FREQUENCIES = ['daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'quarterly' => 'Quarterly (Apr, Jul, Oct, Jan)'];
    public const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
    public const FORMAT_PERMISSION = ['csv' => 'export_csv', 'xlsx' => 'export_excel', 'pdf' => 'export_pdf'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function store(): SecureFileStore
    {
        return new SecureFileStore(App::basePath('storage/uploads/sales-reports'));
    }

    public static function mailConfigured(): bool
    {
        return (string) Config::get('mail.driver', 'log') === 'mail';
    }

    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function list(array $user): array
    {
        $all = App::gate()->isSuperAdmin($user);
        return $this->db->select('SELECT s.*, u.name AS owner_name, (SELECT COUNT(*) FROM sales_report_schedule_recipients r WHERE r.schedule_id = s.id) AS recipients
            FROM sales_report_schedules s LEFT JOIN users u ON u.id = s.created_by' . ($all ? '' : ' WHERE s.created_by = ?') . ' ORDER BY s.status, s.name', $all ? [] : [(int) $user['id']]);
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $s = $this->db->first('SELECT * FROM sales_report_schedules WHERE id = ?', [$id]);
        if ($s === null || (!App::gate()->isSuperAdmin($user) && (int) $s['created_by'] !== (int) $user['id'])) {
            throw new HttpException(404, 'Schedule not found.');
        }
        return $s;
    }

    /** @return list<int> */
    public function recipients(int $scheduleId): array
    {
        return array_map('intval', array_column($this->db->select('SELECT user_id FROM sales_report_schedule_recipients WHERE schedule_id = ? ORDER BY id', [$scheduleId]), 'user_id'));
    }

    /** Why a user cannot receive this report in this format (null = allowed). @param array<string, mixed> $user */
    public function whyNot(array $user, string $report, string $format): ?string
    {
        if (($user['status'] ?? '') !== 'active') {
            return 'the account is not active';
        }
        $svc = new SalesReportService($this->db);
        if (!$svc->allowed($user, $report)) {
            return 'no access to this report';
        }
        if (!SalesReportService::can($user, self::FORMAT_PERMISSION[$format])) {
            return 'no permission to export ' . strtoupper($format);
        }
        return null;
    }

    /**
     * Create or update a schedule. @param array<string, mixed>|null $s @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function save(?array $s, array $data, array $user): int
    {
        $errors = [];
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter a name (up to 100 characters).';
        }
        $report = (string) ($data['report_key'] ?? '');
        $svc = new SalesReportService($this->db);
        if (!isset(SalesReportService::REPORTS[$report]) || !$svc->allowed($user, $report)) {
            $errors['report_key'] = 'Choose a report you can open.';
        }
        $period = (string) ($data['period'] ?? '');
        if (!isset(self::PERIODS[$period])) {
            $errors['period'] = 'Choose the reporting period.';
        }
        $freq = (string) ($data['frequency'] ?? '');
        if (!isset(self::FREQUENCIES[$freq])) {
            $errors['frequency'] = 'Choose how often it runs.';
        }
        $format = (string) ($data['format'] ?? '');
        if (!isset(self::FORMAT_PERMISSION[$format])) {
            $errors['format'] = 'Choose CSV, Excel or PDF.';
        } elseif (!SalesReportService::can($user, self::FORMAT_PERMISSION[$format])) {
            $errors['format'] = 'You cannot export ' . strtoupper($format) . ' yourself.';
        }
        $day = null;
        if ($freq === 'weekly') {
            $day = (int) ($data['run_day'] ?? 1);
            if (!isset(self::WEEKDAYS[$day])) {
                $errors['run_day'] = 'Choose a weekday.';
            }
        } elseif ($freq === 'monthly' || $freq === 'quarterly') {
            $day = (int) ($data['run_day'] ?? 1);
            if ($day < 1 || $day > 28) {
                $errors['run_day'] = 'Choose a day between 1 and 28.';
            }
        }
        $hour = (string) ($data['run_hour'] ?? '7');
        if (!ctype_digit($hour) || (int) $hour > 23) {
            $errors['run_hour'] = 'Choose an hour (0 – 23).';
        }
        $ids = array_values(array_unique(array_map('intval', array_filter((array) ($data['recipients'] ?? []), static fn ($v) => is_scalar($v) && ctype_digit((string) $v)))));
        if ($ids === []) {
            $errors['recipients'] = 'Choose at least one recipient.';
        } elseif (!isset($errors['report_key']) && !isset($errors['format'])) {
            $refused = [];
            foreach ($ids as $id) {
                $r = User::find($id);
                $why = $r === null ? 'unknown user' : $this->whyNot($r, $report, $format);
                if ($why !== null) {
                    $refused[] = ($r['name'] ?? '#' . $id) . ' (' . $why . ')';
                }
            }
            if ($refused !== []) {
                $errors['recipients'] = 'These users cannot receive this report: ' . implode(', ', $refused) . '.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $filters = AnalyticsFilter::query(AnalyticsFilter::normalize((array) ($data['filters'] ?? [])));
        unset($filters['from'], $filters['to'], $filters['preset'], $filters['fy'], $filters['compare_from'], $filters['compare_to'], $filters['granularity']);
        $row = ['name' => $name, 'report_key' => $report, 'period' => $period, 'frequency' => $freq, 'run_day' => $day, 'run_hour' => (int) $hour, 'format' => $format,
            'filters' => json_encode($filters, JSON_THROW_ON_ERROR), 'email_notice' => !empty($data['email_notice']) ? 1 : 0,
            'status' => ($data['status'] ?? 'active') === 'inactive' ? 'inactive' : 'active', 'updated_by' => (int) $user['id'], 'updated_at' => now()];
        $row['next_run_at'] = $row['status'] === 'active' ? self::nextRun($freq, $day, (int) $hour) : null;
        return $this->db->transaction(function () use ($s, $row, $ids, $user): int {
            if ($s === null) {
                $id = $this->db->insert('sales_report_schedules', $row + ['created_by' => (int) $user['id'], 'created_at' => now()]);
            } else {
                $id = (int) $s['id'];
                $this->db->update('sales_report_schedules', $row, ['id' => $id]);
                $this->db->execute('DELETE FROM sales_report_schedule_recipients WHERE schedule_id = ?', [$id]);
            }
            foreach ($ids as $uid) {
                $this->db->insert('sales_report_schedule_recipients', ['schedule_id' => $id, 'user_id' => $uid, 'created_at' => now()]);
            }
            App::activity()->log($s === null ? 'sales.report_schedule_created' : 'sales.report_schedule_updated', ($s === null ? 'Created' : 'Updated') . ' report schedule "' . $row['name'] . '"',
                'sales_report_schedule', $id, module: AnalyticsFilter::MODULE, newValues: ['report' => $row['report_key'], 'frequency' => $row['frequency'], 'format' => $row['format'], 'recipients' => $ids, 'status' => $row['status']]);
            return $id;
        });
    }

    /** @param array<string, mixed> $s @param array<string, mixed> $user */
    public function delete(array $s, array $user): void
    {
        $this->db->transaction(function () use ($s, $user): void {
            $this->db->execute('DELETE FROM sales_report_schedules WHERE id = ?', [$s['id']]);
            App::activity()->log('sales.report_schedule_deleted', 'Deleted report schedule "' . $s['name'] . '"', 'sales_report_schedule', (int) $s['id'], module: AnalyticsFilter::MODULE);
        });
    }

    /** Next run time (UTC) after $nowUtc, in business time at $hour. */
    public static function nextRun(string $freq, ?int $day, int $hour, ?string $nowUtc = null): string
    {
        try {
            $tz = new DateTimeZone((string) setting('timezone', 'Asia/Kolkata'));
        } catch (Throwable) {
            $tz = new DateTimeZone('Asia/Kolkata');
        }
        $now = (new DateTimeImmutable(($nowUtc ?? gmdate('Y-m-d H:i:s')) . ' UTC'))->setTimezone($tz);
        $at = static fn (DateTimeImmutable $d): DateTimeImmutable => $d->setTime($hour, 0);
        $candidate = match ($freq) {
            'daily' => $at($now),
            'weekly' => $at($now->modify('-' . ((int) $now->format('N') - 1) . ' days')->modify('+' . (($day ?? 1) - 1) . ' days')),
            'monthly' => $at($now->setDate((int) $now->format('Y'), (int) $now->format('n'), $day ?? 1)),
            'quarterly' => (static function () use ($now, $day, $at): DateTimeImmutable {
                $m = (int) $now->format('n');
                $qm = [1 => 1, 2 => 1, 3 => 1, 4 => 4, 5 => 4, 6 => 4, 7 => 7, 8 => 7, 9 => 7, 10 => 10, 11 => 10, 12 => 10][$m];
                return $at($now->setDate((int) $now->format('Y'), $qm, $day ?? 1));
            })(),
            default => throw new \InvalidArgumentException('Unknown frequency.'),
        };
        while ($candidate <= $now) {
            $candidate = match ($freq) {
                'daily' => $candidate->modify('+1 day'),
                'weekly' => $candidate->modify('+7 days'),
                'monthly' => $candidate->modify('+1 month'),
                'quarterly' => $candidate->modify('+3 months'),
            };
        }
        return $candidate->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Reporting period for a run on $today (business date). @return array{0: string, 1: string} */
    public static function periodRange(string $period, ?string $today = null): array
    {
        $t = $today ?? BusinessDate::today();
        return match ($period) {
            'previous_day' => AnalyticsFilter::preset('yesterday', $t),
            'previous_week' => (static function () use ($t): array {
                $d = new DateTimeImmutable($t);
                $mon = $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->modify('-7 days');
                return [$mon->format('Y-m-d'), $mon->modify('+6 days')->format('Y-m-d')];
            })(),
            'previous_month' => AnalyticsFilter::preset('last_month', $t),
            'previous_quarter' => AnalyticsFilter::preset('last_quarter', $t),
            'previous_fy' => AnalyticsFilter::preset('last_fy', $t),
            'last_7_days' => AnalyticsFilter::preset('last_7_days', $t),
            'last_30_days' => AnalyticsFilter::preset('last_30_days', $t),
            'month_to_date' => AnalyticsFilter::preset('this_month', $t),
            default => [$t, $t],
        };
    }

    /** Run every active schedule that is due. @return int schedules run */
    public function runDue(?string $nowUtc = null, ?callable $out = null): int
    {
        $now = $nowUtc ?? gmdate('Y-m-d H:i:s');
        $n = 0;
        foreach ($this->db->select("SELECT * FROM sales_report_schedules WHERE status = 'active' AND next_run_at IS NOT NULL AND next_run_at <= ? ORDER BY next_run_at, id", [$now]) as $s) {
            // Claim the run first so two cron processes never run the same schedule twice.
            $next = self::nextRun((string) $s['frequency'], $s['run_day'] === null ? null : (int) $s['run_day'], (int) $s['run_hour'], $now);
            if ($this->db->execute('UPDATE sales_report_schedules SET next_run_at = ? WHERE id = ? AND next_run_at = ?', [$next, $s['id'], $s['next_run_at']]) !== 1) {
                continue;
            }
            $r = $this->run($s, 'scheduled');
            $n++;
            if ($out !== null) {
                $out("Schedule #{$s['id']} \"{$s['name']}\": {$r['success']} delivered, {$r['skipped']} skipped, {$r['failed']} failed.");
            }
        }
        return $n;
    }

    /**
     * Produce the report for every recipient. @param array<string, mixed> $s @param array<string, mixed>|null $actor
     * @return array{success: int, skipped: int, failed: int}
     */
    public function run(array $s, string $trigger, ?array $actor = null): array
    {
        [$from, $to] = self::periodRange((string) $s['period']);
        $filters = AnalyticsFilter::normalize(['from' => $from, 'to' => $to] + (array) json_decode((string) ($s['filters'] ?? '{}'), true));
        $counts = ['success' => 0, 'skipped' => 0, 'failed' => 0];
        $svc = new SalesReportService($this->db);
        foreach ($this->recipients((int) $s['id']) as $uid) {
            $u = User::find($uid);
            $log = ['schedule_id' => (int) $s['id'], 'report_key' => $s['report_key'], 'trigger_type' => $trigger, 'user_id' => $uid, 'format' => $s['format'], 'period_from' => $from, 'period_to' => $to,
                'filters' => json_encode(AnalyticsFilter::query($filters), JSON_THROW_ON_ERROR), 'created_at' => now()];
            $why = $u === null ? 'unknown user' : $this->whyNot($u, (string) $s['report_key'], (string) $s['format']);
            if ($why !== null) {
                $this->db->insert('sales_report_execution_logs', $log + ['status' => 'skipped', 'message' => 'Not delivered: ' . $why . '.']);
                $counts['skipped']++;
                continue;
            }
            try {
                $res = $svc->run($u, (string) $s['report_key'], $filters);
                $export = new TableExport($res['title'], $res['columns'], $res['rows'], array_merge($res['meta'], ['Scheduled report "' . $s['name'] . '" for ' . $u['name']]), $res['totals']);
                $bytes = match ((string) $s['format']) { 'csv' => $export->csv(), 'xlsx' => $export->xlsx(), default => $export->pdf() };
                $saved = self::store()->saveContent($bytes, (string) $s['format']);
                $mailed = false;
                if ((int) $s['email_notice'] === 1 && self::mailConfigured() && filter_var($u['email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    $mailed = (new Mailer())->send((string) $u['email'], 'Report ready: ' . $s['name'], "Hello {$u['name']},\n\nThe scheduled report \"{$s['name']}\" ("
                        . BusinessDate::format($from) . ' – ' . BusinessDate::format($to) . ") is ready.\nSign in and open Sales Analytics → Report Execution History to download it.\n\n"
                        . rtrim((string) Config::get('app.url'), '/') . "/sales/analytics/history\n\nThe report itself is not attached to this e-mail.");
                }
                $this->db->insert('sales_report_execution_logs', $log + ['status' => 'success', 'row_count' => count($res['rows']), 'stored_name' => $saved['stored'], 'size_bytes' => strlen($bytes),
                    'sha256' => $saved['sha256'], 'email_sent' => $mailed ? 1 : 0, 'message' => $res['notice'] !== null && str_contains((string) $res['notice'], 'Only the first') ? 'Truncated to the export limit.' : null]);
                $counts['success']++;
            } catch (Throwable $e) {
                $this->db->insert('sales_report_execution_logs', $log + ['status' => 'failed', 'message' => mb_substr('Failed: ' . $e->getMessage(), 0, 500)]);
                $counts['failed']++;
            }
        }
        $this->db->update('sales_report_schedules', ['last_run_at' => now(), 'last_status' => $counts['failed'] > 0 ? 'failed' : ($counts['success'] > 0 ? 'success' : 'skipped')], ['id' => $s['id']]);
        App::activity()->log('sales.report_schedule_run', 'Ran report schedule "' . $s['name'] . '" (' . $trigger . "): {$counts['success']} delivered, {$counts['skipped']} skipped, {$counts['failed']} failed",
            'sales_report_schedule', (int) $s['id'], module: AnalyticsFilter::MODULE, userId: $actor !== null ? (int) $actor['id'] : null);
        return $counts;
    }

    /** Log an interactive export or print (no file kept). @param array<string, mixed> $user @param array<string, mixed> $f */
    public function logInteractive(array $user, string $report, string $trigger, string $format, array $f, int $rows): void
    {
        $this->db->insert('sales_report_execution_logs', ['report_key' => $report, 'trigger_type' => $trigger, 'user_id' => (int) $user['id'], 'format' => $format, 'period_from' => $f['from'],
            'period_to' => $f['to'], 'filters' => json_encode(AnalyticsFilter::query($f), JSON_THROW_ON_ERROR), 'row_count' => $rows, 'status' => 'success', 'created_at' => now()]);
    }

    /** Execution history: own entries, or everyone's (metadata only) with view_history. @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function history(array $user, int $limit = 200): array
    {
        $all = SalesReportService::can($user, 'view_history');
        return $this->db->select('SELECT l.*, u.name AS user_name, s.name AS schedule_name FROM sales_report_execution_logs l LEFT JOIN users u ON u.id = l.user_id
            LEFT JOIN sales_report_schedules s ON s.id = l.schedule_id' . ($all ? '' : ' WHERE l.user_id = ?') . ' ORDER BY l.id DESC LIMIT ' . max(1, min(1000, $limit)), $all ? [] : [(int) $user['id']]);
    }

    /** A stored scheduled file — only for the recipient it was produced for. @param array<string, mixed> $user @return array<string, mixed> */
    public function downloadable(int $id, array $user): array
    {
        $l = $this->db->first('SELECT * FROM sales_report_execution_logs WHERE id = ?', [$id]);
        if ($l === null || (int) $l['user_id'] !== (int) $user['id'] || $l['stored_name'] === null) {
            throw new HttpException(404, 'Report file not found.');
        }
        return $l;
    }
}
