<?php
/** A short ranked list from a report. @var string $title @var list<array<string, mixed>> $rows @var string $valueKey @var string $valueType money|qty @var string|null $more @var string|null $sub */
use App\Support\Money;
?>
<div class="card app-card h-100"><div class="card-header d-flex justify-content-between"><span><?= e($title) ?></span><?php if (!empty($more)): ?><a class="small" href="<?= e($more) ?>">All</a><?php endif; ?></div>
<?php if ($rows === []): ?><div class="card-body small text-secondary">No sales in this period.</div><?php else: ?>
<ol class="list-group list-group-flush list-group-numbered small">
    <?php foreach ($rows as $r): $v = $r[$valueKey] ?? null; ?><li class="list-group-item d-flex justify-content-between align-items-start gap-2"><span class="me-auto"><?= e((string) ($r['name'] ?? '')) ?><?php if (!empty($sub) && ($r[$sub] ?? '') !== ''): ?><span class="d-block text-secondary text-mono"><?= e((string) $r[$sub]) ?></span><?php endif; ?></span>
        <span class="fw-semibold text-nowrap"><?= $v === null ? '—' : ($valueType === 'money' ? (is_int($v) ? e(Money::format($v)) : e((string) $v)) : e((string) $v)) ?></span></li><?php endforeach; ?>
</ol><?php endif; ?></div>
