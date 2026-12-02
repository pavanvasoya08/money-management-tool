<?php
/** Imported marketplace orders (pending-import queue for Phase 9). @var array<string, string> $f @var list<array<string, mixed>> $rows @var array<int, string> $integrations */
use App\Services\Integrations\OrderImportService;
use App\Support\IntegrationView as V;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Order sync</h1><p><?= count($rows) ?> imported order(s). Orders are validated and deduplicated here; validated orders become sales orders in Sales → Order Imports, and the rest wait here for review.</p></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.orders')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Marketplace order id" aria-label="Search orders"></div>
        <select class="form-select toolbar-select" name="integration" aria-label="Integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Import status"><option value="">Any import status</option><?php foreach (OrderImportService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <input class="form-control toolbar-select" type="date" name="from" value="<?= e($f['from']) ?>" aria-label="Ordered from"><input class="form-control toolbar-select" type="date" name="to" value="<?= e($f['to']) ?>" aria-label="Ordered to">
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.orders')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'shopping-bag', 'text' => array_filter($f) ? 'No imported orders match these filters.' : 'No orders imported yet. Switch on order sync for an active integration and run “Import orders”.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Marketplace order</th><th>Ordered</th><th>Marketplace status</th><th class="text-end">Total</th><th>Import</th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?><tr>
            <td data-label="Marketplace order"><a class="fw-semibold text-mono" href="<?= e(route('ecommerce.integrations.orders.show', ['order' => $r['id']])) ?>"><?= e($r['external_order_id']) ?></a> <?= V::env((string) $r['environment']) ?>
                <span class="d-block small text-secondary"><?= e($r['integration_name']) ?> · <?= (int) $r['item_count'] ?> item(s)<?= (int) $r['revision'] > 1 ? ' · updated ' . ((int) $r['revision'] - 1) . '×' : '' ?></span></td>
            <td data-label="Ordered" class="small text-nowrap"><?= V::when($r['order_date']) ?></td>
            <td data-label="Marketplace status" class="small"><?= e((string) $r['order_status']) ?><span class="d-block text-secondary"><?= e(trim(($r['payment_status'] ?? '') . ' · ' . ($r['fulfillment_status'] ?? ''), ' ·')) ?></span></td>
            <td data-label="Total" class="text-end"><?= V::money($r['grand_total'], $r['currency']) ?></td>
            <td data-label="Import"><?= V::order((string) $r['import_status']) ?><?= $r['validation_errors'] && $r['import_status'] === 'needs_review' ? '<span class="d-block small text-warning-emphasis">' . e(mb_strimwidth(strtok((string) $r['validation_errors'], "\n"), 0, 80, '…')) . '</span>' : '' ?></td></tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>
