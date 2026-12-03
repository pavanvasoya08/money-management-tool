<?php
/**
 * Fulfillment dashboard: what is reserved and waiting to be picked, open picking lists and packed goods, limited to
 * the user's warehouses.
 * @var array<string, int|null> $tiles @var list<array<string, mixed>> $toPick @var list<array<string, mixed>> $tasks @var list<array<string, mixed>> $packages
 */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;
use App\Support\SalesView;

$cards = [
    ['Orders to pick', $tiles['to_pick'], 'list-todo', 'tone-blue', null],
    ['Picking in progress', $tiles['open_picks'], 'clipboard-list', 'tone-violet', route('sales.picking.index', ['status' => 'open'])],
    ['Picked — to verify', $tiles['to_verify'], 'clipboard-check', 'tone-amber', route('sales.picking.index', ['status' => 'picked'])],
    ['Being packed', $tiles['packing'], 'package-open', 'tone-blue', route('sales.packing.index', ['status' => 'open'])],
    ['Packed — ready for dispatch', $tiles['packed'], 'package-check', 'tone-green', route('sales.packing.index', ['status' => 'packed'])],
    ['Dispatched today', $tiles['dispatch_today'], 'truck', 'tone-slate', can('sales_dispatch.view') ? route('sales.dispatches.index', ['from' => \App\Support\BusinessDate::today(), 'to' => \App\Support\BusinessDate::today()]) : null],
];
?>
<div class="page-head">
    <div><h1>Fulfillment</h1><p>Pick reserved stock, verify it, pack it and hand it to dispatch. Stock leaves the inventory only when a dispatch is confirmed.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('sales.picking.index')) ?>"><i data-lucide="clipboard-list" class="icon-sm"></i>Picking lists</a>
        <a class="btn btn-light" href="<?= e(route('sales.packing.index')) ?>"><i data-lucide="package" class="icon-sm"></i>Packing</a>
        <?php if (can('sales_dispatch.view')): ?><a class="btn btn-light" href="<?= e(route('sales.dispatch.dashboard')) ?>"><i data-lucide="truck" class="icon-sm"></i>Dispatch</a><?php endif; ?>
    </div>
</div>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?php foreach ($cards as [$label, $value, $icon, $tone, $url]): $tag = $url !== null ? 'a' : 'div'; ?><<?= $tag ?> class="stat-card" <?= $url !== null ? 'href="' . e($url) . '"' : '' ?>><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= $value === null ? '—' : number_format((int) $value) ?></span></<?= $tag ?>><?php endforeach; ?>
</div></div></div>
<div class="row g-4">
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Reserved and waiting to be picked</div>
        <?php if ($toPick === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'Nothing waiting. Confirmed orders appear here once their stock is reserved.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Warehouse</th><th class="text-end">Quantity</th><th></th></tr></thead><tbody>
            <?php foreach ($toPick as $r): ?><tr><td data-label="Order"><a class="text-mono fw-semibold" href="<?= e(route('sales.orders.show', ['id' => $r['id'], 'tab' => 'picking'])) ?>"><?= e($r['order_number']) ?></a><span class="d-block small text-secondary"><?= e(format_date($r['order_date'])) ?></span></td>
                <td data-label="Warehouse"><?= e($r['warehouse_code']) ?></td><td data-label="Quantity" class="text-end"><?= e(Qty::format(Qty::fromDb($r['qty']))) ?></td>
                <td class="text-end"><?php if (can('sales_fulfillment.create_picking')): ?><form method="post" action="<?= e(route('sales.picking.create', ['id' => $r['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="warehouse_id" value="<?= (int) $r['warehouse_id'] ?>"><button class="btn btn-sm btn-light" type="submit"><i data-lucide="clipboard-plus" class="icon-sm"></i>Create picking list</button></form><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Open picking lists</div>
        <?php if ($tasks === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'clipboard-list', 'text' => 'No open picking lists.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Picking list</th><th>Order</th><th>Picker</th><th>Progress</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($tasks as $t): ?><tr><td data-label="Picking list"><a class="text-mono fw-semibold" href="<?= e(route('sales.picking.show', ['id' => $t['id']])) ?>"><?= e($t['picking_no']) ?></a><span class="d-block small text-secondary"><?= e($t['warehouse_code']) ?></span></td>
                <td data-label="Order" class="text-mono"><?= e($t['order_number']) ?></td><td data-label="Picker"><?= e($t['assigned_name'] ?? 'Unassigned') ?></td>
                <td data-label="Progress"><?= e(Qty::format(Qty::fromDb($t['picked_total']))) ?> / <?= e(Qty::format(Qty::fromDb($t['required_total']))) ?></td><td data-label="Status"><?= SalesView::pill((string) $t['status'], FulfillmentService::TASK_STATUSES[$t['status']]) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-12"><div class="card app-card"><div class="card-header">Packed — waiting for dispatch</div>
        <?php if ($packages === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'package', 'text' => 'No packed packages waiting.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Package</th><th>Order</th><th>Warehouse</th><th>Type</th><th class="text-end">Weight</th><th class="text-end">Quantity</th><th></th></tr></thead><tbody>
            <?php foreach ($packages as $p): ?><tr><td data-label="Package"><a class="text-mono fw-semibold" href="<?= e(route('sales.packages.show', ['id' => $p['id']])) ?>"><?= e($p['package_ref']) ?></a></td><td data-label="Order" class="text-mono"><?= e($p['order_number']) ?></td>
                <td data-label="Warehouse"><?= e($p['warehouse_code']) ?></td><td data-label="Type"><?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? $p['package_type']) ?></td><td data-label="Weight" class="text-end"><?= $p['weight_kg'] !== null ? e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '—' ?></td>
                <td data-label="Quantity" class="text-end"><?= e(Qty::format(Qty::fromDb($p['quantity']))) ?></td>
                <td class="text-end"><?php if ($p['dispatch_id'] ?? null): ?><?php elseif (can('sales_dispatch.create_dispatch')): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.dispatches.create', ['order' => $p['order_id']])) ?>"><i data-lucide="truck" class="icon-sm"></i>Dispatch</a><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
