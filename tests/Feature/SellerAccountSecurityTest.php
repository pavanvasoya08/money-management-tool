<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\App;
use App\Services\Admin\PermissionService;
use App\Services\Ecommerce\PlatformService;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerAssignmentService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Ecommerce\SellerDocumentService;

/** Phase 8B through real HTTP requests: pages, permissions, record scope, assignments, credential secrecy, documents, export and CSRF. */
final class SellerAccountSecurityTest extends HttpTestCase
{
    private const SECRET = 'Atzr|IwEBIOPa9-live-refresh-token-9f8e7d6c5b4a';

    private array $root;
    private int $a1;
    private int $a2;
    private int $cred;
    private int $doc;
    private int $platform;

    public function setUp(): void
    {
        parent::setUp();
        $db = App::db();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $platforms = new PlatformService($db);
        $this->platform = $platforms->create(['name' => 'Amazon India', 'platform_code' => 'AMAZON', 'category_id' => (int) $db->scalar("SELECT id FROM ecommerce_platform_categories WHERE code = 'marketplace'")], $this->root);
        $svc = new SellerAccountService($db);
        $this->a1 = $svc->create(['name' => 'Amazon Seller Account 1', 'platform_id' => $this->platform, 'external_seller_id' => 'A2XYZ', 'internal_description' => 'Confidential commission plan'], $this->root);
        $this->a2 = $svc->create(['name' => 'Amazon Seller Account 2', 'platform_id' => $this->platform], $this->root);
        $this->cred = (new SellerCredentialService($db))->add($svc->find($this->a1), ['credential_type' => 'refresh_token', 'label' => 'SP-API', 'secret_value' => self::SECRET], $this->root);
        $pdf = sys_get_temp_dir() . '/p8bh-' . bin2hex(random_bytes(4)) . '.pdf';
        file_put_contents($pdf, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $this->doc = (new SellerDocumentService($db))->upload($svc->find($this->a1), ['name' => 'agreement.pdf', 'tmp_name' => $pdf, 'error' => 0, 'size' => filesize($pdf)],
            ['document_type' => 'seller_agreement', 'title' => 'Seller agreement'], $this->root, false);
        $this->makeUser('acct@example.com', ['accountant'], name: 'Accountant');
        $this->makeUser('manager@example.com', ['manager'], name: 'Manager');
        $this->makeUser('viewer@example.com', ['viewer'], name: 'Viewer');
        $ops = $this->makeUser('ops@example.com', ['manager'], name: 'Seller Ops');
        $m = 'ecommerce_seller_accounts.';
        $pid = static fn (string $s): int => (int) $db->scalar('SELECT id FROM permissions WHERE slug = ?', [$s]);
        (new PermissionService($db))->setUserOverrides((int) $ops['id'], [$pid($m . 'view_all') => 'deny', $pid($m . 'view_assigned') => 'allow', $pid($m . 'manage_credentials') => 'allow',
            $pid($m . 'rotate_credentials') => 'allow', $pid($m . 'view_masked_credentials') => 'allow'], $this->root, null, 'Account 1 operator');
        (new SellerAssignmentService($db))->save($svc->find($this->a1), ['user_id' => $ops['id'], 'can_edit' => '1', 'can_manage_credentials' => '1'], $this->root);
    }

    /** @return list<string> */
    private function pages(): array
    {
        $p = ['/ecommerce/seller-accounts/dashboard', '/ecommerce/seller-accounts/dashboard?platform=' . $this->platform . '&connection=not_configured', '/ecommerce/seller-accounts',
            '/ecommerce/seller-accounts?attention=1&status=under_setup&q=amazon', '/ecommerce/seller-accounts/create', '/ecommerce/seller-accounts/create?platform=' . $this->platform,
            '/ecommerce/seller-accounts/' . $this->a1 . '/edit', '/ecommerce/seller-accounts/history', '/ecommerce/seller-accounts/history?account=' . $this->a1 . '&event=created',
            '/ecommerce/seller-accounts/settings', '/ecommerce/seller-accounts/' . $this->a1 . '/credentials/' . $this->cred . '/rotate',
            '/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials&archived=1', '/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials&edit=' . $this->cred,
            '/ecommerce/seller-accounts/' . $this->a1 . '?tab=users&user=' . (int) App::db()->scalar("SELECT id FROM users WHERE email = 'ops@example.com'"),
            '/ecommerce/platforms/' . $this->platform . '?tab=accounts', '/ecommerce'];
        foreach (array_keys(\App\Controllers\Ecommerce\SellerAccountController::TABS) as $tab) {
            $p[] = '/ecommerce/seller-accounts/' . $this->a1 . '?tab=' . $tab;
            $p[] = '/ecommerce/seller-accounts/' . $this->a2 . '?tab=' . $tab;
        }
        return $p;
    }

    public function testEveryPageRendersAndSecretsNeverLeaveTheVault(): void
    {
        $b = $this->browser();
        $this->signIn($b, 'root@example.com');
        foreach ($this->pages() as $url) {
            $r = $b->get($url);
            $this->assertSame(200, $r['status'], $url . ' → ' . mb_substr(strip_tags($r['body']), 0, 300));
            foreach (['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Uncaught', 'Stack trace', ' style="', self::SECRET, 'cv1:'] as $bad) {
                $this->assertNotContains($bad, $r['body'], "{$url} contains {$bad}");
            }
        }
        $this->assertContains('••••5b4a', $b->get('/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials')['body'], 'masked hint shown');
        $csv = $b->get('/ecommerce/seller-accounts/export?format=csv');
        $this->assertSame(200, $csv['status']);
        $this->assertContains('Amazon Seller Account 2', $csv['body']);
        $this->assertNotContains(self::SECRET, $csv['body']);
        $this->assertSame(200, $b->get('/ecommerce/seller-accounts/export?format=xlsx')['status']);
        // Add an account and a credential through the forms.
        $b->get('/ecommerce/seller-accounts/create');
        $r = $b->post('/ecommerce/seller-accounts', ['name' => 'Amazon Seller Account 3', 'platform_id' => (string) $this->platform]);
        $this->assertTrue(in_array($r['status'], [302, 303], true));
        $id = (int) App::db()->scalar("SELECT id FROM ecommerce_seller_accounts WHERE name = 'Amazon Seller Account 3'");
        $b->get('/ecommerce/seller-accounts/' . $id . '?tab=credentials');
        $r = $b->post('/ecommerce/seller-accounts/' . $id . '/credentials', ['credential_type' => 'api_key', 'label' => 'Main', 'secret_value' => 'form-posted-secret-value-77Q1']);
        $this->assertTrue(in_array($r['status'], [302, 303], true));
        $page = $b->get('/ecommerce/seller-accounts/' . $id . '?tab=credentials')['body'];
        $this->assertContains('••••77Q1', $page);
        $this->assertNotContains('form-posted-secret-value', $page);
        // A failed save never echoes the secret back into the form.
        $b->post('/ecommerce/seller-accounts/' . $id . '/credentials', ['credential_type' => 'api_key', 'label' => 'Seller Central password', 'secret_value' => 'must-not-come-back-XYZ987']);
        $again = $b->get('/ecommerce/seller-accounts/' . $id . '?tab=credentials')['body'];
        $this->assertContains('never stored', $again);
        $this->assertNotContains('must-not-come-back', $again);
        // Rotation through the form.
        $cid = (int) App::db()->scalar("SELECT id FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$id]);
        $b->get('/ecommerce/seller-accounts/' . $id . '/credentials/' . $cid . '/rotate');
        $b->post('/ecommerce/seller-accounts/' . $id . '/credentials/' . $cid . '/rotate', ['secret_value' => 'rotated-secret-value-000222', 'reason' => 'Scheduled']);
        $this->assertSame('rotated', App::db()->scalar('SELECT status FROM ecommerce_seller_account_credentials WHERE id = ?', [$cid]));
        // The platform cannot be archived while it has seller accounts.
        $b->get('/ecommerce/platforms/' . $this->platform);
        $b->post('/ecommerce/platforms/' . $this->platform . '/archive', ['reason' => 'Closing', 'confirm' => '1']);
        $this->assertNotSame('archived', App::db()->scalar('SELECT status FROM ecommerce_platforms WHERE id = ?', [$this->platform]));
    }

    public function testRolePermissionsAndCredentialRestrictions(): void
    {
        $v = $this->browser();
        $this->signIn($v, 'viewer@example.com');
        foreach (['/ecommerce/seller-accounts', '/ecommerce/seller-accounts/dashboard', '/ecommerce/seller-accounts/' . $this->a1, '/ecommerce/seller-accounts/export?format=csv',
            '/ecommerce/seller-accounts/history', '/ecommerce/seller-accounts/' . $this->a1 . '/documents/' . $this->doc] as $url) {
            $this->assertSame(403, $v->get($url)['status'], $url);
        }
        $a = $this->browser();
        $this->signIn($a, 'acct@example.com');
        $this->assertSame(200, $a->get('/ecommerce/seller-accounts')['status']);
        $show = $a->get('/ecommerce/seller-accounts/' . $this->a1)['body'];
        $this->assertNotContains('Confidential commission plan', $show, 'internal description hidden by default');
        $creds = $a->get('/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials')['body'];
        $this->assertContains('not allowed to see', $creds);
        $this->assertNotContains('SP-API', $creds, 'accountants do not even see masked credentials');
        $this->assertSame(200, $a->get('/ecommerce/seller-accounts/' . $this->a1 . '/documents/' . $this->doc)['status']);
        $a->get('/ecommerce/seller-accounts');
        foreach (['/credentials' => ['credential_type' => 'api_key', 'secret_value' => 'xxxx-yyyy-zzzz'], '/activate' => [], '/archive' => ['reason' => 'x', 'confirm' => '1'],
            '/users' => ['user_id' => 1], '/configuration' => ['display_name' => 'X'], '/mappings/gst' => ['gst_registration_id' => 1]] as $path => $data) {
            $this->assertSame(403, $a->post('/ecommerce/seller-accounts/' . $this->a1 . $path, $data)['status'], $path);
        }
        $this->assertSame(403, $a->post('/ecommerce/seller-accounts', ['name' => 'Hack', 'platform_id' => $this->platform])['status']);
        // Manager: maintains accounts, but credentials need an assignment with credential access even with the permission.
        $m = $this->browser();
        $this->signIn($m, 'manager@example.com');
        $this->assertSame(200, $m->get('/ecommerce/seller-accounts/' . $this->a2 . '/edit')['status']);
        $m->get('/ecommerce/seller-accounts');
        $this->assertSame(403, $m->post('/ecommerce/seller-accounts/' . $this->a2 . '/activate')['status']);
        $this->assertSame(403, $m->post('/ecommerce/seller-accounts/' . $this->a2 . '/credentials', ['credential_type' => 'api_key', 'secret_value' => 'xxxx-yyyy-zzzz'])['status']);
        $this->assertSame(403, $m->post('/ecommerce/seller-accounts/' . $this->a2 . '/users', ['user_id' => 1])['status']);
        $this->assertSame(419, $m->post('/ecommerce/seller-accounts/' . $this->a2 . '/configuration', ['display_name' => 'X'], false)['status'], 'CSRF');
        $this->assertSame(1, (int) App::db()->scalar('SELECT COUNT(*) FROM ecommerce_seller_account_credentials'));
    }

    public function testAssignedUserSeesOnlyAssignedAccountsWithinAccessLevels(): void
    {
        $o = $this->browser();
        $this->signIn($o, 'ops@example.com');
        $list = $o->get('/ecommerce/seller-accounts')['body'];
        $this->assertContains('Amazon Seller Account 1', $list);
        $this->assertNotContains('Amazon Seller Account 2', $list);
        $this->assertNotContains('Amazon Seller Account 2', $o->get('/ecommerce/seller-accounts/dashboard')['body']);
        $this->assertNotContains('Amazon Seller Account 2', $o->get('/ecommerce/seller-accounts/history')['body']);
        foreach (['', '?tab=credentials', '/edit', '/documents/' . $this->doc, '/credentials/' . $this->cred . '/rotate'] as $suffix) {
            $this->assertSame(404, $o->get('/ecommerce/seller-accounts/' . $this->a2 . $suffix)['status'], 'outside the scope: ' . $suffix);
        }
        $this->assertSame(404, $o->get('/ecommerce/seller-accounts/' . $this->a1 . '/credentials/999999/rotate')['status']);
        // Export needs export access on the assignment: the operator's export is empty (and needs the permission at all).
        $this->assertSame(200, $o->get('/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials')['status']);
        $o->get('/ecommerce/seller-accounts/' . $this->a1 . '?tab=credentials');
        $r = $o->post('/ecommerce/seller-accounts/' . $this->a1 . '/credentials', ['credential_type' => 'client_id', 'label' => 'LWA client', 'secret_value' => 'amzn1.application-oa2-client.abcdef']);
        $this->assertTrue(in_array($r['status'], [302, 303], true), 'credential access on the assignment');
        $this->assertSame(2, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$this->a1]));
        $this->assertSame(403, $o->post('/ecommerce/seller-accounts/' . $this->a1 . '/configuration', ['display_name' => 'X'])['status'], 'configuration not on the assignment');
        $this->assertSame(404, $o->post('/ecommerce/seller-accounts/' . $this->a2 . '/credentials', ['credential_type' => 'api_key', 'secret_value' => 'xxxx-yyyy-zzzz'])['status']);
        $this->assertSame(403, $o->post('/ecommerce/seller-accounts/' . $this->a1 . '/credentials/' . $this->cred . '/revoke', ['reason' => 'x'])['status'], 'no delete_credentials permission');
        $this->assertSame('active', App::db()->scalar('SELECT status FROM ecommerce_seller_account_credentials WHERE id = ?', [$this->cred]));
        // A document requested through another account is not served; files are never public.
        $this->assertSame(404, $o->get('/ecommerce/seller-accounts/' . $this->a2 . '/documents/' . $this->doc)['status']);
        $stored = (string) App::db()->scalar('SELECT stored_name FROM ecommerce_seller_account_documents WHERE id = ?', [$this->doc]);
        $this->assertNotSame(200, $o->get('/storage/uploads/seller-account-documents/' . $stored)['status']);
    }
}
