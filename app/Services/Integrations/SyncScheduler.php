<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;
use App\Exceptions\DomainRuleException;

/**
 * Creates scheduled jobs (called by cron through `php bin/console integrations:run`). For every active integration
 * that is not failing authentication, each sync type with an interval is queued when its last run is older than
 * the interval — and only if no job of that type is already queued or running. Queued webhook events without a
 * job get one, and due record-level retries are queued as selective jobs.
 */
final class SyncScheduler
{
    private const TYPES = [
        'product_import' => ['product_sync_enabled', 'product_interval_minutes', 'last_product_sync_at'],
        'inventory_push' => ['inventory_sync_enabled', 'inventory_interval_minutes', 'last_inventory_sync_at'],
        'order_import' => ['order_sync_enabled', 'order_interval_minutes', 'last_order_sync_at'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{queued: int, retries: int} */
    public function run(): array
    {
        $queued = 0;
        $jobs = new SyncJobService($this->db);
        foreach ($this->db->select("SELECT * FROM ecommerce_integrations WHERE status = 'active' AND connection_state <> 'authentication_failed'") as $i) {
            foreach (self::TYPES as $type => [$switch, $interval, $last]) {
                if (!(int) $i[$switch] || $i[$interval] === null) {
                    continue;
                }
                if ($i[$last] !== null && $i[$last] > now('-' . (int) $i[$interval] . ' minutes')) {
                    continue;
                }
                if ($this->db->scalar('SELECT 1 FROM ecommerce_sync_jobs WHERE active_lock = ?', [$i['id'] . ':' . $type])) {
                    continue;
                }
                try {
                    $jobs->enqueue($i, $type, 'incremental', 'scheduled', [], null);
                    $queued++;
                } catch (DomainRuleException) {
                    // not runnable right now
                }
            }
            if ($this->db->scalar("SELECT 1 FROM ecommerce_webhook_events WHERE integration_id = ? AND status = 'queued'", [$i['id']])
                && (new WebhookService($this->db))->queueProcessing($i) !== null) {
                $queued++;
            }
        }
        return ['queued' => $queued, 'retries' => (new IntegrationErrorService($this->db))->scheduleDue()];
    }
}
