<?php
/**
 * Seller account dashboard: figures from the account master only — no orders, sales or revenue.
 * @var array<string, mixed> $d @var array<string, mixed> $f @var list<array<string, mixed>> $platforms @var string|null $vaultProblem
 */
use App\Services\Ecommerce\SellerAccountHistory;
use App\Services\Ecommerce\SellerAccountService;
use App\Services\Ecommerce\SellerCredentialService;
use App\Support\SellerView;

$t = $d['totals'];
$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$filtered = array_filter($f) !== [];
$list = static fn (array $q = []): string => route('ecommerce.sellers.index', $q);
$tiles = [
    ['Total accounts', $t['total'], 'user-round', 'tone-blue', $list(['archived' => 'with']), 'Including archived'],
    ['Active', $t['active'], 'circle-check', 'tone-green', $list(['status' => 'active']), null],
    ['Inactive', $t['inactive'], 'circle-pause', 'tone-amber', $list(['status' => 'inactive']), null],
    ['Pending approval', $t['pending_approval'], 'hourglass', 'tone-violet', $list(['status' => 'pending_approval']), 'Activation waiting for approval'],
    ['Need attention', $t['attention'], 'triangle-alert', 'tone-amber', $list(['attention' => 1]), 'Connection, expiry or setup issues'],
    ['Credentials expired', $t['expired'], 'key-round', 'tone-red', $list(['connection' => 'credentials_expired']), null],
    ['Connected', $t['connected'], 'plug', 'tone-green', $list(['connection' => 'connected']), 'Verified connections only'],
    ['Disconnected', $t['disconnected'], 'unplug', 'tone-slate', $list(['connection' => 'disconnected']), 'Disconnected or failed sign-in'],
];
?>
<div class="page-head">
    <div><h1>Seller accounts</h1><p>Stores and seller registrations on each platform. Their orders are in Sales → Sales Orders; marketplace connections are under Marketplace Integrations.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('ecommerce.sellers.index')) ?>"><i data-lucide="list" class="icon-sm"></i>All seller accounts</a>
        <?php if (can('ecommerce_seller_accounts.create')): ?><a class="btn btn-primary" href="<?= e(route('ecommerce.sellers.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>Add seller account</a><?php endif; ?>
    </div>
</div>
<?php if ($vaultProblem !== null && can('ecommerce_seller_accounts.manage_credentials')): ?><div class="alert alert-warning small"><i data-lucide="key-round" class="icon-sm"></i> <?= e($vaultProblem) ?> Until then credentials cannot be saved.</div><?php endif; ?>

<form class="card app-card mb-4" method="get" action="<?= e(route('ecommerce.sellers.dashboard')) ?>" role="search">
    <div class="card-body row g-2 align-items-end">
        <div class="col-6 col-md-4 col-xl-3"><label class="form-label small" for="f-pl">Platform</label><select class="form-select" id="f-pl" name="platform"><option value="">All platforms</option><?php foreach ($platforms as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('platform', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-4 col-xl-2"><label class="form-label small" for="f-st">Status</label><select class="form-select" id="f-st" name="status"><option value="">Any status</option><?php foreach (SellerAccountService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-4 col-xl-3"><label class="form-label small" for="f-cn">Connection</label><select class="form-select" id="f-cn" name="connection"><option value="">Any connection</option><?php foreach (SellerAccountService::CONNECTION as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('connection', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-6 col-xl-2 d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button><?php if ($filtered): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.sellers.dashboard')) ?>">Clear</a><?php endif; ?></div>
    </div>
</form>

<div class="card app-card mb-4"><div class="card-header">Seller accounts</div>
    <div class="card-body"><div class="kpi-group product-kpis">
        <?php foreach ($tiles as [$label, $value, $icon, $tone, $url, $hint]): ?>
            <a class="stat-card" href="<?= e($url) ?>" <?= $hint ? 'title="' . e($hint) . '"' : '' ?>><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= number_format((int) $value) ?></span><?php if ($hint): ?><span class="stat-hint small text-secondary"><?= e($hint) ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </div>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> An account is only counted as connected after a verified marketplace connection, which needs the Phase 8C integrations. No orders, sales or revenue are shown here.</p></div>
</div>

<?php if ($t['total'] === 0): ?>
<div class="card app-card"><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'user-round', 'text' => $filtered ? 'No seller accounts match these filters.' : 'No seller accounts yet. Add the stores and seller registrations the business has on each platform.']) ?></div></div>
<?php else: ?>
<div class="row g-4 mb-4">
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">Needs attention<a class="small fw-normal ms-auto" href="<?= e($list(['attention' => 1])) ?>">All</a></div>
        <?php if ($d['attention'] === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'Nothing needs attention.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Seller account</th><th>Connection</th><th>Why</th></tr></thead><tbody>
            <?php foreach ($d['attention'] as $r): ?><tr><td data-label="Seller account"><a class="fw-semibold" href="<?= e(route('ecommerce.sellers.show', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a><span class="d-block small text-secondary"><?= e($r['platform_name']) ?> · <?= e($r['account_code']) ?></span></td>
                <td data-label="Connection"><?= SellerView::connection((string) $r['connection_status']) ?></td><td data-label="Why" class="small"><?= e(implode('; ', $r['attention'])) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">Accounts by platform</div>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Platform</th><th class="text-end">Accounts</th><th class="text-end">Active</th></tr></thead><tbody>
            <?php foreach ($d['byPlatform'] as $p): ?><tr><td><a href="<?= e($list(['platform' => $p['id']])) ?>"><?= e($p['name']) ?></a></td><td class="text-end"><?= (int) $p['total'] ?></td><td class="text-end"><?= (int) $p['active'] ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div></div>
</div>
<div class="row g-4">
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">Recently modified</div>
        <ul class="activity-list px-3 py-2 mb-0"><?php foreach ($d['recent'] as $r): ?>
            <li><span class="activity-icon tone-blue"><i data-lucide="user-round"></i></span><div class="min-w-0 flex-grow-1"><div><a class="fw-semibold" href="<?= e(route('ecommerce.sellers.show', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a> <?= SellerView::status((string) $r['account_status']) ?></div>
                <div class="small text-secondary"><?= e($r['platform_name']) ?> · changed <?= e(time_ago($r['updated_at'])) ?></div></div></li><?php endforeach; ?></ul></div></div>
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">Credentials expiring within <?= SellerAccountService::warningDays() ?> days</div>
        <?php if ($d['expiring'] === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'key-round', 'text' => 'No credential expires soon.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Seller account</th><th>Credential</th><th>Expires</th></tr></thead><tbody>
            <?php foreach ($d['expiring'] as $c): ?><tr><td data-label="Seller account"><a href="<?= e(route('ecommerce.sellers.show', ['id' => $c['seller_account_id'], 'tab' => 'credentials'])) ?>"><?= e($c['account_name']) ?></a></td>
                <td data-label="Credential"><?= e(SellerCredentialService::TYPES[$c['credential_type']] ?? $c['credential_type']) ?> · <?= e($c['label']) ?></td><td data-label="Expires"><?= SellerView::expiry($c['expires_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
<?php if (can('ecommerce_seller_accounts.view_history') && $d['activity'] !== []): ?>
<div class="card app-card mt-4"><div class="card-header">Recent activity<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.sellers.history')) ?>">History</a></div>
    <ul class="activity-list px-3 py-2 mb-0"><?php foreach ($d['activity'] as $h): ?>
        <li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div><b><?= e($h['actor_name'] ?? 'System') ?></b> · <?= e(SellerAccountHistory::label($h['event'])) ?> — <a href="<?= e(route('ecommerce.sellers.show', ['id' => $h['seller_account_id']])) ?>"><?= e($h['account_name']) ?></a></div>
            <div class="small text-secondary"><?= e(time_ago($h['created_at'])) ?><?= $h['reason'] ? ' · ' . e($h['reason']) : '' ?></div></div></li><?php endforeach; ?></ul></div>
<?php endif; ?>
<?php endif; ?>
