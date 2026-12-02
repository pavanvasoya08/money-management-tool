<?php
/**
 * Inventory sync: what each mapped listing may be offered, the push history and the conflict queue.
 * @var array<string, string> $f @var list<array<string, mixed>> $records @var list<array<string, mixed>> $conflicts @var array<int, string> $integrations
 * @var array<string, mixed>|null $integration @var list<array<string, mixed>> $preview @var list<array<string, mixed>> $warehouses
 */
use App\Services\Integrations\ConflictService;
use App\Support\IntegrationView as V;
use App\Support\Qty;

$P = 'marketplace_integrations.';
$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$here = '/ecommerce/integrations/inventory' . ($_SERVER['QUERY_STRING'] ?? '' ? '?' . $_SERVER['QUERY_STRING'] : '');
$q = static fn (int $v): string => Qty::format($v);
?>
<div class="page-head">
    <div><h1>Inventory sync</h1><p>The ERP sends each marketplace only what it may sell — never the physical stock — and never changes stock itself. Differences made on the marketplace go to the conflict queue instead of being overwritten.</p></div>
</div>
<form class="card app-card mb-4" method="get" action="<?= e(route('ecommerce.integrations.inventory')) ?>">
    <div class="card-body row g-2 align-items-end">
        <div class="col-md-6 col-xl-4"><label class="form-label small" for="f-int">Integration</label><select class="form-select" id="f-int" name="integration"><option value="">All integrations</option><?php foreach ($integrations as $k => $l): ?><option value="<?= (int) $k ?>" <?= $sel('integration', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3 col-xl-2"><label class="form-label small" for="f-st">Push result</label><select class="form-select" id="f-st" name="status"><option value="">Any</option><?php foreach (['pushed', 'unchanged', 'conflict', 'skipped', 'failed'] as $s): ?><option value="<?= e($s) ?>" <?= $sel('status', $s) ?>><?= e(ucfirst($s)) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3 col-xl-2"><button class="btn btn-primary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button></div>
    </div>
</form>

<div class="card app-card mb-4"><div class="card-header">Conflict queue<span class="small fw-normal text-secondary ms-auto"><?= count($conflicts) ?> open</span></div>
    <?php if ($conflicts === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => 'No open conflicts.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Listing</th><th>Field</th><th>ERP</th><th>Marketplace</th><th class="text-end">Decide</th></tr></thead><tbody>
    <?php foreach ($conflicts as $c): ?><tr>
        <td data-label="Listing"><b class="text-mono"><?= e((string) $c['sku']) ?></b><span class="d-block small text-secondary"><?= e($c['integration_name']) ?><?= $c['product_name'] ? ' · ' . e($c['product_name']) : '' ?> · since <?= V::when($c['created_at']) ?></span></td>
        <td data-label="Field"><?= e(ConflictService::FIELDS[$c['field']] ?? $c['field']) ?></td><td data-label="ERP" class="small"><?= e((string) $c['erp_value']) ?></td><td data-label="Marketplace" class="small"><?= e((string) $c['marketplace_value']) ?></td>
        <td class="text-end"><?php if (can($P . 'sync_inventory')): ?><details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-outline-primary">Resolve</summary>
            <form method="post" action="<?= e(route('ecommerce.integrations.conflicts.resolve', ['conflict' => $c['id']])) ?>" class="inline-edit-body text-start"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>">
                <?php if ($c['field'] === 'inventory_quantity'): ?>
                <div class="form-check small"><input class="form-check-input" type="radio" name="decision" value="erp" id="d1-<?= (int) $c['id'] ?>" required><label class="form-check-label" for="d1-<?= (int) $c['id'] ?>">Push the ERP quantity (overwrites the marketplace)</label></div>
                <div class="form-check small"><input class="form-check-input" type="radio" name="decision" value="marketplace" id="d2-<?= (int) $c['id'] ?>"><label class="form-check-label" for="d2-<?= (int) $c['id'] ?>">Keep the marketplace quantity and stop inventory sync for this listing</label></div>
                <?php else: ?>
                <div class="form-check small"><input class="form-check-input" type="radio" name="decision" value="erp" id="d1-<?= (int) $c['id'] ?>" required><label class="form-check-label" for="d1-<?= (int) $c['id'] ?>">Keep the mapping (accept the new marketplace SKU)</label></div>
                <div class="form-check small"><input class="form-check-input" type="radio" name="decision" value="marketplace" id="d2-<?= (int) $c['id'] ?>"><label class="form-check-label" for="d2-<?= (int) $c['id'] ?>">End the mapping (map the listing again)</label></div>
                <?php endif; ?>
                <div class="form-check small mb-2"><input class="form-check-input" type="radio" name="decision" value="dismiss" id="d3-<?= (int) $c['id'] ?>"><label class="form-check-label" for="d3-<?= (int) $c['id'] ?>">Dismiss (no change)</label></div>
                <input class="form-control form-control-sm mb-2" name="note" placeholder="Resolution note (required)" required maxlength="255" aria-label="Resolution note"><button class="btn btn-sm btn-primary w-100" type="submit">Resolve</button></form></details><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>

<?php if ($integration !== null): ?>
<div class="card app-card mb-4"><div class="card-header">What <?= e($integration['name']) ?> may offer now<?php if ($integration['status'] === 'active' && (int) $integration['inventory_sync_enabled'] && can($P . 'sync_inventory')): ?>
    <form method="post" action="<?= e(route('ecommerce.integrations.sync', ['id' => $integration['id']])) ?>" class="ms-auto" data-loading><?= csrf_field() ?><input type="hidden" name="job_type" value="inventory_push"><input type="hidden" name="mode" value="full"><button class="btn btn-sm btn-primary" type="submit"><i data-lucide="upload" class="icon-sm"></i>Sync inventory now</button></form><?php endif; ?></div>
    <div class="card-body pb-0 small text-secondary">Counted warehouses (seller-account mapping): <?= $warehouses === [] ? '<b class="text-danger">none — nothing is offered</b>' : e(implode(', ', array_map(static fn ($w) => $w['code'] . ' ' . $w['name'], $warehouses))) ?>.</div>
    <?php if ($preview === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'link', 'text' => 'No approved mappings with inventory sync.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Listing</th><th class="text-end">Sellable</th><th class="text-end">Reserved / held</th><th class="text-end">Free</th><th class="text-end">Safety</th><th class="text-end">Limit</th><th class="text-end">Offered</th><th class="text-end">On marketplace</th><th></th></tr></thead><tbody>
    <?php foreach ($preview as $m): $c = $m['calc']; ?><tr>
        <td data-label="Listing"><b class="text-mono"><?= e((string) $m['listing_sku']) ?></b><span class="d-block small text-secondary">Mapping #<?= (int) $m['id'] ?></span></td>
        <td data-label="Sellable" class="text-end"><?= e($q($c['detail']['sellable'])) ?></td>
        <td data-label="Reserved / held" class="text-end small"><?= e($q($c['detail']['reserved'])) ?><?= $c['detail']['expired'] + $c['detail']['on_hold'] > 0 ? '<span class="d-block text-secondary">' . e($q($c['detail']['expired'] + $c['detail']['on_hold'])) . ' expired / on hold</span>' : '' ?></td>
        <td data-label="Free" class="text-end"><?= e($q($c['available'])) ?></td><td data-label="Safety" class="text-end"><?= e($q($c['safety'])) ?></td><td data-label="Limit" class="text-end"><?= $c['limit'] !== null ? e($q($c['limit'])) : '—' ?></td>
        <td data-label="Offered" class="text-end fw-semibold"><?= e($q($c['computed'])) ?></td><td data-label="On marketplace" class="text-end"><?= V::qty($m['marketplace_qty']) ?></td>
        <td class="text-end"><?php if (can($P . 'sync_inventory')): ?><details class="inline-edit d-inline-block"><summary class="btn btn-sm btn-light">Options</summary>
            <form method="post" action="<?= e(route('ecommerce.integrations.mappings.inventory', ['mapping' => $m['id']])) ?>" class="inline-edit-body text-start"><?= csrf_field() ?><input type="hidden" name="return_to" value="<?= e($here) ?>">
                <div class="form-check small mb-2"><input class="form-check-input" type="checkbox" name="inventory_sync" value="1" id="is-<?= (int) $m['id'] ?>" checked><label class="form-check-label" for="is-<?= (int) $m['id'] ?>">Sync this listing</label></div>
                <input class="form-control form-control-sm mb-2" name="safety_stock" inputmode="decimal" placeholder="Safety stock (integration default)" value="<?= $m['safety_stock_override'] !== null ? e(Qty::toInput(Qty::fromDb($m['safety_stock_override']))) : '' ?>" aria-label="Safety stock">
                <input class="form-control form-control-sm mb-2" name="max_qty" inputmode="decimal" placeholder="Limit (integration default)" value="<?= $m['max_qty_override'] !== null ? e(Qty::toInput(Qty::fromDb($m['max_qty_override']))) : '' ?>" aria-label="Limit">
                <button class="btn btn-sm btn-primary w-100" type="submit">Save</button></form></details><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
<?php endif; ?>

<div class="card app-card"><div class="card-header">Push history</div>
    <?php if ($records === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'boxes', 'text' => $integration === null ? 'No inventory pushes yet. Choose an integration to see what it may offer.' : 'No inventory pushes yet.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Listing</th><th class="text-end">Free</th><th class="text-end">Offered</th><th class="text-end">Marketplace before</th><th>Result</th><th>When</th></tr></thead><tbody>
    <?php foreach ($records as $r): ?><tr>
        <td data-label="Listing"><b class="text-mono"><?= e((string) $r['sku']) ?></b><span class="d-block small text-secondary"><?= e($r['product_name']) ?><?= $r['variant_name'] ? ' — ' . e($r['variant_name']) : '' ?> · <?= e($r['integration_name']) ?></span></td>
        <td data-label="Free" class="text-end"><?= V::qty($r['erp_available']) ?></td><td data-label="Offered" class="text-end fw-semibold"><?= V::qty($r['computed_qty']) ?></td><td data-label="Marketplace before" class="text-end"><?= V::qty($r['marketplace_qty_before']) ?></td>
        <td data-label="Result"><?= V::pill((string) $r['status']) ?><span class="d-block small text-secondary"><?= e(mb_strimwidth((string) $r['message'], 0, 120, '…')) ?></span><?php if ($r['job_id']): ?><a class="small" href="<?= e(route('ecommerce.integrations.jobs.show', ['job' => $r['job_id']])) ?>">Job #<?= (int) $r['job_id'] ?></a><?php endif; ?></td>
        <td data-label="When" class="small text-nowrap"><?= V::when($r['created_at']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</div>
