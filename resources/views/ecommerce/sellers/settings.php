<?php
/**
 * Seller account settings: module rules, credential encryption status, the activation workflow and the reference of statuses.
 * @var array<string, array<string, mixed>> $defs @var array<string, mixed> $values @var array<string, mixed>|null $workflow @var string|null $vaultProblem
 * @var array<string, mixed> $keys @var array<string, array<int, mixed>> $preferences @var array<string, string> $connection @var list<string> $manual
 */
$canEdit = can('settings.edit');
?>
<div class="page-head"><div><h1>Seller account settings</h1><p>Rules for all seller accounts. Each account's own configuration is on its Configuration tab.</p></div></div>
<div class="row g-4">
    <div class="col-xl-6">
        <form class="card app-card mb-4" method="post" action="<?= e(route('ecommerce.sellers.settings.save')) ?>" data-loading><?= csrf_field() ?>
            <div class="card-header">Credential rules</div>
            <div class="card-body row g-3">
                <div class="col-md-6"><label class="form-label" for="s-warn"><?= e($defs['seller_credential_warning_days']['label']) ?></label><input class="form-control<?= invalid('seller_credential_warning_days') ?>" type="number" min="1" max="365" id="s-warn" name="seller_credential_warning_days" value="<?= e((string) old('seller_credential_warning_days', $values['seller_credential_warning_days'])) ?>"<?= $canEdit ? '' : ' disabled' ?>>
                    <div class="form-text"><?= e($defs['seller_credential_warning_days']['help']) ?></div><?= $view->partial('partials/field-error', ['field' => 'seller_credential_warning_days']) ?></div>
                <div class="col-md-6 d-flex align-items-center"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="s-req" name="seller_require_credential_expiry" value="1" <?= $values['seller_require_credential_expiry'] ? 'checked' : '' ?><?= $canEdit ? '' : ' disabled' ?>><label class="form-check-label" for="s-req"><?= e($defs['seller_require_credential_expiry']['label']) ?></label>
                    <div class="form-text"><?= e($defs['seller_require_credential_expiry']['help']) ?></div></div></div>
            </div>
            <?php if ($canEdit): ?><div class="card-footer text-end"><button class="btn btn-primary" type="submit">Save settings</button></div><?php else: ?><div class="card-footer small text-secondary">Changing these needs the “Edit settings” permission.</div><?php endif; ?>
        </form>
        <div class="card app-card mb-4"><div class="card-header">Activation approval</div><div class="card-body small">
            <?php if ($workflow === null): ?><p class="mb-0 text-secondary">The workflow is not installed. Run <span class="text-mono">php bin/console db:seed</span>.</p><?php else: ?>
            <p>Workflow <b><?= e($workflow['name']) ?></b> is <b><?= (int) $workflow['is_active'] ? 'active' : 'inactive' ?></b> with <?= (int) $workflow['step_count'] ?> step<?= (int) $workflow['step_count'] === 1 ? '' : 's' ?>.
                <?= (int) $workflow['is_active'] && (int) $workflow['step_count'] > 0 ? 'Activating a seller account waits for approval.' : 'Accounts are activated at once (the request is approved automatically and recorded).' ?></p>
            <?php if (\App\Core\App::gate()->isSuperAdmin(auth_user() ?? [])): ?><a class="btn btn-sm btn-light" href="<?= e(route('admin.workflows.show', ['id' => $workflow['id']])) ?>">Configure this workflow</a><?php endif; ?><?php endif; ?>
        </div></div>
    </div>
    <div class="col-xl-6">
        <div class="card app-card mb-4"><div class="card-header">Credential encryption</div><div class="card-body small">
            <?php if ($vaultProblem !== null): ?><div class="alert alert-warning mb-3"><i data-lucide="key-round" class="icon-sm"></i> <?= e($vaultProblem) ?></div><?php else: ?>
                <p><i data-lucide="shield-check" class="icon-sm text-success"></i> Configured. Credentials are encrypted with AES-256-GCM; the key is read from <span class="text-mono">CREDENTIALS_KEY</span> in the server's .env and is never stored in the database.</p><?php endif; ?>
            <dl class="detail-stack mb-3">
                <div><dt>Active key fingerprint</dt><dd class="text-mono"><?= e($keys['current'] ?? '—') ?></dd></div>
                <?php if ($keys['previous']): ?><div><dt>Previous key (rotation in progress)</dt><dd class="text-mono"><?= e($keys['previous']) ?></dd></div><?php endif; ?>
                <div><dt>Active credentials stored</dt><dd><?= (int) $keys['stored'] ?><?= $keys['stale'] ? ' · ' . (int) $keys['stale'] . ' still use an older key — run <span class="text-mono">php bin/console credentials:rekey</span>' : '' ?></dd></div>
            </dl>
            <p class="mb-1"><b>Rotating the encryption key</b> (server administrator):</p>
            <ol class="ps-3 mb-0"><li>Copy the current <span class="text-mono">CREDENTIALS_KEY</span> value to <span class="text-mono">CREDENTIALS_KEY_PREVIOUS</span>.</li><li>Run <span class="text-mono">php bin/console key:generate --credentials --force</span>.</li>
                <li>Run <span class="text-mono">php bin/console credentials:rekey</span>, then remove <span class="text-mono">CREDENTIALS_KEY_PREVIOUS</span>.</li></ol>
        </div></div>
        <div class="card app-card"><div class="card-header">Connection statuses</div><div class="card-body small">
            <ul class="mb-0 ps-3"><?php foreach ($connection as $k => $l): ?><li><b><?= e($l) ?></b> — <?= in_array($k, $manual, true) ? 'set by hand on the account' : ($k === 'credentials_expired' ? 'set automatically when a credential passes its expiry date' : 'set only by a verified marketplace connection (Phase 8C)') ?></li><?php endforeach; ?></ul>
        </div></div>
    </div>
</div>
