<?php
/** Customer analytics: counts, segments, frequency and the customer table. @var array<string, mixed> $c @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $f */
use App\Support\Money;

$sv = can('sales_analytics.view_sales_values');
$key = 'customer';
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
$sg = $c['segments'];
?>
<div class="page-head"><div><h1>Customer Analytics</h1><p>Customers with committed orders in the period, new and returning customers, purchase frequency, cancellations and segments. Contact details are never shown in analytics; names follow your field permissions.</p></div>
    <?php if (can('settings.update') || can('sales_orders.manage_customers')): ?><div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.settings')) ?>"><i data-lucide="sliders-horizontal" class="icon-sm"></i>Segment rules</a></div><?php endif; ?></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="card app-card mb-4"><div class="card-header">Customers</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Customers with orders', number_format($c['total']), 'users', 'tone-blue', number_format($c['all_time']) . ' customers with orders ever') ?>
    <?= $t('New customers', number_format($c['new']), 'user-plus', 'tone-green', 'First committed order in the period') ?>
    <?= $t('Returning customers', number_format($c['returning']), 'user-round-check', 'tone-violet', 'Had ordered before the period') ?>
    <?= $t('Purchase frequency', (string) $c['frequency'], 'repeat', 'tone-slate', 'Orders per customer in the period') ?>
    <?php if ($sv): ?><?= $t('Average order value', Money::format($c['aov']), 'calculator', 'tone-slate') ?><?php endif; ?>
    <?= $t('Customers with cancellations', number_format($c['with_cancellations']), 'circle-x', 'tone-red') ?>
</div></div></div>
<div class="card app-card mb-4"><div class="card-header">Segments</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('High value', number_format($sg['high_value']), 'gem', 'tone-violet', 'Order value ≥ ' . Money::format($c['rules']['high_value'])) ?>
    <?= $t('Frequent', number_format($sg['frequent']), 'repeat', 'tone-blue', '≥ ' . $c['rules']['frequent'] . ' orders') ?>
    <?= $t('One-time', number_format($sg['one_time']), 'user', 'tone-slate', 'Exactly 1 order in the period') ?>
    <?= $t('New', number_format($sg['new']), 'sparkles', 'tone-green', 'First order in the period') ?>
    <?= $t('Dormant', number_format($sg['dormant']), 'moon', 'tone-amber', 'No order in the ' . $c['rules']['dormant_days'] . ' days before the period end') ?>
</div><p class="small text-secondary mt-3 mb-0">Segments overlap (a new customer can also be high-value). Thresholds are set in Sales settings → Sales analytics.</p></div></div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
