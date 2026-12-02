<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Services\Integrations\Http\HttpClient;
use Closure;

/**
 * Everything an adapter needs for one call: the integration and its seller account, the non-secret config,
 * the HTTP client, the logger, and two closures that reveal secrets only at the moment they are needed
 * (a configured credential from the Phase 8B vault, and a valid access token from the AuthManager).
 */
final class IntegrationContext
{
    /**
     * @param array<string, mixed> $integration @param array<string, mixed> $account @param array<string, string> $config
     * @param Closure(string): ?string $secret @param Closure(): string $accessToken
     */
    public function __construct(
        public readonly array $integration,
        public readonly array $account,
        public readonly array $config,
        public readonly HttpClient $http,
        public readonly IntegrationLogger $log,
        private readonly Closure $secret,
        private readonly Closure $accessToken,
    ) {
    }

    public function config(string $key, string $default = ''): string
    {
        $v = $this->config[$key] ?? '';
        return $v !== '' ? (string) $v : $default;
    }

    /** A Phase 8B credential value (client secret, API key …). Never log or display it. */
    public function secret(string $type): ?string
    {
        return ($this->secret)($type);
    }

    public function requireSecret(string $type, string $label): string
    {
        $v = $this->secret($type);
        if ($v === null || $v === '') {
            throw IntegrationException::configuration("Add the {$label} to the seller account's credentials first.");
        }
        return $v;
    }

    /** A valid access token (refreshed when it is about to expire). Never log or display it. */
    public function accessToken(): string
    {
        return ($this->accessToken)();
    }

    public function environment(): string
    {
        return (string) $this->integration['environment'];
    }
}
