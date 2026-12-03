<?php
/** Fulfillment reports per warehouse for a date range. @var string $from @var string $to @var list<array<string, mixed>> $rows @var list<array<string, mixed>> $daily */
?>
<div class="page-head">
    <div><h1>Fulfillment reports</h1><p>Picked, packed, dispatched and delivered per warehouse, <?= e(format_date($from)) ?> to <?= e(format_date($to)) ?>. Only your warehouses are included.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.fulfillment.reports', ['from' => $from, 'to' => $to, 'export' => 'csv'])) ?>"><i data-lucide="download" class="icon-sm"></i>Export CSV</a></div>
</div>
<form method="get" action="<?= e(route('sales.fulfillment.reports')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="r-from">From</label><input class="form-control form-control-sm" type="date" id="r-from" name="from" value="<?= e($from) ?>"></div>
    <div class="col-md-3"><label class="form-label small" for="r-to">To</label><input class="form-control form-control-sm" type="date" id="r-to" name="to" value="<?= e($to) ?>"></div>
    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Show</button></div>
</div></form>
<div class="card app-card mb-4"><div class="card-header">By warehouse</div>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'warehouse', 'text' => 'No warehouses assigned to you.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Warehouse</th><th class="text-end">Picked qty</th><th class="text-end">Packed qty</th><th class="text-end">Packages</th><th class="text-end">Dispatches</th><th class="text-end">Dispatched qty</th><th class="text-end">Delivered</th><th class="text-end">Failed / RTO</th><th class="text-end">Short picks</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?><tr><td data-label="Warehouse" class="fw-semibold"><?= e($r['warehouse']) ?></td><td data-label="Picked" class="text-end"><?= e($r['picked']) ?></td><td data-label="Packed" class="text-end"><?= e($r['packed']) ?></td><td data-label="Packages" class="text-end"><?= (int) $r['packages'] ?></td>
            <td data-label="Dispatches" class="text-end"><?= (int) $r['dispatches'] ?></td><td data-label="Dispatched" class="text-end"><?= e($r['dispatched']) ?></td><td data-label="Delivered" class="text-end"><?= (int) $r['delivered'] ?></td><td data-label="Failed" class="text-end"><?= (int) $r['failed'] ?></td><td data-label="Short picks" class="text-end"><?= (int) $r['short'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div>
<div class="card app-card"><div class="card-header">Dispatches per day</div>
    <?php if ($daily === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'truck', 'text' => 'No dispatches in this period.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Date</th><th class="text-end">Dispatches</th><th class="text-end">Delivered so far</th></tr></thead><tbody>
        <?php foreach ($daily as $d): ?><tr><td><?= e(format_date($d['day'])) ?></td><td class="text-end"><?= (int) $d['dispatches'] ?></td><td class="text-end"><?= (int) $d['delivered'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <div class="card-body small text-secondary border-top"><i data-lucide="info" class="icon-sm"></i> Delivered counts only shipments confirmed as delivered by a user — nothing is marked delivered automatically.</div>
</div>
