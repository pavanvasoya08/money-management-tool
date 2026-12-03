<?php
/**
 * Sales dashboard. Order value is NOT revenue — invoices are on the invoice dashboard and payment records come later.
 * @var array<string, mixed> $s @var array<string, mixed> $f @var array<string, int>|null $imports
 */
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Qty;
use App\Support\SalesView;

$list = static fn (array $q = []): string => route('sales.orders.index', $q + array_filter(array_intersect_key($f, array_flip(['from', 'to', 'source', 'platform', 'account', 'gst', 'warehouse', 'customer']))));
$st = $s['status'];
$tiles = [
    ['Total orders', $s['counts']['total'], 'receipt', 'tone-blue', $list(), null],
    ['Today', $s['counts']['today'], 'calendar-check', 'tone-blue', route('sales.orders.index', ['from' => \App\Support\BusinessDate::today(), 'to' => \App\Support\BusinessDate::today()]), null],
    ['This month', $s['counts']['month'], 'calendar-range', 'tone-blue', route('sales.orders.index', ['from' => substr(\App\Support\BusinessDate::today(), 0, 8) . '01']), null],
    ['Draft', $st['draft'], 'file-pen', 'tone-slate', $list(['status' => 'draft']), null],
    ['Pending confirmation', $st['pending_confirmation'], 'hourglass', 'tone-violet', $list(['status' => 'pending_confirmation']), 'Waiting for approval'],
    ['Confirmed', $st['confirmed'], 'circle-check', 'tone-green', $list(['status' => 'confirmed']), 'Stock reserved'],
    ['Processing', $st['processing'], 'loader', 'tone-blue', $list(['status' => 'processing']), null],
    ['Ready for fulfillment', $st['ready_for_fulfillment'], 'package-check', 'tone-green', $list(['status' => 'ready_for_fulfillment']), null],
    ['Partially dispatched', $st['partially_fulfilled'], 'truck', 'tone-amber', $list(['status' => 'partially_fulfilled']), 'Some quantities still to dispatch'],
    ['Dispatched', $st['fulfilled'], 'truck', 'tone-slate', $list(['status' => 'fulfilled']), 'Everything dispatched'],
    ['Delivered', $s['stages']['delivered'] ?? 0, 'house', 'tone-green', can('sales_dispatch.view') ? route('sales.dispatches.index', ['status' => 'delivered']) : null, 'Delivery confirmed by a user for every shipment'],
    ['On hold', $st['on_hold'], 'circle-pause', 'tone-amber', $list(['status' => 'on_hold']), null],
    ['Cancelled', $st['cancelled'], 'circle-x', 'tone-red', $list(['status' => 'cancelled']), null],
];
$t = $s['totals'];
?>
<div class="page-head">
    <div><h1>Sales dashboard</h1><p>Orders from every channel — manual, marketplace, website and offline — in one place.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('sales.orders.index')) ?>"><i data-lucide="list" class="icon-sm"></i>All orders</a>
        <?php if (can('sales_orders.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.orders.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New order</a><?php endif; ?>
    </div>
</div>
<?= $view->partial('sales/_filters', ['f' => $f, 'opt' => $opt, 'customers' => $customers, 'action' => route('sales.dashboard')]) ?>

<?php if ($s['attention']['review'] + $s['attention']['approvals'] + $s['attention']['marketplace_cancelled'] + ($imports['open_errors'] ?? 0) > 0): ?>
<div class="alert alert-warning small d-flex flex-wrap gap-3 align-items-center"><i data-lucide="triangle-alert" class="icon-sm"></i>
    <?php if ($s['attention']['review']): ?><span><?= (int) $s['attention']['review'] ?> draft(s) need a tax review</span><?php endif; ?>
    <?php if ($s['attention']['approvals']): ?><span><?= (int) $s['attention']['approvals'] ?> order(s) waiting for approval</span><?php endif; ?>
    <?php if ($s['attention']['marketplace_cancelled']): ?><span><?= (int) $s['attention']['marketplace_cancelled'] ?> order(s) cancelled on the marketplace</span><?php endif; ?>
    <?php if (($imports['open_errors'] ?? 0) > 0): ?><a href="<?= e(route('sales.imports.index')) ?>"><?= (int) $imports['open_errors'] ?> import exception(s)</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="card app-card mb-4"><div class="card-header">Orders</div>
    <div class="card-body"><div class="kpi-group product-kpis">
        <?php foreach ($tiles as [$label, $value, $icon, $tone, $url, $hint]): $tag = $url !== null ? 'a' : 'div'; ?>
            <<?= $tag ?> class="stat-card" <?= $url !== null ? 'href="' . e($url) . '"' : '' ?> <?= $hint ? 'title="' . e($hint) . '"' : '' ?>><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= $value === null ? '—' : number_format((int) $value) ?></span><?php if ($hint): ?><span class="stat-hint small text-secondary"><?= e($hint) ?></span><?php endif; ?></<?= $tag ?>>
        <?php endforeach; ?>
    </div></div>
</div>

<div class="card app-card mb-4"><div class="card-header">Order value (excluding cancelled and rejected orders)</div>
    <div class="card-body">
        <div class="kpi-group product-kpis">
            <div class="stat-card"><span class="stat-icon tone-blue"><i data-lucide="hash"></i></span><span class="stat-label">Quantity ordered</span><span class="stat-value"><?= e(Qty::format(Qty::fromDb($t['quantity']))) ?></span></div>
            <div class="stat-card"><span class="stat-icon tone-blue"><i data-lucide="indian-rupee"></i></span><span class="stat-label">Order value</span><span class="stat-value"><?= SalesView::amount(auth_user(), Money::toDb($t['value'])) ?></span></div>
            <div class="stat-card"><span class="stat-icon tone-amber"><i data-lucide="badge-percent"></i></span><span class="stat-label">Discounts</span><span class="stat-value"><?= SalesView::amount(auth_user(), Money::toDb($t['discount'])) ?></span></div>
            <div class="stat-card"><span class="stat-icon tone-violet"><i data-lucide="percent"></i></span><span class="stat-label">Tax on orders</span><span class="stat-value"><?= SalesView::amount(auth_user(), Money::toDb($t['tax'])) ?></span></div>
            <div class="stat-card"><span class="stat-icon tone-slate"><i data-lucide="truck"></i></span><span class="stat-label">Shipping charged</span><span class="stat-value"><?= SalesView::amount(auth_user(), Money::toDb($t['shipping'])) ?></span></div>
        </div>
        <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Order value is what customers ordered — it is <b>not revenue</b>. Invoiced amounts are on the invoice dashboard; paid and outstanding amounts need payment records (later phases). The payment status below is only what was recorded on the orders.</p>
    </div>
</div>

<div class="row g-4">
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">By channel</div>
        <?php if ($s['by_platform'] === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'store', 'text' => 'No orders yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Platform / source</th><th class="text-end">Orders</th><th class="text-end">Order value</th></tr></thead><tbody>
            <?php foreach ($s['by_platform'] as $r): ?><tr><td><?= e($r['name']) ?> <span class="small text-secondary">· <?= e(SalesOrderService::SOURCES[$r['order_source']] ?? $r['order_source']) ?></span></td><td class="text-end"><?= (int) $r['n'] ?></td><td class="text-end"><?= SalesView::amount(auth_user(), $r['value']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">By seller account</div>
        <?php if ($s['by_account'] === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'user-round', 'text' => 'No orders for seller accounts yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Seller account</th><th class="text-end">Orders</th><th class="text-end">Order value</th></tr></thead><tbody>
            <?php foreach ($s['by_account'] as $r): ?><tr><td><?= e($r['name']) ?> <span class="small text-mono text-secondary"><?= e($r['account_code']) ?></span></td><td class="text-end"><?= (int) $r['n'] ?></td><td class="text-end"><?= SalesView::amount(auth_user(), $r['value']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-4"><div class="card app-card h-100"><div class="card-header">Payment status recorded on orders</div><div class="card-body">
        <?php if ($s['payments'] === []): ?><p class="small text-secondary mb-0">No orders.</p><?php else: ?><ul class="list-unstyled mb-0">
            <?php foreach ($s['payments'] as $k => $p): ?><li class="d-flex justify-content-between py-1"><span><?= SalesView::payment((string) $k) ?></span><span class="small"><?= (int) $p['n'] ?> · <?= SalesView::amount(auth_user(), Money::toDb($p['value'])) ?></span></li><?php endforeach; ?>
        </ul><?php endif; ?></div></div></div>
    <div class="col-xl-8"><div class="card app-card h-100"><div class="card-header">Recent orders</div>
        <?php if ($s['recent'] === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'receipt', 'text' => 'No orders yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Customer</th><th>Date</th><th>Status</th><th class="text-end">Total</th></tr></thead><tbody>
            <?php foreach ($s['recent'] as $r): ?><tr><td data-label="Order"><a class="fw-semibold text-mono" href="<?= e(route('sales.orders.show', ['id' => $r['id']])) ?>"><?= e($r['order_number']) ?></a><span class="d-block small text-secondary"><?= e($r['platform_name'] ?? SalesOrderService::SOURCES[$r['order_source']]) ?></span></td>
                <td data-label="Customer"><?= e(SalesView::customer(auth_user(), 'customer_name', $r['customer_name']) ?: '—') ?></td><td data-label="Date"><?= e(format_date($r['order_date'])) ?></td><td data-label="Status"><?= SalesView::status((string) $r['status']) ?></td>
                <td data-label="Total" class="text-end"><?= SalesView::amount(auth_user(), $r['grand_total'], (string) $r['currency']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
