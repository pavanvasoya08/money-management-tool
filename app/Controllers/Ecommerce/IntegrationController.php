<?php

declare(strict_types=1);

namespace App\Controllers\Ecommerce;

use App\Core\App;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Ecommerce\SellerAccountAccess;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Integrations\AdapterRegistry;
use App\Services\Integrations\AuthManager;
use App\Services\Integrations\IntegrationDashboardService;
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\IntegrationRuntime;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\ProductMappingService;
use App\Services\Integrations\SyncJobService;
use App\Services\Integrations\WebhookService;
use App\Services\SettingsService;
use App\Support\CredentialVault;

/**
 * Marketplace integrations (Phase 8C): dashboard, list, add / edit, details, authentication (credentials,
 * authorize, reauthorize, remove), connection test, activation, manual syncs, schedules, API health and settings.
 *
 * Every integration is loaded through the seller-account record scope (404 outside it). Actions that touch API
 * credentials or authorizations also need credential access on the seller account (Phase 8B assignment) — the
 * values themselves are never shown again, only masked hints.
 */
final class IntegrationController extends Controller
{
    public const P = 'marketplace_integrations.';
    private const CRUMB = ['E-commerce' => '/ecommerce', 'Integrations' => '/ecommerce/integrations'];

    private IntegrationService $svc;

    public function __construct()
    {
        $this->svc = new IntegrationService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $fixtures = $request->string('fixtures', '') === '1';
        return $this->view('ecommerce/integrations/dashboard', ['title' => 'Integration dashboard', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Integration dashboard' => null],
            'd' => (new IntegrationDashboardService(App::db()))->data($this->user(), $fixtures), 'fixtures' => $fixtures]);
    }

    public function index(Request $request): Response
    {
        $f = $this->filters($request, ['q', 'adapter', 'status', 'connection', 'environment', 'account', 'archived']);
        return $this->view('ecommerce/integrations/index', ['title' => 'All integrations', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Integrations' => null], 'f' => $f,
            'rows' => $this->svc->list($this->user(), $f), 'accounts' => $this->svc->accountOptions($this->user())]);
    }

    public function create(Request $request): Response
    {
        return $this->view('ecommerce/integrations/form', ['title' => 'Add integration', 'breadcrumbs' => self::CRUMB + ['Add' => null], 'i' => null,
            'accounts' => $this->svc->accountOptions($this->user()), 'account' => (int) $request->input('account', 0), 'adapter' => $request->string('adapter', '')]);
    }

    public function store(Request $request): Response
    {
        $data = $request->all();
        $accountId = (int) ($data['seller_account_id'] ?? 0);
        $a = (new SellerAccountService(App::db()))->find($accountId);
        if ($a !== null && !SellerAccountAccess::can($this->user(), $a, 'configure')) {
            throw ValidationException::withMessage('seller_account_id', 'You may not configure this seller account (ask for a configuration assignment).');
        }
        $id = $this->svc->create($data, $this->user());
        return $this->redirectRoute('ecommerce.integrations.authentication', ['id' => $id])
            ->with('success', 'Integration added as a draft. Add the API credentials, authorize or test the connection, then activate it.');
    }

    public function show(Request $request, string $id): Response
    {
        $i = $this->find($id);
        $db = App::db();
        return $this->view('ecommerce/integrations/show', ['title' => $i['name'], 'breadcrumbs' => self::CRUMB + [$i['name'] => null], 'i' => $i,
            'adapter' => AdapterRegistry::get((string) $i['adapter']), 'rules' => $this->svc->fieldRules($i),
            'jobs' => (new SyncJobService($db))->list($this->user(), ['integration' => $i['id']], 10), 'mapping' => (new ProductMappingService($db))->counts($this->user(), (int) $i['id']),
            'errors' => (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_integration_errors WHERE integration_id = ? AND status IN ('open', 'retry_scheduled', 'permanent')", [$i['id']]),
            'conflicts' => (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_sync_conflicts WHERE integration_id = ? AND status = 'open'", [$i['id']]),
            'orders' => (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_order_imports WHERE integration_id = ?', [$i['id']]),
            'webhookUrl' => IntegrationService::webhookUrl($i), 'canConfigure' => $this->level($i, 'configure')]);
    }

    public function edit(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->assertWritable($i);
        return $this->view('ecommerce/integrations/form', ['title' => 'Edit integration', 'breadcrumbs' => self::CRUMB + [$i['name'] => route('ecommerce.integrations.show', ['id' => $i['id']]), 'Edit' => null],
            'i' => $i, 'rules' => $this->svc->fieldRules($i), 'accounts' => [], 'account' => 0, 'adapter' => $i['adapter']]);
    }

    public function update(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->update($i, $request->all(), $this->user());
        return $this->redirectRoute('ecommerce.integrations.show', ['id' => $i['id']])->with('success', 'Integration settings saved.');
    }

    public function authentication(Request $request, string $id): Response
    {
        $i = $this->find($id);
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $a = (new SellerAccountService(App::db()))->find((int) $i['seller_account_id']);
        $creds = [];
        $canSeeMasked = App::gate()->allows($this->user(), 'ecommerce_seller_accounts.view_masked_credentials') || App::gate()->allows($this->user(), self::P . 'configure_api');
        foreach ((new SellerCredentialService(App::db()))->list($a) as $c) {
            $creds[$c['credential_type']] ??= $c;
        }
        return $this->view('ecommerce/integrations/authentication', ['title' => 'Authentication — ' . $i['name'], 'breadcrumbs' => self::CRUMB + [$i['name'] => route('ecommerce.integrations.show', ['id' => $i['id']]), 'Authentication' => null],
            'i' => $i, 'adapter' => $adapter, 'creds' => $creds, 'seeMasked' => $canSeeMasked, 'canCredentials' => SellerAccountAccess::can($this->user(), $a, 'credentials'),
            'vaultProblem' => CredentialVault::problem(), 'callbackUrl' => IntegrationService::callbackUrl()]);
    }

    /** Add or replace (rotate) one API credential of the adapter, stored in the Phase 8B vault. */
    public function saveCredential(Request $request, string $id): Response
    {
        $i = $this->find($id, 'credentials');
        $this->svc->assertWritable($i);
        $adapter = AdapterRegistry::get((string) $i['adapter']);
        $type = $request->string('credential_type', '');
        if (!isset($adapter->credentialTypes()[$type])) {
            throw ValidationException::withMessage('credential_type', 'This platform does not use that credential.');
        }
        $a = (new SellerAccountService(App::db()))->find((int) $i['seller_account_id']);
        $svc = new SellerCredentialService(App::db());
        $current = null;
        foreach ($svc->list($a) as $c) {
            if ($c['credential_type'] === $type) {
                $current = $c;
                break;
            }
        }
        $data = ['credential_type' => $type, 'label' => $adapter->credentialTypes()[$type]['label'], 'secret_value' => (string) $request->input('secret_value', ''),
            'expires_at' => $request->string('expires_at', ''), 'reason' => $request->string('reason', '') ?: 'Replaced from the integration authentication page'];
        $current === null ? $svc->add($a, $data, $this->user()) : $svc->rotate($a, $current, $data, $this->user());
        App::db()->update('ecommerce_integrations', ['connection_state' => $i['connection_state'] === 'connected' ? 'connected' : 'not_connected', 'updated_at' => now()], ['id' => $i['id']]);
        return $this->redirectRoute('ecommerce.integrations.authentication', ['id' => $i['id']])
            ->with('success', ($current === null ? 'Saved' : 'Replaced') . ' the ' . strtolower($adapter->credentialTypes()[$type]['label']) . '. It is encrypted and will not be shown again. Test the connection next.');
    }

    public function test(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        try {
            $r = $this->svc->testConnection($i, $this->user());
        } catch (IntegrationException $e) {
            return $this->redirectRoute('ecommerce.integrations.authentication', ['id' => $i['id']])
                ->with('error', 'Connection test failed (' . IntegrationException::CATEGORIES[$e->category] . '): ' . $e->getMessage());
        }
        return $this->redirectRoute('ecommerce.integrations.show', ['id' => $i['id']])
            ->with('success', 'Connected' . ($i['environment'] === 'fixture' ? ' (test fixture — not a real marketplace)' : '') . ': ' . implode(' · ', array_map(static fn ($k, $v) => "{$k}: {$v}", array_keys($r['details']), $r['details'])) . '.');
    }

    /** Start the platform's consent flow (OAuth / Amazon website authorization). */
    public function authorizeAccount(Request $request, string $id): Response
    {
        $i = $this->find($id, 'credentials');
        $this->needAny(['authorize_accounts', 'reauthorize_accounts']);
        if ($i['auth_status'] === 'authorized' && !App::gate()->allows($this->user(), self::P . 'reauthorize_accounts')) {
            throw new AuthorizationException('Reauthorizing needs the "reauthorize accounts" permission.');
        }
        $this->svc->assertWritable($i);
        if ($i['environment'] === 'fixture') {
            throw new DomainRuleException('Test-fixture integrations cannot be authorized: there is no marketplace consent page. Use "Test connection" instead.');
        }
        $ctx = (new IntegrationRuntime(App::db()))->context($i, (int) $this->user()['id']);
        try {
            $url = (new AuthManager(App::db()))->start($i, $this->user(), IntegrationService::callbackUrl(), $ctx);
        } catch (IntegrationException $e) {
            throw new DomainRuleException($e->getMessage());
        }
        // Only ever redirect to the platform's own HTTPS consent page.
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (!str_starts_with($url, 'https://') || !preg_match('/(\.myshopify\.com|^sellercentral(-europe)?\.amazon\.[a-z.]+)$/', $host)) {
            throw new DomainRuleException('Unexpected authorization address.');
        }
        return new Response('', 302, ['Location' => $url, 'Referrer-Policy' => 'no-referrer']);
    }

    /** Callback from the platform. The state proves the same user started it moments ago; the adapter verifies the platform signature. */
    public function callback(Request $request): Response
    {
        $this->needAny(['authorize_accounts', 'reauthorize_accounts']);
        if (($err = $request->string('error', '')) !== '') {
            return $this->redirectRoute('ecommerce.integrations.index')->with('error', 'The marketplace did not grant access (' . mb_substr($err, 0, 60) . ').');
        }
        $auth = new AuthManager(App::db());
        $state = $auth->consumeState($request->string('state', ''), $this->user());
        $i = $this->find((string) $state['integration_id'], 'credentials');
        $ctx = (new IntegrationRuntime(App::db()))->context($i, (int) $this->user()['id']);
        $query = array_map(static fn ($v) => is_array($v) ? $v : (string) $v, $request->query);
        try {
            $tokens = $auth->complete($i, $state, $query, $this->user(), $ctx);
            if ($i['adapter'] === 'amazon_sp_api' && ($tokens['account_ref'] ?? '') !== '') {
                $cfg = $i['config'];
                $cfg['selling_partner_id'] = $tokens['account_ref'];
                App::db()->update('ecommerce_integrations', ['config' => json_encode($cfg, JSON_UNESCAPED_SLASHES), 'updated_at' => now()], ['id' => $i['id']]);
            }
            $r = $this->svc->testConnection($this->svc->find((int) $i['id']), $this->user());
        } catch (IntegrationException $e) {
            return $this->redirectRoute('ecommerce.integrations.authentication', ['id' => $i['id']])->with('error', 'Authorization failed: ' . $e->getMessage());
        }
        return $this->redirectRoute('ecommerce.integrations.show', ['id' => $i['id']])->with('success', 'Authorized and connected to ' . ($r['account'] ?: 'the marketplace') . '.');
    }

    public function revoke(Request $request, string $id): Response
    {
        $i = $this->find($id, 'credentials');
        $reason = trim($request->string('reason', ''));
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'A reason is required.');
        }
        (new AuthManager(App::db()))->revoke($i, $this->user(), $reason);
        return $this->redirectRoute('ecommerce.integrations.authentication', ['id' => $i['id']])
            ->with('success', 'The stored authorization was erased. Remove the app\'s access on the marketplace too if it should not be used again.');
    }

    public function activate(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->activate($i, $this->user());
        return $this->redirectRoute('ecommerce.integrations.show', ['id' => $i['id']])->with('success', 'Integration activated. Scheduled and manual syncs can run now.');
    }

    public function pause(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->pause($i, $request->string('reason', ''), $this->user());
        return $this->redirectRoute('ecommerce.integrations.show', ['id' => $i['id']])->with('success', 'Integration paused. Queued jobs were cancelled; nothing syncs until it is activated again.');
    }

    public function archive(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->archive($i, $request->string('reason', ''), $this->user());
        return $this->redirectRoute('ecommerce.integrations.index')->with('success', 'Integration archived. Its authorization was erased; history, listings and imports are kept.');
    }

    /** Queue a manual sync (the worker runs it in the background). */
    public function sync(Request $request, string $id): Response
    {
        $i = $this->find($id);
        $type = $request->string('job_type', '');
        $perm = ['product_import' => 'sync_products', 'inventory_push' => 'sync_inventory', 'order_import' => 'sync_orders', 'webhook_process' => 'manage_webhooks'][$type] ?? null;
        if ($perm === null) {
            throw ValidationException::withMessage('job_type', 'Choose a sync type.');
        }
        $this->authorize(self::P . $perm);
        $mode = $request->string('mode', 'incremental');
        $params = [];
        if ($mode === 'selective') {
            $ids = array_values(array_filter(array_map('trim', explode(',', $request->string('ids', ''))), static fn ($v) => $v !== ''));
            if ($ids === []) {
                throw ValidationException::withMessage('ids', 'List the mapping ids / order ids to sync.');
            }
            $params = [$type === 'order_import' ? 'order_ids' : 'mapping_ids' => $ids];
        }
        $jobId = (new SyncJobService(App::db()))->enqueue($i, $type, $mode, 'manual', $params, $this->user());
        return $this->redirectRoute('ecommerce.integrations.jobs.show', ['job' => $jobId])
            ->with('success', SyncJobService::TYPES[$type] . ' queued. The background worker picks it up within a minute (cron: php bin/console integrations:run).');
    }

    public function saveSchedule(Request $request, string $id): Response
    {
        $i = $this->find($id, 'configure');
        $this->svc->assertWritable($i);
        $set = [];
        foreach (['product', 'inventory', 'order'] as $k) {
            if ($request->input($k . '_interval_minutes') === null) {
                continue; // that sync is switched off: its field was not on the form
            }
            $iv = trim($request->string($k . '_interval_minutes', ''));
            if ($iv !== '' && (!ctype_digit($iv) || (int) $iv < 5 || (int) $iv > 10080)) {
                throw ValidationException::withMessage($k . '_interval_minutes', 'Use 5 to 10080 minutes, or leave empty for manual only.');
            }
            $set[$k . '_interval_minutes'] = $iv === '' ? null : (int) $iv;
        }
        if ($set === []) {
            return $this->redirect(route('ecommerce.integrations.scheduler'))->with('success', 'Nothing to save: every sync of ' . $i['name'] . ' is switched off.');
        }
        App::db()->update('ecommerce_integrations', $set + ['updated_by' => $this->user()['id'], 'updated_at' => now()], ['id' => $i['id']]);
        App::activity()->log('integrations.schedule_changed', "Changed the sync schedule of {$i['name']}", 'integration', (int) $i['id'], module: IntegrationService::MODULE, newValues: $set);
        return $this->redirect(route('ecommerce.integrations.scheduler'))->with('success', 'Schedule saved for ' . $i['name'] . '.');
    }

    public function health(Request $request): Response
    {
        return $this->view('ecommerce/integrations/health', ['title' => 'API health', 'breadcrumbs' => self::CRUMB + ['API health' => null],
            'rows' => (new IntegrationDashboardService(App::db()))->health($this->user()),
            'throttles' => App::db()->select('SELECT r.*, i.name AS integration_name FROM ecommerce_api_rate_limit_logs r JOIN ecommerce_integrations i ON i.id = r.integration_id WHERE '
                . IntegrationService::scopeSql($this->user(), 'i.seller_account_id')[0] . ' ORDER BY r.id DESC LIMIT 50', IntegrationService::scopeSql($this->user(), 'i.seller_account_id')[1])]);
    }

    public function settings(Request $request): Response
    {
        $defs = SettingsService::definitions();
        $keys = ['integration_mapping_four_eyes', 'integration_webhook_max_age_hours'];
        return $this->view('ecommerce/integrations/settings', ['title' => 'Integration settings', 'breadcrumbs' => self::CRUMB + ['Settings' => null],
            'defs' => array_intersect_key($defs, array_flip($keys)), 'values' => array_combine($keys, array_map(static fn ($k) => App::settings()->get($k), $keys)),
            'adapters' => AdapterRegistry::all(), 'unsupported' => AdapterRegistry::UNSUPPORTED, 'callbackUrl' => IntegrationService::callbackUrl(),
            'fixtures' => IntegrationRuntime::fixturesAllowed(), 'curl' => extension_loaded('curl'), 'https' => str_starts_with((string) config('app.url'), 'https://')]);
    }

    public function saveSettings(Request $request): Response
    {
        $s = App::settings();
        $current = $s->all();
        $input = [];
        foreach (SettingsService::definitions() as $k => $d) {
            if ($d['group'] === 'ecommerce') {
                $input[$k] = is_bool($current[$k] ?? null) ? ($current[$k] ? '1' : '0') : (string) ($current[$k] ?? '');
            }
        }
        $input['integration_mapping_four_eyes'] = $request->input('integration_mapping_four_eyes') ? '1' : '0';
        $input['integration_webhook_max_age_hours'] = $request->string('integration_webhook_max_age_hours', '48');
        $changed = $s->update($input, (int) $this->user()['id'], ['ecommerce']);
        if ($changed !== []) {
            App::activity()->log('integrations.settings_changed', 'Changed integration settings: ' . implode(', ', $changed), module: IntegrationService::MODULE,
                newValues: array_intersect_key($input, array_flip($changed)));
        }
        return $this->redirectRoute('ecommerce.integrations.settings')->with('success', $changed === [] ? 'Nothing changed.' : 'Integration settings saved.');
    }

    // ---------------------------------------------------------------- helpers

    /** Load within the record scope; $level adds the seller-account access level needed (configure / credentials). @return array<string, mixed> */
    private function find(string $id, ?string $level = null): array
    {
        $i = $this->svc->findFor($this->intParam($id), $this->user());
        if ($level !== null && !$this->level($i, $level)) {
            throw new AuthorizationException($level === 'credentials'
                ? 'Authorizing and changing API credentials needs a credentials assignment on this seller account.'
                : 'You may not configure this seller account\'s integrations (ask for a configuration assignment).');
        }
        return $i;
    }

    /** @param array<string, mixed> $i */
    private function level(array $i, string $level): bool
    {
        $a = (new SellerAccountService(App::db()))->find((int) $i['seller_account_id']);
        return $a !== null && SellerAccountAccess::can($this->user(), $a, $level);
    }

    /** @param list<string> $actions */
    private function needAny(array $actions): void
    {
        foreach ($actions as $a) {
            if (App::gate()->allows($this->user(), self::P . $a)) {
                return;
            }
        }
        throw new AuthorizationException('You do not have permission to authorize marketplace accounts.');
    }

    /** @param list<string> $keys @return array<string, string> */
    private function filters(Request $request, array $keys): array
    {
        $f = [];
        foreach ($keys as $k) {
            $f[$k] = trim($request->string($k, ''));
        }
        return $f;
    }
}
