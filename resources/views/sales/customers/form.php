<?php
/** @var array<string, mixed>|null $c @var list<array<string, mixed>> $states */
use App\Services\Sales\CustomerService;

$v = static fn (string $k, mixed $d = ''): string => e((string) old($k, $c[$k] ?? $d));
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$addr = function (string $type) use ($states, $err): string {
    $o = static fn (string $k): string => e((string) (old($type, [])[$k] ?? ''));
    ob_start(); ?>
    <div class="col-md-6"><h2 class="h6"><?= $type === 'billing' ? 'Billing address' : 'Shipping address' ?></h2>
        <div class="row g-2">
            <div class="col-12"><input class="form-control form-control-sm" name="<?= $type ?>[line1]" value="<?= $o('line1') ?>" maxlength="200" placeholder="Address line" aria-label="Address line"></div>
            <div class="col-12"><input class="form-control form-control-sm" name="<?= $type ?>[line2]" value="<?= $o('line2') ?>" maxlength="200" placeholder="Area / landmark" aria-label="Area"></div>
            <div class="col-6"><input class="form-control form-control-sm" name="<?= $type ?>[city]" value="<?= $o('city') ?>" maxlength="100" placeholder="City" aria-label="City"></div>
            <div class="col-6"><input class="form-control form-control-sm" name="<?= $type ?>[pin_code]" value="<?= $o('pin_code') ?>" maxlength="10" placeholder="PIN code" aria-label="PIN code"></div>
            <div class="col-12"><select class="form-select form-select-sm" name="<?= $type ?>[state_id]" aria-label="State"><option value="">State / UT…</option><?php foreach ($states as $s): ?><option value="<?= (int) $s['id'] ?>" <?= (string) (old($type, [])['state_id'] ?? '') === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['name'] . ' (' . $s['code'] . ')') ?></option><?php endforeach; ?></select></div>
        </div></div>
    <?php return (string) ob_get_clean();
};
?>
<div class="page-head"><div><h1><?= e($title) ?></h1><p>Store only what orders need. Possible duplicates (same mobile, e-mail or GSTIN — see Sales settings) are shown and must be confirmed; customers are never merged automatically.</p></div></div>
<form method="post" action="<?= e($c === null ? route('sales.customers.store') : route('sales.customers.update', ['id' => $c['id']])) ?>" data-loading><?= csrf_field() ?>
    <?php if (($m = error_for('duplicate')) !== null || ($m = error_for('confirm_not_duplicate')) !== null): ?><div class="alert alert-warning small"><?= e($m) ?>
        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="cnd" name="confirm_not_duplicate" value="1"><label class="form-check-label" for="cnd">This is a different customer — save anyway</label></div></div><?php endif; ?>
    <div class="card app-card mb-4"><div class="card-header">Customer</div><div class="card-body row g-3">
        <div class="col-md-4"><label class="form-label" for="customer_type">Type <span class="text-danger">*</span></label><select class="form-select<?= invalid('customer_type') ?>" id="customer_type" name="customer_type"><?php foreach (CustomerService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= (string) old('customer_type', $c['customer_type'] ?? 'individual') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $err('customer_type') ?></div>
        <div class="col-md-4"><label class="form-label" for="name">Name <span class="text-danger">*</span></label><input class="form-control<?= invalid('name') ?>" id="name" name="name" value="<?= $v('name') ?>" maxlength="150" required><?= $err('name') ?></div>
        <div class="col-md-4"><label class="form-label" for="business_name">Business name</label><input class="form-control<?= invalid('business_name') ?>" id="business_name" name="business_name" value="<?= $v('business_name') ?>" maxlength="200"><?= $err('business_name') ?></div>
        <div class="col-md-4"><label class="form-label" for="mobile">Mobile</label><input class="form-control<?= invalid('mobile') ?>" id="mobile" name="mobile" value="<?= $v('mobile') ?>" maxlength="20" inputmode="tel"><?= $err('mobile') ?></div>
        <div class="col-md-4"><label class="form-label" for="email">E-mail</label><input class="form-control<?= invalid('email') ?>" type="email" id="email" name="email" value="<?= $v('email') ?>" maxlength="190"><?= $err('email') ?></div>
        <div class="col-md-4"><label class="form-label" for="gstin">GSTIN</label><input class="form-control text-uppercase text-mono<?= invalid('gstin') ?>" id="gstin" name="gstin" value="<?= $v('gstin') ?>" maxlength="15"><?= $err('gstin') ?><div class="form-text">For business customers. The checksum is verified.</div></div>
        <?php if ($c !== null): ?><div class="col-md-4"><label class="form-label" for="status">Status</label><select class="form-select" id="status" name="status"><option value="active" <?= $c['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $c['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div><?php endif; ?>
        <div class="col-12"><label class="form-label" for="notes">Notes</label><textarea class="form-control" id="notes" name="notes" rows="2" maxlength="2000"><?= $v('notes') ?></textarea></div>
    </div></div>
    <?php if ($c === null): ?><div class="card app-card mb-4"><div class="card-header">Addresses (optional)</div><div class="card-body row g-4"><?= $addr('billing') ?><?= $addr('shipping') ?>
        <div class="col-12"><p class="form-text mb-0">The shipping address state is the order's place of supply. More addresses can be added on the customer page.</p></div></div></div><?php endif; ?>
    <div class="form-actions"><a class="btn btn-light" href="<?= e($c === null ? route('sales.customers.index') : route('sales.customers.show', ['id' => $c['id']])) ?>">Cancel</a><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save customer</button></div>
</form>
