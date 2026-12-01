<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\Database;

/**
 * Seller account dashboard from the account master only. No orders, sales or revenue (Phase 9); "connected"
 * counts only accounts with a verified connection, which needs the Phase 8C integrations — today it is zero.
 */
final class SellerDashboardService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function data(array $user, array $f): array
    {
        $svc = new SellerAccountService($this->db);
        $rows = $svc->list($user, array_merge($f, ['archived' => 'with']));
        $t = ['total' => 0, 'active' => 0, 'inactive' => 0, 'under_setup' => 0, 'pending_approval' => 0, 'archived' => 0, 'connected' => 0, 'disconnected' => 0, 'attention' => 0, 'expired' => 0];
        $byPlatform = [];
        $ids = [];
        foreach ($rows as $r) {
            $t['total']++;
            $t[$r['account_status']]++;
            if ($r['account_status'] === 'archived') {
                continue;
            }
            $ids[] = (int) $r['id'];
            $t['connected'] += $r['connection_status'] === 'connected' ? 1 : 0;
            $t['disconnected'] += in_array($r['connection_status'], ['disconnected', 'authentication_failed'], true) ? 1 : 0;
            $t['expired'] += $r['connection_status'] === 'credentials_expired' ? 1 : 0;
            $t['attention'] += $r['attention'] !== [] ? 1 : 0;
            $key = (int) $r['platform_id'];
            $byPlatform[$key] ??= ['id' => $key, 'name' => $r['platform_name'], 'total' => 0, 'active' => 0];
            $byPlatform[$key]['total']++;
            $byPlatform[$key]['active'] += $r['account_status'] === 'active' ? 1 : 0;
        }
        usort($byPlatform, static fn (array $a, array $b): int => $b['total'] <=> $a['total'] ?: strcmp($a['name'], $b['name']));
        $recent = array_values(array_filter($rows, static fn (array $r): bool => $r['account_status'] !== 'archived'));
        usort($recent, static fn (array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']) ?: $b['id'] <=> $a['id']);
        $attention = array_values(array_filter($recent, static fn (array $r): bool => $r['attention'] !== []));
        $hw = $ids === [] ? '1 = 0' : 'h.seller_account_id IN (' . implode(',', $ids) . ')';
        return ['totals' => $t, 'byPlatform' => $byPlatform, 'recent' => array_slice($recent, 0, 8), 'attention' => array_slice($attention, 0, 8),
            'expiring' => (new SellerCredentialService($this->db))->expiring($ids, SellerAccountService::warningDays()),
            'activity' => SellerAccountHistory::read($this->db, $hw, [], 10)];
    }
}
