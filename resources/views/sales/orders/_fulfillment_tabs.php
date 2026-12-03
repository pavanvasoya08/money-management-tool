<?php
/**
 * Order tabs for Phase 9B: Invoices, Picking, Packing, Dispatch and Shipment tracking. Each list is limited to
 * what the user may see (invoice scope, assigned warehouses).
 * @var string $tab @var array<string, mixed> $o @var int $id @var string $st
 */
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Support\Qty;
use App\Support\SalesView;

$me = auth_user();
?>
<?php if ($tab === 'invoices'): ?>
    <?php $remaining = array_sum(array_map(static fn ($a) => max(0, $a['remaining']), $invoiceable)); ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="small"><?= $ineligible !== null ? '<span class="text-secondary">' . e($ineligible) . '</span>' : ($remaining > 0 ? e(Qty::format($remaining)) . ' quantity not yet invoiced.' : 'Everything on this order is invoiced.') ?></div>
        <?php if ($ineligible === null && $remaining > 0 && can('sales_invoices.create')): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.invoices.create', ['order' => $id])) ?>"><i data-lucide="file-plus" class="icon-sm"></i>Create invoice</a><?php endif; ?>
    </div>
    <?php if ($invoices === []): ?><?= $view->partial('partials/empty', ['icon' => 'file-text', 'text' => 'No invoices for this order yet.']) ?><?php else: ?>
    <div class="table-responsive mb-3"><table class="table app-table mb-0 table-stack"><thead><tr><th>Invoice</th><th>Date</th><th>Type</th><th>Status</th><th class="text-end">Total</th><th></th></tr></thead><tbody>
        <?php foreach ($invoices as $i): ?><tr><td data-label="Invoice"><a class="text-mono fw-semibold" href="<?= e(route('sales.invoices.show', ['id' => $i['id']])) ?>"><?= e($i['invoice_number'] ?? 'Draft #' . $i['id']) ?></a></td><td data-label="Date"><?= e(format_date($i['invoice_date'])) ?></td>
            <td data-label="Type"><?= $i['document_type'] === 'bill_of_supply' ? 'Bill of supply' : 'Tax invoice' ?></td><td data-label="Status"><?= SalesView::pill((string) $i['status'], InvoiceService::STATUSES[$i['status']]) ?></td>
            <td data-label="Total" class="text-end"><?= SalesView::amountFor($me, InvoiceService::MODULE, 'invoice_amount', $i['grand_total'], (string) $i['currency']) ?></td>
            <td class="text-end"><?php if (can('sales_invoices.download_pdf')): ?><a class="btn btn-icon btn-sm" href="<?= e(route('sales.invoices.pdf', ['id' => $i['id']])) ?>" title="Download PDF" aria-label="Download PDF"><i data-lucide="download" class="icon-sm"></i></a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <h2 class="h6">Invoiced per item</h2>
    <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>#</th><th>Item</th><th class="text-end">Ordered</th><th class="text-end">On invoices</th><th class="text-end">Not invoiced</th></tr></thead><tbody>
        <?php foreach ($invoiceable as $a): ?><tr><td><?= (int) $a['item']['line_no'] ?></td><td><?= e($a['item']['product_name']) ?></td><td class="text-end"><?= e(Qty::format($a['ordered'])) ?></td><td class="text-end"><?= e(Qty::format($a['invoiced'])) ?></td><td class="text-end"><?= e(Qty::format(max(0, $a['remaining']))) ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Drafts, pending and posted invoices all count, so the same quantity cannot be invoiced twice. Credit and debit notes are Phase 10; GST returns are Phase 13.</p>

<?php elseif ($tab === 'picking' || $tab === 'packing'): ?>
    <div class="qty-ladder mb-4"><?php $tot = array_fill_keys(['ordered', 'reserved', 'picked', 'packed', 'dispatched', 'delivered', 'pending'], 0); foreach ($quantities as $q) { foreach ($tot as $k => $_) { $tot[$k] += $q[$k]; } } ?>
        <?php foreach ($tot as $k => $v): ?><div><span class="k"><?= e(ucfirst($k)) ?></span><span class="v"><?= e(Qty::format($v)) ?></span></div><?php endforeach; ?></div>
    <?php if ($fwarehouses === []): ?><?= $view->partial('partials/empty', ['icon' => 'warehouse', 'text' => 'This order has no warehouse allocation in your warehouses.']) ?><?php endif; ?>
    <?php if ($tab === 'picking'): ?>
        <?php foreach ($fwarehouses as $wh): if ($wh['pickable'] === []) { continue; } ?>
            <div class="border rounded p-3 mb-3"><div class="d-flex flex-wrap justify-content-between gap-2 align-items-center"><div><b><?= e($wh['code']) ?></b> · <?= count($wh['pickable']) ?> line(s) still to put on a picking list
                <span class="d-block small text-secondary"><?= e(implode(', ', array_map(static fn ($a) => $a['product_name'] . ' ' . Qty::format($a['need']) . ($a['status'] !== 'reserved' && (int) $a['tracks_inventory'] ? ' (not reserved)' : ''), $wh['pickable']))) ?></span></div>
                <?php if (in_array($st, FulfillmentService::FULFILLABLE, true) && can('sales_fulfillment.create_picking')): ?><form method="post" action="<?= e(route('sales.picking.create', ['id' => $id])) ?>" class="d-flex gap-2 align-items-center"><?= csrf_field() ?><input type="hidden" name="warehouse_id" value="<?= (int) $wh['id'] ?>">
                    <?php if ($pickers !== []): ?><select class="form-select form-select-sm" name="assigned_to" aria-label="Picker"><option value="">Unassigned</option><?php foreach ($pickers as $u): ?><option value="<?= (int) $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
                    <button class="btn btn-sm btn-primary text-nowrap" type="submit"><i data-lucide="clipboard-plus" class="icon-sm"></i>Create picking list</button></form><?php endif; ?></div></div>
        <?php endforeach; ?>
        <?php if ($tasks === []): ?><p class="small text-secondary">No picking lists yet.</p><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Picking list</th><th>Warehouse</th><th>Picker</th><th class="text-end">Picked / required</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($tasks as $t): ?><tr><td data-label="Picking list"><a class="text-mono fw-semibold" href="<?= e(route('sales.picking.show', ['id' => $t['id']])) ?>"><?= e($t['picking_no']) ?></a><span class="d-block small text-secondary"><?= e(format_date($t['picking_date'])) ?></span></td><td data-label="Warehouse"><?= e($t['warehouse_code']) ?></td>
                <td data-label="Picker"><?= e($t['assigned_name'] ?? 'Unassigned') ?></td><td data-label="Picked" class="text-end"><?= e(Qty::format(Qty::fromDb($t['picked_total']))) ?> / <?= e(Qty::format(Qty::fromDb($t['required_total']))) ?></td>
                <td data-label="Status"><?= SalesView::pill((string) $t['status'], FulfillmentService::TASK_STATUSES[$t['status']]) ?><?= (int) $t['has_discrepancy'] ? ' ' . SalesView::pill('exception', 'Short') : '' ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    <?php else: ?>
        <?php foreach ($fwarehouses as $wh): if ($wh['packable'] === []) { continue; } ?>
            <div class="border rounded p-3 mb-3 d-flex flex-wrap justify-content-between gap-2 align-items-center"><div><b><?= e($wh['code']) ?></b> · verified picks waiting to be packed: <?= e(Qty::format(array_sum(array_column($wh['packable'], 'left')))) ?></div>
                <?php if (can('sales_fulfillment.manage_packing')): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.packages.create', ['id' => $id, 'warehouse' => $wh['id']])) ?>"><i data-lucide="package-plus" class="icon-sm"></i>New package</a><?php endif; ?></div>
        <?php endforeach; ?>
        <?php if ($packages === []): ?><p class="small text-secondary">No packages yet.</p><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Package</th><th>Warehouse</th><th>Type</th><th class="text-end">Weight</th><th class="text-end">Quantity</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($packages as $p): ?><tr><td data-label="Package"><a class="text-mono fw-semibold" href="<?= e(route('sales.packages.show', ['id' => $p['id']])) ?>"><?= e($p['package_ref']) ?></a></td><td data-label="Warehouse"><?= e($p['warehouse_code']) ?></td>
                <td data-label="Type"><?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? '') ?></td><td data-label="Weight" class="text-end"><?= $p['weight_kg'] !== null ? e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '—' ?></td>
                <td data-label="Quantity" class="text-end"><?= e(Qty::format(Qty::fromDb($p['quantity']))) ?></td><td data-label="Status"><?= SalesView::pill((string) $p['status'], FulfillmentService::PACKAGE_STATUSES[$p['status']]) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    <?php endif; ?>

<?php elseif ($tab === 'dispatch'): ?>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="small"><?= $dispatchable !== [] ? count($dispatchable) . ' packed package(s) ready to dispatch.' : 'No packed packages waiting for dispatch.' ?></div>
        <?php if ($dispatchable !== [] && in_array($st, FulfillmentService::FULFILLABLE, true) && can('sales_dispatch.create_dispatch')): ?><a class="btn btn-sm btn-primary" href="<?= e(route('sales.dispatches.create', ['order' => $id])) ?>"><i data-lucide="truck" class="icon-sm"></i>Create dispatch</a><?php endif; ?>
    </div>
    <?php if ($dispatches === []): ?><?= $view->partial('partials/empty', ['icon' => 'truck', 'text' => 'Nothing dispatched yet.']) ?><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Dispatch</th><th>Warehouse</th><th>Provider · AWB</th><th class="text-end">Packages · qty</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($dispatches as $d): ?><tr><td data-label="Dispatch"><a class="text-mono fw-semibold" href="<?= e(route('sales.dispatches.show', ['id' => $d['id']])) ?>"><?= e($d['dispatch_no']) ?></a><span class="d-block small text-secondary"><?= e($d['dispatch_date'] ? format_date($d['dispatch_date']) : 'not dispatched') ?></span></td>
            <td data-label="Warehouse"><?= e($d['warehouse_code']) ?></td><td data-label="Provider" class="small"><?= e($d['provider_name'] ?? DispatchService::MODES[$d['shipping_mode']] ?? '') ?><span class="d-block text-mono"><?= e($d['awb_number'] ?? '') ?></span></td>
            <td data-label="Packages" class="text-end"><?= (int) $d['package_count'] ?> · <?= e(Qty::format(Qty::fromDb($d['quantity']))) ?></td><td data-label="Status"><?= SalesView::pill((string) $d['status'], DispatchService::STATUSES[$d['status']]) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Confirming a dispatch posts an outward stock document in the inventory module and fulfils exactly the dispatched part of the reservation; the rest stays reserved.</p>

<?php elseif ($tab === 'tracking'): ?>
    <?php if ($dispatches === []): ?><?= $view->partial('partials/empty', ['icon' => 'map-pinned', 'text' => 'No shipments yet.']) ?><?php endif; ?>
    <?php foreach ($dispatches as $d): ?><div class="border rounded p-3 mb-3">
        <div class="d-flex flex-wrap justify-content-between gap-2"><div><a class="text-mono fw-semibold" href="<?= e(route('sales.dispatches.show', ['id' => $d['id']])) ?>"><?= e($d['dispatch_no']) ?></a> · <?= e($d['provider_name'] ?? 'No provider') ?> <span class="text-mono small"><?= e($d['awb_number'] ?? '') ?></span></div>
            <div><?= $d['tracking_status'] ? SalesView::pill((string) $d['tracking_status'], DispatchService::TRACKING[$d['tracking_status']]) : '' ?> <span class="small text-secondary"><?= $d['actual_delivery_date'] ? 'Delivered ' . e(format_date($d['actual_delivery_date'])) : ($d['expected_delivery_date'] ? 'Expected ' . e(format_date($d['expected_delivery_date'])) : '') ?></span></div></div>
        <?php if (($events[(int) $d['id']] ?? []) !== []): ?><ul class="list-unstyled small mb-0 mt-2"><?php foreach ($events[(int) $d['id']] as $ev): ?><li><?= e(format_datetime($ev['event_at'])) ?> — <b><?= e(DispatchService::TRACKING[$ev['status']] ?? $ev['status']) ?></b><?= $ev['location'] ? ' · ' . e($ev['location']) : '' ?><?= $ev['notes'] ? ' · ' . e($ev['notes']) : '' ?></li><?php endforeach; ?></ul><?php endif; ?>
    </div><?php endforeach; ?>
    <p class="small text-secondary mb-0"><i data-lucide="info" class="icon-sm"></i> Tracking is updated by hand from the courier. Nothing is fetched live and nothing is marked delivered automatically.</p>
<?php endif; ?>
