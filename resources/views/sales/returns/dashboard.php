<?php
/**
 * Returns dashboard: counts by stage, quantities, values (with view_values), returns by product, platform and reason.
 * @var array<string, mixed> $d @var array<string, mixed> $f @var array<string, mixed> $opts @var list<array<string, mixed>> $recent
 */
use App\Services\Sales\Returns\ReturnReasonService;
use App\Services\Sales\Returns\SalesReturnReportService;
use App\Support\Money;
use App\Support\Qty;
use App\Support\ReturnView;

$me = auth_user();
$c = $d['counts'];
$q = static fn (int $v): string => Qty::format($v);
$tile = static fn (string $label, string $value, string $icon, string $tone, ?string $url = null, ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'url', 'hint'));
$qs = SalesReturnReportService::query($f);
?>
<div class="page-head">
    <div><h1>Returns dashboard</h1><p>Customer return requests from request to completion. Returned goods reach stock only after inspection, and sellable goods only after restocking. No refunds are made here.</p></div>
    <div class="page-actions">
        <?php if (can('sales_returns.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.returns.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New return request</a><?php endif; ?>
        <?php if (can('sales_returns.view_reports')): ?><a class="btn btn-light" href="<?= e(route('sales.returns.reports', $qs)) ?>"><i data-lucide="file-bar-chart" class="icon-sm"></i>Reports</a><?php endif; ?>
    </div>
</div>
<?= $view->partial('sales/returns/_filters', ['f' => $f, 'opts' => $opts, 'action' => route('sales.returns.dashboard')]) ?>
<div class="card app-card mb-4"><div class="card-header">Return requests by stage</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $tile('Return requests', (string) $c['total'], 'package-open', 'tone-blue', route('sales.returns.index')) ?>
    <?= $tile('Pending approval', (string) $c['pending_approval'], 'hourglass', 'tone-amber', route('sales.returns.index', ['status' => 'requested'])) ?>
    <?= $tile('Approved', (string) $c['approved'], 'stamp', 'tone-blue', route('sales.returns.index', ['status' => 'approved'])) ?>
    <?= $tile('Pickup pending', (string) $c['pickup_pending'], 'calendar-clock', 'tone-amber', route('sales.returns.receiving')) ?>
    <?= $tile('In transit', (string) $c['in_transit'], 'truck', 'tone-blue', route('sales.returns.index', ['status' => 'in_transit'])) ?>
    <?= $tile('Received', (string) $c['received'], 'package-check', 'tone-green') ?>
    <?= $tile('Inspection pending', (string) $c['inspection_pending'], 'scan-search', 'tone-amber', route('sales.returns.inspection')) ?>
    <?= $tile('Accepted', (string) $c['accepted'], 'circle-check', 'tone-green', route('sales.returns.index', ['status' => 'accepted'])) ?>
    <?= $tile('Rejected', (string) $c['rejected'], 'circle-x', 'tone-red', route('sales.returns.index', ['status' => 'rejected'])) ?>
    <?= $tile('Completed', (string) $c['completed'], 'flag', 'tone-green', route('sales.returns.index', ['status' => 'completed'])) ?>
</div></div></div>
<div class="row g-4 mb-4">
    <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Returned quantities</div><div class="card-body"><dl class="detail-grid mb-0">
        <div><dt>Requested</dt><dd><?= e($q($d['qty']['requested'])) ?></dd></div><div><dt>Received</dt><dd><?= e($q($d['qty']['received'])) ?></dd></div>
        <div><dt>Accepted</dt><dd><?= e($q($d['qty']['accepted'])) ?></dd></div><div><dt>Rejected at inspection</dt><dd><?= e($q($d['qty']['rejected'])) ?></dd></div>
        <div><dt>Damaged / defective</dt><dd><?= e($q($d['qty']['damaged'])) ?></dd></div><div><dt>Restocked to available</dt><dd><?= e($q($d['qty']['restocked'])) ?></dd></div>
        <div><dt>Inspections waiting for restock</dt><dd><?= (int) $d['restock_pending'] ?></dd></div><div><dt>Cancelled requests</dt><dd><?= (int) $c['cancelled'] ?></dd></div>
    </dl></div></div></div>
    <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Values (estimates)</div><div class="card-body">
        <?php if ($d['values'] === null): ?><p class="small text-secondary mb-0">Return values need the “View return values” permission.</p><?php else: ?>
        <dl class="detail-grid mb-3"><div><dt>Requested goods</dt><dd><?= ReturnView::value($me, $d['values']['requested']) ?></dd></div><div><dt>Accepted goods</dt><dd><?= ReturnView::value($me, $d['values']['accepted']) ?></dd></div></dl>
        <p class="small text-secondary mb-0"><i data-lucide="info" class="icon-sm"></i> The value of the returned goods from the invoice (or order), including tax. This is not money refunded — refunds and credit notes are handled separately.</p><?php endif; ?>
    </div></div></div>
</div>
<div class="row g-4 mb-4">
    <div class="col-lg-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Return quantity by product', 'rows' => array_map(static fn ($r) => ['name' => $r['name'], 'sku' => $r['sku'], 'v' => $q(Qty::fromDb($r['q'])) . ' · ' . (int) $r['n'] . ' ret.'], $d['by_product']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'sku', 'more' => can('sales_returns.view_reports') ? route('sales.returns.report', ['report' => 'product'] + $qs) : null]) ?></div>
    <div class="col-lg-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Return quantity by platform', 'rows' => array_map(static fn ($r) => ['name' => $r['name'], 'v' => $q(Qty::fromDb($r['q'])) . ' · ' . (int) $r['n'] . ' ret.'], $d['by_platform']), 'valueKey' => 'v', 'valueType' => 'qty', 'more' => can('sales_returns.view_reports') ? route('sales.returns.report', ['report' => 'platform'] + $qs) : null]) ?></div>
    <div class="col-lg-4"><?= $view->partial('sales/analytics/_toplist', ['title' => 'Return reasons', 'rows' => array_map(static fn ($r) => ['name' => $r['name'], 'resp' => ReturnReasonService::RESPONSIBILITY[$r['responsibility']] ?? '', 'v' => (int) $r['n'] . ' · qty ' . $q(Qty::fromDb($r['q']))], $d['by_reason']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'resp', 'more' => can('sales_returns.view_reports') ? route('sales.returns.report', ['report' => 'reasons'] + $qs) : null]) ?></div>
</div>
<div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">Waiting for a decision</h2><a class="small" href="<?= e(route('sales.returns.index')) ?>">All requests</a></div>
<?php if ($recent === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'stamp', 'text' => 'No return requests are waiting for approval.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Return</th><th>Order</th><th>Customer</th><th>Reason</th><th class="text-end">Value</th><th>Status</th></tr></thead><tbody>
<?php foreach ($recent as $r): ?><tr><td data-label="Return"><a class="text-mono fw-semibold" href="<?= e(route('sales.returns.show', ['id' => $r['id']])) ?>"><?= e($r['return_no']) ?></a><span class="d-block small text-secondary"><?= e(format_date($r['request_date'])) ?></span></td>
    <td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td><td data-label="Customer"><?= e(ReturnView::customer($me, $r['customer_business'] ?: $r['customer_name'])) ?></td><td data-label="Reason"><?= e($r['reason_name']) ?></td>
    <td data-label="Value" class="text-end"><?= ReturnView::value($me, Money::fromDb($r['return_value'])) ?></td><td data-label="Status"><?= ReturnView::status((string) $r['status']) ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
