<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Database;

/** Reads the (already masked) integration logs with the filters of the Integration Logs page and its export. */
final class IntegrationLogQuery
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = [], int $limit = 300): array
    {
        [$w, $p] = IntegrationService::scopeSql($user, 'l.seller_account_id');
        $map = ['integration' => 'l.integration_id', 'account' => 'l.seller_account_id', 'type' => 'l.log_type', 'level' => 'l.level', 'category' => 'l.error_category', 'job' => 'l.job_id'];
        foreach ($map as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['platform'] ?? '') !== '') {
            $w .= ' AND l.seller_account_id IN (SELECT id FROM ecommerce_seller_accounts WHERE platform_id = ?)';
            $p[] = (int) $f['platform'];
        }
        if (($f['sync'] ?? '') !== '' && isset(SyncJobService::TYPES[$f['sync']])) {
            $w .= ' AND l.job_id IN (SELECT id FROM ecommerce_sync_jobs WHERE job_type = ?)';
            $p[] = $f['sync'];
        }
        if (($f['status'] ?? '') !== '') {
            $w .= ' AND l.job_id IN (SELECT id FROM ecommerce_sync_jobs WHERE status = ?)';
            $p[] = $f['status'];
        }
        if (($f['ref'] ?? '') !== '') {
            $w .= ' AND l.external_ref LIKE ?';
            $p[] = '%' . $f['ref'] . '%';
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND l.message LIKE ?';
            $p[] = '%' . $f['q'] . '%';
        }
        if (($f['from'] ?? '') !== '') {
            $w .= ' AND l.created_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (($f['to'] ?? '') !== '') {
            $w .= ' AND l.created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        return $this->db->select("SELECT l.*, i.name AS integration_name, i.environment, u.name AS user_name FROM ecommerce_sync_logs l LEFT JOIN ecommerce_integrations i ON i.id = l.integration_id
            LEFT JOIN users u ON u.id = l.created_by WHERE {$w} ORDER BY l.id DESC LIMIT " . (int) $limit, $p);
    }
}
