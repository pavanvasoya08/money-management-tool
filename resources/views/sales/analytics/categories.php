<?php
/** Category and brand performance. @var array<string, mixed> $res @var \App\Core\Paginator $rows @var array<string, mixed> $brands @var array<string, mixed>|null $chart @var array<string, mixed> $f */
use App\Core\Paginator;

$key = 'category';
$brandRows = new Paginator($brands['rows'], count($brands['rows']), 1, max(1, count($brands['rows'])));
?>
<div class="page-head"><div><h1>Category Performance</h1><p>Sales per product category (subcategories roll up to their parent) and per brand, from the Phase 6 product master.</p></div></div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars()) ?>
<?php if ($chart !== null): ?><div class="card app-card mb-4"><div class="card-header">Taxable value by category</div><div class="card-body"><?= $view->partial('sales/analytics/_chart', ['id' => 'cat-chart', 'label' => 'Taxable value by category', 'chart' => $chart]) ?></div></div><?php endif; ?>
<?= $view->partial('sales/analytics/_report', compact('res', 'rows', 'key', 'f')) ?>
<?= $view->partial('sales/analytics/_report', ['res' => $brands, 'rows' => $brandRows, 'key' => 'brand', 'f' => $f]) ?>
