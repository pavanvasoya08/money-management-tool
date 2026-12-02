<?php
/** Sync scheduler: per-integration intervals, the job queue and the cron setup. @var list<array<string, mixed>> $integrations @var list<array<string, mixed>> $queue @var string|null $lastRun */
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$console = \App\Core\App::basePath('bin/console');
?>
<div class="page-head">
    <div><h1>Sync scheduler</h1><p>Syncs run in the background, never in your browser. The worker started by cron queues due jobs, runs them one by one and retries failures with increasing waits.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.jobs')) ?>"><i data-lucide="list" class="icon-sm"></i>All jobs</a></div>
</div>
<div class="alert alert-<?= $lastRun ? 'info' : 'warning' ?> small"><i data-lucide="calendar-clock" class="icon-sm"></i>
    <?= $lastRun ? 'The worker last started a job ' . V::when($lastRun) . '.' : 'No job has been run yet.' ?> The server needs this cron entry (every minute):
    <code class="d-block mt-1 text-break">* * * * * php <?= e($console) ?> integrations:run &gt;&gt; <?= e(\App\Core\App::basePath('storage/logs/integrations.log')) ?> 2&gt;&amp;1</code></div>

<div class="card app-card mb-4"><div class="card-header">Schedules</div>
    <?php if ($integrations === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'plug', 'text' => 'No integrations yet.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Integration</th><th>Listings</th><th>Inventory</th><th>Orders</th><th class="text-end">Run now / save</th></tr></thead><tbody>
    <?php foreach ($integrations as $i): $active = $i['status'] === 'active'; $form = 'sch-' . (int) $i['id']; ?><tr>
        <td data-label="Integration"><a class="fw-semibold" href="<?= e(route('ecommerce.integrations.show', ['id' => $i['id']])) ?>"><?= e($i['name']) ?></a> <?= V::env((string) $i['environment']) ?><span class="d-block"><?= V::status((string) $i['status']) ?> <?= V::connection((string) $i['connection_state']) ?></span></td>
        <?php foreach (['product' => ['product_import', 'sync_products', 'last_product_sync_at'], 'inventory' => ['inventory_push', 'sync_inventory', 'last_inventory_sync_at'], 'order' => ['order_import', 'sync_orders', 'last_order_sync_at']] as $k => [$type, $perm, $last]): $on = (int) $i[$k . '_sync_enabled'] === 1; ?>
        <td data-label="<?= e(SyncJobService::TYPES[$type]) ?>" class="small"><?php if ($on): ?>
            <?php if (can($P . 'manage_sync_jobs') && $i['status'] !== 'archived'): ?><div class="input-group input-group-sm mb-1"><input class="form-control" form="<?= e($form) ?>" name="<?= e($k) ?>_interval_minutes" inputmode="numeric" value="<?= e((string) ($i[$k . '_interval_minutes'] ?? '')) ?>" placeholder="manual" aria-label="<?= e(SyncJobService::TYPES[$type]) ?> interval in minutes"><span class="input-group-text">min</span></div>
            <?php else: ?><?= $i[$k . '_interval_minutes'] ? 'Every ' . (int) $i[$k . '_interval_minutes'] . ' min' : 'Manual only' ?><br><?php endif; ?>
            <span class="text-secondary">Last <?= V::when($i[$last]) ?></span>
            <?php if ($active && can($P . $perm)): ?><form method="post" action="<?= e(route('ecommerce.integrations.sync', ['id' => $i['id']])) ?>" class="mt-1"><?= csrf_field() ?><input type="hidden" name="job_type" value="<?= e($type) ?>"><input type="hidden" name="mode" value="<?= $type === 'inventory_push' ? 'full' : 'incremental' ?>"><button class="btn btn-sm btn-link p-0" type="submit">Run now</button></form><?php endif; ?>
        <?php else: ?><span class="text-secondary">Off</span><?php endif; ?></td>
        <?php endforeach; ?>
        <td class="text-end"><?php if (can($P . 'manage_sync_jobs') && $i['status'] !== 'archived'): ?><form method="post" id="<?= e($form) ?>" action="<?= e(route('ecommerce.integrations.schedule', ['id' => $i['id']])) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary" type="submit">Save schedule</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
    <div class="card-body small text-secondary pt-2">Intervals are 5–10080 minutes; empty = manual only. A job is never queued twice: while one of the same type is waiting or running for an integration, the next one waits.</div>
</div>

<div class="card app-card"><div class="card-header">Queue<span class="small fw-normal text-secondary ms-auto"><?= count($queue) ?> waiting or running</span></div>
    <?php if ($queue === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'Nothing queued.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Job</th><th>Integration</th><th>Status</th><th>Runs after</th></tr></thead><tbody>
    <?php foreach ($queue as $j): ?><tr><td data-label="Job"><a href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']])) ?>">#<?= (int) $j['id'] ?> <?= e(SyncJobService::TYPES[$j['job_type']]) ?></a><span class="d-block small text-secondary"><?= e(SyncJobService::TRIGGERS[$j['trigger_source']]) ?> · attempt <?= (int) $j['attempts'] ?> of <?= (int) $j['max_attempts'] ?></span></td>
        <td data-label="Integration"><?= e($j['integration_name']) ?></td><td data-label="Status"><?= V::job((string) $j['status']) ?></td><td data-label="Runs after" class="small"><?= V::when($j['run_after']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
