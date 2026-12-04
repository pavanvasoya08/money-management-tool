<?php
/** Return requests list, and the receiving / inspection queues. @var \App\Core\Paginator $rows @var array<string, mixed> $f @var string|null $queue @var string|null $intro */
use App\Services\Sales\Returns\SalesReturnService;
use App\Support\ReturnView;

$me = auth_user();
$route = $queue === 'receiving' ? 'sales.returns.receiving' : ($queue === 'inspection' ? 'sales.returns.inspection' : 'sales.returns.index');
?>
<div class="page-head">
    <div><h1><?= e($title ?? 'Return requests') ?></h1><p><?= e($intro ?? 'Every return request with its order, customer, reason and stage.') ?></p></div>
    <div class="page-actions"><?php if (can('sales_returns.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.returns.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New return request</a><?php endif; ?></div>
</div>
<form method="get" action="<?= e(route($route)) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-4"><label class="form-label small" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Return, order or marketplace reference"></div>
    <?php if ($queue === null): ?>
    <div class="col-md-3"><label class="form-label small" for="f-st">Status</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">All</option><?php foreach (SalesReturnService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-from">Requested from</label><input class="form-control form-control-sm" type="date" id="f-from" name="from" value="<?= e($f['from'] ?? '') ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="f-to">to</label><input class="form-control form-control-sm" type="date" id="f-to" name="to" value="<?= e($f['to'] ?? '') ?>"></div>
    <?php endif; ?>
    <div class="col-md-1"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
<?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'package-open', 'text' => $queue !== null ? 'Nothing is waiting here.' : 'No return requests match.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Return</th><th>Order</th><th>Customer</th><th>Channel</th><th>Reason</th><th>Warehouse</th><th class="text-end">Value</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows->items as $r): ?><tr>
    <td data-label="Return"><a class="text-mono fw-semibold" href="<?= e(route('sales.returns.show', ['id' => $r['id']])) ?>"><?= e($r['return_no']) ?></a><span class="d-block small text-secondary"><?= e(format_date($r['request_date'])) ?><?= $r['external_return_id'] ? ' · ' . e($r['external_return_id']) : '' ?></span></td>
    <td data-label="Order" class="text-mono"><?= e($r['order_number']) ?><?= $r['invoice_number'] ? '<span class="d-block small text-secondary">' . e($r['invoice_number']) . '</span>' : '' ?></td>
    <td data-label="Customer"><?= e(ReturnView::customer($me, $r['customer_business'] ?: $r['customer_name'])) ?></td>
    <td data-label="Channel" class="small"><?= e($r['platform_name'] ?? \App\Services\Sales\SalesOrderService::SOURCES[$r['order_source']] ?? $r['order_source']) ?><?= $r['account_name'] ? '<span class="d-block text-secondary">' . e($r['account_name']) . '</span>' : '' ?></td>
    <td data-label="Reason" class="small"><?= e($r['reason_name']) ?></td><td data-label="Warehouse"><?= e($r['warehouse_code'] ?? '—') ?></td>
    <td data-label="Value" class="text-end"><?= ReturnView::value($me, \App\Support\Money::fromDb($r['return_value'])) ?></td><td data-label="Status"><?= ReturnView::status((string) $r['status']) ?></td>
</tr><?php endforeach; ?></tbody></table></div>
<?= $view->partial('partials/pagination', ['paginator' => $rows]) ?><?php endif; ?></div>
