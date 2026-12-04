<?php
/**
 * Create or edit a draft credit / debit note. Quantities and values are entered per invoice line; tax always comes from
 * the invoice line's stored tax rows.
 * @var array<string, mixed> $invoice @var string $type @var array<string, mixed>|null $n @var array<int|string, array<string, mixed>> $saved @var array<string, mixed> $cr
 * @var list<array<string, mixed>> $returns @var array<string, mixed>|null $return @var int $refundId @var array<string, mixed>|null $series
 */
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\RefundView;

$credit = $type === 'credit';
$val = static fn (string $k, mixed $default = ''): string => (string) old($k, (string) ($n[$k] ?? $default));
$retLine = [];
foreach ($cr['return_lines'] as $riId => $rl) {
    if ($rl['invoice_item_id'] !== null) {
        $retLine[$rl['invoice_item_id']] = $rl;
    }
}
?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p>Against invoice <span class="text-mono"><?= e($invoice['invoice_number']) ?></span> of <?= e(format_date($invoice['invoice_date'])) ?> (<?= RefundView::amount($invoice['grand_total']) ?>, <?= e(str_replace('_', '-', (string) $invoice['supply_type'])) ?>).
    Tax is taken from the invoice lines' stored rates — never retyped.</p></div></div>
<?php if ($series === null): ?><div class="alert alert-warning small"><i data-lucide="list-ordered" class="icon-sm"></i> There is no active <?= e($type) ?> note series for this GSTIN yet. You can save and approve the note, but it can be posted only after a series is set up<?= can('sales_adjustment_notes.manage_series') ? ' in <a href="' . e(route('sales.notes.series')) . '">Note numbering</a>' : '' ?>.</div><?php endif; ?>
<?php if ($credit && $returns !== [] && $n === null): ?>
<form method="get" action="<?= e(route('sales.notes.create')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end"><input type="hidden" name="type" value="credit"><input type="hidden" name="invoice_id" value="<?= (int) $invoice['id'] ?>"><input type="hidden" name="refund_id" value="<?= (int) $refundId ?>">
    <div class="col-md-4"><label class="form-label small" for="c-ret">For returned goods of</label><select class="form-select form-select-sm" id="c-ret" name="return_id"><option value="">No return (other adjustment)</option><?php foreach ($returns as $x): ?><option value="<?= (int) $x['id'] ?>" <?= (int) ($return['id'] ?? 0) === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['return_no'] . ' · ' . str_replace('_', ' ', $x['status'])) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><button class="btn btn-sm btn-light w-100" type="submit">Show</button></div></div></form>
<?php endif; ?>
<form method="post" action="<?= e($n !== null ? route('sales.notes.update', ['id' => $n['id']]) : route('sales.notes.store')) ?>" data-loading><?= csrf_field() ?>
<input type="hidden" name="invoice_id" value="<?= (int) $invoice['id'] ?>"><input type="hidden" name="note_type" value="<?= e($type) ?>"><input type="hidden" name="return_id" value="<?= (int) ($return['id'] ?? 0) ?>"><input type="hidden" name="refund_id" value="<?= (int) $refundId ?>">
<?php if ($n === null): ?><input type="hidden" name="idempotency_key" value="<?= e(old('idempotency_key', bin2hex(random_bytes(16)))) ?>"><?php endif; ?>
<div class="card app-card mb-4"><div class="card-header">Invoice lines<?= $return ? ' — return ' . e($return['return_no']) : '' ?></div>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Product</th><th>HSN</th><th class="text-end">Rate</th><th class="text-end">Invoiced</th><?php if ($credit): ?><th class="text-end">Qty left</th><th style="width:8rem">Credit qty</th><?php endif; ?><th class="text-end">Taxable left</th><th style="width:9rem"><?= $credit ? 'or value (taxable)' : 'Additional value (taxable)' ?></th></tr></thead><tbody>
<?php foreach ($cr['lines'] as $iiId => $l): $it = $l['item']; $s = $saved[$iiId] ?? null; $rl = $retLine[$iiId] ?? null; $qtyCap = $return !== null ? ($rl['left'] ?? 0) : $l['qty_left']; ?>
<tr><td data-label="#"><?= (int) $it['line_no'] ?></td><td data-label="Product"><?= e($it['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?></span></td><td data-label="HSN" class="text-mono small"><?= e($it['hsn_code'] ?? '') ?></td>
    <td data-label="Rate" class="text-end"><?= e(Percent::format(Percent::fromDb($it['tax_rate']))) ?></td><td data-label="Invoiced" class="text-end"><?= e(Qty::format($l['qty'])) ?> · <?= RefundView::money($l['taxable']) ?></td>
    <?php if ($credit): ?><td data-label="Qty left" class="text-end"><?= e(Qty::format($qtyCap)) ?><?= $rl ? '<span class="d-block small text-secondary">accepted ' . e(Qty::format($rl['accepted'])) . '</span>' : '' ?></td>
    <td data-label="Credit qty"><input class="form-control form-control-sm text-end<?= invalid("items.{$iiId}.quantity") ?>" name="items[<?= (int) $iiId ?>][quantity]" inputmode="decimal" aria-label="Credit quantity, line <?= (int) $it['line_no'] ?>" value="<?= e((string) old("items.{$iiId}.quantity", $s && $s['line_kind'] === 'quantity' ? Qty::toInput(Qty::fromDb($s['quantity'])) : '')) ?>"<?= $qtyCap <= 0 && !($s && $s['line_kind'] === 'quantity') ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$iiId}.quantity"]) ?></td><?php endif; ?>
    <td data-label="Taxable left" class="text-end"><?= RefundView::money($l['value_left']) ?></td>
    <td data-label="Value"><input class="form-control form-control-sm text-end<?= invalid("items.{$iiId}.taxable") ?>" name="items[<?= (int) $iiId ?>][taxable]" inputmode="decimal" aria-label="Taxable value, line <?= (int) $it['line_no'] ?>" value="<?= e((string) old("items.{$iiId}.taxable", $s && $s['line_kind'] === 'value' ? Money::toDb(Money::fromDb($s['taxable_value'])) : '')) ?>"<?= $return !== null ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$iiId}.taxable"]) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?= $view->partial('partials/field-error', ['field' => 'items']) ?>
<div class="card-body border-top row g-3">
    <div class="col-md-3"><label class="form-label" for="n-ch"><?= $credit ? 'Shipping / other charges to credit' : 'Untaxed additional charge' ?> <?= $credit ? '<span class="text-secondary small">(up to ' . RefundView::money($cr['charges_left']) . ')</span>' : '' ?></label><input class="form-control<?= invalid('charge_amount') ?>" id="n-ch" name="charge_amount" inputmode="decimal" value="<?= e((string) old('charge_amount', isset($saved['charge']) ? Money::toDb(Money::fromDb($saved['charge']['line_total'])) : '')) ?>"><?= $view->partial('partials/field-error', ['field' => 'charge_amount']) ?></div>
    <div class="col-md-5"><label class="form-label" for="n-chd">Charge description</label><input class="form-control" id="n-chd" name="charge_description" maxlength="255" value="<?= e((string) old('charge_description', $saved['charge']['description'] ?? '')) ?>"></div>
    <?php if ($credit): ?><div class="col-md-4 small text-secondary align-self-end">Left on the invoice: <strong><?= RefundView::money($cr['balance']) ?></strong> (total <?= RefundView::money($cr['invoice_total']) ?> + debit notes <?= RefundView::money($cr['debited']) ?> − credit notes <?= RefundView::money($cr['credited']) ?>)</div><?php endif; ?>
</div></div>
<div class="card app-card mb-4"><div class="card-header">Note details</div><div class="card-body row g-3">
    <div class="col-md-3"><label class="form-label" for="n-date">Note date</label><input class="form-control<?= invalid('note_date') ?>" type="date" id="n-date" name="note_date" min="<?= e($invoice['invoice_date']) ?>" max="<?= e(BusinessDate::today()) ?>" value="<?= e($val('note_date', BusinessDate::today())) ?>" required><?= $view->partial('partials/field-error', ['field' => 'note_date']) ?></div>
    <div class="col-md-4"><label class="form-label" for="n-rt">Reason</label><select class="form-select<?= invalid('reason_type') ?>" id="n-rt" name="reason_type" required><?php foreach (AdjustmentNoteService::REASONS[$type] as $k => $l): ?><option value="<?= e($k) ?>" <?= $val('reason_type', $return ? 'sales_return' : '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'reason_type']) ?></div>
    <?php if (!$credit): ?><div class="col-md-5"><label class="form-label" for="n-ref">Adjustment reference</label><input class="form-control<?= invalid('adjustment_reference') ?>" id="n-ref" name="adjustment_reference" maxlength="60" required placeholder="e.g. price revision PR-2026-11" value="<?= e($val('adjustment_reference')) ?>"><?= $view->partial('partials/field-error', ['field' => 'adjustment_reference']) ?><div class="form-text">One debit note per reference and invoice — the same adjustment cannot be billed twice.</div></div><?php endif; ?>
    <div class="col-12"><label class="form-label" for="n-r">Description</label><input class="form-control<?= invalid('reason') ?>" id="n-r" name="reason" maxlength="500" required value="<?= e($val('reason')) ?>"><?= $view->partial('partials/field-error', ['field' => 'reason']) ?></div>
</div><div class="card-footer bg-white d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit" name="action" value="submit"><i data-lucide="send" class="icon-sm"></i>Submit for approval</button>
    <button class="btn btn-light" type="submit" name="action" value="draft"><i data-lucide="save" class="icon-sm"></i>Save as draft</button>
    <a class="btn btn-link" href="<?= e($n !== null ? route('sales.notes.show', ['id' => $n['id']]) : route('sales.notes.index')) ?>">Cancel</a>
</div></div>
</form>
