<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Admin\PermissionService;
use App\Services\Admin\WorkflowService;
use App\Services\Ecommerce\PlatformService;
use App\Services\Ecommerce\SellerAccountAccess;
use App\Services\Ecommerce\SellerAccountScope;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerAssignmentService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Ecommerce\SellerDocumentService;
use App\Services\Gst\GstinValidator;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\DatedMappingService;
use App\Support\BusinessDate;
use App\Support\CredentialVault;
use Tests\TestCase;

/** Phase 8B: seller accounts, uniqueness, mappings, defaults, activation, connection status, credentials (encryption, masking, rotation, revocation), assignments, scope and history. */
final class SellerAccountTest extends TestCase
{
    private const SECRET = 'amzn.sp-api.REFRESH-TOKEN-7d1f0c9a5be24e66a1f3';

    private array $root;
    private SellerAccountService $svc;
    private SellerCredentialService $creds;
    private array $amazon;
    private array $flipkart;

    public function setUp(): void
    {
        $this->freshDatabase();
        $this->root = $this->makeUser('root@example.com', ['super-admin'], name: 'Root');
        $this->svc = new SellerAccountService(App::db());
        $this->creds = new SellerCredentialService(App::db());
        $platforms = new PlatformService(App::db());
        $cat = (int) App::db()->scalar("SELECT id FROM ecommerce_platform_categories WHERE code = 'marketplace'");
        $this->amazon = $platforms->find($platforms->create(['name' => 'Amazon India', 'platform_code' => 'AMAZON', 'category_id' => $cat], $this->root));
        $platforms->changeStatus($this->amazon, 'active', '', $this->root);
        $this->amazon = $platforms->find((int) $this->amazon['id']);
        $this->flipkart = $platforms->find($platforms->create(['name' => 'Flipkart', 'platform_code' => 'FLIPKART', 'category_id' => $cat], $this->root));
    }

    private function account(string $name, ?array $platform = null, array $extra = []): array
    {
        return $this->svc->find($this->svc->create(['name' => $name, 'platform_id' => ($platform ?? $this->amazon)['id']] + $extra, $this->root));
    }

    private function gst(string $first14, string $state): int
    {
        return (new \App\Services\Gst\GstRegistrationService(App::db()))->create(['gstin' => $first14 . GstinValidator::checksum($first14), 'legal_name' => 'Mehta Traders',
            'registration_type_id' => (int) App::db()->scalar("SELECT id FROM gst_registration_types WHERE code = 'regular'"), 'status' => 'active', 'addr_line1' => '1 Road',
            'addr_city' => 'City', 'addr_state_id' => (int) App::db()->scalar('SELECT id FROM gst_states WHERE code = ?', [$state]), 'addr_pin_code' => '380001'], $this->root)[0];
    }

    private function warehouse(string $name): int
    {
        return (new WarehouseService(App::db()))->create(['name' => $name, 'warehouse_type_id' => (int) App::db()->scalar("SELECT id FROM warehouse_types WHERE code = 'main'")], $this->root);
    }

    /** Link a GST registration and a warehouse and set both as defaults. @return array<string, mixed> */
    private function ready(array $a, int $gst, int $wh): array
    {
        (new DatedMappingService(App::db(), 'seller_gst'))->add($a, $gst, [], $this->root);
        (new DatedMappingService(App::db(), 'seller_warehouse'))->add($a, $wh, [], $this->root);
        $this->svc->configure($this->svc->find((int) $a['id']), ['default_gst_registration_id' => $gst, 'default_warehouse_id' => $wh], $this->root);
        return $this->svc->find((int) $a['id']);
    }

    private function stored(int $credentialId): array
    {
        return App::db()->first('SELECT * FROM ecommerce_seller_account_credentials WHERE id = ?', [$credentialId]);
    }

    public function testMultipleAccountsPerPlatformAndUniqueness(): void
    {
        $a1 = $this->account('Amazon Seller Account 1', extra: ['external_seller_id' => 'A1B2C3D4E5', 'store_name' => 'Mehta Home', 'region' => 'West']);
        $a2 = $this->account('Amazon Seller Account 2');
        $f1 = $this->account('Flipkart Seller Account 1', $this->flipkart, ['external_seller_id' => 'A1B2C3D4E5']);
        $this->assertSame('AMAZON-01', $a1['account_code'], 'numbered from the platform code');
        $this->assertSame('AMAZON-02', $a2['account_code']);
        $this->assertSame('FLIPKART-01', $f1['account_code'], 'the same seller ID is fine on another platform');
        $this->assertSame('under_setup', $a1['account_status']);
        $this->assertSame('not_configured', $a1['connection_status']);
        $this->assertSame(36, strlen($a1['uuid']));
        $this->assertSame(2, count($this->svc->list($this->root, ['platform' => $this->amazon['id']])));
        $this->assertThrows(ValidationException::class, fn () => $this->account('amazon seller account 1'), 'already has a seller account with this name');
        $this->assertThrows(ValidationException::class, fn () => $this->account('Amazon 3', extra: ['account_code' => 'amazon-01']), 'already used');
        $this->assertThrows(ValidationException::class, fn () => $this->account('Amazon 3', extra: ['external_seller_id' => 'a1b2c3d4e5']), 'seller ID');
        $shared = $this->account('Amazon 3', extra: ['external_seller_id' => 'A1B2C3D4E5', 'external_id_shared' => '1']);
        $this->assertSame(1, (int) $shared['external_id_shared'], 'a shared ID is allowed when ticked');
        $this->assertThrows(ValidationException::class, fn () => $this->account('Bad URL', extra: ['store_url' => 'javascript:alert(1)']), 'http');
        $this->assertThrows(ValidationException::class, fn () => $this->account('Future', extra: ['opening_date' => BusinessDate::addDays(BusinessDate::today(), 5)]), 'future');
        $this->assertThrows(ValidationException::class, fn () => $this->svc->create(['name' => 'Ghost', 'platform_id' => 99999], $this->root), 'platform');
        $this->assertSame('created', App::db()->scalar('SELECT event FROM ecommerce_seller_account_history WHERE seller_account_id = ? ORDER BY id LIMIT 1', [$a1['id']]));
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM activity_logs WHERE action = 'seller_accounts.created' AND subject_id = ?", [$a1['id']]));
        // The platform may only change while under setup; edits are recorded.
        $this->svc->update($a2, ['name' => 'Amazon Seller Account 2', 'platform_id' => $this->flipkart['id']], $this->root);
        $this->assertSame((int) $this->flipkart['id'], (int) $this->svc->find((int) $a2['id'])['platform_id']);
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_history WHERE seller_account_id = ? AND event = 'platform_changed'", [$a2['id']]));
    }

    public function testGstWarehouseBusinessAndPartnerMappingsWithDefaults(): void
    {
        $db = App::db();
        $a = $this->account('Amazon Seller Account 1');
        $g1 = $this->gst('24AAKFM4821R1Z', '24');
        $g2 = $this->gst('27AAKFM4821R1Z', '27');
        $w1 = $this->warehouse('Ahmedabad Central');
        $w2 = $this->warehouse('Amazon FBA BOM5');
        $gst = new DatedMappingService($db, 'seller_gst');
        $gst->add($a, $g1, [], $this->root);
        $gst->add($a, $g2, ['effective_from' => '2025-09-15'], $this->root);
        $this->assertSame(2, count($gst->activeTargetIds((int) $a['id'])), 'an account may use several GST registrations');
        $b = $this->account('Amazon Seller Account 2');
        $gst->add($b, $g1, [], $this->root);
        $this->assertSame(2, count($this->svc->list($this->root, ['gst' => $g1])), 'one registration may serve several accounts');
        $wh = new DatedMappingService($db, 'seller_warehouse');
        $wh->add($a, $w1, [], $this->root);
        $wh->add($a, $w2, [], $this->root);
        // Defaults must come from the account's own active mappings.
        $this->assertThrows(ValidationException::class, fn () => $this->svc->configure($this->svc->find((int) $a['id']), ['default_warehouse_id' => $this->warehouse('Other')], $this->root), 'Warehouses tab');
        $this->svc->configure($this->svc->find((int) $a['id']), ['default_gst_registration_id' => $g1, 'default_warehouse_id' => $w2, 'order_prefix' => 'amz1-', 'invoice_prefix' => 'INV/AMZ1/',
            'display_name' => 'Mehta Home (Amazon)', 'pref' => ['inventory_sync' => 'on_integration', 'order_import' => 'off', 'product_mapping' => 'by_sku', 'notifications' => 'assigned_users']], $this->root);
        $a = $this->svc->find((int) $a['id']);
        $this->assertSame([$g1, $w2, 'AMZ1-'], [(int) $a['default_gst_registration_id'], (int) $a['default_warehouse_id'], $a['order_prefix']]);
        $this->assertSame('on_integration', $this->svc->preferences($a)['inventory_sync']);
        $this->assertThrows(ValidationException::class, fn () => $this->svc->configure($this->svc->find((int) $b['id']), ['order_prefix' => 'AMZ1-'], $this->root), 'already uses');
        $this->assertThrows(ValidationException::class, fn () => $this->svc->configure($a, ['pref' => ['inventory_sync' => 'realtime']], $this->root), 'Inventory synchronisation');
        $mid = (int) $db->scalar('SELECT id FROM ecommerce_seller_account_gst_mappings WHERE seller_account_id = ? AND gst_registration_id = ?', [$a['id'], $g1]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->assertNotDefault($a, 'gst', $g1), 'default');
        $mid2 = (int) $db->scalar('SELECT id FROM ecommerce_seller_account_gst_mappings WHERE seller_account_id = ? AND gst_registration_id = ?', [$a['id'], $g2]);
        $this->assertThrows(ValidationException::class, fn () => $gst->end($a, $mid2, null, '', $this->root), 'reason');
        $gst->end($a, $mid2, null, 'Stopped selling from Maharashtra', $this->root);
        $this->assertSame([$g1], $gst->activeTargetIds((int) $a['id']));
        $this->assertTrue($mid > 0);
        // Business activities, partners (one partner may run several accounts) and business currency.
        (new DatedMappingService($db, 'seller_activity'))->add($a, (int) $db->scalar('SELECT MIN(id) FROM gst_business_activities'), [], $this->root);
        $partner = (new \App\Services\Partners\PartnerService($db))->create(['name' => 'Ravi Mehta', 'date_of_joining' => '2025-04-01'], $this->root);
        $pm = new DatedMappingService($db, 'seller_partner');
        $pm->add($a, $partner, [], $this->root);
        $pm->add($b, $partner, [], $this->root);
        $this->assertSame(2, (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_partner_mappings WHERE partner_id = ? AND status = 'active'", [$partner]));
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM profit_sharing_arrangements'), 'no ownership or profit sharing is derived');
        $this->svc->setBusinessCurrency($a, 'usd', $this->root);
        $this->assertSame('USD', $this->svc->find((int) $a['id'])['business_currency']);
        $events = array_column($db->select('SELECT event FROM ecommerce_seller_account_history WHERE seller_account_id = ?', [$a['id']]), 'event');
        foreach (['gst_mapping_added', 'gst_mapping_ended', 'warehouse_mapping_added', 'activity_mapping_added', 'partner_mapping_added', 'configuration_changed', 'preferences_changed', 'business_currency_changed'] as $ev) {
            $this->assertTrue(in_array($ev, $events, true), "history has {$ev}");
        }
    }

    public function testActivationWithAndWithoutApprovalDeactivationAndConnectionStatus(): void
    {
        $a = $this->account('Amazon Seller Account 1');
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->requestActivation($a, $this->root), 'GST registration');
        $a = $this->ready($a, $this->gst('24AAKFM4821R1Z', '24'), $this->warehouse('Ahmedabad'));
        $this->assertSame('active', $this->svc->requestActivation($a, $this->root)['account_status'], 'workflow inactive → active at once');
        $a = $this->svc->find((int) $a['id']);
        $this->assertThrows(ValidationException::class, fn () => $this->svc->deactivate($a, ' ', $this->root), 'reason');
        $this->svc->deactivate($a, 'Paused for GST re-verification', $this->root);
        $this->assertSame('inactive', $this->svc->find((int) $a['id'])['account_status']);
        // With an approval step the activation waits; rejection returns to inactive; approval activates.
        $wf = (int) App::db()->scalar("SELECT id FROM approval_workflows WHERE workflow_key = 'seller_account_activation'");
        (new WorkflowService(App::db()))->saveSteps($wf, [['name' => 'Review', 'approver_type' => 'permission', 'min_amount' => '0']], $this->root);
        (new WorkflowService(App::db()))->update($wf, true, null, $this->root);
        $pending = $this->svc->requestActivation($this->svc->find((int) $a['id']), $this->root);
        $this->assertSame('pending_approval', $pending['account_status']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->archive($pending, 'x', true, $this->root), 'waiting for approval');
        $approver = $this->makeUser('approver@example.com', ['super-admin'], name: 'Approver');
        App::approvals()->reject((int) $pending['approval_request_id'], $approver, 'Store documents missing');
        $back = $this->svc->find((int) $a['id']);
        $this->assertSame('inactive', $back['account_status']);
        $this->assertSame('Store documents missing', $back['status_reason']);
        $again = $this->svc->requestActivation($back, $this->root);
        App::approvals()->approve((int) $again['approval_request_id'], $approver, 'OK');
        $this->assertSame('active', $this->svc->find((int) $a['id'])['account_status']);
        $events = array_column(App::db()->select('SELECT event FROM ecommerce_seller_account_history WHERE seller_account_id = ? ORDER BY id', [$a['id']]), 'event');
        foreach (['activation_requested', 'activated', 'deactivated', 'activation_rejected'] as $ev) {
            $this->assertTrue(in_array($ev, $events, true), "history has {$ev}");
        }
        // Connection status: manual statuses only; never "connected" without a verified integration.
        $a = $this->svc->find((int) $a['id']);
        foreach (['connected', 'authentication_failed', 'credentials_expired'] as $bad) {
            $this->assertThrows(ValidationException::class, fn () => $this->svc->setConnection($a, $bad, 'x', $this->root), 'never by hand');
        }
        $this->assertThrows(ValidationException::class, fn () => $this->svc->setConnection($a, 'ready_for_integration', '', $this->root), 'credential');
        $this->assertThrows(ValidationException::class, fn () => $this->svc->setConnection($a, 'suspended', '', $this->root), 'reason');
        $this->svc->setConnection($a, 'suspended', 'Account health warning from the marketplace', $this->root);
        $this->assertSame('suspended', $this->svc->find((int) $a['id'])['connection_status']);
        $this->assertSame(0, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_seller_accounts WHERE connection_status = 'connected'"));
    }

    public function testCredentialsAreEncryptedMaskedAndNeverLogged(): void
    {
        $db = App::db();
        $a = $this->account('Amazon Seller Account 1');
        $id = $this->creds->add($a, ['credential_type' => 'refresh_token', 'label' => 'SP-API production', 'secret_value' => self::SECRET, 'expires_at' => BusinessDate::addDays(BusinessDate::today(), 90)], $this->root);
        $row = $this->stored($id);
        $this->assertTrue(str_starts_with((string) $row['secret_ciphertext'], 'cv1:'), 'stored as ciphertext');
        $this->assertFalse(str_contains((string) $row['secret_ciphertext'], 'REFRESH'), 'no plaintext in the database');
        $this->assertSame('••••a1f3', $row['masked_hint'], 'only the last four characters are kept');
        $this->assertSame(CredentialVault::keyId(), $row['key_id']);
        $this->assertSame(self::SECRET, CredentialVault::reveal((string) $row['secret_ciphertext'], (string) $row['key_id'], (string) $row['uuid']), 'the integration layer can decrypt');
        $this->assertThrows(DomainRuleException::class, fn () => CredentialVault::reveal((string) $row['secret_ciphertext'], (string) $row['key_id'], \App\Support\Uuid::v4()), 'integrity');
        $tampered = substr((string) $row['secret_ciphertext'], 0, -4) . (str_ends_with((string) $row['secret_ciphertext'], 'AAAA') ? 'BBBB' : 'AAAA');
        $this->assertThrows(DomainRuleException::class, fn () => CredentialVault::reveal($tampered, (string) $row['key_id'], (string) $row['uuid']), null);
        $listed = $this->creds->list($a)[0];
        $this->assertFalse(array_key_exists('secret_ciphertext', $listed) || array_key_exists('fingerprint', $listed), 'lists never carry ciphertext');
        // Short values keep no characters at all.
        $short = $this->stored($this->creds->add($a, ['credential_type' => 'merchant_id', 'secret_value' => 'M-4471'], $this->root));
        $this->assertSame('••••••••', $short['masked_hint']);
        // Forbidden kinds, duplicates and invalid input.
        foreach (['Seller Central password', 'Bank OTP', 'UPI PIN', 'net banking login'] as $label) {
            $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'api_key', 'label' => $label, 'secret_value' => 'abcdefgh1234'], $this->root), 'never stored');
        }
        $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'access_token', 'label' => 'Copy', 'secret_value' => self::SECRET], $this->root), 'already stored');
        $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'refresh_token', 'label' => 'sp-api production', 'secret_value' => 'another-value-123456'], $this->root), 'Rotate');
        $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'password', 'secret_value' => 'x1234567'], $this->root), 'type');
        $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'api_key', 'secret_value' => ''], $this->root), 'value');
        $this->assertThrows(ValidationException::class, fn () => $this->creds->add($a, ['credential_type' => 'api_key', 'secret_value' => 'abcd1234efgh', 'expires_at' => '2020-01-01'], $this->root), 'passed');
        // The secret never appears in history, activity logs or any other table.
        $needle = substr(self::SECRET, 10, 20);
        foreach (['ecommerce_seller_account_history' => "COALESCE(old_values, '') || COALESCE(new_values, '') || COALESCE(reason, '')",
            'activity_logs' => "COALESCE(description, '') || COALESCE(old_values, '') || COALESCE(new_values, '')"] as $table => $cols) {
            $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM {$table} WHERE {$cols} LIKE ?", ['%' . $needle . '%']), "no secret in {$table}");
        }
        $this->assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_history WHERE seller_account_id = ? AND event = 'credential_added' AND new_values LIKE '%a1f3%'", [$a['id']]), 'history keeps the masked hint');
    }

    public function testRotationRevocationExpiryAndMissingKey(): void
    {
        $db = App::db();
        $a = $this->ready($this->account('Amazon Seller Account 1'), $this->gst('24AAKFM4821R1Z', '24'), $this->warehouse('Ahmedabad'));
        $id = $this->creds->add($a, ['credential_type' => 'client_secret', 'label' => 'LWA app', 'secret_value' => 'secret-version-one-0001'], $this->root);
        $this->svc->setConnection($this->svc->find((int) $a['id']), 'ready_for_integration', '', $this->root);
        $c = $this->creds->find($id);
        $this->assertThrows(ValidationException::class, fn () => $this->creds->rotate($a, $c, ['secret_value' => 'secret-version-two-0002'], $this->root), 'why');
        $this->assertThrows(ValidationException::class, fn () => $this->creds->rotate($a, $c, ['secret_value' => 'secret-version-one-0001', 'reason' => 'x'], $this->root), 'same as the current');
        $new = $this->creds->rotate($a, $c, ['secret_value' => 'secret-version-two-0002', 'reason' => 'Scheduled 90-day rotation'], $this->root);
        $old = $this->stored($id);
        $this->assertSame('rotated', $old['status']);
        $this->assertNull($old['secret_ciphertext'], 'the previous value is erased');
        $this->assertNull($old['fingerprint']);
        $n = $this->stored($new);
        $this->assertSame([2, $id, 'active'], [(int) $n['version'], (int) $n['previous_id'], $n['status']]);
        $this->assertSame('secret-version-two-0002', CredentialVault::reveal((string) $n['secret_ciphertext'], (string) $n['key_id'], (string) $n['uuid']));
        $this->assertThrows(DomainRuleException::class, fn () => $this->creds->rotate($a, $this->creds->find($id), ['secret_value' => 'x-new-value-3', 'reason' => 'r'], $this->root), 'Only active');
        // Details (label / expiry) change without touching the value.
        $this->creds->updateDetails($a, $this->creds->find($new), ['label' => 'LWA app (prod)', 'expires_at' => BusinessDate::addDays(BusinessDate::today(), 30)], $this->root);
        $this->assertSame((string) $n['secret_ciphertext'], (string) $this->stored($new)['secret_ciphertext']);
        // An expiry date in the past derives "credentials expired"; a rotation recovers it.
        $db->update('ecommerce_seller_account_credentials', ['expires_at' => BusinessDate::addDays(BusinessDate::today(), -1)], ['id' => $new]);
        $this->svc->refreshExpired();
        $this->assertSame('credentials_expired', $this->svc->find((int) $a['id'])['connection_status']);
        $this->assertSame(1, count($this->svc->list($this->root, ['connection' => 'credentials_expired'])));
        $fresh = $this->creds->rotate($a, $this->creds->find($new), ['secret_value' => 'secret-version-three-03', 'reason' => 'Expired', 'expires_at' => BusinessDate::addDays(BusinessDate::today(), 60)], $this->root);
        $this->assertSame('configuration_required', $this->svc->find((int) $a['id'])['connection_status']);
        // Revoking erases the value; with no valid credential left the account cannot be "ready".
        $this->assertThrows(ValidationException::class, fn () => $this->creds->revoke($a, $this->creds->find($fresh), '', $this->root), 'reason');
        $this->svc->setConnection($this->svc->find((int) $a['id']), 'ready_for_integration', '', $this->root);
        $this->creds->revoke($a, $this->creds->find($fresh), 'App deleted at the marketplace', $this->root);
        $this->assertNull($this->stored($fresh)['secret_ciphertext']);
        $this->assertSame('revoked', $this->stored($fresh)['status']);
        $this->assertSame('configuration_required', $this->svc->find((int) $a['id'])['connection_status']);
        $events = array_column($db->select('SELECT event FROM ecommerce_seller_account_history WHERE seller_account_id = ?', [$a['id']]), 'event');
        foreach (['credential_added', 'credential_rotated', 'credential_updated', 'credential_revoked', 'credentials_expired', 'credentials_renewed', 'connection_changed'] as $ev) {
            $this->assertTrue(in_array($ev, $events, true), "history has {$ev}");
        }
        // Missing or malformed key: refused, nothing stored.
        $count = (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_seller_account_credentials');
        $key = getenv('CREDENTIALS_KEY');
        foreach (['', 'base64:dG9vLXNob3J0'] as $bad) {
            putenv('CREDENTIALS_KEY=' . $bad);
            $_ENV['CREDENTIALS_KEY'] = $bad;
            $this->assertFalse(CredentialVault::configured());
            $this->assertThrows(DomainRuleException::class, fn () => $this->creds->add($a, ['credential_type' => 'api_key', 'secret_value' => 'abcd-efgh-ijkl'], $this->root), 'CREDENTIALS_KEY');
        }
        putenv('CREDENTIALS_KEY=' . $key);
        $_ENV['CREDENTIALS_KEY'] = $key;
        $this->assertSame($count, (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_seller_account_credentials'));
    }

    public function testEncryptionKeyRotationReencryptsEverything(): void
    {
        $a = $this->account('Amazon Seller Account 1');
        $id = $this->creds->add($a, ['credential_type' => 'api_key', 'secret_value' => 'key-before-rotation-1234'], $this->root);
        $oldKey = (string) getenv('CREDENTIALS_KEY');
        $oldId = CredentialVault::keyId();
        $newKey = CredentialVault::generateKey();
        $set = static function (string $k, string $v): void {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
        };
        $set('CREDENTIALS_KEY_PREVIOUS', $oldKey);
        $set('CREDENTIALS_KEY', $newKey);
        try {
            $row = $this->stored($id);
            $this->assertSame($oldId, $row['key_id']);
            $this->assertSame('key-before-rotation-1234', CredentialVault::reveal((string) $row['secret_ciphertext'], (string) $row['key_id'], (string) $row['uuid']), 'readable with the previous key');
            $this->assertSame(1, $this->creds->rekeyAll());
            $row = $this->stored($id);
            $this->assertSame(CredentialVault::keyId(), $row['key_id']);
            $set('CREDENTIALS_KEY_PREVIOUS', '');
            $this->assertSame('key-before-rotation-1234', CredentialVault::reveal((string) $row['secret_ciphertext'], (string) $row['key_id'], (string) $row['uuid']), 'readable with the new key only');
        } finally {
            $set('CREDENTIALS_KEY', $oldKey);
            $set('CREDENTIALS_KEY_PREVIOUS', '');
        }
    }

    public function testArchiveRevokesCredentialsAndProtectsThePlatform(): void
    {
        $db = App::db();
        $a = $this->ready($this->account('Amazon Seller Account 1'), $this->gst('24AAKFM4821R1Z', '24'), $this->warehouse('Ahmedabad'));
        $cid = $this->creds->add($a, ['credential_type' => 'api_key', 'secret_value' => 'live-api-key-0123456789'], $this->root);
        $platforms = new PlatformService($db);
        $check = $platforms->archiveCheck($platforms->find((int) $this->amazon['id']));
        $this->assertSame(1, count($check['blockers']), 'a platform with seller accounts cannot be archived');
        $this->assertThrows(DomainRuleException::class, fn () => $platforms->archive($platforms->find((int) $this->amazon['id']), 'Closing', true, $this->root), 'seller account');
        $this->assertThrows(ValidationException::class, fn () => $this->svc->archive($a, 'Closed', false, $this->root), 'confirmation');
        $this->svc->archive($a, 'Closed the account', true, $this->root);
        $arch = $this->svc->find((int) $a['id']);
        $this->assertSame(['archived', 'disabled'], [$arch['account_status'], $arch['connection_status']]);
        $this->assertNull($this->stored($cid)['secret_ciphertext'], 'credentials are revoked and erased on archiving');
        $this->assertThrows(DomainRuleException::class, fn () => $this->svc->update($arch, ['name' => 'X', 'platform_id' => $arch['platform_id']], $this->root), 'read-only');
        $this->assertThrows(DomainRuleException::class, fn () => $this->creds->add($arch, ['credential_type' => 'api_key', 'secret_value' => 'abcd-efgh-1234'], $this->root), 'archived');
        $this->assertSame(0, count($this->svc->list($this->root)), 'archived accounts are hidden by default');
        $this->assertSame([], $platforms->archiveCheck($platforms->find((int) $this->amazon['id']))['blockers'], 'an archived account no longer blocks the platform');
        $this->svc->restore($arch, $this->root);
        $r = $this->svc->find((int) $a['id']);
        $this->assertSame(['inactive', 'configuration_required'], [$r['account_status'], $r['connection_status']]);
        $this->assertSame(1, (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_seller_accounts'), 'accounts are never deleted');
    }

    public function testAssignmentsScopeAndCredentialRestrictions(): void
    {
        $db = App::db();
        $a = $this->account('Amazon Seller Account 1');
        $b = $this->account('Amazon Seller Account 2');
        $ops = $this->makeUser('ops@example.com', ['manager'], name: 'Seller Ops');
        $perms = new PermissionService($db);
        $pid = static fn (string $s): int => (int) $db->scalar('SELECT id FROM permissions WHERE slug = ?', [$s]);
        $m = 'ecommerce_seller_accounts.';
        $perms->setUserOverrides((int) $ops['id'], [$pid($m . 'view_all') => 'deny', $pid($m . 'view_assigned') => 'allow', $pid($m . 'manage_credentials') => 'allow',
            $pid($m . 'view_masked_credentials') => 'allow'], $this->root, null, 'Amazon desk');
        App::flushAuthorization();
        $this->assertSame([], SellerAccountScope::ids($ops), 'nothing visible before an assignment');
        $assign = new SellerAssignmentService($db);
        $assign->save($a, ['user_id' => $ops['id'], 'can_edit' => '1', 'can_manage_credentials' => '1', 'notes' => 'Day-to-day operator'], $this->root);
        $this->assertSame(1, (int) $db->scalar("SELECT COUNT(*) FROM user_resource_assignments WHERE user_id = ? AND resource_type = 'seller_account' AND resource_id = ?", [$ops['id'], $a['id']]), 'Phase 2 assignment kept in sync');
        $this->assertSame([(int) $a['id']], SellerAccountScope::ids($ops));
        $this->assertSame(['Amazon Seller Account 1'], array_column($this->svc->list($ops), 'name'));
        $this->assertTrue(SellerAccountAccess::allows($ops, $a, 'edit', 'edit'));
        $this->assertFalse(SellerAccountAccess::can($ops, $a, 'configure'), 'configuration not granted on the assignment');
        $this->assertFalse(SellerAccountAccess::can($ops, $a, 'export'));
        $this->assertTrue(SellerAccountAccess::allows($ops, $a, 'manage_credentials', 'credentials'));
        $this->assertFalse(SellerAccountAccess::can($ops, $b, 'view'));
        // Seeing all accounts is not enough for credentials: an assignment with credential access is needed.
        $lead = $this->makeUser('lead@example.com', ['manager'], name: 'Team Lead');
        $perms->setUserOverrides((int) $lead['id'], [$pid($m . 'manage_credentials') => 'allow'], $this->root, null, 'Lead');
        App::flushAuthorization();
        $this->assertNull(SellerAccountScope::ids($lead), 'manager sees all accounts');
        $this->assertTrue(SellerAccountAccess::can($lead, $b, 'edit'));
        $this->assertFalse(SellerAccountAccess::can($lead, $b, 'credentials'), 'credentials need an explicit assignment');
        $this->assertTrue(SellerAccountAccess::can($this->root, $b, 'credentials'), 'Super Admin');
        $this->assertThrows(ValidationException::class, fn () => $assign->save($a, ['user_id' => $this->root['id']], $this->root), 'Super Admins');
        // Changing and removing an assignment.
        $assign->save($a, ['user_id' => $ops['id'], 'can_edit' => '1', 'can_configure' => '1'], $this->root);
        SellerAccountAccess::flush();
        $this->assertTrue(SellerAccountAccess::can($ops, $a, 'configure'));
        $this->assertFalse(SellerAccountAccess::can($ops, $a, 'credentials'), 'credential access removed');
        $assign->remove($a, (int) $ops['id'], 'Moved to another team', $this->root);
        $this->assertSame([], SellerAccountScope::ids($ops));
        $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM user_resource_assignments WHERE user_id = ? AND resource_type = 'seller_account'", [$ops['id']]));
        $events = array_column($db->select('SELECT event FROM ecommerce_seller_account_history WHERE seller_account_id = ?', [$a['id']]), 'event');
        foreach (['user_assigned', 'user_access_changed', 'user_unassigned'] as $ev) {
            $this->assertTrue(in_array($ev, $events, true), "history has {$ev}");
        }
    }

    public function testDocumentsAreStoredPrivatelyAndLogged(): void
    {
        $a = $this->account('Amazon Seller Account 1');
        $docs = new SellerDocumentService(App::db());
        $path = sys_get_temp_dir() . '/p8b-' . bin2hex(random_bytes(4));
        file_put_contents($path, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $id = $docs->upload($a, ['name' => 'gst-certificate.pdf', 'tmp_name' => $path, 'error' => 0, 'size' => filesize($path)], ['document_type' => 'gst_document', 'title' => 'GST certificate'], $this->root, false);
        $d = $docs->find($id);
        $this->assertTrue(is_file(App::basePath('storage/uploads/seller-account-documents/' . $d['stored_name'])));
        $this->assertFalse(str_contains((string) $d['stored_name'], 'gst-certificate'));
        $bad = sys_get_temp_dir() . '/p8b-' . bin2hex(random_bytes(4));
        file_put_contents($bad, '<?php echo 1;');
        $this->assertThrows(ValidationException::class, fn () => $docs->upload($a, ['name' => 'x.pdf', 'tmp_name' => $bad, 'error' => 0, 'size' => 13], ['document_type' => 'other', 'title' => 'X'], $this->root, false), null);
        $this->assertThrows(ValidationException::class, fn () => $docs->upload($a, ['name' => 'x.pdf', 'tmp_name' => $path, 'error' => 0, 'size' => 10], ['document_type' => 'contract', 'title' => 'X'], $this->root, false), 'document type');
        $this->assertSame(200, $docs->response($d, false, $this->root)->status);
        $this->assertSame(1, (int) App::db()->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_history WHERE seller_account_id = ? AND event = 'document_downloaded'", [$a['id']]));
        $docs->archive($d, 'Superseded', $this->root);
        $this->assertSame(1, count($docs->list((int) $a['id'], true)));
        $this->assertSame(0, count($docs->list((int) $a['id'])));
    }
}
