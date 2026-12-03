<?php
/** Generic report page. @var array<string, mixed> $res @var \App\Core\Paginator $rows @var string $key @var array<string, string> $groups @var array<string, mixed> $f */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\Analytics\SalesReportService;

$q = AnalyticsFilter::query($f);
unset($q['group']);
?>
<div class="page-head"><div><h1><?= e(SalesReportService::REPORTS[$key][0]) ?></h1><p><?= e(SalesReportService::REPORTS[$key][1]) ?></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.analytics.reports')) ?>"><i data-lucide="library" class="icon-sm"></i>All reports</a></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<?php if ($groups !== []): ?><div class="d-flex flex-wrap gap-2 mb-3 d-print-none"><span class="small text-secondary align-self-center">Group by:</span>
    <?php foreach ($groups as $g => $label): ?><a class="btn btn-sm <?= ($f['group'] ?: array_key_first($groups)) === $g ? 'btn-primary' : 'btn-light' ?>" href="<?= e(route('sales.analytics.report', ['report' => $key, 'group' => $g] + $q)) ?>"><?= e($label) ?></a><?php endforeach; ?></div><?php endif; ?>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
