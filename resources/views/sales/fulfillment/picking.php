<?php
/** Picking lists. @var array<string, mixed> $f @var list<array<string, mixed>> $rows @var list<array<string, mixed>> $warehouses */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;
use App\Support\SalesView;
?>
<div class="page-head">
    <div><h1>Picking lists</h1><p>One list per order and warehouse, sorted by location. Pickers confirm what they actually took from the shelf.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.fulfillment.dashboard')) ?>"><i data-lucide="layout-dashboard" class="icon-sm"></i>Fulfillment</a></div>
</div>
<form method="get" action="<?= e(route('sales.picking.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="f-status">Status</label><select class="form-select form-select-sm" id="f-status" name="status"><option value="">All</option><?php foreach (FulfillmentService::TASK_STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><label class="form-label small" for="f-wh">Warehouse</label><select class="form-select form-select-sm" id="f-wh" name="warehouse"><option value="">All my warehouses</option><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (string) $f['warehouse'] === (string) $w['id'] ? 'selected' : '' ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="f-mine" name="mine" value="1" <?= $f['assigned'] !== '' ? 'checked' : '' ?>><label class="form-check-label small" for="f-mine">Assigned to me</label></div></div>
    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'clipboard-list', 'text' => 'No picking lists. Create one from an order\'s Picking tab or the fulfillment dashboard.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Picking list</th><th>Date</th><th>Order</th><th>Warehouse</th><th>Picker</th><th class="text-end">Picked / required</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $t): ?><tr>
            <td data-label="Picking list"><a class="text-mono fw-semibold" href="<?= e(route('sales.picking.show', ['id' => $t['id']])) ?>"><?= e($t['picking_no']) ?></a><?= (int) $t['has_discrepancy'] ? '<span class="d-block">' . SalesView::pill('exception', 'Short pick') . '</span>' : '' ?></td>
            <td data-label="Date"><?= e(format_date($t['picking_date'])) ?></td><td data-label="Order" class="text-mono"><?= e($t['order_number']) ?></td><td data-label="Warehouse"><?= e($t['warehouse_code']) ?></td>
            <td data-label="Picker"><?= e($t['assigned_name'] ?? 'Unassigned') ?></td><td data-label="Picked" class="text-end"><?= e(Qty::format(Qty::fromDb($t['picked_total']))) ?> / <?= e(Qty::format(Qty::fromDb($t['required_total']))) ?></td>
            <td data-label="Status"><?= SalesView::pill((string) $t['status'], FulfillmentService::TASK_STATUSES[$t['status']]) ?><?= $t['approval_stage'] ? '<span class="d-block small text-warning">Waiting for approval</span>' : '' ?></td>
        </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
