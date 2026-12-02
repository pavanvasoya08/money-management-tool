<?php
/**
 * One imported order. Buyer data is decrypted for authorised users only; the raw payload is shown masked on request.
 * @var array<string, mixed> $o @var array<string, mixed> $i @var list<array<string, mixed>> $items @var array<string, string> $customer @var array<mixed>|null $raw
 */
use App\Support\IntegrationView as V;

$cur = (string) $o['currency'];
?>
<div class="page-head">
    <div><h1>Order <?= e($o['external_order_id']) ?> <?= V::env((string) $o['environment']) ?></h1><p><?= e($o['integration_name']) ?> · <?= e($o['account_name']) ?> · imported <?= V::when($o['first_seen_at']) ?><?= (int) $o['revision'] > 1 ? ', updated ' . ((int) $o['revision'] - 1) . '× (last ' . V::when($o['last_seen_at']) . ')' : '' ?></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('ecommerce.integrations.orders', ['integration' => $o['integration_id']])) ?>"><i data-lucide="arrow-left" class="icon-sm"></i>Imported orders</a></div>
</div>
<?php if ($o['validation_errors']): ?><div class="alert alert-<?= $o['import_status'] === 'needs_review' ? 'warning' : 'secondary' ?> small"><b><?= $o['import_status'] === 'needs_review' ? 'Needs review:' : 'Notes:' ?></b><ul class="mb-0 ps-3"><?php foreach (explode("\n", (string) $o['validation_errors']) as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul></div><?php endif; ?>
<div class="row g-4">
<div class="col-xl-4">
    <div class="card app-card mb-4"><div class="card-header">Import</div><div class="card-body">
        <dl class="detail-stack">
            <div><dt>Status</dt><dd><?= V::order((string) $o['import_status']) ?></dd></div>
            <div><dt>Idempotency key</dt><dd class="text-mono small fw-normal text-break"><?= e($o['idempotency_key']) ?></dd></div>
            <div><dt>Sales order</dt><dd class="fw-normal small"><?= $o['ingestion_ref'] ? e($o['ingestion_ref']) : ($o['import_status'] === 'pending_ingestion' ? 'Not created yet — run Sales → Order Imports.' : '—') ?></dd></div>
        </dl>
        <?php if ($o['import_status'] !== 'ingested' && $o['import_status'] !== 'ignored'): ?><div class="d-grid gap-2 mt-3">
            <form method="post" action="<?= e(route('ecommerce.integrations.orders.revalidate', ['order' => $o['id']])) ?>"><?= csrf_field() ?><button class="btn btn-light w-100" type="submit"><i data-lucide="refresh-cw" class="icon-sm"></i>Check again (after mapping SKUs)</button></form>
            <details class="inline-edit w-100"><summary class="btn btn-light w-100">Ignore order</summary><form method="post" action="<?= e(route('ecommerce.integrations.orders.ignore', ['order' => $o['id']])) ?>" class="inline-edit-body"><?= csrf_field() ?>
                <p class="small text-secondary mb-2">Ignored orders are never offered to order management. The record is kept.</p><input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Ignore</button></form></details>
        </div><?php endif; ?>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">Marketplace</div><div class="card-body">
        <dl class="detail-stack">
            <div><dt>Ordered</dt><dd><?= V::when($o['order_date']) ?></dd></div>
            <div><dt>Status</dt><dd class="fw-normal"><?= e((string) $o['order_status']) ?> · payment <?= e((string) ($o['payment_status'] ?? '—')) ?> · fulfilment <?= e((string) ($o['fulfillment_status'] ?? '—')) ?><?= $o['fulfillment_channel'] ? ' (' . e($o['fulfillment_channel']) . ')' : '' ?></dd></div>
            <div><dt>Buyer</dt><dd class="fw-normal"><?= e($customer['name'] ?? '—') ?><span class="d-block small text-secondary">Encrypted at rest · only the name is kept</span></dd></div>
            <div><dt>Ship to</dt><dd class="fw-normal"><?= e(trim(implode(', ', array_filter([$o['ship_city'], $o['ship_state'], $o['ship_postal_code'], $o['ship_country']])))) ?: '—' ?></dd></div>
        </dl></div></div>
</div>
<div class="col-xl-8">
    <div class="card app-card mb-4"><div class="card-header">Items</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Item</th><th>ERP product</th><th class="text-end">Qty</th><th class="text-end">Unit price</th><th class="text-end">Discount</th><th class="text-end">Tax</th><th class="text-end">Line total</th></tr></thead><tbody>
        <?php foreach ($items as $it): ?><tr><td data-label="Item"><b class="text-mono"><?= e((string) $it['sku']) ?></b><span class="d-block small"><?= e((string) $it['title']) ?></span></td>
            <td data-label="ERP product"><?= $it['product_id'] ? e($it['product_name']) . ($it['variant_name'] ? ' — ' . e($it['variant_name']) : '') : '<span class="text-warning-emphasis small">No approved mapping</span>' ?></td>
            <td data-label="Qty" class="text-end"><?= V::qty($it['quantity']) ?></td><td data-label="Unit price" class="text-end"><?= V::money($it['unit_price'], $cur) ?></td>
            <td data-label="Discount" class="text-end"><?= V::money($it['discount'], $cur) ?></td><td data-label="Tax" class="text-end"><?= V::money($it['tax'], $cur) ?></td><td data-label="Line total" class="text-end"><?= V::money($it['line_total'], $cur) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="card-body"><dl class="detail-grid mb-0">
            <div><dt>Items</dt><dd><?= V::money($o['items_total'], $cur) ?></dd></div><div><dt>Discounts</dt><dd><?= V::money($o['discount_total'], $cur) ?></dd></div>
            <div><dt>Tax</dt><dd><?= V::money($o['tax_total'], $cur) ?></dd></div><div><dt>Shipping</dt><dd><?= V::money($o['shipping_total'], $cur) ?></dd></div>
            <div><dt>Marketplace fees</dt><dd><?= $o['fee_total'] !== null ? V::money($o['fee_total'], $cur) : '<span class="text-secondary fw-normal">Not reported on the order (settlements, Phase 10)</span>' ?></dd></div>
            <div><dt>Order total</dt><dd class="fs-5"><?= V::money($o['grand_total'], $cur) ?></dd></div>
        </dl></div></div>
    <div class="card app-card"><div class="card-header">Raw marketplace data<?php if ($raw === null): ?><a class="small fw-normal ms-auto" href="<?= e(route('ecommerce.integrations.orders.show', ['order' => $o['id'], 'raw' => 1])) ?>">Show (masked)</a><?php endif; ?></div>
        <div class="card-body"><?php if ($raw === null): ?><p class="small text-secondary mb-0">Stored encrypted. Viewing it is logged; contact details and secrets are masked.</p><?php else: ?><pre class="small mb-0 text-wrap text-break"><?= e((string) json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?></pre><?php endif; ?></div></div>
</div>
</div>
