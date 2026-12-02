<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\DomainRuleException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Ecommerce\PlatformService;
use App\Services\Ecommerce\SellerAccountScope;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Gst\GstinValidator;
use App\Services\Integrations\AdapterRegistry;
use App\Services\Integrations\Adapters\ShopifyAdapter;
use App\Services\Integrations\AuthManager;
use App\Services\Integrations\ConflictService;
use App\Services\Integrations\Http\FixtureState;
use App\Services\Integrations\Http\FixtureTransport;
use App\Services\Integrations\Http\HttpClient;
use App\Services\Integrations\Http\HttpRequest;
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\IntegrationRuntime;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\Masker;
use App\Services\Integrations\OrderImportService;
use App\Services\Integrations\ProductMappingService;
use App\Services\Integrations\SyncJobService;
use App\Services\Integrations\SyncRunner;
use App\Services\Integrations\SyncScheduler;
use App\Services\Integrations\WebhookService;
use App\Services\Inventory\EntryService;
use App\Services\Inventory\ReservationService;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\DatedMappingService;
use App\Services\Product\ProductService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;
use Tests\TestCase;

/**
 * Phase 8C: adapters, authentication (OAuth state, callback HMAC, token storage and refresh, failures), HTTP client
 * (HTTPS, retries, rate limits), product import and mapping (SKU suggestions, approval, duplicates), inventory sync
 * (available-to-sell, reservations, safety stock, conflicts, no stock movements), order import (idempotency,
 * validation, encrypted buyer data), webhooks (signature, replay, duplicates), jobs (locks, cancel, retry, backoff,
 * recovery), scope and credential secrecy.
 *
 * Every marketplace response here comes from TEST FIXTURES (tests/Fixtures/marketplaces) — no real marketplace is
 * contacted.
 */
final class MarketplaceIntegrationTest extends TestCase
{
    private const CLIENT_SECRET = 'shpss_fixture_client_secret_0123456789abcdef';
    private const CLIENT_ID = 'fixture-client-id-7f3a';

    private array $root;
    private array $account;
    private int $whA;
    private int $whB;
    private array $mug;
    private array $lamp;

    public function setUp(): void
    {
        $this->freshDatabase();
        FixtureState::reset();
        HttpClient::$sleeper = static function (float $s): void {
        };
        IntegrationRuntime::$transportFactory = null;
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $platforms = new PlatformService($db);
        $cat = (int) $db->scalar("SELECT id FROM ecommerce_platform_categories WHERE code = 'marketplace'");
        $pid = $platforms->create(['name' => 'Shopify Store', 'platform_code' => 'SHOPIFY', 'category_id' => $cat], $this->root);
        $platforms->changeStatus($platforms->find($pid), 'active', '', $this->root);
        $ws = new WarehouseService($db);
        $type = (int) $db->scalar("SELECT id FROM warehouse_types WHERE code = 'main'");
        $this->whA = $ws->create(['name' => 'Ahmedabad Main', 'warehouse_type_id' => $type], $this->root);
        $this->whB = $ws->create(['name' => 'Jaipur Store', 'warehouse_type_id' => $type], $this->root);
        $svc = new SellerAccountService($db);
        $aid = $svc->create(['name' => 'Mehta Home Shopify', 'platform_id' => $pid], $this->root);
        $first14 = '24AAACM1234A1Z';
        $gst = (new \App\Services\Gst\GstRegistrationService($db))->create(['gstin' => $first14 . GstinValidator::checksum($first14), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) $db->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'Ahmedabad', 'addr_state_id' => (int) $db->scalar("SELECT id FROM gst_states WHERE code = '24'"), 'addr_pin_code' => '380001'], $this->root)[0];
        (new DatedMappingService($db, 'seller_gst'))->add($svc->find($aid), $gst, [], $this->root);
        (new DatedMappingService($db, 'seller_warehouse'))->add($svc->find($aid), $this->whA, [], $this->root);
        $svc->configure($svc->find($aid), ['default_gst_registration_id' => $gst, 'default_warehouse_id' => $this->whA], $this->root);
        $svc->requestActivation($svc->find($aid), $this->root);
        $this->account = $svc->find($aid);
        $this->mug = $this->product('Stoneware Coffee Mug 350 ml', 'MUG-00001');
        $this->lamp = $this->product('Linen Shade Table Lamp', 'LAMP-00001');
        $this->product('Store Gift Card', 'GIFTCARD-ERP-1'); // same name as a listing, different SKU: must NOT be suggested
        $this->stock($this->whA, [[$this->mug['id'], '20'], [$this->lamp['id'], '3']]);
        $this->stock($this->whB, [[$this->mug['id'], '50']]); // not mapped to the seller account: never offered
        (new ReservationService($db))->reserve(['reference_type' => 'internal', 'reference_no' => 'EXPO-1', 'warehouse_id' => $this->whA, 'lines' => [['product_id' => $this->mug['id'], 'quantity' => '5']]], $this->root);
    }

    public function tearDown(): void
    {
        IntegrationRuntime::$transportFactory = null;
        HttpClient::$sleeper = null;
        FixtureState::reset();
    }

    private function product(string $name, string $sku): array
    {
        $type = (int) App::db()->scalar("SELECT id FROM product_types WHERE code = 'physical'");
        [$id] = (new ProductService(App::db()))->create(['name' => $name, 'product_type_id' => $type, 'unit' => 'pcs', 'sku' => $sku], $this->root, true);
        return (new ProductService(App::db()))->find($id);
    }

    /** @param list<array{0: int, 1: string}> $lines */
    private function stock(int $wh, array $lines): void
    {
        $svc = new EntryService(App::db());
        $id = $svc->save('opening', ['entry_type' => 'opening', 'warehouse_id' => $wh, 'entry_date' => BusinessDate::today(), 'reason' => 'Opening',
            'lines' => array_map(static fn ($l) => ['product_id' => $l[0], 'quantity' => $l[1], 'unit_cost' => '100'], $lines)], null, $this->root);
        $svc->submit($svc->find($id), $this->root);
    }

    private function credential(string $type, string $value): void
    {
        (new SellerCredentialService(App::db()))->add((new SellerAccountService(App::db()))->find((int) $this->account['id']), ['credential_type' => $type, 'label' => $type, 'secret_value' => $value], $this->root);
    }

    /** A Shopify integration answered by fixtures, connected and active. */
    private function shopify(string $env = 'fixture', bool $activate = true): array
    {
        $svc = new IntegrationService(App::db());
        $id = $svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'shopify', 'environment' => $env,
            'config' => ['shop_domain' => 'mehta-home-fixture.myshopify.com', 'location_id' => 'gid://shopify/Location/7001']], $this->root);
        $this->credential('client_id', self::CLIENT_ID);
        $this->credential('client_secret', self::CLIENT_SECRET);
        $i = $svc->find($id);
        // Authorize through the real callback path (state + HMAC), answered by the fixture token endpoint.
        $this->authorize($i);
        $i = $svc->find($id);
        if ($activate) {
            $svc->testConnection($i, $this->root);
            $svc->activate($svc->find($id), $this->root);
            $svc->update($svc->find($id), ['product_sync_enabled' => '1', 'inventory_sync_enabled' => '1', 'order_sync_enabled' => '1', 'safety_stock' => '2', 'conflict_policy' => 'manual_review'], $this->root);
        }
        return $svc->find($id);
    }

    private function authorize(array $i): array
    {
        $auth = new AuthManager(App::db());
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $url = $auth->start($i, $this->root, 'https://erp.example.com/ecommerce/integrations/oauth/callback', $ctx);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $query = ['code' => 'fixture-code', 'host' => 'YWRtaW4uc2hvcGlmeS5jb20', 'shop' => 'mehta-home-fixture.myshopify.com', 'state' => $q['state'], 'timestamp' => (string) time()];
        $query['hmac'] = $this->hmac($query);
        $state = $auth->consumeState($q['state'], $this->root);
        return $auth->complete($i, $state, $query, $this->root, $ctx);
    }

    /** @param array<string, string> $q */
    private function hmac(array $q): string
    {
        ksort($q);
        return hash_hmac('sha256', implode('&', array_map(static fn ($k, $v) => $k . '=' . $v, array_keys($q), $q)), self::CLIENT_SECRET);
    }

    private function run(array $i, string $type, string $mode = 'full', array $params = []): array
    {
        $jobs = new SyncJobService(App::db());
        $id = $jobs->enqueue((new IntegrationService(App::db()))->find((int) $i['id']), $type, $mode, 'manual', $params, $this->root);
        (new SyncRunner(App::db()))->work(5, 30);
        return $jobs->find($id);
    }

    // ---------------------------------------------------------------- adapters & setup

    public function testAdaptersAreOnlyTheImplementedOnesAndCapabilitiesFollowThem(): void
    {
        $this->assertSame(['shopify', 'woocommerce', 'amazon_sp_api'], array_keys(AdapterRegistry::ADAPTERS));
        $this->assertTrue(isset(AdapterRegistry::UNSUPPORTED['Flipkart']) && isset(AdapterRegistry::UNSUPPORTED['Meesho']), 'unsupported platforms are listed, not faked');
        $this->assertThrows(IntegrationException::class, fn () => AdapterRegistry::get('flipkart'), 'not supported');
        $this->assertFalse(in_array('webhooks', AdapterRegistry::get('amazon_sp_api')->capabilities(), true), 'Amazon has no HTTP webhooks');
        foreach (AdapterRegistry::all() as $a) {
            foreach ($a->docs() as $url) {
                $this->assertTrue(str_starts_with($url, 'https://shopify.dev/') || str_starts_with($url, 'https://woocommerce.') || str_starts_with($url, 'https://developer-docs.amazon.com/'), 'official docs: ' . $url);
            }
        }
        // 8A: a capability may be marked operational only when an adapter of the platform provides it
        $platforms = new PlatformService(App::db());
        $p = $platforms->find((int) $this->account['platform_id']);
        $this->assertThrows(ValidationException::class, fn () => $platforms->saveCapabilities($p, ['inventory_sync' => ['platform_support' => 'supported', 'erp_status' => 'operational']], $this->root), 'not provided');
        (new IntegrationService(App::db()))->create(['seller_account_id' => $this->account['id'], 'adapter' => 'shopify', 'environment' => 'fixture', 'config' => ['shop_domain' => 'a-b.myshopify.com']], $this->root);
        $platforms->saveCapabilities($p, ['inventory_sync' => ['platform_support' => 'supported', 'erp_status' => 'operational']], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $platforms->saveCapabilities($p, ['settlement_sync' => ['platform_support' => 'supported', 'erp_status' => 'operational']], $this->root));
    }

    public function testIntegrationValidationAndUniqueness(): void
    {
        $svc = new IntegrationService(App::db());
        $base = ['seller_account_id' => $this->account['id'], 'environment' => 'production'];
        $this->assertThrows(ValidationException::class, fn () => $svc->create($base + ['adapter' => 'flipkart'], $this->root));
        $this->assertThrows(ValidationException::class, fn () => $svc->create($base + ['adapter' => 'shopify', 'config' => ['shop_domain' => 'evil.example.com']], $this->root), 'myshopify.com');
        $this->assertThrows(ValidationException::class, fn () => $svc->create($base + ['adapter' => 'woocommerce', 'config' => ['site_url' => 'http://shop.example.com']], $this->root), 'https');
        $this->assertThrows(ValidationException::class, fn () => $svc->create(array_merge($base, ['adapter' => 'shopify', 'environment' => 'sandbox', 'config' => ['shop_domain' => 'a.myshopify.com']]), $this->root), 'sandbox');
        $id = $svc->create($base + ['adapter' => 'woocommerce', 'config' => ['site_url' => 'https://Shop.Example.com/']], $this->root);
        $i = $svc->find($id);
        $this->assertSame('https://shop.example.com', $i['config']['site_url']);
        $this->assertSame('draft', $i['status']);
        $this->assertSame('not_connected', $i['connection_state']);
        $this->assertSame(40, strlen((string) $i['webhook_token']));
        $this->assertThrows(ValidationException::class, fn () => $svc->create($base + ['adapter' => 'woocommerce', 'config' => ['site_url' => 'https://other.example.com']], $this->root), 'already has');
        $this->assertThrows(DomainRuleException::class, fn () => $svc->activate($i, $this->root), 'Test the connection');
        $this->assertThrows(DomainRuleException::class, fn () => (new SyncJobService(App::db()))->enqueue($i, 'product_import', 'full', 'manual', [], $this->root), 'must be active');
        // price pushing cannot be switched on: no adapter implements it
        $this->assertThrows(ValidationException::class, fn () => $svc->setFieldRule($i, 'price', 'erp_to_marketplace', $this->root), 'cannot be sent');
    }

    // ---------------------------------------------------------------- authentication

    public function testOauthStateCallbackHmacAndEncryptedTokens(): void
    {
        $svc = new IntegrationService(App::db());
        $id = $svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'shopify', 'environment' => 'fixture', 'config' => ['shop_domain' => 'mehta-home-fixture.myshopify.com']], $this->root);
        $this->credential('client_id', self::CLIENT_ID);
        $this->credential('client_secret', self::CLIENT_SECRET);
        $i = $svc->find($id);
        $auth = new AuthManager(App::db());
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $this->assertThrows(DomainRuleException::class, fn () => $auth->start(array_merge($i, ['environment' => 'production']), $this->root, 'http://erp.local/cb', $ctx), 'HTTPS');
        $url = $auth->start($i, $this->root, 'https://erp.example.com/cb', $ctx);
        $this->assertTrue(str_starts_with($url, 'https://mehta-home-fixture.myshopify.com/admin/oauth/authorize?'), 'consent page of the configured shop');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(self::CLIENT_ID, $q['client_id']);
        $this->assertSame(64, strlen($q['state']));
        $this->assertSame(0, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_oauth_states WHERE state_hash = ?', [$q['state']]), 'the state itself is never stored');
        // another user cannot use the callback
        $other = $this->makeUser('other@example.com', ['super-admin'], name: 'Other');
        $this->assertThrows(DomainRuleException::class, fn () => $auth->consumeState($q['state'], $other), 'different user');
        $this->assertThrows(DomainRuleException::class, fn () => $auth->consumeState(str_repeat('a', 64), $this->root), 'not recognised');
        $state = $auth->consumeState($q['state'], $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $auth->consumeState($q['state'], $this->root), 'already used');
        // a forged callback (bad HMAC) and a callback from another shop are refused
        $query = ['code' => 'c1', 'shop' => 'mehta-home-fixture.myshopify.com', 'state' => $q['state'], 'timestamp' => (string) time()];
        $this->assertThrows(IntegrationException::class, fn () => $auth->complete($i, $state, $query + ['hmac' => str_repeat('0', 64)], $this->root, $ctx), 'signature');
        $evil = ['code' => 'c1', 'shop' => 'attacker.myshopify.com', 'state' => $q['state'], 'timestamp' => (string) time()];
        $this->assertThrows(IntegrationException::class, fn () => $auth->complete($i, $state, $evil + ['hmac' => $this->hmac($evil)], $this->root, $ctx), 'different shop');
        $this->assertSame('authentication_failed', $svc->find($id)['connection_state']);
        // expired states are refused
        $url2 = $auth->start($svc->find($id), $this->root, 'https://erp.example.com/cb', $ctx);
        parse_str((string) parse_url($url2, PHP_URL_QUERY), $q2);
        App::db()->execute('UPDATE ecommerce_oauth_states SET expires_at = ? WHERE state_hash = ?', [now('-1 minute'), hash('sha256', $q2['state'])]);
        $this->assertThrows(DomainRuleException::class, fn () => $auth->consumeState($q2['state'], $this->root), 'expired');
        // the real path stores encrypted tokens
        $tokens = $this->authorize($svc->find($id));
        $c = App::db()->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$id]);
        $this->assertSame('authorized', $c['auth_status']);
        $this->assertNotContains($tokens['access_token'], (string) $c['access_token_ciphertext']);
        $this->assertNotContains($tokens['refresh_token'], (string) $c['refresh_token_ciphertext']);
        $this->assertTrue(str_starts_with((string) $c['access_token_hint'], '••••'));
        $this->assertSame(substr($tokens['access_token'], -4), substr((string) $c['access_token_hint'], -4));
        $this->assertTrue($c['access_expires_at'] > now('+55 minutes') && $c['refresh_expires_at'] > now('+80 days'), 'expiring offline token + refresh token');
        $this->assertSame($tokens['access_token'], $auth->accessToken($svc->find($id), $ctx), 'decrypted only for API calls');
        // tokens never reach logs or the activity log
        foreach ([$tokens['access_token'], $tokens['refresh_token'], self::CLIENT_SECRET] as $secret) {
            $this->assertSame(0, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_sync_logs WHERE message LIKE ? OR context LIKE ?', ['%' . $secret . '%', '%' . $secret . '%']));
            $this->assertSame(0, (int) App::db()->scalar('SELECT COUNT(*) FROM activity_logs WHERE properties LIKE ? OR description LIKE ?', ['%' . $secret . '%', '%' . $secret . '%']));
        }
    }

    public function testTokenRefreshExpiryAndAuthenticationFailure(): void
    {
        $i = $this->shopify();
        $auth = new AuthManager(App::db());
        $old = App::db()->first('SELECT access_token_ciphertext, refresh_token_ciphertext FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]);
        App::db()->execute('UPDATE ecommerce_api_connections SET access_expires_at = ?, last_refreshed_at = NULL WHERE integration_id = ?', [now('+2 minutes'), $i['id']]);
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $token = $auth->accessToken($i, $ctx);
        $new = App::db()->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]);
        $this->assertTrue(str_starts_with($token, 'shpat_fixture'));
        $this->assertNotSame($old['access_token_ciphertext'], $new['access_token_ciphertext'], 'refreshed shortly before expiry');
        $this->assertNotSame($old['refresh_token_ciphertext'], $new['refresh_token_ciphertext'], 'Shopify returns a new refresh token each time');
        $this->assertTrue($new['access_expires_at'] > now('+55 minutes'));
        // an expired refresh token needs reauthorization
        App::db()->execute('UPDATE ecommerce_api_connections SET access_expires_at = ?, refresh_expires_at = ?, last_refreshed_at = NULL WHERE integration_id = ?', [now('-1 minute'), now('-1 minute'), $i['id']]);
        $this->assertThrows(IntegrationException::class, fn () => $auth->accessToken($i, $ctx), 'reauthorization');
        $this->assertSame('expired', App::db()->scalar('SELECT auth_status FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]));
        $this->assertSame('authentication_failed', (new IntegrationService(App::db()))->find((int) $i['id'])['connection_state']);
        $this->assertSame('authentication_failed', (new SellerAccountService(App::db()))->find((int) $this->account['id'])['connection_status'], 'the Phase 8B account shows it too');
        // a rejected refresh (revoked app) is an authentication failure too, and the scheduler stops syncing it
        $this->authorize((new IntegrationService(App::db()))->find((int) $i['id']));
        App::db()->update('ecommerce_integrations', ['connection_state' => 'connected'], ['id' => $i['id']]);
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')
            ->on('POST', '#/admin/oauth/access_token$#', ['status' => 401, 'body' => ['error' => 'invalid_request']]);
        App::db()->execute('UPDATE ecommerce_api_connections SET access_expires_at = ?, last_refreshed_at = NULL WHERE integration_id = ?', [now('-1 minute'), $i['id']]);
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $this->assertThrows(IntegrationException::class, fn () => $auth->accessToken($i, $ctx), 'authorize the store again');
        $c = App::db()->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]);
        $this->assertSame('failed', $c['auth_status']);
        $this->assertTrue((int) $c['auth_failures'] >= 1);
        $this->assertSame(0, (new SyncScheduler(App::db()))->run()['queued'], 'no scheduled syncs while authentication fails');
        // removing the authorization erases the tokens
        $auth->revoke((new IntegrationService(App::db()))->find((int) $i['id']), $this->root, 'App uninstalled');
        $c = App::db()->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]);
        $this->assertNull($c['access_token_ciphertext']);
        $this->assertNull($c['refresh_token_ciphertext']);
        $this->assertSame('revoked', $c['auth_status']);
    }

    public function testWooCommerceApiKeysAndAmazonLwaRefreshToken(): void
    {
        $svc = new IntegrationService(App::db());
        $woo = $svc->find($svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'woocommerce', 'environment' => 'fixture', 'config' => ['site_url' => 'https://shop.mehtahome.example']], $this->root));
        $this->assertThrows(IntegrationException::class, fn () => $svc->testConnection($woo, $this->root), 'consumer key');
        $this->credential('api_key', 'ck_' . str_repeat('a1', 20));
        $this->credential('api_secret', 'cs_' . str_repeat('b2', 20));
        $r = $svc->testConnection($svc->find((int) $woo['id']), $this->root);
        $this->assertSame('3', $r['details']['Products']);
        $this->assertSame('authorized', App::db()->scalar('SELECT auth_status FROM ecommerce_api_connections WHERE integration_id = ?', [$woo['id']]));
        $this->assertNotSame('connected', (new SellerAccountService(App::db()))->find((int) $this->account['id'])['connection_status'], 'a test fixture never marks the real seller account connected');
        // Amazon, self-authorized private app: the refresh token is a credential; access tokens come from LWA
        $amz = $svc->find($svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'amazon_sp_api', 'environment' => 'fixture',
            'config' => ['region' => 'eu', 'marketplace_id' => 'A21TJRUUN4KGV', 'selling_partner_id' => 'A3FIXTURE01']], $this->root));
        $this->credential('client_id', 'amzn1.application-oa2-client.fixture');
        $this->credential('client_secret', 'amzn1.oa2-cs.v1.fixture-secret');
        $this->assertThrows(IntegrationException::class, fn () => $svc->testConnection($svc->find((int) $amz['id']), $this->root), 'not authorized');
        $this->credential('refresh_token', 'Atzr|IwEBfixture-self-authorized-refresh');
        $r = $svc->testConnection($svc->find((int) $amz['id']), $this->root);
        $this->assertSame('Amazon.in', $r['details']['Marketplace']);
        $c = App::db()->first('SELECT * FROM ecommerce_api_connections WHERE integration_id = ?', [$amz['id']]);
        $this->assertTrue(str_starts_with((string) $c['access_token_hint'], '••••') && $c['access_expires_at'] > now('+55 minutes'));
        $this->assertSame('limit 0.016 rps', $c['rate_limit_state'], 'x-amzn-RateLimit-Limit recorded');
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_logs WHERE context LIKE '%Atz%' OR message LIKE '%Atzr|IwEB%'"));
    }

    // ---------------------------------------------------------------- HTTP client

    public function testHttpsOnlyRetriesRateLimitsAndErrorNormalization(): void
    {
        $i = $this->shopify();
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $this->assertThrows(IntegrationException::class, fn () => $ctx->http->send(new HttpRequest('GET', 'http://mehta-home-fixture.myshopify.com/admin'), 'Plain HTTP'), 'HTTPS');
        // 503 twice, then success: retried with backoff inside the call
        $calls = 0;
        $responder = static function (HttpRequest $r, int $n) use (&$calls): array {
            $calls = $n;
            return $n < 3 ? ['status' => 503, 'body' => ['errors' => 'Service unavailable']] : ['status' => 200, 'body' => ['data' => ['shop' => ['name' => 'S', 'myshopifyDomain' => 'mehta-home-fixture.myshopify.com', 'currencyCode' => 'INR'], 'location' => ['id' => 'x', 'name' => 'Main', 'isActive' => true]]]];
        };
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', $responder);
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        $r = AdapterRegistry::get('shopify')->testConnection($ctx);
        $this->assertTrue($calls >= 3, 'two 503s, then success');
        $this->assertSame('mehta-home-fixture.myshopify.com', $r['account']);
        // 429 with a long Retry-After: rate_limit error, throttle stored, no further calls before it
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', ['status' => 429, 'headers' => ['retry-after' => '40'], 'body' => ['errors' => 'Throttled']]);
        $ctx = (new IntegrationRuntime(App::db()))->context($i);
        try {
            AdapterRegistry::get('shopify')->testConnection($ctx);
            $this->assertTrue(false, 'should be rate limited');
        } catch (IntegrationException $e) {
            $this->assertSame('rate_limit', $e->category);
            $this->assertTrue($e->retryable);
            $this->assertSame(40, $e->retryAfter);
        }
        $this->assertTrue(App::db()->scalar('SELECT throttled_until FROM ecommerce_api_connections WHERE integration_id = ?', [$i['id']]) > now('+30 seconds'));
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_api_rate_limit_logs WHERE integration_id = ? AND http_status = 429', [$i['id']]));
        $this->assertThrows(IntegrationException::class, fn () => AdapterRegistry::get('shopify')->testConnection((new IntegrationRuntime(App::db()))->context($i)), 'rate limit to reset');
        App::db()->execute('UPDATE ecommerce_api_connections SET throttled_until = NULL WHERE integration_id = ?', [$i['id']]);
        // normalization of platform errors
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', ['status' => 200, 'body' => ['errors' => [['message' => 'Access denied for productVariants field.', 'extensions' => ['code' => 'ACCESS_DENIED']]]]]);
        try {
            AdapterRegistry::get('shopify')->fetchListings((new IntegrationRuntime(App::db()))->context($i), null);
        } catch (IntegrationException $e) {
            $this->assertSame('authorization', $e->category);
            $this->assertFalse($e->retryable);
        }
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', ['status' => 200, 'body' => '<html>not json</html>']);
        $this->assertThrows(IntegrationException::class, fn () => AdapterRegistry::get('shopify')->testConnection((new IntegrationRuntime(App::db()))->context($i)), 'not valid JSON');
        $this->assertSame('validation', IntegrationException::fromStatus(422, 'x')->category);
        $this->assertSame('server', IntegrationException::fromStatus(502, 'x')->category);
        $this->assertTrue(IntegrationException::fromStatus(502, 'x')->retryable);
        $this->assertFalse(IntegrationException::fromStatus(400, 'x')->retryable);
        // the masker removes secrets and buyer contact data
        $m = Masker::data(['access_token' => 'shpat_x', 'customer' => ['email' => 'a@b.c'], 'email' => 'a@b.c', 'note' => 'Bearer abc.def', 'sku' => 'MUG-00001']);
        $this->assertSame('***', $m['access_token']);
        $this->assertSame('[redacted]', $m['email']);
        $this->assertSame('[redacted]', $m['customer']);
        $this->assertSame('Bearer ***', $m['note']);
        $this->assertSame('MUG-00001', $m['sku']);
        $this->assertSame('shop.example.com/wp-json/wc/v3/orders', Masker::endpoint('https://shop.example.com/wp-json/wc/v3/orders?consumer_key=ck_123&consumer_secret=cs_456'));
    }

    // ---------------------------------------------------------------- products & mapping

    public function testProductImportSkuSuggestionsApprovalAndDuplicatePrevention(): void
    {
        $i = $this->shopify();
        $job = $this->run($i, 'product_import');
        $this->assertSame('completed', $job['status'], (string) $job['summary']);
        $this->assertSame(5, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_marketplace_listings WHERE integration_id = ?', [$i['id']]));
        $maps = new ProductMappingService(App::db());
        $sugg = App::db()->select("SELECT m.*, l.sku AS lsku FROM ecommerce_product_mappings m JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id WHERE m.integration_id = ? ORDER BY l.sku", [$i['id']]);
        $this->assertSame(['LAMP-00001', 'MUG-00001'], array_column($sugg, 'lsku'), 'exact SKU matches only — "Store Gift Card" is not matched by name');
        $this->assertSame(['suggested', 'suggested'], array_column($sugg, 'status'));
        // importing again creates no duplicates
        $this->run($i, 'product_import');
        $this->assertSame(5, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_marketplace_listings WHERE integration_id = ?', [$i['id']]));
        $this->assertSame(2, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_product_mappings WHERE integration_id = ?', [$i['id']]));
        // ERP master data untouched by the import
        $this->assertSame('Stoneware Coffee Mug 350 ml', (new ProductService(App::db()))->find((int) $this->mug['id'])['name']);
        // approval
        $mugMap = $maps->find((int) array_values(array_filter($sugg, static fn ($m) => $m['lsku'] === 'MUG-00001'))[0]['id']);
        $maps->decide($mugMap, 'approved', '', $this->root);
        $this->assertSame('approved', $maps->find((int) $mugMap['id'])['status']);
        $this->assertThrows(DomainRuleException::class, fn () => $maps->decide($maps->find((int) $mugMap['id']), 'approved', '', $this->root), 'Only suggested');
        // duplicates: the mug cannot be mapped to a second listing; a listing cannot get a second open mapping
        $cush = (int) App::db()->scalar("SELECT id FROM ecommerce_marketplace_listings WHERE integration_id = ? AND sku = 'CUSH-00001-01'", [$i['id']]);
        $this->assertThrows(DomainRuleException::class, fn () => $maps->map($i, $cush, (int) $this->mug['id'], null, true, '', $this->root), 'already mapped');
        $lampListing = (int) App::db()->scalar("SELECT id FROM ecommerce_marketplace_listings WHERE integration_id = ? AND sku = 'LAMP-00001'", [$i['id']]);
        $this->assertThrows(DomainRuleException::class, fn () => $maps->map($i, $lampListing, (int) $this->lamp['id'], null, false, '', $this->root), 'already has');
        // manual mapping waits for approval; rejection needs a reason; history is kept
        $gift = (int) App::db()->scalar("SELECT id FROM ecommerce_marketplace_listings WHERE integration_id = ? AND sku = 'GIFT-CARD-500'", [$i['id']]);
        $giftProduct = (int) App::db()->scalar("SELECT id FROM products WHERE sku = 'GIFTCARD-ERP-1'");
        $mid = $maps->map($i, $gift, $giftProduct, null, false, 'Same item, different SKU', $this->root);
        $this->assertSame('pending_approval', $maps->find($mid)['status']);
        $this->assertThrows(ValidationException::class, fn () => $maps->decide($maps->find($mid), 'rejected', '', $this->root), 'why');
        $maps->decide($maps->find($mid), 'rejected', 'Gift cards are not stock items', $this->root);
        $this->assertSame(['created', 'rejected'], array_column(App::db()->select('SELECT action FROM ecommerce_product_mapping_history WHERE mapping_id = ? ORDER BY id', [$mid]), 'action'));
        $this->assertSame(['suggested', 'approved'], array_column(App::db()->select('SELECT action FROM ecommerce_product_mapping_history WHERE mapping_id = ? ORDER BY id', [$mugMap['id']]), 'action'));
        // the unmapped report
        $unmapped = array_column($maps->listings($this->root, ['integration' => $i['id'], 'state' => 'unmapped']), 'sku');
        sort($unmapped);
        $this->assertSame(['CUSH-00001-01', 'CUSH-00001-02', 'GIFT-CARD-500'], $unmapped);
        // a full import marks listings that disappeared
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', static function (HttpRequest $r): array {
            return ['status' => 200, 'body' => ['data' => ['productVariants' => ['nodes' => [], 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]]]];
        });
        $this->run($i, 'product_import', 'full');
        $this->assertSame(5, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_marketplace_listings WHERE integration_id = ? AND removed_at IS NOT NULL', [$i['id']]));
    }

    // ---------------------------------------------------------------- inventory

    public function testInventorySyncOffersAvailableToSellAndQueuesConflicts(): void
    {
        $i = $this->shopify();
        $this->run($i, 'product_import');
        $maps = new ProductMappingService(App::db());
        foreach (App::db()->select("SELECT id FROM ecommerce_product_mappings WHERE integration_id = ? AND status = 'suggested'", [$i['id']]) as $m) {
            $maps->decide($maps->find((int) $m['id']), 'approved', '', $this->root);
        }
        $movements = (int) App::db()->scalar('SELECT COUNT(*) FROM inventory_stock_movements');
        $balances = App::db()->select('SELECT id, quantity FROM inventory_stock_balances ORDER BY id');
        $job = $this->run($i, 'inventory_push');
        $this->assertSame('completed', $job['status'], (string) $job['summary']);
        $mug = App::db()->first("SELECT r.* FROM ecommerce_inventory_sync_records r JOIN ecommerce_product_mappings m ON m.id = r.mapping_id JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id WHERE l.sku = 'MUG-00001'");
        // 20 sellable in the mapped warehouse − 5 reserved = 15 free; − 2 safety = 13 offered. Jaipur's 50 are not counted.
        $this->assertSame(['15', '5', '2', '13', '18', '13', 'pushed'], [Qty::format(Qty::fromDb($mug['erp_available'])), Qty::format(Qty::fromDb($mug['reserved_qty'])),
            Qty::format(Qty::fromDb($mug['safety_stock'])), Qty::format(Qty::fromDb($mug['computed_qty'])), Qty::format(Qty::fromDb($mug['marketplace_qty_before'])), Qty::format(Qty::fromDb($mug['pushed_qty'])), $mug['status']]);
        $lamp = App::db()->first("SELECT r.* FROM ecommerce_inventory_sync_records r JOIN ecommerce_product_mappings m ON m.id = r.mapping_id JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id WHERE l.sku = 'LAMP-00001'");
        $this->assertSame('1', Qty::format(Qty::fromDb($lamp['computed_qty'])), '3 − 2 safety');
        $this->assertSame(13, (int) FixtureState::get('shopify', 'levels')['gid://shopify/InventoryItem/43000000001']);
        // no stock was moved and no second ledger exists
        $this->assertSame($movements, (int) App::db()->scalar('SELECT COUNT(*) FROM inventory_stock_movements'));
        $this->assertSame($balances, App::db()->select('SELECT id, quantity FROM inventory_stock_balances ORDER BY id'));
        // nothing changed → unchanged, no API write
        $job = $this->run($i, 'inventory_push');
        $this->assertSame(2, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_inventory_sync_records WHERE job_id = ? AND status = 'unchanged'", [$job['id']]));
        // safety stock larger than stock and a limit: never negative, never above the limit
        (new IntegrationService(App::db()))->update((new IntegrationService(App::db()))->find((int) $i['id']), ['product_sync_enabled' => '1', 'inventory_sync_enabled' => '1', 'order_sync_enabled' => '1',
            'safety_stock' => '10', 'max_qty_limit' => '4', 'conflict_policy' => 'manual_review'], $this->root);
        $job = $this->run($i, 'inventory_push');
        $q = array_column(App::db()->select("SELECT l.sku, r.computed_qty FROM ecommerce_inventory_sync_records r JOIN ecommerce_product_mappings m ON m.id = r.mapping_id JOIN ecommerce_marketplace_listings l ON l.id = m.listing_id WHERE r.job_id = ? ORDER BY l.sku", [$job['id']]), 'computed_qty', 'sku');
        $this->assertSame(['LAMP-00001' => '0', 'MUG-00001' => '4'], array_map(static fn ($v) => Qty::format(Qty::fromDb($v)), $q));
        // someone changes the quantity on Shopify: manual review → conflict, nothing overwritten
        $levels = FixtureState::get('shopify', 'levels');
        $levels['gid://shopify/InventoryItem/43000000001'] = 9;
        FixtureState::set('shopify', 'levels', $levels);
        App::db()->execute('UPDATE ecommerce_integrations SET safety_stock = ?, max_qty_limit = NULL WHERE id = ?', ['0.0000', $i['id']]);
        $job = $this->run($i, 'inventory_push');
        $this->assertSame(9, (int) FixtureState::get('shopify', 'levels')['gid://shopify/InventoryItem/43000000001'], 'not overwritten');
        $conflict = App::db()->first("SELECT * FROM ecommerce_sync_conflicts WHERE integration_id = ? AND status = 'open'", [$i['id']]);
        $this->assertSame('inventory_quantity', $conflict['field']);
        $this->assertSame('9', $conflict['marketplace_value']);
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_inventory_sync_records WHERE job_id = ? AND status = 'conflict'", [$job['id']]));
        // while open, later runs skip the listing
        $job = $this->run($i, 'inventory_push');
        $this->assertSame(9, (int) FixtureState::get('shopify', 'levels')['gid://shopify/InventoryItem/43000000001']);
        // resolving with the ERP value pushes it (logged), and the queue is empty again
        $conflicts = new ConflictService(App::db());
        $this->assertThrows(ValidationException::class, fn () => $conflicts->resolve($conflict, 'erp', '', $this->root), 'note');
        $jobId = $conflicts->resolve($conflict, 'erp', 'Counted the shelf: ERP is right', $this->root);
        (new SyncRunner(App::db()))->work(5, 30);
        $this->assertSame('completed', (new SyncJobService(App::db()))->find((int) $jobId)['status']);
        $this->assertSame(15, (int) FixtureState::get('shopify', 'levels')['gid://shopify/InventoryItem/43000000001'], 'free stock, no safety stock now');
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_conflicts WHERE status = 'open'"));
        // a stale compare-and-set (changed between read and write) is a conflict, not an overwrite
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', static function (HttpRequest $r) {
            $q = (string) (json_decode((string) $r->body, true)['query'] ?? '');
            if (str_contains($q, 'inventorySetQuantities')) {
                return ['status' => 200, 'body' => ['data' => ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => null, 'userErrors' => [['code' => 'CHANGE_FROM_QUANTITY_STALE', 'field' => [], 'message' => 'stale']]]]]];
            }
            return ['status' => 200, 'body' => ['data' => ['inventoryItem' => ['tracked' => true, 'inventoryLevel' => ['quantities' => [['name' => 'available', 'quantity' => 15]]]]]]];
        });
        (new ReservationService(App::db()))->reserve(['reference_type' => 'internal', 'reference_no' => 'EXPO-2', 'warehouse_id' => $this->whA, 'lines' => [['product_id' => $this->mug['id'], 'quantity' => '3']]], $this->root);
        $this->run($i, 'inventory_push');
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_conflicts c JOIN ecommerce_marketplace_listings l ON l.id = c.listing_id WHERE c.status = 'open' AND l.sku = 'MUG-00001'"));
    }

    // ---------------------------------------------------------------- orders

    public function testOrderImportIsIdempotentValidatedAndProtectsBuyerData(): void
    {
        $svc = new IntegrationService(App::db());
        $woo = $svc->find($svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'woocommerce', 'environment' => 'fixture', 'config' => ['site_url' => 'https://shop.mehtahome.example']], $this->root));
        $this->credential('api_key', 'ck_' . str_repeat('a1', 20));
        $this->credential('api_secret', 'cs_' . str_repeat('b2', 20));
        $svc->testConnection($woo, $this->root);
        $svc->activate($svc->find((int) $woo['id']), $this->root);
        $svc->update($svc->find((int) $woo['id']), ['product_sync_enabled' => '1', 'order_sync_enabled' => '1', 'conflict_policy' => 'manual_review'], $this->root);
        $woo = $svc->find((int) $woo['id']);
        $this->run($woo, 'product_import');
        $job = $this->run($woo, 'order_import', 'full');
        $this->assertSame('completed', $job['status'], (string) $job['summary']);
        $orders = App::db()->select('SELECT * FROM ecommerce_order_imports WHERE integration_id = ? ORDER BY external_order_id', [$woo['id']]);
        $this->assertSame(['7001', '7002'], array_column($orders, 'external_order_id'));
        $this->assertSame(['needs_review', 'needs_review'], array_column($orders, 'import_status'), 'SKUs have no approved mapping yet');
        $this->assertContains('no approved product mapping', (string) $orders[0]['validation_errors']);
        $this->assertSame([174800, 10000, 5000], [Money::fromDb($orders[0]['grand_total']), Money::fromDb($orders[0]['discount_total']), Money::fromDb($orders[0]['shipping_total'])]);
        $this->assertSame(['Nashik', 'MH', '422001', 'IN'], [$orders[0]['ship_city'], $orders[0]['ship_state'], $orders[0]['ship_postal_code'], $orders[0]['ship_country']]);
        // buyer data and the raw payload are encrypted; e-mail and phone are never logged
        $this->assertNotContains('Asha', (string) $orders[0]['customer_ciphertext']);
        $this->assertNotContains('asha@example.com', (string) $orders[0]['raw_ciphertext']);
        $ois = new OrderImportService(App::db());
        $this->assertSame(['name' => 'Asha Kulkarni'], $ois->customer($orders[0]));
        $this->assertSame('[redacted]', $ois->maskedRaw($orders[0])['billing']);
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_logs WHERE message LIKE '%asha@%' OR context LIKE '%asha@%' OR context LIKE '%9800000000%' OR message LIKE '%Kulkarni%'"));
        // importing again never duplicates
        $job = $this->run($woo, 'order_import', 'full');
        $this->assertSame(2, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_order_imports WHERE integration_id = ?', [$woo['id']]));
        $this->assertContains('2 unchanged', (string) $job['summary']);
        $this->assertThrows(\PDOException::class, fn () => App::db()->insert('ecommerce_order_imports', array_diff_key($orders[0], ['id' => 1]) + ['uuid' => 'x']), 'UNIQUE');
        // once the SKU is mapped and approved, the order passes validation and waits for Phase 9 (nothing is ingested)
        $maps = new ProductMappingService(App::db());
        $runnerListing = (int) App::db()->scalar("SELECT id FROM ecommerce_marketplace_listings WHERE integration_id = ? AND sku = 'HF-00002'", [$woo['id']]);
        $runner = $this->product('Jute Table Runner', 'RUNNER-ERP-1');
        $maps->map($woo, $runnerListing, (int) $runner['id'], null, true, 'Same runner', $this->root);
        $this->assertTrue($ois->revalidate($ois->find((int) $orders[0]['id'])));
        $o = $ois->find((int) $orders[0]['id']);
        $this->assertSame('pending_ingestion', $o['import_status']);
        $this->assertSame((int) $runner['id'], (int) App::db()->scalar('SELECT product_id FROM ecommerce_order_import_items WHERE order_import_id = ?', [$o['id']]));
        $registered = \App\Services\Integrations\OrderIngestion::service();
        $this->assertTrue($registered !== null, 'Phase 9A registers the sales order ingestion');
        \App\Services\Integrations\OrderIngestion::register(null);
        $this->assertSame(0, $ois->ingestPending(), 'without an order module nothing is invented');
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_order_imports WHERE import_status = 'ingested'"));
        // the ingestion contract: a registered service receives pending imports once
        $seen = [];
        \App\Services\Integrations\OrderIngestion::register(new class ($seen) implements \App\Services\Integrations\OrderIngestionInterface {
            public function __construct(private array &$seen)
            {
            }

            public function ingest(array $import, array $items): string
            {
                $this->seen[] = $import['idempotency_key'];
                return 'SO-TEST-' . $import['external_order_id'];
            }
        });
        try {
            $this->assertSame(1, $ois->ingestPending());
            $this->assertSame(0, $ois->ingestPending());
            $this->assertSame(['woocommerce:' . $this->account['id'] . ':7001'], $seen);
        } finally {
            \App\Services\Integrations\OrderIngestion::register($registered);
        }
    }

    public function testAmazonListingsAndOrdersUseTheirOwnRules(): void
    {
        $svc = new IntegrationService(App::db());
        $this->credential('client_id', 'amzn1.application-oa2-client.fixture');
        $this->credential('client_secret', 'amzn1.oa2-cs.v1.fixture-secret');
        $this->credential('refresh_token', 'Atzr|IwEBfixture-self-authorized-refresh');
        $amz = $svc->find($svc->create(['seller_account_id' => $this->account['id'], 'adapter' => 'amazon_sp_api', 'environment' => 'fixture',
            'config' => ['region' => 'eu', 'marketplace_id' => 'A21TJRUUN4KGV', 'selling_partner_id' => 'A3FIXTURE01']], $this->root));
        $svc->testConnection($amz, $this->root);
        $svc->activate($svc->find((int) $amz['id']), $this->root);
        $svc->update($svc->find((int) $amz['id']), ['product_sync_enabled' => '1', 'inventory_sync_enabled' => '1', 'order_sync_enabled' => '1', 'conflict_policy' => 'erp'], $this->root);
        $amz = $svc->find((int) $amz['id']);
        $this->assertThrows(DomainRuleException::class, fn () => (new SyncJobService(App::db()))->enqueue($amz, 'webhook_process', 'incremental', 'manual', [], $this->root), 'not supported');
        $this->run($amz, 'product_import');
        $fba = App::db()->first("SELECT * FROM ecommerce_marketplace_listings WHERE integration_id = ? AND sku = 'FBA-CUSH-16'", [$amz['id']]);
        $this->assertSame('B0FIXTURE03', $fba['catalog_id']);
        $this->assertSame(0, (int) $fba['manages_stock'], 'FBA stock belongs to Amazon');
        $maps = new ProductMappingService(App::db());
        foreach (App::db()->select("SELECT id FROM ecommerce_product_mappings WHERE integration_id = ? AND status = 'suggested'", [$amz['id']]) as $m) {
            $maps->decide($maps->find((int) $m['id']), 'approved', '', $this->root);
        }
        $job = $this->run($amz, 'inventory_push');
        $this->assertSame('completed', $job['status'], (string) $job['summary']);
        $this->assertSame(15, (int) FixtureState::get('amazon_sp_api', 'qty:MUG-00001'), '20 − 5 reserved, no safety stock');
        $patch = App::db()->first("SELECT * FROM ecommerce_sync_logs WHERE integration_id = ? AND http_method = 'PATCH'", [$amz['id']]);
        $this->assertSame('sellingpartnerapi-eu.amazon.com/listings/2021-08-01/items/A3FIXTURE01/MUG-00001', $patch['endpoint'], 'EU endpoint, no query string logged');
        // ERP-wins policy overwrites a marketplace change, but says so in the log
        FixtureState::set('amazon_sp_api', 'qty:MUG-00001', 40);
        $this->run($amz, 'inventory_push');
        $this->assertSame(15, (int) FixtureState::get('amazon_sp_api', 'qty:MUG-00001'));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_logs WHERE integration_id = ? AND message LIKE '%Overwriting marketplace quantity 40%'", [$amz['id']]));
        $job = $this->run($amz, 'order_import', 'incremental');
        $this->assertSame('completed', $job['status'], (string) $job['summary']);
        $o = App::db()->first("SELECT * FROM ecommerce_order_imports WHERE external_order_id = '408-1234567-1234567'");
        $this->assertSame([105800, 'unshipped', 'merchant', 'ingested'], [Money::fromDb($o['grand_total']), $o['order_status'], $o['fulfillment_channel'], $o['import_status']], 'Phase 9A turned it into a sales order');
        $so = App::db()->first("SELECT * FROM sales_orders WHERE external_order_id = '408-1234567-1234567'");
        $this->assertSame([$so['order_number'], 'marketplace', 'draft'], [$o['ingestion_ref'], $so['order_source'], $so['status']]);
        $p = App::db()->first("SELECT * FROM ecommerce_order_imports WHERE external_order_id = '408-7654321-7654321'");
        $this->assertSame('needs_review', $p['import_status'], 'a pending order without a price is not guessed');
        $this->assertContains('no price yet', (string) $p['validation_errors']);
        $this->assertSame('2026-11-30 11:00:00', (new IntegrationService(App::db()))->find((int) $amz['id'])['order_cursor'], 'incremental cursor advanced after a clean run');
    }

    // ---------------------------------------------------------------- webhooks

    public function testWebhookSignatureReplayDuplicatesAndProcessing(): void
    {
        $i = $this->shopify();
        $hooks = new WebhookService(App::db());
        $body = (string) json_encode(['id' => 5600000002, 'admin_graphql_api_id' => 'gid://shopify/Order/5600000002', 'email' => 'buyer@example.com']);
        $headers = static fn (string $sig, string $id = 'b54557e4-bdd9-4b37-8a5f-bf7d70bcd043', ?string $at = null): array => [
            'x-shopify-hmac-sha256' => $sig, 'x-shopify-topic' => 'orders/create', 'x-shopify-shop-domain' => 'mehta-home-fixture.myshopify.com', 'x-shopify-webhook-id' => $id,
            'x-shopify-triggered-at' => $at ?? gmdate('Y-m-d\TH:i:s.000\Z'), 'x-shopify-api-version' => '2026-10', 'content-type' => 'application/json'];
        $sig = base64_encode(hash_hmac('sha256', $body, self::CLIENT_SECRET, true));
        $this->assertSame([404, 'Not found'], $hooks->receive('shopify', str_repeat('0', 40), $headers($sig), $body, '1.2.3.4'));
        $this->assertSame(401, $hooks->receive('shopify', $i['webhook_token'], $headers(base64_encode(str_repeat('x', 32))), $body, '1.2.3.4')[0]);
        $this->assertSame(401, $hooks->receive('shopify', $i['webhook_token'], $headers($sig), $body . ' ', '1.2.3.4')[0], 'the body is signed byte for byte');
        $this->assertSame(400, $hooks->receive('shopify', $i['webhook_token'], $headers($sig, 'old-1', gmdate('Y-m-d\TH:i:s\Z', time() - 3 * 86400)), $body, '1.2.3.4')[0], 'stale deliveries are refused');
        $this->assertSame(200, $hooks->receive('shopify', $i['webhook_token'], $headers($sig), $body, '1.2.3.4')[0]);
        $this->assertSame(200, $hooks->receive('shopify', $i['webhook_token'], $headers($sig), $body, '1.2.3.4')[0], 'a replay is acknowledged …');
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_webhook_events WHERE integration_id = ?', [$i['id']]), '… but stored once');
        $outcomes = array_column(App::db()->select('SELECT outcome FROM ecommerce_webhook_logs ORDER BY id'), 'outcome');
        $this->assertSame(['unknown_endpoint', 'invalid_signature', 'invalid_signature', 'stale', 'accepted', 'duplicate'], $outcomes);
        $ev = App::db()->first('SELECT * FROM ecommerce_webhook_events');
        $this->assertNotContains('buyer@example.com', (string) $ev['payload_ciphertext']);
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_webhook_logs WHERE headers LIKE '%hmac%'"), 'signatures are not logged');
        // processing reads the order from the API (the webhook body is not trusted) and imports it once
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_sync_jobs WHERE job_type = 'webhook_process' AND status = 'pending'"));
        (new SyncRunner(App::db()))->work(5, 30);
        $this->assertSame('processed', App::db()->scalar('SELECT status FROM ecommerce_webhook_events'));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_order_imports WHERE external_order_id = 'gid://shopify/Order/5600000002'"));
        $this->assertSame(379700, Money::fromDb(App::db()->scalar("SELECT grand_total FROM ecommerce_order_imports WHERE external_order_id = 'gid://shopify/Order/5600000002'")));
        // a paused integration asks the platform to retry later (503) instead of losing the event
        (new IntegrationService(App::db()))->pause((new IntegrationService(App::db()))->find((int) $i['id']), 'Maintenance', $this->root);
        $this->assertSame(503, $hooks->receive('shopify', $i['webhook_token'], $headers($sig, 'new-2'), $body, '1.2.3.4')[0]);
        // Amazon has no webhook endpoint
        $this->assertSame(404, $hooks->receive('amazon_sp_api', $i['webhook_token'], [], '{}', null)[0]);
    }

    // ---------------------------------------------------------------- jobs

    public function testJobLocksCancelRetryBackoffAndRecovery(): void
    {
        $i = $this->shopify();
        $jobs = new SyncJobService(App::db());
        $id = $jobs->enqueue($i, 'product_import', 'full', 'manual', [], $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $jobs->enqueue($i, 'product_import', 'incremental', 'manual', [], $this->root), 'already queued');
        $first = $jobs->enqueue($i, 'order_import', 'full', 'manual', [], $this->root, 'same-key');
        $this->assertSame($first, $jobs->enqueue($i, 'order_import', 'full', 'manual', [], $this->root, 'same-key'), 'the same idempotency key returns the same job');
        $jobs->cancel($jobs->find($id), 'Not now', $this->root);
        $this->assertSame('cancelled', $jobs->find($id)['status']);
        $this->assertNull($jobs->find($id)['active_lock']);
        $this->assertThrows(DomainRuleException::class, fn () => $jobs->cancel($jobs->find($id), 'again', $this->root));
        (new SyncRunner(App::db()))->work(5, 30); // runs the queued order import
        // a temporary failure is rescheduled with backoff; a permanent one is not retried
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', ['status' => 503, 'body' => ['errors' => 'down']]);
        $id = $jobs->enqueue($i, 'product_import', 'full', 'manual', [], $this->root);
        (new SyncRunner(App::db()))->work(1, 30);
        $j = $jobs->find($id);
        $this->assertSame('retry_scheduled', $j['status']);
        $this->assertSame('server', $j['error_category']);
        $this->assertTrue($j['run_after'] > now('+50 seconds'), 'backoff before the next attempt');
        $this->assertSame((string) $i['id'] . ':product_import', $j['active_lock'], 'still blocks duplicates while waiting');
        $this->assertSame('retry_scheduled', App::db()->scalar('SELECT status FROM ecommerce_integration_errors WHERE job_id = ? ORDER BY id DESC LIMIT 1', [$id]));
        App::db()->execute('UPDATE ecommerce_sync_jobs SET run_after = ?, attempts = max_attempts - 1 WHERE id = ?', [now('-1 second'), $id]);
        (new SyncRunner(App::db()))->work(1, 30);
        $this->assertSame('failed', $jobs->find($id)['status'], 'gives up after the last attempt');
        $this->assertNull($jobs->find($id)['active_lock']);
        IntegrationRuntime::$transportFactory = static fn (array $x) => FixtureTransport::forAdapter('shopify')->on('POST', '#graphql\.json$#', ['status' => 200, 'body' => ['errors' => [['message' => 'Field does not exist', 'extensions' => ['code' => 'undefinedField']]]]]);
        $id2 = $jobs->enqueue($i, 'product_import', 'full', 'manual', [], $this->root);
        (new SyncRunner(App::db()))->work(1, 30);
        $this->assertSame('failed', $jobs->find($id2)['status'], 'validation errors fail at once');
        $this->assertSame(1, (int) $jobs->find($id2)['attempts']);
        $this->assertSame('permanent', App::db()->scalar('SELECT status FROM ecommerce_integration_errors WHERE job_id = ? ORDER BY id DESC LIMIT 1', [$id2]));
        // manual retry after fixing the cause
        IntegrationRuntime::$transportFactory = null;
        $retry = $jobs->retry($jobs->find($id2), $this->root);
        (new SyncRunner(App::db()))->work(1, 30);
        $this->assertSame('completed', $jobs->find($retry)['status']);
        $this->assertSame($id2, (int) $jobs->find($retry)['retry_of_id']);
        // a worker that died is recovered
        $id3 = $jobs->enqueue($i, 'product_import', 'full', 'manual', [], $this->root);
        App::db()->execute("UPDATE ecommerce_sync_jobs SET status = 'processing', heartbeat_at = ?, attempts = 1 WHERE id = ?", [now('-20 minutes'), $id3]);
        (new SyncRunner(App::db()))->work(0, 1);
        $this->assertSame('retry_scheduled', $jobs->find($id3)['status']);
        // record-level retry of a temporary failure, through the error queue
        $errors = new IntegrationErrorService(App::db());
        $eid = $errors->record($i, new IntegrationException('timeout', 'timeout', true), null, null, 'order:gid://shopify/Order/5600000001');
        $this->assertSame(1, $errors->scheduleDue());
        $sel = App::db()->first("SELECT * FROM ecommerce_sync_jobs WHERE trigger_source = 'retry' AND job_type = 'order_import' ORDER BY id DESC LIMIT 1");
        $this->assertSame(['order_ids' => ['gid://shopify/Order/5600000001']], json_decode((string) $sel['parameters'], true));
        $this->assertTrue(IntegrationErrorService::backoff(1) >= 60 && IntegrationErrorService::backoff(3) >= 240 && IntegrationErrorService::backoff(20) <= 4320, 'exponential, capped');
        $this->assertThrows(ValidationException::class, fn () => $errors->resolve($errors->find($eid), 'resolved', '', $this->root), 'note');
        // scheduling: due intervals queue one job, never two
        App::db()->execute("DELETE FROM ecommerce_sync_jobs WHERE status IN ('pending', 'retry_scheduled')");
        App::db()->execute("UPDATE ecommerce_sync_jobs SET active_lock = NULL");
        App::db()->update('ecommerce_integrations', ['order_interval_minutes' => 15, 'last_order_sync_at' => now('-20 minutes'), 'product_interval_minutes' => 60, 'last_product_sync_at' => now('-5 minutes')], ['id' => $i['id']]);
        $this->assertSame(1, (new SyncScheduler(App::db()))->run()['queued']);
        $this->assertSame(0, (new SyncScheduler(App::db()))->run()['queued']);
    }

    // ---------------------------------------------------------------- scope & permissions

    public function testScopePermissionsAndSecrecy(): void
    {
        $i = $this->shopify();
        $svc = new IntegrationService(App::db());
        $manager = $this->makeUser('manager@example.com', ['manager'], name: 'Manager');
        $viewer = $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
        SellerAccountScope::flush();
        $this->assertTrue(App::gate()->allows($manager, 'marketplace_integrations.view_integrations'));
        $this->assertTrue(App::gate()->allows($manager, 'marketplace_integrations.manage_product_mappings'));
        foreach (['configure_api', 'authorize_accounts', 'reauthorize_accounts', 'approve_product_mappings', 'manage_webhooks', 'export_logs', 'manage_error_queue'] as $p) {
            $this->assertFalse(App::gate()->allows($manager, 'marketplace_integrations.' . $p), $p . ' is not a manager default');
        }
        $this->assertSame((int) $i['id'], (int) $svc->findFor((int) $i['id'], $manager)['id']);
        $this->assertThrows(HttpException::class, fn () => $svc->findFor((int) $i['id'], $viewer), 'not found');
        $this->assertSame([], $svc->list($viewer));
        $this->assertSame([], (new ProductMappingService(App::db()))->listings($viewer));
        $this->assertSame([], (new OrderImportService(App::db()))->list($viewer));
        // nothing secret is ever selected for display
        $row = $svc->find((int) $i['id']);
        foreach (array_keys($row) as $col) {
            $this->assertFalse(str_contains($col, 'ciphertext'), $col . ' must not be loaded for pages');
        }
        foreach (App::db()->select('SELECT message, context FROM ecommerce_sync_logs') as $l) {
            $this->assertNotContains(self::CLIENT_SECRET, (string) $l['message'] . (string) $l['context']);
            $this->assertFalse((bool) preg_match('/shpat_fixture[0-9a-f]{4}/', (string) $l['message'] . (string) $l['context']), 'no access token in logs');
        }
    }
}
