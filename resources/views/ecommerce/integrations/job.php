<?php
/** Sync job details. @var array<string, mixed> $j @var list<array<string, mixed>> $items @var string $itemFilter @var list<array<string, mixed>> $logs @var list<array<string, mixed>> $errors */
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$open = in_array($j['status'], SyncJobService::OPEN, true);
?>
<div class="page-head">
    <div><h1>Job #<?= (int) $j['id'] ?> · <?= e(SyncJobService::TYPES[$j['job_type']] ?? $j['job_type']) ?> <?= V::env((string) $j['environment']) ?></h1><p><a href="<?= e(route('ecommerce.integrations.show', ['id' => $j['integration_id']])) ?>"><?= e($j['integration_name']) ?></a> · <?= e($j['account_name']) ?></p></div>
    <div class="page-actions">
        <?php if (!$open && in_array($j['status'], ['failed', 'partially_completed', 'cancelled'], true) && can($P . 'retry_sync')): ?><form method="post" action="<?= e(route('ecommerce.integrations.jobs.retry', ['job' => $j['id']])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="rotate-ccw" class="icon-sm"></i><?= $j['status'] === 'partially_completed' ? 'Retry failed records' : 'Retry' ?></button></form><?php endif; ?>
        <?php if ($open && can($P . 'cancel_sync')): ?><details class="inline-edit"><summary class="btn btn-light text-danger"><i data-lucide="ban"></i>Cancel</summary><form method="post" action="<?= e(route('ecommerce.integrations.jobs.cancel', ['job' => $j['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
            <p class="small text-secondary mb-2">A running job stops at its next checkpoint. Records already synced stay synced.</p><input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Cancel job</button></form></details><?php endif; ?>
    </div>
</div>
<div class="row g-4">
<div class="col-xl-4"><div class="card app-card mb-4"><div class="card-header">Job</div><div class="card-body">
    <dl class="detail-stack">
        <div><dt>Status</dt><dd><?= V::job((string) $j['status']) ?><?= $j['error_category'] ? ' ' . V::category($j['error_category']) : '' ?></dd></div>
        <?php if ($j['summary']): ?><div><dt>Result</dt><dd class="fw-normal"><?= e($j['summary']) ?></dd></div><?php endif; ?>
        <?php if ($j['error_message'] && $j['error_message'] !== $j['summary']): ?><div><dt>Error</dt><dd class="fw-normal text-danger"><?= e($j['error_message']) ?></dd></div><?php endif; ?>
        <div><dt>Mode · trigger</dt><dd class="fw-normal"><?= e(SyncJobService::MODES[$j['mode']]) ?> · <?= e(SyncJobService::TRIGGERS[$j['trigger_source']]) ?><?= $j['requested_by_name'] ? ' by ' . e($j['requested_by_name']) : '' ?></dd></div>
        <?php if ($j['params'] !== []): ?><div><dt>Only</dt><dd class="fw-normal small text-mono text-break"><?= e(implode('; ', array_map(static fn ($k, $v) => $k . ': ' . (is_array($v) ? implode(', ', $v) : var_export($v, true)), array_keys($j['params']), $j['params']))) ?></dd></div><?php endif; ?>
        <div><dt>Attempts</dt><dd class="fw-normal"><?= (int) $j['attempts'] ?> of <?= (int) $j['max_attempts'] ?><?= $j['status'] === 'retry_scheduled' ? ' · next after ' . V::when($j['run_after']) : '' ?></dd></div>
        <div><dt>Items</dt><dd class="fw-normal"><?= (int) $j['total_items'] ?> · <?= (int) $j['succeeded_items'] ?> succeeded · <?= (int) $j['failed_items'] ?> failed · <?= (int) $j['skipped_items'] ?> skipped</dd></div>
        <div><dt>Timing</dt><dd class="fw-normal small">Queued <?= V::when($j['created_at']) ?><br>Started <?= V::when($j['started_at']) ?><br>Finished <?= V::when($j['finished_at']) ?></dd></div>
        <?php if ($j['cancel_reason']): ?><div><dt>Cancelled</dt><dd class="fw-normal"><?= e($j['cancel_reason']) ?><?= $j['cancelled_by_name'] ? ' — ' . e($j['cancelled_by_name']) : '' ?></dd></div><?php endif; ?>
        <?php if ($j['retry_of_id']): ?><div><dt>Retry of</dt><dd><a href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['retry_of_id']])) ?>">Job #<?= (int) $j['retry_of_id'] ?></a></dd></div><?php endif; ?>
    </dl></div></div>
    <?php if ($errors !== []): ?><div class="card app-card"><div class="card-header">Errors</div><ul class="list-group list-group-flush small"><?php foreach ($errors as $er): ?><li class="list-group-item"><?= V::category($er['category']) ?> <?= V::error((string) $er['status']) ?><span class="d-block mt-1"><?= e($er['message']) ?></span><span class="text-secondary text-mono"><?= e((string) $er['external_ref']) ?></span></li><?php endforeach; ?></ul></div><?php endif; ?>
</div>
<div class="col-xl-8">
    <div class="card app-card mb-4"><div class="card-header">Records<span class="ms-auto small fw-normal"><?php foreach (['' => 'All', 'failed' => 'Failed', 'succeeded' => 'Succeeded', 'skipped' => 'Skipped'] as $k => $l): ?><a class="ms-2<?= $itemFilter === $k ? ' fw-semibold' : '' ?>" href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']] + ($k !== '' ? ['items' => $k] : []))) ?>"><?= e($l) ?></a><?php endforeach; ?></span></div>
        <?php if ($items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'list', 'text' => 'No records.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Record</th><th>Result</th><th>Message</th></tr></thead><tbody>
        <?php foreach ($items as $it): ?><tr><td data-label="Record" class="text-mono small text-break"><?= e((string) $it['external_ref']) ?></td><td data-label="Result"><?= V::pill((string) $it['status']) ?><?= $it['error_category'] ? '<span class="d-block mt-1">' . V::category($it['error_category']) . '</span>' : '' ?></td><td data-label="Message" class="small"><?= e((string) $it['message']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
    <div class="card app-card"><div class="card-header">Log<?php if (can($P . 'view_logs')): ?><a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.logs', ['integration' => $j['integration_id']])) ?>">All logs</a><?php endif; ?></div>
        <?php if (!can($P . 'view_logs')): ?><div class="card-body small text-secondary">Viewing logs needs the “view integration logs” permission.</div><?php elseif ($logs === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'scroll-text', 'text' => 'No log lines.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>When</th><th>Type</th><th>Message</th></tr></thead><tbody>
        <?php foreach (array_reverse($logs) as $l): ?><tr><td data-label="When" class="small text-nowrap"><?= V::when($l['created_at']) ?></td><td data-label="Type"><?= V::pill((string) $l['level'], ucfirst($l['log_type'])) ?></td>
            <td data-label="Message" class="small"><?= e($l['message']) ?><?= $l['endpoint'] ? '<span class="d-block text-secondary text-mono">' . e($l['http_method'] . ' ' . $l['endpoint']) . ($l['http_status'] ? ' → ' . (int) $l['http_status'] : '') . ($l['duration_ms'] !== null ? ' · ' . (int) $l['duration_ms'] . ' ms' : '') . '</span>' : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
</div>
</div>
