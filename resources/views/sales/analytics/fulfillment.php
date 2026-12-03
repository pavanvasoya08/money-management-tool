<?php
/** Fulfillment analytics. @var array<string, mixed> $k @var array<string, mixed> $w @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $trend @var array<string, mixed> $f */
use App\Services\Sales\FulfillmentService;

$key = 'fulfillment';
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
$stages = [];
foreach (FulfillmentService::STAGES as $s => $label) {
    if (($k['stages'][$s] ?? 0) > 0) {
        $stages[$label] = $k['stages'][$s];
    }
}
?>
<div class="page-head"><div><h1>Fulfillment Analytics</h1><p>How far the period's committed orders are picked, packed, dispatched and delivered, and how long it takes.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Fully dispatched', number_format($k['fully']), 'package-check', 'tone-green') ?>
    <?= $t('Partially dispatched', number_format($k['partially']), 'package-open', 'tone-amber') ?>
    <?= $t('Pending dispatch', number_format($k['pending']), 'clock', 'tone-amber') ?>
    <?= $t('Delivered orders', number_format($k['delivered_orders']), 'house', 'tone-green') ?>
    <?= $t('Avg fulfillment time', $k['avg_fulfil_days'] === null ? '—' : $k['avg_fulfil_days'] . ' days', 'timer', 'tone-slate', 'Confirmation → last dispatch (' . $k['fulfil_sample'] . ')') ?>
    <?= $t('Picking lists', number_format($w['picking_lists']), 'clipboard-list', 'tone-blue', $w['verified'] . ' verified') ?>
    <?= $t('Short picks', number_format($w['short_picks']), 'triangle-alert', 'tone-red') ?>
    <?= $t('Packages', number_format($w['packages']), 'package', 'tone-violet', $w['packed'] . ' packed') ?>
</div></div></div>
<div class="row g-4 mb-4">
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Orders by fulfillment stage</div><div class="card-body">
        <?= $view->partial('sales/analytics/_chart', ['id' => 'ful-stages', 'label' => 'Orders by stage', 'chart' => ['type' => 'hbar', 'money' => false, 'labels' => array_keys($stages), 'series' => [['label' => 'Orders', 'values' => array_values($stages)]]]]) ?></div></div></div>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Fulfillment trend</div><div class="card-body">
        <?= $view->partial('sales/analytics/_chart', ['id' => 'ful-trend', 'label' => 'Orders and dispatches', 'chart' => ['type' => 'bar', 'money' => false, 'labels' => $trend['labels'], 'series' => [['label' => 'Committed orders', 'values' => $trend['committed']], ['label' => 'Dispatches', 'values' => $trend['dispatches']]]]]) ?></div></div></div>
</div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
