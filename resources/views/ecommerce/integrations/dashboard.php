<?php
/**
 * Integration dashboard — figures from real integration records only (connections, jobs, errors, imports).
 * @var array<string, mixed> $d @var bool $fixtures
 */
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$t = $d['totals'];
$j = $d['jobs'];
$tiles = [
    ['Integrations', $t['total'], 'plug', 'tone-blue', route('ecommerce.integrations.index'), 'Not archived' . ($fixtures ? ', including test fixtures' : ', real marketplaces only')],
    ['Connected', $t['connected'] ?? 0, 'circle-check', 'tone-green', route('ecommerce.integrations.index', ['connection' => 'connected']), 'Verified by a successful API call'],
    ['Not connected', $t['disconnected'] ?? 0, 'unplug', 'tone-slate', route('ecommerce.integrations.index', ['connection' => 'not_connected']), 'Never connected or disconnected'],
    ['Connection errors', $t['failed'] ?? 0, 'circle-alert', 'tone-red', route('ecommerce.integrations.index', ['connection' => 'error']), null],
    ['Authentication failures', $t['auth_failed'] ?? 0, 'key-round', 'tone-red', route('ecommerce.integrations.index', ['connection' => 'authentication_failed']), 'Need reauthorization'],
    ['Pending jobs', $j['pending'] + $j['running'], 'hourglass', 'tone-violet', route('ecommerce.integrations.jobs', ['status' => 'pending']), $j['running'] . ' running now'],
    ['Failed jobs (7 days)', $j['failed'] + $j['partial'], 'triangle-alert', 'tone-amber', route('ecommerce.integrations.jobs', ['problem' => 1]), $j['partial'] . ' partially completed'],
    ['Open sync errors', $d['errors'], 'circle-alert', 'tone-amber', route('ecommerce.integrations.failed'), $d['conflicts'] . ' open conflict(s)'],
];
?>
<div class="page-head">
    <div><h1>Marketplace integrations</h1><p>Connections to Shopify, WooCommerce and Amazon SP-API for your seller accounts. Every figure comes from real sync records.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('ecommerce.integrations.index')) ?>"><i data-lucide="list" class="icon-sm"></i>All integrations</a>
        <?php if (can('marketplace_integrations.manage_integrations')): ?><a class="btn btn-primary" href="<?= e(route('ecommerce.integrations.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>Add integration</a><?php endif; ?>
    </div>
</div>
<?php if ($d['fixtures'] > 0): ?><div class="alert alert-warning small d-flex flex-wrap align-items-center gap-2"><i data-lucide="flask-conical" class="icon-sm"></i>
    <span><?= (int) $d['fixtures'] ?> test-fixture integration<?= $d['fixtures'] === 1 ? '' : 's' ?> (recorded responses, not a real marketplace) <?= $fixtures ? 'are included below.' : 'are left out of these figures.' ?></span>
    <a class="ms-auto" href="<?= e(route('ecommerce.integrations.dashboard', $fixtures ? [] : ['fixtures' => 1])) ?>"><?= $fixtures ? 'Show real marketplaces only' : 'Include test fixtures' ?></a></div><?php endif; ?>

<div class="card app-card mb-4"><div class="card-header">Status<?= $t['last_sync'] ? '<span class="small fw-normal text-secondary ms-auto">Last sync ' . V::when($t['last_sync']) . '</span>' : '' ?></div>
    <div class="card-body"><div class="kpi-group product-kpis">
        <?php foreach ($tiles as [$label, $value, $icon, $tone, $url, $hint]): ?>
            <a class="stat-card" href="<?= e($url) ?>" <?= $hint ? 'title="' . e($hint) . '"' : '' ?>><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= number_format((int) $value) ?></span><?php if ($hint): ?><span class="stat-hint small text-secondary"><?= e($hint) ?></span><?php endif; ?></a>
        <?php endforeach; ?>
    </div></div>
</div>

<?php if ($t['total'] === 0): ?>
<div class="card app-card"><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'plug', 'text' => 'No marketplace integrations yet. Add one for a seller account to import listings, sync inventory and import orders.']) ?></div></div>
<?php else: ?>
<div class="row g-4 mb-4">
    <div class="col-lg-4"><div class="card app-card h-100"><div class="card-header">Product sync<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.mappings')) ?>">Mapping</a></div><div class="card-body">
        <dl class="detail-grid mb-0">
            <div><dt>Listings imported</dt><dd><?= number_format($d['mapping']['listings']) ?></dd></div>
            <div><dt>Mapped & approved</dt><dd><?= number_format($d['mapping']['approved']) ?></dd></div>
            <div><dt>Waiting for approval</dt><dd><?= number_format($d['mapping']['suggested'] + $d['mapping']['pending']) ?></dd></div>
            <div><dt>Unmapped</dt><dd><a href="<?= e(route('ecommerce.integrations.mappings', ['state' => 'unmapped'])) ?>"><?= number_format($d['mapping']['unmapped']) ?></a></dd></div>
        </dl></div></div></div>
    <div class="col-lg-4"><div class="card app-card h-100"><div class="card-header">Inventory sync (7 days)<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.inventory')) ?>">Details</a></div><div class="card-body">
        <dl class="detail-grid mb-0">
            <div><dt>Quantities pushed</dt><dd><?= number_format($d['inventory']['pushed']) ?></dd></div>
            <div><dt>Failed pushes</dt><dd><?= number_format($d['inventory']['failed']) ?></dd></div>
            <div><dt>Conflicts found</dt><dd><?= number_format($d['inventory']['conflicts']) ?> <span class="small text-secondary">(<?= (int) $d['conflicts'] ?> open)</span></dd></div>
            <div><dt>Last push</dt><dd><?= V::when($d['inventory']['last']) ?></dd></div>
        </dl></div></div></div>
    <div class="col-lg-4"><div class="card app-card h-100"><div class="card-header">Order sync<?php if (can('marketplace_integrations.sync_orders')): ?><a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.orders')) ?>">Imports</a><?php endif; ?></div><div class="card-body">
        <dl class="detail-grid mb-0">
            <div><dt>Orders imported</dt><dd><?= number_format($d['orders']['total']) ?></dd></div>
            <div><dt>Waiting for order management</dt><dd><?= number_format($d['orders']['pending']) ?></dd></div>
            <div><dt>Need review</dt><dd><?= number_format($d['orders']['review']) ?></dd></div>
        </dl>
        <p class="small text-secondary mt-2 mb-0"><i data-lucide="info" class="icon-sm"></i> Validated imported orders become sales orders (Sales → Order Imports); orders that need review wait here and in the sales exception queue.</p></div></div></div>
</div>

<div class="row g-4">
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">Latest run per sync type<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.jobs')) ?>">All jobs</a></div>
        <?php $latest = array_merge(...array_values($d['latest'] ?: [[]])); ?>
        <?php if ($latest === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'calendar-clock', 'text' => 'No sync has run yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Integration</th><th>Sync</th><th>Result</th><th>Finished</th></tr></thead><tbody>
            <?php foreach ($latest as $r): ?><tr><td data-label="Integration"><a href="<?= e(route('ecommerce.integrations.show', ['id' => $r['integration_id']])) ?>"><?= e($r['name']) ?></a></td>
                <td data-label="Sync"><?= e(SyncJobService::TYPES[$r['job_type']] ?? $r['job_type']) ?></td>
                <td data-label="Result"><?= V::job((string) $r['status']) ?><span class="d-block small text-secondary"><?= e(mb_strimwidth((string) $r['summary'], 0, 110, '…')) ?></span></td>
                <td data-label="Finished" class="small text-nowrap"><?= V::when($r['finished_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">API health<a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.health')) ?>">Details</a></div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Integration</th><th>Health</th><th>Last success</th></tr></thead><tbody>
            <?php foreach ($d['health'] as $h): ?><tr><td data-label="Integration"><?= e($h['name']) ?> <?= V::env((string) $h['environment']) ?><span class="d-block small text-secondary"><?= e(V::adapter((string) $h['adapter'])) ?></span></td>
                <td data-label="Health"><?= V::pill((string) ($h['health'] ?? 'unknown')) ?><?= (int) $h['errors_24h'] > 0 ? '<span class="d-block small text-danger">' . (int) $h['errors_24h'] . ' failed call(s) in 24 h</span>' : '' ?></td>
                <td data-label="Last success" class="small text-nowrap"><?= V::when($h['last_success_at']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div></div></div>
</div>
<?php endif; ?>
