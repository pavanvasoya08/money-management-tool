<?php
/** Sales overview by period. @var array<string, mixed> $res @var \App\Core\Paginator $rows @var string $key @var string $gran @var array<string, mixed> $trend @var array<string, mixed> $f */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;

$sv = can('sales_analytics.view_sales_values');
$tot = $res['totals'] ?? [];
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
?>
<div class="page-head"><div><h1>Sales Overview</h1><p><?= e(AnalyticsFilter::GRANULARITY[$gran]) ?> sales: orders, booked value, invoiced value and dispatches per period.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Orders', number_format((int) ($tot['orders'] ?? 0)), 'receipt', 'tone-slate', number_format((int) ($tot['committed'] ?? 0)) . ' committed') ?>
    <?= $t('Cancelled / rejected', number_format((int) ($tot['cancelled'] ?? 0)), 'circle-x', 'tone-red') ?>
    <?= $t('Quantity', (string) ($tot['qty'] ?? '0'), 'boxes', 'tone-blue') ?>
    <?php if ($sv): ?><?= $t('Order value', Money::format((int) ($tot['total'] ?? 0)), 'shopping-bag', 'tone-blue', 'Booked, not received') ?>
    <?= $t('Invoiced value', Money::format((int) ($tot['invoiced'] ?? 0)), 'file-check', 'tone-green', (int) ($tot['invoices'] ?? 0) . ' posted invoice(s)') ?>
    <?= $t('Avg order value', Money::format((int) ($tot['aov'] ?? 0)), 'calculator', 'tone-slate') ?><?php endif; ?>
    <?= $t('Dispatches', number_format((int) ($tot['dispatches'] ?? 0)), 'truck', 'tone-violet') ?>
</div></div></div>
<div class="card app-card mb-4"><div class="card-header">Per period</div><div class="card-body">
    <?= $view->partial('sales/analytics/_chart', ['id' => 'overview-chart', 'label' => 'Sales per period', 'chart' => $sv
        ? ['type' => 'bar', 'money' => true, 'labels' => $trend['labels'], 'series' => [['label' => 'Order value', 'values' => $trend['total']], ['label' => 'Invoiced value', 'values' => $trend['invoiced']]]]
        : ['type' => 'bar', 'money' => false, 'labels' => $trend['labels'], 'series' => [['label' => 'Committed orders', 'values' => $trend['committed']], ['label' => 'Dispatches', 'values' => $trend['dispatches']]]]]) ?>
</div></div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
<?= $view->partial('sales/analytics/_definitions') ?>
