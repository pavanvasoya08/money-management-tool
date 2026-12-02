<?php

declare(strict_types=1);

namespace App\Services\Ecommerce;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Support\BusinessDate;
use App\Support\CredentialVault;
use App\Support\Uuid;

/**
 * Marketplace credentials of a seller account, prepared for the Phase 8C integrations.
 *
 * - Values are encrypted by CredentialVault (AES-256-GCM, key from the environment) before they reach the database.
 * - After saving, a value is never shown again: lists select metadata and the masked hint only.
 * - Rotation stores the new value as a new version and erases the previous ciphertext.
 * - Revoking (deleting) erases the ciphertext; the metadata row stays for the audit trail.
 * - History and the activity log record type, label, masked hint, version and expiry — never a value.
 * - Marketplace login passwords, PINs and OTPs are refused; use API / OAuth credentials.
 * - Nothing is sent to a marketplace or validated against one in Phase 8B.
 */
final class SellerCredentialService
{
    public const TYPES = [
        'api_key' => 'API key', 'api_secret' => 'API secret', 'access_token' => 'Access token', 'refresh_token' => 'Refresh token',
        'client_id' => 'Client ID', 'client_secret' => 'Client secret', 'merchant_id' => 'Merchant ID', 'marketplace_identifier' => 'Marketplace-specific identifier',
        'webhook_secret' => 'Webhook signing secret',
    ];
    /** Columns that may leave the database for display — never secret_ciphertext or fingerprint. */
    private const SAFE_COLUMNS = 'c.id, c.uuid, c.seller_account_id, c.credential_type, c.label, c.masked_hint, c.secret_length, c.key_id, c.version, c.previous_id, c.status,
        c.expires_at, c.rotated_at, c.revoked_at, c.status_reason, c.created_at, c.updated_at, c.created_by, cu.name AS created_by_name, ru.name AS rotated_by_name, vu.name AS revoked_by_name';
    private const FORBIDDEN = '/\b(pass(word|wd|code)?|pin|otp|one[ -]?time|login|net ?banking|upi)\b/i';

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $a @return list<array<string, mixed>> metadata only, newest version first */
    public function list(array $a, bool $withHistory = false): array
    {
        return $this->db->select('SELECT ' . self::SAFE_COLUMNS . ' FROM ecommerce_seller_account_credentials c LEFT JOIN users cu ON cu.id = c.created_by
            LEFT JOIN users ru ON ru.id = c.rotated_by LEFT JOIN users vu ON vu.id = c.revoked_by WHERE c.seller_account_id = ?' . ($withHistory ? '' : " AND c.status = 'active'")
            . " ORDER BY CASE WHEN c.status = 'active' THEN 0 ELSE 1 END, c.credential_type, c.label, c.version DESC", [$a['id']]);
    }

    /** @return array<string, mixed>|null metadata only */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT ' . self::SAFE_COLUMNS . ' FROM ecommerce_seller_account_credentials c LEFT JOIN users cu ON cu.id = c.created_by
            LEFT JOIN users ru ON ru.id = c.rotated_by LEFT JOIN users vu ON vu.id = c.revoked_by WHERE c.id = ?', [$id]);
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function add(array $a, array $data, array $actor): int
    {
        $this->assertUsable($a);
        $type = (string) ($data['credential_type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('credential_type', 'Choose a credential type.');
        }
        $label = $this->label($data, self::TYPES[$type]);
        $value = $this->value($data);
        $expires = $this->expiry($data);
        if ($this->db->scalar("SELECT 1 FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND credential_type = ? AND LOWER(label) = LOWER(?) AND status = 'active'", [$a['id'], $type, $label])) {
            throw ValidationException::withMessage('label', 'An active ' . self::TYPES[$type] . ' with this label already exists. Use Rotate to replace its value.');
        }
        $this->assertNotDuplicate($a, $value);
        $id = $this->db->transaction(function () use ($a, $type, $label, $value, $expires, $actor): int {
            $id = $this->store($a, $type, $label, $value, $expires, 1, null, $actor);
            SellerAccountHistory::write($this->db, (int) $a['id'], 'credential_added', null, $this->summary($id), null, $actor);
            return $id;
        });
        App::activity()->log('seller_accounts.credential_added', 'Added ' . self::TYPES[$type] . " \"{$label}\" to seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, newValues: $this->summary($id));
        $this->afterChange($a, $actor);
        return $id;
    }

    /** Change the label or expiry date. The value can only be changed by rotating. @param array<string, mixed> $a @param array<string, mixed> $c @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function updateDetails(array $a, array $c, array $data, array $actor): void
    {
        $this->assertUsable($a);
        $this->assertActive($c);
        $label = $this->label($data, (string) $c['label']);
        $expires = $this->expiry($data, true);
        if ($label === $c['label'] && $expires === $c['expires_at']) {
            return;
        }
        if ($label !== $c['label'] && $this->db->scalar("SELECT 1 FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND credential_type = ? AND LOWER(label) = LOWER(?) AND status = 'active' AND id <> ?",
            [$a['id'], $c['credential_type'], $label, $c['id']])) {
            throw ValidationException::withMessage('label', 'Another active credential of this type already has this label.');
        }
        $old = ['label' => $c['label'], 'expires' => $c['expires_at']];
        $new = ['label' => $label, 'expires' => $expires];
        $this->db->update('ecommerce_seller_account_credentials', ['label' => $label, 'expires_at' => $expires, 'updated_by' => (int) $actor['id'], 'updated_at' => now()], ['id' => $c['id']]);
        SellerAccountHistory::write($this->db, (int) $a['id'], 'credential_updated', $old, $new + ['credential' => (int) $c['id']], null, $actor);
        App::activity()->log('seller_accounts.credential_updated', "Updated credential \"{$label}\" on seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, oldValues: $old, newValues: $new);
        $this->afterChange($a, $actor);
    }

    /** Replace a credential's value: a new version is stored and the previous ciphertext is erased. @param array<string, mixed> $a @param array<string, mixed> $c @param array<string, mixed> $data @param array<string, mixed> $actor */
    public function rotate(array $a, array $c, array $data, array $actor): int
    {
        $this->assertUsable($a);
        $this->assertActive($c);
        $value = $this->value($data);
        $expires = $this->expiry($data);
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'Say why the credential is rotated (e.g. scheduled rotation, token refreshed, suspected exposure).');
        }
        $current = (string) $this->db->scalar('SELECT fingerprint FROM ecommerce_seller_account_credentials WHERE id = ?', [$c['id']]);
        if ($current !== '' && hash_equals($current, CredentialVault::fingerprint($value, (int) $a['id']))) {
            throw ValidationException::withMessage('secret_value', 'The new value is the same as the current one.');
        }
        $this->assertNotDuplicate($a, $value, (int) $c['id']);
        $id = $this->db->transaction(function () use ($a, $c, $value, $expires, $reason, $actor): int {
            $changed = $this->db->execute("UPDATE ecommerce_seller_account_credentials SET status = 'rotated', secret_ciphertext = NULL, fingerprint = NULL, rotated_at = ?, rotated_by = ?,
                status_reason = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = 'active'", [now(), (int) $actor['id'], mb_substr($reason, 0, 255), (int) $actor['id'], now(), $c['id']]);
            if ($changed !== 1) {
                throw new DomainRuleException('This credential was changed by someone else. Please refresh.');
            }
            $id = $this->store($a, (string) $c['credential_type'], (string) $c['label'], $value, $expires, (int) $c['version'] + 1, (int) $c['id'], $actor);
            SellerAccountHistory::write($this->db, (int) $a['id'], 'credential_rotated', ['credential' => (int) $c['id'], 'version' => (int) $c['version'], 'hint' => $c['masked_hint']],
                $this->summary($id), $reason, $actor);
            return $id;
        });
        App::activity()->log('seller_accounts.credential_rotated', "Rotated credential \"{$c['label']}\" on seller account {$a['account_code']} (version " . ((int) $c['version'] + 1) . ')',
            'seller_account', (int) $a['id'], module: SellerAccountScope::MODULE, oldValues: ['version' => (int) $c['version'], 'hint' => $c['masked_hint']], newValues: $this->summary($id) + ['reason' => $reason]);
        $this->afterChange($a, $actor);
        return $id;
    }

    /** Delete a credential: the encrypted value is erased; the metadata stays for the audit trail. @param array<string, mixed> $a @param array<string, mixed> $c @param array<string, mixed> $actor */
    public function revoke(array $a, array $c, string $reason, array $actor): void
    {
        $this->assertActive($c);
        if (trim($reason) === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        $this->erase((int) $c['id'], $reason, $actor);
        SellerAccountHistory::write($this->db, (int) $a['id'], 'credential_revoked', null, ['credential' => (int) $c['id'], 'type' => $c['credential_type'], 'label' => $c['label'], 'hint' => $c['masked_hint']], $reason, $actor);
        App::activity()->log('seller_accounts.credential_revoked', "Revoked credential \"{$c['label']}\" on seller account {$a['account_code']}", 'seller_account', (int) $a['id'],
            module: SellerAccountScope::MODULE, newValues: ['credential' => (int) $c['id'], 'hint' => $c['masked_hint'], 'reason' => $reason]);
        $this->afterChange($a, $actor);
    }

    /** Archive: revoke every active credential. @param array<string, mixed> $a @param array<string, mixed> $actor */
    public function revokeAll(array $a, string $reason, array $actor): int
    {
        $ids = array_map('intval', array_column($this->db->select("SELECT id FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$a['id']]), 'id'));
        foreach ($ids as $id) {
            $this->erase($id, $reason, $actor);
        }
        if ($ids !== []) {
            SellerAccountHistory::write($this->db, (int) $a['id'], 'credentials_revoked', null, ['count' => count($ids)], $reason, $actor);
        }
        return count($ids);
    }

    /**
     * Phase 8C integration layer only: the decrypted value of the newest active, unexpired credential of a type.
     * Never call this to display, export or log a value.
     */
    public function secretFor(int $accountId, string $type): ?string
    {
        $r = $this->db->first("SELECT uuid, secret_ciphertext, key_id FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND credential_type = ? AND status = 'active'
            AND secret_ciphertext IS NOT NULL AND (expires_at IS NULL OR expires_at >= ?) ORDER BY version DESC, id DESC LIMIT 1", [$accountId, $type, BusinessDate::today()]);
        return $r === null ? null : CredentialVault::reveal((string) $r['secret_ciphertext'], (string) $r['key_id'], (string) $r['uuid']);
    }

    /** Re-encrypt every active value that uses an older key (after CREDENTIALS_KEY rotation). */
    public function rekeyAll(): int
    {
        $current = CredentialVault::keyId();
        $n = 0;
        foreach ($this->db->select("SELECT id, uuid, seller_account_id, secret_ciphertext, key_id FROM ecommerce_seller_account_credentials WHERE status = 'active' AND secret_ciphertext IS NOT NULL AND key_id <> ?", [$current]) as $r) {
            $enc = CredentialVault::rekey((string) $r['secret_ciphertext'], (string) $r['key_id'], (string) $r['uuid']);
            $this->db->update('ecommerce_seller_account_credentials', ['secret_ciphertext' => $enc['ciphertext'], 'key_id' => $enc['key_id'], 'updated_at' => now()], ['id' => $r['id']]);
            SellerAccountHistory::write($this->db, (int) $r['seller_account_id'], 'credential_rekeyed', null, ['credential' => (int) $r['id']], 'Encryption key rotated');
            $n++;
        }
        if ($n > 0) {
            App::activity()->log('seller_accounts.credentials_rekeyed', "Re-encrypted {$n} seller credential(s) with the current key", null, null, module: SellerAccountScope::MODULE);
        }
        return $n;
    }

    /** Active credentials expiring within the warning window, for the dashboard. @param list<int>|null $accountIds @return list<array<string, mixed>> */
    public function expiring(?array $accountIds, int $days): array
    {
        if ($accountIds === []) {
            return [];
        }
        $in = $accountIds === null ? '' : ' AND c.seller_account_id IN (' . implode(',', array_map('intval', $accountIds)) . ')';
        return $this->db->select("SELECT c.id, c.seller_account_id, c.credential_type, c.label, c.masked_hint, c.expires_at, a.account_code, a.name AS account_name
            FROM ecommerce_seller_account_credentials c JOIN ecommerce_seller_accounts a ON a.id = c.seller_account_id
            WHERE c.status = 'active' AND c.expires_at IS NOT NULL AND c.expires_at <= ? AND a.account_status <> 'archived'{$in} ORDER BY c.expires_at", [BusinessDate::addDays(BusinessDate::today(), $days)]);
    }

    // ---------------------------------------------------------------- internals

    /** @param array<string, mixed> $a @param array<string, mixed> $actor */
    private function store(array $a, string $type, string $label, string $value, ?string $expires, int $version, ?int $previous, array $actor): int
    {
        $uuid = Uuid::v4();
        $enc = CredentialVault::encrypt($value, $uuid);
        return $this->db->insert('ecommerce_seller_account_credentials', [
            'uuid' => $uuid, 'seller_account_id' => (int) $a['id'], 'credential_type' => $type, 'label' => $label, 'secret_ciphertext' => $enc['ciphertext'], 'key_id' => $enc['key_id'],
            'masked_hint' => CredentialVault::mask($value), 'secret_length' => mb_strlen($value), 'fingerprint' => CredentialVault::fingerprint($value, (int) $a['id']),
            'version' => $version, 'previous_id' => $previous, 'status' => 'active', 'expires_at' => $expires,
            'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $actor */
    private function erase(int $id, string $reason, array $actor): void
    {
        $this->db->execute("UPDATE ecommerce_seller_account_credentials SET status = 'revoked', secret_ciphertext = NULL, fingerprint = NULL, revoked_at = ?, revoked_by = ?, status_reason = ?,
            updated_by = ?, updated_at = ? WHERE id = ? AND status = 'active'", [now(), (int) $actor['id'], mb_substr($reason, 0, 255), (int) $actor['id'], now(), $id]);
    }

    /** @return array<string, mixed> */
    private function summary(int $id): array
    {
        $c = $this->find($id);
        return ['credential' => $id, 'type' => $c['credential_type'], 'label' => $c['label'], 'hint' => $c['masked_hint'], 'version' => (int) $c['version'], 'expires' => $c['expires_at']];
    }

    /** Derived connection status after credentials change. @param array<string, mixed> $a @param array<string, mixed> $actor */
    private function afterChange(array $a, array $actor): void
    {
        $svc = new SellerAccountService($this->db);
        $svc->refreshExpired((int) $a['id']);
        $fresh = $svc->find((int) $a['id']);
        $live = (int) $this->db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active' AND (expires_at IS NULL OR expires_at >= ?)", [$a['id'], BusinessDate::today()]);
        if ($fresh !== null && $live === 0 && $fresh['connection_status'] === 'ready_for_integration') {
            $svc->setConnection($fresh, 'configuration_required', 'No valid credential remains', $actor);
        }
    }

    /** @param array<string, mixed> $a */
    private function assertUsable(array $a): void
    {
        if (!CredentialVault::configured()) {
            throw new DomainRuleException((string) CredentialVault::problem());
        }
        if ($a['account_status'] === 'archived') {
            throw new DomainRuleException('This seller account is archived and read-only.');
        }
    }

    /** @param array<string, mixed> $c */
    private function assertActive(array $c): void
    {
        if ($c['status'] !== 'active') {
            throw new DomainRuleException('Only active credentials can be changed. Rotated and revoked versions are kept for the audit trail only.');
        }
    }

    /** @param array<string, mixed> $data */
    private function label(array $data, string $default): string
    {
        $label = trim((string) preg_replace('/\s+/', ' ', (string) ($data['label'] ?? ''))) ?: $default;
        if (mb_strlen($label) > 100) {
            throw ValidationException::withMessage('label', 'Use at most 100 characters.');
        }
        if (preg_match(self::FORBIDDEN, $label) === 1) {
            throw ValidationException::withMessage('label', 'Marketplace login passwords, PINs, OTPs and banking logins are never stored. Use the API / OAuth credentials the marketplace issues for integrations.');
        }
        return $label;
    }

    /** @param array<string, mixed> $data */
    private function value(array $data): string
    {
        $value = (string) ($data['secret_value'] ?? '');
        $value = trim($value);
        if ($value === '') {
            throw ValidationException::withMessage('secret_value', 'Enter the value.');
        }
        if (mb_strlen($value) < 4 || mb_strlen($value) > 4096) {
            throw ValidationException::withMessage('secret_value', 'The value must be 4 to 4,096 characters long.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw ValidationException::withMessage('secret_value', 'The value contains control characters. Paste it again as plain text.');
        }
        return $value;
    }

    /** @param array<string, mixed> $data */
    private function expiry(array $data, bool $allowPast = false): ?string
    {
        $d = trim((string) ($data['expires_at'] ?? ''));
        if ($d === '') {
            if ((bool) App::settings()->get('seller_require_credential_expiry', false)) {
                throw ValidationException::withMessage('expires_at', 'An expiry date is required (Seller account settings).');
            }
            return null;
        }
        if (!BusinessDate::isValid($d)) {
            throw ValidationException::withMessage('expires_at', 'Enter a valid date.');
        }
        if (!$allowPast && $d < BusinessDate::today()) {
            throw ValidationException::withMessage('expires_at', 'The expiry date has already passed.');
        }
        return $d;
    }

    /** @param array<string, mixed> $a */
    private function assertNotDuplicate(array $a, string $value, int $except = 0): void
    {
        $fp = CredentialVault::fingerprint($value, (int) $a['id']);
        $dup = $this->db->first("SELECT label FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active' AND fingerprint = ? AND id <> ?", [$a['id'], $fp, $except]);
        if ($dup !== null) {
            throw ValidationException::withMessage('secret_value', "This value is already stored on this account as \"{$dup['label']}\".");
        }
    }
}
