<?php
/**
 * Authentication configuration of one integration. Secret values are never shown — only masked hints, versions
 * and expiry dates.
 * @var array<string, mixed> $i @var \App\Services\Integrations\Adapters\MarketplaceAdapter $adapter @var array<string, array<string, mixed>> $creds
 * @var bool $seeMasked @var bool $canCredentials @var string|null $vaultProblem @var string $callbackUrl
 */
use App\Services\Integrations\AdapterRegistry;
use App\Support\IntegrationView as V;
use App\Support\SellerView;

$iid = (int) $i['id'];
$P = 'marketplace_integrations.';
$archived = $i['status'] === 'archived';
$oauth = $adapter->authType() !== 'api_key_secret';
$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
$canAuthorize = $canCredentials && (can($P . 'authorize_accounts') || can($P . 'reauthorize_accounts'));
?>
<div class="page-head">
    <div><h1>Authentication</h1><p><?= e($i['name']) ?> · <?= e(AdapterRegistry::authLabel($adapter->authType())) ?></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.show', ['id' => $iid])) ?>"><i data-lucide="arrow-left" class="icon-sm"></i>Integration</a></div>
</div>
<?php if ($vaultProblem !== null): ?><div class="alert alert-warning small"><i data-lucide="key-round" class="icon-sm"></i> <?= e($vaultProblem) ?></div><?php endif; ?>
<?php if (!$canCredentials): ?><div class="alert alert-info small"><i data-lucide="lock" class="icon-sm"></i> You can see the authentication status. Adding credentials and authorizing need a <b>credentials</b> assignment on the seller account <?= e($i['account_name']) ?> (Phase 8B) and the matching integration permission.</div><?php endif; ?>

<div class="row g-4">
<div class="col-xl-7">
    <div class="card app-card mb-4"><div class="card-header">1 · API credentials<span class="small fw-normal text-secondary ms-auto">Encrypted (AES-256-GCM) · never shown again</span></div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Credential</th><th>Stored</th><th>Expiry</th><?php if ($canCredentials && can($P . 'configure_api') && !$archived): ?><th class="text-end">Action</th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($adapter->credentialTypes() as $type => $def): $c = $creds[$type] ?? null; ?><tr>
            <td data-label="Credential"><b><?= e($def['label']) ?></b><?= $def['required'] ? '' : ' <span class="small text-secondary">(optional)</span>' ?><span class="d-block small text-secondary"><?= e($def['help']) ?></span></td>
            <td data-label="Stored"><?php if ($c === null): ?><span class="badge rounded-pill badge-soft-<?= $def['required'] ? 'warning' : 'secondary' ?>">Missing</span><?php else: ?><?= $seeMasked ? '<span class="text-mono">' . e($c['masked_hint']) . '</span>' : '<span class="text-secondary">Saved</span>' ?><span class="d-block small text-secondary">v<?= (int) $c['version'] ?> · <?= V::when($c['updated_at']) ?></span><?php endif; ?></td>
            <td data-label="Expiry" class="small"><?= $c !== null ? SellerView::expiry($c['expires_at']) : '—' ?></td>
            <?php if ($canCredentials && can($P . 'configure_api') && !$archived): ?><td class="text-end"><details class="inline-edit"><summary class="btn btn-sm btn-light"><?= $c === null ? 'Add' : 'Replace' ?></summary>
                <form method="post" action="<?= e(route('ecommerce.integrations.credentials', ['id' => $iid])) ?>" class="inline-edit-body text-start" autocomplete="off"><?= csrf_field() ?><input type="hidden" name="credential_type" value="<?= e($type) ?>">
                    <label class="form-label small" for="sv-<?= e($type) ?>"><?= e($def['label']) ?></label><input class="form-control form-control-sm text-mono mb-2" type="password" id="sv-<?= e($type) ?>" name="secret_value" required maxlength="4000" autocomplete="new-password" spellcheck="false">
                    <label class="form-label small" for="se-<?= e($type) ?>">Expires on (optional)</label><input class="form-control form-control-sm mb-2" type="date" id="se-<?= e($type) ?>" name="expires_at">
                    <?php if ($c !== null): ?><input class="form-control form-control-sm mb-2" name="reason" placeholder="Why it is replaced" maxlength="255" aria-label="Reason"><?php endif; ?>
                    <button class="btn btn-sm btn-primary w-100" type="submit">Save encrypted</button></form></details></td><?php endif; ?></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="card-body small text-secondary pt-2">Never enter marketplace login passwords, banking passwords, PINs or OTPs — only API credentials issued for applications. Credentials are shared with the seller account's credential list (Phase 8B), where they can be rotated or revoked.<?= $err('secret_value') ?><?= $err('credential_type') ?></div>
    </div>

    <?php if ($oauth): ?>
    <div class="card app-card mb-4"><div class="card-header">2 · Authorize the account</div><div class="card-body">
        <dl class="detail-grid">
            <div><dt>Authorization</dt><dd><?= V::auth($i['auth_status']) ?><?= $i['authorized_at'] ? '<span class="d-block small text-secondary fw-normal">by ' . e($i['authorized_by_name'] ?? '?') . ' on ' . e(format_datetime($i['authorized_at'])) . '</span>' : '' ?></dd></div>
            <?php if ($i['external_account_ref']): ?><div><dt>Authorized account</dt><dd class="text-mono small"><?= e($i['external_account_ref']) ?></dd></div><?php endif; ?>
            <div><dt>Access token</dt><dd class="fw-normal"><?= $i['access_token_hint'] ? '<span class="text-mono">' . e($i['access_token_hint']) . '</span> · ' . ($i['access_expires_at'] ? 'expires ' . e(format_datetime($i['access_expires_at'])) : 'no expiry reported') : '<span class="text-secondary">None</span>' ?><span class="d-block small text-secondary">Refreshed automatically before it expires<?= $i['last_refreshed_at'] ? ' · last ' . e(format_datetime($i['last_refreshed_at'])) : '' ?></span></dd></div>
            <div><dt>Refresh token</dt><dd class="fw-normal"><?= $i['refresh_token_hint'] ? '<span class="text-mono">' . e($i['refresh_token_hint']) . '</span>' . ($i['refresh_expires_at'] ? ' · expires ' . e(format_datetime($i['refresh_expires_at'])) : '') : '<span class="text-secondary">' . ($adapter->key() === 'amazon_sp_api' ? 'None from an authorization — a self-authorization refresh token credential is used if present' : 'None') . '</span>' ?></dd></div>
            <?php if ($i['scopes']): ?><div><dt>Granted scopes</dt><dd class="small text-mono text-break fw-normal"><?= e($i['scopes']) ?></dd></div><?php endif; ?>
            <?php if ($i['last_auth_error']): ?><div><dt>Last problem</dt><dd class="small text-danger fw-normal"><?= e($i['last_auth_error']) ?> (<?= (int) $i['auth_failures'] ?> failure<?= (int) $i['auth_failures'] === 1 ? '' : 's' ?>)</dd></div><?php endif; ?>
        </dl>
        <?php if (!$archived && $i['environment'] !== 'fixture'): ?>
        <div class="d-flex flex-wrap gap-2">
            <?php if ($canAuthorize): ?><form method="post" action="<?= e(route('ecommerce.integrations.authorize', ['id' => $iid])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="external-link" class="icon-sm"></i><?= $i['auth_status'] === 'authorized' ? 'Reauthorize' : 'Authorize on ' . e($adapter->key() === 'shopify' ? 'Shopify' : 'Seller Central') ?></button></form><?php endif; ?>
            <?php if ($canCredentials && can($P . 'reauthorize_accounts') && $i['auth_status'] !== 'not_authorized' && $i['auth_status'] !== 'revoked'): ?>
                <details class="inline-edit"><summary class="btn btn-light text-danger"><i data-lucide="unplug"></i>Remove authorization</summary>
                    <form method="post" action="<?= e(route('ecommerce.integrations.revoke', ['id' => $iid])) ?>" class="inline-edit-body"><?= csrf_field() ?><p class="small text-secondary mb-2">The stored tokens are erased. Remove the app on the marketplace too if it must stop working.</p>
                        <input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Remove authorization</button></form></details><?php endif; ?>
        </div>
        <p class="small text-secondary mt-3 mb-0">You are sent to the marketplace to approve access, then back to the ERP. The request carries a one-time state tied to you that expires after 10 minutes<?= $adapter->key() === 'shopify' ? '; Shopify\'s HMAC signature on the reply is checked with the client secret' : '' ?>. Callback URL to register in the app: <span class="text-mono text-break"><?= e($callbackUrl) ?></span><?= str_starts_with($callbackUrl, 'https://') ? '' : ' <b class="text-danger">— must be HTTPS (set APP_URL)</b>' ?></p>
        <?php elseif ($i['environment'] === 'fixture'): ?><p class="small text-secondary mb-0">Test-fixture integrations have no consent page. “Test connection” uses the recorded responses.</p><?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div class="card app-card mb-4"><div class="card-header"><?= $oauth ? '3' : '2' ?> · Verify</div><div class="card-body">
        <p class="small mb-3">A read-only API call proves the credentials work. Only a successful call marks the integration — and the seller account — as connected.</p>
        <?php if (!$archived && can($P . 'configure_api')): ?><form method="post" action="<?= e(route('ecommerce.integrations.test', ['id' => $iid])) ?>" data-loading><?= csrf_field() ?><button class="btn btn-outline-primary" type="submit"><i data-lucide="plug-zap" class="icon-sm"></i>Test connection</button></form><?php endif; ?>
    </div></div>
</div>
<div class="col-xl-5"><div class="card app-card"><div class="card-header">How <?= e($adapter->name()) ?> authenticates</div><div class="card-body small">
    <?php if ($adapter->key() === 'shopify'): ?>
        <ol class="ps-3 mb-2"><li>Create an app in the Shopify Dev Dashboard (or Partner Dashboard) with the scopes the ERP needs and the callback URL shown here.</li><li>Save its client ID and client secret above.</li><li>Click Authorize: Shopify asks the store owner to install the app and returns an expiring offline token (1 hour) with a refresh token; the ERP refreshes it automatically.</li><li>Test the connection.</li></ol>
    <?php elseif ($adapter->key() === 'woocommerce'): ?>
        <ol class="ps-3 mb-2"><li>In WordPress: WooCommerce → Settings → Advanced → REST API → Add key, for a user allowed to manage products and orders, with <b>Read/Write</b> permission.</li><li>Save the consumer key and consumer secret above (WooCommerce shows the secret only once).</li><li>Test the connection. Calls use HTTP Basic authentication over HTTPS only.</li><li>For webhooks, also save the webhook secret you enter in WooCommerce → Settings → Advanced → Webhooks.</li></ol>
    <?php else: ?>
        <ol class="ps-3 mb-2"><li>Register an SP-API application (Solution Provider Portal / Developer Central) with the Product Listing and Inventory &amp; Order Tracking roles.</li><li>Save the LWA client identifier and client secret above.</li><li><b>Public app:</b> set the application ID in settings and click Authorize — the seller approves in Seller Central and the ERP exchanges the code for a refresh token.<br><b>Private app:</b> self-authorize in Seller Central and save the refresh token as a credential instead.</li><li>Test the connection. Access tokens (1 hour) are fetched from Login with Amazon as needed.</li></ol>
    <?php endif; ?>
    <p class="mb-1 fw-semibold">Official documentation</p><ul class="ps-3 mb-0"><?php foreach ($adapter->docs() as $label => $url): ?><li><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer"><?= e($label) ?></a></li><?php endforeach; ?></ul>
</div></div></div>
</div>
