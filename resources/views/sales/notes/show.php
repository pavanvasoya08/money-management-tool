<?php
/**
 * Credit / debit note: original invoice reference, lines with their tax rows, totals, actions (submit, approve, post,
 * cancel, PDF), linked refunds and history.
 * @var array<string, mixed> $n @var list<array<string, mixed>> $items @var array<int, list<array<string, mixed>>> $taxes @var list<array<string, mixed>> $history
 * @var array<string, mixed>|null $pending @var bool|null $canDecide @var list<array<string, mixed>> $refunds
 */
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\RefundView;

$me = auth_user();
$id = (int) $n['id'];
$st = (string) $n['status'];
$type = (string) $n['note_type'];
$X = 'sales_adjustment_notes.';
$canCreate = can($X . 'create_' . $type);
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($n['note_number'] ?? ucfirst($type) . ' note — draft #' . $id) ?></h1><p><?= RefundView::pill($type, ucfirst($type) . ' note') ?> against invoice
        <?= can('sales_invoices.view') ? '<a class="text-mono" href="' . e(route('sales.invoices.show', ['id' => $n['invoice_id']])) . '">' . e($n['original_invoice_number']) . '</a>' : e($n['original_invoice_number']) ?>
        of <?= e(format_date($n['original_invoice_date'])) ?> · <?= e(RefundView::customer($me, $n['customer_name'], AdjustmentNoteService::MODULE)) ?> · <?= RefundView::note($st) ?></p></div>
    <div class="page-actions">
        <?php if (can($X . 'download_pdf')): ?><a class="btn btn-light" href="<?= e(route('sales.notes.pdf', ['id' => $id])) ?>" target="_blank" rel="noopener"><i data-lucide="file-text" class="icon-sm"></i><?= $st === 'posted' || $st === 'cancelled' && $n['note_number'] ? 'PDF' : 'Preview PDF' ?></a><?php endif; ?>
        <?php if ($st === 'draft' && can($X . 'edit_draft') && $canCreate): ?><a class="btn btn-light" href="<?= e(route('sales.notes.edit', ['id' => $id])) ?>"><i data-lucide="pencil" class="icon-sm"></i>Edit</a><?php endif; ?>
        <?php if ($st === 'draft' && $canCreate): ?><form method="post" action="<?= e(route('sales.notes.submit', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="send" class="icon-sm"></i>Submit for approval</button></form><?php endif; ?>
        <?php if ($st === 'approved' && $canCreate): ?><form method="post" action="<?= e(route('sales.notes.post', ['id' => $id])) ?>" data-confirm="Post this note? It gets its number and can no longer be edited."><?= csrf_field() ?><button class="btn btn-success" type="submit"><i data-lucide="stamp" class="icon-sm"></i>Post note</button></form><?php endif; ?>
    </div>
</div>
<?php if ($st === 'pending_approval' && $pending !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for the <?= e($type) ?> note approval workflow (step <?= (int) $pending['current_step'] ?>). <a href="<?= e(route('approvals.show', ['id' => $pending['id']])) ?>">Open the request</a></div><?php endif; ?>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled<?= $n['cancelled_at'] ? ' ' . e(format_datetime($n['cancelled_at'])) : '' ?>: <?= e($n['cancel_reason'] ?? '') ?><?= $n['note_number'] ? ' — number ' . e($n['note_number']) . ' stays used and is never reused.' : '' ?></div><?php endif; ?>
<?php if ($st === 'posted'): ?><div class="alert alert-success small"><i data-lucide="stamp" class="icon-sm"></i> Posted <?= e(format_datetime($n['posted_at'])) ?>. A posted note is never edited or deleted; it can only be cancelled with a reason.</div><?php endif; ?>
<?php if ($st === 'pending_approval' && $canDecide): ?>
<div class="card app-card mb-4 border-warning"><div class="card-header">Decision</div><div class="card-body row g-3">
    <?php if (can($X . 'approve')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.notes.approve', ['id' => $id])) ?>"><?= csrf_field() ?><label class="form-label small" for="ap-c">Comment (optional)</label><input class="form-control form-control-sm mb-2" id="ap-c" name="comment" maxlength="500"><button class="btn btn-success" type="submit">Approve</button></form><?php endif; ?>
    <?php if (can($X . 'reject')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.notes.reject', ['id' => $id])) ?>"><?= csrf_field() ?><label class="form-label small" for="rj-r">Reason</label><input class="form-control form-control-sm mb-2" id="rj-r" name="reason" maxlength="500" required><button class="btn btn-outline-danger" type="submit">Reject</button></form><?php endif; ?>
</div></div><?php endif; ?>
<div class="row g-4">
    <div class="col-xl-4">
        <div class="card app-card mb-4"><div class="card-header">Note</div><div class="card-body"><dl class="detail-stack mb-0">
            <div><dt>Date</dt><dd><?= e(format_date($n['note_date'])) ?></dd></div>
            <div><dt>Reason</dt><dd><?= e(AdjustmentNoteService::REASONS[$type][$n['reason_type']] ?? $n['reason_type']) ?><span class="d-block small"><?= e($n['reason']) ?></span></dd></div>
            <?php if ($n['adjustment_reference']): ?><div><dt>Adjustment reference</dt><dd class="text-mono"><?= e($n['adjustment_reference']) ?></dd></div><?php endif; ?>
            <div><dt>GSTIN</dt><dd class="text-mono"><?= e($n['gstin']) ?></dd></div>
            <div><dt>Place of supply</dt><dd><?= e($n['place_of_supply'] ?? '—') ?> · <?= e(str_replace('_', '-', (string) $n['supply_type'])) ?></dd></div>
            <div><dt>Order</dt><dd class="text-mono"><?= e($n['order_number']) ?></dd></div>
            <?php if ($n['return_no']): ?><div><dt>Return</dt><dd class="text-mono"><a href="<?= e(route('sales.returns.show', ['id' => $n['return_id']])) ?>"><?= e($n['return_no']) ?></a></dd></div><?php endif; ?>
            <?php if ($n['series_name']): ?><div><dt>Series</dt><dd><?= e($n['series_name']) ?> · <?= e($n['financial_year']) ?></dd></div><?php endif; ?>
            <div><dt>Created</dt><dd><?= e($n['created_by_name'] ?? '') ?> · <?= e(format_datetime($n['created_at'])) ?></dd></div>
            <?php if ($n['approved_by_name']): ?><div><dt>Approved</dt><dd><?= e($n['approved_by_name']) ?> · <?= e(format_datetime($n['approved_at'])) ?></dd></div><?php endif; ?>
        </dl></div>
        <?php if (in_array($st, ['draft', 'approved', 'posted'], true) && can($X . 'cancel')): ?><div class="card-footer bg-white"><form method="post" action="<?= e(route('sales.notes.cancel', ['id' => $id])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
            <input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Reason for cancelling" aria-label="Reason for cancelling" required><button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Cancel note</button></form></div><?php endif; ?>
        </div>
        <?php if ($refunds !== []): ?><div class="card app-card mb-4"><div class="card-header">Refunds paying out this note</div><ul class="list-group list-group-flush">
            <?php foreach ($refunds as $f): ?><li class="list-group-item d-flex justify-content-between"><a class="text-mono" href="<?= e(route('sales.refunds.show', ['id' => $f['id']])) ?>"><?= e($f['refund_no']) ?></a><span><?= RefundView::amount($f['total_amount']) ?> <?= RefundView::status($f['status']) ?></span></li><?php endforeach; ?>
        </ul></div><?php elseif ($type === 'credit' && $st === 'posted' && can('sales_refunds.create')): ?>
            <a class="btn btn-light w-100 mb-4" href="<?= e(route('sales.refunds.create', ['order_id' => $n['order_id'], 'type' => $n['return_id'] ? 'return' : 'adjustment', 'return_id' => $n['return_id'], 'invoice_id' => $n['invoice_id'], 'credit_note_id' => $id])) ?>"><i data-lucide="hand-coins" class="icon-sm"></i>Refund this credit note</a><?php endif; ?>
    </div>
    <div class="col-xl-8">
        <div class="card app-card list-card mb-4"><div class="list-card-head"><h2 class="h6 mb-0">Lines</h2><span class="small text-secondary">Tax rows copied from the invoice line</span></div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Description</th><th>HSN</th><th class="text-end">Qty</th><th class="text-end">Taxable</th><th>Tax</th><th class="text-end">Total</th></tr></thead><tbody>
        <?php foreach ($items as $it): ?><tr><td data-label="#"><?= (int) $it['line_no'] ?></td><td data-label="Description"><?= e($it['description']) ?><span class="d-block small text-secondary"><?= e(['quantity' => 'Quantity', 'value' => 'Value adjustment', 'charge' => 'Charge'][$it['line_kind']]) ?></span></td>
            <td data-label="HSN" class="text-mono small"><?= e($it['hsn_code'] ?? '') ?></td><td data-label="Qty" class="text-end"><?= Qty::fromDb($it['quantity']) > 0 ? e(Qty::format(Qty::fromDb($it['quantity'])) . ' ' . $it['unit']) : '—' ?></td>
            <td data-label="Taxable" class="text-end"><?= RefundView::amount($it['taxable_value']) ?></td>
            <td data-label="Tax" class="small"><?php foreach ($taxes[(int) $it['id']] ?? [] as $t): ?><span class="d-block"><?= e(strtoupper($t['tax_type'])) ?> <?= e(Percent::format(Percent::fromDb($t['rate']))) ?>: <?= RefundView::amount($t['amount']) ?></span><?php endforeach; ?><?= ($taxes[(int) $it['id']] ?? []) === [] ? '—' : '' ?></td>
            <td data-label="Total" class="text-end fw-semibold"><?= RefundView::amount($it['line_total']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="card-body border-top"><dl class="detail-grid mb-0">
            <div><dt>Taxable value</dt><dd><?= RefundView::amount($n['taxable_total']) ?></dd></div>
            <?php if ($n['supply_type'] === 'inter_state'): ?><div><dt>IGST</dt><dd><?= RefundView::amount($n['igst_total']) ?></dd></div><?php else: ?><div><dt>CGST</dt><dd><?= RefundView::amount($n['cgst_total']) ?></dd></div><div><dt>SGST / UTGST</dt><dd><?= RefundView::amount($n['sgst_total']) ?></dd></div><?php endif; ?>
            <?php if (Money::fromDb($n['cess_total']) !== 0): ?><div><dt>Cess</dt><dd><?= RefundView::amount($n['cess_total']) ?></dd></div><?php endif; ?>
            <?php if (Money::fromDb($n['other_amount']) !== 0): ?><div><dt>Charges</dt><dd><?= RefundView::amount($n['other_amount']) ?></dd></div><?php endif; ?>
            <div><dt><?= e(ucfirst($type)) ?> note total</dt><dd class="fw-semibold"><?= RefundView::amount($n['grand_total']) ?></dd></div>
        </dl></div></div>
        <?php if (can($X . 'view_history')): ?><div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">History</h2></div><ul class="list-group list-group-flush">
            <?php foreach (array_reverse($history) as $h): ?><li class="list-group-item small"><span class="text-secondary"><?= e(format_datetime($h['created_at'])) ?> · <?= e($h['user_name'] ?? 'System') ?></span><span class="d-block"><?= e($h['description']) ?></span></li><?php endforeach; ?>
        </ul></div><?php endif; ?>
    </div>
</div>
