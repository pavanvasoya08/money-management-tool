<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Core\Config;
use App\Core\Database;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Integrations\Http\CurlTransport;
use App\Services\Integrations\Http\FixtureTransport;
use App\Services\Integrations\Http\HttpClient;
use App\Services\Integrations\Http\Transport;
use Closure;
use RuntimeException;

/**
 * Builds the IntegrationContext for an integration: chooses the transport (real HTTPS, or recorded fixtures for
 * "fixture" integrations and automated tests — never in production), wires the HTTP client, the logger, the
 * credential vault and the AuthManager's token supply.
 */
final class IntegrationRuntime
{
    /** Automated tests only: fn(array $integration): Transport. Refused when APP_ENV is production. */
    public static ?Closure $transportFactory = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $integration */
    public function context(array $integration, ?int $userId = null, ?int $jobId = null): IntegrationContext
    {
        $adapter = AdapterRegistry::get((string) $integration['adapter']);
        $account = $this->db->first('SELECT * FROM ecommerce_seller_accounts WHERE id = ?', [$integration['seller_account_id']]) ?? throw new RuntimeException('Seller account missing.');
        $log = (new IntegrationLogger($this->db, $integration, $userId))->forJob($jobId);
        $http = new HttpClient($this->transport($integration), $this->db, $integration, $log, AdapterRegistry::rateState($adapter->key()));
        $config = is_array($integration['config'] ?? null) ? $integration['config'] : (array) json_decode((string) ($integration['config'] ?? ''), true);
        $creds = new SellerCredentialService($this->db);
        $accountId = (int) $integration['seller_account_id'];
        $secret = static fn (string $type): ?string => $creds->secretFor($accountId, $type);
        $auth = new AuthManager($this->db);
        $ctx = null;
        $token = static function () use (&$ctx, $auth, $integration): string {
            return $auth->accessToken($integration, $ctx);
        };
        $ctx = new IntegrationContext($integration, $account, array_map('strval', $config), $http, $log, $secret, $token);
        return $ctx;
    }

    /** @param array<string, mixed> $integration */
    public function transport(array $integration): Transport
    {
        if (self::$transportFactory !== null) {
            if (Config::get('app.env') === 'production') {
                throw new RuntimeException('Test transports are disabled in production.');
            }
            return (self::$transportFactory)($integration);
        }
        if ($integration['environment'] === 'fixture') {
            return FixtureTransport::forAdapter((string) $integration['adapter']); // throws in production
        }
        return new CurlTransport();
    }

    /** True when fixture (test / demo) integrations may be created in this installation. */
    public static function fixturesAllowed(): bool
    {
        return Config::get('app.env') !== 'production';
    }
}
