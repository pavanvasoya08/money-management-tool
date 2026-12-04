<?php
/** Refund requests list. @var \App\Core\Paginator $rows @var array<string, mixed> $f */
use App\Services\Sales\Refunds\SalesRefundService;
use App\Support\RefundView;

$me = auth_user();
?>
<div class="page-head">
    <div><h1>Refund requests</h1><p>Every refund request with its order, return, method, amount and status. "Refunded" always means confirmed payments.</p></div>
    <div class="page-actions"><?php if (can('sales_refunds.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.refunds.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New refund request</a><?php endif; ?></div>
</div>
<form method="get" action="<?= e(route('sales.refunds.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Refund, order or marketplace reference"></div>
    <div class="col-md-2"><label class="form-label small" for="f-st">Status</label><select class="form-select form-select-sm" id="f-st" name="status"><option value="">All</option><?php foreach (SalesRefundService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-ty">Type</label><select class="form-select form-select-sm" id="f-ty" name="type"><option value="">All</option><?php foreach (SalesRefundService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-from">Requested from</label><input class="form-control form-control-sm" type="date" id="f-from" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="f-to">to</label><input class="form-control form-control-sm" type="date" id="f-to" name="to" value="<?= e($f['to']) ?>"></div>
    <div class="col-md-1"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
<?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'hand-coins', 'text' => 'No refund requests match.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Refund</th><th>Type</th><th>Order / invoice</th><th>Customer</th><th>Method</th><th class="text-end">Amount</th><th class="text-end">Refunded</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows->items as $r): ?><tr>
    <td data-label="Refund"><a class="text-mono fw-semibold" href="<?= e(route('sales.refunds.show', ['id' => $r['id']])) ?>"><?= e($r['refund_no']) ?></a><span class="d-block small text-secondary"><?= e(format_date($r['request_date'])) ?></span></td>
    <td data-label="Type" class="small"><?= e(SalesRefundService::TYPES[$r['refund_type']]) ?><?= $r['return_no'] ? '<span class="d-block text-mono text-secondary">' . e($r['return_no']) . '</span>' : '' ?></td>
    <td data-label="Order / invoice" class="text-mono"><?= e($r['order_number']) ?><?= $r['invoice_number'] ? '<span class="d-block small text-secondary">' . e($r['invoice_number']) . '</span>' : '' ?></td>
    <td data-label="Customer"><?= e(RefundView::customer($me, $r['customer_name'])) ?></td><td data-label="Method" class="small"><?= e($r['method_name']) ?></td>
    <td data-label="Amount" class="text-end"><?= RefundView::amount($r['total_amount']) ?></td><td data-label="Refunded" class="text-end"><?= RefundView::amount($r['confirmed_amount']) ?></td>
    <td data-label="Status"><?= RefundView::status((string) $r['status']) ?></td>
</tr><?php endforeach; ?></tbody></table></div>
<?= $view->partial('partials/pagination', ['paginator' => $rows]) ?><?php endif; ?></div>
