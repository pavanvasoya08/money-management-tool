<?php
/** Sales data consistency checks. @var array<string, mixed> $f @var array<string, array<string, mixed>>|null $result @var list<array<string, mixed>> $logs */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\Analytics\SalesReconciliationService;

$q = AnalyticsFilter::query($f);
$issues = $result === null ? 0 : array_sum(array_column($result, 'count'));
?>
<div class="page-head"><div><h1>Sales Reconciliation</h1><p>Internal consistency checks between order headers and items, invoices, dispatches, deliveries and reservations. Read-only — nothing is changed automatically.</p></div></div>
<div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> These checks compare the ERP's own records. Marketplace settlement reconciliation is Phase 10; GST reconciliation with the portal is Phase 13.</div>
<?= $view->partial('sales/analytics/_filters', get_defined_vars() + ['filterSet' => ['platform', 'account', 'gst', 'warehouse']]) ?>
<div class="d-flex gap-2 mb-4 d-print-none">
    <a class="btn btn-primary" href="<?= e(route('sales.analytics.reconciliation', $q + ['run' => 1])) ?>"><i data-lucide="scan-search" class="icon-sm"></i>Run checks</a>
    <?php if ($result !== null): ?><form method="post" action="<?= e(route('sales.analytics.reconciliation.log')) ?>"><?= csrf_field() ?><?php foreach ($q as $k => $v): ?><input type="hidden" name="<?= e((string) $k) ?>" value="<?= e((string) $v) ?>"><?php endforeach; ?><button class="btn btn-light" type="submit"><i data-lucide="save" class="icon-sm"></i>Save this run to the log</button></form><?php endif; ?>
</div>
<?php if ($result !== null): ?>
    <div class="alert <?= $issues === 0 ? 'alert-success' : 'alert-warning' ?>"><i data-lucide="<?= $issues === 0 ? 'circle-check' : 'triangle-alert' ?>" class="icon-sm"></i> <?= $issues === 0 ? 'All ' . count($result) . ' checks passed for orders of this period.' : $issues . ' issue(s) found — see below.' ?></div>
    <div class="row g-3 mb-4">
    <?php foreach ($result as $k => $c): ?><div class="col-md-6 col-xl-4"><div class="card app-card h-100 <?= $c['count'] > 0 ? 'border-warning' : '' ?>"><div class="card-body">
        <div class="d-flex justify-content-between"><b><?= e($c['title']) ?></b><span class="badge <?= $c['count'] > 0 ? 'text-bg-warning' : 'text-bg-success' ?>"><?= $c['count'] > 0 ? (int) $c['count'] : 'OK' ?></span></div>
        <p class="small text-secondary mb-0 mt-1"><?= e($c['explanation']) ?></p></div></div></div><?php endforeach; ?>
    </div>
    <?php foreach ($result as $k => $c): if ($c['count'] === 0) { continue; } ?>
    <div class="card app-card mb-4"><div class="card-header"><?= e($c['title']) ?> (<?= (int) $c['count'] ?>)</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Reference</th><th>Detail</th></tr></thead><tbody>
            <?php foreach ($c['rows'] as $r): ?><tr><td data-label="Order" class="text-mono"><?= can('sales_orders.view') ? '<a href="' . e(route('sales.orders.show', ['id' => $r['order_id']])) . '">' . e($r['order']) . '</a>' : e($r['order']) ?></td><td data-label="Reference" class="text-mono small"><?= e($r['reference']) ?></td><td data-label="Detail" class="small"><?= e($r['detail']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php if ($c['count'] > count($c['rows'])): ?><div class="card-footer bg-white small text-secondary">First <?= count($c['rows']) ?> shown.</div><?php endif; ?></div>
    <?php endforeach; ?>
<?php else: ?><p class="text-secondary">Choose the period and filters, then "Run checks". Checks: <?= e(implode(', ', array_map(static fn ($c) => $c[0], SalesReconciliationService::CHECKS))) ?>.</p><?php endif; ?>
<div class="card app-card"><div class="card-header">Saved runs</div>
    <?php if ($logs === []): ?><div class="card-body small text-secondary">No saved runs.</div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>When</th><th>By</th><th>Period</th><th>Result</th></tr></thead><tbody>
        <?php foreach ($logs as $l): ?><tr><td class="small"><?= e(format_datetime($l['created_at'])) ?></td><td><?= e($l['user_name'] ?? '') ?></td><td class="small"><?= e(\App\Support\BusinessDate::format((string) $l['period_from']) . ' – ' . \App\Support\BusinessDate::format((string) $l['period_to'])) ?></td>
            <td><?= $l['status'] === 'clean' ? '<span class="badge text-bg-success">Clean</span>' : '<span class="badge text-bg-warning">' . (int) $l['issue_count'] . ' issue(s)</span>' ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div>
