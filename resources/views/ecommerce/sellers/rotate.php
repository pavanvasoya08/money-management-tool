<?php
/** Rotate one credential: enter the new value; the previous encrypted value is erased. @var array<string, mixed> $a @var array<string, mixed> $c @var array<string, string> $types @var string|null $vaultProblem */
use App\Support\SellerView;

$err = static fn (string $f): string => $view->partial('partials/field-error', ['field' => $f]);
?>
<div class="page-head"><div><h1>Rotate credential</h1><p><?= e($a['account_code'] . ' · ' . $a['name']) ?></p></div></div>
<div class="row g-4">
    <div class="col-xl-7">
        <?php if ($vaultProblem !== null): ?><div class="alert alert-warning small"><?= e($vaultProblem) ?></div><?php endif; ?>
        <form class="card app-card" method="post" action="<?= e(route('ecommerce.sellers.credentials.rotate.save', ['id' => $a['id'], 'cred' => $c['id']])) ?>" autocomplete="off" data-loading><?= csrf_field() ?>
            <div class="card-header">New value for <?= e($types[$c['credential_type']] ?? $c['credential_type']) ?> · <?= e($c['label']) ?></div>
            <div class="card-body row g-3">
                <div class="col-12"><label class="form-label" for="rt-val">New value <span class="text-danger">*</span></label><input class="form-control text-mono<?= invalid('secret_value') ?>" type="password" id="rt-val" name="secret_value" required maxlength="4096" autocomplete="new-password" spellcheck="false"><?= $err('secret_value') ?>
                    <div class="form-text">Generate the new key or token at the marketplace first, then paste it here.</div></div>
                <div class="col-md-5"><label class="form-label" for="rt-exp">Expires</label><input class="form-control<?= invalid('expires_at') ?>" type="date" id="rt-exp" name="expires_at" min="<?= e(\App\Support\BusinessDate::today()) ?>"><?= $err('expires_at') ?></div>
                <div class="col-md-7"><label class="form-label" for="rt-reason">Reason <span class="text-danger">*</span></label><input class="form-control<?= invalid('reason') ?>" id="rt-reason" name="reason" maxlength="255" required placeholder="Scheduled rotation, token refreshed, suspected exposure …" value="<?= e((string) old('reason')) ?>"><?= $err('reason') ?></div>
            </div>
            <div class="card-footer d-flex justify-content-end gap-2"><a class="btn btn-light" href="<?= e(route('ecommerce.sellers.show', ['id' => $a['id'], 'tab' => 'credentials'])) ?>">Cancel</a><button class="btn btn-primary" type="submit"<?= $vaultProblem !== null ? ' disabled' : '' ?>><i data-lucide="refresh-cw" class="icon-sm"></i>Rotate credential</button></div>
        </form>
    </div>
    <div class="col-xl-5"><div class="card app-card"><div class="card-body small">
        <h2 class="h6">Current version</h2>
        <dl class="detail-stack mb-3"><div><dt>Stored value</dt><dd class="text-mono"><?= e($c['masked_hint']) ?> (<?= (int) $c['secret_length'] ?> characters)</dd></div>
            <div><dt>Version</dt><dd><?= (int) $c['version'] ?></dd></div><div><dt>Expires</dt><dd><?= SellerView::expiry($c['expires_at']) ?></dd></div>
            <div><dt>Saved</dt><dd><?= e($c['created_by_name'] ?? '—') ?> · <?= e(format_datetime($c['created_at'])) ?></dd></div></dl>
        <h2 class="h6">What happens</h2>
        <ul class="ps-3 mb-0"><li>The new value is encrypted and saved as version <?= (int) $c['version'] + 1 ?>.</li><li>The current encrypted value is erased; its record stays in the history as “rotated”.</li>
            <li>The same value cannot be saved again.</li><li>Revoke the old key at the marketplace too — this ERP does not contact the marketplace.</li></ul>
    </div></div></div>
</div>
