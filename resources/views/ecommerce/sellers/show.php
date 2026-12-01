<?php
/**
 * Seller account page: summary card + tabs (Overview, Configuration, GST, Business mapping, Warehouses, Credentials, Documents, Users & permissions, History).
 * @var array<string, mixed> $a @var string $tab @var array<string, string> $tabs @var array<string, mixed> $fields @var array<string, mixed> $readiness
 * @var bool $writable @var array<string, bool> $access @var bool $seeCreds @var string|null $vaultProblem @var array<string, int> $counts
 */
use App\Services\Ecommerce\SellerAccountHistory;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerAssignmentService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Support\Locale;
use App\Support\SellerView;

$aid = (int) $a['id'];
$archived = $a['account_status'] === 'archived';
$M = 'ecommerce_seller_accounts.';
$see = static fn (string $k): bool => !isset($fields[$k]) || $fields[$k]->canView();
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$tabUrl = static fn (string $t, array $q = []): string => route('ecommerce.sellers.show', ['id' => $aid, 'tab' => $t] + $q);
$canCfg = $writable && $access['configure'];
?>
<div class="row g-4">
    <div class="col-xl-4 col-xxl-3">
        <div class="card app-card profile-card">
            <?php if ($writable && can($M . 'edit') && $access['edit']): ?><div class="corner-action"><a class="btn btn-icon" href="<?= e(route('ecommerce.sellers.edit', ['id' => $aid])) ?>" aria-label="Edit seller account" title="Edit seller account"><i data-lucide="pencil" class="icon-sm"></i></a></div><?php endif; ?>
            <div class="profile-top"><span class="avatar avatar-xl platform-logo tone-blue" aria-hidden="true"><?= e(strtoupper(mb_substr(preg_replace('/[^A-Za-z0-9]/', '', (string) $a['platform_name']) ?: 'S', 0, 2))) ?></span>
                <div class="min-w-0"><h1 class="product-title"><?= e($a['display_name'] ?: $a['name']) ?></h1><div class="sub d-flex flex-wrap gap-1"><?= SellerView::status((string) $a['account_status']) ?> <?= SellerView::connection((string) $a['connection_status']) ?></div></div></div>
            <dl class="detail-stack">
                <div><dt>Code</dt><dd class="text-mono"><?= e($a['account_code']) ?></dd></div>
                <div><dt>Platform</dt><dd><?php if (can('platforms.view') && \App\Services\Ecommerce\PlatformScope::allows(auth_user(), (int) $a['platform_id'])): ?><a href="<?= e(route('ecommerce.platforms.show', ['id' => $a['platform_id']])) ?>"><?= e($a['platform_name']) ?></a><?php else: ?><?= e($a['platform_name']) ?><?php endif; ?></dd></div>
                <?php if ($a['display_name']): ?><div><dt>Account name</dt><dd><?= e($a['name']) ?></dd></div><?php endif; ?>
                <?php if ($see('external_seller_id')): ?><div><dt>External seller ID</dt><dd class="text-mono"><?= e($a['external_seller_id'] ?? '—') ?><?= (int) $a['external_id_shared'] ? ' <span class="badge badge-soft-secondary">shared</span>' : '' ?></dd></div><?php endif; ?>
                <div><dt>Store</dt><dd><?= e($a['store_name'] ?? '—') ?><?php if ($see('store_url') && $a['store_url']): ?><span class="d-block small"><a href="<?= e($a['store_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e(preg_replace('#^https?://#', '', (string) $a['store_url'])) ?></a></span><?php endif; ?></dd></div>
                <div><dt>Country · region</dt><dd><?= e(Locale::COUNTRIES[$a['country']] ?? $a['country']) ?><?= $a['region'] ? ' · ' . e($a['region']) : '' ?></dd></div>
                <div><dt>Currency · time zone</dt><dd><?= e($a['currency']) ?> · <?= e($a['time_zone']) ?></dd></div>
                <div><dt>Opened</dt><dd><?= e($a['opening_date'] ? format_date($a['opening_date']) : '—') ?></dd></div>
                <div><dt>Setup</dt><dd><?= SellerView::readiness($readiness) ?></dd></div>
                <?php if ($a['status_reason']): ?><div><dt>Status note</dt><dd><?= e($a['status_reason']) ?></dd></div><?php endif; ?>
            </dl>
            <div class="profile-actions">
                <?php if (in_array($a['account_status'], ['under_setup', 'inactive'], true) && can($M . 'activate')): $missing = array_keys(array_filter($readiness['required'], static fn (bool $ok): bool => !$ok)); ?>
                    <form method="post" action="<?= e(route('ecommerce.sellers.activate', ['id' => $aid])) ?>" class="w-100"><?= csrf_field() ?>
                        <button class="btn btn-light w-100" type="submit" <?= $missing !== [] ? 'disabled title="Complete: ' . e(implode(', ', $missing)) . '"' : '' ?>><i data-lucide="circle-play"></i>Activate</button></form>
                <?php endif; ?>
                <?php if (in_array($a['account_status'], ['active', 'under_setup'], true) && can($M . 'deactivate')): ?>
                    <details class="inline-edit w-100"><summary class="btn btn-light w-100"><i data-lucide="circle-pause"></i>Deactivate</summary>
                        <form method="post" action="<?= e(route('ecommerce.sellers.deactivate', ['id' => $aid])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                            <p class="small text-secondary mb-2">Deactivating deletes nothing. Mappings, credentials and history are kept.</p>
                            <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Deactivate account</button></form></details>
                <?php endif; ?>
                <?php if (!$archived && can($M . 'archive')): $check = $archiveCheck ?? null; ?>
                    <details class="inline-edit w-100"><summary class="btn btn-light w-100 text-danger"><i data-lucide="archive"></i>Archive</summary>
                        <form method="post" action="<?= e(route('ecommerce.sellers.archive', ['id' => $aid])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                            <p class="small text-secondary mb-2">An archived account is read-only and its credentials are revoked and erased. It is never deleted and can be restored.</p>
                            <?php if (!empty($check['blockers'])): ?><div class="alert alert-danger small py-2 mb-2">Cannot archive: <?= e(implode('; ', $check['blockers'])) ?>.</div><?php endif; ?>
                            <?php if (!empty($check['warnings'])): ?><div class="alert alert-warning small py-2 mb-2"><b>Still linked:</b><ul class="mb-0 ps-3"><?php foreach ($check['warnings'] as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul></div>
                                <div class="form-check small mb-2"><input class="form-check-input" type="checkbox" id="arc-confirm" name="confirm" value="1" required><label class="form-check-label" for="arc-confirm">I understand — archive anyway</label></div><?php endif; ?>
                            <?php if (!isset($check)): ?><p class="small text-secondary">Open the Overview tab to see what is still linked.</p><?php endif; ?>
                            <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><?= $err('confirm') ?>
                            <button class="btn btn-sm btn-outline-danger w-100" type="submit">Archive account</button></form></details>
                <?php endif; ?>
                <?php if ($archived && can($M . 'archive')): ?>
                    <form method="post" action="<?= e(route('ecommerce.sellers.restore', ['id' => $aid])) ?>" class="w-100"><?= csrf_field() ?><button class="btn btn-light w-100" type="submit"><i data-lucide="archive-restore"></i>Restore</button></form>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8 col-xxl-9 min-w-0">
        <?php if ($archived): ?><div class="alert alert-secondary small"><i data-lucide="archive" class="icon-sm"></i> Archived<?= $a['status_reason'] ? ': ' . e($a['status_reason']) : '' ?>. The account, its mappings and history are read-only; its credentials were erased.</div><?php endif; ?>
        <?php if ($a['account_status'] === 'pending_approval'): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Activation is waiting for approval<?= !empty($pending) ? ' (' . e($pending['title']) . ')' : '' ?>.<?php if ($a['approval_request_id']): ?> <a href="<?= e(route('approvals.show', ['id' => $a['approval_request_id']])) ?>">Open the request</a><?php endif; ?></div><?php endif; ?>
        <?php if ($a['account_status'] === 'inactive'): ?><div class="alert alert-warning small"><i data-lucide="circle-pause" class="icon-sm"></i> Inactive<?= $a['status_reason'] ? ': ' . e($a['status_reason']) : '' ?>. It can still be configured; activate it to use it again.</div><?php endif; ?>
        <?php if ($a['account_status'] === 'under_setup'): ?><div class="alert alert-info small"><i data-lucide="settings-2" class="icon-sm"></i> Under setup — complete the checklist on the Overview tab, then activate the account.</div><?php endif; ?>
        <div class="card app-card tabs-card">
            <ul class="nav app-tabs" role="tablist">
                <?php foreach ($tabs as $key => $label): $n = ['gst' => $counts['gst'], 'business' => $counts['business'], 'warehouses' => $counts['warehouses'], 'credentials' => $counts['credentials'], 'documents' => $counts['documents'], 'users' => $counts['users']][$key] ?? null; ?>
                    <li class="nav-item"><a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="<?= e($tabUrl($key)) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?><?= $n ? ' <span class="tab-count">' . (int) $n . '</span>' : '' ?></a></li>
                <?php endforeach; ?>
            </ul>
            <div class="tab-body">
<?php if ($tab === 'overview'): ?>
    <div class="row g-4">
        <div class="col-lg-7">
            <dl class="detail-grid mb-4">
                <div><dt>Display name</dt><dd><?= e($a['display_name'] ?? '—') ?></dd></div>
                <div><dt>Default GST registration</dt><dd class="text-mono"><?= e($a['default_gstin'] ?? '—') ?></dd></div>
                <div><dt>Default warehouse</dt><dd><?= $a['default_warehouse_name'] ? e($a['default_warehouse_code'] . ' · ' . $a['default_warehouse_name']) : '—' ?></dd></div>
                <div><dt>Business currency</dt><dd><?= e($a['business_currency']) ?></dd></div>
                <div><dt>Order prefix</dt><dd class="text-mono"><?= e($a['order_prefix'] ?: '—') ?></dd></div>
                <div><dt>Invoice prefix</dt><dd class="text-mono"><?= e($a['invoice_prefix'] ?: '—') ?></dd></div>
                <div><dt>Connection</dt><dd><?= SellerView::connection((string) $a['connection_status']) ?><?= $a['connection_reason'] ? '<span class="d-block small text-secondary">' . e($a['connection_reason']) . '</span>' : '' ?></dd></div>
                <div><dt>Last changed</dt><dd class="small"><?= e(format_datetime($a['updated_at'])) ?><?= $a['updated_by_name'] ? ' · ' . e($a['updated_by_name']) : '' ?></dd></div>
                <div><dt>Added</dt><dd class="small"><?= e(format_datetime($a['created_at'])) ?><?= $a['created_by_name'] ? ' · ' . e($a['created_by_name']) : '' ?></dd></div>
            </dl>
            <?php if ($see('internal_description') && ($a['internal_description'] || $a['notes'])): ?>
                <?php if ($a['internal_description']): ?><h2 class="h6">Internal description</h2><p class="small"><?= nl2br(e($a['internal_description'])) ?></p><?php endif; ?>
                <?php if ($a['notes']): ?><h2 class="h6">Notes</h2><p class="small"><?= nl2br(e($a['notes'])) ?></p><?php endif; ?>
            <?php endif; ?>
            <h2 class="h6">Preferences</h2>
            <dl class="detail-grid mb-0"><?php foreach (SellerAccountService::PREFERENCES as $key => [$label, $options, , $note]): ?><div><dt><?= e($label) ?></dt><dd><?= e($options[$preferences[$key]] ?? $preferences[$key]) ?><span class="d-block small text-secondary"><?= e($note) ?></span></dd></div><?php endforeach; ?></dl>
        </div>
        <div class="col-lg-5">
            <div class="card app-card bg-fill mb-4"><div class="card-body">
                <h2 class="h6">Setup checklist</h2>
                <p class="small text-secondary mb-2">Required to activate</p>
                <ul class="readiness-list mb-3"><?php foreach ($readiness['required'] as $k => $ok): ?><li class="<?= $ok ? 'ok' : 'todo' ?>"><i data-lucide="<?= $ok ? 'circle-check' : 'circle' ?>" class="icon-sm"></i><?= e(ucfirst($k)) ?></li><?php endforeach; ?></ul>
                <p class="small text-secondary mb-2">Recommended</p>
                <ul class="readiness-list"><?php foreach ($readiness['recommended'] as $k => $ok): ?><li class="<?= $ok ? 'ok' : 'todo' ?>"><i data-lucide="<?= $ok ? 'circle-check' : 'circle' ?>" class="icon-sm"></i><?= e(ucfirst($k)) ?></li><?php endforeach; ?></ul>
            </div></div>
            <?php if (can($M . 'view_history')): ?><h2 class="h6">Recent changes</h2>
                <?php if ($recent === []): ?><p class="small text-secondary">No changes yet.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($recent as $h): ?>
                    <li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div><?= e(SellerAccountHistory::label($h['event'])) ?></div><div class="small text-secondary"><?= e($h['actor_name'] ?? 'System') ?> · <?= e(time_ago($h['created_at'])) ?></div></div></li>
                <?php endforeach; ?></ul><?php endif; ?><?php endif; ?>
        </div>
    </div>

<?php elseif ($tab === 'configuration'): $dis = $canCfg && can($M . 'manage_settings') ? '' : ' disabled'; ?>
    <form method="post" action="<?= e(route('ecommerce.sellers.configure', ['id' => $aid])) ?>" data-loading class="mb-4"><?= csrf_field() ?>
        <h2 class="h6">Account configuration</h2>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label" for="c-disp">Account display name</label><input class="form-control<?= invalid('display_name') ?>" id="c-disp" name="display_name" value="<?= e((string) old('display_name', $a['display_name'] ?? '')) ?>" maxlength="150" placeholder="<?= e($a['name']) ?>"<?= $dis ?>><?= $err('display_name') ?></div>
            <div class="col-md-3"><label class="form-label" for="c-cur">Default currency</label><select class="form-select<?= invalid('currency') ?>" id="c-cur" name="currency"<?= $dis ?>><?php foreach (Locale::CURRENCIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $a['currency'] === $k ? 'selected' : '' ?>><?= e($k) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label" for="c-tz">Time zone</label><select class="form-select<?= invalid('time_zone') ?>" id="c-tz" name="time_zone"<?= $dis ?>><?php foreach ($zones as $z): ?><option value="<?= e($z) ?>" <?= $a['time_zone'] === $z ? 'selected' : '' ?>><?= e($z) ?></option><?php endforeach; ?></select><?= $err('time_zone') ?></div>
            <div class="col-md-6"><label class="form-label" for="c-gst">Default GST registration</label><select class="form-select<?= invalid('default_gst_registration_id') ?>" id="c-gst" name="default_gst_registration_id"<?= $dis ?>><option value="">None</option>
                <?php foreach ($gstChoices as $m): ?><option value="<?= (int) $m['target_id'] ?>" <?= (int) $a['default_gst_registration_id'] === (int) $m['target_id'] ? 'selected' : '' ?>><?= e($m['target_code'] . ' — ' . $m['target_name']) ?></option><?php endforeach; ?></select>
                <div class="form-text">One of the GST registrations linked on the GST tab.</div><?= $err('default_gst_registration_id') ?></div>
            <div class="col-md-6"><label class="form-label" for="c-wh">Default inventory warehouse</label><select class="form-select<?= invalid('default_warehouse_id') ?>" id="c-wh" name="default_warehouse_id"<?= $dis ?>><option value="">None</option>
                <?php foreach ($warehouseChoices as $m): ?><option value="<?= (int) $m['target_id'] ?>" <?= (int) $a['default_warehouse_id'] === (int) $m['target_id'] ? 'selected' : '' ?>><?= e($m['target_code'] . ' · ' . $m['target_name']) ?></option><?php endforeach; ?></select>
                <div class="form-text">One of the warehouses linked on the Warehouses tab.</div><?= $err('default_warehouse_id') ?></div>
            <div class="col-md-3"><label class="form-label" for="c-op">Order reference prefix</label><input class="form-control text-uppercase text-mono<?= invalid('order_prefix') ?>" id="c-op" name="order_prefix" value="<?= e((string) old('order_prefix', $a['order_prefix'] ?? '')) ?>" maxlength="12" placeholder="e.g. AMZ1-"<?= $dis ?>><?= $err('order_prefix') ?></div>
            <div class="col-md-3"><label class="form-label" for="c-ip">Invoice reference prefix</label><input class="form-control text-uppercase text-mono<?= invalid('invoice_prefix') ?>" id="c-ip" name="invoice_prefix" value="<?= e((string) old('invoice_prefix', $a['invoice_prefix'] ?? '')) ?>" maxlength="12" placeholder="e.g. INV/AMZ1/"<?= $dis ?>><?= $err('invoice_prefix') ?></div>
            <div class="col-md-6 form-text align-self-end">Prefixes are reserved for this account's orders and invoices from Phase 9 and must be unique.</div>
        </div>
        <h2 class="h6 mt-4">Preferences</h2>
        <div class="row g-3">
            <?php foreach (SellerAccountService::PREFERENCES as $key => [$label, $options, , $note]): ?>
                <div class="col-md-6"><label class="form-label" for="pref-<?= e($key) ?>"><?= e($label) ?></label><select class="form-select" id="pref-<?= e($key) ?>" name="pref[<?= e($key) ?>]"<?= $dis ?>><?php foreach ($options as $k => $l): ?><option value="<?= e($k) ?>" <?= $preferences[$key] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
                    <div class="form-text"><?= e($note) ?></div><?= $err('pref.' . $key) ?></div>
            <?php endforeach; ?>
        </div>
        <?php if ($dis === ''): ?><div class="mt-3"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save configuration</button></div><?php endif; ?>
    </form>

    <h2 class="h6">Connection status</h2>
    <p class="small text-secondary">Current: <?= SellerView::connection((string) $a['connection_status']) ?><?= $a['connection_changed_at'] ? ' since ' . e(format_datetime($a['connection_changed_at'])) : '' ?><?= $a['connection_reason'] ? ' — ' . e($a['connection_reason']) : '' ?>.
        “Connected” and “Authentication failed” are only set by a verified marketplace connection (Phase 8C). “Credentials expired” follows the credential expiry dates automatically.</p>
    <?php if ($dis === ''): ?>
    <form method="post" action="<?= e(route('ecommerce.sellers.connection', ['id' => $aid])) ?>" class="row g-2 align-items-end" data-loading><?= csrf_field() ?>
        <div class="col-md-4"><label class="form-label small" for="cn-st">Set to</label><select class="form-select<?= invalid('connection_status') ?>" id="cn-st" name="connection_status"><?php foreach (SellerAccountService::MANUAL_CONNECTION as $k): ?><option value="<?= e($k) ?>" <?= $a['connection_status'] === $k ? 'selected' : '' ?>><?= e(SellerAccountService::CONNECTION[$k]) ?></option><?php endforeach; ?></select><?= $err('connection_status') ?></div>
        <div class="col-md-6"><label class="form-label small" for="cn-r">Reason</label><input class="form-control<?= invalid('reason') ?>" id="cn-r" name="reason" maxlength="255" placeholder="Required for disconnected, suspended and disabled"><?= $err('reason') ?></div>
        <div class="col-md-2"><button class="btn btn-light w-100" type="submit">Save</button></div>
    </form>
    <?php endif; ?>

<?php elseif ($tab === 'gst'): ?>
    <?= $view->partial('products/_dated', ['mappings' => $mappings, 'options' => $gstOptions, 'canManage' => $canCfg && can($M . 'manage_gst_mappings') && $gstOptions !== [],
        'addUrl' => route('ecommerce.sellers.mappings.store', ['id' => $aid, 'kind' => 'gst']), 'endUrl' => static fn (int $m): string => route('ecommerce.sellers.mappings.end', ['id' => $aid, 'kind' => 'gst', 'mapping' => $m]),
        'field' => 'gst_registration_id', 'label' => 'GST registration', 'targetRoute' => can('gst_registrations.view') ? 'gst.show' : null,
        'intro' => 'GST registrations this seller account invoices under — one per state where it sells or stores stock. An account can use several, and one registration can serve several accounts. Choose the default on the Configuration tab.',
        'empty' => 'No GST registration is linked to this seller account.']) ?>

<?php elseif ($tab === 'business'): $canBiz = $canCfg && can($M . 'manage_business_mappings'); ?>
    <form method="post" action="<?= e(route('ecommerce.sellers.currency', ['id' => $aid])) ?>" class="row g-2 align-items-end mb-4" data-loading><?= csrf_field() ?>
        <div class="col-md-5"><label class="form-label" for="b-cur">Default business currency</label><select class="form-select<?= invalid('business_currency') ?>" id="b-cur" name="business_currency"<?= $canBiz ? '' : ' disabled' ?>><?php foreach (Locale::CURRENCIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $a['business_currency'] === $k ? 'selected' : '' ?>><?= e($k . ' — ' . $l) ?></option><?php endforeach; ?></select>
            <div class="form-text">The currency the business records this account in.</div></div>
        <?php if ($canBiz): ?><div class="col-md-2"><button class="btn btn-light" type="submit">Save</button></div><?php endif; ?>
    </form>
    <h2 class="h6">Business activities</h2>
    <?= $view->partial('products/_dated', ['mappings' => $activities, 'options' => $activityOptions, 'canManage' => $canBiz,
        'addUrl' => route('ecommerce.sellers.mappings.store', ['id' => $aid, 'kind' => 'activities']), 'endUrl' => static fn (int $m): string => route('ecommerce.sellers.mappings.end', ['id' => $aid, 'kind' => 'activities', 'mapping' => $m]),
        'field' => 'business_activity_id', 'label' => 'Business activity', 'targetRoute' => null,
        'intro' => 'Business activities (lines of business) this account sells for.', 'empty' => 'No business activity is linked.']) ?>
    <h2 class="h6 mt-4">Partners</h2>
    <?php if ($partners === null): ?><p class="small text-secondary">Partner mappings are hidden by your field permissions.</p><?php else: ?>
    <?= $view->partial('products/_dated', ['mappings' => $partners, 'options' => $partnerOptions, 'canManage' => $canBiz && $partnerOptions !== [],
        'addUrl' => route('ecommerce.sellers.mappings.store', ['id' => $aid, 'kind' => 'partners']), 'endUrl' => static fn (int $m): string => route('ecommerce.sellers.mappings.end', ['id' => $aid, 'kind' => 'partners', 'mapping' => $m]),
        'field' => 'partner_id', 'label' => 'Partner', 'targetRoute' => can('partners.view') ? 'partners.show' : null,
        'intro' => 'Partners who operate this account. One partner may run several accounts and GST registrations. This is a scope only — it creates no ownership, capital or profit-sharing rights.', 'empty' => 'No partner is linked.']) ?>
    <?php endif; ?>

<?php elseif ($tab === 'warehouses'): ?>
    <?= $view->partial('products/_dated', ['mappings' => $mappings, 'options' => $warehouseOptions, 'canManage' => $canCfg && can($M . 'manage_warehouse_mappings') && $warehouseOptions !== [],
        'addUrl' => route('ecommerce.sellers.mappings.store', ['id' => $aid, 'kind' => 'warehouses']), 'endUrl' => static fn (int $m): string => route('ecommerce.sellers.mappings.end', ['id' => $aid, 'kind' => 'warehouses', 'mapping' => $m]),
        'field' => 'warehouse_id', 'label' => 'Warehouse', 'targetRoute' => can('inventory.view') ? 'inventory.warehouses.show' : null,
        'intro' => 'Warehouses that hold stock for or dispatch orders of this account, including marketplace fulfilment centres. Choose the default inventory warehouse on the Configuration tab. Stock is not synchronised with the platform.',
        'empty' => can('inventory.view') ? 'No warehouse is linked to this seller account.' : 'No warehouse is linked. You need Inventory access to choose warehouses.']) ?>

<?php elseif ($tab === 'credentials'): $canAdd = $writable && $access['credentials'] && can($M . 'manage_credentials') && $vaultProblem === null; ?>
    <div class="alert alert-secondary small d-flex gap-2"><i data-lucide="shield-check" class="icon-sm flex-shrink-0 mt-1"></i><div>Credentials are encrypted with AES-256-GCM using a key kept outside the database, and are <b>never shown again</b> after saving — only a masked hint. They are prepared for the marketplace integrations of Phase 8C; nothing connects to a marketplace or checks them yet.
        Never store marketplace login passwords, PINs, OTPs or banking logins — use the API / OAuth credentials the marketplace issues.</div></div>
    <?php if ($vaultProblem !== null): ?><div class="alert alert-warning small"><i data-lucide="key-round" class="icon-sm"></i> <?= e($vaultProblem) ?></div><?php endif; ?>
    <?php if (!$seeCreds): ?><p class="text-secondary small mb-0">You are not allowed to see this account's credentials.</p>
    <?php else: ?>
    <?php if (!$access['credentials'] && !$archived): ?><p class="small text-secondary">You can see masked credentials. Managing them needs an assignment on this account with credential access.</p><?php endif; ?>
    <?php if ($canAdd): ?>
    <form class="card app-card bg-fill mb-4" method="post" action="<?= e(route('ecommerce.sellers.credentials.store', ['id' => $aid])) ?>" autocomplete="off" data-loading><div class="card-body row g-2 align-items-end"><?= csrf_field() ?>
        <div class="col-md-3"><label class="form-label small" for="cr-type">Type <span class="text-danger">*</span></label><select class="form-select<?= invalid('credential_type') ?>" id="cr-type" name="credential_type" required><?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>" <?= old('credential_type') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $err('credential_type') ?></div>
        <div class="col-md-3"><label class="form-label small" for="cr-label">Label</label><input class="form-control<?= invalid('label') ?>" id="cr-label" name="label" maxlength="100" value="<?= e((string) old('label')) ?>" placeholder="e.g. SP-API production"><?= $err('label') ?></div>
        <div class="col-md-4"><label class="form-label small" for="cr-val">Value <span class="text-danger">*</span></label><input class="form-control text-mono<?= invalid('secret_value') ?>" type="password" id="cr-val" name="secret_value" required maxlength="4096" autocomplete="new-password" spellcheck="false"><?= $err('secret_value') ?></div>
        <div class="col-md-2"><label class="form-label small" for="cr-exp">Expires</label><input class="form-control<?= invalid('expires_at') ?>" type="date" id="cr-exp" name="expires_at" min="<?= e(\App\Support\BusinessDate::today()) ?>"><?= $err('expires_at') ?></div>
        <div class="col-12 d-flex justify-content-between align-items-center"><span class="form-text">The value is encrypted on save and cannot be viewed afterwards. To change it later, rotate it.</span><button class="btn btn-primary" type="submit"><i data-lucide="lock" class="icon-sm"></i>Encrypt &amp; save</button></div>
    </div></form>
    <?php endif; ?>
    <div class="d-flex justify-content-end mb-2"><a class="small" href="<?= e($tabUrl('credentials', $showArchived ? [] : ['archived' => 1])) ?>"><?= $showArchived ? 'Hide rotated and revoked' : 'Show rotated and revoked versions' ?></a></div>
    <?php if ($credentials === []): ?><?= $view->partial('partials/empty', ['icon' => 'key-round', 'text' => 'No credentials stored.']) ?><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Credential</th><th>Stored value</th><th>Expires</th><th>Status</th><th class="text-end">Actions</th></tr></thead><tbody>
        <?php foreach ($credentials as $c): $active = $c['status'] === 'active'; $editing = $editCred !== null && (int) $editCred['id'] === (int) $c['id']; ?><tr class="<?= $active ? '' : 'text-secondary' ?>">
            <td data-label="Credential"><b><?= e($types[$c['credential_type']] ?? $c['credential_type']) ?></b><span class="d-block small"><?= e($c['label']) ?></span><span class="d-block small text-secondary">Saved by <?= e($c['created_by_name'] ?? '—') ?> · <?= e(format_date(substr((string) $c['created_at'], 0, 10))) ?></span></td>
            <td data-label="Stored value"><span class="text-mono"><?= e($c['masked_hint']) ?></span><span class="d-block small text-secondary">v<?= (int) $c['version'] ?> · <?= (int) $c['secret_length'] ?> chars</span></td>
            <td data-label="Expires"><?= SellerView::expiry($c['expires_at']) ?></td>
            <td data-label="Status"><?= SellerView::pill($c['status'], ucfirst($c['status'])) ?><?= !$active && $c['status_reason'] ? '<span class="d-block small">' . e($c['status_reason']) . '</span>' : '' ?></td>
            <td data-label="Actions" class="text-end text-nowrap"><?php if ($active && $writable && $access['credentials']): ?>
                <?php if (can($M . 'manage_credentials')): ?><a class="btn btn-sm btn-icon" href="<?= e($tabUrl('credentials', ['edit' => $c['id']])) ?>" title="Edit label or expiry" aria-label="Edit details of <?= e($c['label']) ?>"><i data-lucide="pencil" class="icon-sm"></i></a><?php endif; ?>
                <?php if (can($M . 'rotate_credentials') && $vaultProblem === null): ?><a class="btn btn-sm btn-icon" href="<?= e(route('ecommerce.sellers.credentials.rotate', ['id' => $aid, 'cred' => $c['id']])) ?>" title="Rotate" aria-label="Rotate <?= e($c['label']) ?>"><i data-lucide="refresh-cw" class="icon-sm"></i></a><?php endif; ?>
                <?php if (can($M . 'delete_credentials')): ?><details class="inline-edit d-inline-block text-start"><summary class="btn btn-sm btn-icon text-danger" title="Revoke" aria-label="Revoke <?= e($c['label']) ?>"><i data-lucide="trash-2" class="icon-sm"></i></summary>
                    <form method="post" action="<?= e(route('ecommerce.sellers.credentials.revoke', ['id' => $aid, 'cred' => $c['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                        <p class="small text-secondary mb-2">The encrypted value is erased for good. Revoke it at the marketplace as well.</p>
                        <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Revoke credential</button></form></details><?php endif; ?>
            <?php endif; ?></td></tr>
            <?php if ($editing): ?><tr><td colspan="5"><form class="row g-2 align-items-end" method="post" action="<?= e(route('ecommerce.sellers.credentials.update', ['id' => $aid, 'cred' => $c['id']])) ?>" data-loading><?= csrf_field() ?>
                <div class="col-md-5"><label class="form-label small" for="ce-label">Label</label><input class="form-control form-control-sm<?= invalid('label') ?>" id="ce-label" name="label" maxlength="100" value="<?= e($c['label']) ?>"><?= $err('label') ?></div>
                <div class="col-md-3"><label class="form-label small" for="ce-exp">Expires</label><input class="form-control form-control-sm<?= invalid('expires_at') ?>" type="date" id="ce-exp" name="expires_at" value="<?= e((string) $c['expires_at']) ?>"><?= $err('expires_at') ?></div>
                <div class="col-md-4 d-flex gap-2"><button class="btn btn-sm btn-primary" type="submit">Save details</button><a class="btn btn-sm btn-light" href="<?= e($tabUrl('credentials')) ?>">Cancel</a></div>
                <div class="col-12 form-text">The value itself can only be replaced by rotating.</div></form></td></tr><?php endif; ?>
        <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php endif; ?>

<?php elseif ($tab === 'documents'): $canUp = $writable && $access['documents'] && can($M . 'manage_documents'); ?>
    <?php if ($canUp): ?>
    <form class="row g-2 align-items-end mb-3" method="post" action="<?= e(route('ecommerce.sellers.documents.store', ['id' => $aid])) ?>" enctype="multipart/form-data" data-loading><?= csrf_field() ?>
        <div class="col-md-4"><label class="form-label small" for="d-title">Title <span class="text-danger">*</span></label><input class="form-control form-control-sm<?= invalid('title') ?>" id="d-title" name="title" maxlength="150" required><?= $err('title') ?></div>
        <div class="col-md-3"><label class="form-label small" for="d-type">Type</label><select class="form-select form-select-sm" id="d-type" name="document_type"><?php foreach ($types as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-5"><label class="form-label small" for="d-file">File <span class="text-danger">*</span></label><input class="form-control form-control-sm<?= invalid('file') ?>" type="file" id="d-file" name="file" required><?= $err('file') ?></div>
        <div class="col-md-10"><input class="form-control form-control-sm" name="description" maxlength="500" placeholder="Description (optional)" aria-label="Description"></div>
        <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i data-lucide="upload" class="icon-sm"></i>Upload</button></div>
        <div class="col-12 form-text">PDF, images, Office documents, CSV or text, up to 10 MB. Files are stored privately and checked by content. Never upload password lists or API keys.</div>
    </form>
    <?php endif; ?>
    <div class="d-flex justify-content-end mb-2"><a class="small" href="<?= e($tabUrl('documents', $showArchived ? [] : ['archived' => 1])) ?>"><?= $showArchived ? 'Hide archived' : 'Show archived' ?></a></div>
    <?php if (!can($M . 'download_documents') && !can($M . 'manage_documents')): ?><p class="text-secondary small mb-0">You do not have access to documents.</p>
    <?php elseif ($documents === []): ?><?= $view->partial('partials/empty', ['icon' => 'file-text', 'text' => 'No documents.']) ?>
    <?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Document</th><th>Type</th><th>Uploaded</th><th class="text-end">Actions</th></tr></thead><tbody>
        <?php foreach ($documents as $d): ?><tr class="<?= $d['status'] !== 'active' ? 'text-secondary' : '' ?>">
            <td data-label="Document"><b><?= e($d['title']) ?></b><span class="d-block small text-secondary text-break"><?= e($d['original_name']) ?> · <?= e(number_format(((int) $d['size_bytes']) / 1024, 1)) ?> KB<?= $d['status'] !== 'active' ? ' · archived' . ($d['archive_reason'] ? ': ' . e($d['archive_reason']) : '') : '' ?></span><?= $d['description'] ? '<span class="d-block small">' . e($d['description']) . '</span>' : '' ?></td>
            <td data-label="Type"><?= e($types[$d['document_type']] ?? $d['document_type']) ?></td>
            <td data-label="Uploaded" class="small"><?= e($d['uploaded_by_name'] ?? '—') ?><span class="d-block text-secondary"><?= e(format_datetime($d['created_at'])) ?></span></td>
            <td data-label="Actions" class="text-end text-nowrap">
                <?php if (can($M . 'download_documents')): ?><a class="btn btn-sm btn-icon" href="<?= e(route('ecommerce.sellers.documents.show', ['id' => $aid, 'doc' => $d['id'], 'inline' => 1])) ?>" target="_blank" rel="noopener" title="View" aria-label="View <?= e($d['title']) ?>"><i data-lucide="eye" class="icon-sm"></i></a>
                    <a class="btn btn-sm btn-icon" href="<?= e(route('ecommerce.sellers.documents.show', ['id' => $aid, 'doc' => $d['id']])) ?>" title="Download" aria-label="Download <?= e($d['title']) ?>"><i data-lucide="download" class="icon-sm"></i></a><?php endif; ?>
                <?php if ($d['status'] === 'active' && $canUp): ?><details class="inline-edit d-inline-block text-start"><summary class="btn btn-sm btn-icon text-danger" title="Archive" aria-label="Archive document"><i data-lucide="archive" class="icon-sm"></i></summary>
                    <form method="post" action="<?= e(route('ecommerce.sellers.documents.archive', ['id' => $aid, 'doc' => $d['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                        <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Archive document</button></form></details><?php endif; ?>
            </td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>

<?php elseif ($tab === 'users'): $manage = can($M . 'manage_users'); $labels = SellerAssignmentService::LEVEL_LABELS; ?>
    <p class="small text-secondary">Users assigned here see this account even when their role only allows <b>assigned</b> seller accounts. The access levels narrow what they can do on it; they still need the matching permission from their role. Credentials can only be managed by users given credential access here (and Super Admins).</p>
    <?php if (!$manage): ?>
        <div class="card app-card bg-fill"><div class="card-body small"><h2 class="h6">Your access on this account</h2>
            <?php if ($mine === null): ?><p class="mb-0">You see this account through your role (not an assignment)<?= $access['credentials'] ? '' : '; credentials need an assignment with credential access' ?>.</p>
            <?php else: ?><ul class="mb-0 ps-3"><li>View</li><?php foreach ($labels as $col => $l): if ((int) $mine[$col]): ?><li><?= e($l) ?></li><?php endif; endforeach; ?></ul><?php endif; ?></div></div>
    <?php else: ?>
    <?php if ($writable && $candidates !== []): ?>
    <form class="card app-card bg-fill mb-4" method="post" action="<?= e(route('ecommerce.sellers.users.save', ['id' => $aid])) ?>" data-loading><div class="card-body row g-2 align-items-end"><?= csrf_field() ?>
        <div class="col-md-4"><label class="form-label small" for="u-user">User <span class="text-danger">*</span></label><select class="form-select<?= invalid('user_id') ?>" id="u-user" name="user_id" required><option value="">Choose…</option><?php foreach ($candidates as $u): ?><option value="<?= (int) $u['id'] ?>"><?= e($u['name'] . ' — ' . $u['email']) ?></option><?php endforeach; ?></select><?= $err('user_id') ?></div>
        <div class="col-md-8"><span class="form-label small d-block">Access (view is always included)</span><div class="d-flex flex-wrap gap-3">
            <?php foreach ($labels as $col => $l): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="u-<?= e($col) ?>" name="<?= e($col) ?>" value="1"><label class="form-check-label small" for="u-<?= e($col) ?>"><?= e($l) ?></label></div><?php endforeach; ?></div></div>
        <div class="col-md-9"><input class="form-control" name="notes" maxlength="255" placeholder="Notes (optional)" aria-label="Notes"></div>
        <div class="col-md-3"><button class="btn btn-primary w-100" type="submit"><i data-lucide="user-plus" class="icon-sm"></i>Assign user</button></div>
    </div></form>
    <?php endif; ?>
    <?php if ($assignments === []): ?><?= $view->partial('partials/empty', ['icon' => 'users', 'text' => 'No users are assigned to this account. Super Admins and users who see all seller accounts still have access.']) ?><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>User</th><th>Access</th><th class="text-end">Actions</th></tr></thead><tbody>
        <?php foreach ($assignments as $u): $editing = $editUser === (int) $u['user_id'] && empty($u['from_control_center']); ?><tr>
            <td data-label="User"><b><?= e($u['user_name']) ?></b><span class="d-block small text-secondary"><?= e($u['email']) ?></span><?= $u['notes'] ? '<span class="d-block small">' . e($u['notes']) . '</span>' : '' ?></td>
            <td data-label="Access"><div class="d-flex flex-wrap gap-1"><span class="badge rounded-pill badge-soft-secondary">View</span><?php foreach ($labels as $col => $l): if ((int) $u[$col]): ?><span class="badge rounded-pill badge-soft-<?= $col === 'can_manage_credentials' ? 'danger' : 'info' ?>"><?= e($l) ?></span><?php endif; endforeach; ?></div></td>
            <td data-label="Actions" class="text-end text-nowrap"><?php if ($writable && empty($u['from_control_center'])): ?><a class="btn btn-sm btn-icon" href="<?= e($tabUrl('users', ['user' => $u['user_id']])) ?>" title="Change access" aria-label="Change access of <?= e($u['user_name']) ?>"><i data-lucide="pencil" class="icon-sm"></i></a><?php endif; ?>
                <details class="inline-edit d-inline-block text-start"><summary class="btn btn-sm btn-icon text-danger" title="Remove" aria-label="Remove <?= e($u['user_name']) ?>"><i data-lucide="user-minus" class="icon-sm"></i></summary>
                    <form method="post" action="<?= e(route('ecommerce.sellers.users.remove', ['id' => $aid, 'user' => $u['user_id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                        <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (optional)" maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Remove access</button></form></details></td></tr>
            <?php if ($editing): ?><tr><td colspan="3"><form class="d-flex flex-wrap gap-3 align-items-center" method="post" action="<?= e(route('ecommerce.sellers.users.save', ['id' => $aid])) ?>"><?= csrf_field() ?><input type="hidden" name="user_id" value="<?= (int) $u['user_id'] ?>">
                <?php foreach ($labels as $col => $l): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="ue-<?= e($col) ?>" name="<?= e($col) ?>" value="1" <?= (int) $u[$col] ? 'checked' : '' ?>><label class="form-check-label small" for="ue-<?= e($col) ?>"><?= e($l) ?></label></div><?php endforeach; ?>
                <input class="form-control form-control-sm w-auto" name="notes" maxlength="255" value="<?= e((string) $u['notes']) ?>" aria-label="Notes"><button class="btn btn-sm btn-primary" type="submit">Save access</button><a class="btn btn-sm btn-light" href="<?= e($tabUrl('users')) ?>">Cancel</a></form></td></tr><?php endif; ?>
        <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
    <?php endif; ?>

<?php elseif ($tab === 'history'): ?>
    <?= $view->partial('ecommerce/sellers/_history', ['history' => $history, 'showAccount' => false, 'seePartners' => ($fields['partner_mappings'] ?? null)?->canView() !== false]) ?>
    <?php if ($audit !== []): ?><h2 class="h6 mt-4">Audit log</h2><div class="table-responsive"><table class="table app-table table-sm mb-0 table-stack"><thead><tr><th>Action</th><th>By</th><th>When</th></tr></thead><tbody>
        <?php foreach ($audit as $l): ?><tr><td data-label="Action"><?= e($l['description']) ?></td><td data-label="By"><?= e($l['user_name'] ?? 'System') ?></td><td data-label="When" class="small text-nowrap"><?= e(format_datetime($l['created_at'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
<?php endif; ?>
            </div>
        </div>
    </div>
</div>
