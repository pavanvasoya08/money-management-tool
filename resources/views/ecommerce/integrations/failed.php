<?php
/** Failed sync queue. @var array<string, string> $f @var list<array<string, mixed>> $rows @var array<int, string> $integrations @var list<array<string, mixed>> $jobs */
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$here = '/ecommerce/integrations/failed' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '');
?>
<div class="card app-card list-card mb-4">
    <div class="list-card-head"><div><h1>Failed sync queue</h1><p><?= count($rows) ?> record(s). Temporary problems (network, rate limits, marketplace outages) are retried automatically with growing waits; permanent ones (validation, configuration, missing data) wait for you.</p></div>
        <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.retries')) ?>"><i data-lucide="rotate-ccw" class="icon-sm"></i>Retry management</a></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.failed')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Record or message" aria-label="Search errors"></div>
        <select class="form-select toolbar-select" name="integration" aria-label="Integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="category" aria-label="Category"><option value="">Any category</option><?php foreach (IntegrationException::CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('category', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">Open only</option><?php foreach (IntegrationErrorService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter(array_diff_key($f, ['open' => 1]))): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.failed')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'No failed records.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Record</th><th>Problem</th><th>Retries</th><th>Status</th><th class="text-end">Action</th></tr></thead><tbody>
    <?php foreach ($rows as $e): $isOpen = in_array($e['status'], ['open', 'retry_scheduled', 'permanent'], true); ?><tr>
        <td data-label="Record"><b class="text-mono small text-break"><?= e((string) ($e['external_ref'] ?? '—')) ?></b><span class="d-block small text-secondary"><?= e($e['integration_name']) ?> <?= V::env((string) $e['environment']) ?><?= $e['job_id'] ? ' · <a href="' . e(route('ecommerce.integrations.jobs.show', ['job' => $e['job_id']])) . '">job #' . (int) $e['job_id'] . '</a>' : '' ?></span></td>
        <td data-label="Problem"><?= V::category($e['category']) ?><span class="d-block small mt-1"><?= e($e['message']) ?></span><?= $e['error_code'] ? '<span class="small text-secondary text-mono">' . e($e['error_code']) . '</span>' : '' ?></td>
        <td data-label="Retries" class="small"><?= (int) $e['retry_count'] ?> of <?= (int) $e['max_retries'] ?><?= (int) $e['retryable'] ? '' : '<span class="d-block text-secondary">not retried automatically</span>' ?><?= $e['next_retry_at'] && $e['status'] === 'retry_scheduled' ? '<span class="d-block">next ' . V::when($e['next_retry_at']) . '</span>' : '' ?></td>
        <td data-label="Status"><?= V::error((string) $e['status']) ?><?= $e['resolution_note'] ? '<span class="d-block small text-secondary">' . e($e['resolution_note']) . ($e['resolved_by_name'] ? ' — ' . e($e['resolved_by_name']) : '') . '</span>' : '' ?><span class="d-block small text-secondary"><?= V::when($e['created_at']) ?></span></td>
        <td class="text-end"><?php if ($isOpen): ?>
            <?php if (can($P . 'retry_sync') && $e['external_ref'] !== null && !str_starts_with((string) $e['external_ref'], 'connection')): ?><form method="post" action="<?= e(route('ecommerce.integrations.errors.retry', ['error' => $e['id']])) ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><button class="btn btn-sm btn-outline-primary" type="submit">Retry</button></form><?php endif; ?>
            <?php if (can($P . 'manage_error_queue')): ?><details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-light">Close</summary><form method="post" action="<?= e(route('ecommerce.integrations.errors.resolve', ['error' => $e['id']])) ?>" class="inline-edit-body text-start"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>">
                <select class="form-select form-select-sm mb-2" name="status" aria-label="Close as"><option value="resolved">Resolved (cause fixed)</option><option value="ignored">Ignored (not needed)</option></select>
                <textarea class="form-control form-control-sm mb-2" name="resolution_note" rows="2" placeholder="What was done (required)" required maxlength="500" aria-label="Resolution note"></textarea><button class="btn btn-sm btn-primary w-100" type="submit">Close error</button></form></details><?php endif; ?>
        <?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<?php if ($jobs !== []): ?>
<div class="card app-card"><div class="card-header">Failed jobs</div>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Job</th><th>Integration</th><th>Problem</th><th>Finished</th></tr></thead><tbody>
    <?php foreach ($jobs as $j): ?><tr><td data-label="Job"><a href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']])) ?>">#<?= (int) $j['id'] ?> <?= e(SyncJobService::TYPES[$j['job_type']]) ?></a></td><td data-label="Integration"><?= e($j['integration_name']) ?></td>
        <td data-label="Problem"><?= V::category($j['error_category']) ?><span class="d-block small"><?= e((string) $j['error_message']) ?></span></td><td data-label="Finished" class="small text-nowrap"><?= V::when($j['finished_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
