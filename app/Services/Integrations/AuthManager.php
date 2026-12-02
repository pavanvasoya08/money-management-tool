<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Services\Ecommerce\SellerAccountService;
use App\Support\CredentialVault;

/**
 * Authentication for every adapter:
 *
 * - Supplies a valid access token, refreshing it shortly before it expires (one refresh at a time per
 *   connection, so a rotating refresh token is never used twice).
 * - Starts and completes authorization flows: a random state (only its SHA-256 is stored) bound to the user and
 *   the integration, valid for 10 minutes and usable once; the adapter then verifies the platform's own callback
 *   signature and exchanges the code.
 * - Stores issued tokens encrypted with the Phase 8B credential vault (AES-256-GCM, CREDENTIALS_KEY, row uuid as
 *   AAD). Tokens are never shown, exported or logged — only a masked hint and the expiry.
 * - Records authentication failures on the connection, the integration and the seller account, and asks for
 *   reauthorization.
 */
final class AuthManager
{
    public const STATE_TTL_MINUTES = 10;
    public const REFRESH_MARGIN_SECONDS = 300;
    public const STATUSES = ['not_authorized' => 'Not authorized', 'authorized' => 'Authorized', 'refresh_required' => 'Refresh required', 'expired' => 'Expired',
        'failed' => 'Authentication failed', 'revoked' => 'Authorization removed'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $integration */
    public function connection(array $integration): array
    {
        $c = $this->db->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$integration['id']]);
        if ($c === null) {
            throw new DomainRuleException('The integration has no API connection record.');
        }
        return $c;
    }

    /** A valid access token for the adapter's API. @param array<string, mixed> $integration */
    public function accessToken(array $integration, ?IntegrationContext $ctx): string
    {
        $adapter = AdapterRegistry::get((string) $integration['adapter']);
        if ($adapter->authType() === 'api_key_secret') {
            throw new IntegrationException('This platform authenticates with API keys, not access tokens.', 'configuration', false, 'no_tokens');
        }
        $c = $this->connection($integration);
        if ($this->usable($c)) {
            return $this->reveal($c, 'access');
        }
        if ($ctx === null) {
            throw new IntegrationException('No context to refresh the access token.', 'configuration', false, 'no_context');
        }
        return $this->refresh($integration, $ctx);
    }

    /** Get a new access token now (scheduled refresh, or the stored one was rejected). @param array<string, mixed> $integration */
    public function refresh(array $integration, IntegrationContext $ctx): string
    {
        $adapter = AdapterRegistry::get((string) $integration['adapter']);
        $c = $this->connection($integration);
        $refresh = $c['refresh_token_ciphertext'] !== null ? $this->reveal($c, 'refresh') : null;
        if ($refresh === null && $adapter->authType() === 'lwa_refresh_token') {
            $refresh = $ctx->secret('refresh_token'); // self-authorized private application
        }
        if ($refresh === null || $refresh === '') {
            $this->markFailed($integration, 'Not authorized yet — use Authorize (or add a refresh token credential for a self-authorized Amazon app).', 'not_authorized');
            throw new IntegrationException('The integration is not authorized.', 'authentication', false, 'not_authorized');
        }
        if ($c['refresh_expires_at'] !== null && $c['refresh_expires_at'] < now()) {
            $this->markFailed($integration, 'The refresh token expired — authorize the store again.', 'expired');
            throw new IntegrationException('The refresh token expired; reauthorization is required.', 'authentication', false, 'refresh_expired');
        }
        // One refresh at a time: claim the connection for 30 seconds.
        $claimed = $this->db->execute('UPDATE ecommerce_api_connections SET last_refreshed_at = ?, updated_at = ? WHERE id = ? AND (last_refreshed_at IS NULL OR last_refreshed_at < ?)',
            [now(), now(), $c['id'], now('-30 seconds')]);
        if ($claimed !== 1) {
            $fresh = $this->connection($integration);
            if ($this->usable($fresh)) {
                return $this->reveal($fresh, 'access');
            }
            throw new IntegrationException('Another process is refreshing the access token; try again shortly.', 'network', true, 'refresh_in_progress', null, 30);
        }
        try {
            $tokens = $adapter->refreshAccessToken($ctx, $refresh);
        } catch (IntegrationException $e) {
            if ($e->category === 'authentication') {
                $this->markFailed($integration, $e->getMessage(), 'failed');
            }
            $this->db->execute('UPDATE ecommerce_api_connections SET last_refreshed_at = NULL WHERE id = ?', [$c['id']]);
            throw $e;
        }
        $this->store($c, $tokens, null, false);
        $ctx->log->log('auth', 'info', 'Access token refreshed' . (isset($tokens['expires_in']) ? ' (valid ' . (int) $tokens['expires_in'] . ' s)' : '') . '.');
        return (string) $tokens['access_token'];
    }

    /**
     * Start an authorization: returns the platform consent URL. The state is random, single-use, bound to the
     * user and the integration, and expires after STATE_TTL_MINUTES.
     * @param array<string, mixed> $integration @param array<string, mixed> $user
     */
    public function start(array $integration, array $user, string $redirectUri, IntegrationContext $ctx): string
    {
        if (!str_starts_with($redirectUri, 'https://') && $integration['environment'] !== 'fixture') {
            throw new DomainRuleException('Authorization needs the ERP to run on HTTPS (set APP_URL to the https:// address): marketplaces only redirect to secure callback URLs.');
        }
        $state = bin2hex(random_bytes(32));
        $this->db->execute('DELETE FROM ecommerce_oauth_states WHERE expires_at < ? OR (integration_id = ? AND user_id = ? AND used_at IS NULL)', [now('-1 day'), $integration['id'], $user['id']]);
        $this->db->insert('ecommerce_oauth_states', ['integration_id' => $integration['id'], 'user_id' => (int) $user['id'], 'state_hash' => hash('sha256', $state),
            'redirect_uri' => $redirectUri, 'expires_at' => now('+' . self::STATE_TTL_MINUTES . ' minutes'), 'created_at' => now()]);
        $url = AdapterRegistry::get((string) $integration['adapter'])->authorizationUrl($ctx, $state, $redirectUri);
        $ctx->log->log('auth', 'info', 'Authorization started by ' . $user['name'] . '; waiting for the marketplace callback.');
        App::activity()->log('integrations.authorization_started', "Started authorization of integration {$integration['name']}", 'integration', (int) $integration['id'], module: 'marketplace_integrations');
        return $url;
    }

    /**
     * Validate the callback state (exists, not used, not expired, same user, same integration) and consume it.
     * @param array<string, mixed> $user @return array<string, mixed> the state row
     */
    public function consumeState(string $state, array $user): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $state)) {
            throw new DomainRuleException('The authorization response is not valid (missing state). Start the authorization again.');
        }
        $row = $this->db->first('SELECT * FROM ecommerce_oauth_states WHERE state_hash = ?', [hash('sha256', $state)]);
        if ($row === null || $row['used_at'] !== null) {
            throw new DomainRuleException('This authorization response was already used or is not recognised. Start the authorization again.');
        }
        if ($row['expires_at'] < now()) {
            throw new DomainRuleException('The authorization took too long and expired. Start it again.');
        }
        if ((int) $row['user_id'] !== (int) $user['id']) {
            throw new DomainRuleException('The authorization was started by a different user. Start it again from your own session.');
        }
        if ($this->db->execute('UPDATE ecommerce_oauth_states SET used_at = ? WHERE id = ? AND used_at IS NULL', [now(), $row['id']]) !== 1) {
            throw new DomainRuleException('This authorization response was already used.');
        }
        return $row;
    }

    /** Exchange the callback code and store the tokens. @param array<string, mixed> $integration @param array<string, string> $query @param array<string, mixed> $user */
    public function complete(array $integration, array $stateRow, array $query, array $user, IntegrationContext $ctx): array
    {
        $adapter = AdapterRegistry::get((string) $integration['adapter']);
        try {
            $tokens = $adapter->completeAuthorization($ctx, $query, (string) $stateRow['redirect_uri']);
        } catch (IntegrationException $e) {
            $this->markFailed($integration, $e->getMessage(), 'failed');
            throw $e;
        }
        $c = $this->connection($integration);
        $this->store($c, $tokens, $user, true);
        $ctx->log->log('auth', 'info', 'Authorization completed by ' . $user['name'] . ($tokens['account_ref'] ? ' for ' . $tokens['account_ref'] : '') . '.');
        App::activity()->log('integrations.authorized', "Authorized integration {$integration['name']}", 'integration', (int) $integration['id'], module: 'marketplace_integrations',
            newValues: ['account' => $tokens['account_ref'] ?? null, 'scopes' => $tokens['scopes'] ?? null]);
        return $tokens;
    }

    /** Remove the stored authorization (tokens erased). @param array<string, mixed> $integration @param array<string, mixed> $user */
    public function revoke(array $integration, array $user, string $reason): void
    {
        $this->db->execute("UPDATE ecommerce_api_connections SET auth_status = 'revoked', access_token_ciphertext = NULL, refresh_token_ciphertext = NULL, access_token_hint = NULL,
            refresh_token_hint = NULL, access_expires_at = NULL, refresh_expires_at = NULL, last_auth_error = ?, updated_at = ? WHERE integration_id = ?", [mb_substr($reason, 0, 255), now(), $integration['id']]);
        $this->db->execute("UPDATE ecommerce_integrations SET connection_state = 'disconnected', status_reason = ?, updated_at = ?, updated_by = ? WHERE id = ?",
            [mb_substr('Authorization removed: ' . $reason, 0, 255), now(), $user['id'], $integration['id']]);
        $svc = new SellerAccountService($this->db);
        $a = $svc->find((int) $integration['seller_account_id']);
        if ($a !== null && $a['connection_status'] === 'connected') {
            $svc->recordVerifiedConnection($a, 'disconnected', 'Marketplace authorization removed: ' . $reason, $user);
        }
        (new IntegrationLogger($this->db, $integration, (int) $user['id']))->log('auth', 'warning', 'Authorization removed by ' . $user['name'] . ': ' . $reason);
        App::activity()->log('integrations.authorization_removed', "Removed the authorization of integration {$integration['name']}", 'integration', (int) $integration['id'],
            module: 'marketplace_integrations', newValues: ['reason' => $reason]);
    }

    /** Record an authentication failure everywhere it matters. @param array<string, mixed> $integration */
    public function markFailed(array $integration, string $message, string $status = 'failed'): void
    {
        $this->db->execute('UPDATE ecommerce_api_connections SET auth_status = ?, auth_failures = auth_failures + 1, last_auth_error = ?, updated_at = ? WHERE integration_id = ?',
            [$status, mb_substr(Masker::text($message), 0, 255), now(), $integration['id']]);
        $this->db->execute("UPDATE ecommerce_integrations SET connection_state = 'authentication_failed', status_reason = ?, updated_at = ? WHERE id = ?",
            [mb_substr(Masker::text($message), 0, 255), now(), $integration['id']]);
        $svc = new SellerAccountService($this->db);
        $a = $svc->find((int) $integration['seller_account_id']);
        if ($a !== null) {
            $svc->recordVerifiedConnection($a, 'authentication_failed', 'Marketplace rejected the authentication: ' . mb_substr(Masker::text($message), 0, 180));
        }
        (new IntegrationLogger($this->db, $integration))->log('auth', 'error', 'Authentication failed: ' . $message, [], null, 'authentication');
    }

    /** Re-encrypt connection tokens after CREDENTIALS_KEY rotation. */
    public function rekeyAll(): int
    {
        $n = 0;
        $current = CredentialVault::keyId();
        foreach ($this->db->select('SELECT * FROM ecommerce_api_connections WHERE token_key_id IS NOT NULL AND token_key_id <> ?', [$current]) as $c) {
            $set = ['token_key_id' => $current, 'updated_at' => now()];
            foreach (['access', 'refresh'] as $kind) {
                $col = $kind . '_token_ciphertext';
                if ($c[$col] !== null) {
                    $set[$col] = CredentialVault::rekey((string) $c[$col], (string) $c['token_key_id'], $c['uuid'] . '|' . $kind)['ciphertext'];
                }
            }
            $this->db->update('ecommerce_api_connections', $set, ['id' => $c['id']]);
            $n++;
        }
        return $n;
    }

    // ---------------------------------------------------------------- internals

    /** @param array<string, mixed> $c */
    private function usable(array $c): bool
    {
        if ($c['access_token_ciphertext'] === null || $c['auth_status'] !== 'authorized') {
            return false;
        }
        return $c['access_expires_at'] === null || strtotime($c['access_expires_at'] . ' UTC') - time() > self::REFRESH_MARGIN_SECONDS;
    }

    /** @param array<string, mixed> $c */
    private function reveal(array $c, string $kind): string
    {
        return CredentialVault::reveal((string) $c[$kind . '_token_ciphertext'], (string) $c['token_key_id'], $c['uuid'] . '|' . $kind);
    }

    /** @param array<string, mixed> $c @param array<string, mixed> $tokens @param array<string, mixed>|null $user */
    private function store(array $c, array $tokens, ?array $user, bool $authorization): void
    {
        if (!CredentialVault::configured()) {
            throw new DomainRuleException((string) CredentialVault::problem());
        }
        $access = CredentialVault::encrypt((string) $tokens['access_token'], $c['uuid'] . '|access');
        $set = ['access_token_ciphertext' => $access['ciphertext'], 'token_key_id' => $access['key_id'], 'access_token_hint' => CredentialVault::mask((string) $tokens['access_token']),
            'access_expires_at' => isset($tokens['expires_in']) && $tokens['expires_in'] !== null ? now('+' . (int) $tokens['expires_in'] . ' seconds') : null,
            'auth_status' => 'authorized', 'last_auth_error' => null, 'updated_at' => now(), 'last_refreshed_at' => now()];
        if (($tokens['refresh_token'] ?? null) !== null && $tokens['refresh_token'] !== '') {
            $set['refresh_token_ciphertext'] = CredentialVault::encrypt((string) $tokens['refresh_token'], $c['uuid'] . '|refresh')['ciphertext'];
            $set['refresh_token_hint'] = CredentialVault::mask((string) $tokens['refresh_token']);
            $set['refresh_expires_at'] = isset($tokens['refresh_expires_in']) && $tokens['refresh_expires_in'] !== null ? now('+' . (int) $tokens['refresh_expires_in'] . ' seconds') : null;
        } elseif ($c['refresh_token_ciphertext'] !== null && $c['token_key_id'] !== $access['key_id']) {
            $set['refresh_token_ciphertext'] = CredentialVault::rekey((string) $c['refresh_token_ciphertext'], (string) $c['token_key_id'], $c['uuid'] . '|refresh')['ciphertext'];
        }
        if ($authorization) {
            $set += ['authorized_at' => now(), 'authorized_by' => $user['id'] ?? null, 'auth_failures' => 0, 'scopes' => isset($tokens['scopes']) ? mb_substr((string) $tokens['scopes'], 0, 500) : null,
                'external_account_ref' => isset($tokens['account_ref']) ? mb_substr((string) $tokens['account_ref'], 0, 150) : $c['external_account_ref']];
        }
        $this->db->update('ecommerce_api_connections', $set, ['id' => $c['id']]);
    }
}
