<?php
/**
 * Dispatch list; also the Shipment tracking (view=tracking) and Delivery confirmation (view=delivery) screens.
 * @var array<string, mixed> $f @var list<array<string, mixed>> $rows @var string $mode @var list<array<string, mixed>> $providers @var list<array<string, mixed>> $warehouses
 */
use App\Services\Sales\DispatchService;
use App\Support\Qty;
use App\Support\SalesView;

$me = auth_user();
$heading = ['tracking' => ['Shipment tracking', 'The latest manually recorded tracking status of every shipment. Open a shipment to add an update.'],
    'delivery' => ['Delivery confirmation', 'Dispatched shipments not yet confirmed as delivered. A user confirms each delivery — nothing is marked delivered automatically.']][$mode] ?? ['All dispatches', 'Every dispatch with its courier, AWB, tracking and delivery status.'];
?>
<div class="page-head">
    <div><h1><?= e($heading[0]) ?></h1><p><?= e($heading[1]) ?></p></div>
    <div class="page-actions">
        <?php if ($mode !== ''): ?><a class="btn btn-light" href="<?= e(route('sales.dispatches.index')) ?>"><i data-lucide="list" class="icon-sm"></i>All dispatches</a><?php endif; ?>
        <?php if (can('sales_dispatch.export')): ?><a class="btn btn-light" href="<?= e(route('sales.dispatches.index', array_filter($f, 'is_string') + ['export' => 'csv'])) ?>"><i data-lucide="download" class="icon-sm"></i>Export CSV</a><?php endif; ?>
    </div>
</div>
<form method="get" action="<?= e(route('sales.dispatches.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end"><?php if ($mode !== ''): ?><input type="hidden" name="view" value="<?= e($mode) ?>"><?php endif; ?>
    <div class="col-md-3"><label class="form-label small" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Dispatch, AWB, order"></div>
    <?php if ($mode !== 'delivery'): ?><div class="col-md-2"><label class="form-label small" for="f-st">Status</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">All</option><?php foreach (DispatchService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <div class="col-md-2"><label class="form-label small" for="f-tr">Tracking</label><select class="form-select form-select-sm" id="f-tr" name="tracking"><option value="">All</option><?php foreach (DispatchService::TRACKING as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['tracking'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-pr">Provider</label><select class="form-select form-select-sm" id="f-pr" name="provider"><option value="">All</option><?php foreach ($providers as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (string) $f['provider'] === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-wh">Warehouse</label><select class="form-select form-select-sm" id="f-wh" name="warehouse"><option value="">All mine</option><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (string) $f['warehouse'] === (string) $w['id'] ? 'selected' : '' ?>><?= e($w['code']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-1"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'truck', 'text' => $mode === 'delivery' ? 'Nothing is waiting for delivery confirmation.' : 'No dispatches match.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Dispatch</th><th>Order</th><th>Warehouse</th><th>Provider · AWB</th><th class="text-end">Packages · qty</th><th>Tracking</th><th>Expected</th><th>Status</th><?php if ($mode === 'delivery'): ?><th></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr>
            <td data-label="Dispatch"><a class="text-mono fw-semibold" href="<?= e(route('sales.dispatches.show', ['id' => $r['id']])) ?>"><?= e($r['dispatch_no']) ?></a><span class="d-block small text-secondary"><?= e($r['dispatch_date'] ? format_date($r['dispatch_date']) : 'not dispatched') ?></span></td>
            <td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td><td data-label="Warehouse"><?= e($r['warehouse_code']) ?></td>
            <td data-label="Provider" class="small"><?= e($r['provider_name'] ?? DispatchService::MODES[$r['shipping_mode']] ?? '') ?><span class="d-block text-mono"><?= e($r['awb_number'] ?? $r['tracking_number'] ?? '') ?></span></td>
            <td data-label="Packages" class="text-end"><?= (int) $r['package_count'] ?> · <?= e(Qty::format(Qty::fromDb($r['quantity']))) ?></td>
            <td data-label="Tracking"><?= $r['tracking_status'] ? SalesView::pill((string) $r['tracking_status'], DispatchService::TRACKING[$r['tracking_status']]) : '—' ?><?= $r['last_event_at'] ? '<span class="d-block small text-secondary">' . e(format_datetime($r['last_event_at'])) . '</span>' : '' ?></td>
            <td data-label="Expected"><?= $r['actual_delivery_date'] ? '<span class="text-success">' . e(format_date($r['actual_delivery_date'])) . '</span>' : e($r['expected_delivery_date'] ? format_date($r['expected_delivery_date']) : '—') ?></td>
            <td data-label="Status"><?= SalesView::pill((string) $r['status'], DispatchService::STATUSES[$r['status']]) ?></td>
            <?php if ($mode === 'delivery'): ?><td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(route('sales.dispatches.show', ['id' => $r['id']])) ?>#delivery"><i data-lucide="house" class="icon-sm"></i>Confirm</a></td><?php endif; ?>
        </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
