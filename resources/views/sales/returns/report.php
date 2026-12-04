<?php
/** One return report with filters and CSV / Excel export. @var array<string, mixed> $res @var string $key @var array<string, mixed> $f @var array<string, mixed> $opts */
use App\Services\Sales\Returns\SalesReturnReportService;

$qs = SalesReturnReportService::query($f);
$formats = array_filter(['csv' => 'export_csv', 'xlsx' => 'export_excel'], static fn ($p) => can('sales_returns.' . $p));
?>
<div class="page-head"><div><h1><?= e($res['title']) ?></h1><p><?= e(SalesReturnReportService::REPORTS[$key][1]) ?></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.returns.reports', $qs)) ?>"><i data-lucide="layout-grid" class="icon-sm"></i>All reports</a></div></div>
<?= $view->partial('sales/returns/_filters', ['f' => $f, 'opts' => $opts, 'action' => route('sales.returns.report', ['report' => $key])]) ?>
<div class="card app-card list-card mb-4">
    <div class="list-card-head"><div><h2 class="h6 mb-1"><?= e($res['title']) ?></h2><p class="mb-0 small"><?= e(implode(' · ', $res['meta'])) ?> · <?= count($res['rows']) ?> rows</p></div>
        <?php if ($formats !== []): ?><div class="page-actions d-print-none"><?php foreach ($formats as $fmt => $_): ?><a class="btn btn-light btn-sm" href="<?= e(route('sales.returns.export', ['report' => $key] + $qs + ['format' => $fmt])) ?>"><i data-lucide="download" class="icon-sm"></i><?= $fmt === 'csv' ? 'CSV' : 'Excel' ?></a><?php endforeach; ?></div><?php endif; ?></div>
    <?= $view->partial('partials/report-table', ['result' => $res, 'rows' => $res['rows'], 'withTotals' => true]) ?>
    <?php if ($res['notice']): ?><div class="card-footer bg-white small text-secondary"><i data-lucide="info" class="icon-sm"></i> <?= e($res['notice']) ?></div><?php endif; ?>
</div>
