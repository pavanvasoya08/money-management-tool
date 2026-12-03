<?php
/** Dispatch and delivery analytics. @var array<string, mixed> $k @var array<string, mixed> $b @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $f */
$key = 'delivery';
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
?>
<div class="page-head"><div><h1>Dispatch Analytics</h1><p>Dispatches by dispatch date: providers, delivery results and transit times. Deliveries are counted only when a user confirmed them; tracking is entered by hand.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?= $t('Shipped dispatches', number_format($k['dispatches']), 'truck', 'tone-blue') ?>
    <?= $t('Awaiting dispatch', number_format($k['dispatches_pending']), 'clock', 'tone-amber', 'Draft, pending approval or approved') ?>
    <?= $t('Delivered', number_format($k['delivered']), 'house', 'tone-green') ?>
    <?= $t('Failed / RTO / lost', number_format($k['failed']), 'triangle-alert', 'tone-red') ?>
    <?= $t('On time', $k['on_time'] ?: '—', 'calendar-check', 'tone-green', 'Delivered by the expected date') ?>
    <?= $t('Avg delivery time', $k['avg_delivery_days'] === null ? '—' : $k['avg_delivery_days'] . ' days', 'route', 'tone-slate', 'Dispatch date → delivery date (' . $k['delivery_sample'] . ')') ?>
</div></div></div>
<div class="row g-4 mb-4">
    <div class="col-xl-7"><div class="card app-card h-100"><div class="card-header">By provider</div>
        <?php if ($b['providers'] === []): ?><div class="card-body small text-secondary">Nothing dispatched in this period.</div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Provider</th><th class="text-end">Shipped</th><th class="text-end">Delivered</th><th class="text-end">Failed</th><th class="text-end">Delivery rate</th></tr></thead><tbody>
            <?php foreach ($b['providers'] as $p): ?><tr><td><?= e($p['name']) ?></td><td class="text-end"><?= (int) $p['n'] ?></td><td class="text-end"><?= (int) $p['delivered'] ?></td><td class="text-end"><?= (int) $p['failed'] ?></td><td class="text-end"><?= e($p['rate'] ?: '—') ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-5"><div class="card app-card h-100"><div class="card-header">Latest tracking status</div><div class="card-body">
        <?= $view->partial('sales/analytics/_chart', ['id' => 'disp-tracking', 'label' => 'Shipments by tracking status', 'chart' => ['type' => 'hbar', 'money' => false, 'labels' => array_keys($b['tracking']), 'series' => [['label' => 'Shipments', 'values' => array_values($b['tracking'])]]]]) ?></div></div></div>
</div>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
<p class="small text-secondary"><a href="<?= e(route('sales.analytics.report', ['report' => 'dispatch'] + \App\Services\Sales\Analytics\AnalyticsFilter::query($f))) ?>">Dispatch report</a> lists every dispatch with packages and the shipping charges entered.</p>
