<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Ecommerce\SellerAccountScope;
use App\Services\Ecommerce\SellerAccountService;
use App\Support\Qty;
use App\Support\Uuid;

/**
 * Marketplace integrations: one per seller account and adapter. Visibility follows the Phase 8B seller-account
 * record scope (an integration is visible exactly when its seller account is).
 *
 * Status (draft → active ⇄ paused → archived) is the ERP's decision to sync; connection state is set only from
 * real API results (test connection, authorization, sync calls). An integration can be activated only after a
 * verified, successful test connection.
 */
final class IntegrationService
{
    public const MODULE = 'marketplace_integrations';
    public const STATUSES = ['draft' => 'Draft', 'active' => 'Active', 'paused' => 'Paused', 'archived' => 'Archived'];
    public const CONNECTION = ['not_connected' => 'Not connected', 'connected' => 'Connected', 'disconnected' => 'Disconnected', 'authentication_failed' => 'Authentication failed', 'error' => 'Connection error'];
    public const ENVIRONMENTS = ['production' => 'Production (live marketplace)', 'sandbox' => 'Sandbox (marketplace test endpoint)', 'fixture' => 'Test fixture (recorded responses — not a marketplace)'];
    public const POLICIES = ['manual_review' => 'Manual review (conflict queue)', 'erp' => 'ERP wins (push ERP quantity, logged)', 'marketplace' => 'Marketplace wins (do not push)'];
    public const FIELDS = ['title' => 'Listing title', 'listing_status' => 'Listing status', 'sku' => 'SKU', 'attributes' => 'Attributes', 'price' => 'Price', 'inventory' => 'Inventory quantity'];
    public const FIELD_DIRECTIONS = ['import_only' => 'Import from marketplace (ERP master data unchanged)', 'erp_to_marketplace' => 'ERP → marketplace', 'disabled' => 'Do not sync'];
    /** Fields that may be pushed to the marketplace and by which adapters. */
    public const PUSHABLE = ['inventory' => ['shopify', 'woocommerce', 'amazon_sp_api']];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user @return array{0: string, 1: list<int>} */
    public static function scopeSql(array $user, string $column): array
    {
        return SellerAccountScope::sql($user, $column);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $r = $this->db->first('SELECT i.*, a.name AS account_name, a.account_code, a.platform_id, a.account_status, a.connection_status AS account_connection, p.name AS platform_name,
                c.auth_type, c.auth_status, c.health, c.access_expires_at, c.refresh_expires_at, c.access_token_hint, c.refresh_token_hint, c.authorized_at, c.last_success_at, c.last_failure_at,
                c.last_error_category, c.consecutive_failures, c.last_latency_ms, c.throttled_until, c.rate_limit_state, c.scopes, c.external_account_ref, c.last_auth_error, c.auth_failures,
                c.last_refreshed_at, au.name AS authorized_by_name
            FROM ecommerce_integrations i JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id JOIN ecommerce_platforms p ON p.id = a.platform_id
            LEFT JOIN ecommerce_api_connections c ON c.integration_id = i.id LEFT JOIN users au ON au.id = c.authorized_by WHERE i.id = ?', [$id]);
        if ($r !== null) {
            $r['config'] = (array) json_decode((string) ($r['config'] ?? ''), true);
        }
        return $r;
    }

    /** Find within the user's scope (404 outside). @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $i = $this->find($id);
        if ($i === null || !SellerAccountScope::allows($user, (int) $i['seller_account_id'])) {
            throw new HttpException(404, 'Integration not found.');
        }
        return $i;
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = []): array
    {
        [$w, $p] = self::scopeSql($user, 'i.seller_account_id');
        foreach (['adapter' => 'i.adapter', 'status' => 'i.status', 'connection' => 'i.connection_state', 'account' => 'i.seller_account_id', 'environment' => 'i.environment', 'platform' => 'a.platform_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['archived'] ?? '') !== '1') {
            $w .= " AND i.status <> 'archived'";
        }
        if (($f['q'] ?? '') !== '') {
            $w .= ' AND (i.name LIKE ? OR a.name LIKE ? OR a.account_code LIKE ?)';
            array_push($p, '%' . $f['q'] . '%', '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        }
        return $this->db->select("SELECT i.*, a.name AS account_name, a.account_code, p.name AS platform_name, c.auth_status, c.health, c.last_success_at, c.access_expires_at, c.throttled_until,
                (SELECT COUNT(*) FROM ecommerce_sync_jobs j WHERE j.integration_id = i.id AND j.status IN ('pending', 'processing', 'retry_scheduled')) AS active_jobs,
                (SELECT COUNT(*) FROM ecommerce_integration_errors e WHERE e.integration_id = i.id AND e.status IN ('open', 'retry_scheduled', 'permanent')) AS open_errors,
                (SELECT COUNT(*) FROM ecommerce_marketplace_listings l WHERE l.integration_id = i.id AND l.removed_at IS NULL) AS listings,
                (SELECT COUNT(*) FROM ecommerce_product_mappings m WHERE m.integration_id = i.id AND m.status = 'approved') AS mapped
            FROM ecommerce_integrations i JOIN ecommerce_seller_accounts a ON a.id = i.seller_account_id JOIN ecommerce_platforms p ON p.id = a.platform_id
            LEFT JOIN ecommerce_api_connections c ON c.integration_id = i.id WHERE {$w} ORDER BY i.status = 'archived', a.name, i.name", $p);
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function create(array $data, array $actor): int
    {
        $adapterKey = (string) ($data['adapter'] ?? '');
        if (!AdapterRegistry::has($adapterKey)) {
            throw ValidationException::withMessage('adapter', 'Choose a supported platform API.');
        }
        $adapter = AdapterRegistry::get($adapterKey);
        $accountId = (int) ($data['seller_account_id'] ?? 0);
        $account = (new SellerAccountService($this->db))->find($accountId);
        if ($account === null || !SellerAccountScope::allows($actor, $accountId)) {
            throw ValidationException::withMessage('seller_account_id', 'Choose a seller account.');
        }
        if ($account['account_status'] === 'archived') {
            throw ValidationException::withMessage('seller_account_id', 'The seller account is archived.');
        }
        $env = (string) ($data['environment'] ?? 'production');
        if (!isset(self::ENVIRONMENTS[$env])) {
            throw ValidationException::withMessage('environment', 'Choose an environment.');
        }
        if ($env === 'fixture' && !IntegrationRuntime::fixturesAllowed()) {
            throw ValidationException::withMessage('environment', 'Test-fixture integrations are not available in production.');
        }
        if ($env === 'sandbox' && $adapterKey !== 'amazon_sp_api') {
            throw ValidationException::withMessage('environment', 'Only Amazon SP-API offers a separate sandbox endpoint. Use a Shopify development store or a WooCommerce staging site as "production".');
        }
        if ($this->db->scalar('SELECT 1 FROM ecommerce_integrations WHERE seller_account_id = ? AND adapter = ?', [$accountId, $adapterKey])) {
            throw ValidationException::withMessage('adapter', 'This seller account already has a ' . $adapter->name() . ' integration.');
        }
        $name = trim((string) ($data['name'] ?? '')) ?: $account['name'] . ' — ' . $adapter->name();
        $config = $adapter->normalizeConfig((array) ($data['config'] ?? []), $env);
        $now = now();
        $id = $this->db->transaction(function () use ($accountId, $adapterKey, $adapter, $name, $env, $config, $actor, $now): int {
            $id = $this->db->insert('ecommerce_integrations', [
                'uuid' => Uuid::v4(), 'seller_account_id' => $accountId, 'adapter' => $adapterKey, 'name' => mb_substr($name, 0, 150), 'environment' => $env, 'status' => 'draft',
                'connection_state' => 'not_connected', 'api_version' => $adapter->apiVersion(), 'config' => json_encode($config, JSON_UNESCAPED_SLASHES), 'webhook_token' => bin2hex(random_bytes(20)),
                'product_sync_enabled' => 1, 'inventory_sync_enabled' => 0, 'order_sync_enabled' => 0, 'price_sync_enabled' => 0, 'safety_stock' => '0.0000', 'conflict_policy' => 'manual_review',
                'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => $now, 'updated_at' => $now,
            ]);
            $this->db->insert('ecommerce_api_connections', ['uuid' => Uuid::v4(), 'integration_id' => $id, 'auth_type' => $adapter->authType(), 'auth_status' => 'not_authorized',
                'health' => 'unknown', 'created_at' => $now, 'updated_at' => $now]);
            foreach (['title' => 'import_only', 'listing_status' => 'import_only', 'sku' => 'import_only', 'attributes' => 'import_only', 'price' => 'disabled', 'inventory' => 'erp_to_marketplace'] as $field => $dir) {
                $this->db->insert('ecommerce_sync_field_rules', ['integration_id' => $id, 'field' => $field, 'direction' => $dir, 'created_by' => (int) $actor['id'], 'created_at' => $now, 'updated_at' => $now]);
            }
            return $id;
        });
        $i = $this->find($id);
        (new IntegrationLogger($this->db, $i, (int) $actor['id']))->log('system', 'info', 'Integration created (' . self::ENVIRONMENTS[$env] . ') by ' . $actor['name'] . '.');
        App::activity()->log('integrations.created', "Created integration {$name}", 'integration', $id, module: self::MODULE, newValues: ['adapter' => $adapterKey, 'environment' => $env, 'config' => $config]);
        return $id;
    }

    /** Settings: name, adapter config, sync switches, schedules, inventory rules, conflict policy. @param array<string, mixed> $i @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function update(array $i, array $data, array $actor): void
    {
        $this->assertWritable($i);
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $config = $adapter->normalizeConfig(array_merge($i['config'], (array) ($data['config'] ?? [])), (string) $i['environment']);
        $set = ['name' => mb_substr(trim((string) ($data['name'] ?? $i['name'])) ?: (string) $i['name'], 0, 150), 'config' => json_encode($config, JSON_UNESCAPED_SLASHES)];
        foreach (['product', 'inventory', 'order'] as $k) {
            $set[$k . '_sync_enabled'] = !empty($data[$k . '_sync_enabled']) ? 1 : 0;
            $iv = trim((string) ($data[$k . '_interval_minutes'] ?? ''));
            if ($iv !== '' && (!ctype_digit($iv) || (int) $iv < 5 || (int) $iv > 10080)) {
                throw ValidationException::withMessage($k . '_interval_minutes', 'Use 5 to 10080 minutes, or leave empty for manual only.');
            }
            $set[$k . '_interval_minutes'] = $iv === '' ? null : (int) $iv;
        }
        if ($set['inventory_sync_enabled'] && !in_array('inventory', $adapter->capabilities(), true)) {
            throw ValidationException::withMessage('inventory_sync_enabled', $adapter->name() . ' does not support inventory sync.');
        }
        $set['price_sync_enabled'] = 0; // no adapter pushes prices in Phase 8C (see PUSHABLE)
        $safety = Qty::parse((string) ($data['safety_stock'] ?? '0') ?: '0');
        if ($safety === null) {
            throw ValidationException::withMessage('safety_stock', 'Enter a quantity (0 or more).');
        }
        $limit = trim((string) ($data['max_qty_limit'] ?? ''));
        $limitQ = $limit === '' ? null : Qty::parse($limit);
        if ($limit !== '' && $limitQ === null) {
            throw ValidationException::withMessage('max_qty_limit', 'Enter a quantity, or leave empty for no limit.');
        }
        $policy = (string) ($data['conflict_policy'] ?? $i['conflict_policy']);
        if (!isset(self::POLICIES[$policy])) {
            throw ValidationException::withMessage('conflict_policy', 'Choose a conflict policy.');
        }
        $set += ['safety_stock' => Qty::toDb($safety), 'max_qty_limit' => $limitQ === null ? null : Qty::toDb($limitQ), 'conflict_policy' => $policy,
            'updated_by' => (int) $actor['id'], 'updated_at' => now()];
        $old = array_intersect_key($i, $set);
        $this->db->update('ecommerce_integrations', $set, ['id' => $i['id']]);
        foreach ((array) ($data['rules'] ?? []) as $field => $dir) {
            $this->setFieldRule($i, (string) $field, (string) $dir, $actor);
        }
        App::activity()->log('integrations.updated', "Updated integration {$i['name']}", 'integration', (int) $i['id'], module: self::MODULE,
            oldValues: array_diff_key($old, ['updated_at' => 1, 'updated_by' => 1]), newValues: array_diff_key($set, ['updated_at' => 1, 'updated_by' => 1]));
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $actor */
    public function setFieldRule(array $i, string $field, string $dir, array $actor): void
    {
        if (!isset(self::FIELDS[$field]) || !isset(self::FIELD_DIRECTIONS[$dir])) {
            throw ValidationException::withMessage('rules', 'Choose a valid sync rule.');
        }
        if ($dir === 'erp_to_marketplace' && !in_array((string) $i['adapter'], self::PUSHABLE[$field] ?? [], true)) {
            throw ValidationException::withMessage('rules.' . $field, self::FIELDS[$field] . ' cannot be sent to this marketplace by the ERP (not implemented). Choose import only or do not sync.');
        }
        $this->db->execute('UPDATE ecommerce_sync_field_rules SET direction = ?, updated_by = ?, updated_at = ? WHERE integration_id = ? AND field = ?', [$dir, $actor['id'], now(), $i['id'], $field]);
    }

    /** @param array<string, mixed> $i @return array<string, string> field => direction */
    public function fieldRules(array $i): array
    {
        $out = [];
        foreach ($this->db->select('SELECT field, direction FROM ecommerce_sync_field_rules WHERE integration_id = ?', [$i['id']]) as $r) {
            $out[$r['field']] = $r['direction'];
        }
        return $out + array_fill_keys(array_keys(self::FIELDS), 'disabled');
    }

    /**
     * Test the connection with a real, read-only API call. Only a successful call marks the integration (and the
     * Phase 8B seller account, for real environments) connected; a rejected credential marks it failed.
     * @param array<string, mixed> $i @param array<string, mixed> $actor @return array{account: string, details: array<string, string>}
     */
    public function testConnection(array $i, array $actor): array
    {
        if ($i['status'] === 'archived') {
            throw new DomainRuleException('The integration is archived.');
        }
        $runtime = new IntegrationRuntime($this->db);
        $ctx = $runtime->context($i, (int) $actor['id']);
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        try {
            $result = SyncRunner::withAuthRetry($this->db, $i, $ctx, static fn () => $adapter->testConnection($ctx));
        } catch (IntegrationException $e) {
            if ($e->category === 'authentication') {
                (new AuthManager($this->db))->markFailed($i, $e->getMessage());
            } else {
                $this->db->update('ecommerce_integrations', ['connection_state' => 'error', 'status_reason' => mb_substr(Masker::text($e->getMessage()), 0, 255), 'updated_at' => now()], ['id' => $i['id']]);
            }
            (new IntegrationErrorService($this->db))->record($i, $e, null, null, 'connection');
            $ctx->log->log('auth', 'error', 'Connection test failed: ' . $e->getMessage(), [], null, $e->category);
            throw $e;
        }
        $this->markConnected($i, 'Connection test passed' . ($result['account'] !== '' ? ' for ' . $result['account'] : ''), $actor);
        (new IntegrationErrorService($this->db))->closeFor($i, 'connection');
        if ($adapter->authType() === 'api_key_secret') {
            $this->db->execute("UPDATE ecommerce_api_connections SET auth_status = 'authorized', authorized_at = COALESCE(authorized_at, ?), authorized_by = COALESCE(authorized_by, ?),
                external_account_ref = ?, last_auth_error = NULL, updated_at = ? WHERE integration_id = ?", [now(), $actor['id'], mb_substr($result['account'], 0, 150), now(), $i['id']]);
        }
        $ctx->log->log('auth', 'info', 'Connection test passed: ' . implode(', ', array_map(static fn ($k, $v) => $k . ' ' . $v, array_keys($result['details']), $result['details'])));
        App::activity()->log('integrations.connection_tested', "Tested integration {$i['name']}: connected", 'integration', (int) $i['id'], module: self::MODULE);
        return $result;
    }

    /** A verified successful call. @param array<string, mixed> $i @param array<string, mixed> $actor */
    public function markConnected(array $i, string $reason, array $actor = []): void
    {
        $this->db->update('ecommerce_integrations', ['connection_state' => 'connected', 'status_reason' => null, 'updated_at' => now()], ['id' => $i['id']]);
        if ($i['environment'] !== 'fixture') {
            $svc = new SellerAccountService($this->db);
            $a = $svc->find((int) $i['seller_account_id']);
            if ($a !== null) {
                $svc->recordVerifiedConnection($a, 'connected', $reason . ' (' . AdapterRegistry::get((string) $i['adapter'])->name() . ')', $actor);
            }
        }
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $actor */
    public function activate(array $i, array $actor): void
    {
        $this->assertWritable($i);
        if ($i['connection_state'] !== 'connected') {
            throw new DomainRuleException('Test the connection successfully before activating the integration.');
        }
        $a = (new SellerAccountService($this->db))->find((int) $i['seller_account_id']);
        if ($a === null || $a['account_status'] !== 'active') {
            throw new DomainRuleException('Activate the seller account first (Phase 8B approval).');
        }
        $this->setStatus($i, 'active', '', $actor);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $actor */
    public function pause(array $i, string $reason, array $actor): void
    {
        $this->assertWritable($i);
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->setStatus($i, 'paused', $reason, $actor);
        (new SyncJobService($this->db))->cancelQueued($i, 'Integration paused: ' . $reason, $actor);
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $actor */
    public function archive(array $i, string $reason, array $actor): void
    {
        $this->assertWritable($i);
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        (new SyncJobService($this->db))->cancelQueued($i, 'Integration archived', $actor);
        (new AuthManager($this->db))->revoke($i, $actor, 'Integration archived');
        $this->db->update('ecommerce_integrations', ['archived_at' => now()], ['id' => $i['id']]);
        $this->setStatus($i, 'archived', $reason, $actor);
    }

    /** @param array<string, mixed> $i */
    public function assertWritable(array $i): void
    {
        if ($i['status'] === 'archived') {
            throw new DomainRuleException('This integration is archived and read-only.');
        }
    }

    /** Seller accounts the user may integrate. @param array<string, mixed> $user @return array<int, string> */
    public function accountOptions(array $user): array
    {
        $out = [];
        foreach ((new SellerAccountService($this->db))->options($user) as $r) {
            $out[(int) $r['id']] = $r['platform_name'] . ' — ' . $r['name'] . ' (' . $r['account_code'] . ')';
        }
        return $out;
    }

    /** Webhook endpoint URL for an integration. @param array<string, mixed> $i */
    public static function webhookUrl(array $i): string
    {
        return rtrim((string) config('app.url'), '/') . '/integrations/webhooks/' . $i['adapter'] . '/' . $i['webhook_token'];
    }

    public static function callbackUrl(): string
    {
        return rtrim((string) config('app.url'), '/') . '/ecommerce/integrations/oauth/callback';
    }

    /** @param array<string, mixed> $i @param array<string, mixed> $actor */
    private function setStatus(array $i, string $to, string $reason, array $actor): void
    {
        if ($i['status'] === $to) {
            return;
        }
        $this->db->update('ecommerce_integrations', ['status' => $to, 'status_reason' => $reason !== '' ? mb_substr($reason, 0, 255) : $i['status_reason'], 'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $i['id']]);
        (new IntegrationLogger($this->db, $i, (int) $actor['id']))->log('system', 'info', 'Integration ' . self::STATUSES[$i['status']] . ' → ' . self::STATUSES[$to] . ' by ' . $actor['name'] . ($reason !== '' ? ': ' . $reason : ''));
        App::activity()->log('integrations.status_changed', "Integration {$i['name']}: {$i['status']} → {$to}", 'integration', (int) $i['id'], module: self::MODULE,
            oldValues: ['status' => $i['status']], newValues: ['status' => $to, 'reason' => $reason]);
    }
}
