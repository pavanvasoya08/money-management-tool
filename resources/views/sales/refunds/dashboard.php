<?php
/**
 * Refunds dashboard: requests by stage, confirmed vs awaiting amounts, notes issued, breakdowns, and the two work queues.
 * @var array<string, mixed> $d @var array<string, mixed> $f @var array<string, mixed> $opts @var list<array<string, mixed>> $waiting @var list<array<string, mixed>> $awaiting
 */
use App\Services\Sales\Refunds\RefundReportService;
use App\Support\Money;
use App\Support\RefundView;

$me = auth_user();
$c = $d['counts'];
$tile = static fn (string $label, string $value, string $icon, string $tone, ?string $url = null, ?string $hint = null): string => $view->partial('sales/analytics/_tile', compact('label', 'value', 'icon', 'tone', 'url', 'hint'));
$qs = RefundReportService::query($f);
$list = static fn (array $rows): array => array_map(static fn ($r) => ['name' => $r['name'], 'v' => Money::format(Money::fromDb($r['v'] ?? 0)) . ' · ' . (int) $r['n'], 'sub' => 'Confirmed ' . Money::format(Money::fromDb($r['c'] ?? 0))], $rows);
?>
<div class="page-head">
    <div><h1>Refunds dashboard</h1><p>Refund requests from approval to confirmed payment, and the credit and debit notes issued. Amounts count as refunded only after the payment has been confirmed.</p></div>
    <div class="page-actions">
        <?php if (can('sales_refunds.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.refunds.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New refund request</a><?php endif; ?>
        <?php if (can('sales_refunds.view_reports')): ?><a class="btn btn-light" href="<?= e(route('sales.refunds.reports', $qs)) ?>"><i data-lucide="file-bar-chart" class="icon-sm"></i>Reports</a><?php endif; ?>
    </div>
</div>
<?= $view->partial('sales/refunds/_filters', ['f' => $f, 'opts' => $opts, 'action' => route('sales.refunds.dashboard')]) ?>
<div class="card app-card mb-4"><div class="card-header">Refund requests</div><div class="card-body"><div class="kpi-group product-kpis">
    <?= $tile('Refund requests', (string) $c['total'], 'hand-coins', 'tone-blue', route('sales.refunds.index')) ?>
    <?= $tile('Pending approval', (string) $c['pending_approval'], 'hourglass', 'tone-amber', route('sales.refunds.index', ['status' => 'requested'])) ?>
    <?= $tile('Approved, not paid', (string) $c['approved'], 'stamp', 'tone-blue', route('sales.refunds.index', ['status' => 'approved'])) ?>
    <?= $tile('Processing', (string) $c['processing'], 'loader', 'tone-blue', route('sales.refunds.payments'), 'Payment recorded, awaiting confirmation') ?>
    <?= $tile('Refunded', (string) $c['successful'], 'circle-check', 'tone-green', route('sales.refunds.index', ['status' => 'refunded'])) ?>
    <?= $tile('Partially refunded', (string) $c['partial'], 'circle-dashed', 'tone-green', route('sales.refunds.index', ['status' => 'partially_refunded'])) ?>
    <?= $tile('Failed', (string) $c['failed'], 'circle-alert', 'tone-red', route('sales.refunds.index', ['status' => 'failed']), $d['failed_payments'] . ' failed payments') ?>
    <?= $tile('Reversed', (string) $c['reversed'], 'undo-2', 'tone-red', route('sales.refunds.index', ['status' => 'reversed'])) ?>
</div></div></div>
<div class="row g-4 mb-4">
    <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Amounts</div><div class="card-body"><dl class="detail-grid mb-3">
        <div><dt>Requested (open and closed)</dt><dd><?= RefundView::money($d['values']['requested']) ?></dd></div>
        <div><dt>Total refunded (confirmed)</dt><dd class="text-success fw-semibold"><?= RefundView::money($d['values']['refunded']) ?></dd></div>
        <div><dt>Recorded, awaiting confirmation</dt><dd><?= RefundView::money($d['values']['awaiting']) ?></dd></div>
        <div><dt>Rejected / cancelled requests</dt><dd><?= (int) $c['rejected'] ?> / <?= (int) $c['cancelled'] ?></dd></div>
    </dl><p class="small text-secondary mb-0"><i data-lucide="info" class="icon-sm"></i> A payment counts as refunded only once an authorised user has confirmed it — bank-paid refunds only after their bank withdrawal is posted.</p></div></div></div>
    <div class="col-lg-6"><div class="card app-card h-100"><div class="card-header">Credit &amp; debit notes issued</div><div class="card-body"><dl class="detail-grid mb-3">
        <div><dt>Credit notes posted</dt><dd><?= (int) $d['notes']['credit']['n'] ?> · <?= RefundView::money($d['notes']['credit']['v']) ?></dd></div>
        <div><dt>Debit notes posted</dt><dd><?= (int) $d['notes']['debit']['n'] ?> · <?= RefundView::money($d['notes']['debit']['v']) ?></dd></div>
    </dl><?php if (can('sales_adjustment_notes.view')): ?><a class="small" href="<?= e(route('sales.notes.index')) ?>">All credit and debit notes</a><?php endif; ?></div></div></div>
</div>
<div class="row g-4 mb-4">
    <div class="col-lg-3 col-md-6"><?= $view->partial('sales/analytics/_toplist', ['title' => 'By platform', 'rows' => $list($d['by_platform']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'sub', 'more' => can('sales_refunds.view_reports') ? route('sales.refunds.report', ['report' => 'platform'] + $qs) : null]) ?></div>
    <div class="col-lg-3 col-md-6"><?= $view->partial('sales/analytics/_toplist', ['title' => 'By payment method', 'rows' => array_map(static fn ($r) => ['name' => $r['name'], 'v' => Money::format(Money::fromDb($r['c'] ?? 0)) . ' · ' . (int) $r['n'], 'sub' => 'Awaiting ' . Money::format(Money::fromDb($r['a'] ?? 0)) . ((int) $r['f'] ? ' · ' . (int) $r['f'] . ' failed' : '')], $d['by_method']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'sub', 'more' => can('sales_refunds.view_reports') ? route('sales.refunds.report', ['report' => 'method'] + $qs) : null]) ?></div>
    <div class="col-lg-3 col-md-6"><?= $view->partial('sales/analytics/_toplist', ['title' => 'By partner', 'rows' => $list($d['by_partner']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'sub']) ?></div>
    <div class="col-lg-3 col-md-6"><?= $view->partial('sales/analytics/_toplist', ['title' => 'By GST registration', 'rows' => $list($d['by_gst']), 'valueKey' => 'v', 'valueType' => 'qty', 'sub' => 'sub']) ?></div>
</div>
<div class="row g-4">
    <div class="col-lg-6"><div class="card app-card list-card h-100"><div class="list-card-head"><h2 class="h6 mb-0">Waiting for a decision</h2><a class="small" href="<?= e(route('sales.refunds.index', ['status' => 'requested'])) ?>">All</a></div>
    <?php if ($waiting === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'stamp', 'text' => 'No refund requests are waiting for approval.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Refund</th><th>Order</th><th>Customer</th><th class="text-end">Amount</th></tr></thead><tbody>
    <?php foreach ($waiting as $r): ?><tr><td data-label="Refund"><a class="text-mono fw-semibold" href="<?= e(route('sales.refunds.show', ['id' => $r['id']])) ?>"><?= e($r['refund_no']) ?></a></td><td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td>
        <td data-label="Customer"><?= e(RefundView::customer($me, $r['customer_name'])) ?></td><td data-label="Amount" class="text-end"><?= RefundView::amount($r['total_amount']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
    <div class="col-lg-6"><div class="card app-card list-card h-100"><div class="list-card-head"><h2 class="h6 mb-0">Payments awaiting confirmation</h2><a class="small" href="<?= e(route('sales.refunds.payments')) ?>">All</a></div>
    <?php if ($awaiting === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'banknote', 'text' => 'No recorded payments are waiting for confirmation.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Payment</th><th>Refund</th><th>Method</th><th class="text-end">Amount</th><th>Bank entry</th></tr></thead><tbody>
    <?php foreach ($awaiting as $t): ?><tr><td data-label="Payment" class="text-mono"><?= e($t['transaction_no']) ?></td><td data-label="Refund"><a class="text-mono" href="<?= e(route('sales.refunds.show', ['id' => $t['rid']])) ?>"><?= e($t['refund_no']) ?></a></td>
        <td data-label="Method" class="small"><?= e($t['method_name']) ?></td><td data-label="Amount" class="text-end"><?= RefundView::amount($t['amount']) ?></td>
        <td data-label="Bank entry" class="small"><?= $t['bank_transaction_no'] ? e($t['bank_transaction_no']) . ' · ' . e(str_replace('_', ' ', (string) $t['bank_status'])) : '<span class="text-secondary">No bank entry</span>' ?></td></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?></div></div>
</div>
