<?php
/**
 * Platform or seller account performance with drill-down (platform → seller accounts → orders → invoices / dispatches).
 * @var array<string, mixed> $res @var \App\Core\Paginator $rows @var string $key @var array<string, mixed>|null $chart @var string $drill @var array<string, mixed> $f
 */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;

$q = AnalyticsFilter::query($f);
$isPlatform = $drill === 'platform';
?>
<div class="page-head"><div><h1><?= $isPlatform ? 'Platform Performance' : 'Seller Account Performance' ?></h1>
    <p><?= $isPlatform ? 'Orders, value, invoiced value, cancellations and contribution per platform; orders without a platform are grouped by their source.' : 'The same figures per seller account (Phase 8 accounts).' ?> Marketplace commissions and settlements are not deducted (Phase 10).</p></div>
    <div class="page-actions"><?php if ($isPlatform && can('sales_analytics.view_seller_analytics')): ?><a class="btn btn-light" href="<?= e(route('sales.analytics.accounts', $q)) ?>"><i data-lucide="user-round-check" class="icon-sm"></i>Seller accounts</a><?php endif; ?></div>
</div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<?php if ($chart !== null): ?><div class="card app-card mb-4"><div class="card-header">Order value by <?= $isPlatform ? 'platform' : 'seller account' ?></div><div class="card-body"><?= $view->partial('sales/analytics/_chart', ['id' => 'dim-chart', 'label' => 'Order value', 'chart' => $chart]) ?></div></div><?php endif; ?>
<?php if ($res['rows'] !== []): ?>
<div class="card app-card mb-4"><div class="card-header">Drill down</div><div class="card-body small"><div class="d-flex flex-wrap gap-2">
    <?php foreach (array_slice($res['rows'], 0, 12) as $r):
        if ($isPlatform) {
            [$pid, $src] = array_pad(explode(':', (string) $r['_id'], 2), 2, '');
            $next = (int) $pid > 0 ? (can('sales_analytics.view_seller_analytics') ? route('sales.analytics.accounts', ['platform' => (int) $pid] + $q) : route('sales.analytics.report', ['report' => 'orders', 'platform' => (int) $pid] + $q))
                : route('sales.analytics.report', ['report' => 'orders', 'source' => $src] + $q);
        } else {
            $next = route('sales.analytics.report', ['report' => 'orders'] + ((int) $r['_id'] > 0 ? ['account' => (int) $r['_id']] : []) + $q);
        } ?>
        <a class="btn btn-sm btn-light" href="<?= e($next) ?>"><?= e($r['name']) ?> <i data-lucide="chevron-right" class="icon-sm"></i></a>
    <?php endforeach; ?>
</div><p class="text-secondary mt-2 mb-0">Platform → seller accounts → order register (each order opens with its Invoices and Dispatch tabs).</p></div></div>
<?php endif; ?>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
