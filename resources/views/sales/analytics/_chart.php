<?php
/**
 * A chart from real report data. @var string $id @var array<string, mixed> $chart {type: line|bar|hbar, money: bool, labels, series: [{label, values}]} @var string $label @var int|null $height
 */
$h = $height ?? (($chart['type'] ?? '') === 'hbar' ? 60 + 30 * count($chart['labels'] ?? []) : 260);
$empty = true;
foreach ($chart['series'] ?? [] as $s) {
    foreach ($s['values'] as $v) {
        if ((float) $v != 0.0) {
            $empty = false;
            break 2;
        }
    }
}
?>
<?php if ($empty): ?><div class="empty-state small text-secondary py-4 text-center">No data in this period.</div><?php else: ?>
<div class="chart-box analytics-chart" data-height="<?= (int) $h ?>"><canvas id="<?= e($id) ?>" role="img" aria-label="<?= e($label) ?>" data-analytics-chart="<?= e(json_encode($chart, JSON_THROW_ON_ERROR)) ?>"></canvas></div>
<?php endif; ?>
