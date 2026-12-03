<?php
/** Invoice analytics. @var array<string, mixed> $i @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $trend @var array<string, mixed> $f */
use App\Services\Sales\InvoiceService;
use App\Support\Money;
use App\Support\Qty;

$sv = can('sales_analytics.view_sales_values');
$tv = can('sales_analytics.view_tax_values');
$key = 'invoices';
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
?>
<div class="page-head"><div><h1>Invoice Analytics</h1><p>Posted invoices by invoice date with their stored values, and how far the period's committed orders are invoiced. Not a GST return.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Posted invoices', number_format($i['count']), 'file-check', 'tone-green') ?>
    <?php if ($sv): ?><?= $t('Net invoiced value', Money::format($i['value']), 'indian-rupee', 'tone-green') ?>
    <?= $t('Taxable value invoiced', Money::format($i['taxable']), 'scale', 'tone-blue') ?>
    <?= $t('Average invoice value', Money::format($i['avg']), 'calculator', 'tone-slate') ?><?php endif; ?>
    <?php if ($tv): ?><?= $t('Tax on invoices', Money::format($i['tax']), 'receipt-indian-rupee', 'tone-violet') ?><?php endif; ?>
    <?= $t('Invoiced quantity', Qty::format($i['qty']), 'boxes', 'tone-blue') ?>
    <?= $t('Orders fully invoiced', number_format($i['orders_invoiced']), 'circle-check', 'tone-green', 'Committed orders of the period') ?>
    <?= $t('Partly invoiced', number_format($i['orders_partly']), 'circle-dot', 'tone-amber') ?>
    <?= $t('Not invoiced', number_format($i['orders_uninvoiced']), 'circle-dashed', 'tone-red', Qty::format(max(0, $i['ordered_qty'] - $i['invoiced_qty_of_orders'])) . ' quantity left') ?>
</div></div></div>
<div class="row g-4 mb-4">
    <div class="col-xl-8"><div class="card app-card h-100"><div class="card-header">Invoiced value per period</div><div class="card-body">
        <?= $view->partial('sales/analytics/_chart', ['id' => 'inv-trend', 'label' => 'Invoiced value', 'chart' => $sv ? ['type' => 'bar', 'money' => true, 'labels' => $trend['labels'], 'series' => [['label' => 'Invoiced value', 'values' => $trend['invoiced']], ['label' => 'Order value', 'values' => $trend['total']]]]
            : ['type' => 'bar', 'money' => false, 'labels' => $trend['labels'], 'series' => [['label' => 'Committed orders', 'values' => $trend['committed']]]]]) ?></div></div></div>
    <div class="col-xl-4"><div class="card app-card h-100"><div class="card-header">Invoices by status (invoice date)</div>
        <?php if ($i['by_status'] === []): ?><div class="card-body small text-secondary">No invoices in this period.</div><?php else: ?>
        <ul class="list-group list-group-flush small"><?php foreach (InvoiceService::STATUSES as $k => $l): if (!isset($i['by_status'][$k])) { continue; } ?><li class="list-group-item d-flex justify-content-between"><span><?= e($l) ?></span><span><b><?= (int) $i['by_status'][$k]['n'] ?></b><?= $sv ? ' · ' . e(Money::format($i['by_status'][$k]['value'])) : '' ?></span></li><?php endforeach; ?></ul><?php endif; ?></div></div>
</div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
