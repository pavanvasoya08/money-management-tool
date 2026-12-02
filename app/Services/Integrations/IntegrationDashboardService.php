<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;

/**
 * Integration dashboard and API health figures — computed only from real records (integrations, connections,
 * jobs, errors, logs). Fixture (test) integrations are counted separately so they never inflate the real figures.
 */
final class IntegrationDashboardService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @return array<string, mixed> */
    public function data(array $user, bool $includeFixtures = false): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        $w .= " AND i.status <> 'archived'" . ($includeFixtures ? '' : " AND i.environment <> 'fixture'");
        $t = $this->db->first("SELECT COUNT(*) AS total, SUM(CASE WHEN i.connection_state = 'connected' THEN 1 ELSE 0 END) AS connected,
                SUM(CASE WHEN i.connection_state IN ('not_connected', 'disconnected') THEN 1 ELSE 0 END) AS disconnected,
                SUM(CASE WHEN i.connection_state = 'error' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN i.connection_state = 'authentication_failed' THEN 1 ELSE 0 END) AS auth_failed,
                SUM(CASE WHEN i.status = 'active' THEN 1 ELSE 0 END) AS active, MAX(i.last_sync_at) AS last_sync
            FROM ecommerce_integrations i WHERE {$w}", $p) ?? [];
        $jobs = $this->db->first("SELECT SUM(CASE WHEN j.status IN ('pending', 'retry_scheduled') THEN 1 ELSE 0 END) AS pending, SUM(CASE WHEN j.status = 'processing' THEN 1 ELSE 0 END) AS running,
                SUM(CASE WHEN j.status = 'failed' AND j.created_at >= ? THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN j.status = 'partially_completed' AND j.created_at >= ? THEN 1 ELSE 0 END) AS partial
            FROM ecommerce_sync_jobs j JOIN ecommerce_integrations i ON i.id = j.integration_id WHERE {$w}", array_merge([now('-7 days'), now('-7 days')], $p)) ?? [];
        $errors = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_integration_errors e JOIN ecommerce_integrations i ON i.id = e.integration_id WHERE {$w} AND e.status IN ('open', 'retry_scheduled', 'permanent')", $p);
        $conflicts = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_sync_conflicts c JOIN ecommerce_integrations i ON i.id = c.integration_id WHERE {$w} AND c.status = 'open'", $p);
        $byType = [];
        foreach ($this->db->select("SELECT j.job_type, j.status, j.finished_at, j.summary, j.integration_id, i.name FROM ecommerce_sync_jobs j JOIN ecommerce_integrations i ON i.id = j.integration_id
            WHERE {$w} AND j.id IN (SELECT MAX(j2.id) FROM ecommerce_sync_jobs j2 WHERE j2.status NOT IN ('pending', 'processing') GROUP BY j2.integration_id, j2.job_type) ORDER BY j.finished_at DESC", $p) as $r) {
            $byType[$r['job_type']][] = $r;
        }
        $mapping = (new ProductMappingService($this->db))->counts($user);
        $orders = $this->db->first("SELECT COUNT(*) AS total, SUM(CASE WHEN o.import_status = 'pending_ingestion' THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN o.import_status = 'needs_review' THEN 1 ELSE 0 END) AS review
            FROM ecommerce_order_imports o JOIN ecommerce_integrations i ON i.id = o.integration_id WHERE {$w}", $p) ?? [];
        $inv = $this->db->first("SELECT SUM(CASE WHEN r.status = 'pushed' THEN 1 ELSE 0 END) AS pushed, SUM(CASE WHEN r.status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN r.status = 'conflict' THEN 1 ELSE 0 END) AS conflicts, MAX(r.created_at) AS last
            FROM ecommerce_inventory_sync_records r JOIN ecommerce_integrations i ON i.id = r.integration_id WHERE {$w} AND r.created_at >= ?", array_merge($p, [now('-7 days')])) ?? [];
        $fixtures = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_integrations i WHERE " . IntegrationService::scopeSql($user, 'i.seller_account_id')[0] . " AND i.environment = 'fixture' AND i.status <> 'archived'",
            IntegrationService::scopeSql($user, 'i.seller_account_id')[1]);
        return [
            'totals' => array_map(static fn ($v) => is_numeric($v) ? (int) $v : $v, $t + ['total' => 0]), 'jobs' => array_map('intval', $jobs + ['pending' => 0]),
            'errors' => $errors, 'conflicts' => $conflicts, 'latest' => $byType, 'mapping' => $mapping, 'orders' => array_map('intval', $orders + ['total' => 0]),
            'inventory' => ['pushed' => (int) ($inv['pushed'] ?? 0), 'failed' => (int) ($inv['failed'] ?? 0), 'conflicts' => (int) ($inv['conflicts'] ?? 0), 'last' => $inv['last'] ?? null],
            'health' => $this->health($user, $includeFixtures), 'fixtures' => $fixtures,
        ];
    }

    /** Per-integration API health from the connection records and the last 24 h of request logs. @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function health(array $user, bool $includeFixtures = true): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'i.seller_account_id');
        $w .= " AND i.status <> 'archived'" . ($includeFixtures ? '' : " AND i.environment <> 'fixture'");
        return $this->db->select("SELECT i.id, i.name, i.adapter, i.environment, i.status, i.connection_state, a.name AS account_name, c.health, c.auth_status, c.last_success_at, c.last_failure_at,
                c.last_error_category, c.consecutive_failures, c.last_latency_ms, c.throttled_until, c.rate_limit_state, c.access_expires_at, c.refresh_expires_at,
                (SELECT COUNT(*) FROM ecommerce_sync_logs s WHERE s.integration_id = i.id AND s.log_type = 'request' AND s.created_at >= ?) AS calls_24h,
                (SELECT COUNT(*) FROM ecommerce_sync_logs s WHERE s.integration_id = i.id AND s.log_type = 'request' AND s.level = 'error' AND s.created_at >= ?) AS errors_24h,
                (SELECT AVG(s.duration_ms) FROM ecommerce_sync_logs s WHERE s.integration_id = i.id AND s.log_type = 'request' AND s.http_status IS NOT NULL AND s.created_at >= ?) AS avg_ms_24h,
                (SELECT COUNT(*) FROM ecommerce_api_rate_limit_logs r WHERE r.integration_id = i.id AND r.created_at >= ?) AS throttles_24h
            FROM ecommerce_integrations i JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id LEFT JOIN ecommerce_api_connections c ON c.integration_id = i.id
            WHERE {$w} ORDER BY i.name", array_merge([now('-1 day'), now('-1 day'), now('-1 day'), now('-1 day')], $p));
    }
}
