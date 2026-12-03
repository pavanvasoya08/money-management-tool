<?php
/**
 * Manual order form (create, edit draft, request change to a confirmed order). The browser only sends the inputs —
 * every amount, discount allocation, tax and total is recalculated on the server when saved.
 * @var array<string, mixed>|null $order @var array<string, mixed> $o @var string $mode @var list<array<string, mixed>> $lines
 * @var list<array<string, mixed>> $itemOptions @var array<string, list<array<string, mixed>>> $opt @var list<array<string, mixed>> $customers @var list<array<string, mixed>> $addresses
 */
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use App\Support\Percent;
use App\Support\SalesView;

$me = auth_user();
$v = static fn (string $k, mixed $d = ''): string => e((string) old($k, $o[$k] ?? $d));
$selv = static fn (string $k, int|string|null $x) => (string) old($k, $o[$k] ?? '') === (string) $x ? 'selected' : '';
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$marketplace = ($o['order_source'] ?? '') === 'marketplace';
$canDisc = can('sales_orders.manage_discounts');
$canPrice = can('sales_orders.override_pricing');
$canTax = can('sales_orders.override_tax');
$canWh = can('sales_orders.manage_warehouse_allocation');
$seeNames = can('sales_orders.view_customer_details');
$action = match ($mode) { 'create' => route('sales.orders.store'), 'edit' => route('sales.orders.update', ['id' => $order['id']]), default => route('sales.orders.change.store', ['id' => $order['id']]) };
$odType = (string) old('order_discount_type', $o['order_discount_type'] ?? 'none');
$odValue = old('order_discount_value', null) ?? (($o['order_discount_type'] ?? 'none') === 'percent' ? Percent::format(Percent::fromDb($o['order_discount_percent'])) : (($o['order_discount_type'] ?? 'none') === 'amount' ? Money::toDb(Money::fromDb($o['order_discount_amount'])) : ''));
$money = static fn (string $k): string => isset($o[$k]) && Money::fromDb($o[$k]) !== 0 ? Money::toDb(Money::fromDb($o[$k])) : '';
$rows = $lines !== [] ? $lines : [[]];
$lineErr = static fn (int $n, string $f): string => ($m = error_for("items.{$n}.{$f}")) !== null ? '<div class="invalid-feedback d-block">' . e($m) . '</div>' : '';
$line = function (array $l, string $n, bool $template = false) use ($itemOptions, $opt, $canDisc, $canPrice, $canTax, $canWh, $lineErr): string {
    $num = ctype_digit($n) ? (int) $n : 0;
    $lv = static fn (string $k): string => e((string) ($l[$k] ?? ''));
    $ls = static fn (string $k, int|string|null $x): string => (string) ($l[$k] ?? '') === (string) $x ? ' selected' : '';
    $name = static fn (string $k): string => "items[{$n}][{$k}]";
    ob_start(); ?>
    <div class="line-card" data-line>
        <div class="line-grid">
            <div class="lg-item"><label class="form-label small">Product / variant <span class="text-danger">*</span></label>
                <select class="form-select form-select-sm" name="<?= $name('item') ?>" data-line-item <?= $template ? '' : 'required' ?>><option value="">Choose a product…</option>
                    <?php foreach ($itemOptions as $i): ?><option value="<?= e($i['value']) ?>"<?= $ls('item', $i['value']) ?>><?= e($i['label']) ?></option><?php endforeach; ?></select><?= $lineErr($num, 'item') ?></div>
            <div class="lg-sm"><label class="form-label small">Quantity <span class="text-danger">*</span></label><input class="form-control form-control-sm" name="<?= $name('quantity') ?>" value="<?= $lv('quantity') ?>" inputmode="decimal" <?= $template ? '' : 'required' ?>><?= $lineErr($num, 'quantity') ?></div>
            <div class="lg-sm"><label class="form-label small">Unit price (₹)</label><input class="form-control form-control-sm" name="<?= $name('unit_price') ?>" value="<?= $lv('unit_price') ?>" inputmode="decimal" placeholder="Standard price"<?= $canPrice ? '' : ' readonly title="The standard selling price is used. Changing it needs the override pricing permission."' ?>><?= $lineErr($num, 'unit_price') ?></div>
            <?php if ($canDisc): ?>
            <div class="lg-sm"><label class="form-label small">Discount</label><select class="form-select form-select-sm" name="<?= $name('discount_type') ?>"><option value="none"<?= $ls('discount_type', 'none') ?>>None</option><option value="percent"<?= $ls('discount_type', 'percent') ?>>%</option><option value="amount"<?= $ls('discount_type', 'amount') ?>>₹ per line</option></select></div>
            <div class="lg-sm"><label class="form-label small">Discount value</label><input class="form-control form-control-sm" name="<?= $name('discount_value') ?>" value="<?= $lv('discount_value') ?>" inputmode="decimal"><?= $lineErr($num, 'discount') ?></div>
            <?php endif; ?>
            <?php if ($canWh): ?><div class="lg-md"><label class="form-label small">Warehouse</label><select class="form-select form-select-sm" name="<?= $name('warehouse_id') ?>"><option value="">Order warehouse</option><?php foreach ($opt['warehouses'] as $w): ?><option value="<?= (int) $w['id'] ?>"<?= $ls('warehouse_id', $w['id']) ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select><?= $lineErr($num, 'warehouse_id') ?></div><?php endif; ?>
            <?php if ($canTax): ?>
            <div class="lg-sm"><label class="form-label small">Tax override (%)</label><input class="form-control form-control-sm" name="<?= $name('tax_rate_override') ?>" value="<?= $lv('tax_rate_override') ?>" inputmode="decimal" placeholder="From tax config"><?= $lineErr($num, 'tax_rate_override') ?></div>
            <div class="lg-md"><label class="form-label small">Override reason</label><input class="form-control form-control-sm" name="<?= $name('tax_override_reason') ?>" value="<?= $lv('tax_override_reason') ?>" maxlength="255" placeholder="Only with an override"><?= $lineErr($num, 'tax_override_reason') ?></div>
            <?php endif; ?>
            <div class="lg-md"><label class="form-label small">Description</label><input class="form-control form-control-sm" name="<?= $name('description') ?>" value="<?= $lv('description') ?>" maxlength="500" placeholder="Product description"></div>
            <div class="lg-remove"><button class="btn btn-icon btn-sm" type="button" data-line-remove aria-label="Remove line" title="Remove line"><i data-lucide="trash-2" class="icon-sm"></i></button></div>
        </div>
    </div>
    <?php return (string) ob_get_clean();
};
?>
<div class="page-head"><div><h1><?= e($title) ?></h1>
    <p><?= $mode === 'change' ? 'The change is checked and priced now and applied after the modification approval: reservations are released and made again for the new lines.' : 'Choose the customer, where the order is supplied from and the items. Prices, discounts, tax (from the product tax configuration) and totals are calculated by the server.' ?></p></div></div>
<?php if ($mode === 'change' && $marketplace): ?><div class="alert alert-info small"><i data-lucide="info" class="icon-sm"></i> This is a marketplace order. A change marks it as corrected in the ERP, so later marketplace updates are only recorded and never overwrite it.</div><?php endif; ?>
<form method="post" action="<?= e($action) ?>" data-loading><?= csrf_field() ?>
    <?php if ($order !== null): ?><input type="hidden" name="version" value="<?= (int) $order['version'] ?>"><?php endif; ?>
    <div class="card app-card mb-4"><div class="card-header">Order</div><div class="card-body row g-3">
        <?php if ($marketplace): ?>
            <div class="col-md-4"><span class="form-label d-block">Source</span><span class="form-control-plaintext"><?= e(($order['platform_name'] ?? 'Marketplace') . ' · ' . ($order['account_name'] ?? '')) ?></span></div>
            <div class="col-md-4"><span class="form-label d-block">External order ID</span><span class="form-control-plaintext text-mono"><?= e($order['external_order_id'] ?? '—') ?></span></div>
        <?php else: ?>
        <div class="col-md-4"><label class="form-label" for="order_source">Source <span class="text-danger">*</span></label><select class="form-select<?= invalid('order_source') ?>" id="order_source" name="order_source">
            <?php foreach (SalesOrderService::SOURCES as $k => $l): if ($k === 'marketplace') { continue; } ?><option value="<?= e($k) ?>" <?= $selv('order_source', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $err('order_source') ?>
            <div class="form-text">Marketplace orders arrive through Order imports.</div></div>
        <div class="col-md-4"><label class="form-label" for="seller_account_id">Seller account / channel</label><select class="form-select<?= invalid('seller_account_id') ?>" id="seller_account_id" name="seller_account_id"><option value="">None (direct sale)</option>
            <?php foreach ($opt['accounts'] as $a): ?><option value="<?= (int) $a['id'] ?>" <?= $selv('seller_account_id', $a['id']) ?>><?= e($a['platform_name'] . ' · ' . $a['name']) ?></option><?php endforeach; ?></select><?= $err('seller_account_id') ?>
            <div class="form-text">Its default GST registration and warehouse are used when you leave those empty.</div></div>
        <div class="col-md-4"><label class="form-label" for="external_order_id">External / reference no.</label><input class="form-control<?= invalid('external_order_id') ?>" id="external_order_id" name="external_order_id" value="<?= $v('external_order_id') ?>" maxlength="100" placeholder="e.g. customer PO or website order no."><?= $err('external_order_id') ?></div>
        <?php endif; ?>
        <div class="col-md-6"><label class="form-label" for="customer_id">Customer <span class="text-danger">*</span></label>
            <select class="form-select<?= invalid('customer_id') ?>" id="customer_id" name="customer_id" data-sales-customer data-address-url="<?= e(route('sales.customers.addresses', ['id' => '__ID__'])) ?>"><option value="">Choose the customer…</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $selv('customer_id', $c['id']) ?>><?= e(($seeNames ? $c['name'] . ($c['business_name'] ? ' — ' . $c['business_name'] : '') . ' ' : '') . '(' . $c['customer_code'] . ')') ?></option><?php endforeach; ?></select><?= $err('customer_id') ?>
            <?php if (can('sales_orders.manage_customers')): ?><div class="form-text"><a href="<?= e(route('sales.customers.create')) ?>" target="_blank" rel="noopener">Add a new customer</a> (opens in a new tab), then reload this page.</div><?php endif; ?></div>
        <div class="col-md-3"><label class="form-label" for="billing_address_id">Billing address</label><select class="form-select<?= invalid('billing_address_id') ?>" id="billing_address_id" name="billing_address_id" data-sales-address="billing"><option value="">Default billing address</option>
            <?php foreach ($addresses as $a): if ($a['address_type'] !== 'billing') { continue; } ?><option value="<?= (int) $a['id'] ?>" <?= $selv('billing_address_id', $a['id']) ?>><?= e(SalesView::address($me, (string) json_encode($a))) ?></option><?php endforeach; ?></select><?= $err('billing_address_id') ?></div>
        <div class="col-md-3"><label class="form-label" for="shipping_address_id">Shipping address</label><select class="form-select<?= invalid('shipping_address_id') ?>" id="shipping_address_id" name="shipping_address_id" data-sales-address="shipping"><option value="">Default shipping address</option>
            <?php foreach ($addresses as $a): if ($a['address_type'] !== 'shipping') { continue; } ?><option value="<?= (int) $a['id'] ?>" <?= $selv('shipping_address_id', $a['id']) ?>><?= e(SalesView::address($me, (string) json_encode($a))) ?></option><?php endforeach; ?></select><?= $err('shipping_address_id') ?>
            <div class="form-text">Its state is the place of supply (CGST + SGST or IGST).</div></div>
        <div class="col-md-4"><label class="form-label" for="gst_registration_id">Supplied from GSTIN</label><select class="form-select<?= invalid('gst_registration_id') ?>" id="gst_registration_id" name="gst_registration_id"><option value="">From the seller account / choose…</option>
            <?php foreach ($opt['gsts'] as $g): ?><option value="<?= (int) $g['id'] ?>" <?= $selv('gst_registration_id', $g['id']) ?>><?= e($g['gstin'] . ' · ' . ($g['trade_name'] ?: $g['legal_name']) . ($g['state_name'] ? ' (' . $g['state_name'] . ')' : '')) ?></option><?php endforeach; ?></select><?= $err('gst_registration_id') ?></div>
        <div class="col-md-4"><label class="form-label" for="business_activity_id">Business activity</label><select class="form-select<?= invalid('business_activity_id') ?>" id="business_activity_id" name="business_activity_id"><option value="">—</option>
            <?php foreach ($opt['activities'] as $a): ?><option value="<?= (int) $a['id'] ?>" <?= $selv('business_activity_id', $a['id']) ?>><?= e($a['name']) ?></option><?php endforeach; ?></select><?= $err('business_activity_id') ?></div>
        <div class="col-md-4"><label class="form-label" for="warehouse_id">Warehouse</label><select class="form-select<?= invalid('warehouse_id') ?>" id="warehouse_id" name="warehouse_id"><option value="">From the seller account / choose…</option>
            <?php foreach ($opt['warehouses'] as $w): ?><option value="<?= (int) $w['id'] ?>" <?= $selv('warehouse_id', $w['id']) ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select><?= $err('warehouse_id') ?></div>
        <div class="col-6 col-md-3"><label class="form-label" for="order_date">Order date <span class="text-danger">*</span></label><input class="form-control<?= invalid('order_date') ?>" type="date" id="order_date" name="order_date" value="<?= $v('order_date') ?>" required><?= $err('order_date') ?></div>
        <div class="col-6 col-md-3"><label class="form-label" for="requested_delivery_date">Requested delivery</label><input class="form-control<?= invalid('requested_delivery_date') ?>" type="date" id="requested_delivery_date" name="requested_delivery_date" value="<?= $v('requested_delivery_date') ?>"><?= $err('requested_delivery_date') ?></div>
        <div class="col-6 col-md-2"><label class="form-label" for="currency">Currency</label><input class="form-control text-uppercase<?= invalid('currency') ?>" id="currency" name="currency" value="<?= $v('currency', 'INR') ?>" maxlength="3"><?= $err('currency') ?></div>
    </div></div>

    <div class="card app-card mb-4"><div class="card-header">Items</div><div class="card-body">
        <?php if (($m = error_for('items')) !== null): ?><div class="alert alert-danger small py-2"><?= e($m) ?></div><?php endif; ?>
        <div class="lines" data-lines data-next="<?= count($rows) + 1 ?>"><?php foreach (array_values($rows) as $k => $l): ?><?= $line($l, (string) ($k + 1)) ?><?php endforeach; ?></div>
        <template data-line-template><?= $line([], '__N__', true) ?></template>
        <button class="btn btn-sm btn-light mt-2" type="button" data-line-add><i data-lucide="plus" class="icon-sm"></i>Add item</button>
        <p class="form-text mb-0 mt-3">Leave the price empty to use the product's standard selling price. Quantities are in the product's unit. Discounts above <?= e($maxDiscount) ?>% need approval before the order can be confirmed.<?= $canDisc ? '' : ' You cannot give discounts (manage discounts permission).' ?></p>
    </div></div>

    <div class="card app-card mb-4"><div class="card-header">Order discount and charges</div><div class="card-body row g-3">
        <?php if ($canDisc): ?>
        <div class="col-6 col-md-3"><label class="form-label" for="order_discount_type">Order discount</label><select class="form-select" id="order_discount_type" name="order_discount_type"><option value="none" <?= $odType === 'none' ? 'selected' : '' ?>>None</option><option value="percent" <?= $odType === 'percent' ? 'selected' : '' ?>>Percent</option><option value="amount" <?= $odType === 'amount' ? 'selected' : '' ?>>Fixed amount (₹)</option></select></div>
        <div class="col-6 col-md-3"><label class="form-label" for="order_discount_value">Discount value</label><input class="form-control<?= invalid('order_discount_value') ?>" id="order_discount_value" name="order_discount_value" value="<?= e((string) $odValue) ?>" inputmode="decimal"><?= $err('order_discount_value') ?>
            <div class="form-text">Shared over the items by their value, before tax.</div></div>
        <?php endif; ?>
        <div class="col-6 col-md-2"><label class="form-label" for="shipping_charges">Shipping (₹)</label><input class="form-control<?= invalid('shipping_charges') ?>" id="shipping_charges" name="shipping_charges" value="<?= e((string) old('shipping_charges', $money('shipping_charges'))) ?>" inputmode="decimal"><?= $err('shipping_charges') ?></div>
        <div class="col-6 col-md-2"><label class="form-label" for="other_charges">Other charges (₹)</label><input class="form-control<?= invalid('other_charges') ?>" id="other_charges" name="other_charges" value="<?= e((string) old('other_charges', $money('other_charges'))) ?>" inputmode="decimal"><?= $err('other_charges') ?></div>
        <div class="col-md-2"><label class="form-label" for="other_charges_label">Charge label</label><input class="form-control" id="other_charges_label" name="other_charges_label" value="<?= $v('other_charges_label') ?>" maxlength="100" placeholder="e.g. Packing"></div>
        <div class="col-12"><p class="form-text mb-0">Shipping and other charges are added without tax in Phase 9A. The order's charges go onto its first invoice; GST compliance checks are Phase 13.</p></div>
    </div></div>

    <div class="card app-card mb-4"><div class="card-header">Notes</div><div class="card-body row g-3">
        <div class="col-md-6"><label class="form-label" for="customer_notes">Customer notes</label><textarea class="form-control" id="customer_notes" name="customer_notes" rows="2" maxlength="5000"><?= $v('customer_notes') ?></textarea></div>
        <div class="col-md-6"><label class="form-label" for="internal_notes">Internal notes</label><textarea class="form-control" id="internal_notes" name="internal_notes" rows="2" maxlength="5000"><?= $v('internal_notes') ?></textarea></div>
        <?php if ($mode === 'change'): ?><div class="col-12"><label class="form-label" for="change_reason">Why is the confirmed order changed? <span class="text-danger">*</span></label><input class="form-control<?= invalid('change_reason') ?>" id="change_reason" name="change_reason" value="<?= e((string) old('change_reason', '')) ?>" maxlength="255" required><?= $err('change_reason') ?></div><?php endif; ?>
    </div></div>

    <div class="form-actions"><a class="btn btn-light" href="<?= e($order !== null ? route('sales.orders.show', ['id' => $order['id']]) : route('sales.orders.index')) ?>">Cancel</a>
        <button class="btn btn-primary" type="submit"><i data-lucide="<?= $mode === 'change' ? 'send' : 'save' ?>" class="icon-sm"></i><?= $mode === 'change' ? 'Send change for approval' : 'Save draft' ?></button></div>
</form>
