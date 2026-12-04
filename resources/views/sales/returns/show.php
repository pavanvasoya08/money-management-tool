<?php
/**
 * Return request: workflow position, details, values (estimates), lines, pickup, receipts, inspections with their stock
 * documents, restocking, documents, notes and status history — with the actions the user is allowed to take.
 * @var array<string, mixed> $r @var list<array<string, mixed>> $items @var array<string, int> $values @var array<string, mixed>|null $pickup
 * @var list<array<string, mixed>> $receipts @var list<array<string, mixed>> $inspections @var list<array<string, mixed>> $documents @var list<array<string, mixed>> $notes
 * @var list<array<string, mixed>> $history @var list<array<string, mixed>> $providers @var array<string, mixed>|null $pending @var bool|null $canDecide
 */
use App\Services\Sales\Returns\ReturnDocumentService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Qty;
use App\Support\ReturnView;

$me = auth_user();
$id = (int) $r['id'];
$st = (string) $r['status'];
$X = 'sales_returns.';
$q = static fn (mixed $v): string => ReturnView::qty($v);
$showValues = can($X . 'view_values') && \App\Core\App::fields()->access($me, SalesReturnService::MODULE, 'return_value')->canView();
$left = 0;
foreach ($items as $it) {
    $left += Qty::fromDb($it['quantity']) - Qty::fromDb($it['received_quantity']);
}
$steps = [['Requested', ['requested', 'pending_approval']], ['Approved', ['approved']], ['Pickup', ['pickup_scheduled', 'in_transit']], ['Received', ['received']],
    ['Inspected', ['under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection']], ['Completed', ['completed']]];
$order = ['draft' => -1, 'requested' => 0, 'pending_approval' => 0, 'approved' => 1, 'pickup_scheduled' => 2, 'in_transit' => 2, 'received' => 3, 'under_inspection' => 4, 'accepted' => 4, 'partially_accepted' => 4,
    'rejected_after_inspection' => 4, 'completed' => 5];
$pos = $order[$st] ?? -2;
$openInspection = false;
foreach ($inspections as $ins) {
    $openInspection = $openInspection || $ins['status'] === 'draft' || $ins['restock_status'] === 'pending_approval';
}
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($r['return_no']) ?></h1><p>Order <?= can('sales_orders.view') ? '<a class="text-mono" href="' . e(route('sales.orders.show', ['id' => $r['order_id']])) . '">' . e($r['order_number']) . '</a>' : e($r['order_number']) ?>
        · <?= e(ReturnView::customer($me, $r['customer_business'] ?: $r['customer_name'])) ?> · <?= ReturnView::status($st) ?> <?= ReturnView::pill($r['return_type'], $r['return_type'] === 'full' ? 'Full return' : 'Partial return') ?></p></div>
    <div class="page-actions">
        <?php if ($st === 'draft' && can($X . 'edit_draft')): ?><a class="btn btn-light" href="<?= e(route('sales.returns.edit', ['id' => $id])) ?>"><i data-lucide="pencil" class="icon-sm"></i>Edit</a><?php endif; ?>
        <?php if ($st === 'draft' && can($X . 'create')): ?><form method="post" action="<?= e(route('sales.returns.submit', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="send" class="icon-sm"></i>Submit request</button></form><?php endif; ?>
        <?php if (in_array($st, SalesReturnService::RECEIVABLE, true) && $left > 0 && can($X . 'receive')): ?><a class="btn btn-primary" href="<?= e(route('sales.returns.receive.form', ['id' => $id])) ?>"><i data-lucide="package-check" class="icon-sm"></i>Receive goods</a><?php endif; ?>
        <?php if (in_array($st, ['accepted', 'partially_accepted', 'rejected_after_inspection'], true) && can($X . 'complete') && !$openInspection): ?>
            <form method="post" action="<?= e(route('sales.returns.complete', ['id' => $id])) ?>" data-confirm="Complete this return? It can no longer be changed afterwards."><?= csrf_field() ?><button class="btn btn-success" type="submit"><i data-lucide="flag" class="icon-sm"></i>Complete return</button></form><?php endif; ?>
        <?php if (in_array($st, SalesReturnService::INSPECTED, true) && can('sales_refunds.create')): ?><a class="btn btn-light" href="<?= e(route('sales.refunds.create', ['order_id' => $r['order_id'], 'type' => 'return', 'return_id' => $id])) ?>"><i data-lucide="hand-coins" class="icon-sm"></i>Request refund</a><?php endif; ?>
    </div>
</div>

<ol class="return-steps mb-4" aria-label="Return progress">
    <?php foreach ($steps as $i => [$label, $states]): $cls = $st === 'rejected' || $st === 'cancelled' ? ($i === 0 ? 'done' : '') : ($i < $pos ? 'done' : ($i === $pos ? 'current' : '')); ?>
    <li class="<?= $cls ?>"><span class="return-step-dot"><?= $cls === 'done' ? '<i data-lucide="check" class="icon-sm"></i>' : $i + 1 ?></span><span><?= e($label) ?></span></li>
    <?php endforeach; ?>
</ol>

<?php if ($st === 'pending_approval' && $pending !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for the return approval workflow (step <?= (int) $pending['current_step'] ?>). <a href="<?= e(route('approvals.show', ['id' => $pending['id']])) ?>">Open the request</a></div><?php endif; ?>
<?php if ($st === 'rejected'): ?><div class="alert alert-danger small"><i data-lucide="circle-x" class="icon-sm"></i> Rejected: <?= e($r['rejection_reason'] ?? '') ?></div><?php endif; ?>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled: <?= e($r['cancel_reason'] ?? '') ?></div><?php endif; ?>
<?php if ($st === 'completed'): ?><div class="alert alert-success small"><i data-lucide="flag" class="icon-sm"></i> Completed <?= e(format_datetime($r['completed_at'])) ?>. A completed return cannot be changed. Refunds and credit notes for the accepted goods are requested separately.</div><?php endif; ?>

<?php if (($st === 'requested' && (can($X . 'approve') || can($X . 'reject'))) || ($st === 'pending_approval' && $canDecide)): ?>
<div class="card app-card mb-4 border-warning"><div class="card-header">Decision</div><div class="card-body row g-3">
    <?php if (can($X . 'approve')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.returns.approve', ['id' => $id])) ?>"><?= csrf_field() ?>
        <label class="form-label small" for="ap-c">Comment (optional)</label><input class="form-control form-control-sm mb-2" id="ap-c" name="comment" maxlength="500">
        <button class="btn btn-success" type="submit"><i data-lucide="check" class="icon-sm"></i>Approve return</button></form><?php endif; ?>
    <?php if (can($X . 'reject')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.returns.reject', ['id' => $id])) ?>"><?= csrf_field() ?>
        <label class="form-label small" for="rj-r">Reason for rejecting</label><input class="form-control form-control-sm mb-2<?= invalid('reason') ?>" id="rj-r" name="reason" maxlength="500" required>
        <button class="btn btn-outline-danger" type="submit"><i data-lucide="x" class="icon-sm"></i>Reject return</button></form><?php endif; ?>
    <p class="small text-secondary mb-0 col-12">You cannot decide on a return you requested. Large returns go through the approval workflow when its amount steps are active.</p>
</div></div><?php endif; ?>

<div class="row g-4">
    <div class="col-xl-4">
        <div class="card app-card mb-4"><div class="card-header">Request</div><div class="card-body"><dl class="detail-stack mb-0">
            <div><dt>Reason</dt><dd><?= e($r['reason_name']) ?></dd></div>
            <?php if ($r['customer_comments']): ?><div><dt>Customer comments</dt><dd class="small"><?= nl2br(e($r['customer_comments'])) ?></dd></div><?php endif; ?>
            <div><dt>Requested</dt><dd><?= e(format_date($r['request_date'])) ?><?= $r['expected_return_date'] ? '<span class="d-block small text-secondary">Expected back ' . e(format_date($r['expected_return_date'])) . '</span>' : '' ?></dd></div>
            <div><dt>Channel</dt><dd><?= e($r['platform_name'] ?? SalesOrderService::SOURCES[$r['order_source']] ?? $r['order_source']) ?><?= $r['account_name'] ? '<span class="d-block small text-secondary">' . e($r['account_name']) . '</span>' : '' ?><?= $r['external_return_id'] ? '<span class="d-block small text-mono">' . e($r['external_return_id']) . '</span>' : '' ?></dd></div>
            <div><dt>Invoice</dt><dd class="text-mono"><?= $r['invoice_id'] ? (can('sales_invoices.view') ? '<a href="' . e(route('sales.invoices.show', ['id' => $r['invoice_id']])) . '">' . e($r['invoice_number']) . '</a>' : e($r['invoice_number'])) : 'Not invoiced' ?></dd></div>
            <div><dt>Pickup method</dt><dd><?= e(SalesReturnService::PICKUP_METHODS[$r['pickup_method']] ?? $r['pickup_method']) ?></dd></div>
            <div><dt>Receiving warehouse</dt><dd><?= e($r['warehouse_code'] ? $r['warehouse_code'] . ' · ' . $r['warehouse_name'] : '—') ?></dd></div>
            <div><dt>GST registration</dt><dd class="text-mono small"><?= e($r['gstin'] ?? '—') ?></dd></div>
            <div><dt>Created</dt><dd class="small"><?= e(format_datetime($r['created_at'])) ?> · <?= e($r['created_by_name'] ?? '') ?></dd></div>
            <?php if ($r['approved_at']): ?><div><dt>Approved</dt><dd class="small"><?= e(format_datetime($r['approved_at'])) ?> · <?= e($r['approved_by_name'] ?? '') ?></dd></div><?php endif; ?>
        </dl></div></div>
        <?php if ($showValues): ?>
        <div class="card app-card mb-4"><div class="card-header">Values (estimates)</div><div class="card-body"><dl class="detail-stack mb-2">
            <div><dt>Order total</dt><dd><?= ReturnView::value($me, $values['order_total']) ?><span class="d-block small text-secondary">Discounts <?= ReturnView::value($me, $values['order_discount']) ?> · tax <?= ReturnView::value($me, $values['order_tax']) ?> · shipping <?= ReturnView::value($me, $values['order_shipping']) ?></span></dd></div>
            <div><dt>Returned goods (requested)</dt><dd><?= ReturnView::value($me, $values['return_value']) ?><span class="d-block small text-secondary">Taxable <?= ReturnView::value($me, $values['items_taxable']) ?> · tax <?= ReturnView::value($me, $values['items_tax']) ?> · discounts <?= ReturnView::value($me, $values['items_discount']) ?></span></dd></div>
            <div><dt>Accepted goods</dt><dd><?= ReturnView::value($me, $values['accepted_value']) ?></dd></div>
        </dl><p class="small text-secondary mb-0"><i data-lucide="info" class="icon-sm"></i> Values of the goods from the invoice (or order). Shipping charges are not part of the return value. An accepted return is not a refund — refunds and credit notes are handled separately.</p></div></div>
        <?php endif; ?>
        <?php if (in_array($st, ['draft', 'requested', 'pending_approval', 'approved', 'pickup_scheduled'], true) && can($X . 'cancel')): ?>
        <details class="inline-edit mb-4"><summary class="btn btn-light w-100 text-danger"><i data-lucide="circle-x" class="icon-sm"></i>Cancel return</summary>
            <form method="post" action="<?= e(route('sales.returns.cancel', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">Only before any goods are received.</p>
                <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="500" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Cancel return</button></form></details><?php endif; ?>
    </div>
    <div class="col-xl-8">
        <div class="card app-card mb-4"><div class="card-header">Returned items</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th style="min-width:14rem">Product</th><th class="text-end">Dispatched</th><th class="text-end">Requested</th><th class="text-end">Received</th><th class="text-end">Accepted</th><th class="text-end">Rejected</th><th class="text-end">Damaged</th><th class="text-end">Restocked</th><?php if ($showValues): ?><th class="text-end">Value</th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($items as $it): ?><tr><td data-label="Product"><?= e($it['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?><?= $it['line_reason'] ? ' · ' . e($it['line_reason']) : '' ?></span><?= $it['notes'] ? '<span class="d-block small">' . e($it['notes']) . '</span>' : '' ?><?= !(int) $it['tracks_inventory'] ? '<span class="d-block small text-secondary">Not stock-tracked</span>' : '' ?></td>
            <td data-label="Dispatched" class="text-end"><?= e($q($it['dispatched_quantity'])) ?><?= Qty::fromDb($it['previously_returned']) > 0 ? '<span class="d-block small text-secondary">' . e($q($it['previously_returned'])) . ' returned before</span>' : '' ?></td>
            <td data-label="Requested" class="text-end fw-semibold"><?= e($q($it['quantity'])) ?></td><td data-label="Received" class="text-end"><?= e($q($it['received_quantity'])) ?></td>
            <td data-label="Accepted" class="text-end"><?= e($q($it['accepted_quantity'])) ?></td><td data-label="Rejected" class="text-end"><?= e($q($it['rejected_quantity'])) ?></td>
            <td data-label="Damaged" class="text-end"><?= e($q($it['damaged_quantity'])) ?></td><td data-label="Restocked" class="text-end"><?= e($q($it['restocked_quantity'])) ?></td>
            <?php if ($showValues): ?><td data-label="Value" class="text-end"><?= ReturnView::value($me, Money::fromDb($it['line_value'])) ?></td><?php endif; ?></tr><?php endforeach; ?>
        </tbody></table></div></div>

        <div class="card app-card mb-4"><div class="card-header d-flex justify-content-between"><span>Pickup</span><?= $pickup !== null ? ReturnView::pill((string) $pickup['status'], ucfirst(str_replace('_', ' ', (string) $pickup['status']))) : '' ?></div><div class="card-body">
            <?php if ($pickup !== null && $pickup['status'] !== 'cancelled'): ?><dl class="detail-grid mb-3">
                <div><dt>Method</dt><dd><?= e(SalesReturnService::PICKUP_METHODS[$pickup['pickup_method']] ?? '') ?></dd></div><div><dt>Carrier</dt><dd><?= e($pickup['provider_name'] ?? $pickup['carrier_name'] ?? '—') ?></dd></div>
                <div><dt>Tracking number</dt><dd class="text-mono"><?= e($pickup['tracking_number'] ?? '—') ?></dd></div><div><dt>Pickup date</dt><dd><?= e($pickup['pickup_date'] ? format_date($pickup['pickup_date']) : '—') ?></dd></div>
                <div><dt>Expected delivery</dt><dd><?= e($pickup['expected_delivery_date'] ? format_date($pickup['expected_delivery_date']) : '—') ?></dd></div><div><dt>Picked up</dt><dd><?= e($pickup['picked_up_at'] ? format_date(substr((string) $pickup['picked_up_at'], 0, 10)) : '—') ?></dd></div>
            </dl><?php else: ?><p class="small text-secondary">No pickup arranged<?= $st === 'approved' ? ' yet. Schedule one, or receive the goods directly when the customer brings them.' : '.' ?></p><?php endif; ?>
            <p class="small text-secondary mb-3"><i data-lucide="info" class="icon-sm"></i> Pickups are recorded manually. No courier is booked or tracked automatically.</p>
            <?php if (in_array($st, ['approved', 'pickup_scheduled'], true) && can($X . 'manage_pickup')): ?>
            <details class="inline-edit"<?= $st === 'approved' ? ' open' : '' ?>><summary class="btn btn-light btn-sm"><i data-lucide="calendar-clock" class="icon-sm"></i><?= $st === 'approved' ? 'Schedule pickup' : 'Change pickup details' ?></summary>
            <form method="post" action="<?= e(route('sales.returns.pickup', ['id' => $id])) ?>" class="inline-edit-body row g-2"><?= csrf_field() ?>
                <div class="col-md-4"><label class="form-label small" for="pk-m">Method</label><select class="form-select form-select-sm" id="pk-m" name="pickup_method"><?php foreach (SalesReturnService::PICKUP_METHODS as $k => $l): ?><option value="<?= e($k) ?>" <?= ($pickup['pickup_method'] ?? $r['pickup_method']) === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="form-label small" for="pk-p">Shipping provider</label><select class="form-select form-select-sm" id="pk-p" name="provider_id"><option value="">None / other</option><?php foreach ($providers as $p): ?><option value="<?= (int) $p['id'] ?>" <?= (string) ($pickup['provider_id'] ?? '') === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="form-label small" for="pk-c">Carrier name (if not listed)</label><input class="form-control form-control-sm" id="pk-c" name="carrier_name" maxlength="100" value="<?= e((string) ($pickup['carrier_name'] ?? '')) ?>"></div>
                <div class="col-md-4"><label class="form-label small" for="pk-t">Tracking number</label><input class="form-control form-control-sm<?= invalid('tracking_number') ?>" id="pk-t" name="tracking_number" maxlength="100" value="<?= e((string) ($pickup['tracking_number'] ?? '')) ?>"></div>
                <div class="col-md-4"><label class="form-label small" for="pk-d">Pickup date</label><input class="form-control form-control-sm" type="date" id="pk-d" name="pickup_date" value="<?= e((string) ($pickup['pickup_date'] ?? '')) ?>"></div>
                <div class="col-md-4"><label class="form-label small" for="pk-e">Expected delivery to us</label><input class="form-control form-control-sm" type="date" id="pk-e" name="expected_delivery_date" value="<?= e((string) ($pickup['expected_delivery_date'] ?? '')) ?>"></div>
                <div class="col-12"><input class="form-control form-control-sm" name="notes" maxlength="500" placeholder="Notes (optional)" aria-label="Pickup notes" value="<?= e((string) ($pickup['notes'] ?? '')) ?>"></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Save pickup</button></div></form></details>
            <?php if ($st === 'pickup_scheduled'): ?><div class="d-flex flex-wrap gap-2 mt-3">
                <form method="post" action="<?= e(route('sales.returns.transit', ['id' => $id])) ?>" class="d-flex gap-2"><?= csrf_field() ?><input class="form-control form-control-sm" type="date" name="picked_up_date" aria-label="Picked up on" value="<?= e(\App\Support\BusinessDate::today()) ?>"><button class="btn btn-sm btn-primary text-nowrap" type="submit"><i data-lucide="truck" class="icon-sm"></i>Mark picked up</button></form>
                <form method="post" action="<?= e(route('sales.returns.pickup.cancel', ['id' => $id])) ?>" class="d-flex gap-2"><?= csrf_field() ?><input class="form-control form-control-sm" name="reason" placeholder="Reason" required aria-label="Reason"><button class="btn btn-sm btn-light text-nowrap" type="submit">Cancel pickup</button></form>
            </div><?php endif; ?><?php endif; ?>
        </div></div>

        <div class="card app-card mb-4"><div class="card-header">Receiving and inspection</div>
        <?php if ($receipts === []): ?><div class="card-body small text-secondary">Nothing received yet. Received goods are not added to stock until they are inspected.</div><?php else: ?>
        <div class="card-body vstack gap-3">
        <?php foreach ($receipts as $rc): $ins = null; foreach ($inspections as $x) { if ((int) $x['receipt_id'] === (int) $rc['id'] && $x['status'] !== 'reversed') { $ins = $x; } } ?>
            <div class="border rounded-3 p-3">
                <div class="d-flex flex-wrap justify-content-between gap-2 mb-2"><div><span class="fw-semibold text-mono"><?= e($rc['receipt_no']) ?></span> · <?= e($rc['warehouse_code']) ?> · <?= e(format_date($rc['received_date'])) ?> · <?= e($rc['received_by_name'] ?? '') ?>
                    <span class="d-block small text-secondary"><?= e(SalesReturnService::PACKAGE_CONDITIONS[$rc['package_condition']] ?? '') ?><?= $rc['notes'] ? ' · ' . e($rc['notes']) : '' ?></span></div>
                    <div><?php if ($ins === null || $ins['status'] === 'draft'): ?><?= $ins !== null ? ReturnView::pill('under_inspection', 'Inspection draft') : ReturnView::pill('received', 'Waiting for inspection') ?>
                        <?php if (can($X . 'inspect') && $st !== 'completed'): ?><a class="btn btn-sm btn-primary ms-2" href="<?= e(route('sales.returns.inspect', ['id' => $id, 'receipt' => $rc['id']])) ?>"><i data-lucide="scan-search" class="icon-sm"></i><?= $ins !== null ? 'Continue inspection' : 'Inspect' ?></a><?php endif; ?>
                    <?php else: ?><?= ReturnView::pill('accepted', 'Inspected ' . format_date($ins['inspection_date'])) ?><?php endif; ?></div></div>
                <ul class="small mb-2 ps-3"><?php foreach ($rc['items'] as $x): ?><li><?= e($x['product_name']) ?> — <?= e($q($x['quantity'])) ?><?= $x['batch_no'] ? ' · batch ' . e($x['batch_no']) : '' ?><?= $x['serial_numbers'] ? ' · serials ' . e(str_replace("\n", ', ', (string) $x['serial_numbers'])) : '' ?></li><?php endforeach; ?></ul>
                <?php if ($ins !== null && $ins['status'] === 'completed'): ?>
                <div class="table-responsive"><table class="table table-sm mb-2"><thead><tr><th>Product</th><th>Outcome</th><th class="text-end">Qty</th><th>Stock</th><th>Notes</th></tr></thead><tbody>
                <?php foreach ($ins['items'] as $ii): ?><tr><td><?= e($ii['product_name']) ?></td><td><?= ReturnView::outcome((string) $ii['outcome']) ?></td><td class="text-end"><?= e($q($ii['quantity'])) ?></td>
                    <td class="small"><?= $ii['stock_state'] === null ? ($ii['outcome'] === 'rejected' ? 'Not taken into stock' : 'Not stock-tracked') : ($ii['stock_state'] === 'damaged' ? 'Damaged stock' : ($ii['outcome'] === 'sellable' ? (Qty::fromDb($ii['restocked_quantity']) >= Qty::fromDb($ii['quantity']) ? 'Restocked — available' : 'Quarantine — restock pending') : 'Quarantine')) ?><?= $ii['location_code'] && $ii['stock_state'] !== null ? ' · ' . e($ii['location_code']) : '' ?></td><td class="small"><?= e($ii['notes'] ?? '') ?></td></tr><?php endforeach; ?>
                </tbody></table></div>
                <div class="d-flex flex-wrap align-items-center gap-2 small">
                    <span class="text-mono"><?= e($ins['inspection_no']) ?></span> · <?= e($ins['inspector_name'] ?? '') ?>
                    <?php if ($ins['entry_no']): ?> · Stock document <?= can('inventory.view') ? '<a class="text-mono" href="' . e(route('inventory.inward.show', ['id' => $ins['inventory_entry_id']])) . '">' . e($ins['entry_no']) . '</a>' : '<span class="text-mono">' . e($ins['entry_no']) . '</span>' ?><?php endif; ?>
                    <?php if ($ins['adjustment_no']): ?> · Restock <?= can('inventory.view') ? '<a class="text-mono" href="' . e(route('inventory.adjustments.show', ['id' => $ins['restock_adjustment_id']])) . '">' . e($ins['adjustment_no']) . '</a>' : '<span class="text-mono">' . e($ins['adjustment_no']) . '</span>' ?><?php endif; ?>
                    <?php if ($ins['restock_status'] === 'pending_approval'): ?> · <?= ReturnView::pill('pending_approval', 'Restock waiting for approval') ?><?php elseif ($ins['restock_status'] === 'rejected'): ?> · <?= ReturnView::pill('rejected', 'Restock rejected') ?><?php endif; ?>
                </div>
                <?php if ($ins['restockable'] > 0 && in_array($ins['restock_status'], ['none', 'rejected'], true) && $st !== 'completed' && can($X . 'restock')): ?>
                <form method="post" action="<?= e(route('sales.returns.restock', ['id' => $id, 'inspection' => $ins['id']])) ?>" class="mt-2" data-confirm="Move <?= e(Qty::format($ins['restockable'])) ?> sellable unit(s) from quarantine into available stock?"><?= csrf_field() ?>
                    <button class="btn btn-sm btn-success" type="submit"><i data-lucide="package-plus" class="icon-sm"></i>Restock <?= e(Qty::format($ins['restockable'])) ?> sellable</button> <span class="small text-secondary ms-1">Moves them from quarantine to available stock (with approval when the restock workflow applies).</span></form><?php endif; ?>
                <?php if (!in_array($ins['restock_status'], ['restocked', 'pending_approval'], true) && $st !== 'completed' && can($X . 'reverse_inspection')): ?>
                <details class="inline-edit mt-2"><summary class="small text-danger">Reverse this inspection</summary><form method="post" action="<?= e(route('sales.returns.reverse', ['id' => $id, 'inspection' => $ins['id']])) ?>" class="inline-edit-body d-flex gap-2"><?= csrf_field() ?>
                    <input class="form-control form-control-sm" name="reason" placeholder="Reason (required)" required maxlength="500" aria-label="Reason"><button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Reverse stock document</button></form></details><?php endif; ?>
                <?php endif; ?>
            </div>
        <?php endforeach; ?></div><?php endif; ?></div>

        <div class="row g-4">
            <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Documents</div><div class="card-body">
                <?php if ($documents === []): ?><p class="small text-secondary">No documents.</p><?php else: ?><ul class="list-unstyled small mb-3"><?php foreach ($documents as $doc): ?><li class="d-flex justify-content-between gap-2 py-1 border-bottom"><span><a href="<?= e(route('sales.returns.document', ['doc' => $doc['id']])) ?>"><?= e($doc['title']) ?></a><span class="d-block text-secondary"><?= e(ReturnDocumentService::TYPES[$doc['document_type']] ?? '') ?> · <?= e(format_datetime($doc['created_at'])) ?></span></span>
                    <?php if (can($X . 'manage_documents') && $st !== 'completed'): ?><form method="post" action="<?= e(route('sales.returns.document.archive', ['doc' => $doc['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="reason" value="Archived from the return"><button class="btn btn-link btn-sm p-0 text-secondary" type="submit" aria-label="Archive">Archive</button></form><?php endif; ?></li><?php endforeach; ?></ul><?php endif; ?>
                <?php if (can($X . 'manage_documents') && $st !== 'completed'): ?><form method="post" action="<?= e(route('sales.returns.upload', ['id' => $id])) ?>" enctype="multipart/form-data" class="vstack gap-2"><?= csrf_field() ?>
                    <select class="form-select form-select-sm" name="document_type" aria-label="Document type"><?php foreach (ReturnDocumentService::TYPES as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select>
                    <input class="form-control form-control-sm" name="title" maxlength="150" placeholder="Title (optional)" aria-label="Title"><input class="form-control form-control-sm" type="file" name="file" required aria-label="File">
                    <button class="btn btn-sm btn-light" type="submit"><i data-lucide="upload" class="icon-sm"></i>Upload</button><span class="form-text">PDF, images or office documents; checked by content and size, stored privately.</span></form><?php endif; ?>
            </div></div></div>
            <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Notes and history</div><div class="card-body">
                <?php if (can($X . 'add_notes')): ?><form method="post" action="<?= e(route('sales.returns.note', ['id' => $id])) ?>" class="d-flex gap-2 mb-3"><?= csrf_field() ?><input class="form-control form-control-sm" name="note" maxlength="5000" placeholder="Add a note" required aria-label="Note"><button class="btn btn-sm btn-light" type="submit">Add</button></form><?php endif; ?>
                <ul class="timeline small mb-0">
                    <?php foreach ($notes as $n): ?><li><span class="text-secondary"><?= e(format_datetime($n['created_at'])) ?> · <?= e($n['user_name'] ?? 'System') ?></span><span class="d-block"><?= nl2br(e($n['note'])) ?></span></li><?php endforeach; ?>
                    <?php if (can($X . 'view_history')): foreach (array_reverse($history) as $h): ?><li><span class="text-secondary"><?= e(format_datetime($h['created_at'])) ?> · <?= e($h['user_name'] ?? 'System') ?></span><span class="d-block"><?= $h['from_status'] ? e(SalesReturnService::STATUSES[$h['from_status']] ?? $h['from_status']) . ' → ' : '' ?><strong><?= e(SalesReturnService::STATUSES[$h['to_status']] ?? $h['to_status']) ?></strong><?= $h['note'] ? ' — ' . e($h['note']) : '' ?></span></li><?php endforeach; endif; ?>
                </ul>
            </div></div></div>
        </div>
    </div>
</div>
