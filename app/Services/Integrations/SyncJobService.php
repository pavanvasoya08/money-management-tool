<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Support\Uuid;

/**
 * Sync jobs: queued in the database and run by the background worker (php bin/console integrations:work, from
 * cron), never inside a browser request. The active_lock unique key (integration:type while pending, processing
 * or waiting for a retry) makes duplicate and overlapping jobs impossible, even with several workers.
 */
final class SyncJobService
{
    public const TYPES = ['product_import' => 'Product import', 'inventory_push' => 'Inventory sync', 'order_import' => 'Order import', 'webhook_process' => 'Webhook processing'];
    public const STATUSES = ['pending' => 'Pending', 'processing' => 'Processing', 'completed' => 'Completed', 'partially_completed' => 'Partially completed',
        'failed' => 'Failed', 'retry_scheduled' => 'Retry scheduled', 'cancelled' => 'Cancelled'];
    public const MODES = ['incremental' => 'Incremental', 'full' => 'Full', 'selective' => 'Selective'];
    public const TRIGGERS = ['manual' => 'Manual', 'scheduled' => 'Scheduled', 'retry' => 'Retry', 'webhook' => 'Webhook', 'system' => 'System'];
    public const OPEN = ['pending', 'processing', 'retry_scheduled'];
    /** Type → integration switch that must be on. */
    private const SWITCH = ['product_import' => 'product_sync_enabled', 'inventory_push' => 'inventory_sync_enabled', 'order_import' => 'order_sync_enabled'];
    /** Type → adapter capability needed. */
    private const CAPABILITY = ['product_import' => 'products', 'inventory_push' => 'inventory', 'order_import' => 'orders', 'webhook_process' => 'webhooks'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Queue a job. Throws when the integration cannot run it or when a job of the same type is already queued or
     * running for this integration (no duplicates, no overlap).
     * @param array<string, mixed> $i @param array<string, mixed> $params @param array<string, mixed>|null $user
     */
    public function enqueue(array $i, string $type, string $mode, string $trigger, array $params, ?array $user, ?string $idempotencyKey = null): int
    {
        if (!isset(self::TYPES[$type]) || !isset(self::MODES[$mode]) || !isset(self::TRIGGERS[$trigger])) {
            throw ValidationException::withMessage('job_type', 'Choose a sync type.');
        }
        if ($i['status'] !== 'active') {
            throw new DomainRuleException('The integration must be active to sync (it is ' . strtolower(IntegrationService::STATUSES[$i['status']]) . ').');
        }
        if (!in_array(self::CAPABILITY[$type], AdapterRegistry::get((string) $i['adapter'])->capabilities(), true)) {
            throw new DomainRuleException(self::TYPES[$type] . ' is not supported for ' . AdapterRegistry::get((string) $i['adapter'])->name() . '.');
        }
        if (isset(self::SWITCH[$type]) && !(int) $i[self::SWITCH[$type]]) {
            throw new DomainRuleException(self::TYPES[$type] . ' is switched off in the integration settings.');
        }
        if ($idempotencyKey !== null && ($existing = $this->db->scalar('SELECT id FROM ecommerce_sync_jobs WHERE idempotency_key = ?', [$idempotencyKey]))) {
            return (int) $existing;
        }
        $lock = $i['id'] . ':' . $type;
        if ($this->db->scalar('SELECT 1 FROM ecommerce_sync_jobs WHERE active_lock = ?', [$lock])) {
            throw new DomainRuleException('A ' . strtolower(self::TYPES[$type]) . ' job is already queued or running for this integration.');
        }
        try {
            $id = $this->db->insert('ecommerce_sync_jobs', [
                'uuid' => Uuid::v4(), 'integration_id' => $i['id'], 'seller_account_id' => $i['seller_account_id'], 'job_type' => $type, 'mode' => $mode, 'trigger_source' => $trigger,
                'status' => 'pending', 'active_lock' => $lock, 'idempotency_key' => $idempotencyKey, 'parameters' => $params === [] ? null : json_encode($params),
                'max_attempts' => 5, 'run_after' => now(), 'requested_by' => $user['id'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\PDOException) {
            throw new DomainRuleException('A ' . strtolower(self::TYPES[$type]) . ' job is already queued or running for this integration.');
        }
        (new IntegrationLogger($this->db, $i, isset($user['id']) ? (int) $user['id'] : null))->forJob($id)
            ->log($this->logType($type), 'info', self::TYPES[$type] . ' queued (' . strtolower(self::MODES[$mode]) . ', ' . strtolower(self::TRIGGERS[$trigger]) . ($user ? ' by ' . $user['name'] : '') . ').');
        if ($user !== null) {
            App::activity()->log('integrations.sync_queued', 'Queued ' . strtolower(self::TYPES[$type]) . " for integration {$i['name']}", 'integration', (int) $i['id'], module: IntegrationService::MODULE,
                newValues: ['job' => $id, 'mode' => $mode] + ($params !== [] ? ['parameters' => $params] : []));
        }
        return $id;
    }

    public function find(int $id): ?array
    {
        $j = $this->db->first('SELECT j.*, i.name AS integration_name, i.adapter, i.environment, i.seller_account_id, a.name AS account_name, ru.name AS requested_by_name, cu.name AS cancelled_by_name
            FROM ecommerce_sync_jobs j JOIN ecommerce_integrations i ON i.id = j.integration_id JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id
            LEFT JOIN users ru ON ru.id = j.requested_by LEFT JOIN users cu ON cu.id = j.cancelled_by WHERE j.id = ?', [$id]);
        if ($j !== null) {
            $j['params'] = (array) json_decode((string) ($j['parameters'] ?? ''), true);
        }
        return $j;
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 200): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        foreach (['integration' => 'j.integration_id', 'type' => 'j.job_type', 'status' => 'j.status', 'trigger' => 'j.trigger_source', 'account' => 'i.seller_account_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['open'] ?? '') === '1') {
            $w .= " AND j.status IN ('pending', 'processing', 'retry_scheduled')";
        }
        if (($f['problem'] ?? '') === '1') {
            $w .= " AND j.status IN ('failed', 'partially_completed', 'retry_scheduled')";
        }
        if (($f['from'] ?? '') !== '') {
            $w .= ' AND j.created_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (($f['to'] ?? '') !== '') {
            $w .= ' AND j.created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        return $this->db->select("SELECT j.*, i.name AS integration_name, i.adapter, i.environment, a.name AS account_name, ru.name AS requested_by_name
            FROM ecommerce_sync_jobs j JOIN ecommerce_integrations i ON i.id = j.integration_id JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id
            LEFT JOIN users ru ON ru.id = j.requested_by WHERE {$w} ORDER BY j.id DESC LIMIT " . (int) $limit, $p);
    }

    /** @return list<array<string, mixed>> */
    public function items(int $jobId, string $status = ''): array
    {
        return $this->db->select('SELECT * FROM ecommerce_sync_job_items WHERE job_id = ?' . ($status !== '' ? ' AND status = ?' : '') . ' ORDER BY id LIMIT 1000',
            $status !== '' ? [$jobId, $status] : [$jobId]);
    }

    /** @param array<string, mixed> $job @param array<string, mixed> $user */
    public function cancel(array $job, string $reason, array $user): void
    {
        if (!in_array($job['status'], self::OPEN, true)) {
            throw new DomainRuleException('Only pending, running or scheduled jobs can be cancelled.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        // A running job stops at its next checkpoint; its final update only applies while it is still "processing".
        $n = $this->db->execute("UPDATE ecommerce_sync_jobs SET status = 'cancelled', active_lock = NULL, cancelled_by = ?, cancel_reason = ?, finished_at = ?, updated_at = ?
            WHERE id = ? AND status IN ('pending', 'processing', 'retry_scheduled')", [$user['id'], mb_substr($reason, 0, 255), now(), now(), $job['id']]);
        if ($n !== 1) {
            throw new DomainRuleException('The job finished before it could be cancelled.');
        }
        $i = (new IntegrationService($this->db))->find((int) $job['integration_id']);
        (new IntegrationLogger($this->db, $i, (int) $user['id']))->forJob((int) $job['id'])->log($this->logType((string) $job['job_type']), 'warning', 'Job cancelled by ' . $user['name'] . ': ' . $reason);
        App::activity()->log('integrations.sync_cancelled', 'Cancelled sync job #' . $job['id'], 'integration', (int) $job['integration_id'], module: IntegrationService::MODULE, newValues: ['reason' => $reason]);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $user */
    public function cancelQueued(array $i, string $reason, array $user): int
    {
        return $this->db->execute("UPDATE ecommerce_sync_jobs SET status = 'cancelled', active_lock = NULL, cancelled_by = ?, cancel_reason = ?, finished_at = ?, updated_at = ?
            WHERE integration_id = ? AND status IN ('pending', 'processing', 'retry_scheduled')", [$user['id'], mb_substr($reason, 0, 255), now(), now(), $i['id']]);
    }

    /**
     * Retry a finished job by hand: a new job of the same type. After a partial run only the failed records are
     * retried (selective); otherwise the same parameters are used.
     * @param array<string, mixed> $job @param array<string, mixed> $user
     */
    public function retry(array $job, array $user): int
    {
        if (!in_array($job['status'], ['failed', 'partially_completed', 'cancelled'], true)) {
            throw new DomainRuleException('Only failed, partially completed or cancelled jobs can be retried.');
        }
        $i = (new IntegrationService($this->db))->find((int) $job['integration_id']) ?? throw new DomainRuleException('Integration not found.');
        $params = (array) json_decode((string) ($job['parameters'] ?? ''), true);
        $mode = (string) $job['mode'];
        if ($job['status'] === 'partially_completed') {
            $failed = array_column($this->db->select("SELECT external_ref FROM ecommerce_sync_job_items WHERE job_id = ? AND status = 'failed' AND external_ref IS NOT NULL", [$job['id']]), 'external_ref');
            $sel = $this->selectiveFromRefs((string) $job['job_type'], $failed);
            if ($sel !== []) {
                $params = $sel;
                $mode = 'selective';
            }
        }
        $id = $this->enqueue($i, (string) $job['job_type'], $mode, 'retry', $params, $user);
        $this->db->update('ecommerce_sync_jobs', ['retry_of_id' => $job['id']], ['id' => $id]);
        return $id;
    }

    /** @param list<string> $refs @return array<string, list<string>> */
    public function selectiveFromRefs(string $type, array $refs): array
    {
        $prefix = ['inventory_push' => ['mapping:', 'mapping_ids'], 'order_import' => ['order:', 'order_ids'], 'webhook_process' => ['webhook:', 'event_ids']][$type] ?? null;
        if ($prefix === null) {
            return [];
        }
        $ids = [];
        foreach ($refs as $r) {
            if (str_starts_with((string) $r, $prefix[0])) {
                $ids[] = substr((string) $r, strlen($prefix[0]));
            }
        }
        return $ids === [] ? [] : [$prefix[1] => array_values(array_unique($ids))];
    }

    public function logType(string $type): string
    {
        return ['product_import' => 'product', 'inventory_push' => 'inventory', 'order_import' => 'order', 'webhook_process' => 'webhook'][$type] ?? 'system';
    }
}
