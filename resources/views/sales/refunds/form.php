<?php
/**
 * Create or edit a refund request. Quantities (or, for adjustments, amounts) are entered; every amount is computed and
 * checked on the server from the invoice lines and the refundable balance.
 * @var array<string, mixed> $order @var string $type @var list<array<string, mixed>> $returns @var array<string, mixed>|null $return @var array<string, mixed>|null $el
 * @var string|null $error @var array<string, mixed>|null $r @var array<int|string, array<string, mixed>> $saved @var list<array<string, mixed>> $notes @var int|null $noteId
 * @var list<array<string, mixed>> $invoices @var list<array<string, mixed>> $methods
 */
use App\Services\Sales\Refunds\SalesRefundService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;
use App\Support\RefundView;

$me = auth_user();
$val = static fn (string $k, mixed $default = ''): string => (string) old($k, (string) ($r[$k] ?? $default));
$base = ['order_id' => $order['id']];
$types = array_filter(SalesRefundService::TYPES, static fn ($k) => $k !== 'adjustment' || can('sales_refunds.adjust_other'), ARRAY_FILTER_USE_KEY);
$bal = $el['balance'] ?? null;
?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p>Order <span class="text-mono"><?= e($order['order_number']) ?></span> · <?= e(RefundView::customer($me, $order['customer_business'] ?: $order['customer_name'])) ?>
    · payment <?= e(str_replace('_', ' ', (string) $order['payment_status'])) ?>. Enter quantities or amounts only — the refund amount and its tax are calculated from the invoice and can never exceed what is still refundable.</p></div></div>
<?php if ($r === null): ?>
<ul class="nav app-tabs mb-3"><?php foreach ($types as $k => $l): ?><li class="nav-item"><a class="nav-link <?= $type === $k ? 'active' : '' ?>" href="<?= e(route('sales.refunds.create', $base + ['type' => $k])) ?>"><?= e($l) ?></a></li><?php endforeach; ?></ul>
<?php endif; ?>
<?php if ($error !== null): ?><div class="alert alert-danger small"><?= e($error) ?></div><?php endif; ?>
<?php if ($type === 'return' && $returns === []): ?><div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> This order has no inspected return. Goods can be refunded only after they were received and accepted in an inspection — a return request alone is not refundable.</div><?php endif; ?>
<?php if ($type === 'cancellation' && $order['status'] !== 'cancelled'): ?><div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> Cancellation refunds are for paid orders that were cancelled. This order is <?= e(str_replace('_', ' ', (string) $order['status'])) ?>.</div><?php endif; ?>
<?php if ($el !== null && !($type === 'return' && $returns === [])): ?>
<form method="get" action="<?= e(route('sales.refunds.create')) ?>" class="card app-card filter-card mb-3 d-print-none"><div class="card-body row g-2 align-items-end"><input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><input type="hidden" name="type" value="<?= e($type) ?>">
    <?php if ($type === 'return'): ?><div class="col-md-3"><label class="form-label small" for="p-ret">Return</label><select class="form-select form-select-sm" id="p-ret" name="return_id" <?= $r !== null ? 'disabled' : '' ?>><?php foreach ($returns as $x): ?><option value="<?= (int) $x['id'] ?>" <?= (int) ($return['id'] ?? 0) === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['return_no'] . ' · ' . str_replace('_', ' ', $x['status'])) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <?php if ($invoices !== []): ?><div class="col-md-3"><label class="form-label small" for="p-inv">Invoice</label><select class="form-select form-select-sm" id="p-inv" name="invoice_id" <?= $r !== null ? 'disabled' : '' ?>><?php foreach ($invoices as $x): ?><option value="<?= (int) $x['id'] ?>" <?= (int) ($el['basis']['invoice']['id'] ?? 0) === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['invoice_number'] . ' · ' . Money::format(Money::fromDb($x['grand_total']))) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <?php if ($notes !== []): ?><div class="col-md-3"><label class="form-label small" for="p-cn">Pays out credit note</label><select class="form-select form-select-sm" id="p-cn" name="credit_note_id" <?= $r !== null ? 'disabled' : '' ?>><option value="">None</option><?php foreach ($notes as $x): ?><option value="<?= (int) $x['id'] ?>" <?= $noteId === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['note_number'] . ' · ' . Money::format(Money::fromDb($x['grand_total']))) ?></option><?php endforeach; ?></select></div><?php endif; ?>
    <?php if ($r === null && ($type === 'return' || $invoices !== [] || $notes !== [])): ?><div class="col-md-2"><button class="btn btn-sm btn-light w-100" type="submit">Show lines</button></div><?php endif; ?>
</div></form>
<div class="card app-card mb-3"><div class="card-body"><dl class="detail-grid mb-0">
    <div><dt><?= $el['basis']['type'] === 'invoice' ? 'Invoice ' . e($el['basis']['invoice']['invoice_number']) : 'Order value (not invoiced)' ?></dt><dd><?= RefundView::money($bal['grand_total']) ?></dd></div>
    <div><dt>Posted debit notes</dt><dd><?= RefundView::money($bal['debit_notes']) ?></dd></div>
    <div><dt>Already refunded / requested</dt><dd><?= RefundView::money($bal['refunded']) ?></dd></div>
    <div><dt>Credit notes settled otherwise</dt><dd><?= RefundView::money($bal['credit_notes']) ?></dd></div>
    <div><dt>Refundable balance</dt><dd class="fw-semibold"><?= RefundView::money($bal['balance']) ?></dd></div>
</dl></div></div>
<form method="post" action="<?= e($r !== null ? route('sales.refunds.update', ['id' => $r['id']]) : route('sales.refunds.store')) ?>" data-loading><?= csrf_field() ?>
<input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><input type="hidden" name="refund_type" value="<?= e($type) ?>">
<?php if ($r === null): ?><input type="hidden" name="idempotency_key" value="<?= e(old('idempotency_key', bin2hex(random_bytes(16)))) ?>"><input type="hidden" name="return_id" value="<?= (int) ($return['id'] ?? 0) ?>">
<input type="hidden" name="invoice_id" value="<?= (int) ($el['basis']['invoice']['id'] ?? 0) ?>"><input type="hidden" name="credit_note_id" value="<?= (int) $noteId ?>"><?php else: ?>
<input type="hidden" name="return_id" value="<?= (int) $r['return_id'] ?>"><input type="hidden" name="invoice_id" value="<?= (int) $r['invoice_id'] ?>"><input type="hidden" name="credit_note_id" value="<?= (int) $r['credit_note_id'] ?>"><?php endif; ?>
<div class="card app-card mb-4"><div class="card-header"><?= e(SalesRefundService::TYPES[$type]) ?></div>
<div class="table-responsive"><table class="table app-table mb-0 table-stack">
<?php if ($type === 'return'): ?>
<thead><tr><th>#</th><th>Product</th><th class="text-end">Accepted</th><th class="text-end">Already refunded</th><th class="text-end">Refundable</th><th class="text-end">Value per unit</th><th style="width:9rem">Refund qty</th></tr></thead><tbody>
<?php foreach ($el['return_lines'] as $riId => $l): $ri = $l['return_item']; $s = $saved[$riId] ?? null; $unit = $l['line'] !== null && $l['line']['qty'] > 0 ? (int) round($l['line']['total'] * Qty::SCALE / $l['line']['qty']) : 0; ?>
<tr class="<?= $l['refundable'] <= 0 && $s === null ? 'text-secondary' : '' ?>"><td data-label="#"><?= (int) $ri['line_no'] ?></td><td data-label="Product"><?= e($ri['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($ri['sku'] ?? '') ?></span></td>
    <td data-label="Accepted" class="text-end"><?= e(Qty::format($l['accepted'])) ?></td><td data-label="Already refunded" class="text-end"><?= e(Qty::format($l['refunded'])) ?></td>
    <td data-label="Refundable" class="text-end fw-semibold"><?= e(Qty::format($l['refundable'])) ?></td><td data-label="Value per unit" class="text-end small"><?= RefundView::money($unit) ?> <span class="text-secondary">incl. tax</span></td>
    <td data-label="Refund qty"><input class="form-control form-control-sm text-end<?= invalid("items.{$riId}.quantity") ?>" name="items[<?= (int) $riId ?>][quantity]" inputmode="decimal" aria-label="Refund quantity, return line <?= (int) $ri['line_no'] ?>" value="<?= e((string) old("items.{$riId}.quantity", $s ? Qty::toInput(Qty::fromDb($s['quantity'])) : '')) ?>"<?= $l['refundable'] <= 0 && $s === null ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$riId}.quantity"]) ?></td></tr>
<?php endforeach; ?></tbody>
<?php else: ?>
<thead><tr><th>#</th><th>Product</th><th class="text-end">Line qty</th><th class="text-end">Line value</th><th class="text-end">Already refunded</th><th class="text-end"><?= $type === 'cancellation' ? 'Refundable qty' : 'Value left' ?></th><th style="width:10rem"><?= $type === 'cancellation' ? 'Refund qty' : 'Amount incl. tax' ?></th></tr></thead><tbody>
<?php foreach ($el['lines'] as $oid => $l): $s = $saved[$oid] ?? null; $left = $type === 'cancellation' ? $l['cancel_qty_left'] : $l['value_left']; $field = $type === 'cancellation' ? 'quantity' : 'amount'; ?>
<tr class="<?= $left <= 0 && $s === null ? 'text-secondary' : '' ?>"><td data-label="#"><?= (int) $l['line_no'] ?></td><td data-label="Product"><?= e($l['description']) ?></td>
    <td data-label="Line qty" class="text-end"><?= e(Qty::format($l['qty'])) ?></td><td data-label="Line value" class="text-end"><?= RefundView::money($l['total']) ?></td><td data-label="Already refunded" class="text-end"><?= RefundView::money($l['refunded_amount']) ?></td>
    <td data-label="Left" class="text-end fw-semibold"><?= $type === 'cancellation' ? e(Qty::format($left)) : RefundView::money($left) ?></td>
    <td data-label="Refund"><input class="form-control form-control-sm text-end<?= invalid("items.{$oid}.{$field}") ?>" name="items[<?= (int) $oid ?>][<?= $field ?>]" inputmode="decimal" aria-label="Refund <?= $field ?>, line <?= (int) $l['line_no'] ?>"
        value="<?= e((string) old("items.{$oid}.{$field}", $s ? ($type === 'cancellation' ? Qty::toInput(Qty::fromDb($s['quantity'])) : Money::toDb(Money::fromDb($s['amount']))) : '')) ?>"<?= $left <= 0 && $s === null ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$oid}.{$field}"]) ?></td></tr>
<?php endforeach; ?></tbody>
<?php endif; ?>
</table></div><?= $view->partial('partials/field-error', ['field' => 'items']) ?>
<div class="card-body border-top row g-3">
    <div class="col-md-4"><label class="form-label" for="r-ship">Shipping &amp; other charges to refund <span class="text-secondary small">(up to <?= RefundView::money($el['charges_left']) ?>)</span></label>
        <input class="form-control<?= invalid('shipping_amount') ?>" id="r-ship" name="shipping_amount" inputmode="decimal" value="<?= e((string) old('shipping_amount', isset($saved['shipping']) ? Money::toDb(Money::fromDb($saved['shipping']['amount'])) : '')) ?>"<?= $el['charges_left'] <= 0 && !isset($saved['shipping']) ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => 'shipping_amount']) ?></div>
</div></div>
<div class="card app-card mb-4"><div class="card-header">Request details</div><div class="card-body row g-3">
    <div class="col-md-6"><label class="form-label" for="r-reason">Reason</label><input class="form-control<?= invalid('reason') ?>" id="r-reason" name="reason" maxlength="500" required value="<?= e($val('reason')) ?>"><?= $view->partial('partials/field-error', ['field' => 'reason']) ?></div>
    <div class="col-md-3"><label class="form-label" for="r-date">Request date</label><input class="form-control<?= invalid('request_date') ?>" type="date" id="r-date" name="request_date" value="<?= e($val('request_date', BusinessDate::today())) ?>" max="<?= e(BusinessDate::today()) ?>" required><?= $view->partial('partials/field-error', ['field' => 'request_date']) ?></div>
    <div class="col-md-3"><label class="form-label" for="r-opm">Original payment method <span class="text-secondary small">(as paid)</span></label><input class="form-control" id="r-opm" name="original_payment_method" maxlength="60" placeholder="e.g. UPI, card via gateway, marketplace" value="<?= e($val('original_payment_method')) ?>"></div>
    <div class="col-md-4"><label class="form-label" for="r-method">Refund to the customer by</label><select class="form-select<?= invalid('requested_method_id') ?>" id="r-method" name="requested_method_id" required><?php foreach ($methods as $m): if ($m['kind'] === 'cash' && !can('sales_refunds.refund_cash')) { continue; } ?><option value="<?= (int) $m['id'] ?>" <?= $val('requested_method_id', $order['order_source'] === 'marketplace' && $m['kind'] === 'marketplace' ? (string) $m['id'] : '') === (string) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'requested_method_id']) ?></div>
    <div class="col-md-8"><label class="form-label" for="r-notes">Notes <span class="text-secondary small">(optional)</span></label><input class="form-control" id="r-notes" name="notes" maxlength="2000" value="<?= e($val('notes')) ?>"></div>
    <p class="small text-secondary mb-0 col-12"><i data-lucide="shield-check" class="icon-sm"></i> Never enter card numbers, banking passwords, PINs or OTPs. Customer bank details are not needed here — the payment is recorded after the money has been sent.</p>
</div><div class="card-footer bg-white d-flex flex-wrap gap-2">
    <button class="btn btn-primary" type="submit" name="action" value="submit"><i data-lucide="send" class="icon-sm"></i>Submit for approval</button>
    <button class="btn btn-light" type="submit" name="action" value="draft"><i data-lucide="save" class="icon-sm"></i>Save as draft</button>
    <a class="btn btn-link" href="<?= e($r !== null ? route('sales.refunds.show', ['id' => $r['id']]) : route('sales.refunds.create')) ?>">Cancel</a>
</div></div>
</form>
<?php endif; ?>
