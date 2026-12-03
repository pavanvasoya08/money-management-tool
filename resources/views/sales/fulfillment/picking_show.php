<?php
/**
 * Picking list: suggested location/batch per line (removal policy), confirm picked quantities with optional SKU
 * verification, batches, serials, short-pick reasons and expired-batch exceptions; then verify.
 * @var array<string, mixed> $t @var list<array<string, mixed>> $items @var array<int, list<array<string, mixed>>> $batches @var list<array<string, mixed>> $locations
 * @var list<array<string, mixed>> $pickers @var list<array<string, mixed>> $history @var array<int, bool> $serialTracked
 */
use App\Services\Sales\FulfillmentService;
use App\Support\BusinessDate;
use App\Support\Qty;
use App\Support\SalesView;

$id = (int) $t['id'];
$st = (string) $t['status'];
$editable = in_array($st, ['open', 'picking', 'partially_picked', 'picked'], true) && $t['approval_stage'] === null && can('sales_fulfillment.confirm_picking');
$today = BusinessDate::today();
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($t['picking_no']) ?></h1><p>Order <a class="text-mono" href="<?= e(route('sales.orders.show', ['id' => $t['order_id'], 'tab' => 'picking'])) ?>"><?= e($t['order_number']) ?></a> · <?= e($t['warehouse_code'] . ' · ' . $t['warehouse_name']) ?> · <?= e(format_date($t['picking_date'])) ?> · <?= SalesView::pill($st, FulfillmentService::TASK_STATUSES[$st]) ?></p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('sales.picking.print', ['id' => $id])) ?>" target="_blank" rel="noopener"><i data-lucide="printer" class="icon-sm"></i>Print list</a>
        <?php if (in_array($st, ['partially_picked', 'picked'], true) && $t['approval_stage'] === null && can('sales_fulfillment.confirm_picking')): ?><form method="post" action="<?= e(route('sales.picking.verify', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="clipboard-check" class="icon-sm"></i><?= $st === 'partially_picked' ? 'Verify short pick' : 'Verify pick' ?></button></form><?php endif; ?>
        <?php if ($st === 'verified' && can('sales_fulfillment.manage_packing')): ?><a class="btn btn-primary" href="<?= e(route('sales.packages.create', ['id' => $t['order_id'], 'warehouse' => $t['warehouse_id']])) ?>"><i data-lucide="package-plus" class="icon-sm"></i>Pack</a><?php endif; ?>
    </div>
</div>
<?php if ($t['approval_stage'] !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for <?= $t['approval_stage'] === 'expired_override' ? 'approval to pick from an expired batch' : 'discrepancy approval (short pick)' ?>.<?= $t['approval_request_id'] ? ' <a href="' . e(route('approvals.show', ['id' => $t['approval_request_id']])) . '">Open the request</a>' : '' ?></div><?php endif; ?>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled: <?= e($t['cancel_reason'] ?? '') ?>. The reserved stock stays reserved for the order.</div><?php endif; ?>
<?php if ($st === 'verified'): ?><div class="alert alert-success small"><i data-lucide="circle-check" class="icon-sm"></i> Verified <?= e(format_datetime($t['verified_at'])) ?><?= $t['verified_by_name'] ? ' by ' . e($t['verified_by_name']) : '' ?>. The goods can be packed. Stock is still reserved — it is deducted at dispatch.</div><?php endif; ?>

<form method="post" action="<?= e(route('sales.picking.pick', ['id' => $id])) ?>" data-loading><?= csrf_field() ?>
<div class="card app-card mb-4"><div class="card-header d-flex justify-content-between"><span>Items to pick</span><span class="small text-secondary">Sorted by location</span></div>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Location</th><th>Item</th><th class="text-end">Required</th><th class="text-end">Reserved</th><th>Picked</th><th>Batch / serials</th><th>Checks</th></tr></thead>
        <tbody><?php foreach ($items as $it): $iid = (int) $it['id']; $tracks = (int) $it['tracks_inventory'] === 1; $expired = $it['expiry_date'] !== null && $it['expiry_date'] < $today; ?><tr>
            <td data-label="Location" class="loc-col"><?php if ($editable && $tracks && $locations !== []): ?><select class="form-select form-select-sm" name="lines[<?= $iid ?>][location_id]" aria-label="Location"><option value="">—</option><?php foreach ($locations as $l): ?><option value="<?= (int) $l['id'] ?>" <?= (int) $it['location_id'] === (int) $l['id'] ? 'selected' : '' ?>><?= e($l['code']) ?></option><?php endforeach; ?></select>
                <?php else: ?><span class="text-mono"><?= e($it['location_code'] ?? '—') ?></span><?php endif; ?></td>
            <td data-label="Item"><span class="fw-semibold"><?= e($it['product_name']) ?></span><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?> · line <?= (int) $it['line_no'] ?></span><?php if ($it['suggestion']): ?><span class="d-block small text-secondary"><i data-lucide="lightbulb" class="icon-sm"></i> <?= e($it['suggestion']) ?></span><?php endif; ?></td>
            <td data-label="Required" class="text-end"><?= SalesView::qty($it['required_quantity']) ?> <span class="small text-secondary"><?= e($it['unit']) ?></span></td>
            <td data-label="Reserved" class="text-end"><?= $tracks ? SalesView::qty($it['reserved_quantity']) : '—' ?></td>
            <td data-label="Picked" class="qty-col"><?php if ($editable): ?><input class="form-control form-control-sm text-end<?= invalid("lines.{$iid}.picked_quantity") ?>" name="lines[<?= $iid ?>][picked_quantity]" value="<?= e(Qty::toInput(Qty::fromDb($it['picked_quantity']))) ?>" inputmode="decimal" aria-label="Picked quantity"><?= $view->partial('partials/field-error', ['field' => "lines.{$iid}.picked_quantity"]) ?>
                <?php else: ?><b><?= SalesView::qty($it['picked_quantity']) ?></b><?php endif; ?></td>
            <td data-label="Batch / serials" class="small"><?php if ($tracks && !empty($batches[(int) $it['product_id']]) && $editable): ?><select class="form-select form-select-sm mb-1<?= invalid("lines.{$iid}.batch_id") ?>" name="lines[<?= $iid ?>][batch_id]" aria-label="Batch"><option value="">No batch</option><?php foreach ($batches[(int) $it['product_id']] as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (int) $it['batch_id'] === (int) $b['id'] ? 'selected' : '' ?>><?= e($b['batch_no'] . ($b['expiry_date'] ? ' · exp ' . $b['expiry_date'] : '') . ' · ' . Qty::format(Qty::fromDb($b['qty'])) . ($b['expiry_date'] !== null && $b['expiry_date'] < $today ? ' · EXPIRED' : '') . ($b['status'] === 'on_hold' ? ' · on hold' : '')) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => "lines.{$iid}.batch_id"]) ?>
                <?php elseif ($it['batch_no']): ?><span class="text-mono"><?= e($it['batch_no']) ?></span><?= $it['expiry_date'] ? '<span class="d-block text-secondary">exp ' . e($it['expiry_date']) . '</span>' : '' ?><?php else: ?><?= $tracks ? '—' : 'Not stocked' ?><?php endif; ?>
                <?php if ($tracks && ($serialTracked[$iid] ?? false)): ?><?php if ($editable): ?><textarea class="form-control form-control-sm<?= invalid("lines.{$iid}.serial_numbers") ?>" name="lines[<?= $iid ?>][serial_numbers]" rows="2" placeholder="Serial numbers, one per line" aria-label="Serial numbers"><?= e((string) $it['serial_numbers']) ?></textarea><?= $view->partial('partials/field-error', ['field' => "lines.{$iid}.serial_numbers"]) ?>
                    <?php else: ?><span class="d-block text-mono"><?= nl2br(e((string) $it['serial_numbers'])) ?></span><?php endif; ?><?php endif; ?></td>
            <td data-label="Checks" class="small"><?php if ($editable): ?>
                <input class="form-control form-control-sm mb-1<?= invalid("lines.{$iid}.verify_sku") ?>" name="lines[<?= $iid ?>][verify_sku]" placeholder="Scan / type SKU or barcode" maxlength="100" aria-label="Verify SKU"><?= $view->partial('partials/field-error', ['field' => "lines.{$iid}.verify_sku"]) ?>
                <input class="form-control form-control-sm mb-1<?= invalid("lines.{$iid}.discrepancy_reason") ?>" name="lines[<?= $iid ?>][discrepancy_reason]" value="<?= e((string) $it['discrepancy_reason']) ?>" placeholder="Reason if short" maxlength="255" aria-label="Short pick reason"><?= $view->partial('partials/field-error', ['field' => "lines.{$iid}.discrepancy_reason"]) ?>
                <?php if ($tracks): ?><div class="form-check"><input class="form-check-input" type="checkbox" id="x-<?= $iid ?>" name="lines[<?= $iid ?>][expired_override]" value="1" <?= $it['exception'] !== 'none' ? 'checked' : '' ?>><label class="form-check-label" for="x-<?= $iid ?>">Expired batch — request exception</label></div><?php endif; ?>
                <?php else: ?><?= $it['discrepancy_reason'] ? '<span class="text-warning">Short: ' . e($it['discrepancy_reason']) . '</span>' : '' ?><?php endif; ?>
                <?= $it['exception'] !== 'none' ? '<span class="d-block">' . SalesView::pill((string) $it['exception'], $it['exception'] === 'expired_pending' ? 'Expired — approval pending' : 'Expired — approved') . '</span>' : '' ?>
                <?= $expired && $it['exception'] === 'none' ? '<span class="d-block text-danger">Batch expired</span>' : '' ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($editable): ?><div class="card-body border-top d-flex flex-wrap gap-2 align-items-center"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save picked quantities</button>
        <span class="small text-secondary">Expired or on-hold stock is refused unless an exception is approved. Picking does not move stock — it is deducted when the dispatch is confirmed.</span></div><?php endif; ?>
</div>
</form>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card app-card mb-4"><div class="card-header">Picker</div><div class="card-body">
            <p class="small mb-2"><?= e($t['assigned_name'] ?? 'Unassigned') ?></p>
            <?php if ($pickers !== [] && in_array($st, ['open', 'picking', 'partially_picked', 'picked'], true)): ?><form method="post" action="<?= e(route('sales.picking.assign', ['id' => $id])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
                <select class="form-select form-select-sm" name="assigned_to" aria-label="Picker"><option value="">Unassigned</option><?php foreach ($pickers as $u): ?><option value="<?= (int) $u['id'] ?>" <?= (int) $t['assigned_to'] === (int) $u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
                <button class="btn btn-sm btn-light" type="submit">Assign</button></form><?php endif; ?>
            <?php if ($t['notes']): ?><p class="small mt-3 mb-0"><b>Notes:</b> <?= nl2br(e($t['notes'])) ?></p><?php endif; ?>
        </div></div>
        <?php if (in_array($st, ['open', 'picking', 'partially_picked', 'picked'], true) && can('sales_fulfillment.create_picking')): ?>
        <details class="inline-edit"><summary class="btn btn-light text-danger"><i data-lucide="circle-x" class="icon-sm"></i>Cancel picking list</summary>
            <form method="post" action="<?= e(route('sales.picking.cancel', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">The goods go back to the shelf; the order's reservation is kept.</p>
                <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Cancel picking list</button></form></details><?php endif; ?>
    </div>
    <div class="col-lg-7"><div class="card app-card"><div class="card-header">History</div><div class="card-body">
        <?php if ($history === []): ?><p class="small text-secondary mb-0">No history.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($history as $h): ?><li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div class="small"><?= e($h['description']) ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
    </div></div></div>
</div>
