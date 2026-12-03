<?php
/** Packing: verified picks waiting to be packed and all packages. @var array<string, mixed> $f @var list<array<string, mixed>> $rows @var list<array<string, mixed>> $warehouses @var list<array<string, mixed>> $waiting */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;
use App\Support\SalesView;
?>
<div class="page-head">
    <div><h1>Packing</h1><p>Pack verified picks into one or more packages per order. Each package gets a reference, type, weight and dimensions.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.fulfillment.dashboard')) ?>"><i data-lucide="layout-dashboard" class="icon-sm"></i>Fulfillment</a></div>
</div>
<?php if ($waiting !== []): ?><div class="card app-card mb-4"><div class="card-header">Picked and verified — waiting to be packed</div>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Warehouse</th><th class="text-end">Picked</th><th class="text-end">Packed</th><th></th></tr></thead><tbody>
        <?php foreach ($waiting as $w): ?><tr><td data-label="Order" class="text-mono fw-semibold"><?= e($w['order_number']) ?></td><td data-label="Warehouse"><?= e($w['warehouse_code']) ?></td><td data-label="Picked" class="text-end"><?= e(Qty::format(Qty::fromDb($w['picked']))) ?></td><td data-label="Packed" class="text-end"><?= e(Qty::format(Qty::fromDb($w['packed']))) ?></td>
            <td class="text-end"><?php if (can('sales_fulfillment.manage_packing')): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.packages.create', ['id' => $w['id'], 'warehouse' => $w['warehouse_id']])) ?>"><i data-lucide="package-plus" class="icon-sm"></i>New package</a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div><?php endif; ?>
<form method="get" action="<?= e(route('sales.packing.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="f-status">Status</label><select class="form-select form-select-sm" id="f-status" name="status"><option value="">All</option><?php foreach (FulfillmentService::PACKAGE_STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-3"><label class="form-label small" for="f-wh">Warehouse</label><select class="form-select form-select-sm" id="f-wh" name="warehouse"><option value="">All my warehouses</option><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (string) $f['warehouse'] === (string) $w['id'] ? 'selected' : '' ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'package', 'text' => 'No packages yet.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Package</th><th>Date</th><th>Order</th><th>Warehouse</th><th>Type</th><th class="text-end">Weight</th><th class="text-end">Lines · qty</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $p): ?><tr><td data-label="Package"><a class="text-mono fw-semibold" href="<?= e(route('sales.packages.show', ['id' => $p['id']])) ?>"><?= e($p['package_ref']) ?></a><span class="d-block small text-secondary">No. <?= (int) $p['package_no'] ?> of the order</span></td>
            <td data-label="Date"><?= e(format_date($p['packing_date'])) ?></td><td data-label="Order" class="text-mono"><?= e($p['order_number']) ?></td><td data-label="Warehouse"><?= e($p['warehouse_code']) ?></td>
            <td data-label="Type"><?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? $p['package_type']) ?></td><td data-label="Weight" class="text-end"><?= $p['weight_kg'] !== null ? e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '—' ?></td>
            <td data-label="Lines" class="text-end"><?= (int) $p['lines'] ?> · <?= e(Qty::format(Qty::fromDb($p['quantity']))) ?></td><td data-label="Status"><?= SalesView::pill((string) $p['status'], FulfillmentService::PACKAGE_STATUSES[$p['status']]) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</div>
