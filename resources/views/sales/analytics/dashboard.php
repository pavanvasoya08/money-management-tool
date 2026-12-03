<?php
/**
 * Sales analytics dashboard. @var array<string, mixed> $d @var array<string, mixed> $trend @var string $gran @var array<string, list<array<string, mixed>>> $top @var array<string, mixed> $f
 */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;
use App\Support\Qty;

$sv = can('sales_analytics.view_sales_values');
$tv = can('sales_analytics.view_tax_values');
$q = AnalyticsFilter::query($f);
$report = static fn (string $k, array $extra = []): string => route('sales.analytics.report', ['report' => $k] + $extra + $q);
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null, ?string $url = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint', 'url'));
$o = $d['orders'];
$s = $d['sales'];
$i = $d['invoices'];
$p = $d['payments'];
$fu = $d['fulfillment'];
$pay = static fn (string $k): array => $p['by_status'][$k] ?? ['n' => 0, 'value' => 0];
?>
<div class="page-head">
    <div><h1>Sales Analytics</h1><p>Orders, sales values, invoices, payments as recorded and fulfillment — calculated from the stored order, invoice and dispatch records.</p></div>
    <div class="page-actions">
        <?php if (can('sales_analytics.view_reports')): ?><a class="btn btn-light" href="<?= e(route('sales.analytics.trends', $q)) ?>"><i data-lucide="trending-up" class="icon-sm"></i>Trends</a>
        <a class="btn btn-light" href="<?= e(route('sales.analytics.reports')) ?>"><i data-lucide="library" class="icon-sm"></i>All reports</a><?php endif; ?>
    </div>
</div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<?= $view->partial('sales/analytics/_definitions') ?>

<div class="card app-card mb-4"><div class="card-header">Orders</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Total orders', number_format($o['total']), 'receipt', 'tone-slate', 'All statuses', $report('orders')) ?>
    <?= $t('New', number_format($o['new']), 'file-pen', 'tone-slate', 'Draft or pending confirmation', $report('orders', ['status' => 'draft'])) ?>
    <?= $t('Confirmed', number_format($o['confirmed']), 'circle-check', 'tone-blue', null, $report('orders', ['status' => 'confirmed'])) ?>
    <?= $t('Processing', number_format($o['processing']), 'loader', 'tone-violet', 'Processing or ready for fulfillment', $report('orders', ['status' => 'processing'])) ?>
    <?= $t('Fulfilled', number_format($o['fulfilled']), 'package-check', 'tone-green', 'Everything dispatched', $report('orders', ['status' => 'fulfilled'])) ?>
    <?= $t('Partially fulfilled', number_format($o['partially']), 'package-open', 'tone-amber', null, $report('orders', ['status' => 'partially_fulfilled'])) ?>
    <?= $t('Cancelled', number_format($o['cancelled'] + $o['rejected']), 'circle-x', 'tone-red', $o['rejected'] > 0 ? 'incl. ' . $o['rejected'] . ' rejected' : null, $report('cancellations')) ?>
    <?= $t('Pending fulfillment', number_format($o['pending']), 'hourglass', 'tone-amber', 'Committed, nothing dispatched yet') ?>
</div></div></div>

<?php if ($sv): ?>
<div class="card app-card mb-4"><div class="card-header">Sales (committed orders)</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Gross order value', Money::format($s['gross']), 'indian-rupee', 'tone-blue', 'Before discounts') ?>
    <?= $t('Discounts', Money::format($s['discount']), 'percent', 'tone-amber', null, route('sales.analytics.discounts', $q)) ?>
    <?= $t('Taxable sales value', Money::format($s['taxable']), 'scale', 'tone-blue') ?>
    <?php if ($tv): ?><?= $t('Tax amount', Money::format($s['tax']), 'receipt-indian-rupee', 'tone-violet', 'Tax is not income', route('sales.analytics.tax', $q)) ?><?php endif; ?>
    <?= $t('Shipping & other charges', Money::format($s['shipping']), 'truck', 'tone-slate') ?>
    <?= $t('Order value', Money::format($s['total']), 'shopping-bag', 'tone-blue', 'Booked, not received') ?>
    <?= $t('Net invoiced value', Money::format($i['value']), 'file-check', 'tone-green', $i['count'] . ' posted invoice(s)', route('sales.analytics.invoices', $q)) ?>
    <?= $t('Invoiced quantity', Qty::format($i['qty']), 'boxes', 'tone-green') ?>
    <?= $t('Average order value', Money::format($s['aov']), 'calculator', 'tone-slate', number_format($o['committed']) . ' committed orders') ?>
</div></div></div>

<div class="card app-card mb-4"><div class="card-header">Payments as recorded on orders</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Marked paid', Money::format($pay('paid')['value']), 'badge-check', 'tone-green', $pay('paid')['n'] . ' order(s)') ?>
    <?= $t('Unpaid', Money::format($pay('unpaid')['value']), 'circle-dashed', 'tone-red', $pay('unpaid')['n'] . ' order(s)') ?>
    <?= $t('Partially paid', Money::format($pay('partially_paid')['value']), 'circle-dot', 'tone-amber', $pay('partially_paid')['n'] . ' order(s) — paid part not recorded') ?>
    <?= $t('Payment pending', Money::format($pay('payment_pending')['value']), 'hourglass', 'tone-amber', $pay('payment_pending')['n'] . ' order(s)') ?>
    <?= $t('Outstanding invoice value', Money::format($p['outstanding']), 'file-clock', 'tone-red', $p['outstanding_n'] . ' posted invoice(s) not marked paid', $report('outstanding')) ?>
</div><p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> From the payment status recorded on each order — no payment receipts are recorded in the system yet, so these are not cash or bank figures. Marketplace orders are not bank receipts.</p></div></div>
<?php endif; ?>

<div class="card app-card mb-4"><div class="card-header">Fulfillment</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Fully dispatched orders', number_format($fu['fully']), 'package-check', 'tone-green', null, $report('fulfillment')) ?>
    <?= $t('Pending dispatch', number_format($fu['pending']), 'clock', 'tone-amber', 'Committed orders, nothing dispatched') ?>
    <?= $t('Partially dispatched', number_format($fu['partially']), 'package-open', 'tone-amber') ?>
    <?= $t('Delivered orders', number_format($fu['delivered_orders']), 'house', 'tone-green', 'Every shipment confirmed delivered') ?>
    <?= $t('Delivery failures', number_format($fu['failed']), 'triangle-alert', 'tone-red', 'Failed / RTO / lost dispatches', $report('delivery')) ?>
    <?= $t('Avg fulfillment time', $fu['avg_fulfil_days'] === null ? '—' : $fu['avg_fulfil_days'] . ' days', 'timer', 'tone-slate', $fu['fulfil_sample'] . ' order(s): confirmation → last dispatch') ?>
    <?= $t('Avg delivery time', $fu['avg_delivery_days'] === null ? '—' : $fu['avg_delivery_days'] . ' days', 'route', 'tone-slate', $fu['delivery_sample'] . ' delivered shipment(s)') ?>
    <?= $t('On time', $fu['on_time'] ?: '—', 'calendar-check', 'tone-green', 'Delivered by the expected date') ?>
</div></div></div>

<div class="row g-4 mb-4">
    <div class="col-xl-8"><div class="card app-card h-100"><div class="card-header d-flex justify-content-between"><span><?= $sv ? 'Order value and invoiced value' : 'Orders' ?> — <?= e(strtolower(AnalyticsFilter::GRANULARITY[$gran])) ?></span><a class="small" href="<?= e(route('sales.analytics.trends', $q)) ?>">Trends</a></div><div class="card-body">
        <?= $view->partial('sales/analytics/_chart', ['id' => 'dash-trend', 'label' => 'Sales trend', 'chart' => $sv
            ? ['type' => 'line', 'money' => true, 'labels' => $trend['labels'], 'series' => [['label' => 'Order value', 'values' => $trend['total']], ['label' => 'Invoiced value', 'values' => $trend['invoiced']]]]
            : ['type' => 'bar', 'money' => false, 'labels' => $trend['labels'], 'series' => [['label' => 'Committed orders', 'values' => $trend['committed']]]]]) ?>
    </div></div></div>
    <div class="col-xl-4"><div class="card app-card h-100"><div class="card-header">Rates</div><div class="card-body"><dl class="detail-stack mb-0">
        <div><dt>Cancellation rate</dt><dd class="fs-5 fw-semibold"><?= e($d['rates']['cancellation'] ?: '0.0%') ?></dd></div>
        <div><dt>Fulfillment rate</dt><dd class="fs-5 fw-semibold"><?= e($d['rates']['fulfillment'] ?: '0.0%') ?></dd></div>
        <div><dt>Invoicing rate</dt><dd class="fs-5 fw-semibold"><?= e($d['rates']['invoicing'] ?: '0.0%') ?></dd><dd class="small text-secondary"><?= (int) $i['orders_uninvoiced'] ?> committed order(s) without a posted invoice</dd></div>
    </dl></div></div></div>
</div>

<?php if ($top !== []): ?><div class="row g-4">
    <?php if (isset($top['products_qty'])): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Top-selling products (quantity)', 'rows' => $top['products_qty'], 'valueKey' => 'qty', 'valueType' => 'qty', 'more' => route('sales.analytics.products', $q), 'sub' => 'sku']) ?></div><?php endif; ?>
    <?php if (isset($top['products_value']) && $sv): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Highest order-value products', 'rows' => $top['products_value'], 'valueKey' => 'taxable', 'valueType' => 'money', 'more' => route('sales.analytics.products', $q), 'sub' => 'sku']) ?></div><?php endif; ?>
    <?php if (isset($top['categories'])): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Top categories', 'rows' => $top['categories'], 'valueKey' => $sv ? 'taxable' : 'qty', 'valueType' => $sv ? 'money' : 'qty', 'more' => route('sales.analytics.categories', $q)]) ?></div><?php endif; ?>
    <?php if (isset($top['platforms'])): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Top platforms / channels', 'rows' => $top['platforms'], 'valueKey' => $sv ? 'total' : 'committed', 'valueType' => $sv ? 'money' : 'qty', 'more' => route('sales.analytics.platforms', $q)]) ?></div><?php endif; ?>
    <?php if (isset($top['accounts'])): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Top seller accounts', 'rows' => $top['accounts'], 'valueKey' => $sv ? 'total' : 'committed', 'valueType' => $sv ? 'money' : 'qty', 'more' => route('sales.analytics.accounts', $q), 'sub' => 'platform']) ?></div><?php endif; ?>
    <?php if (isset($top['customers'])): ?><div class="col-md-6 col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Top customers', 'rows' => array_map(static fn ($r) => ['name' => ($r['code'] ?? '') . (isset($r['name']) && $r['name'] !== '' ? ' · ' . $r['name'] : '')] + $r, $top['customers']), 'valueKey' => $sv ? 'total' : 'committed', 'valueType' => $sv ? 'money' : 'qty', 'more' => route('sales.analytics.customers', $q)]) ?></div><?php endif; ?>
</div><?php endif; ?>
