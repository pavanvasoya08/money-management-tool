<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;
use App\Core\Database;
use App\Core\Validator;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Support\BusinessDate;
use App\Support\Locale;
use App\Support\Uuid;

/**
 * Seller accounts (stores) under a Phase 8A platform: add, edit, configure, connection status, activation
 * (through the optional "seller account activation" approval workflow), deactivation, archiving and restoring.
 * Accounts are never deleted. Nothing here connects to a marketplace, imports orders or moves money.
 */
final class SellerAccountService
{
    public const SUBJECT = 'seller_account';
    public const WORKFLOW = 'seller_account_activation';
    public const STATUSES = ['under_setup' => 'Under setup', 'pending_approval' => 'Pending approval', 'active' => 'Active', 'inactive' => 'Inactive', 'archived' => 'Archived'];
    public const CONNECTION = [
        'not_configured' => 'Not configured', 'configuration_required' => 'Configuration required', 'ready_for_integration' => 'Ready for integration',
        'connected' => 'Connected', 'disconnected' => 'Disconnected', 'authentication_failed' => 'Authentication failed', 'credentials_expired' => 'Credentials expired',
        'suspended' => 'Suspended', 'disabled' => 'Disabled',
    ];
    /** Statuses a user may set by hand. Connected / authentication failed need a verified integration (8C); credentials expired is derived from expiry dates. */
    public const MANUAL_CONNECTION = ['not_configured', 'configuration_required', 'ready_for_integration', 'disconnected', 'suspended', 'disabled'];
    /** Connection statuses that need someone's attention. */
    public const ATTENTION = ['configuration_required', 'disconnected', 'authentication_failed', 'credentials_expired', 'suspended'];
    /** Seller-specific preferences: key => [label, options, default, note]. Integration preferences are stored only; nothing syncs in 8B. */
    public const PREFERENCES = [
        'inventory_sync' => ['Inventory synchronisation', ['off' => 'Off — stock is not sent to the platform', 'on_integration' => 'Send stock levels once the integration exists'], 'off', 'Not active yet: inventory sync arrives with Phase 8C.'],
        'product_mapping' => ['Product mapping', ['by_sku' => 'Match products by SKU', 'manual' => 'Map products manually'], 'by_sku', 'Used when listings are mapped (Phase 8C).'],
        'order_import' => ['Order import', ['off' => 'Off — no orders are imported', 'on_integration' => 'Import orders once the integration exists'], 'off', 'Not active yet: order import arrives with Phase 8C / 9.'],
        'notifications' => ['Notifications', ['assigned_users' => 'Users assigned to this account', 'creator_only' => 'The account creator only', 'none' => 'Nobody'], 'assigned_users', 'Who receives alerts about this account once alerts are added; the dashboard already lists accounts needing attention.'],
    ];
    private const FIELDS = ['name', 'account_code', 'platform_id', 'external_seller_id', 'store_name', 'store_url', 'country', 'region', 'currency', 'time_zone', 'opening_date', 'internal_description', 'notes'];

    public function __construct(private readonly Database $db)
    {
    }

    public static function registerApprovalListener(): void
    {
        ApprovalEngine::onDecision(self::SUBJECT, static function (array $request, string $status): void {
            (new self(App::db()))->applyDecision($request, $status);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT a.*, p.name AS platform_name, p.platform_code, p.status AS platform_status, g.gstin AS default_gstin, w.code AS default_warehouse_code,
                w.name AS default_warehouse_name, cu.name AS created_by_name, uu.name AS updated_by_name, au.name AS archived_by_name
            FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id LEFT JOIN gst_registrations g ON g.id = a.default_gst_registration_id
            LEFT JOIN warehouses w ON w.id = a.default_warehouse_id LEFT JOIN users cu ON cu.id = a.created_by LEFT JOIN users uu ON uu.id = a.updated_by
            LEFT JOIN users au ON au.id = a.archived_by WHERE a.id = ?', [$id]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function list(array $user, array $f = []): array
    {
        $this->refreshExpired();
        [$w, $p] = SellerAccountScope::sql($user, 'a.id');
        $sql = "SELECT a.*, p.name AS platform_name, p.platform_code, p.status AS platform_status, g.gstin AS default_gstin, w.name AS default_warehouse_name,
                (SELECT COUNT(*) FROM ecommerce_seller_account_gst_mappings m WHERE m.seller_account_id = a.id AND m.status = 'active') AS gst_count,
                (SELECT COUNT(*) FROM ecommerce_seller_account_warehouse_mappings m WHERE m.seller_account_id = a.id AND m.status = 'active') AS warehouse_count,
                (SELECT COUNT(*) FROM ecommerce_seller_account_credentials c WHERE c.seller_account_id = a.id AND c.status = 'active') AS credential_count,
                (SELECT MIN(c.expires_at) FROM ecommerce_seller_account_credentials c WHERE c.seller_account_id = a.id AND c.status = 'active') AS next_expiry,
                (SELECT COUNT(*) FROM ecommerce_seller_account_user_assignments u WHERE u.seller_account_id = a.id) AS user_count
            FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id LEFT JOIN gst_registrations g ON g.id = a.default_gst_registration_id
            LEFT JOIN warehouses w ON w.id = a.default_warehouse_id WHERE {$w}";
        $status = (string) ($f['status'] ?? '');
        if ($status !== '' && isset(self::STATUSES[$status])) {
            $sql .= ' AND a.account_status = ?';
            $p[] = $status;
        } elseif (($f['archived'] ?? '') !== 'with') {
            $sql .= " AND a.account_status <> 'archived'";
        }
        if (($f['connection'] ?? '') !== '' && isset(self::CONNECTION[$f['connection']])) {
            $sql .= ' AND a.connection_status = ?';
            $p[] = $f['connection'];
        }
        foreach (['platform' => 'a.platform_id', 'account' => 'a.id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $sql .= " AND {$col} = ?";
                $p[] = (int) $f[$k];
            }
        }
        if (($f['gst'] ?? '') !== '') {
            $sql .= " AND a.id IN (SELECT seller_account_id FROM ecommerce_seller_account_gst_mappings WHERE status = 'active' AND gst_registration_id = ?)";
            $p[] = (int) $f['gst'];
        }
        if (($f['warehouse'] ?? '') !== '') {
            $sql .= " AND a.id IN (SELECT seller_account_id FROM ecommerce_seller_account_warehouse_mappings WHERE status = 'active' AND warehouse_id = ?)";
            $p[] = (int) $f['warehouse'];
        }
        if (($f['country'] ?? '') !== '') {
            $sql .= ' AND a.country = ?';
            $p[] = (string) $f['country'];
        }
        if (($f['from'] ?? '') !== '') {
            $sql .= ' AND a.updated_at >= ?';
            $p[] = $f['from'] . ' 00:00:00';
        }
        if (($f['to'] ?? '') !== '') {
            $sql .= ' AND a.updated_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $sql .= ' AND (a.name LIKE ? OR a.account_code LIKE ? OR a.store_name LIKE ? OR a.external_seller_id LIKE ? OR a.display_name LIKE ?)';
            array_push($p, "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%", "%{$q}%");
        }
        $rows = $this->db->select($sql . ' ORDER BY p.display_order, p.name, a.name', $p);
        $warn = BusinessDate::addDays(BusinessDate::today(), self::warningDays());
        foreach ($rows as &$r) {
            $r['expiring'] = $r['next_expiry'] !== null && (string) $r['next_expiry'] <= $warn;
            $r['attention'] = $this->attentionReasons($r);
        }
        unset($r);
        if (($f['attention'] ?? '') === '1') {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => $r['attention'] !== []));
        }
        return $rows;
    }

    public static function warningDays(): int
    {
        return max(1, (int) App::settings()->get('seller_credential_warning_days', 30));
    }

    /** Why an account needs attention (empty = fine). Based on stored data only. @param array<string, mixed> $r @return list<string> */
    public function attentionReasons(array $r): array
    {
        if ($r['account_status'] === 'archived') {
            return [];
        }
        $out = [];
        if (in_array($r['connection_status'], self::ATTENTION, true)) {
            $out[] = self::CONNECTION[$r['connection_status']];
        }
        if (!empty($r['expiring']) && $r['connection_status'] !== 'credentials_expired') {
            $out[] = 'Credentials expire by ' . BusinessDate::format((string) $r['next_expiry']);
        }
        if ($r['account_status'] === 'active' && ($r['default_gst_registration_id'] === null || $r['default_warehouse_id'] === null)) {
            $out[] = 'Default GST registration or warehouse missing';
        }
        if ($r['account_status'] === 'active' && ($r['platform_status'] ?? 'active') !== 'active') {
            $out[] = 'Platform is not active';
        }
        return $out;
    }

    /** @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function create(array $data, array $actor): int
    {
        $clean = $this->validate($data, null);
        $now = now();
        $id = $this->db->transaction(function () use ($clean, $actor, $now): int {
            if ($clean['account_code'] === '') {
                $clean['account_code'] = $this->codeFor((int) $clean['platform_id']);
            }
            $id = $this->db->insert('ecommerce_seller_accounts', $clean + ['uuid' => Uuid::v4(), 'business_currency' => $clean['currency'], 'account_status' => 'under_setup',
                'connection_status' => 'not_configured', 'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => $now, 'updated_at' => $now]);
            SellerAccountHistory::write($this->db, $id, 'created', null, self::view($clean), null, $actor, to: 'under_setup');
            return $id;
        });
        $a = $this->find($id);
        App::activity()->log('seller_accounts.created', "Added seller account {$a['account_code']} {$a['name']} on {$a['platform_name']}", 'seller_account', $id,
            module: SellerAccountScope::MODULE, newValues: self::view($clean));
        return $id;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function update(array $a, array $data, array $actor): void
    {
        $this->assertWritable($a);
        $clean = $this->validate($data, $a);
        if ((int) $clean['platform_id'] !== (int) $a['platform_id']) {
            $this->change($a, $clean, $actor, 'platform_changed', 'Moved seller account');
            return;
        }
        $this->change($a, $clean, $actor, 'updated', 'Updated seller account');
    }

    /**
     * Account configuration: display name, defaults, currency, time zone, reference prefixes and preferences.
     * @param array<string, mixed> $a @param array<string, mixed> $data @param array<string, mixed> $actor
     */
    public function configure(array $a, array $data, array $actor): void
    {
        $this->assertWritable($a);
        $d = [
            'display_name' => trim((string) ($data['display_name'] ?? '')),
            'currency' => strtoupper(trim((string) ($data['currency'] ?? $a['currency']))),
            'time_zone' => trim((string) ($data['time_zone'] ?? $a['time_zone'])),
            'order_prefix' => strtoupper(trim((string) ($data['order_prefix'] ?? ''))),
            'invoice_prefix' => strtoupper(trim((string) ($data['invoice_prefix'] ?? ''))),
            'default_gst_registration_id' => (int) ($data['default_gst_registration_id'] ?? 0) ?: null,
            'default_warehouse_id' => (int) ($data['default_warehouse_id'] ?? 0) ?: null,
        ];
        $errors = [];
        if (mb_strlen($d['display_name']) > 150) {
            $errors['display_name'] = 'Use at most 150 characters.';
        }
        if (!isset(Locale::CURRENCIES[$d['currency']])) {
            $errors['currency'] = 'Choose a currency.';
        }
        if (!in_array($d['time_zone'], \DateTimeZone::listIdentifiers(), true)) {
            $errors['time_zone'] = 'Choose a valid time zone.';
        }
        foreach (['order_prefix' => 'Order', 'invoice_prefix' => 'Invoice'] as $k => $label) {
            if ($d[$k] !== '' && preg_match('/^[A-Z0-9][A-Z0-9\/-]{0,11}$/', $d[$k]) !== 1) {
                $errors[$k] = "{$label} prefix: up to 12 capital letters, digits, dashes or slashes (e.g. AMZ1-).";
            } elseif ($d[$k] !== '' && $this->db->scalar("SELECT 1 FROM ecommerce_seller_accounts WHERE ({$k} = ?) AND id <> ?", [$d[$k], $a['id']])) {
                $errors[$k] = "Another seller account already uses this {$label} prefix.";
            }
        }
        if ($d['default_gst_registration_id'] !== null && !$this->mapped('gst', (int) $a['id'], $d['default_gst_registration_id'])) {
            $errors['default_gst_registration_id'] = 'Choose one of the GST registrations linked on the GST tab.';
        }
        if ($d['default_warehouse_id'] !== null && !$this->mapped('warehouse', (int) $a['id'], $d['default_warehouse_id'])) {
            $errors['default_warehouse_id'] = 'Choose one of the warehouses linked on the Warehouses tab.';
        }
        $prefs = [];
        foreach (self::PREFERENCES as $key => [$label, $options, $default]) {
            $v = (string) ($data['pref'][$key] ?? $default);
            if (!isset($options[$v])) {
                $errors["pref.{$key}"] = "Choose a value for {$label}.";
            }
            $prefs[$key] = $v;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        foreach (['display_name', 'order_prefix', 'invoice_prefix'] as $k) {
            $d[$k] = $d[$k] !== '' ? $d[$k] : null;
        }
        $this->db->transaction(function () use ($a, $d, $prefs, $actor): void {
            $this->change($a, $d, $actor, 'configuration_changed', 'Changed the configuration of seller account');
            $old = $this->preferences($a);
            $changed = array_diff_assoc($prefs, $old);
            foreach ($changed as $key => $value) {
                $row = $this->db->first('SELECT id FROM ecommerce_seller_account_settings WHERE seller_account_id = ? AND setting_key = ?', [$a['id'], $key]);
                if ($row !== null) {
                    $this->db->update('ecommerce_seller_account_settings', ['value' => $value, 'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $row['id']]);
                } else {
                    $this->db->insert('ecommerce_seller_account_settings', ['seller_account_id' => (int) $a['id'], 'setting_key' => $key, 'value' => $value,
                        'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            if ($changed !== []) {
                SellerAccountHistory::write($this->db, (int) $a['id'], 'preferences_changed', array_intersect_key($old, $changed), $changed, null, $actor);
                App::activity()->log('seller_accounts.preferences_changed', "Changed preferences of seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
                    module: SellerAccountScope::MODULE, oldValues: array_intersect_key($old, $changed), newValues: $changed);
            }
        });
    }

    /** @param array<string, mixed> $a @return array<string, string> */
    public function preferences(array $a): array
    {
        $stored = [];
        foreach ($this->db->select('SELECT setting_key, value FROM ecommerce_seller_account_settings WHERE seller_account_id = ?', [$a['id']]) as $r) {
            $stored[$r['setting_key']] = (string) $r['value'];
        }
        $out = [];
        foreach (self::PREFERENCES as $key => [, , $default]) {
            $out[$key] = $stored[$key] ?? $default;
        }
        return $out;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function setBusinessCurrency(array $a, string $currency, array $actor): void
    {
        $this->assertWritable($a);
        $currency = strtoupper(trim($currency));
        if (!isset(Locale::CURRENCIES[$currency])) {
            throw ValidationException::withMessage('business_currency', 'Choose a currency.');
        }
        $this->change($a, ['business_currency' => $currency], $actor, 'business_currency_changed', 'Changed the business currency of seller account');
    }

    /** Clear a default when its mapping is ended (the mapping service calls this first). @param array<string, mixed> $a */
    public function assertNotDefault(array $a, string $kind, int $targetId): void
    {
        $col = $kind === 'gst' ? 'default_gst_registration_id' : 'default_warehouse_id';
        if ((int) ($a[$col] ?? 0) === $targetId) {
            throw new DomainRuleException('This is the account\'s default ' . ($kind === 'gst' ? 'GST registration' : 'warehouse') . '. Choose another default on the Configuration tab before ending the link.');
        }
    }

    /** Manual connection status. Connected and authentication failed need a verified integration; credentials expired is derived. @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function setConnection(array $a, string $to, string $reason, array $actor): void
    {
        $this->assertWritable($a);
        if (!in_array($to, self::MANUAL_CONNECTION, true)) {
            throw ValidationException::withMessage('connection_status', isset(self::CONNECTION[$to])
                ? '"' . self::CONNECTION[$to] . '" is set only by a verified marketplace connection or by credential expiry dates, never by hand.'
                : 'Choose a connection status.');
        }
        if ($to === $a['connection_status']) {
            return;
        }
        if ($to === 'ready_for_integration') {
            $live = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active' AND (expires_at IS NULL OR expires_at >= ?)", [$a['id'], BusinessDate::today()]);
            if ($live === 0) {
                throw ValidationException::withMessage('connection_status', 'Add at least one valid (not expired) credential before marking the account ready for integration.');
            }
        }
        if (in_array($to, ['disconnected', 'suspended', 'disabled'], true) && trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->writeConnection($a, $to, $reason, $actor, 'connection_changed');
    }

    /**
     * Phase 8C: the connection status that only a REAL marketplace call may set — "connected" after a verified
     * successful API call, "authentication failed" after the marketplace rejected the credentials, "disconnected"
     * when the authorization was removed. Called by the integration engine only, never from a form.
     * @param array<string, mixed> $a @param array<string, mixed> $actor (empty = system)
     */
    public function recordVerifiedConnection(array $a, string $to, string $reason, array $actor = []): void
    {
        if (!in_array($to, ['connected', 'authentication_failed', 'disconnected'], true)) {
            throw new \InvalidArgumentException('Not a verified connection status.');
        }
        if ($a['account_status'] === 'archived' || $to === $a['connection_status'] || in_array($a['connection_status'], ['suspended', 'disabled'], true)) {
            return;
        }
        $this->writeConnection($a, $to, $reason, $actor, $to === 'connected' ? 'integration_connected' : ($to === 'disconnected' ? 'integration_disconnected' : 'integration_auth_failed'));
    }

    /**
     * Derive "credentials expired" from real expiry dates: accounts with an active credential past its expiry date
     * move to credentials_expired; once no active credential is expired any more (rotated / revoked / new date) they
     * return to configuration required. Suspended and disabled accounts are left alone.
     */
    public function refreshExpired(?int $accountId = null): void
    {
        $today = BusinessDate::today();
        $only = $accountId !== null ? ' AND a.id = ' . $accountId : '';
        $expired = $this->db->select("SELECT a.* FROM ecommerce_seller_accounts a WHERE a.account_status <> 'archived' AND a.connection_status NOT IN ('credentials_expired', 'suspended', 'disabled')
            AND EXISTS (SELECT 1 FROM ecommerce_seller_account_credentials c WHERE c.seller_account_id = a.id AND c.status = 'active' AND c.expires_at IS NOT NULL AND c.expires_at < ?){$only}", [$today]);
        foreach ($expired as $a) {
            $this->writeConnection($a, 'credentials_expired', 'A credential passed its expiry date', [], 'credentials_expired');
        }
        $recovered = $this->db->select("SELECT a.* FROM ecommerce_seller_accounts a WHERE a.connection_status = 'credentials_expired'
            AND NOT EXISTS (SELECT 1 FROM ecommerce_seller_account_credentials c WHERE c.seller_account_id = a.id AND c.status = 'active' AND c.expires_at IS NOT NULL AND c.expires_at < ?){$only}", [$today]);
        foreach ($recovered as $a) {
            $this->writeConnection($a, 'configuration_required', 'No expired credential remains — review the configuration, then mark it ready for integration', [], 'credentials_renewed');
        }
    }

    /**
     * Ask to activate: under setup / inactive → pending approval → active (immediately when the workflow is inactive).
     * @param array<string, mixed> $a @param array<string, mixed> $actor
     */
    public function requestActivation(array $a, array $actor): array
    {
        if (!in_array($a['account_status'], ['under_setup', 'inactive'], true)) {
            throw new DomainRuleException('Only accounts under setup or inactive can be activated.');
        }
        $missing = array_keys(array_filter($this->readiness($a)['required'], static fn (bool $ok): bool => !$ok));
        if ($missing !== []) {
            throw new DomainRuleException('Complete the setup before activating: ' . implode(', ', $missing) . '.');
        }
        $changed = $this->db->execute("UPDATE ecommerce_seller_accounts SET account_status = 'pending_approval', updated_by = ?, updated_at = ? WHERE id = ? AND account_status = ?",
            [(int) $actor['id'], now(), $a['id'], $a['account_status']]);
        if ($changed !== 1) {
            throw new DomainRuleException('This account was changed by someone else. Please refresh.');
        }
        SellerAccountHistory::write($this->db, (int) $a['id'], 'activation_requested', null, null, null, $actor, (string) $a['account_status'], 'pending_approval');
        try {
            $req = App::approvals()->submit(self::WORKFLOW, self::SUBJECT, (int) $a['id'], 0, "Activate seller account {$a['account_code']} ({$a['platform_name']})", $actor, SellerAccountScope::MODULE . '.activate');
        } catch (\Throwable $e) {
            $this->db->update('ecommerce_seller_accounts', ['account_status' => $a['account_status'], 'updated_at' => now()], ['id' => $a['id']]);
            throw $e;
        }
        if ($req['status'] === 'pending') {
            $this->db->update('ecommerce_seller_accounts', ['approval_request_id' => (int) $req['id']], ['id' => $a['id']]);
        }
        App::activity()->log('seller_accounts.activation_requested', "Requested activation of seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, newValues: ['request' => (int) $req['id'], 'status' => $req['status']]);
        return $this->find((int) $a['id']);
    }

    /** @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $a = $this->find((int) $request['subject_id']);
        if ($a === null || $a['account_status'] !== 'pending_approval') {
            return;
        }
        $last = $this->db->first('SELECT acted_by, comment FROM approval_actions WHERE request_id = ? ORDER BY id DESC LIMIT 1', [$request['id']]);
        $by = ['id' => $last !== null ? (int) $last['acted_by'] : (int) $a['created_by']];
        $before = $this->db->first("SELECT from_status FROM ecommerce_seller_account_history WHERE seller_account_id = ? AND event = 'activation_requested' ORDER BY id DESC LIMIT 1", [$a['id']]);
        $to = $status === 'approved' ? 'active' : (string) ($before['from_status'] ?? 'under_setup');
        $this->db->update('ecommerce_seller_accounts', ['account_status' => $to, 'approval_request_id' => null, 'status_reason' => $status === 'approved' ? null : mb_substr((string) ($last['comment'] ?? 'Not approved'), 0, 255),
            'updated_by' => $by['id'], 'updated_at' => now()], ['id' => $a['id']]);
        $event = match ($status) { 'approved' => 'activated', 'rejected' => 'activation_rejected', default => 'activation_withdrawn' };
        SellerAccountHistory::write($this->db, (int) $a['id'], $event, null, null, $last['comment'] ?? null, $by, 'pending_approval', $to);
        App::activity()->log('seller_accounts.' . $event, "Seller account {$a['account_code']}: " . str_replace('_', ' ', $event), 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, userId: $by['id'], newValues: ['status' => $to, 'request' => (int) $request['id']]);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function deactivate(array $a, string $reason, array $actor): void
    {
        if (!in_array($a['account_status'], ['active', 'under_setup'], true)) {
            throw new DomainRuleException('Only active accounts or accounts under setup can be deactivated.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->setStatus($a, 'inactive', $reason, $actor, 'deactivated');
    }

    /** @param array<string, mixed> $a @return array{blockers: list<string>, warnings: list<string>} */
    public function archiveCheck(array $a): array
    {
        $id = (int) $a['id'];
        $blockers = [];
        if ($a['account_status'] === 'pending_approval') {
            $blockers[] = 'an activation request is waiting for approval';
        }
        // Phase 9+ will add orders, invoices, dispatches, returns and settlements here as hard blockers.
        $warnings = [];
        foreach (['ecommerce_seller_account_gst_mappings' => 'GST registration', 'ecommerce_seller_account_business_mappings' => 'business activity',
            'ecommerce_seller_account_partner_mappings' => 'partner', 'ecommerce_seller_account_warehouse_mappings' => 'warehouse'] as $table => $label) {
            $n = (int) $this->db->scalar("SELECT COUNT(*) FROM {$table} WHERE seller_account_id = ? AND status = 'active'", [$id]);
            if ($n > 0) {
                $warnings[] = "{$n} active {$label} mapping" . ($n === 1 ? '' : 's') . ' (kept, read-only)';
            }
        }
        $creds = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$id]);
        if ($creds > 0) {
            $warnings[] = "{$creds} active credential" . ($creds === 1 ? '' : 's') . ' (will be revoked and erased)';
        }
        $users = (int) $this->db->scalar('SELECT COUNT(*) FROM ecommerce_seller_account_user_assignments WHERE seller_account_id = ?', [$id]);
        if ($users > 0) {
            $warnings[] = "{$users} assigned user" . ($users === 1 ? '' : 's') . ' (kept, view only while archived)';
        }
        return ['blockers' => $blockers, 'warnings' => $warnings];
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function archive(array $a, string $reason, bool $confirmed, array $actor): void
    {
        if ($a['account_status'] === 'archived') {
            throw new DomainRuleException('This seller account is already archived.');
        }
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $check = $this->archiveCheck($a);
        if ($check['blockers'] !== []) {
            throw new DomainRuleException('This seller account cannot be archived: ' . implode('; ', $check['blockers']) . '.');
        }
        if ($check['warnings'] !== [] && !$confirmed) {
            throw ValidationException::withMessage('confirm', 'This account still has ' . implode('; ', $check['warnings']) . '. Tick the confirmation to archive it anyway.');
        }
        $this->db->transaction(function () use ($a, $reason, $actor, $check): void {
            (new SellerCredentialService($this->db))->revokeAll($a, 'Seller account archived', $actor);
            $this->db->update('ecommerce_seller_accounts', ['account_status' => 'archived', 'status_reason' => mb_substr($reason, 0, 255), 'connection_status' => 'disabled',
                'archived_at' => now(), 'archived_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $a['id']]);
            SellerAccountHistory::write($this->db, (int) $a['id'], 'archived', null, $check['warnings'] !== [] ? ['kept' => $check['warnings']] : null, $reason, $actor, (string) $a['account_status'], 'archived');
        });
        App::activity()->log('seller_accounts.archived', "Archived seller account {$a['account_code']}", 'seller_account', (int) $a['id'], module: SellerAccountScope::MODULE,
            oldValues: ['status' => $a['account_status']], newValues: ['status' => 'archived', 'reason' => $reason]);
    }

    /** Archived → inactive (connection: configuration required; credentials must be added again). @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function restore(array $a, array $actor): void
    {
        if ($a['account_status'] !== 'archived') {
            throw new DomainRuleException('Only archived seller accounts can be restored.');
        }
        if ($a['platform_status'] === 'archived') {
            throw new DomainRuleException('Restore the platform ' . $a['platform_name'] . ' first.');
        }
        $this->db->update('ecommerce_seller_accounts', ['archived_at' => null, 'archived_by' => null, 'connection_status' => 'configuration_required', 'connection_changed_at' => now()], ['id' => $a['id']]);
        $this->setStatus($a, 'inactive', 'Restored from the archive', $actor, 'restored');
    }

    /**
     * Setup checklist. Required items are needed to activate; recommended ones feed the setup percentage.
     * @param array<string, mixed> $a @return array{required: array<string, bool>, recommended: array<string, bool>, percent: int, complete: bool}
     */
    public function readiness(array $a): array
    {
        $id = (int) $a['id'];
        $required = [
            'active platform' => ($a['platform_status'] ?? '') === 'active',
            'GST registration' => (bool) $this->db->scalar("SELECT 1 FROM ecommerce_seller_account_gst_mappings WHERE seller_account_id = ? AND status = 'active'", [$id]),
            'default GST registration' => $a['default_gst_registration_id'] !== null,
            'default warehouse' => $a['default_warehouse_id'] !== null,
        ];
        $recommended = [
            'external seller ID' => (string) ($a['external_seller_id'] ?? '') !== '',
            'business activity' => (bool) $this->db->scalar("SELECT 1 FROM ecommerce_seller_account_business_mappings WHERE seller_account_id = ? AND status = 'active'", [$id]),
            'order prefix' => (string) ($a['order_prefix'] ?? '') !== '',
            'credentials' => (bool) $this->db->scalar("SELECT 1 FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$id]),
        ];
        $all = $required + $recommended;
        $done = count(array_filter($all));
        return ['required' => $required, 'recommended' => $recommended, 'percent' => (int) round($done * 100 / count($all)), 'complete' => $done === count($all)];
    }

    /** @param array<string, mixed> $a */
    public function assertWritable(array $a): void
    {
        if ($a['account_status'] === 'archived') {
            throw new DomainRuleException('This seller account is archived and read-only. Restore it to make changes.');
        }
    }

    /** Platforms new accounts can be added to. @return list<array<string, mixed>> */
    public function platformOptions(): array
    {
        return $this->db->select("SELECT id, platform_code, name, status, country, default_currency, time_zone FROM ecommerce_platforms WHERE status <> 'archived' ORDER BY display_order, name");
    }

    /** @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function options(array $user, bool $withArchived = false): array
    {
        [$w, $p] = SellerAccountScope::sql($user, 'a.id');
        return $this->db->select("SELECT a.id, a.account_code, a.name, a.account_status, p.name AS platform_name FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id
            WHERE {$w}" . ($withArchived ? '' : " AND a.account_status <> 'archived'") . ' ORDER BY p.name, a.name', $p);
    }

    // ---------------------------------------------------------------- internals

    private function mapped(string $kind, int $accountId, int $targetId): bool
    {
        [$table, $col] = $kind === 'gst' ? ['ecommerce_seller_account_gst_mappings', 'gst_registration_id'] : ['ecommerce_seller_account_warehouse_mappings', 'warehouse_id'];
        return (bool) $this->db->scalar("SELECT 1 FROM {$table} WHERE seller_account_id = ? AND {$col} = ? AND status = 'active'", [$accountId, $targetId]);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $clean @param array<string, mixed> $actor */
    private function change(array $a, array $clean, array $actor, string $event, string $text): void
    {
        $old = [];
        $new = [];
        foreach ($clean as $k => $v) {
            if ((string) ($a[$k] ?? '') !== (string) ($v ?? '')) {
                $old[$k] = $a[$k] ?? null;
                $new[$k] = $v;
            }
        }
        if ($new === []) {
            return;
        }
        $this->db->transaction(function () use ($a, $new, $old, $actor, $event): void {
            $this->db->update('ecommerce_seller_accounts', $new + ['updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $a['id']]);
            SellerAccountHistory::write($this->db, (int) $a['id'], $event, self::view($old), self::view($new), null, $actor);
        });
        App::activity()->log('seller_accounts.' . $event, "{$text} {$a['account_code']}", 'seller_account', (int) $a['id'], module: SellerAccountScope::MODULE,
            oldValues: self::view($old), newValues: self::view($new));
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    private function setStatus(array $a, string $to, string $reason, array $actor, string $event): void
    {
        $this->db->transaction(function () use ($a, $to, $reason, $actor, $event): void {
            $this->db->update('ecommerce_seller_accounts', ['account_status' => $to, 'status_reason' => trim($reason) !== '' ? mb_substr($reason, 0, 255) : null,
                'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $a['id']]);
            SellerAccountHistory::write($this->db, (int) $a['id'], $event, null, null, $reason, $actor, (string) $a['account_status'], $to);
        });
        App::activity()->log('seller_accounts.' . $event, "Seller account {$a['account_code']}: {$a['account_status']} → {$to}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, oldValues: ['status' => $a['account_status']], newValues: ['status' => $to, 'reason' => $reason]);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $actor (empty = system) */
    private function writeConnection(array $a, string $to, string $reason, array $actor, string $event): void
    {
        $this->db->update('ecommerce_seller_accounts', ['connection_status' => $to, 'connection_reason' => trim($reason) !== '' ? mb_substr($reason, 0, 255) : null,
            'connection_changed_at' => now(), 'updated_at' => now()] + (isset($actor['id']) ? ['updated_by' => (int) $actor['id']] : []), ['id' => $a['id']]);
        SellerAccountHistory::write($this->db, (int) $a['id'], $event, null, null, $reason, $actor, (string) $a['connection_status'], $to);
        App::activity()->log('seller_accounts.' . $event, "Seller account {$a['account_code']} connection: " . self::CONNECTION[$a['connection_status']] . ' → ' . self::CONNECTION[$to],
            'seller_account', (int) $a['id'], module: SellerAccountScope::MODULE, oldValues: ['connection' => $a['connection_status']], newValues: ['connection' => $to, 'reason' => $reason]);
    }

    /** @param array<string, mixed> $data @param array<string, mixed>|null $a @return array<string, mixed> */
    private function validate(array $data, ?array $a): array
    {
        $d = [];
        foreach (self::FIELDS as $k) {
            $d[$k] = is_string($data[$k] ?? null) ? trim($data[$k]) : ($data[$k] ?? ($a[$k] ?? ''));
        }
        $d['name'] = (string) preg_replace('/\s+/', ' ', (string) $d['name']);
        $d['account_code'] = strtoupper((string) $d['account_code']);
        $d['external_seller_id'] = trim((string) $d['external_seller_id']);
        $d['external_id_shared'] = !empty($data['external_id_shared']) ? 1 : 0;
        $platform = (int) $d['platform_id'] > 0 ? $this->db->first('SELECT * FROM ecommerce_platforms WHERE id = ?', [(int) $d['platform_id']]) : null;
        $d['country'] = strtoupper((string) ($d['country'] ?: ($a['country'] ?? $platform['country'] ?? 'IN')));
        $d['currency'] = strtoupper((string) ($d['currency'] ?: ($a['currency'] ?? $platform['default_currency'] ?? 'INR')));
        $d['time_zone'] = (string) ($d['time_zone'] ?: ($a['time_zone'] ?? $platform['time_zone'] ?? 'Asia/Kolkata'));
        $v = Validator::make($d, [
            'name' => 'required|string|min:2|max:150', 'account_code' => 'nullable|regex:/^[A-Z0-9][A-Z0-9_-]{1,29}$/', 'platform_id' => 'required|integer',
            'external_seller_id' => 'nullable|string|max:100', 'store_name' => 'nullable|string|max:150', 'store_url' => 'nullable|string|max:255',
            'region' => 'nullable|string|max:100', 'opening_date' => 'nullable|date', 'internal_description' => 'nullable|string|max:5000', 'notes' => 'nullable|string|max:5000',
        ], ['platform_id' => 'Platform', 'account_code' => 'Account code', 'external_seller_id' => 'External seller ID', 'store_url' => 'Store URL']);
        if ($v->fails()) {
            throw new ValidationException($v->errors());
        }
        if ($platform === null) {
            throw ValidationException::withMessage('platform_id', 'Choose a platform.');
        }
        if ($platform['status'] === 'archived' && ($a === null || (int) $a['platform_id'] !== (int) $platform['id'])) {
            throw ValidationException::withMessage('platform_id', 'This platform is archived.');
        }
        if ($a !== null && (int) $a['platform_id'] !== (int) $platform['id'] && $a['account_status'] !== 'under_setup') {
            throw ValidationException::withMessage('platform_id', 'The platform can only change while the account is under setup.');
        }
        if ((string) $d['store_url'] !== '' && (preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', (string) $d['store_url']) !== 1 || filter_var($d['store_url'], FILTER_VALIDATE_URL) === false)) {
            throw ValidationException::withMessage('store_url', 'Enter a web address starting with http:// or https://.');
        }
        if (!isset(Locale::COUNTRIES[$d['country']])) {
            throw ValidationException::withMessage('country', 'Choose a country.');
        }
        if (!isset(Locale::CURRENCIES[$d['currency']])) {
            throw ValidationException::withMessage('currency', 'Choose a currency.');
        }
        if (!in_array($d['time_zone'], \DateTimeZone::listIdentifiers(), true)) {
            throw ValidationException::withMessage('time_zone', 'Choose a valid time zone.');
        }
        if ((string) $d['opening_date'] !== '' && (string) $d['opening_date'] > BusinessDate::today()) {
            throw ValidationException::withMessage('opening_date', 'The opening date cannot be in the future.');
        }
        $self = (int) ($a['id'] ?? 0);
        if ($this->db->scalar('SELECT 1 FROM ecommerce_seller_accounts WHERE platform_id = ? AND LOWER(name) = LOWER(?) AND id <> ?', [$platform['id'], $d['name'], $self])) {
            throw ValidationException::withMessage('name', 'This platform already has a seller account with this name.');
        }
        if ($d['account_code'] !== '' && $this->db->scalar('SELECT 1 FROM ecommerce_seller_accounts WHERE account_code = ? AND id <> ?', [$d['account_code'], $self])) {
            throw ValidationException::withMessage('account_code', 'This account code is already used.');
        }
        if ($a !== null && $d['account_code'] === '') {
            $d['account_code'] = (string) $a['account_code'];
        }
        if ($d['external_seller_id'] !== '' && !$d['external_id_shared']
            && $this->db->scalar('SELECT 1 FROM ecommerce_seller_accounts WHERE platform_id = ? AND LOWER(external_seller_id) = LOWER(?) AND external_id_shared = 0 AND id <> ?', [$platform['id'], $d['external_seller_id'], $self])) {
            throw ValidationException::withMessage('external_seller_id', 'Another seller account on this platform already has this seller ID. Tick "shared ID" only if the platform really reuses it.');
        }
        $d['platform_id'] = (int) $platform['id'];
        foreach (['external_seller_id', 'store_name', 'store_url', 'region', 'opening_date', 'internal_description', 'notes'] as $k) {
            $d[$k] = (string) $d[$k] !== '' ? $d[$k] : null;
        }
        return $d;
    }

    private function codeFor(int $platformId): string
    {
        $base = (string) $this->db->scalar('SELECT platform_code FROM ecommerce_platforms WHERE id = ?', [$platformId]);
        $base = substr($base, 0, 24);
        for ($i = 1; ; $i++) {
            $code = $base . '-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            if (!$this->db->scalar('SELECT 1 FROM ecommerce_seller_accounts WHERE account_code = ?', [$code])) {
                return $code;
            }
        }
    }

    /** History / audit view (free-text notes are summarised). @param array<string, mixed> $v @return array<string, mixed> */
    public static function view(array $v): array
    {
        $out = [];
        foreach ($v as $k => $x) {
            if (in_array($k, ['uuid', 'created_at', 'updated_at', 'created_by', 'updated_by'], true)) {
                continue;
            }
            $out[$k] = in_array($k, ['internal_description', 'notes'], true) && $x !== null ? '(changed)' : $x;
        }
        return $out;
    }
}
