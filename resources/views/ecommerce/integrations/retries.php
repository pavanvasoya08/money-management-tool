<?php
/** Retry management. @var list<array<string, mixed>> $jobs @var list<array<string, mixed>> $scheduled @var list<array<string, mixed>> $exhausted */
use App\Services\Integrations\IntegrationErrorService;
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$here = '/ecommerce/integrations/retries';
?>
<div class="page-head">
    <div><h1>Retry management</h1><p>How failures are retried, what is waiting, and what needs a person.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.failed')) ?>"><i data-lucide="circle-alert" class="icon-sm"></i>Failed sync queue</a></div>
</div>
<div class="card app-card mb-4"><div class="card-header">Retry policy</div><div class="card-body small">
    <div class="row g-3">
        <div class="col-md-4"><b>Inside one call</b><br>Network errors, timeouts, HTTP 500/502/503/504 and short rate-limit waits (≤ 5 s) are retried up to 3 times with exponential backoff (1 s, 2 s … plus jitter).</div>
        <div class="col-md-4"><b>Whole job</b><br>A job that fails for a temporary reason is rescheduled up to 5 attempts: about 1, 2, 4, 8 and 16 minutes later (+ up to 20 % jitter, capped at 1 hour), or after the marketplace's Retry-After time.</div>
        <div class="col-md-4"><b>Single records</b><br>A record that failed temporarily is retried on its own (selective job) up to <?= IntegrationErrorService::MAX_RETRIES ?> times. Validation, configuration, data and permission errors are never retried automatically.</div>
    </div></div></div>
<div class="card app-card mb-4"><div class="card-header">Jobs waiting for a retry or needing one</div>
    <?php if ($jobs === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'No failed, partial or rescheduled jobs.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Job</th><th>Status</th><th>Attempts</th><th>Next / finished</th><th class="text-end">Action</th></tr></thead><tbody>
    <?php foreach ($jobs as $j): ?><tr><td data-label="Job"><a href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $j['id']])) ?>">#<?= (int) $j['id'] ?> <?= e(SyncJobService::TYPES[$j['job_type']]) ?></a><span class="d-block small text-secondary"><?= e($j['integration_name']) ?></span></td>
        <td data-label="Status"><?= V::job((string) $j['status']) ?><?= $j['error_category'] ? '<span class="d-block mt-1">' . V::category($j['error_category']) . '</span>' : '' ?></td>
        <td data-label="Attempts" class="small"><?= (int) $j['attempts'] ?> of <?= (int) $j['max_attempts'] ?></td>
        <td data-label="Next / finished" class="small"><?= $j['status'] === 'retry_scheduled' ? 'Next ' . V::when($j['run_after']) : V::when($j['finished_at']) ?></td>
        <td class="text-end"><?php if (in_array($j['status'], ['failed', 'partially_completed'], true) && can($P . 'retry_sync')): ?><form method="post" action="<?= e(route('ecommerce.integrations.jobs.retry', ['job' => $j['id']])) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-outline-primary" type="submit">Retry now</button></form>
            <?php elseif ($j['status'] === 'retry_scheduled' && can($P . 'cancel_sync')): ?><form method="post" action="<?= e(route('ecommerce.integrations.jobs.cancel', ['job' => $j['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="reason" value="Retry cancelled from retry management"><button class="btn btn-sm btn-light" type="submit" data-confirm="Cancel the scheduled retry of job #<?= (int) $j['id'] ?>?">Cancel retry</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<div class="row g-4">
<div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Records retried automatically</div>
    <?php if ($scheduled === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'Nothing waiting.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Record</th><th>Retries</th><th>Next</th><th></th></tr></thead><tbody>
    <?php foreach ($scheduled as $e): ?><tr><td data-label="Record"><b class="text-mono small"><?= e((string) $e['external_ref']) ?></b><span class="d-block small"><?= V::category($e['category']) ?> <?= e(mb_strimwidth($e['message'], 0, 80, '…')) ?></span></td>
        <td data-label="Retries" class="small"><?= (int) $e['retry_count'] ?> of <?= (int) $e['max_retries'] ?></td><td data-label="Next" class="small"><?= V::when($e['next_retry_at']) ?></td>
        <td class="text-end"><?php if (can($P . 'retry_sync')): ?><form method="post" action="<?= e(route('ecommerce.integrations.errors.retry', ['error' => $e['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><button class="btn btn-sm btn-link p-0" type="submit">Now</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
<div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Needs a person (not retried automatically)</div>
    <?php if ($exhausted === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'Nothing waiting for you.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Record</th><th>Why</th></tr></thead><tbody>
    <?php foreach ($exhausted as $e): ?><tr><td data-label="Record"><b class="text-mono small"><?= e((string) ($e['external_ref'] ?? '—')) ?></b><span class="d-block small text-secondary"><?= e($e['integration_name']) ?></span></td>
        <td data-label="Why" class="small"><?= V::category($e['category']) ?> <?= e($e['message']) ?><span class="d-block text-secondary"><?= (int) $e['retryable'] ? 'Retried ' . (int) $e['retry_count'] . ' times without success' : 'Permanent: fix the cause, then retry or close it in the failed sync queue' ?></span></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div></div>
</div>
