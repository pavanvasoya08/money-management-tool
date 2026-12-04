<?php
/**
 * Inspect one receipt: classify every received unit by outcome. Completing posts the customer-return stock document.
 * @var array<string, mixed> $r @var array<string, mixed> $rc @var list<array<string, mixed>> $items @var array<string, mixed>|null $draft
 * @var array<int, array<string, array<string, mixed>>> $saved @var list<array<string, mixed>> $locations
 */
use App\Services\Sales\Returns\SalesReturnService;
use App\Support\BusinessDate;
use App\Support\Qty;

$hint = ['sellable' => 'Quarantine until restocked', 'damaged' => 'Damaged stock', 'defective' => 'Damaged stock, defective location', 'missing_parts' => 'Damaged stock', 'needs_repair' => 'Quarantine',
    'further_inspection' => 'Quarantine', 'non_resellable' => 'Damaged stock', 'rejected' => 'Not taken into stock'];
$loc = static fn (string $name, string $label, ?int $cur) => '<div class="col-md-4"><label class="form-label small" for="in-' . $name . '">' . e($label) . '</label><select class="form-select form-select-sm" id="in-' . $name . '" name="' . $name . '"><option value="">No specific location</option>'
    . implode('', array_map(static fn ($l) => '<option value="' . (int) $l['id'] . '"' . ((int) $l['id'] === $cur ? ' selected' : '') . '>' . e($l['code'] . ' · ' . $l['name']) . '</option>', $locations)) . '</select></div>';
?>
<div class="page-head"><div><h1>Inspect <?= e($rc['receipt_no']) ?></h1><p><?= e($r['return_no']) ?> · received <?= e(format_date($rc['received_date'])) ?> at <?= e($rc['warehouse_code']) ?>. Classify every received unit. Completing the inspection posts a customer-return stock document: nothing becomes available stock until it is restocked.</p></div></div>
<form method="post" action="<?= e(route('sales.returns.inspect.save', ['id' => $r['id'], 'receipt' => $rc['id']])) ?>" enctype="multipart/form-data" data-loading><?= csrf_field() ?>
<div class="card app-card mb-4"><div class="card-body row g-3">
    <div class="col-md-4"><label class="form-label small" for="in-date">Inspection date</label><input class="form-control form-control-sm<?= invalid('inspection_date') ?>" type="date" id="in-date" name="inspection_date" value="<?= e((string) old('inspection_date', ($draft['inspection_date'] ?? null) ?: BusinessDate::today())) ?>" max="<?= e(BusinessDate::today()) ?>"><?= $view->partial('partials/field-error', ['field' => 'inspection_date']) ?></div>
    <?= $loc('quarantine_location_id', 'Location for sellable / repair / further inspection', isset($draft['quarantine_location_id']) ? (int) $draft['quarantine_location_id'] : null) ?>
    <?= $loc('damaged_location_id', 'Location for damaged / missing parts / non-resellable', isset($draft['damaged_location_id']) ? (int) $draft['damaged_location_id'] : null) ?>
    <?= $loc('defective_location_id', 'Separate location for defective goods', isset($draft['defective_location_id']) ? (int) $draft['defective_location_id'] : null) ?>
</div></div>
<?php foreach ($items as $it): $rid = (int) $it['id']; ?>
<div class="card app-card mb-3"><div class="card-header d-flex flex-wrap justify-content-between gap-2"><span><?= e($it['product_name']) ?> <span class="text-mono small text-secondary"><?= e($it['sku'] ?? '') ?></span></span><span class="small">Received <strong><?= e(Qty::format(Qty::fromDb($it['quantity']))) ?></strong><?= $it['batch_no'] ? ' · batch ' . e($it['batch_no']) : '' ?></span></div>
<div class="card-body"><?= $view->partial('partials/field-error', ['field' => "items.{$rid}"]) ?>
    <?php if ($it['serial_tracked']): ?><p class="small text-secondary">Serial numbers received: <span class="text-mono"><?= e(str_replace("\n", ', ', (string) $it['serial_numbers'])) ?></span> — list each serial under its outcome.</p><?php endif; ?>
    <div class="row g-2 inspection-grid">
    <?php foreach (SalesReturnService::OUTCOMES as $o => [$label]): $s = $saved[(int) $it['id']][$o] ?? null; ?>
        <div class="col-6 col-md-3"><div class="inspection-cell<?= $o === 'rejected' ? ' is-reject' : '' ?>"><label class="form-label small mb-1" for="in-<?= $rid ?>-<?= e($o) ?>"><?= e($label) ?></label>
            <input class="form-control form-control-sm text-end<?= invalid("items.{$rid}.{$o}.quantity") ?>" id="in-<?= $rid ?>-<?= e($o) ?>" name="items[<?= $rid ?>][<?= e($o) ?>][quantity]" inputmode="decimal" placeholder="0" value="<?= e((string) old("items.{$rid}.{$o}.quantity", $s ? Qty::toInput(Qty::fromDb($s['quantity'])) : '')) ?>">
            <?php if ($it['serial_tracked']): ?><textarea class="form-control form-control-sm mt-1" name="items[<?= $rid ?>][<?= e($o) ?>][serial_numbers]" rows="1" placeholder="Serials" aria-label="<?= e($label) ?> serials"><?= e((string) old("items.{$rid}.{$o}.serial_numbers", (string) ($s['serial_numbers'] ?? ''))) ?></textarea><?php endif; ?>
            <?php if (in_array($o, ['rejected', 'damaged', 'defective', 'missing_parts', 'needs_repair'], true)): ?><input class="form-control form-control-sm mt-1<?= invalid("items.{$rid}.{$o}.notes") ?>" name="items[<?= $rid ?>][<?= e($o) ?>][notes]" maxlength="500" placeholder="<?= $o === 'rejected' ? 'Why rejected (required)' : 'Notes' ?>" aria-label="<?= e($label) ?> notes" value="<?= e((string) old("items.{$rid}.{$o}.notes", (string) ($s['notes'] ?? ''))) ?>"><?= $view->partial('partials/field-error', ['field' => "items.{$rid}.{$o}.notes"]) ?><?php endif; ?>
            <span class="d-block form-text"><?= e($hint[$o]) ?></span></div></div>
    <?php endforeach; ?></div>
</div></div>
<?php endforeach; ?>
<div class="card app-card mb-4"><div class="card-body row g-3">
    <div class="col-md-7"><label class="form-label" for="in-notes">Inspection notes</label><textarea class="form-control" id="in-notes" name="notes" rows="2" maxlength="5000"><?= e((string) old('notes', (string) ($draft['notes'] ?? ''))) ?></textarea></div>
    <?php if (can('sales_returns.manage_documents')): ?><div class="col-md-5"><label class="form-label" for="in-file">Inspection photos <span class="text-secondary small">(optional)</span></label><input class="form-control" type="file" id="in-file" name="file"></div><?php endif; ?>
</div><div class="card-footer bg-white d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit" name="action" value="complete"><i data-lucide="clipboard-check" class="icon-sm"></i>Complete inspection</button>
    <button class="btn btn-light" type="submit" name="action" value="save"><i data-lucide="save" class="icon-sm"></i>Save draft</button>
    <a class="btn btn-link" href="<?= e(route('sales.returns.show', ['id' => $r['id']])) ?>">Back</a>
</div></div>
</form>
