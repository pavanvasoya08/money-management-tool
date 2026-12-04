<?php
/** Pick the order a refund is for. @var list<array<string, mixed>> $orders @var string $q */
use App\Services\Sales\SalesOrderService;
use App\Support\RefundView;

$me = auth_user();
?>
<div class="page-head"><div><h1>New refund request</h1><p>Refunds are requested against an order: for goods accepted in an inspected return, for a paid order that was cancelled, or for an approved price adjustment on a posted invoice.</p></div></div>
<form method="get" action="<?= e(route('sales.refunds.create')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-6"><label class="form-label small" for="o-q">Find the order</label><input class="form-control" id="o-q" name="q" value="<?= e($q) ?>" placeholder="Order number or marketplace order ID" autofocus></div>
    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i data-lucide="search" class="icon-sm"></i>Search</button></div>
</div></form>
<div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">Orders that can have a refund</h2></div>
<?php if ($orders === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'search', 'text' => 'No matching orders. An order needs an inspected return, a posted invoice, or to be cancelled after payment.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Channel</th><th>Status</th><th>Payment</th><th class="text-end">Value</th><th>Inspected returns</th><th>Refunds</th><th></th></tr></thead><tbody>
<?php foreach ($orders as $o): ?><tr><td data-label="Order" class="text-mono fw-semibold"><?= e($o['order_number']) ?><?= $o['external_order_id'] ? '<span class="d-block small text-secondary">' . e($o['external_order_id']) . '</span>' : '' ?></td>
    <td data-label="Date"><?= e(format_date($o['order_date'])) ?></td><td data-label="Customer"><?= e(RefundView::customer($me, $o['customer_name'])) ?></td>
    <td data-label="Channel" class="small"><?= e($o['platform_name'] ?? SalesOrderService::SOURCES[$o['order_source']] ?? '') ?></td><td data-label="Status"><?= \App\Support\SalesView::status((string) $o['status']) ?></td>
    <td data-label="Payment" class="small"><?= e(ucfirst(str_replace('_', ' ', (string) $o['payment_status']))) ?></td><td data-label="Value" class="text-end"><?= RefundView::amount($o['grand_total']) ?></td>
    <td data-label="Inspected returns"><?= (int) $o['inspected_returns'] ?: '—' ?></td><td data-label="Refunds"><?= (int) $o['refunds'] ?: '—' ?></td>
    <td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(route('sales.refunds.create', ['order_id' => $o['id']])) ?>">Refund</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
