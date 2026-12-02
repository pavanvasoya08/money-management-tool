<?php
/**
 * Integration logs (masked). @var array<string, string> $f @var list<array<string, mixed>> $rows @var array<int, string> $integrations
 * @var list<array<string, mixed>> $platforms @var array<int, string> $accounts
 */
use App\Services\Integrations\IntegrationException;
use App\Services\Integrations\IntegrationLogger;
use App\Services\Integrations\SyncJobService;
use App\Support\IntegrationView as V;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Integration logs</h1><p><?= count($rows) ?> line(s), newest first. Tokens, secrets, signatures and buyer contact data are masked before anything is logged.</p></div>
        <div class="page-actions"><?php if (can('marketplace_integrations.export_logs')): ?><?= $view->partial('partials/export-menu', ['url' => route('ecommerce.integrations.logs.export')]) ?><?php endif; ?></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.logs')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Message" aria-label="Search messages"></div>
        <input class="form-control toolbar-select" name="ref" value="<?= e($f['ref']) ?>" placeholder="External ref (SKU, order…)" aria-label="External reference">
        <select class="form-select toolbar-select" name="integration" aria-label="Integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="platform" aria-label="Platform"><option value="">All platforms</option><?php foreach ($platforms as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $sel('platform', $p['id']) ?>><?= e($p['name']) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="account" aria-label="Seller account"><option value="">All seller accounts</option><?php foreach ($accounts as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('account', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="type" aria-label="Log type"><option value="">All log types</option><?php foreach (IntegrationLogger::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('type', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="sync" aria-label="Sync type"><option value="">All sync types</option><?php foreach (SyncJobService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('sync', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Job status"><option value="">Any job status</option><?php foreach (SyncJobService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="level" aria-label="Level"><option value="">Any level</option><?php foreach (['info' => 'Info', 'warning' => 'Warning', 'error' => 'Error'] as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('level', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="category" aria-label="Error category"><option value="">Any error category</option><?php foreach (IntegrationException::CATEGORIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('category', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <input class="form-control toolbar-select" type="date" name="from" value="<?= e($f['from']) ?>" aria-label="From"><input class="form-control toolbar-select" type="date" name="to" value="<?= e($f['to']) ?>" aria-label="To">
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.logs')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'scroll-text', 'text' => 'No log lines match.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>When</th><th>Integration</th><th>Type</th><th>Message</th><th>Ref</th></tr></thead><tbody>
    <?php foreach ($rows as $l): ?><tr>
        <td data-label="When" class="small text-nowrap"><?= V::when($l['created_at']) ?></td>
        <td data-label="Integration" class="small"><?= e((string) ($l['integration_name'] ?? '—')) ?> <?= V::env((string) ($l['environment'] ?? '')) ?></td>
        <td data-label="Type"><?= V::pill((string) $l['level'], IntegrationLogger::TYPES[$l['log_type']] ?? $l['log_type']) ?><?= $l['error_category'] ? '<span class="d-block mt-1">' . V::category($l['error_category']) . '</span>' : '' ?></td>
        <td data-label="Message" class="small"><?= e($l['message']) ?><?php if ($l['endpoint']): ?><span class="d-block text-secondary text-mono text-break"><?= e($l['http_method'] . ' ' . $l['endpoint']) ?><?= $l['http_status'] ? ' → ' . (int) $l['http_status'] : '' ?><?= $l['duration_ms'] !== null ? ' · ' . (int) $l['duration_ms'] . ' ms' : '' ?></span><?php endif; ?>
            <?php if ($l['context']): ?><details class="mt-1"><summary class="text-secondary">Details (masked)</summary><pre class="small mb-0 text-wrap text-break"><?= e((string) $l['context']) ?></pre></details><?php endif; ?>
            <?php if ($l['job_id']): ?><a class="d-block" href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $l['job_id']])) ?>">Job #<?= (int) $l['job_id'] ?></a><?php endif; ?></td>
        <td data-label="Ref" class="small text-mono text-break"><?= e((string) $l['external_ref']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
