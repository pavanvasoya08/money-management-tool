<?php
/**
 * Sales trends and period comparison. @var string $gran @var array<string, mixed> $trend @var array<string, mixed>|null $platforms @var array<string, int>|null $growth
 * @var array<string, mixed>|null $compare @var array<string, mixed> $f
 */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;

$sv = can('sales_analytics.view_sales_values');
$card = static fn (string $title, string $body, string $cls = 'col-xl-6'): string => '<div class="' . $cls . '"><div class="card app-card h-100"><div class="card-header">' . e($title) . '</div><div class="card-body">' . $body . '</div></div></div>';
$chart = static fn (string $id, string $label, array $c): string => $view->partial('sales/analytics/_chart', ['id' => $id, 'label' => $label, 'chart' => $c]);
$L = $trend['labels'];
$growthSeries = null;
if ($growth !== null) {
    $buckets = AnalyticsFilter::buckets((string) $f['from'], (string) $f['to'], $gran);
    $vals = array_fill_keys(array_keys($buckets), 0);
    foreach ($growth as $day => $n) {
        $vals[AnalyticsFilter::bucket($day, $gran)[0]] += $n;
    }
    $growthSeries = ['type' => 'bar', 'money' => false, 'labels' => array_values($buckets), 'series' => [['label' => 'New customers', 'values' => array_values($vals)]]];
}
?>
<div class="page-head"><div><h1>Sales Trends</h1><p><?= e(AnalyticsFilter::GRANULARITY[$gran]) ?> trends from stored orders, invoices and dispatches. Choose "Group by" for daily, weekly, monthly, quarterly or financial-year buckets, and a comparison period below the filters.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>

<?php if ($compare !== null): ?>
<div class="card app-card mb-4"><div class="card-header">Comparison: <?= e($compare['a_label']) ?> vs <?= e($compare['b_label']) ?></div>
    <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Measure</th><th class="text-end"><?= e($compare['a_label']) ?></th><th class="text-end"><?= e($compare['b_label']) ?></th><th class="text-end">Change</th></tr></thead><tbody>
        <?php foreach ($compare['rows'] as $r): if ($r['money'] && !$sv) { continue; } $fmt = static fn (int $v): string => $r['money'] ? Money::format($v) : ($r['key'] === 'qty' ? \App\Support\Qty::format($v) : number_format($v)); ?>
        <tr><td><?= e($r['label']) ?></td><td class="text-end fw-semibold"><?= e($fmt($r['a'])) ?></td><td class="text-end"><?= e($fmt($r['b'])) ?></td><td class="text-end <?= str_starts_with($r['change'], '-') ? 'text-danger' : 'text-success' ?>"><?= e($r['change'] ?: '—') ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
    <div class="card-body"><?php $metric = $sv ? 'total' : 'committed'; $n = max(count($compare['a'][$metric]), count($compare['b'][$metric])); ?>
        <?= $chart('compare-chart', 'Period comparison', ['type' => 'line', 'money' => $sv, 'labels' => array_map(static fn ($i) => (string) ($i + 1), range(0, max(0, $n - 1))),
            'series' => [['label' => $compare['a_label'], 'values' => $compare['a'][$metric]], ['label' => $compare['b_label'], 'values' => $compare['b'][$metric], 'dashed' => true]]]) ?>
        <p class="small text-secondary mb-0"><?= $sv ? 'Order value' : 'Committed orders' ?> per <?= e(strtolower(rtrim(AnalyticsFilter::GRANULARITY[$gran], 'ly') ?: 'period')) ?> — bucket 1 is the first period of each range.</p>
    </div>
</div>
<?php endif; ?>

<div class="row g-4">
    <?= $card('Order volume', $chart('t-orders', 'Order volume', ['type' => 'bar', 'money' => false, 'labels' => $L, 'series' => [['label' => 'Committed orders', 'values' => $trend['committed']], ['label' => 'Cancelled / rejected', 'values' => $trend['cancelled']]]])) ?>
    <?php if ($sv): ?><?= $card('Sales value and invoice value', $chart('t-value', 'Sales and invoice value', ['type' => 'line', 'money' => true, 'labels' => $L, 'series' => [['label' => 'Order value', 'values' => $trend['total']], ['label' => 'Taxable value', 'values' => $trend['taxable']], ['label' => 'Invoiced value', 'values' => $trend['invoiced']]]])) ?><?php endif; ?>
    <?= $card(($f['product'] !== '' || $f['category'] !== '' || $f['brand'] !== '') ? 'Product sales (filtered products)' : 'Quantity sold', $chart('t-qty', 'Quantity sold', ['type' => 'line', 'money' => false, 'labels' => $L, 'series' => [['label' => 'Quantity ordered', 'values' => $trend['qty']]]])) ?>
    <?= $card('Fulfillment: dispatches', $chart('t-disp', 'Dispatches', ['type' => 'bar', 'money' => false, 'labels' => $L, 'series' => [['label' => 'Posted dispatches', 'values' => $trend['dispatches']]]])) ?>
    <?= $card('Cancellations', $chart('t-cancel', 'Cancellations', ['type' => 'line', 'money' => false, 'labels' => $L, 'series' => [['label' => 'Cancelled / rejected orders', 'values' => $trend['cancelled']]]])) ?>
    <?php if ($growthSeries !== null): ?><?= $card('Customer growth (first orders)', $chart('t-growth', 'Customer growth', $growthSeries)) ?><?php endif; ?>
    <?php if ($platforms !== null && $sv): ?><?= $card('Platform comparison (order value)', $chart('t-platforms', 'Platform comparison', ['type' => 'bar', 'money' => true, 'labels' => $platforms['labels'], 'series' => $platforms['series']]), 'col-12') ?><?php endif; ?>
</div>
<p class="small text-secondary mt-3"><i data-lucide="info" class="icon-sm"></i> Orders and quantities by order date (values: committed orders), invoices by invoice date (posted), dispatches by dispatch date. Every bucket in the range is shown, including periods without sales.</p>
