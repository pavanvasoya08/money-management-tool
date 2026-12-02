<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use Closure;
use Throwable;

/**
 * The background worker. Run from cron (php bin/console integrations:run every minute) — never from a browser
 * request. It:
 *
 *  - recovers jobs whose worker died (no heartbeat for STALE_MINUTES) by scheduling a retry;
 *  - claims due jobs one at a time with a conditional UPDATE, so two workers never run the same job;
 *  - runs product import, inventory push, order import and webhook processing through the adapters;
 *  - records every item, error and log line; reschedules transient failures with exponential backoff (honouring
 *    rate-limit waits) and stops permanent ones;
 *  - stops at the next checkpoint when a person cancels a running job.
 */
final class SyncRunner
{
    public const STALE_MINUTES = 15;
    public const MAX_PAGES = 200;

    private string $worker;

    public function __construct(private readonly Database $db)
    {
        $this->worker = substr(gethostname() ?: 'worker', 0, 40) . ':' . getmypid() . ':' . bin2hex(random_bytes(3));
    }

    /**
     * Call the API; if the stored access token is rejected, refresh it once and try again (tokens can be revoked or
     * expire early). A second rejection is a real authentication failure.
     * @template T @param array<string, mixed> $i @param Closure(): T $call @return T
     */
    public static function withAuthRetry(Database $db, array $i, IntegrationContext $ctx, Closure $call): mixed
    {
        try {
            return $call();
        } catch (IntegrationException $e) {
            if ($e->category !== 'authentication' || AdapterRegistry::get((string) $i['adapter'])->authType() === 'api_key_secret'
                || in_array($e->errorCode, ['not_authorized', 'refresh_expired', 'invalid_hmac', 'shop_mismatch', 'seller_mismatch', 'missing_code', 'no_refresh_token'], true)
                || str_starts_with((string) $e->errorCode, 'lwa_') || str_starts_with((string) $e->errorCode, 'token_')) {
                throw $e;
            }
            (new AuthManager($db))->refresh($i, $ctx);
            return $call();
        }
    }

    /** Process due jobs until none are left or the limits are reached. Returns the number of jobs run. */
    public function work(int $maxJobs = 20, int $maxSeconds = 50): int
    {
        $this->recoverStale();
        $start = time();
        $n = 0;
        while ($n < $maxJobs && time() - $start < $maxSeconds) {
            $job = $this->claim();
            if ($job === null) {
                break;
            }
            $this->run($job);
            $n++;
        }
        return $n;
    }

    /** Run one claimed job (status processing). @param array<string, mixed> $job */
    public function run(array $job): void
    {
        $svc = new IntegrationService($this->db);
        $i = $svc->find((int) $job['integration_id']);
        $jobs = new SyncJobService($this->db);
        if ($i === null || $i['status'] !== 'active') {
            $this->finish($job, 'cancelled', 'The integration is not active.', null, null);
            return;
        }
        $ctx = (new IntegrationRuntime($this->db))->context($i, null, (int) $job['id']);
        $type = (string) $job['job_type'];
        $log = $ctx->log;
        $log->log($jobs->logType($type), 'info', SyncJobService::TYPES[$type] . ' started (attempt ' . $job['attempts'] . ').');
        $params = (array) json_decode((string) ($job['parameters'] ?? ''), true);
        $stats = ['total' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0];
        try {
            $summary = match ($type) {
                'product_import' => $this->productImport($i, $ctx, $job, $params, $stats),
                'inventory_push' => $this->inventoryPush($i, $ctx, $job, $params, $stats),
                'order_import' => $this->orderImport($i, $ctx, $job, $params, $stats),
                'webhook_process' => $this->webhookProcess($i, $ctx, $job, $params, $stats),
                default => throw IntegrationException::unsupported('Unknown job type.'),
            };
        } catch (JobCancelled) {
            $log->log($jobs->logType($type), 'warning', 'Stopped: the job was cancelled.');
            $this->counts($job, $stats);
            return;
        } catch (IntegrationException $e) {
            $this->counts($job, $stats);
            $this->fail($i, $job, $e, $ctx);
            return;
        } catch (Throwable $e) {
            $this->counts($job, $stats);
            $this->fail($i, $job, $e, $ctx);
            return;
        }
        $status = $stats['failed'] === 0 ? 'completed' : ($stats['ok'] + $stats['skipped'] > 0 ? 'partially_completed' : 'failed');
        $this->counts($job, $stats);
        $this->finish($job, $status, $summary, null, null);
        $col = ['product_import' => 'last_product_sync_at', 'inventory_push' => 'last_inventory_sync_at', 'order_import' => 'last_order_sync_at'][$type] ?? null;
        $this->db->execute('UPDATE ecommerce_integrations SET last_sync_at = ?' . ($col !== null ? ", {$col} = ?" : '') . ' WHERE id = ?', $col !== null ? [now(), now(), $i['id']] : [now(), $i['id']]);
        if ($i['connection_state'] !== 'connected' && $stats['ok'] > 0) {
            $svc->markConnected($i, 'Sync succeeded');
        }
        $log->log($jobs->logType($type), $status === 'completed' ? 'info' : 'warning', SyncJobService::TYPES[$type] . ' ' . strtolower(SyncJobService::STATUSES[$status]) . ': ' . $summary);
        if ($job['trigger_source'] === 'retry') {
            (new IntegrationErrorService($this->db))->afterRetryJob((int) $job['id']);
        }
    }

    // ---------------------------------------------------------------- handlers

    /** @param array<string, mixed> $i @param array<string, mixed> $job @param array<string, mixed> $params @param array<string, int> $stats */
    private function productImport(array $i, IntegrationContext $ctx, array $job, array $params, array &$stats): string
    {
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $maps = new ProductMappingService($this->db);
        $inv = new InventorySyncService($this->db);
        $rules = (new IntegrationService($this->db))->fieldRules($i);
        $created = $suggested = 0;
        $cursor = null;
        $seen = [];
        $pages = 0;
        do {
            $this->checkpoint($job);
            $page = self::withAuthRetry($this->db, $i, $ctx, static fn () => $adapter->fetchListings($ctx, $cursor));
            foreach ($page['items'] as $l) {
                $stats['total']++;
                $ref = 'listing:' . $l['listing_key'];
                try {
                    [$id, $new, $changed] = $maps->upsertListing($i, $l, $rules);
                    $seen[] = $id;
                    $created += $new ? 1 : 0;
                    if ($maps->suggest($i, $id) === 'suggested') {
                        $suggested++;
                    }
                    $inv->checkImported($i, $id, $l['marketplace_qty']);
                    $this->item($job, 'listing', $ref, 'listing', $id, 'succeeded', $new ? 'New listing' : ($changed !== [] ? 'Updated: ' . implode(', ', $changed) : 'Unchanged'));
                    $stats['ok']++;
                } catch (IntegrationException $e) {
                    $itemId = $this->item($job, 'listing', $ref, null, null, 'failed', $e->getMessage(), $e);
                    (new IntegrationErrorService($this->db))->record($i, $e, (int) $job['id'], $itemId, $ref);
                    $stats['failed']++;
                }
            }
            $cursor = $page['next'];
            $this->heartbeat($job);
        } while ($cursor !== null && ++$pages < self::MAX_PAGES);
        $removed = 0;
        if ($job['mode'] === 'full' && $cursor === null && $stats['failed'] === 0) {
            // A complete full import: listings not returned any more were removed on the marketplace.
            $q = 'UPDATE ecommerce_marketplace_listings SET removed_at = ?, updated_at = ? WHERE integration_id = ? AND removed_at IS NULL';
            $p = [now(), now(), $i['id']];
            if ($seen !== []) {
                $q .= ' AND id NOT IN (' . implode(',', array_map('intval', $seen)) . ')';
            }
            $removed = $this->db->execute($q, $p);
        }
        return "{$stats['total']} listing(s) read, {$created} new, {$suggested} SKU suggestion(s)" . ($removed > 0 ? ", {$removed} marked removed" : '') . ($cursor !== null ? ' (stopped at the page limit; run again to continue)' : '') . '.';
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $job @param array<string, mixed> $params @param array<string, int> $stats */
    private function inventoryPush(array $i, IntegrationContext $ctx, array $job, array $params, array &$stats): string
    {
        $inv = new InventorySyncService($this->db);
        $only = isset($params['mapping_ids']) ? array_map('strval', (array) $params['mapping_ids']) : null;
        $override = !empty($params['override_conflict']);
        $count = ['pushed' => 0, 'unchanged' => 0, 'skipped' => 0, 'conflict' => 0];
        $errors = new IntegrationErrorService($this->db);
        foreach ($inv->mappings($i, $only) as $m) {
            $this->checkpoint($job);
            $stats['total']++;
            $ref = 'mapping:' . $m['id'];
            try {
                $r = self::withAuthRetry($this->db, $i, $ctx, fn () => $inv->push($i, $ctx, $m, (int) $job['id'], $override));
                $count[$r] = ($count[$r] ?? 0) + 1;
                $this->item($job, 'inventory', $ref, 'product_mapping', (int) $m['id'], in_array($r, ['pushed', 'unchanged'], true) ? 'succeeded' : 'skipped', ucfirst($r) . ' — ' . ($m['listing_sku'] ?? ''));
                $r === 'pushed' || $r === 'unchanged' ? $stats['ok']++ : $stats['skipped']++;
                if (in_array($r, ['pushed', 'unchanged'], true)) {
                    $errors->closeFor($i, $ref);
                }
            } catch (IntegrationException $e) {
                if ($e->category === 'rate_limit' || ($e->category === 'authentication')) {
                    throw $e; // the whole job waits / stops
                }
                $itemId = $this->item($job, 'inventory', $ref, 'product_mapping', (int) $m['id'], 'failed', $e->getMessage(), $e);
                $errors->record($i, $e, (int) $job['id'], $itemId, $ref);
                $stats['failed']++;
            }
            $this->heartbeat($job);
        }
        return "{$stats['total']} mapping(s): {$count['pushed']} pushed, {$count['unchanged']} unchanged, {$count['conflict']} conflict(s), {$count['skipped']} skipped, {$stats['failed']} failed.";
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $job @param array<string, mixed> $params @param array<string, int> $stats */
    private function orderImport(array $i, IntegrationContext $ctx, array $job, array $params, array &$stats): string
    {
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $orders = new OrderImportService($this->db);
        $errors = new IntegrationErrorService($this->db);
        $count = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
        $handle = function (array $o) use ($i, $job, $orders, $errors, &$count, &$stats): void {
            $ref = 'order:' . ($o['external_order_id'] ?? '?');
            $stats['total']++;
            try {
                $r = $orders->upsert($i, $o);
                $count[$r]++;
                $this->item($job, 'order', $ref, 'order_import', null, 'succeeded', ucfirst($r));
                $stats['ok']++;
                $errors->closeFor($i, $ref);
            } catch (IntegrationException $e) {
                $itemId = $this->item($job, 'order', $ref, null, null, 'failed', $e->getMessage(), $e);
                $errors->record($i, $e, (int) $job['id'], $itemId, $ref);
                $stats['failed']++;
            }
        };
        if (isset($params['order_ids'])) {
            foreach ((array) $params['order_ids'] as $ext) {
                $this->checkpoint($job);
                try {
                    $o = self::withAuthRetry($this->db, $i, $ctx, static fn () => $adapter->fetchOrder($ctx, (string) $ext));
                } catch (IntegrationException $e) {
                    if (in_array($e->category, ['rate_limit', 'authentication'], true)) {
                        throw $e;
                    }
                    $stats['total']++;
                    $itemId = $this->item($job, 'order', 'order:' . $ext, null, null, 'failed', $e->getMessage(), $e);
                    $errors->record($i, $e, (int) $job['id'], $itemId, 'order:' . $ext);
                    $stats['failed']++;
                    continue;
                }
                $handle($o);
            }
            $ingested = $orders->ingestPending();
            return "{$stats['total']} order(s) re-read: {$count['created']} new, {$count['updated']} updated, {$count['unchanged']} unchanged." . $this->ingestNote($ingested);
        }
        $since = $job['mode'] === 'full' ? null : ($i['order_cursor'] ?: null);
        $cursor = null;
        $high = $since;
        $pages = 0;
        do {
            $this->checkpoint($job);
            $page = self::withAuthRetry($this->db, $i, $ctx, static fn () => $adapter->fetchOrders($ctx, $since, $cursor));
            foreach ($page['items'] as $o) {
                $handle($o);
            }
            if ($page['high_water'] !== null && ($high === null || $page['high_water'] > $high)) {
                $high = $page['high_water'];
            }
            $cursor = $page['next'];
            $this->heartbeat($job);
        } while ($cursor !== null && ++$pages < self::MAX_PAGES);
        // Advance the incremental cursor only after a complete, error-free run, so nothing is skipped.
        if ($cursor === null && $stats['failed'] === 0 && $high !== null) {
            $this->db->update('ecommerce_integrations', ['order_cursor' => $high], ['id' => $i['id']]);
        }
        $ingested = $orders->ingestPending();
        return "{$stats['total']} order(s) read: {$count['created']} new, {$count['updated']} updated, {$count['unchanged']} unchanged." . $this->ingestNote($ingested);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $job @param array<string, mixed> $params @param array<string, int> $stats */
    private function webhookProcess(array $i, IntegrationContext $ctx, array $job, array $params, array &$stats): string
    {
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $hooks = new WebhookService($this->db);
        $orders = new OrderImportService($this->db);
        $errors = new IntegrationErrorService($this->db);
        $sql = "SELECT * FROM ecommerce_webhook_events WHERE integration_id = ? AND status = 'queued'";
        $p = [$i['id']];
        if (isset($params['event_ids'])) {
            $ids = array_map('strval', (array) $params['event_ids']);
            $sql = 'SELECT * FROM ecommerce_webhook_events WHERE integration_id = ? AND status IN (\'queued\', \'failed\') AND external_event_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $p = array_merge($p, $ids);
        }
        $productChanged = false;
        foreach ($this->db->select($sql . ' ORDER BY id LIMIT 500', $p) as $ev) {
            $this->checkpoint($job);
            $stats['total']++;
            $ref = 'webhook:' . $ev['external_event_id'];
            $this->db->update('ecommerce_webhook_events', ['status' => 'processing', 'attempts' => (int) $ev['attempts'] + 1, 'job_id' => $job['id'], 'updated_at' => now()], ['id' => $ev['id']]);
            try {
                $payload = $hooks->payload($ev);
                $kind = str_starts_with((string) $ev['topic'], 'order') ? 'order' : 'product';
                if ($kind === 'order') {
                    $ext = (string) ($payload['admin_graphql_api_id'] ?? $payload['id'] ?? '');
                    if ($ext === '') {
                        throw new IntegrationException('The webhook payload has no order id.', 'data', false, 'no_order_id');
                    }
                    // Never trust the webhook body for order data: read the order from the API.
                    $o = self::withAuthRetry($this->db, $i, $ctx, static fn () => $adapter->fetchOrder($ctx, $ext));
                    $r = $orders->upsert($i, $o);
                    $msg = 'Order ' . ($o['display_ref'] ?? $ext) . ': ' . $r;
                } else {
                    $productChanged = true;
                    $msg = 'Product / inventory change noted; a product import is queued.';
                }
                $this->db->update('ecommerce_webhook_events', ['status' => 'processed', 'processed_at' => now(), 'error' => null, 'updated_at' => now()], ['id' => $ev['id']]);
                $this->item($job, 'webhook_event', $ref, 'webhook_event', (int) $ev['id'], 'succeeded', $msg);
                $errors->closeFor($i, $ref);
                $stats['ok']++;
            } catch (IntegrationException $e) {
                $this->db->update('ecommerce_webhook_events', ['status' => in_array($e->category, ['rate_limit', 'authentication'], true) ? 'queued' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 500), 'updated_at' => now()], ['id' => $ev['id']]);
                if (in_array($e->category, ['rate_limit', 'authentication'], true)) {
                    throw $e;
                }
                $itemId = $this->item($job, 'webhook_event', $ref, 'webhook_event', (int) $ev['id'], 'failed', $e->getMessage(), $e);
                $errors->record($i, $e, (int) $job['id'], $itemId, $ref);
                $stats['failed']++;
            }
            $this->heartbeat($job);
        }
        if ($productChanged && (int) $i['product_sync_enabled']) {
            try {
                (new SyncJobService($this->db))->enqueue($i, 'product_import', 'incremental', 'webhook', [], null);
            } catch (DomainRuleException) {
                // a product import is already queued
            }
        }
        $ingested = $orders->ingestPending();
        return "{$stats['total']} event(s): {$stats['ok']} processed, {$stats['failed']} failed." . $this->ingestNote($ingested);
    }

    // ---------------------------------------------------------------- job bookkeeping

    /** @return array<string, mixed>|null */
    private function claim(): ?array
    {
        foreach ($this->db->select("SELECT id FROM ecommerce_sync_jobs WHERE status IN ('pending', 'retry_scheduled') AND (run_after IS NULL OR run_after <= ?) ORDER BY run_after, id LIMIT 10", [now()]) as $r) {
            $n = $this->db->execute("UPDATE ecommerce_sync_jobs SET status = 'processing', locked_by = ?, started_at = COALESCE(started_at, ?), heartbeat_at = ?, attempts = attempts + 1, updated_at = ?
                WHERE id = ? AND status IN ('pending', 'retry_scheduled')", [$this->worker, now(), now(), now(), $r['id']]);
            if ($n === 1) {
                return $this->db->first('SELECT * FROM ecommerce_sync_jobs WHERE id = ?', [$r['id']]);
            }
        }
        return null;
    }

    private function recoverStale(): void
    {
        foreach ($this->db->select("SELECT * FROM ecommerce_sync_jobs WHERE status = 'processing' AND (heartbeat_at IS NULL OR heartbeat_at < ?)", [now('-' . self::STALE_MINUTES . ' minutes')]) as $j) {
            $exhausted = (int) $j['attempts'] >= (int) $j['max_attempts'];
            $this->db->execute("UPDATE ecommerce_sync_jobs SET status = ?, active_lock = CASE WHEN ? = 'failed' THEN NULL ELSE active_lock END, run_after = ?, error_category = 'network',
                error_message = 'The worker stopped responding; the job was recovered.', finished_at = CASE WHEN ? = 'failed' THEN ? ELSE NULL END, updated_at = ? WHERE id = ? AND status = 'processing'",
                [$exhausted ? 'failed' : 'retry_scheduled', $exhausted ? 'failed' : 'retry', now('+60 seconds'), $exhausted ? 'failed' : 'retry', now(), now(), $j['id']]);
            $i = (new IntegrationService($this->db))->find((int) $j['integration_id']);
            if ($i !== null) {
                (new IntegrationLogger($this->db, $i))->forJob((int) $j['id'])->log('retry', 'warning', 'Job #' . $j['id'] . ' had no heartbeat for ' . self::STALE_MINUTES . ' minutes and was ' . ($exhausted ? 'marked failed.' : 'rescheduled.'));
            }
        }
    }

    /** Stop if a person cancelled the job. @param array<string, mixed> $job */
    private function checkpoint(array $job): void
    {
        if ($this->db->scalar('SELECT status FROM ecommerce_sync_jobs WHERE id = ?', [$job['id']]) !== 'processing') {
            throw new JobCancelled();
        }
    }

    /** @param array<string, mixed> $job */
    private function heartbeat(array $job): void
    {
        $this->db->execute("UPDATE ecommerce_sync_jobs SET heartbeat_at = ? WHERE id = ? AND status = 'processing'", [now(), $job['id']]);
    }

    /** @param array<string, mixed> $job @param array<string, int> $stats */
    private function counts(array $job, array $stats): void
    {
        $this->db->execute('UPDATE ecommerce_sync_jobs SET total_items = ?, succeeded_items = ?, failed_items = ?, skipped_items = ? WHERE id = ?',
            [$stats['total'], $stats['ok'], $stats['failed'], $stats['skipped'], $job['id']]);
    }

    /** @param array<string, mixed> $job */
    private function finish(array $job, string $status, string $summary, ?string $category, ?string $error, ?string $runAfter = null): void
    {
        $open = $status === 'retry_scheduled';
        $this->db->execute("UPDATE ecommerce_sync_jobs SET status = ?, summary = ?, error_category = ?, error_message = ?, run_after = COALESCE(?, run_after), finished_at = ?,
            active_lock = CASE WHEN ? = 1 THEN active_lock ELSE NULL END, locked_by = NULL, updated_at = ? WHERE id = ? AND status = 'processing'",
            [$status, mb_substr($summary, 0, 500), $category, $error !== null ? mb_substr(Masker::text($error), 0, 500) : null, $runAfter, $open ? null : now(), $open ? 1 : 0, now(), $job['id']]);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $job */
    private function fail(array $i, array $job, Throwable $e, IntegrationContext $ctx): void
    {
        $ie = $e instanceof IntegrationException ? $e : null;
        $category = $ie?->category ?? 'server';
        $retryable = $ie?->retryable ?? false;
        $msg = $ie !== null ? $e->getMessage() : 'Unexpected error: ' . (new \ReflectionClass($e))->getShortName();
        if ($ie === null) {
            \App\Core\Logger::error('Integration job #' . $job['id'] . ' crashed: ' . Masker::text($e->getMessage()), ['exception' => $e::class]);
        }
        if ($category === 'authentication') {
            (new AuthManager($this->db))->markFailed($i, $msg);
        }
        $errorId = (new IntegrationErrorService($this->db))->record($i, $e, (int) $job['id'], null, 'job:' . $job['id']);
        $type = (string) $job['job_type'];
        if ($retryable && (int) $job['attempts'] < (int) $job['max_attempts']) {
            $wait = IntegrationErrorService::backoff((int) $job['attempts'], $ie?->retryAfter);
            $this->finish($job, 'retry_scheduled', 'Will retry: ' . $msg, $category, $msg, now('+' . $wait . ' seconds'));
            $this->db->update('ecommerce_integration_errors', ['status' => 'retry_scheduled', 'retry_count' => (int) $job['attempts'], 'next_retry_at' => now('+' . $wait . ' seconds'), 'updated_at' => now()], ['id' => $errorId]);
            $ctx->log->log('retry', 'warning', SyncJobService::TYPES[$type] . ' will be retried in ' . $wait . ' s (attempt ' . $job['attempts'] . ' of ' . $job['max_attempts'] . '): ' . $msg, [], null, $category);
            return;
        }
        $this->finish($job, 'failed', $msg, $category, $msg);
        $this->db->update('ecommerce_integration_errors', ['status' => $retryable ? 'open' : 'permanent', 'retry_count' => (int) $job['attempts'], 'updated_at' => now()], ['id' => $errorId]);
        $ctx->log->log('error', 'error', SyncJobService::TYPES[$type] . ' failed' . ($retryable ? ' after ' . $job['attempts'] . ' attempts' : ' (not retried automatically: ' . IntegrationException::CATEGORIES[$category] . ')') . ': ' . $msg, [], null, $category);
    }

    /** @param array<string, mixed> $job */
    private function item(array $job, string $type, ?string $ref, ?string $internalType, ?int $internalId, string $status, string $message, ?IntegrationException $e = null): int
    {
        return $this->db->insert('ecommerce_sync_job_items', ['job_id' => $job['id'], 'item_type' => $type, 'external_ref' => $ref !== null ? mb_substr($ref, 0, 150) : null,
            'internal_type' => $internalType, 'internal_id' => $internalId, 'status' => $status, 'message' => mb_substr(Masker::text($message), 0, 500), 'error_category' => $e?->category,
            'retryable' => $e?->retryable ? 1 : 0, 'attempts' => (int) $job['attempts'], 'created_at' => now(), 'updated_at' => now()]);
    }

    private function ingestNote(int $ingested): string
    {
        return OrderIngestion::available() ? " {$ingested} handed to order management." : ' Imported orders wait in the pending-import queue (order management is Phase 9).';
    }
}
