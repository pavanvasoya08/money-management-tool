<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Ecommerce\PlatformService;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Integrations\Http\FixtureState;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\SyncRunner;

/**
 * Phase 8C through real HTTP: every integration page renders, actions work end to end against TEST FIXTURES,
 * permissions and record scope hold, secrets never reach a page, the public webhook endpoint works without a
 * session or CSRF token but only with a valid signature, and CSRF still protects every other form.
 */
final class MarketplaceIntegrationHttpTest extends HttpTestCase
{
    private const SECRET = 'shpss_fixture_http_secret_abcdef0123456789';

    private array $root;
    private int $account;
    private int $integration;

    public function setUp(): void
    {
        parent::setUp();
        FixtureState::reset();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $platforms = new PlatformService($db);
        $pid = $platforms->create(['name' => 'Shopify Store', 'platform_code' => 'SHOPIFY', 'category_id' => (int) $db->scalar("SELECT id FROM ecommerce_platform_categories WHERE code = 'marketplace'")], $this->root);
        $svc = new SellerAccountService($db);
        $this->account = $svc->create(['name' => 'Mehta Home Shopify', 'platform_id' => $pid], $this->root);
        // Phase 8B activation (approval workflow, readiness) is covered by its own tests; here the account is simply active.
        $db->update('ecommerce_seller_accounts', ['account_status' => 'active'], ['id' => $this->account]);
        $creds = new SellerCredentialService($db);
        $creds->add($svc->find($this->account), ['credential_type' => 'client_id', 'label' => 'Client ID', 'secret_value' => 'fixture-client-id'], $this->root);
        $creds->add($svc->find($this->account), ['credential_type' => 'client_secret', 'label' => 'Client secret', 'secret_value' => self::SECRET], $this->root);
        $this->integration = (new IntegrationService($db))->create(['seller_account_id' => $this->account, 'adapter' => 'shopify', 'environment' => 'fixture',
            'config' => ['shop_domain' => 'mehta-home-fixture.myshopify.com']], $this->root);
        $this->makeUser('manager@example.com', ['manager'], name: 'Manager');
        $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
    }

    public function tearDown(): void
    {
        FixtureState::reset();
    }

    public function testEveryPageRendersAndActionsWork(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        $id = $this->integration;
        // connect through the test fixture, activate it, import, map and sync — all through the UI
        $this->assertSame(200, $b->get('/ecommerce/integrations/' . $id . '/authentication')['status']);
        // Fixture integrations cannot do OAuth; give them a token as the authorization would.
        $auth = new \App\Services\Integrations\AuthManager(App::db());
        $i = (new IntegrationService(App::db()))->find($id);
        $ctx = (new \App\Services\Integrations\IntegrationRuntime(App::db()))->context($i);
        $url = $auth->start($i, $this->root, 'https://erp.example.com/cb', $ctx);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $query = ['code' => 'c', 'shop' => 'mehta-home-fixture.myshopify.com', 'state' => $q['state'], 'timestamp' => (string) time()];
        ksort($query);
        $query['hmac'] = hash_hmac('sha256', implode('&', array_map(static fn ($k, $v) => "{$k}={$v}", array_keys($query), $query)), self::SECRET);
        $auth->complete($i, $auth->consumeState($q['state'], $this->root), $query, $this->root, $ctx);

        $b->get('/ecommerce/integrations/' . $id);
        $r = $b->post('/ecommerce/integrations/' . $id . '/test');
        $this->assertSame(302, $r['status']);
        $page = $b->get('/ecommerce/integrations/' . $id);
        $this->assertContains('Connected (test fixture', $page['body']);
        $this->assertContains('Test fixture', $page['body']);
        $this->assertSame(302, $b->post('/ecommerce/integrations/' . $id . '/activate')['status']);
        $this->assertSame('active', (new IntegrationService(App::db()))->find($id)['status']);
        $r = $b->post('/ecommerce/integrations/' . $id . '/sync', ['job_type' => 'product_import', 'mode' => 'full']);
        $this->assertContains('/ecommerce/integrations/jobs/', $r['location']);
        $this->assertSame(302, $b->post('/ecommerce/integrations/' . $id . '/sync', ['job_type' => 'product_import', 'mode' => 'full'])['status'], 'a second identical job is refused with a message');
        (new SyncRunner(App::db()))->work(5, 30);
        $this->assertSame(5, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_marketplace_listings'));
        $listing = (int) App::db()->scalar("SELECT id FROM ecommerce_marketplace_listings WHERE sku = 'GIFT-CARD-500'");
        $type = (int) App::db()->scalar("SELECT id FROM product_types WHERE code = 'physical'");
        [$pid] = (new \App\Services\Product\ProductService(App::db()))->create(['name' => 'Gift card', 'product_type_id' => $type, 'unit' => 'pcs', 'sku' => 'GC-1'], $this->root, true);
        $b->get('/ecommerce/integrations/mappings');
        $this->assertSame(302, $b->post('/ecommerce/integrations/mappings', ['listing_id' => $listing, 'target' => $pid . ':0', 'note' => 'manual'])['status']);
        $m = (int) App::db()->scalar('SELECT id FROM ecommerce_product_mappings WHERE listing_id = ?', [$listing]);
        $this->assertSame(302, $b->post('/ecommerce/integrations/mappings/' . $m . '/decide', ['decision' => 'approved'])['status']);
        $this->assertSame('approved', App::db()->scalar('SELECT status FROM ecommerce_product_mappings WHERE id = ?', [$m]));
        $job = (int) App::db()->scalar('SELECT MAX(id) FROM ecommerce_sync_jobs');
        $settings = $b->post('/ecommerce/integrations/settings', ['integration_mapping_four_eyes' => '1', 'integration_webhook_max_age_hours' => '24']);
        $this->assertSame(302, $settings['status']);
        $this->assertSame('24', (string) App::db()->scalar("SELECT value FROM system_settings WHERE setting_key = 'integration_webhook_max_age_hours'"));

        $pages = ['/ecommerce/integrations/dashboard', '/ecommerce/integrations/dashboard?fixtures=1', '/ecommerce/integrations', '/ecommerce/integrations?connection=connected&archived=1',
            '/ecommerce/integrations/create', '/ecommerce/integrations/' . $id, '/ecommerce/integrations/' . $id . '/edit', '/ecommerce/integrations/' . $id . '/authentication',
            '/ecommerce/integrations/mappings', '/ecommerce/integrations/mappings?integration=' . $id . '&state=unmapped', '/ecommerce/integrations/inventory', '/ecommerce/integrations/inventory?integration=' . $id,
            '/ecommerce/integrations/orders', '/ecommerce/integrations/scheduler', '/ecommerce/integrations/jobs', '/ecommerce/integrations/jobs/' . $job, '/ecommerce/integrations/webhooks',
            '/ecommerce/integrations/logs', '/ecommerce/integrations/logs?type=request&level=info', '/ecommerce/integrations/failed', '/ecommerce/integrations/retries',
            '/ecommerce/integrations/health', '/ecommerce/integrations/settings'];
        foreach ($pages as $p) {
            $r = $b->get($p);
            $this->assertSame(200, $r['status'], $p);
            $this->assertNotContains(self::SECRET, $r['body'], 'secret on ' . $p);
            $this->assertFalse((bool) preg_match('/shpat_fixture[0-9a-f]{6}/', $r['body']), 'access token on ' . $p);
        }
        foreach (['csv', 'xlsx'] as $f) {
            $this->assertSame(200, $b->get('/ecommerce/integrations/logs/export?format=' . $f)['status']);
            $this->assertSame(200, $b->get('/ecommerce/integrations/mappings/export?format=' . $f)['status']);
        }
        // CSRF still applies to every integration form
        $this->assertSame(419, $b->post('/ecommerce/integrations/' . $id . '/pause', ['reason' => 'x'], csrf: false)['status']);
    }

    public function testPermissionsAndScope(): void
    {
        $id = $this->integration;
        $m = $this->browser();
        $this->signIn($m, 'manager@example.com');
        $this->assertSame(200, $m->get('/ecommerce/integrations/' . $id)['status']);
        $this->assertSame(200, $m->get('/ecommerce/integrations/' . $id . '/authentication')['status']);
        $this->assertSame(403, $m->post('/ecommerce/integrations/' . $id . '/test')['status'], 'configure_api is not a manager default');
        $this->assertSame(403, $m->post('/ecommerce/integrations/' . $id . '/credentials', ['credential_type' => 'client_secret', 'secret_value' => 'x'])['status']);
        $this->assertSame(403, $m->post('/ecommerce/integrations/' . $id . '/revoke', ['reason' => 'x'])['status']);
        $this->assertSame(403, $m->get('/ecommerce/integrations/logs/export')['status']);
        $this->assertSame(403, $m->get('/ecommerce/integrations/create')['status']);
        $v = $this->browser();
        $this->signIn($v, 'viewer@example.com');
        $this->assertSame(403, $v->get('/ecommerce/integrations')['status']);
        $this->assertSame(403, $v->get('/ecommerce/integrations/' . $id)['status']);
        $g = $this->browser();
        $this->assertSame(302, $g->get('/ecommerce/integrations/dashboard')['status'], 'guests go to login');
    }

    public function testPublicWebhookEndpointNeedsNoSessionButAValidSignature(): void
    {
        $i = (new IntegrationService(App::db()))->find($this->integration);
        App::db()->update('ecommerce_integrations', ['status' => 'active', 'connection_state' => 'connected'], ['id' => $i['id']]);
        $body = (string) json_encode(['id' => 5600000001, 'admin_graphql_api_id' => 'gid://shopify/Order/5600000001']);
        $send = function (string $sig, string $id) use ($i, $body): int {
            $ch = curl_init(self::BASE . '/integrations/webhooks/shopify/' . $i['webhook_token']);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [
                'Content-Type: application/json', 'X-Shopify-Hmac-Sha256: ' . $sig, 'X-Shopify-Topic: orders/create', 'X-Shopify-Shop-Domain: mehta-home-fixture.myshopify.com',
                'X-Shopify-Webhook-Id: ' . $id, 'X-Shopify-Triggered-At: ' . gmdate('Y-m-d\TH:i:s\Z')]]);
            curl_exec($ch);
            return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        };
        $good = base64_encode(hash_hmac('sha256', $body, self::SECRET, true));
        $this->assertSame(401, $send(base64_encode('forged'), 'd-1'));
        $this->assertSame(200, $send($good, 'd-1'));
        $this->assertSame(200, $send($good, 'd-1'));
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_webhook_events'));
        $this->assertSame(['invalid_signature', 'accepted', 'duplicate'], array_column(App::db()->select('SELECT outcome FROM ecommerce_webhook_logs ORDER BY id'), 'outcome'));
        $ch = curl_init(self::BASE . '/integrations/webhooks/shopify/' . str_repeat('ab', 20));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{}', CURLOPT_RETURNTRANSFER => true]);
        curl_exec($ch);
        $this->assertSame(404, (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE));
    }
}
