<?php
/** @var list<array<string, mixed>> $rows @var array<string, string> $f @var array<int, string> $accounts */
use App\Services\Integrations\AdapterRegistry;
use App\Services\Integrations\IntegrationService;
use App\Support\IntegrationView as V;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Marketplace integrations</h1><p><?= count($rows) ?> found · one integration per seller account and platform API</p></div>
        <div class="page-actions"><?php if (can('marketplace_integrations.manage_integrations')): ?><a class="btn btn-primary" href="<?= e(route('ecommerce.integrations.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>Add integration</a><?php endif; ?></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.index')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Integration or seller account" aria-label="Search integrations"></div>
        <select class="form-select toolbar-select" name="adapter" aria-label="Platform API"><option value="">All platform APIs</option><?php foreach (AdapterRegistry::options() as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('adapter', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="account" aria-label="Seller account"><option value="">All seller accounts</option><?php foreach ($accounts as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('account', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">Any status</option><?php foreach (IntegrationService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="connection" aria-label="Connection"><option value="">Any connection</option><?php foreach (IntegrationService::CONNECTION as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('connection', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <div class="form-check align-self-center"><input class="form-check-input" type="checkbox" id="f-arc" name="archived" value="1" <?= $f['archived'] === '1' ? 'checked' : '' ?>><label class="form-check-label small" for="f-arc">Include archived</label></div>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.index')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'plug', 'text' => array_filter($f) ? 'No integrations match these filters.' : 'No integrations yet. Add one to connect a seller account to its marketplace.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Integration</th><th>Seller account</th><th>Connection</th><th>Listings</th><th>Activity</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?><tr>
            <td data-label="Integration"><a class="fw-semibold" href="<?= e(route('ecommerce.integrations.show', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a> <?= V::env((string) $r['environment']) ?>
                <span class="d-block small text-secondary"><?= e(V::adapter((string) $r['adapter'])) ?></span></td>
            <td data-label="Seller account"><?= e($r['account_name']) ?><span class="d-block small text-secondary"><?= e($r['platform_name']) ?> · <?= e($r['account_code']) ?></span></td>
            <td data-label="Connection"><?= V::connection((string) $r['connection_state']) ?><span class="d-block mt-1"><?= V::auth($r['auth_status']) ?></span></td>
            <td data-label="Listings" class="small text-nowrap"><?= (int) $r['listings'] ?> listing<?= (int) $r['listings'] === 1 ? '' : 's' ?><span class="d-block text-secondary"><?= (int) $r['mapped'] ?> mapped</span></td>
            <td data-label="Activity" class="small">Last sync <?= V::when($r['last_sync_at']) ?>
                <?php if ((int) $r['active_jobs'] > 0): ?><span class="d-block"><?= (int) $r['active_jobs'] ?> job(s) queued / running</span><?php endif; ?>
                <?php if ((int) $r['open_errors'] > 0): ?><a class="d-block text-danger" href="<?= e(route('ecommerce.integrations.failed', ['integration' => $r['id']])) ?>"><?= (int) $r['open_errors'] ?> open error(s)</a><?php endif; ?></td>
            <td data-label="Status"><?= V::status((string) $r['status']) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
