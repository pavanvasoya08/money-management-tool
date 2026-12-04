<?php
/**
 * Invoice details. Everything shown comes from the invoice's stored snapshots, so later changes to the order,
 * customer, product or tax configuration do not change it.
 * @var array<string, mixed> $inv @var list<array<string, mixed>> $items @var array<int, list<array<string, mixed>>> $taxes
 * @var list<array<string, mixed>> $history @var array<string, mixed> $tpl @var list<array<string, mixed>> $dispatches @var array<string, mixed>|null $pending
 */
use App\Core\App;
use App\Services\Sales\InvoiceService;
use App\Support\AmountInWords;
use App\Support\Money;
use App\Support\SalesView;

$me = auth_user();
$id = (int) $inv['id'];
$st = (string) $inv['status'];
$cur = (string) $inv['currency'];
$I = 'sales_invoices.';
$money = App::fields()->access($me, InvoiceService::MODULE, 'invoice_amount');
$amt = static fn (mixed $v): string => SalesView::amountFor($me, InvoiceService::MODULE, 'invoice_amount', $v, $cur);
$sup = (array) json_decode((string) $inv['supplier_snapshot'], true);
$cus = (array) json_decode((string) $inv['customer_snapshot'], true);
$calc = (array) json_decode((string) $inv['calculation'], true);
$review = (array) ($calc['review'] ?? []);
$custGstin = App::fields()->access($me, InvoiceService::MODULE, 'customer_gstin');
$intra = $inv['supply_type'] === 'intra_state';
$post = static fn (string $name, string $label, string $icon, string $cls = 'btn-light'): string => '<form method="post" action="' . e(route($name, ['id' => $id])) . '" class="w-100">' . csrf_field()
    . '<button class="btn ' . $cls . ' w-100" type="submit"><i data-lucide="' . e($icon) . '"></i>' . e($label) . '</button></form>';
$reasonForm = static fn (string $name, string $summary, string $icon, string $help, string $button): string => '<details class="inline-edit w-100"><summary class="btn btn-light w-100 text-danger"><i data-lucide="' . e($icon) . '"></i>' . e($summary) . '</summary>'
    . '<form method="post" action="' . e(route($name, ['id' => $id])) . '" class="inline-edit-body">' . csrf_field() . '<p class="small text-secondary mb-2">' . e($help) . '</p>'
    . '<input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">' . e($button) . '</button></form></details>';
?>
<div class="row g-4">
    <div class="col-xl-4 col-xxl-3">
        <div class="card app-card profile-card">
            <div class="profile-top"><span class="avatar avatar-xl tone-blue" aria-hidden="true"><i data-lucide="file-text"></i></span>
                <div class="min-w-0"><h1 class="product-title text-mono"><?= e($inv['invoice_number'] ?? 'Draft #' . $id) ?></h1><div class="sub d-flex flex-wrap gap-1"><?= SalesView::pill($st, InvoiceService::STATUSES[$st]) ?>
                    <?= $inv['tax_status'] !== 'verified' ? SalesView::pill((string) $inv['tax_status'], ['review_required' => 'Tax review required', 'overridden' => 'Tax overridden'][$inv['tax_status']]) : '' ?></div></div></div>
            <dl class="detail-stack">
                <div><dt>Invoice total</dt><dd class="fs-5 fw-semibold"><?= $amt($inv['grand_total']) ?></dd></div>
                <div><dt>Type</dt><dd><?= $inv['document_type'] === 'bill_of_supply' ? 'Bill of supply' : 'Tax invoice' ?> · FY <?= e($inv['financial_year']) ?></dd></div>
                <div><dt>Invoice date</dt><dd><?= e(format_date($inv['invoice_date'])) ?></dd></div>
                <div><dt>Series</dt><dd><?= e($inv['series_name']) ?></dd></div>
                <div><dt>Order</dt><dd class="text-mono"><?= can('sales_orders.view') ? '<a href="' . e(route('sales.orders.show', ['id' => $inv['order_id'], 'tab' => 'invoices'])) . '">' . e($inv['order_number']) . '</a>' : e($inv['order_number']) ?><?= $inv['external_order_id'] ? '<span class="d-block small text-secondary">' . e($inv['external_order_id']) . '</span>' : '' ?></dd></div>
                <?php if ($inv['platform_name']): ?><div><dt>Channel</dt><dd><?= e($inv['platform_name'] . ($inv['account_name'] ? ' · ' . $inv['account_name'] : '')) ?></dd></div><?php endif; ?>
                <div><dt>Created</dt><dd class="small"><?= e(format_datetime($inv['created_at'])) ?> · <?= e($inv['created_by_name'] ?? '') ?></dd></div>
                <?php if ($inv['approved_at']): ?><div><dt>Approved</dt><dd class="small"><?= e(format_datetime($inv['approved_at'])) ?> · <?= e($inv['approved_by_name'] ?? 'Workflow') ?></dd></div><?php endif; ?>
                <?php if ($inv['posted_at']): ?><div><dt>Posted</dt><dd class="small"><?= e(format_datetime($inv['posted_at'])) ?> · <?= e($inv['posted_by_name'] ?? '') ?></dd></div><?php endif; ?>
            </dl>
            <div class="profile-actions">
                <?php if (can($I . 'download_pdf')): ?>
                    <a class="btn btn-light w-100" href="<?= e(route('sales.invoices.pdf', ['id' => $id, 'inline' => 1])) ?>" target="_blank" rel="noopener"><i data-lucide="printer"></i><?= $inv['pdf_stored_name'] === null ? 'Preview PDF (draft)' : 'View / print PDF' ?></a>
                    <a class="btn btn-light w-100" href="<?= e(route('sales.invoices.pdf', ['id' => $id])) ?>"><i data-lucide="download"></i>Download PDF</a>
                <?php endif; ?>
                <?php if ($st === 'draft'): ?>
                    <?php if (can($I . 'edit_draft')): ?><a class="btn btn-light w-100" href="<?= e(route('sales.invoices.edit', ['id' => $id])) ?>"><i data-lucide="pencil"></i>Edit draft</a><?php endif; ?>
                    <?php if (can($I . 'create') && $inv['tax_status'] !== 'review_required'): ?><?= $post('sales.invoices.submit', $inv['tax_status'] === 'overridden' ? 'Send for tax override approval' : 'Send for approval', 'send', 'btn-primary') ?><?php endif; ?>
                <?php endif; ?>
                <?php if ($st === 'approved' && can($I . 'post')): ?><?= $post('sales.invoices.post', 'Post & assign number', 'stamp', 'btn-primary') ?><?php endif; ?>
                <?php if (in_array($st, ['draft', 'pending_approval', 'approved'], true) && can($I . 'cancel')): ?><?= $reasonForm('sales.invoices.cancel', 'Cancel invoice', 'circle-x', 'The draft is kept with its history. Its quantities can be invoiced again.', 'Cancel invoice') ?><?php endif; ?>
                <?php if ($st === 'posted' && $inv['approval_stage'] === null): ?>
                    <?php if (can($I . 'cancel')): ?><?= $reasonForm('sales.invoices.cancel', 'Cancel posted invoice', 'circle-x', 'Needs cancellation approval. The number is never reused. Not possible once goods were dispatched against it — reverse it instead.', 'Request cancellation') ?><?php endif; ?>
                    <?php if (can($I . 'reverse')): ?><?= $reasonForm('sales.invoices.reverse', 'Reverse invoice', 'undo-2', 'Needs approval. The invoice stays on record as reversed; issue a credit note for it afterwards (no refund is created).', 'Request reversal') ?><?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8 col-xxl-9 min-w-0">
        <?php if ($review !== [] && $st === 'draft'): ?><div class="alert alert-danger small"><i data-lucide="triangle-alert" class="icon-sm"></i> <b>Tax review needed — this invoice cannot be approved yet:</b><ul class="mb-0 ps-3"><?php foreach ($review as $r): ?><li><?= e($r) ?></li><?php endforeach; ?></ul>
            <?= can($I . 'edit_draft') ? '<a href="' . e(route('sales.invoices.edit', ['id' => $id])) . '">Edit the draft</a> to enter an authorised tax override (with reason), or correct the tax configuration and save the draft again.' : '' ?></div><?php endif; ?>
        <?php if ($pending !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for <?= e(['tax_override' => 'tax override approval', 'approval' => 'approval', 'cancellation' => 'cancellation approval', 'reversal' => 'reversal approval'][$inv['approval_stage']] ?? 'approval') ?>. <a href="<?= e(route('approvals.show', ['id' => $pending['id']])) ?>">Open the request</a></div><?php endif; ?>
        <?php if ($st === 'approved'): ?><div class="alert alert-info small"><i data-lucide="stamp" class="icon-sm"></i> Approved. Posting takes the next number of the series (<?= e((new \App\Services\Sales\InvoiceSeriesService(App::db()))->preview(\App\Core\App::db()->first('SELECT * FROM sales_invoice_series WHERE id = ?', [$inv['series_id']]), (string) $inv['invoice_date'])) ?> is next) and stores the PDF.</div><?php endif; ?>
        <?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled <?= e(format_datetime($inv['cancelled_at'])) ?> by <?= e($inv['cancelled_by_name'] ?? '') ?>: <?= e($inv['cancel_reason'] ?? '') ?>.<?= $inv['invoice_number'] ? ' The number ' . e($inv['invoice_number']) . ' stays used.' : '' ?></div><?php endif; ?>
        <?php if ($st === 'reversed'): ?><div class="alert alert-secondary small"><i data-lucide="undo-2" class="icon-sm"></i> Reversed <?= e(format_datetime($inv['reversed_at'])) ?> by <?= e($inv['reversed_by_name'] ?? '') ?>: <?= e($inv['reversal_reason'] ?? '') ?>. Credit note reference <span class="text-mono"><?= e($inv['credit_note_reference'] ?? '') ?></span>. <?= str_starts_with((string) $inv['credit_note_reference'], 'CN-PENDING/') ? 'Issue a credit note for it below.' : 'Credit note issued.' ?></div><?php endif; ?>

        <?php if (in_array($st, ['posted', 'reversed'], true) && can('sales_adjustment_notes.view')): $adjNotes = (new \App\Services\Sales\Notes\AdjustmentNoteService(App::db()))->forInvoice($id, $me); ?>
        <div class="card app-card list-card mb-4"><div class="list-card-head"><h2 class="h6 mb-0">Credit &amp; debit notes</h2><div class="d-flex gap-2">
            <?php if (can('sales_adjustment_notes.create_credit')): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.notes.create', ['type' => 'credit', 'invoice_id' => $id])) ?>"><i data-lucide="file-minus" class="icon-sm"></i>Credit note</a><?php endif; ?>
            <?php if (can('sales_adjustment_notes.create_debit') && $st === 'posted'): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.notes.create', ['type' => 'debit', 'invoice_id' => $id])) ?>"><i data-lucide="file-plus" class="icon-sm"></i>Debit note</a><?php endif; ?></div></div>
        <?php if ($adjNotes === []): ?><div class="card-body small text-secondary">No credit or debit notes against this invoice.</div><?php else: ?><ul class="list-group list-group-flush">
            <?php foreach ($adjNotes as $an): ?><li class="list-group-item d-flex justify-content-between gap-2"><span><a class="text-mono" href="<?= e(route('sales.notes.show', ['id' => $an['id']])) ?>"><?= e($an['note_number'] ?? 'Draft #' . $an['id']) ?></a> · <?= e(ucfirst((string) $an['note_type'])) ?> note · <?= e(format_date($an['note_date'])) ?></span>
                <span><?= \App\Support\RefundView::amount($an['grand_total']) ?> <?= \App\Support\RefundView::note((string) $an['status']) ?></span></li><?php endforeach; ?></ul><?php endif; ?></div>
        <?php endif; ?>
        <div class="card app-card mb-4"><div class="card-header">Parties</div><div class="card-body row g-4">
            <div class="col-md-4"><h2 class="h6">Supplier</h2><p class="small mb-0"><b><?= e($sup['legal_name'] ?? '') ?></b><?= !empty($sup['trade_name']) && $sup['trade_name'] !== $sup['legal_name'] ? '<br>' . e($sup['trade_name']) : '' ?><br>GSTIN <span class="text-mono"><?= e($sup['gstin'] ?? '') ?></span><br><?= e($sup['address'] ?? '') ?><br><?= e(($sup['state_name'] ?? '') . ' (' . ($sup['state_code'] ?? '') . ')') ?></p></div>
            <div class="col-md-4"><h2 class="h6">Bill to</h2><p class="small mb-0"><b><?= e(SalesView::customer($me, 'customer_name', $cus['business_name'] ?? $cus['name'] ?? '') ?: '—') ?></b>
                <?php if (!empty($cus['gstin'])): ?><br>GSTIN <span class="text-mono"><?= e($custGstin->showsRealValue() ? $cus['gstin'] : ($custGstin->canView() ? '•••••••••••••••' : '')) ?></span><?php endif; ?><br><?= e(SalesView::address($me, $inv['billing_snapshot']) ?: '—') ?></p></div>
            <div class="col-md-4"><h2 class="h6">Ship to</h2><p class="small mb-0"><?= e(SalesView::address($me, $inv['shipping_snapshot']) ?: '—') ?></p>
                <p class="small mb-0 mt-2">Place of supply: <b><?= e($inv['place_of_supply'] ?? 'Unknown') ?></b><br><?= e(['intra_state' => 'Intra-state — CGST + SGST', 'inter_state' => 'Inter-state — IGST', 'unknown' => 'Supply type unknown'][$inv['supply_type']]) ?></p></div>
        </div></div>

        <div class="card app-card mb-4"><div class="card-header">Items</div>
            <div class="table-responsive"><table class="table app-table mb-0 table-stack">
                <thead><tr><th>#</th><th>Item</th><th>HSN/SAC</th><th class="text-end">Qty</th><th class="text-end">Rate</th><th class="text-end">Discount</th><th class="text-end">Taxable</th><th>Tax</th><th class="text-end">Total</th></tr></thead>
                <tbody><?php foreach ($items as $it): ?><tr>
                    <td data-label="#"><?= (int) $it['line_no'] ?></td>
                    <td data-label="Item" class="item-col"><span class="fw-semibold"><?= e($it['product_name']) ?></span><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?></span>
                        <?php if ($it['tax_source'] !== 'config'): ?><span class="d-block small"><?= SalesView::pill($it['tax_source'] === 'missing' ? 'review_required' : 'overridden', ['missing' => 'Tax missing', 'override' => 'Tax override', 'order_override' => 'Order override'][$it['tax_source']]) ?> <span class="text-secondary"><?= e($it['tax_note'] ?? '') ?></span></span><?php endif; ?></td>
                    <td data-label="HSN" class="text-mono"><?= e($it['hsn_code'] ?? '—') ?></td>
                    <td data-label="Qty" class="text-end"><?= SalesView::qty($it['quantity']) ?> <span class="small text-secondary"><?= e($it['unit']) ?></span></td>
                    <td data-label="Rate" class="text-end"><?= $amt($it['unit_price']) ?></td>
                    <td data-label="Discount" class="text-end"><?= Money::fromDb($it['discount_amount']) > 0 ? $amt($it['discount_amount']) : '—' ?></td>
                    <td data-label="Taxable" class="text-end"><?= $amt($it['taxable_value']) ?></td>
                    <td data-label="Tax" class="small text-nowrap"><?php foreach ($taxes[(int) $it['id']] ?? [] as $x): ?><?= e(strtoupper($x['tax_type'])) ?> <?= SalesView::rate($x['rate']) ?><?= $money->showsRealValue() ? ' · ' . e(Money::format(Money::fromDb($x['amount']))) : '' ?><br><?php endforeach; ?><?= empty($taxes[(int) $it['id']]) ? e(ucfirst(str_replace('_', ' ', (string) $it['tax_applicability']))) : '' ?></td>
                    <td data-label="Total" class="text-end fw-semibold"><?= $amt($it['line_total']) ?></td>
                </tr><?php endforeach; ?></tbody>
            </table></div>
        </div>

        <div class="row g-4 mb-4">
            <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Totals</div><table class="table app-table mb-0"><tbody>
                <tr><td>Items (gross)</td><td class="text-end"><?= $amt($inv['items_gross']) ?></td></tr>
                <tr><td>Discounts</td><td class="text-end">− <?= $amt($inv['discount_total']) ?></td></tr>
                <tr class="fw-semibold"><td>Taxable value</td><td class="text-end"><?= $amt($inv['taxable_total']) ?></td></tr>
                <?php if ($intra || Money::fromDb($inv['cgst_total'])): ?><tr><td>CGST</td><td class="text-end"><?= $amt($inv['cgst_total']) ?></td></tr><tr><td>SGST / UTGST</td><td class="text-end"><?= $amt($inv['sgst_total']) ?></td></tr><?php endif; ?>
                <?php if (!$intra || Money::fromDb($inv['igst_total'])): ?><tr><td>IGST</td><td class="text-end"><?= $amt($inv['igst_total']) ?></td></tr><?php endif; ?>
                <?php if (Money::fromDb($inv['cess_total'])): ?><tr><td>Cess</td><td class="text-end"><?= $amt($inv['cess_total']) ?></td></tr><?php endif; ?>
                <tr><td>Shipping</td><td class="text-end"><?= $amt($inv['shipping_charges']) ?></td></tr>
                <?php if (Money::fromDb($inv['other_charges'])): ?><tr><td>Other charges</td><td class="text-end"><?= $amt($inv['other_charges']) ?></td></tr><?php endif; ?>
                <?php if (Money::fromDb($inv['round_off'])): ?><tr><td>Round-off</td><td class="text-end"><?= $amt($inv['round_off']) ?></td></tr><?php endif; ?>
                <tr class="fw-semibold fs-6"><td>Invoice total</td><td class="text-end"><?= $amt($inv['grand_total']) ?></td></tr>
            </tbody></table>
            <?php if ($money->showsRealValue()): ?><div class="card-body small text-secondary border-top">In words: <?= e(AmountInWords::inr(Money::fromDb($inv['grand_total']))) ?></div><?php endif; ?></div></div>
            <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Notes, terms and links</div><div class="card-body small">
                <?php if ($inv['notes']): ?><h2 class="h6">Notes</h2><p><?= nl2br(e($inv['notes'])) ?></p><?php endif; ?>
                <?php if ($inv['terms']): ?><h2 class="h6">Terms</h2><p><?= nl2br(e($inv['terms'])) ?></p><?php endif; ?>
                <h2 class="h6">Bank details on the PDF</h2><p><?= $tpl['bank'] !== null ? (App::fields()->access($me, InvoiceService::MODULE, 'bank_details')->showsRealValue() ? e(($tpl['bank']['bank_name'] ?? '') . ' · A/c ••••' . ($tpl['bank']['last4'] ?? '') . ' · ' . ($tpl['bank']['ifsc'] ?? '')) : 'Included (hidden for your role)') : 'Not printed' ?></p>
                <h2 class="h6">Dispatches</h2><?php if ($dispatches === []): ?><p class="mb-0 text-secondary">None linked.</p><?php else: ?><ul class="mb-0 ps-3"><?php foreach ($dispatches as $d): ?><li><?= can('sales_dispatch.view') ? '<a class="text-mono" href="' . e(route('sales.dispatches.show', ['id' => $d['id']])) . '">' . e($d['dispatch_no']) . '</a>' : e($d['dispatch_no']) ?> <?= SalesView::pill((string) $d['status']) ?></li><?php endforeach; ?></ul><?php endif; ?>
                <p class="text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Calculated with exact decimal arithmetic from the Phase 6 tax configuration. This screen does not file GST or check GST compliance (Phase 13).</p>
            </div></div></div>
        </div>

        <?php if (can($I . 'view_history')): ?><div class="card app-card"><div class="card-header">History</div><div class="card-body">
            <?php if ($history === []): ?><p class="small text-secondary mb-0">No history.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($history as $h): ?><li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span>
                <div class="min-w-0 flex-grow-1"><div class="small"><?= e($h['description']) ?><?= $h['to_status'] ? ' <span class="text-secondary">(' . e(($h['from_status'] ? str_replace('_', ' ', $h['from_status']) . ' → ' : '') . str_replace('_', ' ', $h['to_status'])) . ')</span>' : '' ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div><?php endif; ?>
    </div>
</div>
