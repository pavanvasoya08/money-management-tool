<?php
/**
 * Create (pick an order, then lines) or edit a draft return request.
 * @var array<string, mixed>|null $order @var array<int, array<string, mixed>> $lines @var array<string, mixed>|null $r @var array<int, array<string, mixed>> $items
 * @var list<array<string, mixed>> $orders @var string $q @var list<array<string, mixed>> $reasons @var list<array<string, mixed>> $warehouses
 */
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Qty;
use App\Support\ReturnView;

$me = auth_user();
$val = static fn (string $k, mixed $default = ''): string => (string) old($k, (string) ($r[$k] ?? $default));
?>
<div class="page-head"><div><h1><?= e($r !== null ? 'Edit ' . $r['return_no'] : 'New return request') ?></h1><p>A return is requested against the dispatched lines of an existing order. At most the dispatched quantity minus earlier returns can be returned.</p></div></div>
<?php if ($order === null): ?>
<form method="get" action="<?= e(route('sales.returns.create')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-6"><label class="form-label small" for="o-q">Find the order</label><input class="form-control" id="o-q" name="q" value="<?= e($q) ?>" placeholder="Order number or marketplace order ID" autofocus></div>
    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i data-lucide="search" class="icon-sm"></i>Search</button></div>
</div></form>
<div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">Orders with dispatched goods</h2></div>
<?php if ($orders === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'search', 'text' => 'No dispatched orders match. Only orders whose goods have been dispatched can be returned.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Date</th><th>Customer</th><th>Channel</th><th>Status</th><th>Returns</th><th></th></tr></thead><tbody>
<?php foreach ($orders as $o): ?><tr><td data-label="Order" class="text-mono fw-semibold"><?= e($o['order_number']) ?><?= $o['external_order_id'] ? '<span class="d-block small text-secondary">' . e($o['external_order_id']) . '</span>' : '' ?></td>
    <td data-label="Date"><?= e(format_date($o['order_date'])) ?></td><td data-label="Customer"><?= e(ReturnView::customer($me, $o['customer_name'])) ?></td>
    <td data-label="Channel" class="small"><?= e($o['platform_name'] ?? SalesOrderService::SOURCES[$o['order_source']] ?? '') ?></td><td data-label="Status"><?= \App\Support\SalesView::status((string) $o['status']) ?></td>
    <td data-label="Returns"><?= (int) $o['returns'] ?: '—' ?></td><td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(route('sales.returns.create', ['order_id' => $o['id']])) ?>">Return items</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
<?php else: ?>
<form method="post" action="<?= e($r !== null ? route('sales.returns.update', ['id' => $r['id']]) : route('sales.returns.store')) ?>" data-loading><?= csrf_field() ?>
<input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><?php if ($r === null): ?><input type="hidden" name="idempotency_key" value="<?= e(old('idempotency_key', bin2hex(random_bytes(16)))) ?>"><?php endif; ?>
<div class="card app-card mb-4"><div class="card-header">Order <span class="text-mono"><?= e($order['order_number']) ?></span> · <?= e(format_date($order['order_date'])) ?> · <?= e(ReturnView::customer($me, $order['customer_business'] ?: $order['customer_name'])) ?></div>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Product</th><th class="text-end">Ordered</th><th class="text-end">Dispatched</th><th class="text-end">Already returned</th><th class="text-end">Can return</th><th style="width:9rem">Return qty</th><th>Line reason</th><th>Line note</th></tr></thead><tbody>
<?php foreach ($lines as $oid => $l): $it = $items[$oid] ?? null; $oi = $l['item']; ?>
<tr class="<?= $l['eligible'] <= 0 ? 'text-secondary' : '' ?>"><td data-label="#"><?= (int) $oi['line_no'] ?></td><td data-label="Product"><?= e($oi['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($oi['sku'] ?? '') ?></span></td>
    <td data-label="Ordered" class="text-end"><?= e(Qty::format($l['ordered'])) ?></td><td data-label="Dispatched" class="text-end"><?= e(Qty::format($l['dispatched'])) ?></td>
    <td data-label="Already returned" class="text-end"><?= e(Qty::format($l['returned'])) ?></td><td data-label="Can return" class="text-end fw-semibold"><?= $l['window_closed'] ? '<span class="small text-danger">Window closed</span>' : e(Qty::format($l['eligible'])) ?></td>
    <td data-label="Return qty"><input class="form-control form-control-sm text-end<?= invalid("items.{$oid}.quantity") ?>" name="items[<?= (int) $oid ?>][quantity]" inputmode="decimal" aria-label="Return quantity, line <?= (int) $oi['line_no'] ?>" value="<?= e((string) old("items.{$oid}.quantity", $it ? Qty::toInput(Qty::fromDb($it['quantity'])) : '')) ?>"<?= $l['eligible'] <= 0 && $it === null ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$oid}.quantity"]) ?></td>
    <td data-label="Line reason"><select class="form-select form-select-sm" name="items[<?= (int) $oid ?>][reason_id]" aria-label="Line reason"><option value="">Same as the return</option><?php foreach ($reasons as $x): ?><option value="<?= (int) $x['id'] ?>" <?= (string) old("items.{$oid}.reason_id", (string) ($it['reason_id'] ?? '')) === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['name']) ?></option><?php endforeach; ?></select></td>
    <td data-label="Line note"><input class="form-control form-control-sm" name="items[<?= (int) $oid ?>][notes]" maxlength="500" aria-label="Line note" value="<?= e((string) old("items.{$oid}.notes", (string) ($it['notes'] ?? ''))) ?>"></td></tr>
<?php endforeach; ?></tbody></table></div><?= $view->partial('partials/field-error', ['field' => 'items']) ?></div>
<div class="card app-card mb-4"><div class="card-header">Request details</div><div class="card-body row g-3">
    <div class="col-md-4"><label class="form-label" for="r-reason">Return reason</label><select class="form-select<?= invalid('reason_id') ?>" id="r-reason" name="reason_id" required><option value="">Choose…</option><?php foreach ($reasons as $x): ?><option value="<?= (int) $x['id'] ?>" <?= $val('reason_id') === (string) $x['id'] ? 'selected' : '' ?>><?= e($x['name']) ?><?= (int) $x['requires_comment'] ? ' (explain below)' : '' ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'reason_id']) ?></div>
    <div class="col-md-4"><label class="form-label" for="r-date">Request date</label><input class="form-control<?= invalid('request_date') ?>" type="date" id="r-date" name="request_date" value="<?= e($val('request_date', BusinessDate::today())) ?>" max="<?= e(BusinessDate::today()) ?>" required><?= $view->partial('partials/field-error', ['field' => 'request_date']) ?></div>
    <div class="col-md-4"><label class="form-label" for="r-exp">Expected return date <span class="text-secondary small">(optional)</span></label><input class="form-control<?= invalid('expected_return_date') ?>" type="date" id="r-exp" name="expected_return_date" value="<?= e($val('expected_return_date')) ?>"><?= $view->partial('partials/field-error', ['field' => 'expected_return_date']) ?></div>
    <div class="col-md-4"><label class="form-label" for="r-method">Pickup method</label><select class="form-select<?= invalid('pickup_method') ?>" id="r-method" name="pickup_method"><?php foreach (SalesReturnService::PICKUP_METHODS as $k => $l): ?><option value="<?= e($k) ?>" <?= $val('pickup_method', $order['order_source'] === 'marketplace' ? 'marketplace_pickup' : 'courier_pickup') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-4"><label class="form-label" for="r-wh">Receiving warehouse</label><select class="form-select<?= invalid('warehouse_id') ?>" id="r-wh" name="warehouse_id"><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= $val('warehouse_id', (string) ($order['warehouse_id'] ?? '')) === (string) $w['id'] ? 'selected' : '' ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'warehouse_id']) ?></div>
    <div class="col-md-4"><label class="form-label" for="r-ext">Marketplace return ID <span class="text-secondary small">(optional)</span></label><input class="form-control" id="r-ext" name="external_return_id" maxlength="100" value="<?= e($val('external_return_id')) ?>"></div>
    <div class="col-12"><label class="form-label" for="r-comments">Customer comments</label><textarea class="form-control<?= invalid('customer_comments') ?>" id="r-comments" name="customer_comments" rows="3" maxlength="5000"><?= e($val('customer_comments')) ?></textarea><?= $view->partial('partials/field-error', ['field' => 'customer_comments']) ?><div class="form-text">What the customer reported. Photos can be uploaded on the return after saving.</div></div>
</div><div class="card-footer bg-white d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit" name="action" value="submit"><i data-lucide="send" class="icon-sm"></i>Submit request</button>
    <button class="btn btn-light" type="submit" name="action" value="draft"><i data-lucide="save" class="icon-sm"></i>Save as draft</button>
    <a class="btn btn-link" href="<?= e($r !== null ? route('sales.returns.show', ['id' => $r['id']]) : route('sales.returns.create')) ?>">Cancel</a>
</div></div>
</form>
<?php endif; ?>
