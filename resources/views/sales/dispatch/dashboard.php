<?php
/**
 * Dispatch dashboard: dispatches by status and provider, overdue shipments and packed orders ready to ship.
 * @var array<string, int> $byStatus @var list<array<string, mixed>> $byProvider @var list<array<string, mixed>> $overdue @var list<array<string, mixed>> $ready @var list<array<string, mixed>> $recent
 */
use App\Services\Sales\DispatchService;
use App\Support\SalesView;

$list = static fn (array $q = []): string => route('sales.dispatches.index', $q);
$tiles = [
    ['Draft', $byStatus['draft'], 'file-pen', 'tone-slate', $list(['status' => 'draft'])],
    ['Pending approval', $byStatus['pending_approval'], 'hourglass', 'tone-violet', $list(['status' => 'pending_approval'])],
    ['Approved — to ship', $byStatus['approved'], 'stamp', 'tone-blue', $list(['status' => 'approved'])],
    ['In transit', $byStatus['dispatched'], 'truck', 'tone-blue', $list(['status' => 'dispatched'])],
    ['Delivered', $byStatus['delivered'], 'house', 'tone-green', $list(['status' => 'delivered'])],
    ['Failed / RTO', $byStatus['failed'], 'triangle-alert', 'tone-red', $list(['status' => 'failed'])],
];
?>
<div class="page-head">
    <div><h1>Dispatch</h1><p>Shipments leaving your warehouses. Courier details and tracking are entered by hand — there is no live courier connection.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e($list()) ?>"><i data-lucide="list" class="icon-sm"></i>All dispatches</a>
        <a class="btn btn-light" href="<?= e($list(['view' => 'tracking'])) ?>"><i data-lucide="map-pinned" class="icon-sm"></i>Tracking</a>
        <?php if (can('sales_dispatch.confirm_delivery')): ?><a class="btn btn-light" href="<?= e($list(['view' => 'delivery'])) ?>"><i data-lucide="house" class="icon-sm"></i>Delivery confirmation</a><?php endif; ?>
    </div>
</div>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?php foreach ($tiles as [$label, $value, $icon, $tone, $url]): ?><a class="stat-card" href="<?= e($url) ?>"><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= number_format((int) $value) ?></span></a><?php endforeach; ?>
</div></div></div>
<div class="row g-4">
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Packed and ready to dispatch</div>
        <?php if ($ready === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'package-check', 'text' => can('sales_dispatch.create_dispatch') ? 'No packed packages waiting.' : 'You cannot create dispatches.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Warehouse</th><th class="text-end">Packages</th><th></th></tr></thead><tbody>
            <?php foreach ($ready as $r): ?><tr><td data-label="Order" class="text-mono fw-semibold"><?= e($r['order_number']) ?></td><td data-label="Warehouse"><?= e($r['warehouse_code']) ?></td><td data-label="Packages" class="text-end"><?= (int) $r['packages'] ?></td>
                <td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(route('sales.dispatches.create', ['order' => $r['id']])) ?>"><i data-lucide="truck" class="icon-sm"></i>Dispatch</a></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Past expected delivery</div>
        <?php if ($overdue === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'No shipment is past its expected delivery date.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Dispatch</th><th>Order</th><th>Expected</th><th>Tracking</th></tr></thead><tbody>
            <?php foreach ($overdue as $r): ?><tr><td data-label="Dispatch"><a class="text-mono fw-semibold" href="<?= e(route('sales.dispatches.show', ['id' => $r['id']])) ?>"><?= e($r['dispatch_no']) ?></a></td><td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td>
                <td data-label="Expected" class="text-danger"><?= e(format_date($r['expected_delivery_date'])) ?></td><td data-label="Tracking"><?= $r['tracking_status'] ? SalesView::pill((string) $r['tracking_status'], DispatchService::TRACKING[$r['tracking_status']]) : '—' ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">By provider</div>
        <?php if ($byProvider === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'building-2', 'text' => 'Nothing dispatched yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Provider</th><th class="text-end">Shipped</th><th class="text-end">Delivered</th><th class="text-end">Failed</th></tr></thead><tbody>
            <?php foreach ($byProvider as $r): ?><tr><td><?= e($r['name']) ?></td><td class="text-end"><?= (int) $r['n'] ?></td><td class="text-end"><?= (int) $r['delivered'] ?></td><td class="text-end"><?= (int) $r['failed'] ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">Recent dispatches</div>
        <?php if ($recent === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'truck', 'text' => 'No dispatches yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Dispatch</th><th>Order</th><th>Provider · AWB</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($recent as $r): ?><tr><td data-label="Dispatch"><a class="text-mono fw-semibold" href="<?= e(route('sales.dispatches.show', ['id' => $r['id']])) ?>"><?= e($r['dispatch_no']) ?></a><span class="d-block small text-secondary"><?= e($r['dispatch_date'] ? format_date($r['dispatch_date']) : 'not dispatched') ?></span></td>
                <td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td><td data-label="Provider" class="small"><?= e($r['provider_name'] ?? DispatchService::MODES[$r['shipping_mode']] ?? '') ?><span class="d-block text-mono"><?= e($r['awb_number'] ?? '') ?></span></td>
                <td data-label="Status"><?= SalesView::pill((string) $r['status'], DispatchService::STATUSES[$r['status']]) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
