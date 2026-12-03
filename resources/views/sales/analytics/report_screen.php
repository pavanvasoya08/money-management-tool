<?php
/**
 * A grouped report screen (discounts, profitability) with a group-by switch and KPIs.
 * @var array<string, mixed> $res @var \App\Core\Paginator $rows @var string $key @var array<string, string> $groups @var list<array{0: string, 1: mixed, 2: string}> $kpis @var bool|null $estimate @var array<string, mixed> $f @var string $title
 */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Support\Money;

$q = AnalyticsFilter::query($f);
unset($q['group']);
$route = $key === 'discounts' ? 'sales.analytics.discounts' : 'sales.analytics.profitability';
$t = static fn (string $label, string $value, string $icon, string $tone = 'tone-blue', ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'hint') + ['url' => null]);
?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p><?= $key === 'discounts' ? 'Item discounts and order discounts (spread over the lines) of committed orders, by the dimension you choose.' : 'Estimated gross profit on dispatched goods: sales value of what left the warehouse against the cost the inventory ledger posted for it.' ?></p></div></div>
<?php if (!empty($estimate)): ?><div class="alert alert-warning small"><i data-lucide="triangle-alert" class="icon-sm"></i> <b>Estimate, not profit.</b> Marketplace commissions and fees, courier costs, returns and overheads are not deducted (no verified records yet — Phase 10 / 12). Tax is not income. Final profit and loss statements are Phase 12.</div><?php endif; ?>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<div class="d-flex flex-wrap gap-2 mb-3 d-print-none"><span class="small text-secondary align-self-center">Group by:</span>
    <?php foreach ($groups as $g => $label): ?><a class="btn btn-sm <?= $f['group'] === $g ? 'btn-primary' : 'btn-light' ?>" href="<?= e(route($route, ['group' => $g] + $q)) ?>"><?= e($label) ?></a><?php endforeach; ?></div>
<?php if ($kpis !== []): ?><div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?php foreach ($kpis as [$label, $v, $type]): ?><?= $t($label, match ($type) { 'money' => is_int($v) ? Money::format($v) : (string) $v, 'qty' => (string) $v !== '' ? (string) $v : '0', default => (string) $v !== '' ? (string) $v : '—' }, ['money' => 'indian-rupee', 'qty' => 'boxes'][$type] ?? 'percent', 'tone-blue') ?><?php endforeach; ?>
</div></div></div><?php endif; ?>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
