<?php
/**
 * New dispatch: choose packed packages of one warehouse and enter the courier details by hand.
 * @var array<string, mixed> $order @var list<array<string, mixed>> $packages @var list<array<string, mixed>> $providers @var list<array<string, mixed>> $invoices
 */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;
?>
<div class="page-head">
    <div><h1>New dispatch</h1><p>Order <span class="text-mono"><?= e($order['order_number']) ?></span>. Saving creates a draft; stock is deducted only when the dispatch is confirmed.</p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e(route('sales.orders.show', ['id' => $order['id'], 'tab' => 'dispatch'])) ?>">Cancel</a></div>
</div>
<?php if ($packages === []): ?><div class="alert alert-info"><i data-lucide="info" class="icon-sm"></i> No packed packages are waiting for dispatch in your warehouses. Pack and confirm the packages first.</div><?php return; endif; ?>
<form method="post" action="<?= e(route('sales.dispatches.store')) ?>" data-loading><?= csrf_field() ?><input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>">
    <div class="card app-card mb-4"><div class="card-header">Packages</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th></th><th>Package</th><th>Warehouse</th><th>Type</th><th class="text-end">Weight</th><th class="text-end">Quantity</th></tr></thead><tbody>
            <?php foreach ($packages as $p): $checked = in_array((string) $p['id'], array_map('strval', (array) old('package_ids', array_column($packages, 'id'))), true); ?><tr>
                <td><input class="form-check-input" type="checkbox" name="package_ids[]" value="<?= (int) $p['id'] ?>" id="pk-<?= (int) $p['id'] ?>" <?= $checked ? 'checked' : '' ?>></td>
                <td data-label="Package"><label for="pk-<?= (int) $p['id'] ?>" class="text-mono fw-semibold"><?= e($p['package_ref']) ?></label></td><td data-label="Warehouse"><?= e($p['warehouse_code']) ?></td>
                <td data-label="Type"><?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? $p['package_type']) ?></td><td data-label="Weight" class="text-end"><?= $p['weight_kg'] !== null ? e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '—' ?></td>
                <td data-label="Quantity" class="text-end"><?= e(Qty::format(Qty::fromDb($p['quantity']))) ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <div class="card-body small text-secondary border-top">All packages of a dispatch must leave from the same warehouse. Leave packages unticked to send them later (partial dispatch).</div>
    </div>
    <?= $view->partial('partials/field-error', ['field' => 'package_ids']) ?>
    <div class="card app-card mb-4"><div class="card-header">Shipping</div><div class="card-body row g-3">
        <?= $view->partial('sales/dispatch/_fields', ['d' => [], 'providers' => $providers, 'invoices' => $invoices]) ?>
    </div></div>
    <button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save draft dispatch</button>
</form>
