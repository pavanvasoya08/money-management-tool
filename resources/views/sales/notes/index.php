<?php
/** Credit and debit notes list. @var \App\Core\Paginator $rows @var array<string, mixed> $f */
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Support\RefundView;

$me = auth_user();
?>
<div class="page-head">
    <div><h1>Credit &amp; debit notes</h1><p>Notes issued against posted invoices, with the invoice's tax snapshot. Posted notes are never edited or deleted; a cancelled note keeps its number.</p></div>
    <div class="page-actions">
        <?php if (can('sales_adjustment_notes.create_credit')): ?><a class="btn btn-primary" href="<?= e(route('sales.notes.create', ['type' => 'credit'])) ?>"><i data-lucide="file-minus" class="icon-sm"></i>New credit note</a><?php endif; ?>
        <?php if (can('sales_adjustment_notes.create_debit')): ?><a class="btn btn-light" href="<?= e(route('sales.notes.create', ['type' => 'debit'])) ?>"><i data-lucide="file-plus" class="icon-sm"></i>New debit note</a><?php endif; ?>
    </div>
</div>
<form method="get" action="<?= e(route('sales.notes.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Note, invoice or order number"></div>
    <div class="col-md-2"><label class="form-label small" for="f-t">Type</label><select class="form-select form-select-sm" id="f-t" name="note_type"><option value="">Both</option><option value="credit" <?= $f['note_type'] === 'credit' ? 'selected' : '' ?>>Credit notes</option><option value="debit" <?= $f['note_type'] === 'debit' ? 'selected' : '' ?>>Debit notes</option></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-st">Status</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">All</option><?php foreach (AdjustmentNoteService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-from">Note date from</label><input class="form-control form-control-sm" type="date" id="f-from" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="f-to">to</label><input class="form-control form-control-sm" type="date" id="f-to" name="to" value="<?= e($f['to']) ?>"></div>
    <div class="col-md-1"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
<?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'file-minus', 'text' => 'No notes match.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Note</th><th>Type</th><th>Invoice / order</th><th>Customer</th><th>Reason</th><th class="text-end">Taxable</th><th class="text-end">Tax</th><th class="text-end">Total</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows->items as $n): ?><tr>
    <td data-label="Note"><a class="text-mono fw-semibold" href="<?= e(route('sales.notes.show', ['id' => $n['id']])) ?>"><?= e($n['note_number'] ?? 'Draft #' . $n['id']) ?></a><span class="d-block small text-secondary"><?= e(format_date($n['note_date'])) ?></span></td>
    <td data-label="Type"><?= RefundView::pill((string) $n['note_type'], ucfirst((string) $n['note_type'])) ?></td>
    <td data-label="Invoice / order" class="text-mono"><?= e($n['invoice_number']) ?><span class="d-block small text-secondary"><?= e($n['order_number']) ?></span></td>
    <td data-label="Customer"><?= e(RefundView::customer($me, $n['customer_name'], AdjustmentNoteService::MODULE)) ?></td>
    <td data-label="Reason" class="small"><?= e(AdjustmentNoteService::REASONS[$n['note_type']][$n['reason_type']] ?? $n['reason_type']) ?><?= $n['return_no'] ? '<span class="d-block text-mono text-secondary">' . e($n['return_no']) . '</span>' : '' ?></td>
    <td data-label="Taxable" class="text-end"><?= RefundView::amount($n['taxable_total']) ?></td><td data-label="Tax" class="text-end"><?= RefundView::amount($n['tax_total']) ?></td><td data-label="Total" class="text-end fw-semibold"><?= RefundView::amount($n['grand_total']) ?></td>
    <td data-label="Status"><?= RefundView::note((string) $n['status']) ?></td>
</tr><?php endforeach; ?></tbody></table></div>
<?= $view->partial('partials/pagination', ['paginator' => $rows]) ?><?php endif; ?></div>
