<?php
/** @var list<array<string, mixed>> $rows @var array<string, mixed> $f @var list<array<string, mixed>> $platforms @var list<array<string, mixed>> $gsts @var list<array<string, mixed>> $warehouses */
use App\Services\Ecommerce\SellerAccountService;
use App\Support\SellerView;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Seller accounts</h1><p><?= count($rows) ?> found<?= $f['attention'] === '1' ? ' · needing attention' : '' ?></p></div>
        <div class="page-actions">
            <?php if (can('ecommerce_seller_accounts.export')): ?><?= $view->partial('partials/export-menu', ['url' => route('ecommerce.sellers.export', array_filter($f))]) ?><?php endif; ?>
            <?php if (can('ecommerce_seller_accounts.create')): ?><a class="btn btn-primary" href="<?= e(route('ecommerce.sellers.create', $f['platform'] !== '' ? ['platform' => $f['platform']] : [])) ?>"><i data-lucide="plus" class="icon-sm"></i>Add seller account</a><?php endif; ?></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.sellers.index')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Name, code, store or seller ID" aria-label="Search seller accounts"></div>
        <select class="form-select toolbar-select" name="platform" aria-label="Platform"><option value="">All platforms</option><?php foreach ($platforms as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $sel('platform', $p['id']) ?>><?= e($p['name']) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">All except archived</option><?php foreach (SellerAccountService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="connection" aria-label="Connection"><option value="">Any connection</option><?php foreach (SellerAccountService::CONNECTION as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('connection', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <?php if ($gsts !== []): ?><select class="form-select toolbar-select" name="gst" aria-label="GST registration"><option value="">Any GSTIN</option><?php foreach ($gsts as $g): ?><option value="<?= (int) $g['id'] ?>" <?= $sel('gst', $g['id']) ?>><?= e($g['gstin']) ?></option><?php endforeach; ?></select><?php endif; ?>
        <?php if ($warehouses !== []): ?><select class="form-select toolbar-select" name="warehouse" aria-label="Warehouse"><option value="">Any warehouse</option><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= $sel('warehouse', $w['id']) ?>><?= e($w['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
        <div class="form-check align-self-center"><input class="form-check-input" type="checkbox" id="f-att" name="attention" value="1" <?= $f['attention'] === '1' ? 'checked' : '' ?>><label class="form-check-label small" for="f-att">Needs attention</label></div>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.sellers.index')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'user-round', 'text' => array_filter($f) ? 'No seller accounts match these filters.' : 'No seller accounts yet. Add one for each store or seller registration on a platform.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Seller account</th><th>Platform</th><th>Defaults</th><th>Linked</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?><tr>
            <td data-label="Seller account"><a class="fw-semibold" href="<?= e(route('ecommerce.sellers.show', ['id' => $r['id']])) ?>"><?= e($r['name']) ?></a><span class="d-block small text-secondary text-mono"><?= e($r['account_code']) ?></span>
                <?php if ($r['attention'] !== []): ?><span class="d-block small text-warning-emphasis"><i data-lucide="triangle-alert" class="icon-sm"></i> <?= e($r['attention'][0]) ?></span><?php endif; ?></td>
            <td data-label="Platform"><?= e($r['platform_name']) ?><span class="d-block small text-secondary"><?= e($r['store_name'] ?? '') ?></span></td>
            <td data-label="Defaults" class="small"><?= $r['default_gstin'] ? e($r['default_gstin']) : '<span class="text-secondary">No default GSTIN</span>' ?><span class="d-block text-secondary"><?= e($r['default_warehouse_name'] ?? 'No default warehouse') ?></span></td>
            <td data-label="Linked" class="small text-nowrap"><?= (int) $r['gst_count'] ?> GSTIN<?= (int) $r['gst_count'] === 1 ? '' : 's' ?> · <?= (int) $r['warehouse_count'] ?> warehouse<?= (int) $r['warehouse_count'] === 1 ? '' : 's' ?><span class="d-block text-secondary"><?= (int) $r['credential_count'] ?> credential<?= (int) $r['credential_count'] === 1 ? '' : 's' ?> · <?= (int) $r['user_count'] ?> user<?= (int) $r['user_count'] === 1 ? '' : 's' ?></span></td>
            <td data-label="Status"><?= SellerView::status((string) $r['account_status']) ?><span class="d-block mt-1"><?= SellerView::connection((string) $r['connection_status']) ?></span></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</div>
