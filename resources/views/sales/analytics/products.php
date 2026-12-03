<?php
/**
 * Product performance: product table, best sellers, slow sellers, frequent cancellations, product trend.
 * @var array<string, mixed> $res @var \App\Core\Paginator $rows @var list<array<string, mixed>> $best @var list<array<string, mixed>> $cancels @var list<array<string, mixed>> $slow
 * @var int $slowMax @var array<string, mixed>|null $trend @var array<string, mixed> $f
 */
use App\Services\Sales\Analytics\AnalyticsFilter;

$q = AnalyticsFilter::query($f);
$key = 'product';
?>
<div class="page-head"><div><h1>Product Performance</h1><p>Ordered, invoiced, dispatched and cancelled quantities and value per product, from the order-line snapshots (product names as sold).</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.analytics.report', ['report' => 'variant'] + $q)) ?>"><i data-lucide="layers" class="icon-sm"></i>Variants</a>
        <a class="btn btn-light" href="<?= e(route('sales.analytics.categories', $q)) ?>"><i data-lucide="folder-tree" class="icon-sm"></i>Categories &amp; brands</a></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="row g-4 mb-4">
    <div class="col-xl-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Best-selling products (quantity)', 'rows' => $best, 'valueKey' => 'qty', 'valueType' => 'qty', 'sub' => 'sku']) ?></div>
    <div class="col-xl-4"><div class="card app-card h-100"><div class="card-header">Slow-selling products</div>
        <?php if ($slow === []): ?><div class="card-body small text-secondary">Every active product sold more than <?= (int) $slowMax ?> in this period.</div><?php else: ?>
        <ul class="list-group list-group-flush small"><?php foreach ($slow as $p): ?><li class="list-group-item d-flex justify-content-between"><span><?= e($p['name']) ?><span class="d-block text-mono text-secondary"><?= e($p['sku']) ?></span></span><span class="fw-semibold"><?= e($p['qty']) ?></span></li><?php endforeach; ?></ul><?php endif; ?>
        <div class="card-footer bg-white small text-secondary">Active products ordered <?= (int) $slowMax ?> or fewer times in the period (setting in Sales settings).</div></div></div>
    <div class="col-xl-4"><div class="card app-card h-100"><div class="card-header">Frequent cancellations</div>
        <?php if ($cancels === []): ?><div class="card-body small text-secondary">No cancelled quantities in this period.</div><?php else: ?>
        <ul class="list-group list-group-flush small"><?php foreach ($cancels as $p): ?><li class="list-group-item d-flex justify-content-between"><span><?= e($p['name']) ?></span><span class="fw-semibold"><?= e($p['cancelled_qty']) ?> cancelled</span></li><?php endforeach; ?></ul><?php endif; ?>
        <div class="card-footer bg-white small text-secondary">Quantity on cancelled orders of the period. <a href="<?= e(route('sales.analytics.report', ['report' => 'cancellations'] + $q)) ?>">Cancellation report</a></div></div></div>
</div>
<?php if ($trend !== null): ?><div class="card app-card mb-4"><div class="card-header">Sales trend of the selected product</div><div class="card-body">
    <?= $view->partial('sales/analytics/_chart', ['id' => 'prod-trend', 'label' => 'Product sales trend', 'chart' => ['type' => 'line', 'money' => false, 'labels' => $trend['labels'], 'series' => [['label' => 'Quantity ordered', 'values' => $trend['qty']]]]]) ?>
</div></div><?php else: ?><p class="small text-secondary"><i data-lucide="info" class="icon-sm"></i> Choose a product in the filters to see its sales trend.</p><?php endif; ?>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
