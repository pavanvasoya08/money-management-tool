<?php
/** Printable picking list. @var array<string, mixed> $t @var list<array<string, mixed>> $items */
use App\Support\SalesView;
?>
<div class="d-flex justify-content-between align-items-start mb-3">
    <div><h1 class="h4 mb-1">Picking list <span class="text-mono"><?= e($t['picking_no']) ?></span></h1>
        <div class="small">Order <b class="text-mono"><?= e($t['order_number']) ?></b> · Warehouse <?= e($t['warehouse_code'] . ' · ' . $t['warehouse_name']) ?> · <?= e(format_date($t['picking_date'])) ?> · Picker: <?= e($t['assigned_name'] ?? '________________') ?></div></div>
    <button class="btn btn-sm btn-primary no-print" type="button" data-print><i data-lucide="printer" class="icon-sm"></i>Print</button>
</div>
<table><thead><tr><th>✓</th><th>Location</th><th>SKU</th><th>Item</th><th>Batch</th><th>Required</th><th>Picked</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($items as $it): ?><tr><td><span class="tick"></span></td><td><?= e($it['location_code'] ?? '—') ?></td><td><?= e($it['sku'] ?? '') ?></td><td><?= e($it['product_name']) ?><br><small><?= e($it['suggestion'] ?? '') ?></small></td>
        <td><?= e($it['batch_no'] ?? '') ?><?= $it['expiry_date'] ? '<br><small>exp ' . e($it['expiry_date']) . '</small>' : '' ?></td><td><?= SalesView::qty($it['required_quantity']) ?> <?= e($it['unit']) ?></td><td></td><td></td></tr><?php endforeach; ?>
</tbody></table>
<p class="small mt-3">Picked by: ____________________ &nbsp; Checked by: ____________________ &nbsp; Time: __________</p>
