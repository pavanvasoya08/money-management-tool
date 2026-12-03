<?php
/**
 * Invoice numbering: one or more series per GSTIN, each counting per financial year (or never restarting).
 * @var list<array<string, mixed>> $series @var array<string, mixed>|null $edit @var list<array<string, mixed>> $history
 * @var list<array<string, mixed>> $counters @var list<array<string, mixed>> $gsts @var \App\Services\Sales\InvoiceSeriesService $ss
 */
use App\Services\Sales\InvoiceSeriesService;
use App\Support\BusinessDate;
use App\Support\SalesView;

$e = $edit ?? ['id' => 0, 'gst_registration_id' => '', 'name' => '', 'document_type' => 'tax_invoice', 'prefix' => '{FY2}/', 'suffix' => '', 'number_padding' => 4, 'reset_policy' => 'financial_year', 'start_number' => 1, 'is_default' => 0, 'status' => 'active', 'pending_change' => null];
$used = $edit !== null && (int) ($edit['numbered'] ?? 0) > 0;
$v = static fn (string $k): string => (string) old($k, $e[$k] ?? '');
?>
<div class="page-head">
    <div><h1>Invoice series</h1><p>Each GSTIN has its own numbering — there is no single global sequence. Numbers are given only when an invoice is posted, in order, and a posted number is never reused.</p></div>
    <div class="page-actions"><?php if ($edit !== null): ?><a class="btn btn-light" href="<?= e(route('sales.invoices.series')) ?>"><i data-lucide="plus" class="icon-sm"></i>New series</a><?php endif; ?></div>
</div>
<div class="row g-4">
    <div class="col-xl-7"><div class="card app-card list-card"><div class="card-header">Series</div>
        <?php if ($series === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'list-ordered', 'text' => 'No series yet. Create one per GSTIN to start posting invoices.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Series</th><th>GSTIN</th><th>Next number</th><th class="text-end">Posted</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($series as $s): ?><tr class="<?= $edit !== null && (int) $edit['id'] === (int) $s['id'] ? 'table-active' : '' ?>">
                <td data-label="Series"><a class="fw-semibold" href="<?= e(route('sales.invoices.series', ['edit' => $s['id']])) ?>"><?= e($s['name']) ?></a><?= (int) $s['is_default'] ? ' ' . SalesView::pill('active', 'Default') : '' ?><span class="d-block small text-secondary"><?= e(InvoiceSeriesService::DOCUMENT_TYPES[$s['document_type']]) ?> · <?= $s['reset_policy'] === 'never' ? 'never restarts' : 'restarts each FY' ?></span></td>
                <td data-label="GSTIN" class="text-mono small"><?= e($s['gstin']) ?><span class="d-block text-secondary"><?= e($s['trade_name'] ?: $s['legal_name']) ?></span></td>
                <td data-label="Next" class="text-mono"><?= e($ss->preview($s, BusinessDate::today())) ?></td>
                <td data-label="Posted" class="text-end"><?= (int) $s['numbered'] ?></td>
                <td data-label="Status"><?= SalesView::pill((string) $s['status']) ?><?= $s['pending_change'] !== null ? ' ' . SalesView::pill('pending_approval', 'Change pending') : '' ?></td>
            </tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
        <div class="card-body small text-secondary border-top"><i data-lucide="info" class="icon-sm"></i> Prefix and suffix may use <code>{FY}</code> (2026-27) and <code>{FY2}</code> (2627). GST invoice numbers may have at most 16 characters: letters, digits, “/” and “-”.</div>
    </div></div>
    <div class="col-xl-5">
        <div class="card app-card mb-4"><div class="card-header"><?= $edit === null ? 'New series' : 'Edit ' . e($edit['name']) ?></div><div class="card-body">
            <?php if ($edit !== null && $edit['pending_change'] !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> A numbering change is waiting for approval<?= $edit['approval_request_id'] ? ' — <a href="' . e(route('approvals.show', ['id' => $edit['approval_request_id']])) . '">open the request</a>' : '' ?>. The series keeps its current numbering until then.</div><?php endif; ?>
            <form method="post" action="<?= e(route('sales.invoices.series.save')) ?>" class="row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $e['id'] ?>"><?php if ($edit !== null): ?><input type="hidden" name="document_type" value="<?= e($e['document_type']) ?>"><?php endif; ?>
                <div class="col-12"><label class="form-label" for="s-gst">GSTIN</label><select class="form-select<?= invalid('gst_registration_id') ?>" id="s-gst" name="gst_registration_id" <?= $edit !== null ? 'disabled' : 'required' ?>><option value="">Choose…</option><?php foreach ($gsts as $g): ?><option value="<?= (int) $g['id'] ?>" <?= $v('gst_registration_id') === (string) $g['id'] ? 'selected' : '' ?>><?= e($g['gstin'] . ' · ' . ($g['trade_name'] ?: $g['legal_name'])) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'gst_registration_id']) ?></div>
                <div class="col-md-7"><label class="form-label" for="s-name">Name</label><input class="form-control<?= invalid('name') ?>" id="s-name" name="name" value="<?= e($v('name')) ?>" maxlength="100" required><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
                <div class="col-md-5"><label class="form-label" for="s-type">Document</label><select class="form-select" id="s-type" name="document_type" <?= $edit !== null ? 'disabled' : '' ?>><?php foreach (InvoiceSeriesService::DOCUMENT_TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('document_type') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="form-label" for="s-prefix">Prefix</label><input class="form-control text-mono<?= invalid('prefix') ?>" id="s-prefix" name="prefix" value="<?= e($v('prefix')) ?>" maxlength="20"><?= $view->partial('partials/field-error', ['field' => 'prefix']) ?></div>
                <div class="col-md-4"><label class="form-label" for="s-suffix">Suffix</label><input class="form-control text-mono<?= invalid('suffix') ?>" id="s-suffix" name="suffix" value="<?= e($v('suffix')) ?>" maxlength="20"><?= $view->partial('partials/field-error', ['field' => 'suffix']) ?></div>
                <div class="col-md-4"><label class="form-label" for="s-pad">Digits</label><input class="form-control<?= invalid('number_padding') ?>" type="number" min="1" max="10" id="s-pad" name="number_padding" value="<?= e($v('number_padding')) ?>"><?= $view->partial('partials/field-error', ['field' => 'number_padding']) ?></div>
                <div class="col-md-8"><label class="form-label" for="s-reset">Restart</label><select class="form-select" id="s-reset" name="reset_policy"><?php foreach (InvoiceSeriesService::RESET as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('reset_policy') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="col-md-4"><label class="form-label" for="s-start">Start at</label><input class="form-control<?= invalid('start_number') ?>" type="number" min="1" id="s-start" name="start_number" value="<?= e($v('start_number')) ?>"><?= $view->partial('partials/field-error', ['field' => 'start_number']) ?></div>
                <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="s-def" name="is_default" value="1" <?= (int) $e['is_default'] ? 'checked' : '' ?>><label class="form-check-label" for="s-def">Default for this GSTIN</label></div></div>
                <?php if ($edit !== null): ?><div class="col-md-6"><select class="form-select form-select-sm" name="status" aria-label="Status"><option value="active" <?= $e['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $e['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><?php endif; ?>
                <?php if ($used): ?><div class="col-12"><label class="form-label" for="s-why">Reason for a numbering change</label><input class="form-control<?= invalid('change_reason') ?>" id="s-why" name="change_reason" maxlength="255" placeholder="Needed only if prefix, suffix, digits, restart or start change"><?= $view->partial('partials/field-error', ['field' => 'change_reason']) ?>
                    <div class="form-text">This series already has posted invoices, so a numbering change needs approval and applies only to new numbers.</div></div><?php endif; ?>
                <div class="col-12"><button class="btn btn-primary" type="submit" <?= $edit !== null && $edit['pending_change'] !== null ? 'disabled' : '' ?>><i data-lucide="save" class="icon-sm"></i>Save series</button></div>
            </form>
        </div></div>
        <?php if ($edit !== null): ?>
        <div class="card app-card mb-4"><div class="card-header">Counters</div><div class="card-body small">
            <?php if ($counters === []): ?><p class="mb-0 text-secondary">Nothing posted yet.</p><?php else: ?><ul class="mb-0 ps-3"><?php foreach ($counters as $c): ?><li><?= e($c['period'] === 'ALL' ? 'All years' : 'FY ' . $c['period']) ?>: last number <b><?= (int) $c['last_number'] ?></b></li><?php endforeach; ?></ul><?php endif; ?></div></div>
        <div class="card app-card"><div class="card-header">Series history</div><div class="card-body">
            <?php if ($history === []): ?><p class="small text-secondary mb-0">No history.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($history as $h): $new = (array) json_decode((string) $h['new_values'], true); ?><li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span>
                <div class="min-w-0 flex-grow-1"><div class="small"><?= e(ucfirst(str_replace('_', ' ', $h['event']))) ?><?= $new !== [] ? ': ' . e(implode(', ', array_map(static fn ($k, $x) => $k . ' = ' . (is_scalar($x) ? (string) $x : ''), array_keys($new), $new))) : '' ?><?= $h['note'] ? ' — ' . e($h['note']) : '' ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div>
        <?php endif; ?>
    </div>
</div>
