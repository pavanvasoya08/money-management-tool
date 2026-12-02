<?php
/** Sync jobs list. @var array<string, string> $f @var list<array<string, mixed>> $rows @var array<int, string> $integrations */
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Sync jobs</h1><p><?= count($rows) ?> job(s) · newest first</p></div>
        <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.scheduler')) ?>"><i data-lucide="calendar-clock" class="icon-sm"></i>Scheduler</a></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.jobs')) ?>">
        <select class="form-select toolbar-select" name="integration" aria-label="Integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="type" aria-label="Sync type"><option value="">All sync types</option><?php foreach (SyncJobService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('type', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">Any status</option><?php foreach (SyncJobService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="trigger" aria-label="Trigger"><option value="">Any trigger</option><?php foreach (SyncJobService::TRIGGERS as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('trigger', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <input class="form-control toolbar-select" type="date" name="from" value="<?= e($f['from']) ?>" aria-label="From"><input class="form-control toolbar-select" type="date" name="to" value="<?= e($f['to']) ?>" aria-label="To">
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.jobs')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'calendar-clock', 'text' => 'No sync jobs match.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Job</th><th>Integration</th><th>Status</th><th>Items</th><th>Created</th></tr></thead><tbody>
    <?php foreach ($rows as $j): ?><tr>
        <td data-label="Job"><a class="fw-semibold" href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']])) ?>">#<?= (int) $j['id'] ?> <?= e(SyncJobService::TYPES[$j['job_type']] ?? $j['job_type']) ?></a><span class="d-block small text-secondary"><?= e(SyncJobService::MODES[$j['mode']]) ?> · <?= e(SyncJobService::TRIGGERS[$j['trigger_source']]) ?><?= $j['requested_by_name'] ? ' by ' . e($j['requested_by_name']) : '' ?></span></td>
        <td data-label="Integration"><?= e($j['integration_name']) ?> <?= V::env((string) $j['environment']) ?></td>
        <td data-label="Status"><?= V::job((string) $j['status']) ?><?= $j['error_category'] ? '<span class="d-block mt-1">' . V::category($j['error_category']) . '</span>' : '' ?></td>
        <td data-label="Items" class="small"><?= (int) $j['total_items'] ?> · <?= (int) $j['succeeded_items'] ?> ok · <?= (int) $j['failed_items'] ?> failed</td>
        <td data-label="Created" class="small text-nowrap"><?= V::when($j['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
