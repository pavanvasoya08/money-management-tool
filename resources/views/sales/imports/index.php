<?php
/** @var array<string, int> $counts @var list<array<string, mixed>> $errors @var list<array<string, mixed>> $history @var list<array<string, mixed>> $waiting @var array<string, string> $f */
use App\Services\Sales\SalesOrderImportService;
use App\Support\SalesView;

$sel = static fn (string $k, string $v): string => ($f[$k] ?? '') === $v ? 'selected' : '';
?>
<div class="page-head">
    <div><h1>Marketplace order imports</h1><p>Orders fetched by the marketplace integrations (Shopify, WooCommerce, Amazon SP-API) become sales orders here once they pass validation. Each marketplace order becomes one sales order — never two.</p></div>
    <div class="page-actions"><?php if (can('sales_orders.import_marketplace_orders')): ?><form method="post" action="<?= e(route('sales.imports.run')) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="download" class="icon-sm"></i>Create orders from the queue</button></form><?php endif; ?></div>
</div>
<div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> This page does not connect to any marketplace. Orders arrive through the integrations under Marketplace Integrations; other marketplaces (e.g. Flipkart, Meesho) have no import. Orders are created as drafts unless automatic confirmation is turned on in Sales settings.</div>
<div class="kpi-group product-kpis mb-4">
    <div class="stat-card"><span class="stat-icon tone-blue"><i data-lucide="inbox"></i></span><span class="stat-label">Validated, waiting</span><span class="stat-value"><?= (int) $counts['waiting'] ?></span></div>
    <div class="stat-card"><span class="stat-icon tone-amber"><i data-lucide="circle-alert"></i></span><span class="stat-label">Open exceptions</span><span class="stat-value"><?= (int) $counts['open_errors'] ?></span></div>
    <div class="stat-card"><span class="stat-icon tone-violet"><i data-lucide="search-check"></i></span><span class="stat-label">Needs review in Order sync</span><span class="stat-value"><?= (int) $counts['review'] ?></span></div>
    <div class="stat-card"><span class="stat-icon tone-green"><i data-lucide="receipt"></i></span><span class="stat-label">Marketplace orders created</span><span class="stat-value"><?= (int) $counts['imported'] ?></span></div>
</div>

<div class="card app-card list-card mb-4">
    <div class="list-card-head"><div><h2 class="h5 mb-0">Exception queue</h2><p>Imports that could not become orders, with the reason. Fix the cause (map the SKU, set the seller account's defaults …) and retry.</p></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('sales.imports.index')) ?>">
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">Open</option><option value="resolved" <?= $sel('status', 'resolved') ?>>Resolved</option><option value="ignored" <?= $sel('status', 'ignored') ?>>Ignored</option></select>
        <select class="form-select toolbar-select" name="type" aria-label="Problem"><option value="">Any problem</option><?php foreach (SalesOrderImportService::ERROR_TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('type', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
    </form>
    <?php if ($errors === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'No exceptions.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Marketplace order</th><th>Problem</th><th>Details</th><th class="text-end">Attempts</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($errors as $e): ?><tr>
            <td data-label="Marketplace order"><span class="text-mono"><?= e($e['external_order_id']) ?></span><span class="d-block small text-secondary"><?= e(($e['integration_name'] ?? '') . ($e['account_name'] ? ' · ' . $e['account_name'] : '')) ?></span></td>
            <td data-label="Problem"><?= e(SalesOrderImportService::ERROR_TYPES[$e['error_type']] ?? $e['error_type']) ?><?= $e['sku'] ? '<span class="d-block small text-mono">' . e($e['sku']) . '</span>' : '' ?></td>
            <td data-label="Details" class="small"><?= e($e['message']) ?><?= $e['resolution_note'] ? '<span class="d-block text-secondary">' . e($e['resolution_note']) . ($e['resolved_by_name'] ? ' · ' . e($e['resolved_by_name']) : '') . '</span>' : '' ?></td>
            <td data-label="Attempts" class="text-end"><?= (int) $e['attempts'] ?></td>
            <td data-label="Status"><?= SalesView::pill((string) $e['status']) ?></td>
            <td class="text-end text-nowrap"><?php if ($e['status'] === 'open' && can('sales_orders.retry_import')): ?>
                <form method="post" action="<?= e(route('sales.imports.retry', ['id' => $e['id']])) ?>" class="d-inline"><?= csrf_field() ?><button class="btn btn-sm btn-light" type="submit"><i data-lucide="rotate-ccw" class="icon-sm"></i>Retry</button></form>
                <details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-light">Ignore</summary><form method="post" action="<?= e(route('sales.imports.ignore', ['id' => $e['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                    <input class="form-control form-control-sm mb-2" name="note" placeholder="Why (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Ignore</button></form></details>
            <?php endif; ?></td>
        </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>

<div class="row g-4">
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">Validated imports waiting</div>
        <?php if ($waiting === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'inbox', 'text' => 'Nothing waiting.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Order</th><th>Store</th><th class="text-end">Total</th></tr></thead><tbody>
            <?php foreach ($waiting as $w): ?><tr><td class="text-mono"><?= e($w['external_order_id']) ?><span class="d-block small text-secondary"><?= e(format_date(substr((string) $w['order_date'], 0, 10))) ?></span></td><td class="small"><?= e($w['integration_name'] . ' · ' . $w['account_name']) ?></td><td class="text-end"><?= SalesView::amount(auth_user(), $w['grand_total'], (string) $w['currency']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">Import history</div>
        <?php if ($history === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'history', 'text' => 'No imports yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>When</th><th>Marketplace order</th><th>Outcome</th><th>Sales order</th></tr></thead><tbody>
            <?php foreach ($history as $h): ?><tr><td class="small"><?= e(format_datetime($h['created_at'])) ?><span class="d-block text-secondary"><?= e($h['user_name'] ?? 'Background sync') ?></span></td>
                <td><span class="text-mono"><?= e($h['external_order_id']) ?></span> <span class="small text-secondary">rev. <?= (int) $h['source_revision'] ?></span><span class="d-block small text-secondary"><?= e(($h['platform_name'] ?? '') . ($h['account_name'] ? ' · ' . $h['account_name'] : '')) ?></span></td>
                <td><?= SalesView::pill((string) $h['outcome'], SalesOrderImportService::OUTCOMES[$h['outcome']] ?? null) ?><span class="d-block small text-secondary"><?= e($h['message'] ?? '') ?></span></td>
                <td><?php if ($h['sales_order_id']): ?><a class="text-mono" href="<?= e(route('sales.orders.show', ['id' => $h['sales_order_id']])) ?>"><?= e($h['order_number']) ?></a><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
