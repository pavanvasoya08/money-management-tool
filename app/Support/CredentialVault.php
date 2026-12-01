<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Env;
use App\Exceptions\DomainRuleException;

/**
 * Encryption for marketplace credentials (API keys, secrets, tokens, client / merchant IDs).
 *
 * - AES-256-GCM (authenticated encryption), random 96-bit nonce per value, 128-bit tag.
 * - The key comes only from the environment: CREDENTIALS_KEY="base64:<32 bytes>" in .env (create it with
 *   `php bin/console key:generate --credentials`). It is separate from APP_KEY, never stored in the
 *   database and never logged. Only a short key fingerprint (key_id) is stored next to the ciphertext.
 * - Each value is bound to its credential row through additional authenticated data (the row UUID), so a
 *   ciphertext copied to another row fails to decrypt.
 * - Key rotation: put the old key in CREDENTIALS_KEY_PREVIOUS, set a new CREDENTIALS_KEY and run
 *   `php bin/console credentials:rekey`; values encrypted with the previous key stay readable until then.
 * - Missing or malformed key: configured() is false and every operation refuses with a clear message
 *   (fail closed) — nothing is ever stored unencrypted.
 *
 * reveal() exists only for the Phase 8C integration layer. No route, page, export or log calls it.
 */
final class CredentialVault
{
    private const PREFIX = 'cv1:';
    private const AAD = 'erp-seller-credential|';

    public static function configured(): bool
    {
        return self::current() !== null;
    }

    /** Why the vault cannot be used (null when it can). */
    public static function problem(): ?string
    {
        $raw = (string) Env::get('CREDENTIALS_KEY', '');
        if ($raw === '') {
            return 'Credential storage is not configured: CREDENTIALS_KEY is missing from .env. Run "php bin/console key:generate --credentials" on the server.';
        }
        return self::current() === null ? 'Credential storage is not configured correctly: CREDENTIALS_KEY must be "base64:" followed by 32 random bytes.' : null;
    }

    /** Fingerprint of the active key (stored with each value; reveals nothing about the key). */
    public static function keyId(): ?string
    {
        $k = self::current();
        return $k === null ? null : self::idOf($k);
    }

    /** @return array{ciphertext: string, key_id: string} */
    public static function encrypt(string $plain, string $rowUuid): array
    {
        $key = self::current() ?? throw new DomainRuleException(self::problem() ?? 'Credential storage is not configured.');
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::sub($key, 'enc'), OPENSSL_RAW_DATA, $iv, $tag, self::AAD . $rowUuid, 16);
        if ($cipher === false) {
            throw new DomainRuleException('The credential could not be encrypted.');
        }
        return ['ciphertext' => self::PREFIX . base64_encode($iv . $tag . $cipher), 'key_id' => self::idOf($key)];
    }

    /** Integration layer only (Phase 8C). Never call this to display a value. */
    public static function reveal(string $stored, string $keyId, string $rowUuid): string
    {
        $key = self::keyFor($keyId) ?? throw new DomainRuleException('The key that encrypted this credential is not available. Restore CREDENTIALS_KEY or CREDENTIALS_KEY_PREVIOUS.');
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new DomainRuleException('Unknown credential format.');
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new DomainRuleException('The stored credential is corrupted.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::sub($key, 'enc'), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::AAD . $rowUuid);
        if ($plain === false) {
            throw new DomainRuleException('The stored credential failed its integrity check.');
        }
        return $plain;
    }

    /** Re-encrypt a value with the current key (key rotation). @return array{ciphertext: string, key_id: string} */
    public static function rekey(string $stored, string $keyId, string $rowUuid): array
    {
        return self::encrypt(self::reveal($stored, $keyId, $rowUuid), $rowUuid);
    }

    /** Keyed hash to notice the same secret saved twice on one account, without decrypting. */
    public static function fingerprint(string $plain, int $accountId): string
    {
        $key = self::current() ?? throw new DomainRuleException(self::problem() ?? 'Credential storage is not configured.');
        return hash_hmac('sha256', $accountId . '|' . $plain, self::sub($key, 'fp'));
    }

    /** The only part of a secret ever shown again: the last four characters of long values. */
    public static function mask(string $plain): string
    {
        $len = mb_strlen($plain);
        return $len >= 16 ? '••••' . mb_substr($plain, -4) : '••••••••';
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    public static function previousKeyId(): ?string
    {
        $k = self::parse((string) Env::get('CREDENTIALS_KEY_PREVIOUS', ''));
        return $k === null ? null : self::idOf($k);
    }

    private static function keyFor(string $keyId): ?string
    {
        foreach ([self::current(), self::parse((string) Env::get('CREDENTIALS_KEY_PREVIOUS', ''))] as $k) {
            if ($k !== null && hash_equals(self::idOf($k), $keyId)) {
                return $k;
            }
        }
        return null;
    }

    private static function current(): ?string
    {
        return self::parse((string) Env::get('CREDENTIALS_KEY', ''));
    }

    private static function parse(string $value): ?string
    {
        if (!str_starts_with($value, 'base64:')) {
            return null;
        }
        $key = base64_decode(substr($value, 7), true);
        return $key !== false && strlen($key) === 32 ? $key : null;
    }

    private static function idOf(string $key): string
    {
        return substr(hash_hmac('sha256', 'key-id', $key), 0, 16);
    }

    private static function sub(string $key, string $label): string
    {
        return hash_hmac('sha256', 'credentials|' . $label, $key, true);
    }
}
