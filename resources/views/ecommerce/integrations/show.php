<?php
/**
 * Integration details.
 * @var array<string, mixed> $i @var \App\Services\Integrations\Adapters\MarketplaceAdapter $adapter @var array<string, string> $rules @var list<array<string, mixed>> $jobs
 * @var array<string, int> $mapping @var int $errors @var int $conflicts @var int $orders @var string $webhookUrl @var bool $canConfigure
 */
use App\Services\Integrations\AdapterRegistry;
use App\Services\Integrations\IntegrationService;
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;
use App\Support\Qty;

$iid = (int) $i['id'];
$P = 'marketplace_integrations.';
$archived = $i['status'] === 'archived';
$active = $i['status'] === 'active';
$caps = $adapter->capabilities();
$syncs = [
    'product_import' => ['Import listings', 'package', 'sync_products', 'products', (int) $i['product_sync_enabled']],
    'inventory_push' => ['Sync inventory', 'boxes', 'sync_inventory', 'inventory', (int) $i['inventory_sync_enabled']],
    'order_import' => ['Import orders', 'shopping-bag', 'sync_orders', 'orders', (int) $i['order_sync_enabled']],
];
?>
<div class="page-head">
    <div><h1><?= e($i['name']) ?> <?= V::env((string) $i['environment']) ?></h1>
        <p><?= e($adapter->name()) ?> · <a href="<?= e(route('ecommerce.sellers.show', ['id' => $i['seller_account_id']])) ?>"><?= e($i['account_name']) ?></a> (<?= e($i['platform_name']) ?>)</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('ecommerce.integrations.authentication', ['id' => $iid])) ?>"><i data-lucide="key-round" class="icon-sm"></i>Authentication</a>
        <?php if (!$archived && $canConfigure && can($P . 'manage_integrations')): ?><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.edit', ['id' => $iid])) ?>"><i data-lucide="settings-2" class="icon-sm"></i>Settings</a><?php endif; ?>
    </div>
</div>
<?php if ($i['environment'] === 'fixture'): ?><div class="alert alert-danger small"><i data-lucide="flask-conical" class="icon-sm"></i> <b>Test fixture.</b> This integration answers from recorded example responses for training and automated tests. It is not connected to any marketplace and its listings, quantities and orders are not real.</div><?php endif; ?>
<?php if ($archived): ?><div class="alert alert-secondary small"><i data-lucide="archive" class="icon-sm"></i> Archived<?= $i['status_reason'] ? ': ' . e($i['status_reason']) : '' ?>. Read-only; its authorization was erased.</div><?php endif; ?>
<?php if ($i['connection_state'] === 'authentication_failed'): ?><div class="alert alert-danger small"><i data-lucide="key-round" class="icon-sm"></i> Authentication failed<?= $i['last_auth_error'] ? ': ' . e($i['last_auth_error']) : '' ?>. <a href="<?= e(route('ecommerce.integrations.authentication', ['id' => $iid])) ?>">Reauthorize or replace the credentials.</a></div><?php endif; ?>

<div class="row g-4">
<div class="col-xl-4">
    <div class="card app-card mb-4"><div class="card-header">Status</div><div class="card-body">
        <dl class="detail-stack">
            <div><dt>Integration</dt><dd><?= V::status((string) $i['status']) ?><?= $i['status_reason'] && !$archived ? '<span class="d-block small text-secondary fw-normal">' . e($i['status_reason']) . '</span>' : '' ?></dd></div>
            <div><dt>Connection</dt><dd><?= V::connection((string) $i['connection_state']) ?> <?= V::auth($i['auth_status']) ?><span class="d-block small text-secondary fw-normal">Set only from real API results</span></dd></div>
            <div><dt>API health</dt><dd><?= V::pill((string) ($i['health'] ?? 'unknown')) ?><span class="d-block small text-secondary fw-normal">Last success <?= V::when($i['last_success_at']) ?><?= $i['last_latency_ms'] !== null ? ' · ' . (int) $i['last_latency_ms'] . ' ms' : '' ?></span></dd></div>
            <div><dt>Seller account (Phase 8B)</dt><dd><?= \App\Support\SellerView::connection((string) $i['account_connection']) ?> <?= \App\Support\SellerView::status((string) $i['account_status']) ?></dd></div>
        </dl>
        <?php if (!$archived): ?><div class="d-grid gap-2 mt-3">
            <?php if (can($P . 'configure_api') && $canConfigure): ?><form method="post" action="<?= e(route('ecommerce.integrations.test', ['id' => $iid])) ?>" data-loading><?= csrf_field() ?><button class="btn btn-light w-100" type="submit"><i data-lucide="plug-zap" class="icon-sm"></i>Test connection</button></form><?php endif; ?>
            <?php if (!$active && can($P . 'manage_integrations') && $canConfigure): ?><form method="post" action="<?= e(route('ecommerce.integrations.activate', ['id' => $iid])) ?>"><?= csrf_field() ?>
                <button class="btn btn-primary w-100" type="submit" <?= $i['connection_state'] !== 'connected' ? 'disabled title="Test the connection successfully first"' : '' ?>><i data-lucide="circle-play" class="icon-sm"></i>Activate</button></form><?php endif; ?>
            <?php if ($active && can($P . 'manage_integrations') && $canConfigure): ?><details class="inline-edit w-100"><summary class="btn btn-light w-100"><i data-lucide="circle-pause"></i>Pause</summary>
                <form method="post" action="<?= e(route('ecommerce.integrations.pause', ['id' => $iid])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">Queued jobs are cancelled. Nothing is deleted.</p>
                    <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Pause integration</button></form></details><?php endif; ?>
            <?php if (can($P . 'manage_integrations') && $canConfigure): ?><details class="inline-edit w-100"><summary class="btn btn-light w-100 text-danger"><i data-lucide="archive"></i>Archive</summary>
                <form method="post" action="<?= e(route('ecommerce.integrations.archive', ['id' => $iid])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">The stored authorization is erased and queued jobs cancelled. Listings, mappings, imports and logs are kept.</p>
                    <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Archive integration</button></form></details><?php endif; ?>
        </div><?php endif; ?>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">API</div><div class="card-body">
        <dl class="detail-stack">
            <div><dt>Adapter</dt><dd><?= e($adapter->name()) ?><span class="d-block small text-secondary fw-normal">API <?= e($adapter->apiVersion()) ?></span></dd></div>
            <div><dt>Authentication</dt><dd class="fw-normal"><?= e(AdapterRegistry::authLabel($adapter->authType())) ?></dd></div>
            <?php foreach ($adapter->configFields() as $k => $def): if (($i['config'][$k] ?? '') === '') { continue; } ?><div><dt><?= e($def['label']) ?></dt><dd class="text-mono small"><?= e((string) $i['config'][$k]) ?></dd></div><?php endforeach; ?>
            <?php if (in_array('webhooks', $caps, true)): ?><div><dt>Webhook endpoint</dt><dd class="text-mono small text-break"><?= e($webhookUrl) ?></dd></div><?php endif; ?>
        </dl></div></div>
</div>
<div class="col-xl-8">
    <div class="card app-card mb-4"><div class="card-header">Sync</div><div class="card-body">
        <div class="row g-3">
        <?php foreach ($syncs as $type => [$label, $icon, $perm, $cap, $enabled]): if (!in_array($cap, $caps, true)) { continue; } $last = $i[['product_import' => 'last_product_sync_at', 'inventory_push' => 'last_inventory_sync_at', 'order_import' => 'last_order_sync_at'][$type]]; $iv = $i[['product_import' => 'product_interval_minutes', 'inventory_push' => 'inventory_interval_minutes', 'order_import' => 'order_interval_minutes'][$type]]; ?>
            <div class="col-md-4"><div class="border rounded p-3 h-100">
                <div class="fw-semibold mb-1"><i data-lucide="<?= e($icon) ?>" class="icon-sm"></i> <?= e($label) ?></div>
                <div class="small text-secondary mb-2"><?= $enabled ? ($iv ? 'Every ' . (int) $iv . ' min' : 'Manual only') : 'Switched off' ?> · last <?= V::when($last) ?></div>
                <?php if ($active && $enabled && can($P . $perm)): ?><form method="post" action="<?= e(route('ecommerce.integrations.sync', ['id' => $iid])) ?>" data-loading><?= csrf_field() ?><input type="hidden" name="job_type" value="<?= e($type) ?>">
                    <?php if ($type !== 'inventory_push'): ?><select class="form-select form-select-sm mb-2" name="mode" aria-label="Mode"><option value="incremental">Incremental</option><option value="full">Full</option></select><?php else: ?><input type="hidden" name="mode" value="full"><?php endif; ?>
                    <button class="btn btn-sm btn-outline-primary w-100" type="submit">Run now</button></form>
                <?php elseif (!$active): ?><div class="small text-secondary">Activate the integration to sync.</div><?php endif; ?>
            </div></div>
        <?php endforeach; ?>
        </div>
        <div class="d-flex flex-wrap gap-3 small mt-3">
            <a href="<?= e(route('ecommerce.integrations.mappings', ['integration' => $iid])) ?>"><?= (int) $mapping['listings'] ?> listings · <?= (int) $mapping['approved'] ?> mapped · <?= (int) $mapping['unmapped'] ?> unmapped</a>
            <?php if ($mapping['suggested'] + $mapping['pending'] > 0): ?><a href="<?= e(route('ecommerce.integrations.mappings', ['integration' => $iid, 'state' => 'suggested'])) ?>"><?= $mapping['suggested'] + $mapping['pending'] ?> waiting for approval</a><?php endif; ?>
            <?php if ($conflicts > 0): ?><a class="text-warning-emphasis" href="<?= e(route('ecommerce.integrations.inventory', ['integration' => $iid])) ?>"><?= $conflicts ?> open conflict(s)</a><?php endif; ?>
            <?php if ($errors > 0): ?><a class="text-danger" href="<?= e(route('ecommerce.integrations.failed', ['integration' => $iid])) ?>"><?= $errors ?> open error(s)</a><?php endif; ?>
            <?php if (can($P . 'sync_orders')): ?><a href="<?= e(route('ecommerce.integrations.orders', ['integration' => $iid])) ?>"><?= $orders ?> imported order(s)</a><?php endif; ?>
            <?php if (can($P . 'view_logs')): ?><a href="<?= e(route('ecommerce.integrations.logs', ['integration' => $iid])) ?>">Logs</a><?php endif; ?>
        </div>
    </div></div>

    <div class="card app-card mb-4"><div class="card-header">Recent jobs<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.jobs', ['integration' => $iid])) ?>">All</a></div>
        <?php if ($jobs === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'calendar-clock', 'text' => 'No sync jobs yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Job</th><th>Status</th><th>Items</th><th>Started</th></tr></thead><tbody>
            <?php foreach ($jobs as $j): ?><tr><td data-label="Job"><a href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']])) ?>">#<?= (int) $j['id'] ?> <?= e(SyncJobService::TYPES[$j['job_type']] ?? $j['job_type']) ?></a><span class="d-block small text-secondary"><?= e(SyncJobService::MODES[$j['mode']]) ?> · <?= e(SyncJobService::TRIGGERS[$j['trigger_source']]) ?></span></td>
                <td data-label="Status"><?= V::job((string) $j['status']) ?></td><td data-label="Items" class="small"><?= (int) $j['succeeded_items'] ?> ok · <?= (int) $j['failed_items'] ?> failed · <?= (int) $j['skipped_items'] ?> skipped</td>
                <td data-label="Started" class="small text-nowrap"><?= V::when($j['started_at'] ?? $j['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>

    <div class="card app-card mb-4"><div class="card-header">Sync rules</div><div class="card-body">
        <dl class="detail-grid mb-0">
            <?php foreach (IntegrationService::FIELDS as $k => $label): ?><div><dt><?= e($label) ?></dt><dd class="fw-normal"><?= e(IntegrationService::FIELD_DIRECTIONS[$rules[$k]] ?? $rules[$k]) ?></dd></div><?php endforeach; ?>
            <div><dt>Safety stock</dt><dd class="fw-normal"><?= e(Qty::format(Qty::fromDb($i['safety_stock']))) ?> per listing</dd></div>
            <div><dt>Stock limit</dt><dd class="fw-normal"><?= $i['max_qty_limit'] !== null ? e(Qty::format(Qty::fromDb($i['max_qty_limit']))) : 'None' ?></dd></div>
            <div><dt>Conflicts</dt><dd class="fw-normal"><?= e(IntegrationService::POLICIES[$i['conflict_policy']]) ?></dd></div>
        </dl></div></div>
</div>
</div>
