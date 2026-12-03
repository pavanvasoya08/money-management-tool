<?php
/**
 * New / edit package. Only verified picked quantities that are not yet in another package can be packed.
 * @var array<string, mixed> $order @var array<string, mixed>|null $package @var list<array<string, mixed>> $avail @var array<int, array<string, mixed>> $current @var int $wh @var array<string, mixed>|null $warehouse
 */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;

$isNew = $package === null;
$p = $package ?? ['package_type' => 'box', 'weight_kg' => '', 'length_cm' => '', 'width_cm' => '', 'height_cm' => '', 'notes' => ''];
$num = static fn (mixed $v): string => $v === null || $v === '' ? '' : rtrim(rtrim((string) $v, '0'), '.');
$v = static fn (string $k) => (string) old($k, $num($p[$k] ?? ''));
?>
<div class="page-head">
    <div><h1><?= $isNew ? 'New package' : 'Edit ' . e($package['package_ref']) ?></h1><p>Order <span class="text-mono"><?= e($order['order_number']) ?></span> · <?= e(($warehouse['code'] ?? '') . ' · ' . ($warehouse['name'] ?? '')) ?></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e($isNew ? route('sales.packing.index') : route('sales.packages.show', ['id' => $package['id']])) ?>">Cancel</a></div>
</div>
<?php if ($avail === [] && $current === []): ?><div class="alert alert-info"><i data-lucide="info" class="icon-sm"></i> Nothing to pack: there are no verified picked quantities left in this warehouse for the order. Verify the picking list first.</div><?php return; endif; ?>
<form method="post" action="<?= e($isNew ? route('sales.packages.store', ['id' => $order['id']]) : route('sales.packages.update', ['id' => $package['id']])) ?>" data-loading><?= csrf_field() ?><input type="hidden" name="warehouse_id" value="<?= (int) $wh ?>">
    <div class="card app-card mb-4"><div class="card-header">Package</div><div class="card-body row g-3">
        <div class="col-md-3"><label class="form-label" for="p-type">Type</label><select class="form-select" id="p-type" name="package_type"><?php foreach (FulfillmentService::PACKAGE_TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= (string) old('package_type', $p['package_type']) === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label class="form-label" for="p-w">Weight (kg)</label><input class="form-control<?= invalid('weight_kg') ?>" id="p-w" name="weight_kg" value="<?= e($v('weight_kg')) ?>" inputmode="decimal"><?= $view->partial('partials/field-error', ['field' => 'weight_kg']) ?></div>
        <div class="col-md-2"><label class="form-label" for="p-l">Length (cm)</label><input class="form-control<?= invalid('length_cm') ?>" id="p-l" name="length_cm" value="<?= e($v('length_cm')) ?>" inputmode="decimal"><?= $view->partial('partials/field-error', ['field' => 'length_cm']) ?></div>
        <div class="col-md-2"><label class="form-label" for="p-wd">Width (cm)</label><input class="form-control<?= invalid('width_cm') ?>" id="p-wd" name="width_cm" value="<?= e($v('width_cm')) ?>" inputmode="decimal"><?= $view->partial('partials/field-error', ['field' => 'width_cm']) ?></div>
        <div class="col-md-3"><label class="form-label" for="p-h">Height (cm)</label><input class="form-control<?= invalid('height_cm') ?>" id="p-h" name="height_cm" value="<?= e($v('height_cm')) ?>" inputmode="decimal"><?= $view->partial('partials/field-error', ['field' => 'height_cm']) ?></div>
        <div class="col-12"><label class="form-label" for="p-n">Notes</label><input class="form-control" id="p-n" name="notes" value="<?= e((string) old('notes', $p['notes'] ?? '')) ?>" maxlength="2000" placeholder="e.g. fragile, bubble-wrapped"></div>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">What goes in this package</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Item</th><th>Picked from</th><th class="text-end">Available to pack</th><th>Pack now</th><th>Serials</th></tr></thead><tbody>
            <?php $shown = []; foreach ($avail as $a): $pid = (int) $a['id']; $shown[$pid] = true; $c = $current[$pid] ?? null; ?><tr>
                <td data-label="Item"><span class="fw-semibold"><?= e($a['product_name']) ?></span><span class="d-block small text-mono text-secondary"><?= e($a['sku'] ?? '') ?> · line <?= (int) $a['line_no'] ?></span></td>
                <td data-label="Picked from" class="small"><span class="text-mono"><?= e($a['picking_no']) ?></span><?= $a['location_code'] ? ' · ' . e($a['location_code']) : '' ?><?= $a['batch_no'] ? '<span class="d-block">Batch ' . e($a['batch_no']) . '</span>' : '' ?></td>
                <td data-label="Available" class="text-end"><?= e(Qty::format($a['left'])) ?> <span class="small text-secondary"><?= e($a['unit']) ?></span></td>
                <td data-label="Pack now" class="qty-col"><input class="form-control form-control-sm text-end<?= invalid("items.{$pid}.quantity") ?>" name="items[<?= $pid ?>][quantity]" value="<?= e($c !== null ? Qty::toInput(Qty::fromDb($c['quantity'])) : Qty::toInput($a['left'])) ?>" inputmode="decimal" aria-label="Quantity to pack"><?= $view->partial('partials/field-error', ['field' => "items.{$pid}.quantity"]) ?></td>
                <td data-label="Serials"><?php if (trim((string) $a['serial_numbers']) !== ''): ?><textarea class="form-control form-control-sm<?= invalid("items.{$pid}.serial_numbers") ?>" name="items[<?= $pid ?>][serial_numbers]" rows="2" aria-label="Serial numbers"><?= e($c['serial_numbers'] ?? $a['serial_numbers']) ?></textarea><?= $view->partial('partials/field-error', ['field' => "items.{$pid}.serial_numbers"]) ?><?php else: ?>—<?php endif; ?></td>
            </tr><?php endforeach; ?></tbody></table></div>
        <div class="card-body small text-secondary border-top">Set 0 to leave a line out. Partial packing is fine — the rest can go into another package.</div>
    </div>
    <?= $view->partial('partials/field-error', ['field' => 'items']) ?>
    <button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i><?= $isNew ? 'Start package' : 'Save package' ?></button>
</form>
