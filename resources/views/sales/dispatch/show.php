<?php
/**
 * Shipment details: shipping data, packages and items, confirmation (approvals → stock deduction through the
 * inventory module), manual tracking, delivery confirmation with proof of delivery, documents and history.
 * @var array<string, mixed> $d @var list<array<string, mixed>> $items @var list<array<string, mixed>> $packages @var list<array<string, mixed>> $tracking
 * @var list<array<string, mixed>> $history @var list<array<string, mixed>> $providers @var list<array<string, mixed>> $invoices @var list<array<string, mixed>> $documents
 * @var array<string, mixed>|null $pending @var \App\Services\Sales\Shipping\ShippingAdapterInterface $adapter
 */
use App\Core\App;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Support\BusinessDate;
use App\Support\SalesView;

$me = auth_user();
$id = (int) $d['id'];
$st = (string) $d['status'];
$charges = App::fields()->access($me, DispatchService::MODULE, 'shipping_charges');
$receiver = App::fields()->access($me, DispatchService::MODULE, 'receiver_details');
$X = 'sales_dispatch.';
$trackable = in_array($st, ['dispatched', 'failed'], true);
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($d['dispatch_no']) ?></h1><p>Order <?= can('sales_orders.view') ? '<a class="text-mono" href="' . e(route('sales.orders.show', ['id' => $d['order_id'], 'tab' => 'dispatch'])) . '">' . e($d['order_number']) . '</a>' : e($d['order_number']) ?> · <?= e($d['warehouse_code'] . ' · ' . $d['warehouse_name']) ?> · <?= SalesView::pill($st, DispatchService::STATUSES[$st]) ?><?= $d['tracking_status'] && $d['tracking_status'] !== $st ? ' ' . SalesView::pill((string) $d['tracking_status'], DispatchService::TRACKING[$d['tracking_status']]) : '' ?></p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e(route('sales.dispatches.labels', ['id' => $id])) ?>" target="_blank" rel="noopener"><i data-lucide="tag" class="icon-sm"></i>Package labels</a>
        <?php if (in_array($st, ['draft', 'approved'], true) && can($X . 'post_dispatch')): ?><form method="post" action="<?= e(route('sales.dispatches.confirm', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="truck" class="icon-sm"></i><?= $st === 'approved' ? 'Dispatch now' : 'Confirm dispatch' ?></button></form><?php endif; ?>
    </div>
</div>
<?php if ($pending !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for <?= e(['exception' => 'dispatch exception approval', 'approval' => 'dispatch approval', 'shipping' => 'shipping charge approval'][$d['approval_stage']] ?? 'approval') ?>. Stock is deducted after the last approval. <a href="<?= e(route('approvals.show', ['id' => $pending['id']])) ?>">Open the request</a></div><?php endif; ?>
<?php if ($st === 'approved'): ?><div class="alert alert-info small"><i data-lucide="stamp" class="icon-sm"></i> Approved, but the stock could not be deducted yet (for example stock is short). Fix it and choose “Dispatch now”.</div><?php endif; ?>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled: <?= e($d['cancel_reason'] ?? '') ?>.<?= $d['inventory_entry_id'] ? ' The stock document was reversed and the reservation restored.' : '' ?></div><?php endif; ?>
<?php if ($st === 'failed'): ?><div class="alert alert-danger small"><i data-lucide="triangle-alert" class="icon-sm"></i> Delivery failed (<?= e(DispatchService::TRACKING[$d['tracking_status']] ?? '') ?>). The goods stay deducted; when they come back, record a sales return for the order (Sales Returns). If the shipment is delivered after all, confirm the delivery below.</div><?php endif; ?>

<div class="row g-4">
    <div class="col-xl-4">
        <div class="card app-card mb-4"><div class="card-header">Shipment</div><div class="card-body"><dl class="detail-stack mb-0">
            <div><dt>Provider</dt><dd><?= e($d['provider_name'] ?? 'None') ?><span class="d-block small text-secondary"><?= e(DispatchService::MODES[$d['shipping_mode']] ?? $d['shipping_mode']) ?> · <?= e($adapter->label()) ?></span></dd></div>
            <div><dt>AWB</dt><dd class="text-mono"><?= e($d['awb_number'] ?? '—') ?></dd></div>
            <div><dt>Tracking number</dt><dd class="text-mono"><?= e($d['tracking_number'] ?? '—') ?><?= $d['tracking_url'] ? '<a class="d-block small" href="' . e($d['tracking_url']) . '" target="_blank" rel="noopener noreferrer">Open the courier\'s tracking page</a>' : '' ?></dd></div>
            <div><dt>Dispatch date</dt><dd><?= e($d['dispatch_date'] ? format_date($d['dispatch_date']) : '—') ?></dd></div>
            <div><dt>Expected delivery</dt><dd><?= e($d['expected_delivery_date'] ? format_date($d['expected_delivery_date']) : '—') ?></dd></div>
            <div><dt>Delivered</dt><dd><?= e($d['actual_delivery_date'] ? format_date($d['actual_delivery_date']) : '—') ?></dd></div>
            <?php if ($charges->canView()): ?><div><dt>Shipping charges</dt><dd><?= SalesView::amountFor($me, DispatchService::MODULE, 'shipping_charges', $d['shipping_charges'], (string) $d['currency']) ?></dd></div><?php endif; ?>
            <div><dt>Invoice</dt><dd class="text-mono"><?= $d['invoice_id'] ? (can('sales_invoices.view') ? '<a href="' . e(route('sales.invoices.show', ['id' => $d['invoice_id']])) . '">' . e($d['invoice_number'] ?? 'Draft') . '</a>' : e($d['invoice_number'] ?? 'Draft')) : '—' ?></dd></div>
            <div><dt>Stock document</dt><dd class="text-mono"><?= $d['inventory_entry_id'] ? (can('inventory.view') ? '<a href="' . e(route('inventory.outward.show', ['id' => $d['inventory_entry_id']])) . '">' . e($d['entry_no']) . '</a>' : e($d['entry_no'])) : 'Not posted' ?></dd></div>
            <div><dt>Created</dt><dd class="small"><?= e(format_datetime($d['created_at'])) ?> · <?= e($d['created_by_name'] ?? '') ?></dd></div>
            <?php if ($d['posted_at']): ?><div><dt>Dispatched</dt><dd class="small"><?= e(format_datetime($d['posted_at'])) ?> · <?= e($d['posted_by_name'] ?? '') ?></dd></div><?php endif; ?>
            <?php if ($d['notes']): ?><div><dt>Notes</dt><dd class="small"><?= nl2br(e($d['notes'])) ?></dd></div><?php endif; ?>
        </dl></div></div>
        <?php if ($st === 'draft' && can($X . 'create_dispatch')): ?>
        <details class="inline-edit mb-3"><summary class="btn btn-light w-100"><i data-lucide="pencil" class="icon-sm"></i>Edit shipping details</summary>
            <form method="post" action="<?= e(route('sales.dispatches.update', ['id' => $id])) ?>" class="inline-edit-body row g-2"><?= csrf_field() ?>
                <?= $view->partial('sales/dispatch/_fields', ['d' => $d, 'providers' => $providers, 'invoices' => $invoices]) ?>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Save</button></div></form></details><?php endif; ?>
        <?php if (can($X . 'cancel_dispatch') && (in_array($st, ['draft', 'pending_approval', 'approved'], true) || ($st === 'dispatched' && in_array($d['tracking_status'], ['label_created', 'ready_for_pickup', 'picked_up'], true)))): ?>
        <details class="inline-edit"><summary class="btn btn-light w-100 text-danger"><i data-lucide="circle-x" class="icon-sm"></i>Cancel dispatch</summary>
            <form method="post" action="<?= e(route('sales.dispatches.cancel', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                <p class="small text-secondary mb-2"><?= $st === 'dispatched' ? 'Only before the courier has moved it. The stock document is reversed and the reservation restored.' : 'The packages become free to dispatch again.' ?></p>
                <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Cancel dispatch</button></form></details><?php endif; ?>
    </div>
    <div class="col-xl-8">
        <div class="card app-card mb-4"><div class="card-header">Packages and items</div>
            <div class="card-body pb-0 small"><?php foreach ($packages as $p): ?><span class="me-3"><a class="text-mono" href="<?= e(route('sales.packages.show', ['id' => $p['id']])) ?>"><?= e($p['package_ref']) ?></a> · <?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? '') ?><?= $p['weight_kg'] !== null ? ' · ' . e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '' ?></span><?php endforeach; ?></div>
            <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Item</th><th>Package</th><th>Location · batch</th><th class="text-end">Dispatched</th><th class="text-end">Delivered</th></tr></thead><tbody>
                <?php foreach ($items as $it): ?><tr><td data-label="#"><?= (int) $it['line_no'] ?></td><td data-label="Item"><?= e($it['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?></span><?= trim((string) $it['serial_numbers']) !== '' ? '<span class="d-block small text-mono">' . e(str_replace("\n", ', ', (string) $it['serial_numbers'])) . '</span>' : '' ?></td>
                    <td data-label="Package" class="text-mono"><?= e($it['package_ref']) ?></td><td data-label="Location" class="small"><?= e(trim(($it['location_code'] ?? '') . ' ' . ($it['batch_no'] ? '· ' . $it['batch_no'] : '')) ?: '—') ?></td>
                    <td data-label="Dispatched" class="text-end"><?= SalesView::qty($it['quantity']) ?> <span class="small text-secondary"><?= e($it['unit']) ?></span></td><td data-label="Delivered" class="text-end"><?= SalesView::qty($it['delivered_quantity']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div></div>

        <div class="card app-card mb-4"><div class="card-header">Shipment tracking</div><div class="card-body">
            <?php if ($trackable && can($X . 'update_tracking')): ?><form method="post" action="<?= e(route('sales.dispatches.tracking', ['id' => $id])) ?>" class="row g-2 align-items-end mb-3 border rounded p-2"><?= csrf_field() ?>
                <div class="col-md-3"><label class="form-label small" for="t-st">Status</label><select class="form-select form-select-sm<?= invalid('tracking_status') ?>" id="t-st" name="tracking_status"><?php foreach (DispatchService::MANUAL_TRACKING as $k): ?><option value="<?= e($k) ?>"><?= e(DispatchService::TRACKING[$k]) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'tracking_status']) ?></div>
                <div class="col-md-3"><label class="form-label small" for="t-at">When</label><input class="form-control form-control-sm<?= invalid('event_at') ?>" type="datetime-local" id="t-at" name="event_at"><?= $view->partial('partials/field-error', ['field' => 'event_at']) ?></div>
                <div class="col-md-3"><label class="form-label small" for="t-loc">Location</label><input class="form-control form-control-sm" id="t-loc" name="location" maxlength="150"></div>
                <div class="col-md-3"><label class="form-label small" for="t-exp">New expected date</label><input class="form-control form-control-sm" type="date" id="t-exp" name="expected_delivery_date"></div>
                <div class="col-md-9"><input class="form-control form-control-sm" name="notes" maxlength="500" placeholder="Notes, e.g. what the courier said" aria-label="Notes"></div>
                <div class="col-md-3"><button class="btn btn-sm btn-primary w-100" type="submit"><i data-lucide="plus" class="icon-sm"></i>Add update</button></div>
                <div class="col-12 small text-secondary">Copied by hand from the courier — this system does not fetch live tracking. Delivery is confirmed separately below.</div>
            </form><?php endif; ?>
            <?php if ($tracking === []): ?><p class="small text-secondary mb-0">No tracking updates yet.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($tracking as $t): ?><li><span class="activity-icon <?= in_array($t['status'], DispatchService::FAILED, true) ? 'tone-red' : ($t['status'] === 'delivered' ? 'tone-green' : 'tone-blue') ?>"><i data-lucide="map-pin"></i></span>
                <div class="min-w-0 flex-grow-1"><div class="small"><b><?= e(DispatchService::TRACKING[$t['status']] ?? $t['status']) ?></b><?= $t['location'] ? ' · ' . e($t['location']) : '' ?><?= $t['notes'] ? ' — ' . e($t['notes']) : '' ?></div><div class="small text-secondary"><?= e(format_datetime($t['event_at'])) ?> · <?= e(ucfirst((string) $t['source'])) ?><?= $t['user_name'] ? ' · ' . e($t['user_name']) : '' ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div>

        <div class="card app-card mb-4" id="delivery"><div class="card-header">Delivery confirmation</div><div class="card-body">
            <?php if ($st === 'delivered'): ?><dl class="detail-grid mb-0">
                <div><dt>Delivered on</dt><dd><?= e(format_date($d['actual_delivery_date'])) ?></dd></div>
                <div><dt>Received by</dt><dd><?= e($receiver->showsRealValue() ? ($d['receiver_name'] ?? '—') : ($receiver->canView() ? '••••••' : '')) ?></dd></div>
                <div><dt>Confirmed by</dt><dd><?= e($d['delivered_by_name'] ?? '') ?></dd></div>
                <?php if ($d['delivery_notes']): ?><div><dt>Notes</dt><dd class="small"><?= e($d['delivery_notes']) ?></dd></div><?php endif; ?>
            </dl>
            <?php elseif ($trackable && can($X . 'confirm_delivery')): ?><form method="post" action="<?= e(route('sales.dispatches.deliver', ['id' => $id])) ?>" enctype="multipart/form-data" class="row g-2" data-loading><?= csrf_field() ?>
                <div class="col-md-4"><label class="form-label small" for="dv-date">Delivered on</label><input class="form-control form-control-sm<?= invalid('delivered_date') ?>" type="date" id="dv-date" name="delivered_date" value="<?= e(BusinessDate::today()) ?>" required><?= $view->partial('partials/field-error', ['field' => 'delivered_date']) ?></div>
                <div class="col-md-4"><label class="form-label small" for="dv-rec">Receiver name</label><input class="form-control form-control-sm<?= invalid('receiver_name') ?>" id="dv-rec" name="receiver_name" maxlength="150" required><?= $view->partial('partials/field-error', ['field' => 'receiver_name']) ?></div>
                <div class="col-md-4"><label class="form-label small" for="dv-type">Proof type</label><select class="form-select form-select-sm" id="dv-type" name="document_type"><option value="proof_of_delivery">Proof of delivery</option><option value="delivery_document">Delivery document</option></select></div>
                <div class="col-md-8"><label class="form-label small" for="dv-file">Proof of delivery (optional — photo, signed copy or PDF)</label><input class="form-control form-control-sm<?= invalid('file') ?>" type="file" id="dv-file" name="file"><?= $view->partial('partials/field-error', ['field' => 'file']) ?></div>
                <div class="col-md-4"><label class="form-label small" for="dv-notes">Notes</label><input class="form-control form-control-sm" id="dv-notes" name="delivery_notes" maxlength="500"></div>
                <div class="col-12"><button class="btn btn-sm btn-primary" type="submit"><i data-lucide="house" class="icon-sm"></i>Confirm delivery</button> <span class="small text-secondary">Only confirm what the courier or customer has actually confirmed.</span></div>
            </form>
            <?php else: ?><p class="small text-secondary mb-0"><?= in_array($st, ['draft', 'pending_approval', 'approved'], true) ? 'Delivery can be confirmed after the dispatch.' : 'Not applicable.' ?></p><?php endif; ?>
        </div></div>

        <div class="card app-card mb-4"><div class="card-header">Documents</div><div class="card-body">
            <?php if (can($X . 'update_tracking') && $st !== 'cancelled'): ?><form method="post" action="<?= e(route('sales.dispatches.documents', ['id' => $id])) ?>" enctype="multipart/form-data" class="row g-2 align-items-end mb-3" data-loading><?= csrf_field() ?>
                <div class="col-md-3"><select class="form-select form-select-sm" name="document_type" aria-label="Type"><option value="courier_receipt">Courier receipt / manifest</option><option value="proof_of_delivery">Proof of delivery</option><option value="delivery_document">Delivery document</option><option value="supporting">Supporting document</option></select></div>
                <div class="col-md-3"><input class="form-control form-control-sm" name="title" maxlength="150" placeholder="Title (optional)" aria-label="Title"></div>
                <div class="col-md-4"><input class="form-control form-control-sm" type="file" name="file" required aria-label="File"></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i data-lucide="upload" class="icon-sm"></i>Upload</button></div></form><?php endif; ?>
            <?php if ($documents === []): ?><p class="small text-secondary mb-0">No documents.</p><?php else: ?><ul class="list-unstyled small mb-0"><?php foreach ($documents as $doc): ?><li class="mb-1"><a href="<?= e(route('sales.dispatches.document', ['doc' => $doc['id'], 'inline' => 1])) ?>" target="_blank" rel="noopener"><?= e($doc['title']) ?></a> · <?= e($doc['original_name']) ?> · <?= e($doc['uploaded_by_name'] ?? '') ?> · <?= e(format_datetime($doc['created_at'])) ?></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div>

        <?php if (can($X . 'view_history')): ?><div class="card app-card"><div class="card-header">History</div><div class="card-body">
            <?php if ($history === []): ?><p class="small text-secondary mb-0">No history.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($history as $h): ?><li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div class="small"><?= e($h['description']) ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div><?php endif; ?>
    </div>
</div>
