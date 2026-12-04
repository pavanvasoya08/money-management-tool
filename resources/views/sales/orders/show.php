<?php
/**
 * Sales order page: summary card with the actions allowed for the status and the user, and tabs. Invoices,
 * picking, packing, dispatch and shipment tracking (Phase 9B) are tabs of the order; each needs its own permission.
 * @var array<string, mixed> $o @var string $tab @var list<array<string, mixed>> $items @var array<string, mixed> $calc
 */
use App\Controllers\Sales\SalesOrderController;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesDocumentService;
use App\Services\Sales\SalesOrderImportService;
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Qty;
use App\Support\SalesView;

$me = auth_user();
$id = (int) $o['id'];
$M = 'sales_orders.';
$cur = (string) $o['currency'];
$amt = static fn (mixed $v): string => SalesView::amount($me, $v, $cur);
$tabUrl = static fn (string $t): string => route('sales.orders.show', ['id' => $id, 'tab' => $t]);
$st = (string) $o['status'];
$open = in_array($st, SalesOrderService::OPEN, true);
$reasons = (array) json_decode((string) ($o['approval_reasons'] ?? '[]'), true);
$review = (array) ($calc['review'] ?? []);
$post = static fn (string $routeName, string $label, string $icon, string $cls = 'btn-light', array $extra = []): string => '<form method="post" action="' . e(route($routeName, ['id' => $id])) . '" class="w-100">' . csrf_field()
    . implode('', array_map(static fn ($k, $v) => '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">', array_keys($extra), $extra))
    . '<button class="btn ' . $cls . ' w-100" type="submit"><i data-lucide="' . e($icon) . '"></i>' . e($label) . '</button></form>';
$reasonForm = static fn (string $routeName, string $summary, string $icon, string $help, string $button, string $field = 'reason', string $cls = ''): string => '<details class="inline-edit w-100"><summary class="btn btn-light w-100 ' . $cls . '"><i data-lucide="' . e($icon) . '"></i>' . e($summary) . '</summary>'
    . '<form method="post" action="' . e(route($routeName, ['id' => $id])) . '" class="inline-edit-body">' . csrf_field() . '<p class="small text-secondary mb-2">' . e($help) . '</p>'
    . '<input class="form-control form-control-sm mb-2" name="' . e($field) . '" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">' . e($button) . '</button></form></details>';
?>
<div class="row g-4">
    <div class="col-xl-4 col-xxl-3">
        <div class="card app-card profile-card">
            <div class="profile-top"><span class="avatar avatar-xl tone-blue" aria-hidden="true"><i data-lucide="receipt"></i></span>
                <div class="min-w-0"><h1 class="product-title text-mono"><?= e($o['order_number']) ?></h1><div class="sub d-flex flex-wrap gap-1"><?= SalesView::status($st) ?> <?= SalesView::payment((string) $o['payment_status']) ?> <?= SalesView::fulfillment((string) $o['fulfillment_status']) ?></div>
                    <?php if (!in_array((string) ($o['fulfillment_stage'] ?? 'not_started'), ['not_started', 'cancelled'], true)): ?><div class="small text-secondary mt-1">Stage: <?= e(FulfillmentService::STAGES[$o['fulfillment_stage']] ?? $o['fulfillment_stage']) ?></div><?php endif; ?></div></div>
            <dl class="detail-stack">
                <div><dt>Total</dt><dd class="fs-5 fw-semibold"><?= $amt($o['grand_total']) ?></dd></div>
                <div><dt>Source</dt><dd><?= e(SalesOrderService::SOURCES[$o['order_source']] ?? $o['order_source']) ?><?php if ($o['platform_name']): ?><span class="d-block small"><?= e($o['platform_name'] . ($o['account_name'] ? ' · ' . $o['account_name'] : '')) ?></span><?php endif; ?></dd></div>
                <?php if ($o['external_order_id']): ?><div><dt>External order ID</dt><dd class="text-mono"><?= e($o['external_order_id']) ?></dd></div><?php endif; ?>
                <div><dt>Customer</dt><dd><?= e(SalesView::customer($me, 'customer_name', $o['customer_name']) ?: '—') ?><?php if ($o['customer_code']): ?><span class="d-block small text-mono text-secondary"><?= e($o['customer_code']) ?></span><?php endif; ?></dd></div>
                <div><dt>Order date</dt><dd><?= e(format_date($o['order_date'])) ?><?= $o['requested_delivery_date'] ? '<span class="d-block small text-secondary">Delivery requested ' . e(format_date($o['requested_delivery_date'])) . '</span>' : '' ?></dd></div>
                <div><dt>Supplied from</dt><dd class="text-mono"><?= e($o['gstin'] ?? '—') ?></dd></div>
                <div><dt>Warehouse</dt><dd><?= $o['warehouse_code'] ? e($o['warehouse_code'] . ' · ' . $o['warehouse_name']) : '—' ?></dd></div>
                <div><dt>Created</dt><dd class="small"><?= e(format_datetime($o['created_at'])) ?><?= $o['created_by_name'] ? ' · ' . e($o['created_by_name']) : '' ?></dd></div>
            </dl>
            <div class="profile-actions">
                <?php if ($st === 'draft'): ?>
                    <?php if (can($M . 'edit_draft')): ?><a class="btn btn-light w-100" href="<?= e(route('sales.orders.edit', ['id' => $id])) ?>"><i data-lucide="pencil"></i>Edit draft</a><?php endif; ?>
                    <?php if (can($M . 'confirm')): ?><?= $post('sales.orders.confirm', $reasons !== [] ? 'Send for approval & confirm' : 'Confirm order', 'circle-check', 'btn-primary') ?><?php endif; ?>
                <?php endif; ?>
                <?php if ($st === 'rejected' && can($M . 'edit_draft')): ?><?= $post('sales.orders.reopen', 'Reopen as draft', 'rotate-ccw') ?><?php endif; ?>
                <?php if (in_array($st, ['confirmed', 'processing', 'ready_for_fulfillment'], true) && can($M . 'manage_status') && $o['approval_stage'] === null): ?>
                    <?php if ($st !== 'processing'): ?><?= $post('sales.orders.status', 'Mark processing', 'loader', 'btn-light', ['to' => 'processing']) ?><?php endif; ?>
                    <?php if ($st === 'processing'): ?><?= $post('sales.orders.status', 'Ready for fulfillment', 'package-check', 'btn-light', ['to' => 'ready_for_fulfillment']) ?><?php endif; ?>
                <?php endif; ?>
                <?php if (in_array($st, ['confirmed', 'processing', 'ready_for_fulfillment'], true) && can($M . 'hold')): ?><?= $reasonForm('sales.orders.hold', 'Put on hold', 'circle-pause', 'The order stops moving; its stock stays reserved.', 'Put on hold') ?><?php endif; ?>
                <?php if ($st === 'on_hold' && can($M . 'release_hold')): ?><?= $post('sales.orders.release-hold', 'Release hold', 'circle-play') ?><?php endif; ?>
                <?php if ($open && can($M . 'edit_confirmed') && $o['approval_stage'] === null && (string) setting('sales_confirmed_edit_policy', 'approval') === 'approval'): ?><a class="btn btn-light w-100" href="<?= e(route('sales.orders.change', ['id' => $id])) ?>"><i data-lucide="file-pen-line"></i>Request change</a><?php endif; ?>
                <?php if (in_array($st, InvoiceService::ELIGIBLE_ORDER, true) && $uninvoiced && can('sales_invoices.create') && $o['tax_status'] !== 'review_required'): ?><a class="btn btn-light w-100" href="<?= e(route('sales.invoices.create', ['order' => $id])) ?>"><i data-lucide="file-plus"></i>Create invoice</a><?php endif; ?>
                <?php if (in_array($st, FulfillmentService::FULFILLABLE, true) && can('sales_fulfillment.view')): ?><a class="btn btn-light w-100" href="<?= e($tabUrl('picking')) ?>"><i data-lucide="clipboard-list"></i>Pick &amp; pack</a><?php endif; ?>
                <?php if (in_array($st, FulfillmentService::FULFILLABLE, true) && can('sales_dispatch.create_dispatch')): ?><a class="btn btn-light w-100" href="<?= e(route('sales.dispatches.create', ['order' => $id])) ?>"><i data-lucide="truck"></i>Create dispatch</a><?php endif; ?>
                <?php if (!in_array($st, ['cancelled', 'fulfilled', 'partially_fulfilled'], true) && can($M . 'cancel') && $o['approval_stage'] !== 'cancellation'): ?>
                    <?= $reasonForm('sales.orders.cancel', 'Cancel order', 'circle-x', $open ? 'A confirmed order is cancelled after the cancellation approval. Reservations are then released. No refund is created and nothing is deleted.' : 'The order is kept with its history; nothing is deleted.', 'Cancel order', 'reason', 'text-danger') ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8 col-xxl-9 min-w-0">
        <?php if ($st === 'pending_confirmation'): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for <?= $o['approval_stage'] === 'exception' ? 'exception approval (' . e(implode(', ', array_map(static fn ($r) => SalesOrderService::REASONS[$r] ?? $r, $reasons))) . ')' : 'confirmation approval' ?>.<?php if ($o['approval_request_id']): ?> <a href="<?= e(route('approvals.show', ['id' => $o['approval_request_id']])) ?>">Open the request</a><?php endif; ?> Stock is reserved when it is approved.</div><?php endif; ?>
        <?php if (in_array($o['approval_stage'], ['modification', 'cancellation'], true)): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> A <?= $o['approval_stage'] === 'modification' ? 'change' : 'cancellation' ?> request is waiting for approval.<?php if ($pendingRequest): ?> <a href="<?= e(route('approvals.show', ['id' => $pendingRequest['id']])) ?>">Open the request</a><?php endif; ?></div><?php endif; ?>
        <?php if ($st === 'draft' && $review !== []): ?><div class="alert alert-danger small"><i data-lucide="triangle-alert" class="icon-sm"></i> <b>Tax review needed before confirmation:</b><ul class="mb-0 ps-3"><?php foreach ($review as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
        <?php if ($st === 'draft' && $reasons !== []): ?><div class="alert alert-info small"><i data-lucide="stamp" class="icon-sm"></i> Confirming needs exception approval: <?= e(implode(', ', array_map(static fn ($r) => SalesOrderService::REASONS[$r] ?? $r, $reasons))) ?>.</div><?php endif; ?>
        <?php if ((int) $o['external_cancelled'] && !in_array($st, ['cancelled', 'rejected'], true)): ?><div class="alert alert-warning small"><i data-lucide="store" class="icon-sm"></i> The marketplace reports this order as cancelled. Cancel it here if that is right — the ERP order was not changed automatically.</div><?php endif; ?>
        <?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled <?= e(format_datetime($o['cancelled_at'])) ?><?= $o['cancelled_by_name'] ? ' by ' . e($o['cancelled_by_name']) : '' ?>: <?= e($o['cancel_reason'] ?? '') ?>. Reservations were released; no refund was created.</div><?php endif; ?>
        <div class="card app-card tabs-card">
            <ul class="nav app-tabs" role="tablist"><?php foreach (SalesOrderController::TABS as $key => $label): if (isset(SalesOrderController::TAB_PERMISSIONS[$key]) && !can(SalesOrderController::TAB_PERMISSIONS[$key])) { continue; } ?>
                <li class="nav-item"><a class="nav-link <?= $tab === $key ? 'active' : '' ?>" href="<?= e($tabUrl($key)) ?>" <?= $tab === $key ? 'aria-current="page"' : '' ?>><?= e($label) ?><?= $key === 'items' ? ' <span class="tab-count">' . count($items) . '</span>' : '' ?></a></li>
            <?php endforeach; ?></ul>
            <div class="tab-body">
<?php if ($tab === 'overview'): ?>
    <div class="row g-4">
        <div class="col-lg-7"><dl class="detail-grid mb-0">
            <div><dt>Order status</dt><dd><?= SalesView::status($st) ?></dd></div>
            <div><dt>Payment status</dt><dd><?= SalesView::payment((string) $o['payment_status']) ?></dd></div>
            <div><dt>Fulfillment status</dt><dd><?= SalesView::fulfillment((string) $o['fulfillment_status']) ?></dd></div>
            <div><dt>Tax</dt><dd><?= SalesView::pill((string) $o['tax_status'], ['calculated' => 'Calculated from tax configuration', 'review_required' => 'Review required', 'overridden' => 'Overridden (approved)'][$o['tax_status']] ?? null) ?></dd></div>
            <div><dt>Supply</dt><dd><?= e(['intra_state' => 'Intra-state (CGST + SGST)', 'inter_state' => 'Inter-state (IGST)', 'unknown' => 'Unknown'][$o['supply_type']] ?? $o['supply_type']) ?><?= $o['place_of_supply_name'] ? '<span class="d-block small text-secondary">Place of supply: ' . e($o['place_of_supply_name']) . '</span>' : '' ?></dd></div>
            <div><dt>Business activity</dt><dd><?= e($o['business_activity_name'] ?? '—') ?></dd></div>
            <div><dt>Items · quantity</dt><dd><?= count($items) ?> · <?= e(Qty::format(Qty::fromDb($o['total_quantity']))) ?></dd></div>
            <?php if ($o['confirmed_at']): ?><div><dt>Confirmed</dt><dd class="small"><?= e(format_datetime($o['confirmed_at'])) ?><?= $o['confirmed_by_name'] ? ' · ' . e($o['confirmed_by_name']) : '' ?></dd></div><?php endif; ?>
            <?php if ($o['order_source'] === 'marketplace'): ?>
                <div><dt>Imported</dt><dd class="small"><?= e($o['imported_at'] ? format_datetime($o['imported_at']) : '—') ?></dd></div>
                <div><dt>Marketplace total</dt><dd><?= $o['source_grand_total'] !== null ? $amt($o['source_grand_total']) : '—' ?><?= $o['source_grand_total'] !== null && Money::fromDb($o['source_grand_total']) !== Money::fromDb($o['grand_total']) ? '<span class="d-block small text-warning">Differs from the ERP calculation</span>' : '' ?></dd></div>
                <div><dt>Corrected in ERP</dt><dd><?= (int) $o['manually_modified'] ? 'Yes — marketplace updates are only recorded' : 'No' ?></dd></div>
            <?php endif; ?>
        </dl></div>
        <div class="col-lg-5">
            <?php if ($o['customer_notes']): ?><h2 class="h6">Customer notes</h2><p class="small"><?= nl2br(e($o['customer_notes'])) ?></p><?php endif; ?>
            <?php if ($o['internal_notes']): ?><h2 class="h6">Internal notes</h2><p class="small"><?= nl2br(e($o['internal_notes'])) ?></p><?php endif; ?>
            <?php if ($st !== 'cancelled' && $o['payment_status'] !== 'refunded' && can($M . 'manage_status')): ?>
                <details class="inline-edit"><summary class="btn btn-sm btn-light"><i data-lucide="wallet" class="icon-sm"></i>Record payment status</summary>
                    <form method="post" action="<?= e(route('sales.orders.payment', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                        <p class="small text-secondary mb-2">Only the status is recorded — payments, receipts and refunds are later phases.</p>
                        <select class="form-select form-select-sm mb-2" name="payment_status" aria-label="Payment status"><?php foreach (SalesOrderService::PAYMENT_SETTABLE as $k): ?><option value="<?= e($k) ?>" <?= $o['payment_status'] === $k ? 'selected' : '' ?>><?= e(SalesOrderService::PAYMENT[$k]) ?></option><?php endforeach; ?></select>
                        <input class="form-control form-control-sm mb-2" name="note" placeholder="Source, e.g. UPI reference (required)" required maxlength="255" aria-label="Note"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Save</button></form></details>
            <?php endif; ?>
        </div>
    </div>

    <h2 class="h6 mt-4">Quantities</h2>
    <?php foreach ($quantities as $q): ?><div class="mb-2"><div class="small fw-semibold mb-1"><?= (int) $q['item']['line_no'] ?>. <?= e($q['item']['product_name']) ?> <span class="text-mono text-secondary fw-normal"><?= e($q['item']['sku'] ?? '') ?></span></div>
        <div class="qty-ladder"><?php foreach (['ordered' => 'Ordered', 'reserved' => 'Reserved', 'picked' => 'Picked', 'packed' => 'Packed', 'dispatched' => 'Dispatched', 'delivered' => 'Delivered', 'pending' => 'Pending'] as $k => $l): ?><div><span class="k"><?= e($l) ?></span><span class="v"><?= e(Qty::format($q[$k])) ?></span></div><?php endforeach; ?></div></div><?php endforeach; ?>
    <p class="small text-secondary mt-2 mb-0">Pending = ordered − dispatched. Reserved is stock still held for the order; it falls as goods are dispatched. An order counts as fulfilled only when everything is dispatched.</p>

<?php elseif ($tab === 'customer'): ?>
    <?php if (empty($customer)): ?><?= $view->partial('partials/empty', ['icon' => 'user-round', 'text' => 'No customer on this order yet.']) ?><?php else: ?>
    <dl class="detail-grid mb-4">
        <div><dt>Customer</dt><dd><?php if (can($M . 'view_customer_details')): ?><a href="<?= e(route('sales.customers.show', ['id' => $customer['id']])) ?>"><?= e(SalesView::customer($me, 'customer_name', $customer['name'])) ?></a><?php else: ?><?= e(SalesView::customer($me, 'customer_name', $customer['name'])) ?><?php endif; ?><span class="d-block small text-mono text-secondary"><?= e($customer['customer_code']) ?></span></dd></div>
        <div><dt>Type</dt><dd><?= e(\App\Services\Sales\CustomerService::TYPES[$customer['customer_type']] ?? $customer['customer_type']) ?></dd></div>
        <?php if ($customer['business_name']): ?><div><dt>Business</dt><dd><?= e(SalesView::customer($me, 'customer_name', $customer['business_name'])) ?></dd></div><?php endif; ?>
        <?php if (($x = SalesView::customer($me, 'customer_gstin', $customer['gstin'])) !== ''): ?><div><dt>GSTIN</dt><dd class="text-mono"><?= e($x) ?></dd></div><?php endif; ?>
        <?php if (($x = SalesView::customer($me, 'customer_phone', $customer['mobile'])) !== ''): ?><div><dt>Mobile</dt><dd><?= e($x) ?></dd></div><?php endif; ?>
        <?php if (($x = SalesView::customer($me, 'customer_email', $customer['email'])) !== ''): ?><div><dt>E-mail</dt><dd><?= e($x) ?></dd></div><?php endif; ?>
    </dl>
    <div class="row g-4">
        <div class="col-md-6"><h2 class="h6">Billing address (as ordered)</h2><p class="small mb-0"><?= e(SalesView::address($me, $o['billing_snapshot']) ?: '—') ?></p></div>
        <div class="col-md-6"><h2 class="h6">Shipping address (as ordered)</h2><p class="small mb-0"><?= e(SalesView::address($me, $o['shipping_snapshot']) ?: '—') ?></p></div>
    </div>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Addresses are copied onto the order when it is saved, so later changes to the customer do not change this order.</p>
    <?php endif; ?>

<?php elseif ($tab === 'items'): ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>#</th><th>Item</th><th>HSN</th><th class="text-end">Qty</th><th class="text-end">Unit price</th><th class="text-end">Discount</th><th class="text-end">Taxable</th><th class="text-end">Tax</th><th class="text-end">Line total</th><th>Warehouse</th></tr></thead>
        <tbody><?php foreach ($items as $i): ?><tr>
            <td data-label="#"><?= (int) $i['line_no'] ?></td>
            <td data-label="Item"><span class="fw-semibold"><?= e($i['product_name']) ?></span><span class="d-block small text-mono text-secondary"><?= e($i['sku'] ?? '') ?></span><?php if ($i['description']): ?><span class="d-block small text-secondary"><?= e($i['description']) ?></span><?php endif; ?>
                <?php if ((int) $i['price_overridden']): ?><span class="d-block"><?= SalesView::pill('overridden', 'Price overridden') ?><?php if (\App\Core\App::fields()->access($me, 'sales_orders', 'order_amount')->showsRealValue()): ?> <span class="small text-secondary">list <?= e(Money::format(Money::fromDb($i['list_price']))) ?></span><?php endif; ?></span><?php endif; ?></td>
            <td data-label="HSN" class="text-mono"><?= e($i['hsn_code'] ?? '—') ?></td>
            <td data-label="Qty" class="text-end"><?= SalesView::qty($i['quantity']) ?> <span class="small text-secondary"><?= e($i['unit']) ?></span></td>
            <td data-label="Unit price" class="text-end"><?= $amt($i['unit_price']) ?></td>
            <td data-label="Discount" class="text-end"><?= Money::fromDb($i['discount_amount']) + Money::fromDb($i['order_discount_share']) > 0 ? $amt(Money::toDb(Money::fromDb($i['discount_amount']) + Money::fromDb($i['order_discount_share']))) : '—' ?></td>
            <td data-label="Taxable" class="text-end"><?= $amt($i['taxable_value']) ?></td>
            <td data-label="Tax" class="text-end"><?= $i['tax_applicability'] === 'unknown' ? SalesView::pill('review_required', 'Missing') : $amt($i['tax_amount']) . '<span class="d-block small text-secondary">' . SalesView::rate($i['tax_rate']) . '</span>' ?></td>
            <td data-label="Line total" class="text-end fw-semibold"><?= $amt($i['line_total']) ?></td>
            <td data-label="Warehouse"><?= e($i['warehouse_code'] ?? '—') ?><?= (int) $i['tracks_inventory'] ? '' : '<span class="d-block small text-secondary">Not stocked</span>' ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <p class="small text-secondary mt-3 mb-0">Product name, SKU, HSN, unit, price and tax are stored on the order when it is saved — later product changes do not alter it.</p>

<?php elseif ($tab === 'pricing'): $t = $o; ?>
    <div class="row g-4">
        <div class="col-lg-6"><table class="table app-table mb-0"><tbody>
            <tr><td>Items (gross)</td><td class="text-end"><?= $amt($t['items_gross']) ?></td></tr>
            <tr><td>Item discounts</td><td class="text-end">− <?= $amt($t['item_discount_total']) ?></td></tr>
            <tr><td>Order discount<?= $t['order_discount_type'] === 'percent' ? ' (' . SalesView::rate($t['order_discount_percent']) . ')' : '' ?></td><td class="text-end">− <?= $amt($t['order_discount_amount']) ?></td></tr>
            <tr class="fw-semibold"><td>Taxable value</td><td class="text-end"><?= $amt($t['taxable_total']) ?></td></tr>
            <?php if (Money::fromDb($t['cgst_total']) || Money::fromDb($t['sgst_total'])): ?><tr><td>CGST</td><td class="text-end"><?= $amt($t['cgst_total']) ?></td></tr><tr><td>SGST / UTGST</td><td class="text-end"><?= $amt($t['sgst_total']) ?></td></tr><?php endif; ?>
            <?php if (Money::fromDb($t['igst_total'])): ?><tr><td>IGST</td><td class="text-end"><?= $amt($t['igst_total']) ?></td></tr><?php endif; ?>
            <?php if (Money::fromDb($t['cess_total'])): ?><tr><td>Cess</td><td class="text-end"><?= $amt($t['cess_total']) ?></td></tr><?php endif; ?>
            <tr><td>Shipping</td><td class="text-end"><?= $amt($t['shipping_charges']) ?></td></tr>
            <?php if (Money::fromDb($t['other_charges'])): ?><tr><td><?= e($t['other_charges_label'] ?: 'Other charges') ?></td><td class="text-end"><?= $amt($t['other_charges']) ?></td></tr><?php endif; ?>
            <?php if (Money::fromDb($t['round_off'])): ?><tr><td>Round-off</td><td class="text-end"><?= $amt($t['round_off']) ?></td></tr><?php endif; ?>
            <tr class="fw-semibold fs-6"><td>Order total</td><td class="text-end"><?= $amt($t['grand_total']) ?></td></tr>
        </tbody></table></div>
        <div class="col-lg-6"><h2 class="h6">Tax per item</h2>
            <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>#</th><th>Source</th><th>Split</th><th class="text-end">Amount</th></tr></thead><tbody>
                <?php foreach ($items as $i): ?><tr><td><?= (int) $i['line_no'] ?></td><td class="small"><?= e(['config' => 'Tax configuration', 'override' => 'Override: ' . ($i['tax_override_reason'] ?? ''), 'missing' => 'Missing configuration'][$i['tax_source']] ?? $i['tax_source']) ?><span class="d-block text-secondary"><?= e(ucfirst(str_replace('_', ' ', (string) $i['tax_applicability']))) ?> · price <?= e($i['price_inclusion']) ?> of tax</span></td>
                    <td class="small"><?php foreach ($taxes[(int) $i['id']] ?? [] as $x): ?><?= e(strtoupper($x['tax_type'])) ?> <?= SalesView::rate($x['rate']) ?> = <?= $amt($x['amount']) ?><br><?php endforeach; ?><?= empty($taxes[(int) $i['id']]) ? '—' : '' ?></td><td class="text-end"><?= $amt($i['tax_amount']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div>
            <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Amounts are calculated with exact decimal arithmetic and rounded to the paisa per line<?= ($calc['rounding'] ?? '') === 'nearest_rupee' ? '; the total is rounded to the rupee' : '' ?>. This is the order's tax estimate from the Phase 6 tax configuration — the GST invoice is created from the Invoices tab; GST filing is Phase 13.</p>
        </div>
    </div>

<?php elseif ($tab === 'inventory'): ?>
    <h2 class="h6">Stock</h2>
    <div class="table-responsive mb-4"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Item</th><th class="text-end">Ordered</th><th class="text-end">Physical</th><th class="text-end">Reserved (all)</th><th class="text-end">Available</th><th class="text-end">Held by this order</th><th class="text-end">Pending</th></tr></thead><tbody>
        <?php foreach ($stock as $s): $i = $s['item']; ?><tr><td data-label="#"><?= (int) $i['line_no'] ?></td><td data-label="Item"><?= e($i['product_name']) ?></td><td data-label="Ordered" class="text-end"><?= SalesView::qty($i['quantity']) ?></td>
            <?php if (!$s['tracks']): ?><td colspan="5" class="small text-secondary">This product does not track inventory — nothing to reserve.</td><?php else: ?>
            <td data-label="Physical" class="text-end"><?= $s['physical'] !== null ? e(Qty::format($s['physical'])) : '—' ?></td><td data-label="Reserved (all)" class="text-end"><?= $s['reserved'] !== null ? e(Qty::format($s['reserved'])) : '—' ?></td>
            <td data-label="Available" class="text-end"><?= $s['available'] !== null ? e(Qty::format($s['available'])) : '—' ?></td><td data-label="Held by this order" class="text-end"><?= e(Qty::format($s['held_by_order'])) ?></td><td data-label="Pending" class="text-end"><?= e(Qty::format($s['pending'])) ?></td><?php endif; ?></tr>
        <?php endforeach; ?></tbody></table></div>
    <h2 class="h6">Warehouse allocation</h2>
    <?php if ($allocations === []): ?><p class="small text-secondary">No allocation yet. Each line uses its warehouse (or the order's) when the order is confirmed<?= can($M . 'manage_warehouse_allocation') && in_array($st, ['draft', 'confirmed', 'processing', 'ready_for_fulfillment', 'on_hold'], true) ? ', or split a line over warehouses below' : '' ?>.</p><?php else: ?>
    <div class="table-responsive mb-3"><table class="table app-table mb-0"><thead><tr><th>#</th><th>Item</th><th>Warehouse</th><th class="text-end">Quantity</th><th>Status</th><th>Reservation</th></tr></thead><tbody>
        <?php foreach ($allocations as $a): ?><tr><td><?= (int) $a['line_no'] ?></td><td><?= e($a['product_name']) ?></td><td><?= e($a['warehouse_code']) ?></td><td class="text-end"><?= SalesView::qty($a['quantity']) ?></td><td><?= SalesView::pill((string) $a['status']) ?></td>
            <td><?php if ($a['reservation_id']): ?><?php if (can('inventory.view')): ?><a class="text-mono" href="<?= e(route('inventory.reservations.show', ['id' => $a['reservation_id']])) ?>"><?= e($a['reservation_no']) ?></a><?php else: ?><span class="text-mono"><?= e($a['reservation_no']) ?></span><?php endif; ?><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <?php if (can($M . 'manage_warehouse_allocation') && in_array($st, ['draft', 'confirmed', 'processing', 'ready_for_fulfillment', 'on_hold'], true)): ?>
        <details class="inline-edit mb-3"><summary class="btn btn-sm btn-light"><i data-lucide="split" class="icon-sm"></i>Split a line over warehouses</summary>
            <div class="inline-edit-body"><p class="small text-secondary">The quantities must add up to the ordered quantity. Release a line's reservation before changing it.</p>
            <?php foreach ($items as $i): if (!(int) $i['tracks_inventory']) { continue; } ?>
                <form method="post" action="<?= e(route('sales.orders.allocate', ['id' => $id, 'item' => $i['id']])) ?>" class="border rounded p-2 mb-2"><?= csrf_field() ?>
                    <div class="small fw-semibold mb-1">Line <?= (int) $i['line_no'] ?> · <?= e($i['product_name']) ?> · <?= SalesView::qty($i['quantity']) ?> <?= e($i['unit']) ?></div>
                    <div class="row g-2"><?php foreach ($warehouses as $w): ?><div class="col-6 col-md-3"><label class="form-label small mb-0" for="sp-<?= (int) $i['id'] ?>-<?= (int) $w['id'] ?>"><?= e($w['code']) ?></label><input class="form-control form-control-sm" id="sp-<?= (int) $i['id'] ?>-<?= (int) $w['id'] ?>" name="split[<?= (int) $w['id'] ?>]" inputmode="decimal"></div><?php endforeach; ?></div>
                    <button class="btn btn-sm btn-outline-secondary mt-2" type="submit">Save allocation</button></form>
            <?php endforeach; ?><?= $view->partial('partials/field-error', ['field' => 'allocations']) ?></div></details>
    <?php endif; ?>
    <div class="d-flex flex-wrap gap-2">
        <?php if ($open && can($M . 'reserve_stock')): ?><form method="post" action="<?= e(route('sales.orders.reserve', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-light" type="submit"><i data-lucide="bookmark" class="icon-sm"></i>Reserve what is not reserved</button></form><?php endif; ?>
        <?php if ($open && can($M . 'release_reservation')): ?><details class="inline-edit"><summary class="btn btn-sm btn-light"><i data-lucide="bookmark-x" class="icon-sm"></i>Release reservations</summary>
            <form method="post" action="<?= e(route('sales.orders.release', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">The stock becomes free for other orders. The order itself is not changed.</p>
                <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Release</button></form></details><?php endif; ?>
    </div>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Reservations use the inventory module's reservations — no separate stock is kept. Physical stock is reduced only when a dispatch is confirmed.</p>

<?php elseif ($tab === 'invoices' || $tab === 'picking' || $tab === 'packing' || $tab === 'dispatch' || $tab === 'tracking'): ?>
    <?= $view->partial('sales/orders/_fulfillment_tabs', get_defined_vars()) ?>

<?php elseif ($tab === 'returns'): $me = auth_user(); ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><p class="small text-secondary mb-0">Returns of this order. At most the dispatched quantity minus earlier returns can be returned; returned goods reach stock only after inspection.</p>
        <?php if (can('sales_returns.create') && array_sum(array_column($returnLines, 'eligible')) > 0): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.returns.create', ['order_id' => $id])) ?>"><i data-lucide="package-open" class="icon-sm"></i>Create return</a><?php endif; ?></div>
    <div class="table-responsive mb-3"><table class="table app-table mb-0 table-stack"><thead><tr><th>Line</th><th class="text-end">Dispatched</th><th class="text-end">Returned / requested</th><th class="text-end">Can still return</th></tr></thead><tbody>
    <?php foreach ($returnLines as $l): ?><tr><td data-label="Line"><?= e($l['item']['product_name']) ?></td><td data-label="Dispatched" class="text-end"><?= e(\App\Support\Qty::format($l['dispatched'])) ?></td><td data-label="Returned" class="text-end"><?= e(\App\Support\Qty::format($l['returned'])) ?></td><td data-label="Can still return" class="text-end"><?= e(\App\Support\Qty::format($l['eligible'])) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <?php if ($returns === []): ?><?= $view->partial('partials/empty', ['icon' => 'package-open', 'text' => 'No returns for this order.']) ?><?php else: ?>
    <ul class="list-group list-group-flush"><?php foreach ($returns as $rt): ?><li class="list-group-item d-flex justify-content-between gap-2"><span><a class="text-mono fw-semibold" href="<?= e(route('sales.returns.show', ['id' => $rt['id']])) ?>"><?= e($rt['return_no']) ?></a> · <?= e(format_date($rt['request_date'])) ?> · <?= e($rt['reason_name']) ?></span><?= \App\Support\ReturnView::status((string) $rt['status']) ?></li><?php endforeach; ?></ul><?php endif; ?>

<?php elseif ($tab === 'refunds'): $me = auth_user(); ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3"><p class="small text-secondary mb-0">Refunds of this order (payment status: <?= e(str_replace('_', ' ', (string) $o['payment_status'])) ?>). Amounts count as refunded only when a payment is confirmed.</p>
        <?php if (can('sales_refunds.create')): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.refunds.create', ['order_id' => $id])) ?>"><i data-lucide="hand-coins" class="icon-sm"></i>Request refund</a><?php endif; ?></div>
    <?php if ($refunds === []): ?><?= $view->partial('partials/empty', ['icon' => 'hand-coins', 'text' => 'No refunds for this order.']) ?><?php else: ?>
    <ul class="list-group list-group-flush"><?php foreach ($refunds as $rf): ?><li class="list-group-item d-flex justify-content-between gap-2"><span><a class="text-mono fw-semibold" href="<?= e(route('sales.refunds.show', ['id' => $rf['id']])) ?>"><?= e($rf['refund_no']) ?></a> · <?= e(format_date($rf['request_date'])) ?> · <?= e(\App\Services\Sales\Refunds\SalesRefundService::TYPES[$rf['refund_type']]) ?>
        · <?= \App\Support\RefundView::amount($rf['total_amount']) ?> (refunded <?= \App\Support\RefundView::amount($rf['confirmed_amount']) ?>)</span><?= \App\Support\RefundView::status((string) $rf['status']) ?></li><?php endforeach; ?></ul><?php endif; ?>

<?php elseif ($tab === 'documents'): ?>
    <?php if (can($M . 'manage_documents') && $st !== 'cancelled'): ?>
    <form method="post" action="<?= e(route('sales.orders.documents', ['id' => $id])) ?>" enctype="multipart/form-data" class="row g-2 align-items-end mb-4" data-loading><?= csrf_field() ?>
        <div class="col-md-3"><label class="form-label small" for="d-type">Type</label><select class="form-select form-select-sm" id="d-type" name="document_type"><?php foreach (SalesDocumentService::TYPES as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label small" for="d-title">Title</label><input class="form-control form-control-sm<?= invalid('title') ?>" id="d-title" name="title" maxlength="150" required><?= $view->partial('partials/field-error', ['field' => 'title']) ?></div>
        <div class="col-md-4"><label class="form-label small" for="d-file">File</label><input class="form-control form-control-sm<?= invalid('file') ?>" type="file" id="d-file" name="file" required><?= $view->partial('partials/field-error', ['field' => 'file']) ?></div>
        <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i data-lucide="upload" class="icon-sm"></i>Upload</button></div>
    </form><?php endif; ?>
    <?php if ($documents === []): ?><?= $view->partial('partials/empty', ['icon' => 'paperclip', 'text' => 'No documents yet.']) ?><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Document</th><th>Type</th><th>Uploaded</th><th></th></tr></thead><tbody>
        <?php foreach ($documents as $d): ?><tr><td><a href="<?= e(route('sales.documents.show', ['doc' => $d['id'], 'inline' => 1])) ?>" target="_blank" rel="noopener"><?= e($d['title']) ?></a><span class="d-block small text-secondary"><?= e($d['original_name']) ?> · <?= number_format((int) $d['size_bytes'] / 1024, 0) ?> KB</span></td>
            <td><?= e(SalesDocumentService::TYPES[$d['document_type']] ?? $d['document_type']) ?></td><td class="small"><?= e(format_datetime($d['created_at'])) ?> · <?= e($d['uploaded_by_name'] ?? '') ?></td>
            <td class="text-end"><a class="btn btn-icon btn-sm" href="<?= e(route('sales.documents.show', ['doc' => $d['id']])) ?>" aria-label="Download" title="Download"><i data-lucide="download" class="icon-sm"></i></a>
                <?php if (can($M . 'manage_documents')): ?><details class="inline-edit d-inline-block"><summary class="btn btn-icon btn-sm" aria-label="Archive" title="Archive"><i data-lucide="archive" class="icon-sm"></i></summary>
                    <form method="post" action="<?= e(route('sales.documents.archive', ['doc' => $d['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?><input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Archive</button></form></details><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>

<?php elseif ($tab === 'notes'): ?>
    <form method="post" action="<?= e(route('sales.orders.notes', ['id' => $id])) ?>" class="mb-4"><?= csrf_field() ?>
        <div class="row g-2"><div class="col-md-3"><select class="form-select form-select-sm" name="note_type" aria-label="Note type"><option value="comment">Comment</option><option value="internal">Internal note</option></select></div>
            <div class="col-md-7"><textarea class="form-control form-control-sm<?= invalid('body') ?>" name="body" rows="2" maxlength="5000" required aria-label="Note"></textarea><?= $view->partial('partials/field-error', ['field' => 'body']) ?></div>
            <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Add</button></div></div></form>
    <?php if ($notes === []): ?><?= $view->partial('partials/empty', ['icon' => 'message-square', 'text' => 'No notes yet.']) ?><?php else: ?>
    <ul class="activity-list mb-0"><?php foreach ($notes as $n): ?><li><span class="activity-icon <?= $n['note_type'] === 'internal' ? 'tone-amber' : 'tone-blue' ?>"><i data-lucide="<?= $n['note_type'] === 'internal' ? 'lock' : 'message-square' ?>"></i></span>
        <div class="min-w-0 flex-grow-1"><div class="small"><?= nl2br(e($n['body'])) ?></div><div class="small text-secondary"><?= e($n['note_type'] === 'internal' ? 'Internal' : 'Comment') ?> · <?= e($n['user_name'] ?? '') ?> · <?= e(format_datetime($n['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>

<?php elseif ($tab === 'history'): ?>
    <div class="row g-4">
        <div class="col-lg-5"><h2 class="h6">Status changes</h2>
            <ul class="activity-list mb-0"><?php foreach ($statusHistory as $h): ?><li><span class="activity-icon tone-slate"><i data-lucide="<?= ['order' => 'receipt', 'payment' => 'wallet', 'fulfillment' => 'truck'][$h['status_kind']] ?? 'circle' ?>"></i></span>
                <div class="min-w-0 flex-grow-1"><div class="small"><?= e(ucfirst($h['status_kind'])) ?>: <?= $h['from_status'] ? e(str_replace('_', ' ', $h['from_status'])) . ' → ' : '' ?><b><?= e(str_replace('_', ' ', $h['to_status'])) ?></b></div>
                <div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?><?= $h['reason'] ? ' · ' . e($h['reason']) : '' ?></div></div></li><?php endforeach; ?></ul>
            <?php if ($imports !== []): ?><h2 class="h6 mt-4">Marketplace import history</h2><ul class="list-unstyled small mb-0"><?php foreach ($imports as $h): ?><li class="mb-1"><?= SalesView::pill((string) $h['outcome'], SalesOrderImportService::OUTCOMES[$h['outcome']] ?? null) ?> rev. <?= (int) $h['source_revision'] ?> · <?= e(format_datetime($h['created_at'])) ?><span class="d-block text-secondary"><?= e($h['message'] ?? '') ?></span></li><?php endforeach; ?></ul><?php endif; ?>
        </div>
        <div class="col-lg-7"><h2 class="h6">Activity</h2>
            <ul class="activity-list mb-0"><?php foreach ($activity as $h): ?><li><span class="activity-icon tone-blue"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div class="small"><?= e($h['description']) ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul></div>
    </div>
<?php endif; ?>
            </div>
        </div>
    </div>
</div>
