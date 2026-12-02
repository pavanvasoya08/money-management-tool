<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;

/**
 * The failed-sync queue. Each failure is stored with its normalized category, whether it can be retried, the
 * retry count and the next retry time (exponential backoff with jitter). Permanent errors (validation,
 * configuration, data, unsupported, authorization) are never retried automatically — they wait for a person,
 * who can fix the cause and retry by hand, or resolve / ignore the error with a note.
 */
final class IntegrationErrorService
{
    public const STATUSES = ['open' => 'Open', 'retry_scheduled' => 'Retry scheduled', 'resolved' => 'Resolved', 'ignored' => 'Ignored', 'permanent' => 'Needs attention'];
    public const MAX_RETRIES = 5;

    public function __construct(private readonly Database $db)
    {
    }

    /** Seconds before retry n (1-based): 1, 2, 4, 8, 16 minutes … capped at 1 hour, plus up to 20 % jitter. */
    public static function backoff(int $retry, ?int $atLeast = null): int
    {
        $base = min(3600, 60 * (2 ** max(0, $retry - 1)));
        return max($atLeast ?? 0, $base + random_int(0, (int) ($base / 5)));
    }

    /** @param array<string, mixed> $integration */
    public function record(array $integration, IntegrationException|\Throwable $e, ?int $jobId = null, ?int $itemId = null, ?string $externalRef = null): int
    {
        $category = $e instanceof IntegrationException ? $e->category : 'server';
        $retryable = $e instanceof IntegrationException ? $e->retryable : false;
        $msg = $e instanceof IntegrationException || $e instanceof DomainRuleException ? $e->getMessage() : 'Unexpected error while syncing (' . (new \ReflectionClass($e))->getShortName() . ').';
        $open = $externalRef !== null ? $this->db->first("SELECT * FROM ecommerce_integration_errors WHERE integration_id = ? AND external_ref = ? AND category = ? AND status IN ('open', 'retry_scheduled', 'permanent')
            ORDER BY id DESC LIMIT 1", [$integration['id'], $externalRef, $category]) : null;
        if ($open !== null) {
            $this->db->update('ecommerce_integration_errors', ['message' => mb_substr(Masker::text($msg), 0, 500), 'job_id' => $jobId ?? $open['job_id'], 'job_item_id' => $itemId ?? $open['job_item_id'],
                'updated_at' => now()], ['id' => $open['id']]);
            return (int) $open['id'];
        }
        return $this->db->insert('ecommerce_integration_errors', [
            'integration_id' => $integration['id'], 'job_id' => $jobId, 'job_item_id' => $itemId, 'category' => $category,
            'error_code' => $e instanceof IntegrationException ? mb_substr((string) $e->errorCode, 0, 60) : null, 'message' => mb_substr(Masker::text($msg), 0, 500),
            'external_ref' => $externalRef !== null ? mb_substr($externalRef, 0, 150) : null, 'retryable' => $retryable ? 1 : 0, 'max_retries' => self::MAX_RETRIES,
            'status' => $retryable ? 'open' : 'permanent', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        foreach (['integration' => 'e.integration_id', 'category' => 'e.category', 'status' => 'e.status'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['open'] ?? '') === '1') {
            $w .= " AND e.status IN ('open', 'retry_scheduled', 'permanent')";
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND (e.external_ref LIKE ? OR e.message LIKE ?)';
            $p[] = '%' . $f['q'] . '%';
            $p[] = '%' . $f['q'] . '%';
        }
        return $this->db->select("SELECT e.*, i.name AS integration_name, i.adapter, i.environment, a.name AS account_name, ru.name AS resolved_by_name, j.job_type
            FROM ecommerce_integration_errors e JOIN ecommerce_integrations i ON i.id = e.integration_id JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id
            LEFT JOIN users ru ON ru.id = e.resolved_by LEFT JOIN ecommerce_sync_jobs j ON j.id = e.job_id
            WHERE {$w} ORDER BY CASE WHEN e.status IN ('open', 'retry_scheduled', 'permanent') THEN 0 ELSE 1 END, e.id DESC LIMIT " . (int) $limit, $p);
    }

    public function find(int $id): ?array
    {
        return $this->db->first('SELECT e.*, i.name AS integration_name, i.seller_account_id, i.adapter FROM ecommerce_integration_errors e JOIN ecommerce_integrations i ON i.id = e.integration_id WHERE e.id = ?', [$id]);
    }

    /**
     * Retry by hand: queues a selective job for the failed record (or the whole job type). A permanent error may be
     * retried by hand after its cause was fixed, but never more often than MAX_RETRIES times.
     * @param array<string, mixed> $error @param array<string, mixed> $user
     */
    public function retry(array $error, array $user): int
    {
        if (!in_array($error['status'], ['open', 'retry_scheduled', 'permanent'], true)) {
            throw new DomainRuleException('Only open errors can be retried.');
        }
        if ((int) $error['retry_count'] >= (int) $error['max_retries'] + 3) {
            throw new DomainRuleException('This record was retried too many times. Fix the cause on the marketplace or in the ERP, then resolve the error with a note.');
        }
        $integration = (new IntegrationService($this->db))->find((int) $error['integration_id']) ?? throw new DomainRuleException('Integration not found.');
        [$type, $params] = $this->retryTarget($error);
        $jobs = new SyncJobService($this->db);
        $jobId = $jobs->enqueue($integration, $type, 'selective', 'retry', $params, $user);
        $this->db->update('ecommerce_integration_errors', ['status' => 'retry_scheduled', 'retry_count' => (int) $error['retry_count'] + 1, 'last_retry_at' => now(),
            'next_retry_at' => now(), 'job_id' => $jobId, 'updated_at' => now()], ['id' => $error['id']]);
        (new IntegrationLogger($this->db, $integration, (int) $user['id']))->log('retry', 'info', 'Manual retry of ' . ($error['external_ref'] ?? 'error #' . $error['id']) . ' by ' . $user['name'], [], $error['external_ref']);
        App::activity()->log('integrations.error_retried', 'Retried integration error #' . $error['id'], 'integration', (int) $integration['id'], module: 'marketplace_integrations');
        return $jobId;
    }

    /** @param array<string, mixed> $error @param array<string, mixed> $user */
    public function resolve(array $error, string $status, string $note, array $user): void
    {
        if (!in_array($status, ['resolved', 'ignored'], true)) {
            throw ValidationException::withMessage('status', 'Choose resolved or ignored.');
        }
        if (trim($note) === '') {
            throw ValidationException::withMessage('resolution_note', 'Write what was done (resolution note).');
        }
        if (!in_array($error['status'], ['open', 'retry_scheduled', 'permanent'], true)) {
            throw new DomainRuleException('This error is already closed.');
        }
        $this->db->update('ecommerce_integration_errors', ['status' => $status, 'resolution_note' => mb_substr(trim($note), 0, 500), 'resolved_by' => (int) $user['id'], 'resolved_at' => now(),
            'next_retry_at' => null, 'updated_at' => now()], ['id' => $error['id']]);
        App::activity()->log('integrations.error_' . $status, ucfirst($status) . ' integration error #' . $error['id'], 'integration', (int) $error['integration_id'],
            module: 'marketplace_integrations', newValues: ['note' => $note]);
    }

    /** Close errors for a record that later synced successfully. @param array<string, mixed> $integration */
    public function closeFor(array $integration, string $externalRef): void
    {
        $this->db->execute("UPDATE ecommerce_integration_errors SET status = 'resolved', resolution_note = 'Synced successfully on a later attempt', resolved_at = ?, next_retry_at = NULL, updated_at = ?
            WHERE integration_id = ? AND external_ref = ? AND status IN ('open', 'retry_scheduled')", [now(), now(), $integration['id'], $externalRef]);
    }

    /**
     * Automatic retries (scheduler): retryable record errors whose next retry time has come are queued as selective
     * jobs, at most MAX_RETRIES times each; after that they wait for a person.
     */
    public function scheduleDue(): int
    {
        $n = 0;
        $rows = $this->db->select("SELECT * FROM ecommerce_integration_errors WHERE status = 'open' AND retryable = 1 AND external_ref IS NOT NULL AND retry_count < max_retries
            AND (next_retry_at IS NULL OR next_retry_at <= ?) ORDER BY id LIMIT 200", [now()]);
        $byTarget = [];
        foreach ($rows as $e) {
            [$type, $params] = $this->retryTarget($e);
            $key = $e['integration_id'] . '|' . $type;
            $byTarget[$key]['type'] = $type;
            $byTarget[$key]['integration'] = (int) $e['integration_id'];
            $byTarget[$key]['errors'][] = $e;
            foreach ($params as $k => $v) {
                $byTarget[$key]['params'][$k] = array_values(array_unique(array_merge($byTarget[$key]['params'][$k] ?? [], (array) $v)));
            }
        }
        $svc = new IntegrationService($this->db);
        $jobs = new SyncJobService($this->db);
        foreach ($byTarget as $t) {
            $integration = $svc->find($t['integration']);
            if ($integration === null || $integration['status'] !== 'active') {
                continue;
            }
            try {
                $jobId = $jobs->enqueue($integration, $t['type'], 'selective', 'retry', $t['params'] ?? [], null);
            } catch (DomainRuleException) {
                continue; // a job of that type is already queued — try next time
            }
            foreach ($t['errors'] as $e) {
                $retry = (int) $e['retry_count'] + 1;
                $this->db->update('ecommerce_integration_errors', ['status' => 'retry_scheduled', 'retry_count' => $retry, 'last_retry_at' => now(), 'job_id' => $jobId,
                    'next_retry_at' => now('+' . self::backoff($retry + 1) . ' seconds'), 'updated_at' => now()], ['id' => $e['id']]);
                $n++;
            }
        }
        return $n;
    }

    /** After a retry job ends, errors it did not clear go back to open with the next backoff time. */
    public function afterRetryJob(int $jobId): void
    {
        foreach ($this->db->select("SELECT * FROM ecommerce_integration_errors WHERE job_id = ? AND status = 'retry_scheduled'", [$jobId]) as $e) {
            $exhausted = (int) $e['retry_count'] >= (int) $e['max_retries'];
            $this->db->update('ecommerce_integration_errors', ['status' => $exhausted || !(int) $e['retryable'] ? 'permanent' : 'open',
                'next_retry_at' => $exhausted ? null : now('+' . self::backoff((int) $e['retry_count'] + 1) . ' seconds'), 'updated_at' => now()], ['id' => $e['id']]);
        }
    }

    /** @param array<string, mixed> $e @return array{0: string, 1: array<string, list<string>>} */
    private function retryTarget(array $e): array
    {
        $ref = (string) ($e['external_ref'] ?? '');
        return match (true) {
            str_starts_with($ref, 'mapping:') => ['inventory_push', ['mapping_ids' => [substr($ref, 8)]]],
            str_starts_with($ref, 'order:') => ['order_import', ['order_ids' => [substr($ref, 6)]]],
            str_starts_with($ref, 'webhook:') => ['webhook_process', ['event_ids' => [substr($ref, 8)]]],
            default => [$this->jobType($e), []],
        };
    }

    /** @param array<string, mixed> $e */
    private function jobType(array $e): string
    {
        $t = $e['job_id'] !== null ? $this->db->scalar('SELECT job_type FROM ecommerce_sync_jobs WHERE id = ?', [$e['job_id']]) : null;
        return is_string($t) && isset(SyncJobService::TYPES[$t]) ? $t : 'product_import';
    }
}
