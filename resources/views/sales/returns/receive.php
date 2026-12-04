<?php
/** Receive returned goods at a warehouse. Nothing is posted to stock here. @var array<string, mixed> $r @var list<array<string, mixed>> $items @var list<array<string, mixed>> $warehouses @var array<int, array<string, string>> $prefill */
use App\Services\Sales\Returns\SalesReturnService;
use App\Support\BusinessDate;
use App\Support\Qty;
?>
<div class="page-head"><div><h1>Receive <?= e($r['return_no']) ?></h1><p>Record what arrived. Received goods wait for inspection — no stock is added until the inspection is completed.</p></div></div>
<form method="post" action="<?= e(route('sales.returns.receive', ['id' => $r['id']])) ?>" enctype="multipart/form-data" data-loading><?= csrf_field() ?>
<div class="card app-card mb-4"><div class="card-body row g-3">
    <div class="col-md-4"><label class="form-label" for="rv-wh">Receiving warehouse</label><select class="form-select<?= invalid('warehouse_id') ?>" id="rv-wh" name="warehouse_id"><?php foreach ($warehouses as $w): ?><option value="<?= (int) $w['id'] ?>" <?= (string) old('warehouse_id', (string) ($r['warehouse_id'] ?? '')) === (string) $w['id'] ? 'selected' : '' ?>><?= e($w['code'] . ' · ' . $w['name']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'warehouse_id']) ?></div>
    <div class="col-md-4"><label class="form-label" for="rv-date">Received on</label><input class="form-control<?= invalid('received_date') ?>" type="date" id="rv-date" name="received_date" value="<?= e((string) old('received_date', BusinessDate::today())) ?>" max="<?= e(BusinessDate::today()) ?>"><?= $view->partial('partials/field-error', ['field' => 'received_date']) ?></div>
    <div class="col-md-4"><label class="form-label" for="rv-pc">Package condition</label><select class="form-select" id="rv-pc" name="package_condition"><?php foreach (SalesReturnService::PACKAGE_CONDITIONS as $k => $l): ?><option value="<?= e($k) ?>" <?= old('package_condition', 'intact') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
</div></div>
<div class="card app-card mb-4"><div class="card-header">Items received</div>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Product</th><th class="text-end">Requested</th><th class="text-end">Received before</th><th style="width:8rem">Received now</th><th>Batch</th><th>Serial numbers</th><th>Note</th></tr></thead><tbody>
<?php foreach ($items as $it): $left = Qty::fromDb($it['quantity']) - Qty::fromDb($it['received_quantity']); $pf = $prefill[(int) $it['id']] ?? ['batch' => '', 'serials' => '']; ?>
<tr class="<?= $left <= 0 ? 'text-secondary' : '' ?>"><td data-label="Product"><?= e($it['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($it['sku'] ?? '') ?></span></td>
    <td data-label="Requested" class="text-end"><?= e(Qty::format(Qty::fromDb($it['quantity']))) ?></td><td data-label="Received before" class="text-end"><?= e(Qty::format(Qty::fromDb($it['received_quantity']))) ?></td>
    <td data-label="Received now"><input class="form-control form-control-sm text-end<?= invalid("items.{$it['id']}.quantity") ?>" name="items[<?= (int) $it['id'] ?>][quantity]" inputmode="decimal" aria-label="Received quantity" value="<?= e((string) old("items.{$it['id']}.quantity", $left > 0 ? Qty::toInput($left) : '')) ?>"<?= $left <= 0 ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$it['id']}.quantity"]) ?></td>
    <td data-label="Batch"><input class="form-control form-control-sm<?= invalid("items.{$it['id']}.batch_no") ?>" name="items[<?= (int) $it['id'] ?>][batch_no]" maxlength="60" aria-label="Batch" value="<?= e((string) old("items.{$it['id']}.batch_no", $pf['batch'])) ?>"<?= $left <= 0 ? ' disabled' : '' ?>><?= $view->partial('partials/field-error', ['field' => "items.{$it['id']}.batch_no"]) ?></td>
    <td data-label="Serials"><textarea class="form-control form-control-sm<?= invalid("items.{$it['id']}.serial_numbers") ?>" name="items[<?= (int) $it['id'] ?>][serial_numbers]" rows="1" aria-label="Serial numbers"<?= $left <= 0 ? ' disabled' : '' ?>><?= e((string) old("items.{$it['id']}.serial_numbers", $pf['serials'])) ?></textarea><?= $view->partial('partials/field-error', ['field' => "items.{$it['id']}.serial_numbers"]) ?></td>
    <td data-label="Note"><input class="form-control form-control-sm" name="items[<?= (int) $it['id'] ?>][notes]" maxlength="255" aria-label="Note"<?= $left <= 0 ? ' disabled' : '' ?>></td></tr>
<?php endforeach; ?></tbody></table></div><?= $view->partial('partials/field-error', ['field' => 'items']) ?>
<div class="card-body border-top row g-3">
    <div class="col-md-6"><label class="form-label" for="rv-n">Receiving notes</label><input class="form-control" id="rv-n" name="notes" maxlength="500" value="<?= e((string) old('notes', '')) ?>"></div>
    <?php if (can('sales_returns.manage_documents')): ?><div class="col-md-6"><label class="form-label" for="rv-f">Return receipt / courier receipt <span class="text-secondary small">(optional)</span></label><div class="input-group"><select class="form-select" name="document_type" aria-label="Document type" style="max-width:12rem"><option value="return_receipt">Return receipt</option><option value="courier_receipt">Courier receipt</option><option value="customer_images">Photos</option></select><input class="form-control" type="file" id="rv-f" name="file"></div></div><?php endif; ?>
    <p class="small text-secondary mb-0 col-12">Batch and serial numbers are filled in from the original dispatch where known — correct them to match the goods that came back.</p>
</div>
<div class="card-footer bg-white d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="package-check" class="icon-sm"></i>Record receipt</button><a class="btn btn-link" href="<?= e(route('sales.returns.show', ['id' => $r['id']])) ?>">Cancel</a></div></div>
</form>
