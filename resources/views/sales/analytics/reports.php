<?php /** All sales reports the user may open. @var array<string, array<string, array<int, mixed>>> $groups */ ?>
<div class="page-head"><div><h1>Sales Reports</h1><p>Every report has date-range and business filters, totals, CSV / Excel / PDF export and print — limited to your record scope and permissions.</p></div></div>
<div class="row g-4">
<?php foreach ($groups as $group => $reports): ?>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header"><?= e($group) ?></div>
        <div class="list-group list-group-flush"><?php foreach ($reports as $k => $r): ?>
            <a class="list-group-item list-group-item-action" href="<?= e(route('sales.analytics.report', ['report' => $k])) ?>"><span class="fw-semibold"><?= e($r[0]) ?></span><span class="d-block small text-secondary"><?= e($r[1]) ?></span></a>
        <?php endforeach; ?></div></div></div>
<?php endforeach; ?>
<?php if ($groups === []): ?><div class="col-12"><?= $view->partial('partials/empty', ['icon' => 'library', 'text' => 'No reports are available to you.']) ?></div><?php endif; ?>
</div>
