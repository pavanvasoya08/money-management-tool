<?php
/** Credit / debit note numbering per GST registration. @var list<array<string, mixed>> $series @var array<string, mixed>|null $edit @var list<array<string, mixed>> $gsts */
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\Notes\NoteSeriesService;
use App\Support\RefundView;

$s = $edit;
$used = (int) ($s['used'] ?? 0) > 0;
?>
<div class="page-head"><div><h1>Credit &amp; debit note numbering</h1><p>Each GST registration numbers its credit notes and debit notes in their own series (at most 16 characters, {FY} / {FY2} for the financial year). Numbers are drawn when a note is posted, inside the posting transaction, so they never repeat; cancelled numbers stay used.</p></div></div>
<div class="row g-4">
    <div class="col-lg-8"><div class="card app-card list-card"><?php if ($series === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'list-ordered', 'text' => 'No note series yet. Add one per GST registration and note type.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>GSTIN</th><th>Type</th><th>Name</th><th>Next number looks like</th><th>Restart</th><th>Notes</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($series as $x): ?><tr><td data-label="GSTIN" class="text-mono small"><?= e($x['gstin']) ?></td><td data-label="Type"><?= RefundView::pill($x['note_type'], NoteSeriesService::TYPES[$x['note_type']]) ?></td>
        <td data-label="Name"><?= e($x['name']) ?><?= (int) $x['is_default'] ? ' <span class="badge rounded-pill badge-soft-info">Default</span>' : '' ?></td>
        <td data-label="Next" class="text-mono"><?= e(InvoiceSeriesService::format($x, InvoiceSeriesService::financialYear(\App\Support\BusinessDate::today()), max((int) $x['start_number'], (int) ($x['last_number'] ?? 0) + 1))) ?></td>
        <td data-label="Restart" class="small"><?= $x['reset_policy'] === 'never' ? 'Never' : 'Every financial year' ?></td><td data-label="Notes"><?= (int) $x['used'] ?: '—' ?></td>
        <td data-label="Status"><?= RefundView::pill($x['status'] === 'active' ? 'confirmed' : 'cancelled', ucfirst($x['status'])) ?></td><td class="text-end"><a class="btn btn-sm btn-light" href="<?= e(route('sales.notes.series', ['edit' => $x['id']])) ?>">Edit</a></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
    <div class="col-lg-4"><form method="post" action="<?= e(route('sales.notes.series.save')) ?>" class="card app-card"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($s['id'] ?? 0) ?>">
        <div class="card-header"><?= $s ? 'Edit ' . e($s['name']) : 'Add a series' ?></div><div class="card-body vstack gap-3">
        <?php if ($s === null): ?>
        <div><label class="form-label" for="s-g">GST registration</label><select class="form-select<?= invalid('gst_registration_id') ?>" id="s-g" name="gst_registration_id" required><?php foreach ($gsts as $g): ?><option value="<?= (int) $g['id'] ?>" <?= (string) old('gst_registration_id') === (string) $g['id'] ? 'selected' : '' ?>><?= e($g['gstin'] . ' · ' . ($g['trade_name'] ?: $g['legal_name'])) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'gst_registration_id']) ?></div>
        <div><label class="form-label" for="s-t">Note type</label><select class="form-select" id="s-t" name="note_type"><?php foreach (NoteSeriesService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= old('note_type') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <?php else: ?><p class="small mb-0"><?= e($s['gstin']) ?> · <?= e(NoteSeriesService::TYPES[$s['note_type']]) ?><?= $used ? ' · ' . (int) $s['used'] . ' notes numbered — numbering is locked' : '' ?></p><?php endif; ?>
        <div><label class="form-label" for="s-n">Name</label><input class="form-control<?= invalid('name') ?>" id="s-n" name="name" maxlength="100" required value="<?= e((string) old('name', $s['name'] ?? '')) ?>"><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
        <div class="row g-2"><div class="col-7"><label class="form-label" for="s-p">Prefix</label><input class="form-control text-mono<?= invalid('prefix') ?>" id="s-p" name="prefix" maxlength="20" placeholder="CN/{FY2}/" value="<?= e((string) old('prefix', $s['prefix'] ?? '')) ?>" <?= $used ? 'readonly' : '' ?>><?= $view->partial('partials/field-error', ['field' => 'prefix']) ?></div>
            <div class="col-5"><label class="form-label" for="s-x">Suffix</label><input class="form-control text-mono" id="s-x" name="suffix" maxlength="10" value="<?= e((string) old('suffix', $s['suffix'] ?? '')) ?>" <?= $used ? 'readonly' : '' ?>></div></div>
        <div class="row g-2"><div class="col-4"><label class="form-label" for="s-d">Digits</label><input class="form-control" type="number" min="1" max="8" id="s-d" name="number_padding" value="<?= e((string) old('number_padding', (string) ($s['number_padding'] ?? 4))) ?>" <?= $used ? 'readonly' : '' ?>></div>
            <div class="col-4"><label class="form-label" for="s-st">Start at</label><input class="form-control" type="number" min="1" id="s-st" name="start_number" value="<?= e((string) old('start_number', (string) ($s['start_number'] ?? 1))) ?>" <?= $used ? 'readonly' : '' ?>></div>
            <div class="col-4"><label class="form-label" for="s-r">Restart</label><select class="form-select" id="s-r" name="reset_policy" <?= $used ? 'disabled' : '' ?>><option value="financial_year">Each FY</option><option value="never" <?= ($s['reset_policy'] ?? '') === 'never' ? 'selected' : '' ?>>Never</option></select><?php if ($used): ?><input type="hidden" name="reset_policy" value="<?= e($s['reset_policy']) ?>"><?php endif; ?></div></div>
        <div class="form-check"><input class="form-check-input" type="checkbox" id="s-def" name="is_default" value="1" <?= (int) ($s['is_default'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="s-def">Default series for this GSTIN and type</label></div>
        <?php if ($s !== null): ?><div><label class="form-label" for="s-status">Status</label><select class="form-select" id="s-status" name="status"><option value="active">Active</option><option value="inactive" <?= $s['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><?php endif; ?>
        </div><div class="card-footer bg-white"><button class="btn btn-primary" type="submit">Save series</button><?php if ($s): ?> <a class="btn btn-link" href="<?= e(route('sales.notes.series')) ?>">New series</a><?php endif; ?></div></form></div>
</div>
