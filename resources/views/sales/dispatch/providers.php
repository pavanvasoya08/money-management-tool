<?php
/**
 * Shipping providers (couriers, aggregators, transporters). Providers are master data entered by users; every
 * provider uses the manual adapter — no courier API is connected.
 * @var list<array<string, mixed>> $providers @var array<string, mixed>|null $edit @var bool $new @var array<string, \App\Services\Sales\Shipping\ShippingAdapterInterface> $adapters
 */
use App\Services\Sales\DispatchService;
use App\Support\SalesView;

$canManage = can('sales_dispatch.manage_providers');
$form = $canManage && ($edit !== null || $new);
$e = $edit ?? ['id' => 0, 'code' => '', 'name' => '', 'provider_type' => 'courier', 'tracking_url_template' => '', 'contact_name' => '', 'contact_phone' => '', 'contact_email' => '', 'notes' => '', 'status' => 'active'];
$v = static fn (string $k): string => (string) old($k, $e[$k] ?? '');
?>
<div class="page-head">
    <div><h1>Shipping providers</h1><p>Couriers and logistics partners you ship with. AWB and tracking are entered by hand; a tracking link can be built from the AWB.</p></div>
    <div class="page-actions"><?php if ($canManage): ?><a class="btn btn-primary" href="<?= e(route('sales.providers.index', ['new' => 1])) ?>"><i data-lucide="plus" class="icon-sm"></i>New provider</a><?php endif; ?></div>
</div>
<div class="alert alert-info small"><i data-lucide="plug-zap" class="icon-sm"></i> No live courier integration is installed. <?php foreach ($adapters as $a): ?><b><?= e($a->label()) ?></b><?= $a->isLive() ? ' (live)' : ' — manual entry' ?>. <?php endforeach; ?>Booking, label generation and automatic tracking need an official courier API adapter (future phase).</div>
<div class="row g-4">
    <div class="col-xl-<?= $form ? '7' : '12' ?>"><div class="card app-card list-card">
        <?php if ($providers === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'building-2', 'text' => 'No providers yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Provider</th><th>Type</th><th>Tracking link</th><th>Contact</th><th class="text-end">Dispatches</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($providers as $p): ?><tr><td data-label="Provider"><?= $canManage ? '<a class="fw-semibold" href="' . e(route('sales.providers.index', ['edit' => $p['id']])) . '">' . e($p['name']) . '</a>' : '<span class="fw-semibold">' . e($p['name']) . '</span>' ?><span class="d-block small text-mono text-secondary"><?= e($p['code']) ?></span></td>
                <td data-label="Type"><?= e(DispatchService::PROVIDER_TYPES[$p['provider_type']] ?? $p['provider_type']) ?></td><td data-label="Tracking" class="small"><?= $p['tracking_url_template'] ? 'Yes' : '—' ?></td>
                <td data-label="Contact" class="small"><?= e(trim(($p['contact_name'] ?? '') . ' ' . ($p['contact_phone'] ?? ''))) ?: '—' ?></td><td data-label="Dispatches" class="text-end"><?= (int) $p['dispatches'] ?></td><td data-label="Status"><?= SalesView::pill((string) $p['status']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <?php if ($form): ?><div class="col-xl-5"><div class="card app-card"><div class="card-header"><?= $edit === null ? 'New provider' : 'Edit ' . e($edit['name']) ?></div><div class="card-body">
        <form method="post" action="<?= e(route('sales.providers.save')) ?>" class="row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
            <div class="col-md-4"><label class="form-label" for="p-code">Code</label><input class="form-control text-mono<?= invalid('code') ?>" id="p-code" name="code" value="<?= e($v('code')) ?>" maxlength="30" required><?= $view->partial('partials/field-error', ['field' => 'code']) ?></div>
            <div class="col-md-8"><label class="form-label" for="p-name">Name</label><input class="form-control<?= invalid('name') ?>" id="p-name" name="name" value="<?= e($v('name')) ?>" maxlength="100" required><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
            <div class="col-md-6"><label class="form-label" for="p-type">Type</label><select class="form-select" id="p-type" name="provider_type"><?php foreach (DispatchService::PROVIDER_TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('provider_type') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label" for="p-status">Status</label><select class="form-select" id="p-status" name="status"><option value="active" <?= $v('status') === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $v('status') === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            <div class="col-12"><label class="form-label" for="p-url">Tracking page URL</label><input class="form-control<?= invalid('tracking_url_template') ?>" id="p-url" name="tracking_url_template" value="<?= e($v('tracking_url_template')) ?>" maxlength="255" placeholder="https://courier.example/track?awb={awb}"><?= $view->partial('partials/field-error', ['field' => 'tracking_url_template']) ?>
                <div class="form-text">Must start with https:// and contain {awb}. It only opens the courier's public page; nothing is fetched.</div></div>
            <div class="col-md-4"><label class="form-label" for="p-cn">Contact</label><input class="form-control" id="p-cn" name="contact_name" value="<?= e($v('contact_name')) ?>" maxlength="100"></div>
            <div class="col-md-4"><label class="form-label" for="p-cp">Phone</label><input class="form-control" id="p-cp" name="contact_phone" value="<?= e($v('contact_phone')) ?>" maxlength="30"></div>
            <div class="col-md-4"><label class="form-label" for="p-ce">E-mail</label><input class="form-control<?= invalid('contact_email') ?>" type="email" id="p-ce" name="contact_email" value="<?= e($v('contact_email')) ?>" maxlength="150"><?= $view->partial('partials/field-error', ['field' => 'contact_email']) ?></div>
            <div class="col-12"><label class="form-label" for="p-n">Notes</label><input class="form-control" id="p-n" name="notes" value="<?= e($v('notes')) ?>" maxlength="2000" placeholder="e.g. pickup cut-off 5 pm, account manager"></div>
            <div class="col-12 small text-secondary">Never store courier portal passwords or API keys here.</div>
            <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save provider</button><a class="btn btn-light" href="<?= e(route('sales.providers.index')) ?>">Close</a></div>
        </form></div></div></div><?php endif; ?>
</div>
