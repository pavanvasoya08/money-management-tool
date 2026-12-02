<?php
/**
 * Product mapping: marketplace listings ↔ ERP products / variants.
 * @var array<string, string> $f @var list<array<string, mixed>> $rows @var array<string, int> $counts @var array<int, string> $integrations @var array<string, mixed>|null $integration
 * @var list<array<string, mixed>> $history @var list<array<string, mixed>> $products @var list<array<string, mixed>> $variants
 */
use App\Services\Integrations\ProductMappingService;
use App\Support\IntegrationView as V;

$P = 'marketplace_integrations.';
$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$here = '/ecommerce/integrations/mappings' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$byProduct = [];
foreach ($variants as $v) {
    $byProduct[(int) $v['product_id']][] = $v;
}
$canMap = can($P . 'manage_product_mappings');
$canApprove = can($P . 'approve_product_mappings');
$fourEyes = (bool) \App\Core\App::settings()->get('integration_mapping_four_eyes', false);
$me = (int) (auth_user()['id'] ?? 0);
?>
<div class="page-head">
    <div><h1>Product mapping</h1><p>Link each marketplace listing to one ERP product or variant. Suggestions come only from an exact SKU match — never from similar names — and every mapping needs approval before it syncs.</p></div>
    <div class="page-actions"><?= $view->partial('partials/export-menu', ['url' => route('ecommerce.integrations.mappings.export', array_filter(['integration' => $f['integration'], 'state' => $f['state'] ?: 'unmapped']))]) ?></div>
</div>
<div class="card app-card mb-4"><div class="card-body"><div class="kpi-group product-kpis">
    <?php foreach ([['Listings', $counts['listings'], 'package', 'tone-blue', ''], ['Unmapped', $counts['unmapped'], 'link-2-off', 'tone-slate', 'unmapped'], ['SKU suggestions', $counts['suggested'], 'wand-sparkles', 'tone-violet', 'suggested'],
        ['Pending approval', $counts['pending'], 'hourglass', 'tone-amber', 'pending_approval'], ['Approved', $counts['approved'], 'circle-check', 'tone-green', 'approved']] as [$l, $v, $icon, $tone, $state]): ?>
        <a class="stat-card" href="<?= e(route('ecommerce.integrations.mappings', array_filter(['integration' => $f['integration'], 'state' => $state]))) ?>"><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($l) ?></span><span class="stat-value"><?= number_format($v) ?></span></a>
    <?php endforeach; ?>
</div></div></div>

<div class="card app-card list-card mb-4">
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('ecommerce.integrations.mappings')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="SKU, title, ASIN or external id" aria-label="Search listings"></div>
        <select class="form-select toolbar-select" name="integration" aria-label="Integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="state" aria-label="Mapping"><option value="">Any mapping state</option><option value="unmapped" <?= $sel('state', 'unmapped') ?>>Unmapped</option><?php foreach (['suggested', 'pending_approval', 'approved'] as $k): ?><option value="<?= e($k) ?>" <?= $sel('state', $k) ?>><?= e(ProductMappingService::STATUSES[$k]) ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
        <?php if (array_filter($f)): ?><a class="btn btn-link text-secondary" href="<?= e(route('ecommerce.integrations.mappings')) ?>">Clear</a><?php endif; ?>
    </form>
    <?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'link', 'text' => array_filter($f) ? 'No listings match these filters.' : 'No listings imported yet. Run “Import listings” on an active integration.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Marketplace listing</th><th>ERP product</th><th>Mapping</th><th class="text-end">Action</th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?><tr>
            <td data-label="Marketplace listing"><b class="text-mono"><?= e($r['sku'] ?? '— no SKU —') ?></b> <?= V::env((string) $r['environment']) ?><span class="d-block small"><?= e(mb_strimwidth((string) $r['title'], 0, 80, '…')) ?></span>
                <span class="d-block small text-secondary"><?= e($r['integration_name']) ?><?= $r['catalog_id'] ? ' · ASIN ' . e($r['catalog_id']) : '' ?> · <?= e((string) $r['listing_status']) ?><?= $r['marketplace_qty'] !== null ? ' · qty ' . V::qty($r['marketplace_qty']) : '' ?><?= $r['price'] !== null ? ' · ' . V::money($r['price'], $r['currency']) : '' ?></span></td>
            <td data-label="ERP product"><?php if ($r['mapping_id']): ?><?= e($r['product_name']) ?><?= $r['variant_name'] ? ' — ' . e($r['variant_name']) : '' ?><span class="d-block small text-secondary text-mono"><?= e($r['product_code']) ?> · SKU <?= e((string) $r['erp_sku']) ?></span><?php else: ?><span class="text-secondary">Not mapped</span><?php endif; ?></td>
            <td data-label="Mapping"><?= $r['mapping_status'] ? V::mapping((string) $r['mapping_status']) : V::pill('unknown', 'Unmapped') ?><?= $r['mapping_source'] === 'sku_suggestion' ? '<span class="d-block small text-secondary">Exact SKU match</span>' : '' ?></td>
            <td class="text-end">
                <?php if ($r['mapping_id'] && in_array($r['mapping_status'], ['suggested', 'pending_approval'], true) && $canApprove && !($fourEyes && $r['mapping_status'] === 'pending_approval' && (int) $r['mapping_created_by'] === $me)): ?>
                    <form method="post" action="<?= e(route('ecommerce.integrations.mappings.decide', ['mapping' => $r['mapping_id']])) ?>" class="d-inline"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><input type="hidden" name="decision" value="approved"><button class="btn btn-sm btn-primary" type="submit">Approve</button></form>
                    <details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-light">Reject</summary><form method="post" action="<?= e(route('ecommerce.integrations.mappings.decide', ['mapping' => $r['mapping_id']])) ?>" class="inline-edit-body text-start"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><input type="hidden" name="decision" value="rejected">
                        <input class="form-control form-control-sm mb-2" name="note" placeholder="Why (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">Reject mapping</button></form></details>
                <?php elseif ($r['mapping_id'] && $canMap): ?>
                    <details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-light">End</summary><form method="post" action="<?= e(route('ecommerce.integrations.mappings.end', ['mapping' => $r['mapping_id']])) ?>" class="inline-edit-body text-start"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>">
                        <p class="small text-secondary mb-2">The listing becomes unmapped; history is kept.</p><input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-danger w-100" type="submit">End mapping</button></form></details>
                <?php elseif (!$r['mapping_id'] && $canMap): ?>
                    <details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-outline-primary">Map</summary><form method="post" action="<?= e(route('ecommerce.integrations.mappings.store')) ?>" class="inline-edit-body text-start mapping-form"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>"><input type="hidden" name="listing_id" value="<?= (int) $r['id'] ?>">
                        <label class="form-label small" for="mp-<?= (int) $r['id'] ?>">Product / variant</label>
                        <select class="form-select form-select-sm mb-2" id="mp-<?= (int) $r['id'] ?>" name="target" required data-split-target><option value="">Choose…</option>
                            <?php foreach ($products as $p): $vs = $byProduct[(int) $p['id']] ?? []; ?><?php if ($vs === []): ?><option value="<?= (int) $p['id'] ?>:0"><?= e($p['name']) ?> (<?= e((string) ($p['sku'] ?? $p['product_code'])) ?>)</option><?php else: ?><optgroup label="<?= e($p['name']) ?>"><?php foreach ($vs as $v): ?><option value="<?= (int) $p['id'] ?>:<?= (int) $v['id'] ?>"><?= e($v['name']) ?> (<?= e((string) $v['sku']) ?>)</option><?php endforeach; ?></optgroup><?php endif; ?><?php endforeach; ?></select>
                        <input class="form-control form-control-sm mb-2" name="note" placeholder="Note (optional)" maxlength="255" aria-label="Note">
                        <?php if ($canApprove && !$fourEyes): ?><div class="form-check small mb-2"><input class="form-check-input" type="checkbox" id="ap-<?= (int) $r['id'] ?>" name="approve_now" value="1"><label class="form-check-label" for="ap-<?= (int) $r['id'] ?>">Approve now</label></div><?php endif; ?>
                        <button class="btn btn-sm btn-primary w-100" type="submit">Save mapping</button></form></details>
                <?php endif; ?></td></tr><?php endforeach; ?></tbody>
    </table></div><?php endif; ?>
</div>

<?php if ($integration !== null && $history !== []): ?>
<div class="card app-card"><div class="card-header">Mapping history — <?= e($integration['name']) ?></div>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Listing</th><th>Product</th><th>Change</th><th>Note</th><th>By</th><th>When</th></tr></thead><tbody>
    <?php foreach ($history as $h): ?><tr><td data-label="Listing" class="text-mono small"><?= e((string) $h['sku']) ?></td><td data-label="Product" class="small"><?= e($h['product_name']) ?></td>
        <td data-label="Change"><?= e(ucfirst(str_replace('_', ' ', $h['action']))) ?><?= $h['to_status'] ? '<span class="d-block small text-secondary">' . e(($h['from_status'] ? (ProductMappingService::STATUSES[$h['from_status']] ?? $h['from_status']) . ' → ' : '') . (ProductMappingService::STATUSES[$h['to_status']] ?? $h['to_status'])) . '</span>' : '' ?></td>
        <td data-label="Note" class="small"><?= e((string) $h['note']) ?></td><td data-label="By"><?= e($h['user_name'] ?? 'System') ?></td><td data-label="When" class="small text-nowrap"><?= V::when($h['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
<?php endif; ?>
