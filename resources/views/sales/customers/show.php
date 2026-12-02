<?php
/** @var array<string, mixed> $c @var list<array<string, mixed>> $addresses @var list<array<string, mixed>> $orders @var list<array<string, mixed>> $duplicates @var array<int, string> $mergeTargets */
use App\Services\Sales\CustomerService;
use App\Support\SalesView;

$me = auth_user();
$manage = can('sales_orders.manage_customers') && $c['status'] !== 'merged';
$field = static fn (string $f, mixed $v): string => SalesView::customer($me, $f, $v);
?>
<div class="row g-4">
    <div class="col-xl-4 col-xxl-3">
        <div class="card app-card profile-card">
            <?php if ($manage): ?><div class="corner-action"><a class="btn btn-icon" href="<?= e(route('sales.customers.edit', ['id' => $c['id']])) ?>" aria-label="Edit customer" title="Edit customer"><i data-lucide="pencil" class="icon-sm"></i></a></div><?php endif; ?>
            <div class="profile-top"><span class="avatar avatar-xl tone-blue" aria-hidden="true"><i data-lucide="user-round"></i></span>
                <div class="min-w-0"><h1 class="product-title"><?= e($field('customer_name', $c['name'])) ?></h1><div class="sub"><?= SalesView::pill((string) $c['status']) ?></div></div></div>
            <dl class="detail-stack">
                <div><dt>Code</dt><dd class="text-mono"><?= e($c['customer_code']) ?></dd></div>
                <div><dt>Type</dt><dd><?= e(CustomerService::TYPES[$c['customer_type']] ?? $c['customer_type']) ?><?= $c['platform_name'] ? ' · ' . e($c['platform_name']) : '' ?></dd></div>
                <?php if ($c['business_name']): ?><div><dt>Business</dt><dd><?= e($c['business_name']) ?></dd></div><?php endif; ?>
                <?php if (($x = $field('customer_gstin', $c['gstin'])) !== ''): ?><div><dt>GSTIN</dt><dd class="text-mono"><?= e($x) ?></dd></div><?php endif; ?>
                <div><dt>Mobile</dt><dd><?= e($field('customer_phone', $c['mobile']) ?: '—') ?></dd></div>
                <div><dt>E-mail</dt><dd><?= e($field('customer_email', $c['email']) ?: '—') ?></dd></div>
                <div><dt>Orders</dt><dd><?= (int) $c['order_count'] ?></dd></div>
                <?php if ($c['status'] === 'merged'): ?><div><dt>Merged into</dt><dd><a href="<?= e(route('sales.customers.show', ['id' => $c['merged_into_id']])) ?>"><?= e($c['merged_into_code']) ?></a></dd></div><?php endif; ?>
                <div><dt>Added</dt><dd class="small"><?= e(format_datetime($c['created_at'])) ?><?= $c['created_by_name'] ? ' · ' . e($c['created_by_name']) : '' ?></dd></div>
            </dl>
            <div class="profile-actions">
                <?php if (can('sales_orders.create') && $c['status'] === 'active'): ?><a class="btn btn-primary w-100" href="<?= e(route('sales.orders.create', ['customer' => $c['id']])) ?>"><i data-lucide="plus"></i>New order</a><?php endif; ?>
                <?php if ($manage && $mergeTargets !== []): ?>
                    <details class="inline-edit w-100"><summary class="btn btn-light w-100"><i data-lucide="merge"></i>Merge into another customer</summary>
                        <form method="post" action="<?= e(route('sales.customers.merge', ['id' => $c['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                            <p class="small text-secondary mb-2">This customer's orders and addresses move to the chosen customer and this one becomes "merged". Orders keep the addresses they were placed with.</p>
                            <select class="form-select form-select-sm mb-2" name="target_id" required aria-label="Keep customer"><option value="">Keep customer…</option><?php foreach ($mergeTargets as $tid => $label): ?><option value="<?= (int) $tid ?>"><?= e($label) ?></option><?php endforeach; ?></select>
                            <div class="form-check small mb-2"><input class="form-check-input" type="checkbox" id="mg-ok" name="confirm" value="1" required><label class="form-check-label" for="mg-ok">I checked these are the same customer</label></div><?= $view->partial('partials/field-error', ['field' => 'confirm']) ?>
                            <button class="btn btn-sm btn-outline-secondary w-100" type="submit">Merge</button></form></details>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-8 col-xxl-9 min-w-0">
        <?php if ($duplicates !== []): ?><div class="alert alert-warning small"><i data-lucide="copy" class="icon-sm"></i> Possible duplicates: <?php foreach ($duplicates as $k => $d): ?><?= $k ? ', ' : '' ?><a href="<?= e(route('sales.customers.show', ['id' => $d['id']])) ?>"><?= e($d['customer_code']) ?></a><?php endforeach; ?>. Merge them only after checking.</div><?php endif; ?>
        <?php if ($c['notes']): ?><div class="card app-card mb-4"><div class="card-body small"><?= nl2br(e($c['notes'])) ?></div></div><?php endif; ?>
        <div class="card app-card mb-4"><div class="card-header">Addresses</div><div class="card-body">
            <?php if ($addresses === []): ?><p class="small text-secondary">No addresses yet.</p><?php else: ?><div class="row g-3 mb-3"><?php foreach ($addresses as $a): ?>
                <div class="col-md-6"><div class="border rounded p-3 h-100<?= $a['status'] !== 'active' ? ' opacity-50' : '' ?>"><div class="small fw-semibold"><?= e(ucfirst($a['address_type'])) ?><?= $a['label'] ? ' · ' . e($a['label']) : '' ?><?= (int) $a['is_default'] ? ' ' . SalesView::pill('active', 'Default') : '' ?></div>
                    <div class="small"><?= e(SalesView::address($me, (string) json_encode($a))) ?></div></div></div><?php endforeach; ?></div><?php endif; ?>
            <?php if ($manage): ?><details class="inline-edit"><summary class="btn btn-sm btn-light"><i data-lucide="plus" class="icon-sm"></i>Add address</summary>
                <form method="post" action="<?= e(route('sales.customers.address', ['id' => $c['id']])) ?>" class="inline-edit-body row g-2"><?= csrf_field() ?>
                    <div class="col-md-3"><select class="form-select form-select-sm" name="address_type" aria-label="Type"><option value="shipping">Shipping</option><option value="billing">Billing</option></select></div>
                    <div class="col-md-3"><input class="form-control form-control-sm" name="label" maxlength="60" placeholder="Label (e.g. Office)" aria-label="Label"></div>
                    <div class="col-md-3"><input class="form-control form-control-sm" name="contact_name" maxlength="150" placeholder="Contact name" aria-label="Contact name"></div>
                    <div class="col-md-3"><input class="form-control form-control-sm" name="phone" maxlength="20" placeholder="Phone" aria-label="Phone"></div>
                    <div class="col-md-6"><input class="form-control form-control-sm<?= invalid('line1') ?>" name="line1" maxlength="200" placeholder="Address line" aria-label="Address line"><?= $view->partial('partials/field-error', ['field' => 'line1']) ?></div>
                    <div class="col-md-6"><input class="form-control form-control-sm" name="line2" maxlength="200" placeholder="Area / landmark" aria-label="Area"></div>
                    <div class="col-md-4"><input class="form-control form-control-sm" name="city" maxlength="100" placeholder="City" aria-label="City"></div>
                    <div class="col-md-4"><select class="form-select form-select-sm" name="state_id" aria-label="State"><option value="">State / UT…</option><?php foreach ($states as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
                    <div class="col-md-2"><input class="form-control form-control-sm<?= invalid('pin_code') ?>" name="pin_code" maxlength="10" placeholder="PIN" aria-label="PIN code"><?= $view->partial('partials/field-error', ['field' => 'pin_code']) ?></div>
                    <div class="col-md-2"><div class="form-check"><input class="form-check-input" type="checkbox" id="ad-def" name="is_default" value="1"><label class="form-check-label small" for="ad-def">Default</label></div></div>
                    <div class="col-12"><button class="btn btn-sm btn-primary" type="submit">Save address</button></div></form></details><?php endif; ?>
        </div></div>
        <div class="card app-card"><div class="card-header">Recent orders</div>
            <?php if ($orders === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'receipt', 'text' => 'No orders you can see.']) ?></div><?php else: ?>
            <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Order</th><th>Date</th><th>Status</th><th class="text-end">Total</th></tr></thead><tbody>
                <?php foreach ($orders as $o): ?><tr><td><a class="text-mono" href="<?= e(route('sales.orders.show', ['id' => $o['id']])) ?>"><?= e($o['order_number']) ?></a></td><td><?= e(format_date($o['order_date'])) ?></td><td><?= SalesView::status((string) $o['status']) ?></td><td class="text-end"><?= SalesView::amount($me, $o['grand_total'], (string) $o['currency']) ?></td></tr><?php endforeach; ?>
            </tbody></table></div><?php endif; ?></div>
    </div>
</div>
