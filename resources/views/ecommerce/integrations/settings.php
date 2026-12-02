<?php
/**
 * Integration settings: global options, supported and unsupported platforms, official documentation, server checks.
 * @var array<string, array<string, mixed>> $defs @var array<string, mixed> $values @var array<string, \App\Services\Integrations\Adapters\MarketplaceAdapter> $adapters
 * @var array<string, string> $unsupported @var string $callbackUrl @var bool $fixtures @var bool $curl @var bool $https
 */
use App\Services\Integrations\AdapterRegistry;

$canEdit = can('settings.edit');
$ok = static fn (bool $v, string $yes, string $no): string => $v ? '<span class="badge rounded-pill badge-soft-success">' . e($yes) . '</span>' : '<span class="badge rounded-pill badge-soft-danger">' . e($no) . '</span>';
?>
<div class="page-head"><div><h1>Integration settings</h1><p>Options that apply to every marketplace integration, and what the ERP does — and does not — support.</p></div></div>
<div class="row g-4">
<div class="col-xl-6">
    <form class="card app-card mb-4" method="post" action="<?= e(route('ecommerce.integrations.settings.save')) ?>"><?= csrf_field() ?>
        <div class="card-header">Options</div><div class="card-body">
            <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="fe" name="integration_mapping_four_eyes" value="1" <?= $values['integration_mapping_four_eyes'] ? 'checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>>
                <label class="form-check-label" for="fe"><?= e($defs['integration_mapping_four_eyes']['label']) ?></label><div class="form-text"><?= e($defs['integration_mapping_four_eyes']['help']) ?></div></div>
            <label class="form-label" for="wa"><?= e($defs['integration_webhook_max_age_hours']['label']) ?></label>
            <input class="form-control<?= invalid('integration_webhook_max_age_hours') ?>" id="wa" name="integration_webhook_max_age_hours" inputmode="numeric" value="<?= e((string) $values['integration_webhook_max_age_hours']) ?>"<?= $canEdit ? '' : ' disabled' ?>>
            <div class="form-text"><?= e($defs['integration_webhook_max_age_hours']['help']) ?></div><?= $view->partial('partials/field-error', ['field' => 'integration_webhook_max_age_hours']) ?>
        </div>
        <?php if ($canEdit): ?><div class="card-footer"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save</button></div><?php endif; ?>
    </form>
    <div class="card app-card mb-4"><div class="card-header">Server</div><div class="card-body">
        <dl class="detail-grid mb-0">
            <div><dt>cURL extension</dt><dd><?= $ok($curl, 'Available', 'Missing — no connection possible') ?></dd></div>
            <div><dt>ERP on HTTPS</dt><dd><?= $ok($https, 'Yes', 'No — authorization callbacks and webhooks need HTTPS (APP_URL)') ?></dd></div>
            <div><dt>OAuth callback URL</dt><dd class="text-mono small text-break"><?= e($callbackUrl) ?></dd></div>
            <div><dt>Background worker</dt><dd class="small fw-normal">cron every minute: <code>php bin/console integrations:run</code></dd></div>
            <div><dt>Test fixtures</dt><dd class="small fw-normal"><?= $fixtures ? 'Allowed (not production) — recorded responses for training and tests, always labelled “Test fixture”.' : 'Disabled in production.' ?></dd></div>
            <div><dt>Encryption</dt><dd class="small fw-normal">API credentials and tokens: CREDENTIALS_KEY (Phase 8B vault). Order buyer data, raw order payloads and webhook payloads: APP_KEY.</dd></div>
        </dl></div></div>
</div>
<div class="col-xl-6">
    <div class="card app-card mb-4"><div class="card-header">Supported platform APIs</div><div class="card-body">
        <?php foreach ($adapters as $a): ?><div class="mb-3"><b><?= e($a->name()) ?></b> <span class="small text-secondary">API <?= e($a->apiVersion()) ?></span>
            <div class="small"><?= e(AdapterRegistry::authLabel($a->authType())) ?> · syncs <?= e(implode(', ', $a->capabilities())) ?></div>
            <ul class="small ps-3 mb-0"><?php foreach ($a->docs() as $label => $url): ?><li><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><?= e($label) ?></a></li><?php endforeach; ?></ul></div><?php endforeach; ?>
        <p class="small text-secondary mb-0">Prices are never sent to a marketplace, and settlements, returns and fees are not synced (later phases).</p>
    </div></div>
    <div class="card app-card"><div class="card-header">Not supported</div><div class="card-body">
        <ul class="small ps-3 mb-2"><?php foreach ($unsupported as $name => $why): ?><li><b><?= e($name) ?></b> — <?= e($why) ?></li><?php endforeach; ?></ul>
        <p class="small text-secondary mb-0">Seller accounts on these platforms are kept in the ERP (Phase 8B) without a connection. Their capabilities cannot be marked operational on the platform page.</p>
    </div></div>
</div>
</div>
