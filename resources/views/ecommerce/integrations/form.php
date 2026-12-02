<?php
/**
 * Add / edit an integration.
 * @var array<string, mixed>|null $i @var array<int, string> $accounts @var int $account @var string $adapter @var array<string, string>|null $rules
 */
use App\Services\Integrations\AdapterRegistry;
use App\Services\Integrations\IntegrationRuntime;
use App\Services\Integrations\IntegrationService;
use App\Support\IntegrationView as V;
use App\Support\Qty;

$editing = $i !== null;
$req = '<span class="text-danger">*</span>';
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$chosen = (string) old('adapter', $adapter);
$oldCfg = old('config', null);
$cfg = static fn (string $k): string => (string) (is_array($oldCfg) && array_key_exists($k, $oldCfg) ? $oldCfg[$k] : ($i['config'][$k] ?? ''));
$adapters = AdapterRegistry::all();
?>
<div class="page-head"><div><h1><?= $editing ? 'Integration settings' : 'Add integration' ?></h1>
    <p><?= $editing ? e($i['name'] . ' · ' . V::adapter((string) $i['adapter'])) : 'Connect one seller account to its marketplace API. Credentials are added on the next page; nothing syncs until the connection is verified and the integration is activated.' ?></p></div></div>
<?php if (!$editing && $accounts === []): ?><div class="alert alert-warning small">There is no seller account you may integrate. Add a seller account first (E-commerce → Seller accounts).</div><?php endif; ?>
<form method="post" action="<?= e($editing ? route('ecommerce.integrations.update', ['id' => $i['id']]) : route('ecommerce.integrations.store')) ?>" data-loading><?= csrf_field() ?>
<div class="row g-4"><div class="col-xl-8">
    <div class="card app-card mb-4"><div class="card-header">Integration</div><div class="card-body row g-3">
        <?php if (!$editing): ?>
        <div class="col-md-6"><label class="form-label" for="seller_account_id">Seller account <?= $req ?></label>
            <select class="form-select<?= invalid('seller_account_id') ?>" id="seller_account_id" name="seller_account_id" required><option value="">Choose…</option>
                <?php foreach ($accounts as $id => $label): ?><option value="<?= (int) $id ?>" <?= (string) old('seller_account_id', $account) === (string) $id ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select><?= $err('seller_account_id') ?></div>
        <div class="col-md-6"><label class="form-label" for="adapter">Platform API <?= $req ?></label>
            <select class="form-select<?= invalid('adapter') ?>" id="adapter" name="adapter" required><option value="">Choose…</option>
                <?php foreach ($adapters as $k => $a): ?><option value="<?= e($k) ?>" <?= $chosen === $k ? 'selected' : '' ?>><?= e($a->name()) ?></option><?php endforeach; ?></select>
            <div class="form-text">Flipkart, Meesho and other marketplaces without a public seller API are not supported — see Integration settings.</div><?= $err('adapter') ?></div>
        <div class="col-md-6"><label class="form-label" for="environment">Environment <?= $req ?></label>
            <select class="form-select<?= invalid('environment') ?>" id="environment" name="environment"><?php foreach (IntegrationService::ENVIRONMENTS as $k => $l): if ($k === 'fixture' && !IntegrationRuntime::fixturesAllowed()) { continue; } ?><option value="<?= e($k) ?>" <?= old('environment', 'production') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
            <div class="form-text">Use “Production” for a live store (also for a Shopify development store or WooCommerce staging site). “Sandbox” is Amazon's SP-API test endpoint. “Test fixture” uses recorded responses for training and is never a real marketplace.</div><?= $err('environment') ?></div>
        <?php endif; ?>
        <div class="col-md-6"><label class="form-label" for="name">Name</label><input class="form-control<?= invalid('name') ?>" id="name" name="name" value="<?= e((string) old('name', $i['name'] ?? '')) ?>" maxlength="150" placeholder="Automatic: seller account — platform API"><?= $err('name') ?></div>
    </div></div>

    <?php foreach ($adapters as $k => $a): if ($editing && $k !== $i['adapter']) { continue; } ?>
    <div class="card app-card mb-4" data-adapter-config="<?= e($k) ?>"><div class="card-header"><?= e($a->name()) ?> settings<span class="small fw-normal text-secondary ms-auto"><?= $editing ? 'Not secret — credentials go to the encrypted vault' : 'Fill in only when you chose this platform API' ?></span></div><div class="card-body row g-3">
        <?php foreach ($a->configFields() as $field => $def): ?>
        <div class="col-md-6"><label class="form-label" for="cfg-<?= e($k . '-' . $field) ?>"><?= e($def['label']) ?><?= $def['required'] ? ' ' . $req : '' ?></label>
            <?php if ($field === 'region'): ?><select class="form-select" id="cfg-<?= e($k . '-' . $field) ?>" name="config[<?= e($field) ?>]" data-adapter="<?= e($k) ?>"><?php foreach (\App\Services\Integrations\Adapters\AmazonSpApiAdapter::REGIONS as $rk => [$rl]): ?><option value="<?= e($rk) ?>" <?= ($cfg($field) ?: 'eu') === $rk ? 'selected' : '' ?>><?= e($rl) ?></option><?php endforeach; ?></select>
            <?php elseif ($field === 'draft_app'): ?><select class="form-select" id="cfg-<?= e($k . '-' . $field) ?>" name="config[<?= e($field) ?>]" data-adapter="<?= e($k) ?>"><option value="">No (published app)</option><option value="yes" <?= $cfg($field) === 'yes' ? 'selected' : '' ?>>Yes (draft — version=beta)</option></select>
            <?php else: ?><input class="form-control text-mono<?= invalid('config.' . $field) ?>" id="cfg-<?= e($k . '-' . $field) ?>" name="config[<?= e($field) ?>]" data-adapter="<?= e($k) ?>" value="<?= e($cfg($field) ?: ($field === 'marketplace_id' ? 'A21TJRUUN4KGV' : '')) ?>" maxlength="255"><?php endif; ?>
            <div class="form-text"><?= e($def['help']) ?></div><?= $err('config.' . $field) ?></div>
        <?php endforeach; ?>
    </div></div>
    <?php endforeach; ?>

    <?php if ($editing): $a = AdapterRegistry::get((string) $i['adapter']); ?>
    <div class="card app-card mb-4"><div class="card-header">What to sync</div><div class="card-body row g-3">
        <?php foreach (['product' => ['Import listings (products / variants)', 'products'], 'inventory' => ['Send available-to-sell quantities', 'inventory'], 'order' => ['Import orders', 'orders']] as $k => [$label, $cap]): $supported = in_array($cap, $a->capabilities(), true); ?>
        <div class="col-md-4"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="sw-<?= e($k) ?>" name="<?= e($k) ?>_sync_enabled" value="1" <?= old($k . '_sync_enabled', $i[$k . '_sync_enabled']) ? 'checked' : '' ?><?= $supported ? '' : ' disabled' ?>><label class="form-check-label" for="sw-<?= e($k) ?>"><?= e($label) ?></label></div>
            <label class="form-label small mt-2" for="iv-<?= e($k) ?>">Every (minutes)</label><input class="form-control form-control-sm<?= invalid($k . '_interval_minutes') ?>" id="iv-<?= e($k) ?>" name="<?= e($k) ?>_interval_minutes" inputmode="numeric" value="<?= e((string) old($k . '_interval_minutes', $i[$k . '_interval_minutes'] ?? '')) ?>" placeholder="Manual only"><?= $err($k . '_interval_minutes') ?></div>
        <?php endforeach; ?>
        <div class="col-12"><p class="small text-secondary mb-0"><i data-lucide="info" class="icon-sm"></i> Prices are never sent to the marketplace: no adapter implements price updates in this phase. Imported prices are shown on the listing only.</p></div>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">Inventory rules</div><div class="card-body row g-3">
        <div class="col-md-4"><label class="form-label" for="safety_stock">Safety stock per listing</label><input class="form-control<?= invalid('safety_stock') ?>" id="safety_stock" name="safety_stock" inputmode="decimal" value="<?= e((string) old('safety_stock', Qty::toInput(Qty::fromDb($i['safety_stock'])))) ?>"><div class="form-text">Held back from the marketplace.</div><?= $err('safety_stock') ?></div>
        <div class="col-md-4"><label class="form-label" for="max_qty_limit">Marketplace stock limit</label><input class="form-control<?= invalid('max_qty_limit') ?>" id="max_qty_limit" name="max_qty_limit" inputmode="decimal" value="<?= e((string) old('max_qty_limit', $i['max_qty_limit'] !== null ? Qty::toInput(Qty::fromDb($i['max_qty_limit'])) : '')) ?>" placeholder="No limit"><div class="form-text">Never offer more than this per listing.</div><?= $err('max_qty_limit') ?></div>
        <div class="col-md-4"><label class="form-label" for="conflict_policy">When the marketplace quantity was changed elsewhere</label><select class="form-select" id="conflict_policy" name="conflict_policy"><?php foreach (IntegrationService::POLICIES as $pk => $pl): ?><option value="<?= e($pk) ?>" <?= old('conflict_policy', $i['conflict_policy']) === $pk ? 'selected' : '' ?>><?= e($pl) ?></option><?php endforeach; ?></select></div>
        <div class="col-12"><p class="small text-secondary mb-0">Offered quantity = free stock in the seller account's mapped warehouses (sellable − expired − on hold − reserved) − safety stock, capped by the limit, rounded down to whole units and never below zero. Stock itself is never changed by a sync.</p></div>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">Field sync rules</div><div class="card-body">
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Field</th><th>Rule</th></tr></thead><tbody>
        <?php foreach (IntegrationService::FIELDS as $field => $label): $pushable = in_array($i['adapter'], IntegrationService::PUSHABLE[$field] ?? [], true); ?><tr><td><?= e($label) ?></td><td>
            <select class="form-select form-select-sm" name="rules[<?= e($field) ?>]" aria-label="<?= e($label) ?> rule"><?php foreach (IntegrationService::FIELD_DIRECTIONS as $dk => $dl): if ($dk === 'erp_to_marketplace' && !$pushable) { continue; } if ($dk === 'import_only' && $field === 'inventory') { continue; } ?>
                <option value="<?= e($dk) ?>" <?= ($rules[$field] ?? '') === $dk ? 'selected' : '' ?>><?= e($dl) ?></option><?php endforeach; ?></select></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <p class="small text-secondary mt-2 mb-0">Imported values are stored on the marketplace listing only — ERP product master data (names, SKUs, prices) is never overwritten by a sync.</p>
    </div></div>
    <?php endif; ?>
    <div class="d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i><?= $editing ? 'Save settings' : 'Add integration' ?></button>
        <a class="btn btn-light" href="<?= e($editing ? route('ecommerce.integrations.show', ['id' => $i['id']]) : route('ecommerce.integrations.index')) ?>">Cancel</a></div>
</div>
<div class="col-xl-4"><div class="card app-card"><div class="card-header">Supported platform APIs</div><div class="card-body small">
    <?php foreach ($adapters as $k => $a): ?><p class="mb-2"><b><?= e($a->name()) ?></b><br><?= e(AdapterRegistry::authLabel($a->authType())) ?><br><span class="text-secondary">Syncs: <?= e(implode(', ', $a->capabilities())) ?></span></p><?php endforeach; ?>
    <p class="mb-0 text-secondary">Each adapter follows the platform's official API documentation (listed on Integration settings).</p>
</div></div></div>
</div>
</form>
