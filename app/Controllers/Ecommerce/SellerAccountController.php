<?php

declare(strict_types=1);

namespace App\Controllers\Ecommerce;

use App\Core\App;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Exceptions\AuthorizationException;
use App\Exceptions\HttpException;
use App\Exceptions\ValidationException;
use App\Services\Ecommerce\SellerAccountAccess;
use App\Services\Ecommerce\SellerAccountHistory;
use App\Services\Ecommerce\SellerAccountScope;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerAssignmentService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Services\Ecommerce\SellerDashboardService;
use App\Services\Ecommerce\SellerDocumentService;
use App\Services\Export\TableExport;
use App\Services\Inventory\WarehouseService;
use App\Services\Product\DatedMappingService;
use App\Services\SettingsService;
use App\Support\CredentialVault;
use App\Support\Locale;

/**
 * Seller accounts (Phase 8B): dashboard, list, add / edit, the account page with its tabs, configuration,
 * connection status, activation / deactivation / archive, mappings, credentials (masked, never shown again),
 * documents, user assignments, history, settings and export. Every account is loaded through the record scope
 * (404 outside it) and every action checks the permission AND the account-level access of the user.
 */
final class SellerAccountController extends Controller
{
    public const TABS = [
        'overview' => 'Overview', 'configuration' => 'Configuration', 'gst' => 'GST', 'business' => 'Business mapping', 'warehouses' => 'Warehouses',
        'credentials' => 'Credentials', 'documents' => 'Documents', 'users' => 'Users & permissions', 'history' => 'History',
    ];
    private const M = SellerAccountScope::MODULE;
    private const CRUMB = ['E-commerce' => '/ecommerce', 'Seller accounts' => '/ecommerce/seller-accounts'];
    /** kind => [mapping kind, permission action, account access level, tab, target input] */
    private const MAPPINGS = [
        'gst' => ['seller_gst', 'manage_gst_mappings', 'configure', 'gst', 'gst_registration_id'],
        'activities' => ['seller_activity', 'manage_business_mappings', 'configure', 'business', 'business_activity_id'],
        'partners' => ['seller_partner', 'manage_business_mappings', 'configure', 'business', 'partner_id'],
        'warehouses' => ['seller_warehouse', 'manage_warehouse_mappings', 'configure', 'warehouses', 'warehouse_id'],
    ];

    private SellerAccountService $accounts;

    public function __construct()
    {
        $this->accounts = new SellerAccountService(App::db());
    }

    public function dashboard(Request $request): Response
    {
        $f = $this->filters($request);
        return $this->view('ecommerce/sellers/dashboard', ['title' => 'Seller account dashboard', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Seller account dashboard' => null], 'f' => $f,
            'd' => (new SellerDashboardService(App::db()))->data($this->user(), $f), 'platforms' => $this->accounts->platformOptions(), 'vaultProblem' => CredentialVault::problem()]);
    }

    public function index(Request $request): Response
    {
        $f = $this->filters($request);
        return $this->view('ecommerce/sellers/index', ['title' => 'Seller accounts', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Seller accounts' => null], 'f' => $f,
            'rows' => $this->accounts->list($this->user(), $f), 'platforms' => $this->accounts->platformOptions(), 'gsts' => $this->gstOptions(), 'warehouses' => $this->warehouseOptions()]);
    }

    public function export(Request $request): Response
    {
        $me = $this->user();
        $f = $this->filters($request);
        $ext = App::fields()->access($me, self::M, 'external_seller_id')->canView();
        $url = App::fields()->access($me, self::M, 'store_url')->canView();
        $columns = ['account_code' => ['label' => 'Code'], 'name' => ['label' => 'Seller account'], 'platform_name' => ['label' => 'Platform']]
            + ($ext ? ['external_seller_id' => ['label' => 'External seller ID']] : [])
            + ['store_name' => ['label' => 'Store']] + ($url ? ['store_url' => ['label' => 'Store URL']] : [])
            + ['country' => ['label' => 'Country'], 'region' => ['label' => 'Region'], 'currency' => ['label' => 'Currency'], 'status' => ['label' => 'Status'], 'connection' => ['label' => 'Connection'],
                'default_gstin' => ['label' => 'Default GSTIN'], 'default_warehouse' => ['label' => 'Default warehouse'], 'gst_count' => ['label' => 'GST registrations', 'type' => 'number'],
                'warehouse_count' => ['label' => 'Warehouses', 'type' => 'number'], 'credential_count' => ['label' => 'Active credentials', 'type' => 'number'], 'opening_date' => ['label' => 'Opened on'],
                'attention' => ['label' => 'Needs attention']];
        $rows = [];
        foreach ($this->accounts->list($me, $f) as $r) {
            if (!SellerAccountAccess::can($me, $r, 'export')) {
                continue; // assigned users export only the accounts their assignment allows
            }
            $rows[] = ['account_code' => $r['account_code'], 'name' => $r['name'], 'platform_name' => $r['platform_name'], 'external_seller_id' => (string) $r['external_seller_id'],
                'store_name' => (string) $r['store_name'], 'store_url' => (string) $r['store_url'], 'country' => Locale::COUNTRIES[$r['country']] ?? $r['country'], 'region' => (string) $r['region'],
                'currency' => $r['currency'], 'status' => SellerAccountService::STATUSES[$r['account_status']], 'connection' => SellerAccountService::CONNECTION[$r['connection_status']],
                'default_gstin' => (string) $r['default_gstin'], 'default_warehouse' => (string) $r['default_warehouse_name'], 'gst_count' => (int) $r['gst_count'],
                'warehouse_count' => (int) $r['warehouse_count'], 'credential_count' => (int) $r['credential_count'], 'opening_date' => (string) $r['opening_date'], 'attention' => implode('; ', $r['attention'])];
        }
        App::activity()->log('seller_accounts.exported', 'Exported the seller account list (' . count($rows) . ' rows)', null, null, module: self::M);
        $format = $request->string('format', 'csv');
        return (new TableExport('Seller accounts', $columns, $rows, ['Generated ' . gmdate('Y-m-d H:i') . ' UTC by ' . $me['name'], 'Credentials are never exported.']))
            ->response(isset(TableExport::FORMATS[$format]) ? $format : 'csv', 'seller-accounts');
    }

    public function create(Request $request): Response
    {
        return $this->form(null, (int) $request->input('platform', 0));
    }

    public function store(Request $request): Response
    {
        $id = $this->accounts->create($this->protect($request->all(), null), $this->user());
        return $this->redirectRoute('ecommerce.sellers.show', ['id' => $id, 'tab' => 'gst'])
            ->with('success', 'Seller account added as "Under setup". Link its GST registrations and warehouses, set the defaults, then activate it.');
    }

    public function edit(Request $request, string $id): Response
    {
        $a = $this->find($id, 'edit');
        $this->accounts->assertWritable($a);
        return $this->form($a);
    }

    public function update(Request $request, string $id): Response
    {
        $a = $this->find($id, 'edit');
        $this->accounts->update($a, $this->protect($request->all(), $a), $this->user());
        return $this->redirectRoute('ecommerce.sellers.show', ['id' => $a['id']])->with('success', 'Seller account saved.');
    }

    public function show(Request $request, string $id): Response
    {
        $a = $this->find($id);
        $this->accounts->refreshExpired((int) $a['id']);
        $a = $this->accounts->find((int) $a['id']);
        $aid = (int) $a['id'];
        $me = $this->user();
        $db = App::db();
        $tabs = self::TABS;
        if (!can(self::M . '.view_history')) {
            unset($tabs['history']);
        }
        $tab = $request->string('tab', 'overview');
        $tab = isset($tabs[$tab]) ? $tab : 'overview';
        $access = [];
        foreach (['edit', 'configure', 'credentials', 'documents', 'export'] as $lvl) {
            $access[$lvl] = SellerAccountAccess::can($me, $a, $lvl);
        }
        $seeCreds = can(self::M . '.view_masked_credentials') || $access['credentials'];
        $data = ['title' => $a['name'], 'breadcrumbs' => self::CRUMB + [$a['account_code'] => null], 'a' => $a, 'tab' => $tab, 'tabs' => $tabs,
            'fields' => App::fields()->accessMap($me, self::M), 'readiness' => $this->accounts->readiness($a), 'writable' => $a['account_status'] !== 'archived', 'access' => $access,
            'seeCreds' => $seeCreds, 'vaultProblem' => CredentialVault::problem(),
            'counts' => ['gst' => count((new DatedMappingService($db, 'seller_gst'))->activeTargetIds($aid)), 'warehouses' => count((new DatedMappingService($db, 'seller_warehouse'))->activeTargetIds($aid)),
                'business' => count((new DatedMappingService($db, 'seller_activity'))->activeTargetIds($aid)) + ($this->seePartners() ? count((new DatedMappingService($db, 'seller_partner'))->activeTargetIds($aid)) : 0),
                'credentials' => $seeCreds ? (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE seller_account_id = ? AND status = 'active'", [$aid]) : 0,
                'documents' => (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_documents WHERE seller_account_id = ? AND status = 'active'", [$aid]),
                'users' => (int) $db->scalar("SELECT COUNT(*) FROM user_resource_assignments WHERE resource_type = 'seller_account' AND resource_id = ?", [$aid])]];
        $archivedToo = $request->string('archived') === '1';
        $data += match ($tab) {
            'overview' => ['archiveCheck' => $a['account_status'] !== 'archived' ? $this->accounts->archiveCheck($a) : null, 'preferences' => $this->accounts->preferences($a),
                'pending' => $a['approval_request_id'] ? $db->first('SELECT * FROM approval_requests WHERE id = ?', [$a['approval_request_id']]) : null,
                'recent' => can(self::M . '.view_history') ? SellerAccountHistory::read($db, 'h.seller_account_id = ?', [$aid], 6) : []],
            'configuration' => ['preferences' => $this->accounts->preferences($a), 'zones' => \DateTimeZone::listIdentifiers(),
                'gstChoices' => (new DatedMappingService($db, 'seller_gst'))->list($aid, false), 'warehouseChoices' => (new DatedMappingService($db, 'seller_warehouse'))->list($aid, false)],
            'gst' => ['mappings' => (new DatedMappingService($db, 'seller_gst'))->list($aid), 'gstOptions' => $this->gstOptions()],
            'business' => ['activities' => (new DatedMappingService($db, 'seller_activity'))->list($aid), 'activityOptions' => $db->select('SELECT id, code, name FROM gst_business_activities WHERE is_active = 1 ORDER BY sort_order, name'),
                'partners' => $this->seePartners() ? (new DatedMappingService($db, 'seller_partner'))->list($aid) : null, 'partnerOptions' => $this->seePartners(true) ? $this->partnerOptions() : []],
            'warehouses' => ['mappings' => (new DatedMappingService($db, 'seller_warehouse'))->list($aid), 'warehouseOptions' => $this->warehouseOptions()],
            'credentials' => ['credentials' => $seeCreds ? (new SellerCredentialService($db))->list($a, $archivedToo) : [], 'types' => SellerCredentialService::TYPES, 'showArchived' => $archivedToo,
                'editCred' => ($e = (int) $request->input('edit', 0)) > 0 && $access['credentials'] ? (new SellerCredentialService($db))->find($e) : null],
            'documents' => ['documents' => can(self::M . '.download_documents') || can(self::M . '.manage_documents') ? (new SellerDocumentService($db))->list($aid, $archivedToo) : [],
                'types' => SellerDocumentService::TYPES, 'showArchived' => $archivedToo],
            'users' => ['assignments' => can(self::M . '.manage_users') ? (new SellerAssignmentService($db))->list($aid) : [],
                'candidates' => can(self::M . '.manage_users') ? (new SellerAssignmentService($db))->candidates($aid) : [], 'mine' => SellerAccountAccess::assignment((int) $me['id'], $aid),
                'editUser' => (int) $request->input('user', 0)],
            'history' => ['history' => SellerAccountHistory::read($db, 'h.seller_account_id = ?', [$aid], 300),
                'audit' => $db->select("SELECT l.*, u.name AS user_name FROM activity_logs l LEFT JOIN users u ON u.id = l.user_id WHERE l.subject_type = 'seller_account' AND l.subject_id = ? ORDER BY l.id DESC LIMIT 100", [$aid])],
        };
        if (isset($data['editCred']) && ($data['editCred'] === null || (int) $data['editCred']['seller_account_id'] !== $aid)) {
            $data['editCred'] = null;
        }
        return $this->view('ecommerce/sellers/show', $data);
    }

    public function activate(Request $request, string $id): Response
    {
        $a = $this->find($id);
        $fresh = $this->accounts->requestActivation($a, $this->user());
        return $this->toTab($a, 'overview', $fresh['account_status'] === 'active' ? 'Seller account activated.' : 'Activation sent for approval.');
    }

    public function deactivate(Request $request, string $id): Response
    {
        $a = $this->find($id);
        $this->accounts->deactivate($a, $request->string('reason'), $this->user());
        return $this->toTab($a, 'overview', 'Seller account deactivated. Nothing was deleted.');
    }

    public function archive(Request $request, string $id): Response
    {
        $a = $this->find($id);
        $this->accounts->archive($a, $request->string('reason'), $request->string('confirm') === '1', $this->user());
        return $this->toTab($a, 'overview', 'Seller account archived. Its credentials were revoked and erased; everything else is kept.');
    }

    public function restore(Request $request, string $id): Response
    {
        $a = $this->find($id);
        $this->accounts->restore($a, $this->user());
        return $this->toTab($a, 'overview', 'Seller account restored as inactive. Add its credentials again before marking it ready for integration.');
    }

    public function configure(Request $request, string $id): Response
    {
        $a = $this->find($id, 'configure');
        $this->accounts->configure($a, $request->all(), $this->user());
        return $this->toTab($a, 'configuration', 'Configuration saved.');
    }

    public function connection(Request $request, string $id): Response
    {
        $a = $this->find($id, 'configure');
        $this->accounts->setConnection($a, $request->string('connection_status'), $request->string('reason'), $this->user());
        return $this->toTab($a, 'configuration', 'Connection status saved.');
    }

    public function businessCurrency(Request $request, string $id): Response
    {
        $a = $this->find($id, 'configure');
        $this->accounts->setBusinessCurrency($a, $request->string('business_currency'), $this->user());
        return $this->toTab($a, 'business', 'Default business currency saved.');
    }

    public function addMapping(Request $request, string $id, string $kind): Response
    {
        [$svcKind, $perm, $level, $tab, $input] = self::MAPPINGS[$kind] ?? throw new HttpException(404, 'Not found.');
        $this->authorize(self::M . '.' . $perm);
        $a = $this->find($id, $level);
        $this->accounts->assertWritable($a);
        $target = (int) $request->input($input, 0);
        $allowed = match ($kind) {
            'gst' => array_column($this->gstOptions(), 'id'),
            'partners' => $this->seePartners(true) ? array_column($this->partnerOptions(), 'id') : [],
            'warehouses' => array_column($this->warehouseOptions(), 'id'),
            default => array_column(App::db()->select('SELECT id FROM gst_business_activities WHERE is_active = 1'), 'id'),
        };
        if (!in_array($target, array_map('intval', $allowed), true)) {
            throw ValidationException::withMessage($input, 'Choose one of the listed options.');
        }
        (new DatedMappingService(App::db(), $svcKind))->add($a, $target, $request->all(), $this->user());
        return $this->toTab($a, $tab, 'Mapping added.');
    }

    public function endMapping(Request $request, string $id, string $kind, string $mapping): Response
    {
        [$svcKind, $perm, $level, $tab, $input] = self::MAPPINGS[$kind] ?? throw new HttpException(404, 'Not found.');
        $this->authorize(self::M . '.' . $perm);
        if ($kind === 'partners' && !$this->seePartners(true)) {
            throw new HttpException(403, 'You cannot change partner mappings.');
        }
        $a = $this->find($id, $level);
        $this->accounts->assertWritable($a);
        $mid = $this->intParam($mapping);
        if (in_array($kind, ['gst', 'warehouses'], true)) {
            $table = $kind === 'gst' ? 'ecommerce_seller_account_gst_mappings' : 'ecommerce_seller_account_warehouse_mappings';
            $target = (int) App::db()->scalar("SELECT {$input} FROM {$table} WHERE id = ? AND seller_account_id = ?", [$mid, $a['id']]);
            $this->accounts->assertNotDefault($a, $kind === 'gst' ? 'gst' : 'warehouse', $target);
        }
        (new DatedMappingService(App::db(), $svcKind))->end($a, $mid, $request->string('effective_to') ?: null, $request->string('reason'), $this->user());
        return $this->toTab($a, $tab, 'Mapping ended. It stays in the history.');
    }

    // ---- credentials (permission + credentials access on the account)

    public function storeCredential(Request $request, string $id): Response
    {
        $a = $this->find($id, 'credentials');
        (new SellerCredentialService(App::db()))->add($a, $request->all(), $this->user());
        return $this->toTab($a, 'credentials', 'Credential saved and encrypted. Its value will not be shown again.');
    }

    public function updateCredential(Request $request, string $id, string $cred): Response
    {
        [$a, $c, $svc] = $this->credential($id, $cred);
        $svc->updateDetails($a, $c, $request->all(), $this->user());
        return $this->toTab($a, 'credentials', 'Credential details saved.');
    }

    public function rotateForm(Request $request, string $id, string $cred): Response
    {
        [$a, $c] = $this->credential($id, $cred);
        return $this->view('ecommerce/sellers/rotate', ['title' => 'Rotate credential', 'breadcrumbs' => self::CRUMB + [$a['account_code'] => route('ecommerce.sellers.show', ['id' => $a['id'], 'tab' => 'credentials']), 'Rotate credential' => null],
            'a' => $a, 'c' => $c, 'types' => SellerCredentialService::TYPES, 'vaultProblem' => CredentialVault::problem()]);
    }

    public function rotate(Request $request, string $id, string $cred): Response
    {
        [$a, $c, $svc] = $this->credential($id, $cred);
        $svc->rotate($a, $c, $request->all(), $this->user());
        return $this->toTab($a, 'credentials', 'Credential rotated. The previous value was erased.');
    }

    public function revokeCredential(Request $request, string $id, string $cred): Response
    {
        [$a, $c, $svc] = $this->credential($id, $cred);
        $svc->revoke($a, $c, $request->string('reason'), $this->user());
        return $this->toTab($a, 'credentials', 'Credential revoked. Its encrypted value was erased.');
    }

    // ---- documents

    public function uploadDocument(Request $request, string $id): Response
    {
        $a = $this->find($id, 'documents');
        $file = $request->file('file');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::withMessage('file', 'Choose a file to upload.');
        }
        (new SellerDocumentService(App::db()))->upload($a, $file, $request->all(), $this->user());
        return $this->toTab($a, 'documents', 'Document uploaded.');
    }

    public function document(Request $request, string $id, string $doc): Response
    {
        [$a, $d, $svc] = $this->scopedDocument($id, $doc);
        return $svc->response($d, $request->string('inline') === '1', $this->user());
    }

    public function archiveDocument(Request $request, string $id, string $doc): Response
    {
        [$a, $d, $svc] = $this->scopedDocument($id, $doc, 'documents');
        $svc->archive($d, $request->string('reason'), $this->user());
        return $this->toTab($a, 'documents', 'Document archived.');
    }

    // ---- user assignments

    public function saveUser(Request $request, string $id): Response
    {
        $a = $this->find($id);
        (new SellerAssignmentService(App::db()))->save($a, $request->all(), $this->user());
        return $this->toTab($a, 'users', 'User access saved.');
    }

    public function removeUser(Request $request, string $id, string $user): Response
    {
        $a = $this->find($id);
        (new SellerAssignmentService(App::db()))->remove($a, $this->intParam($user), $request->string('reason'), $this->user());
        return $this->toTab($a, 'users', 'User removed from the account.');
    }

    // ---- module pages

    public function history(Request $request): Response
    {
        $me = $this->user();
        [$w, $params] = SellerAccountScope::sql($me, 'h.seller_account_id');
        $f = $this->filters($request);
        if (($f['account'] ?? '') !== '') {
            $w .= ' AND h.seller_account_id = ?';
            $params[] = (int) $f['account'];
        }
        if (($f['platform'] ?? '') !== '') {
            $w .= ' AND a.platform_id = ?';
            $params[] = (int) $f['platform'];
        }
        if (($ev = $request->string('event')) !== '' && preg_match('/^[a-z_]{2,40}$/', $ev) === 1) {
            $w .= ' AND h.event = ?';
            $params[] = $ev;
        }
        if ($f['from'] !== '') {
            $w .= ' AND h.created_at >= ?';
            $params[] = $f['from'] . ' 00:00:00';
        }
        if ($f['to'] !== '') {
            $w .= ' AND h.created_at <= ?';
            $params[] = $f['to'] . ' 23:59:59';
        }
        return $this->view('ecommerce/sellers/history', ['title' => 'Seller account history', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Seller account history' => null], 'f' => $f, 'event' => $ev,
            'history' => SellerAccountHistory::read(App::db(), $w, $params, 500), 'options' => $this->accounts->options($me, true), 'platforms' => $this->accounts->platformOptions(),
            'events' => array_column(App::db()->select('SELECT DISTINCT event FROM ecommerce_seller_account_history ORDER BY event'), 'event')]);
    }

    public function settings(Request $request): Response
    {
        $defs = array_filter(SettingsService::definitions(), static fn (array $d): bool => ($d['group'] ?? '') === 'ecommerce');
        $values = [];
        foreach ($defs as $k => $d) {
            $values[$k] = App::settings()->get($k, $d['default']);
        }
        $db = App::db();
        $wf = $db->first("SELECT w.*, (SELECT COUNT(*) FROM approval_workflow_steps s WHERE s.workflow_id = w.id) AS step_count FROM approval_workflows w WHERE workflow_key = ?", [SellerAccountService::WORKFLOW]);
        $keys = ['current' => CredentialVault::keyId(), 'previous' => CredentialVault::previousKeyId(),
            'stale' => CredentialVault::configured() ? (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE status = 'active' AND key_id <> ?", [CredentialVault::keyId()]) : null,
            'stored' => (int) $db->scalar("SELECT COUNT(*) FROM ecommerce_seller_account_credentials WHERE status = 'active'")];
        return $this->view('ecommerce/sellers/settings', ['title' => 'Seller account settings', 'breadcrumbs' => ['E-commerce' => '/ecommerce', 'Seller account settings' => null],
            'defs' => $defs, 'values' => $values, 'workflow' => $wf, 'vaultProblem' => CredentialVault::problem(), 'keys' => $keys,
            'preferences' => SellerAccountService::PREFERENCES, 'connection' => SellerAccountService::CONNECTION, 'manual' => SellerAccountService::MANUAL_CONNECTION]);
    }

    public function saveSettings(Request $request): Response
    {
        $input = $request->all();
        $input['seller_require_credential_expiry'] = !empty($input['seller_require_credential_expiry']) ? '1' : '0';
        $changed = App::settings()->update($input, (int) $this->user()['id'], ['ecommerce']);
        if ($changed !== []) {
            App::activity()->log('seller_accounts.settings_changed', 'Changed seller account settings: ' . implode(', ', $changed), module: self::M, newValues: array_intersect_key($input, array_flip($changed)));
        }
        return $this->redirectRoute('ecommerce.sellers.settings')->with('success', $changed === [] ? 'Nothing changed.' : 'Seller account settings saved.');
    }

    // ---------------------------------------------------------------- internals

    /**
     * Load an account inside the user's record scope (404 outside it) and, for a level other than view,
     * check the user's access level on this account (403).
     * @return array<string, mixed>
     */
    private function find(string $id, string $level = 'view'): array
    {
        $aid = $this->intParam($id);
        SellerAccountScope::assert($this->user(), $aid);
        $a = $this->accounts->find($aid) ?? throw new HttpException(404, 'Seller account not found.');
        if ($level !== 'view' && !SellerAccountAccess::can($this->user(), $a, $level)) {
            throw new AuthorizationException(self::M . '.' . $level, $level === 'credentials'
                ? 'Credentials of this account can only be managed by users assigned to it with credential access.'
                : 'Your assignment on this seller account does not include this.');
        }
        return $a;
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: SellerCredentialService} */
    private function credential(string $id, string $cred): array
    {
        $a = $this->find($id, 'credentials');
        $svc = new SellerCredentialService(App::db());
        $c = $svc->find($this->intParam($cred));
        if ($c === null || (int) $c['seller_account_id'] !== (int) $a['id']) {
            throw new HttpException(404, 'Credential not found.');
        }
        return [$a, $c, $svc];
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: SellerDocumentService} */
    private function scopedDocument(string $id, string $doc, string $level = 'view'): array
    {
        $a = $this->find($id, $level);
        $svc = new SellerDocumentService(App::db());
        $d = $svc->find($this->intParam($doc));
        if ($d === null || (int) $d['seller_account_id'] !== (int) $a['id']) {
            throw new HttpException(404, 'Document not found.');
        }
        return [$a, $d, $svc];
    }

    private function form(?array $a, int $platform = 0): Response
    {
        return $this->view('ecommerce/sellers/form', [
            'title' => $a === null ? 'Add seller account' : 'Edit ' . $a['name'],
            'breadcrumbs' => self::CRUMB + ($a !== null ? [$a['account_code'] => route('ecommerce.sellers.show', ['id' => $a['id']])] : []) + [$a === null ? 'Add' : 'Edit' => null],
            'a' => $a, 'platforms' => $this->accounts->platformOptions(), 'platform' => $platform, 'fields' => App::fields()->accessMap($this->user(), self::M),
        ]);
    }

    /** Users who may not edit a protected field keep the stored value. @param array<string, mixed> $input @param array<string, mixed>|null $a @return array<string, mixed> */
    private function protect(array $input, ?array $a): array
    {
        foreach (['external_seller_id' => ['external_seller_id'], 'store_url' => ['store_url'], 'internal_description' => ['internal_description', 'notes']] as $field => $cols) {
            if (!App::fields()->access($this->user(), self::M, $field)->canEdit()) {
                foreach ($cols as $c) {
                    $input[$c] = $a[$c] ?? '';
                }
                if ($field === 'external_seller_id') {
                    $input['external_id_shared'] = $a['external_id_shared'] ?? 0;
                }
            }
        }
        return $input;
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $f = [];
        foreach (['q', 'status', 'connection', 'country', 'from', 'to', 'archived', 'attention'] as $k) {
            $f[$k] = mb_substr($request->string($k), 0, 100);
        }
        foreach (['from', 'to'] as $k) {
            if ($f[$k] !== '' && !\App\Core\Validator::isDate($f[$k])) {
                $f[$k] = '';
            }
        }
        foreach (['platform', 'gst', 'warehouse', 'account'] as $k) {
            $f[$k] = max(0, (int) $request->input($k, 0)) ?: '';
        }
        return $f;
    }

    /** @return list<array<string, mixed>> */
    private function gstOptions(): array
    {
        if (!can('gst_registrations.view')) {
            return [];
        }
        [$w, $p] = App::dataAccess()->constrain($this->user(), 'gst_registrations', 'g');
        return App::db()->select("SELECT g.id, g.gstin, g.legal_name, g.trade_name FROM gst_registrations g WHERE {$w} AND g.is_archived = 0 AND g.status <> 'cancelled' ORDER BY g.gstin", $p);
    }

    /** @return list<array<string, mixed>> */
    private function warehouseOptions(): array
    {
        if (!can('inventory.view')) {
            return [];
        }
        return array_values(array_filter((new WarehouseService(App::db()))->options($this->user(), true), static fn (array $w): bool => ($w['status'] ?? '') !== 'archived'));
    }

    /** @return list<array<string, mixed>> */
    private function partnerOptions(): array
    {
        if (!can('partners.view')) {
            return [];
        }
        [$w, $p] = App::dataAccess()->constrain($this->user(), 'partners', 'pa');
        return App::db()->select("SELECT pa.id, pa.partner_code, pa.name FROM partners pa WHERE {$w} AND pa.status <> 'archived' ORDER BY pa.name", $p);
    }

    private function seePartners(bool $edit = false): bool
    {
        $f = App::fields()->access($this->user(), self::M, 'partner_mappings');
        return $edit ? $f->canEdit() : $f->canView();
    }

    /** @param array<string, mixed> $a */
    private function toTab(array $a, string $tab, string $message): Response
    {
        return $this->redirectRoute('ecommerce.sellers.show', ['id' => $a['id'], 'tab' => $tab])->with('success', $message);
    }
}
