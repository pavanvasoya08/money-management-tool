<?php
/** Add / edit a seller account. @var array<string, mixed>|null $a @var list<array<string, mixed>> $platforms @var int $platform @var array<string, mixed> $fields */
use App\Support\Locale;

$editing = $a !== null;
$val = static fn (string $k, mixed $default = ''): string => (string) old($k, $a[$k] ?? $default);
$req = '<span class="text-danger">*</span>';
$see = static fn (string $f): bool => !isset($fields[$f]) || $fields[$f]->canView();
$ro = static fn (string $f): string => !isset($fields[$f]) || $fields[$f]->canEdit() ? '' : ' disabled';
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$platformLocked = $editing && $a['account_status'] !== 'under_setup';
$chosen = $val('platform_id', $platform > 0 ? (string) $platform : '');
?>
<div class="page-head"><div><h1><?= $editing ? 'Edit seller account' : 'Add seller account' ?></h1>
    <p><?= $editing ? e($a['account_code'] . ' · ' . $a['name']) : 'One store or seller registration on a platform — for example a second Amazon seller account. New accounts start as “Under setup”.' ?></p></div></div>
<form method="post" action="<?= e($editing ? route('ecommerce.sellers.update', ['id' => $a['id']]) : route('ecommerce.sellers.store')) ?>" data-loading><?= csrf_field() ?>
<div class="row g-4"><div class="col-xl-8">
    <div class="card app-card mb-4"><div class="card-header">Seller account</div><div class="card-body row g-3">
        <div class="col-md-6"><label class="form-label" for="platform_id">Platform <?= $req ?></label>
            <select class="form-select<?= invalid('platform_id') ?>" id="platform_id" name="platform_id" required<?= $platformLocked ? ' disabled' : '' ?>><option value="">Choose…</option>
                <?php foreach ($platforms as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $chosen === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?><?= $p['status'] !== 'active' ? ' (' . e(str_replace('_', ' ', $p['status'])) . ')' : '' ?></option><?php endforeach; ?></select>
            <?php if ($platformLocked): ?><input type="hidden" name="platform_id" value="<?= (int) $a['platform_id'] ?>"><div class="form-text">The platform can only change while the account is under setup.</div><?php endif; ?><?= $err('platform_id') ?></div>
        <div class="col-md-6"><label class="form-label" for="name">Seller account name <?= $req ?></label><input class="form-control<?= invalid('name') ?>" id="name" name="name" value="<?= e($val('name')) ?>" maxlength="150" required placeholder="e.g. Amazon Seller Account 2"><?= $err('name') ?></div>
        <div class="col-md-4"><label class="form-label" for="account_code">Account code</label><input class="form-control text-uppercase text-mono<?= invalid('account_code') ?>" id="account_code" name="account_code" value="<?= e($val('account_code')) ?>" maxlength="30" placeholder="Automatic" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{1,29}"><?= $err('account_code') ?></div>
        <?php if ($see('external_seller_id')): ?>
        <div class="col-md-4"><label class="form-label" for="external_seller_id">External seller ID</label><input class="form-control text-mono<?= invalid('external_seller_id') ?>" id="external_seller_id" name="external_seller_id" value="<?= e($val('external_seller_id')) ?>" maxlength="100" placeholder="Seller / merchant ID"<?= $ro('external_seller_id') ?>><?= $err('external_seller_id') ?></div>
        <div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="external_id_shared" name="external_id_shared" value="1" <?= old('external_id_shared', $a['external_id_shared'] ?? 0) ? 'checked' : '' ?><?= $ro('external_seller_id') ?>><label class="form-check-label small" for="external_id_shared">Shared ID — the platform reuses it for several accounts</label></div></div>
        <?php endif; ?>
        <div class="col-md-6"><label class="form-label" for="store_name">Store name</label><input class="form-control<?= invalid('store_name') ?>" id="store_name" name="store_name" value="<?= e($val('store_name')) ?>" maxlength="150"><?= $err('store_name') ?></div>
        <?php if ($see('store_url')): ?><div class="col-md-6"><label class="form-label" for="store_url">Store URL</label><input class="form-control<?= invalid('store_url') ?>" type="url" id="store_url" name="store_url" value="<?= e($val('store_url')) ?>" maxlength="255" placeholder="https://"<?= $ro('store_url') ?>><?= $err('store_url') ?></div><?php endif; ?>
        <div class="col-md-4"><label class="form-label" for="country">Country</label><select class="form-select<?= invalid('country') ?>" id="country" name="country"><option value="">Platform default</option><?php foreach (Locale::COUNTRIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $val('country') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $err('country') ?></div>
        <div class="col-md-4"><label class="form-label" for="region">Region</label><input class="form-control<?= invalid('region') ?>" id="region" name="region" value="<?= e($val('region')) ?>" maxlength="100" placeholder="e.g. West, Gujarat, EU"><?= $err('region') ?></div>
        <div class="col-md-4"><label class="form-label" for="currency">Currency</label><select class="form-select<?= invalid('currency') ?>" id="currency" name="currency"><option value="">Platform default</option><?php foreach (Locale::CURRENCIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $val('currency') === $k ? 'selected' : '' ?>><?= e($k . ' — ' . $l) ?></option><?php endforeach; ?></select><?= $err('currency') ?></div>
        <div class="col-md-6"><label class="form-label" for="time_zone">Time zone</label><select class="form-select<?= invalid('time_zone') ?>" id="time_zone" name="time_zone"><option value="">Platform default</option><?php foreach (\DateTimeZone::listIdentifiers() as $z): ?><option value="<?= e($z) ?>" <?= $val('time_zone') === $z ? 'selected' : '' ?>><?= e($z) ?></option><?php endforeach; ?></select><?= $err('time_zone') ?></div>
        <div class="col-md-6"><label class="form-label" for="opening_date">Account opening date</label><input class="form-control<?= invalid('opening_date') ?>" type="date" id="opening_date" name="opening_date" value="<?= e($val('opening_date')) ?>" max="<?= e(\App\Support\BusinessDate::today()) ?>"><?= $err('opening_date') ?></div>
    </div></div>
    <?php if ($see('internal_description')): ?>
    <div class="card app-card mb-4"><div class="card-header">Internal description &amp; notes</div><div class="card-body row g-3">
        <div class="col-12"><label class="form-label" for="internal_description">Internal description</label><textarea class="form-control" id="internal_description" name="internal_description" rows="3" maxlength="5000"<?= $ro('internal_description') ?>><?= e($val('internal_description')) ?></textarea></div>
        <div class="col-12"><label class="form-label" for="notes">Notes</label><textarea class="form-control" id="notes" name="notes" rows="2" maxlength="5000"<?= $ro('internal_description') ?>><?= e($val('notes')) ?></textarea>
            <div class="form-text">Visible only to users allowed to see this field. Never write passwords, API keys or tokens here — use the Credentials tab.</div></div>
    </div></div>
    <?php endif; ?>
</div>
<div class="col-xl-4"><div class="card app-card"><div class="card-body small text-secondary">
    <p>Leave the code empty to number it from the platform code (e.g. <span class="text-mono">AMAZON-02</span>).</p>
    <p>The external seller ID must be unique on the platform unless you tick <b>Shared ID</b>.</p>
    <p>After saving, link the account's GST registrations and warehouses, choose the defaults on the Configuration tab, then activate it.</p>
    <p class="mb-0">API keys and tokens are added on the <b>Credentials</b> tab, where they are encrypted and never shown again.</p>
</div></div></div>
</div>
<div class="form-actions"><a class="btn btn-light" href="<?= e($editing ? route('ecommerce.sellers.show', ['id' => $a['id']]) : route('ecommerce.sellers.index')) ?>">Cancel</a><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i><?= $editing ? 'Save seller account' : 'Add seller account' ?></button></div>
</form>
