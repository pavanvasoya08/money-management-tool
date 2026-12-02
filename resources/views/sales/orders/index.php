<?php
/** @var \App\Core\Paginator $rows @var array<string, mixed> $f */
use App\Services\Sales\SalesOrderService;
use App\Support\Qty;
use App\Support\SalesView;

$me = auth_user();
?>
<div class="page-head">
    <div><h1>Sales orders</h1><p>Every order — manual, marketplace, website and offline. Totals are calculated by the server from the items, discounts, tax configuration and charges.</p></div>
    <div class="page-actions">
        <?php if (can('sales_orders.export')): ?><a class="btn btn-light" href="<?= e(route('sales.orders.export', array_filter($f))) ?>"><i data-lucide="download" class="icon-sm"></i>Export CSV</a><?php endif; ?>
        <?php if (can('sales_orders.create')): ?><a class="btn btn-primary" href="<?= e(route('sales.orders.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>New order</a><?php endif; ?>
    </div>
</div>
<?= $view->partial('sales/_filters', ['f' => $f, 'opt' => $opt, 'customers' => $customers, 'action' => route('sales.orders.index'), 'search' => true]) ?>
<div class="card app-card list-card">
    <?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'receipt', 'text' => array_filter($f) !== [] ? 'No orders match the filters.' : 'No orders yet. Create a manual order or import marketplace orders.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Order</th><th>Date</th><th>Channel</th><th>Customer</th><th class="text-end">Items</th><th>Status</th><th>Payment</th><th>Fulfillment</th><th class="text-end">Total</th></tr></thead>
        <tbody><?php foreach ($rows->items as $r): ?><tr>
            <td data-label="Order"><a class="fw-semibold text-mono" href="<?= e(route('sales.orders.show', ['id' => $r['id']])) ?>"><?= e($r['order_number']) ?></a><?php if ($r['external_order_id']): ?><span class="d-block small text-mono text-secondary" title="External order ID"><?= e($r['external_order_id']) ?></span><?php endif; ?>
                <?php if ($r['tax_status'] === 'review_required'): ?><span class="d-block"><?= SalesView::pill('review_required', 'Tax review') ?></span><?php endif; ?></td>
            <td data-label="Date"><?= e(format_date($r['order_date'])) ?></td>
            <td data-label="Channel"><?= e($r['platform_name'] ?? SalesOrderService::SOURCES[$r['order_source']]) ?><?php if ($r['account_name']): ?><span class="d-block small text-secondary"><?= e($r['account_name']) ?></span><?php endif; ?></td>
            <td data-label="Customer"><?= e(SalesView::customer($me, 'customer_name', $r['customer_name']) ?: '—') ?><?php if (($ph = SalesView::customer($me, 'customer_phone', $r['customer_phone'])) !== ''): ?><span class="d-block small text-secondary"><?= e($ph) ?></span><?php endif; ?></td>
            <td data-label="Items" class="text-end"><?= (int) $r['item_count'] ?><span class="d-block small text-secondary"><?= e(Qty::format(Qty::fromDb($r['total_quantity']))) ?> qty</span></td>
            <td data-label="Status"><?= SalesView::status((string) $r['status']) ?></td>
            <td data-label="Payment"><?= SalesView::payment((string) $r['payment_status']) ?></td>
            <td data-label="Fulfillment"><?= SalesView::fulfillment((string) $r['fulfillment_status']) ?></td>
            <td data-label="Total" class="text-end fw-semibold"><?= SalesView::amount($me, $r['grand_total'], (string) $r['currency']) ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?= $view->partial('partials/pagination', ['paginator' => $rows]) ?>
    <?php endif; ?>
</div>
