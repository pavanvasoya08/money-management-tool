<?php
/** Tax summary and HSN summary. @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $hsn @var array<string, string> $groups @var array<string, mixed> $f */
use App\Core\Paginator;
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;

$q = AnalyticsFilter::query($f);
unset($q['group']);
$key = 'tax';
$tot = $res['totals'] ?? [];
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
$m = static fn (string $k): string => isset($tot[$k]) && is_int($tot[$k]) ? Money::format($tot[$k]) : (string) ($tot[$k] ?? '—');
?>
<div class="page-head"><div><h1>Tax Summary</h1><p>Taxable value, CGST, SGST, IGST and cess from the tax rows stored on posted invoices (or committed orders) — never recalculated with today's product settings.</p></div></div>
<div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> A summary for review only. It is not a GST return, does not reconcile with the GST portal and does not file anything — GST compliance is Phase 13.</div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="d-flex flex-wrap gap-2 mb-3 d-print-none"><span class="small text-secondary align-self-center">Basis:</span>
    <?php foreach ($groups as $g => $label): ?><a class="btn btn-sm <?= $f['group'] === $g ? 'btn-primary' : 'btn-light' ?>" href="<?= e(route('sales.analytics.tax', ['group' => $g] + $q)) ?>"><?= e($label) ?></a><?php endforeach; ?></div>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Taxable value', $m('taxable'), 'scale') ?><?= $t('CGST', $m('cgst'), 'landmark', 'tone-violet') ?><?= $t('SGST / UTGST', $m('sgst'), 'landmark', 'tone-violet') ?>
    <?= $t('IGST', $m('igst'), 'globe', 'tone-amber') ?><?= $t('Cess', $m('cess'), 'plus', 'tone-slate') ?><?= $t('Total tax', $m('tax'), 'receipt-indian-rupee', 'tone-blue', 'Collected for the government — not income') ?>
</div></div></div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
<?= $view->partial('sales/analytics/_report', ['res' => $hsn, 'rows' => new Paginator($hsn['rows'], count($hsn['rows']), 1, max(1, count($hsn['rows']))), 'key' => 'hsn', 'f' => $f]) ?>
