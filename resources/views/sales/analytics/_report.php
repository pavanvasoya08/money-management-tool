<?php
/**
 * A report table with export / print and pagination. @var array<string, mixed> $res @var \App\Core\Paginator $rows @var string $key @var array<string, mixed> $f @var bool|null $bare
 */
use App\Services\Sales\Analytics\AnalyticsFilter;

$q = AnalyticsFilter::query($f);
$formats = array_filter(['csv' => 'export_csv', 'xlsx' => 'export_excel', 'pdf' => 'export_pdf'], static fn ($p) => can('sales_analytics.' . $p));
?>
<div class="card app-card list-card mb-4">
    <div class="list-card-head"><div><h2 class="h6 mb-1"><?= e($res['title']) ?></h2><p class="mb-0 small"><?= e(implode(' · ', $res['meta'])) ?></p></div>
        <div class="page-actions d-print-none">
            <?php if ($formats !== []): ?><div class="dropdown d-inline-block"><button class="btn btn-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false"><i data-lucide="download" class="icon-sm"></i>Export</button>
                <ul class="dropdown-menu dropdown-menu-end"><?php foreach ($formats as $fmt => $_): ?><li><a class="dropdown-item" href="<?= e(route('sales.analytics.export', ['report' => $key] + $q + ['format' => $fmt])) ?>"><?= e(\App\Services\Export\TableExport::FORMATS[$fmt]) ?> (.<?= e($fmt) ?>)</a></li><?php endforeach; ?></ul></div><?php endif; ?>
            <?php if (can('sales_analytics.print')): ?><a class="btn btn-light btn-sm" href="<?= e(route('sales.analytics.print', ['report' => $key] + $q)) ?>" target="_blank" rel="noopener"><i data-lucide="printer" class="icon-sm"></i>Print</a><?php endif; ?>
        </div>
    </div>
    <?= $view->partial('partials/report-table', ['result' => $res, 'rows' => $rows->items, 'withTotals' => $rows->page >= $rows->lastPage]) ?>
    <?= $view->partial('partials/pagination', ['paginator' => $rows]) ?>
    <?php if ($res['notice']): ?><div class="card-footer bg-white small text-secondary"><i data-lucide="info" class="icon-sm"></i> <?= e($res['notice']) ?></div><?php endif; ?>
</div>
