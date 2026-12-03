<?php /** Print-friendly report. @var array<string, mixed> $res */ ?>
<div class="d-flex justify-content-between align-items-start mb-3">
    <div><h1 class="h4 mb-1"><?= e($res['title']) ?></h1><div class="small"><?= e(implode(' · ', $res['meta'])) ?></div></div>
    <button class="btn btn-sm btn-primary no-print" type="button" data-print><i data-lucide="printer" class="icon-sm"></i>Print</button>
</div>
<?= $view->partial('partials/report-table', ['result' => $res, 'rows' => $res['rows'], 'withTotals' => true]) ?>
<?php if ($res['notice']): ?><p class="small mt-3"><?= e($res['notice']) ?></p><?php endif; ?>
