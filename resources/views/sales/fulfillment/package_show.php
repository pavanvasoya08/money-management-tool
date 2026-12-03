<?php
/** Package details. @var array<string, mixed> $p @var list<array<string, mixed>> $items @var list<array<string, mixed>> $history @var list<array<string, mixed>> $documents */
use App\Services\Sales\FulfillmentService;
use App\Support\Qty;
use App\Support\SalesView;

$id = (int) $p['id'];
$st = (string) $p['status'];
$num = static fn (mixed $v): string => $v === null || $v === '' ? '—' : rtrim(rtrim((string) $v, '0'), '.');
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($p['package_ref']) ?></h1><p>Package <?= (int) $p['package_no'] ?> of order <a class="text-mono" href="<?= e(route('sales.orders.show', ['id' => $p['order_id'], 'tab' => 'packing'])) ?>"><?= e($p['order_number']) ?></a> · <?= e($p['warehouse_code']) ?> · <?= SalesView::pill($st, FulfillmentService::PACKAGE_STATUSES[$st]) ?></p></div>
    <div class="page-actions">
        <?php if ($st === 'open' && can('sales_fulfillment.manage_packing')): ?><a class="btn btn-light" href="<?= e(route('sales.packages.edit', ['id' => $id])) ?>"><i data-lucide="pencil" class="icon-sm"></i>Edit</a><?php endif; ?>
        <?php if ($st === 'open' && can('sales_fulfillment.confirm_packing')): ?><form method="post" action="<?= e(route('sales.packages.confirm', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="package-check" class="icon-sm"></i>Confirm packed</button></form><?php endif; ?>
        <?php if ($st === 'packed' && !$p['dispatch_id'] && can('sales_dispatch.create_dispatch')): ?><a class="btn btn-primary" href="<?= e(route('sales.dispatches.create', ['order' => $p['order_id']])) ?>"><i data-lucide="truck" class="icon-sm"></i>Create dispatch</a><?php endif; ?>
        <?php if ($p['dispatch_id'] && can('sales_dispatch.view')): ?><a class="btn btn-light" href="<?= e(route('sales.dispatches.show', ['id' => $p['dispatch_id']])) ?>"><i data-lucide="truck" class="icon-sm"></i><?= e($p['dispatch_no']) ?></a><?php endif; ?>
    </div>
</div>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Unpacked: <?= e($p['cancel_reason'] ?? '') ?>. The items can be packed again.</div><?php endif; ?>
<div class="row g-4">
    <div class="col-lg-4"><div class="card app-card mb-4"><div class="card-header">Package</div><div class="card-body"><dl class="detail-stack mb-0">
        <div><dt>Type</dt><dd><?= e(FulfillmentService::PACKAGE_TYPES[$p['package_type']] ?? $p['package_type']) ?></dd></div>
        <div><dt>Weight</dt><dd><?= $num($p['weight_kg']) ?><?= $p['weight_kg'] !== null ? ' kg' : '' ?></dd></div>
        <div><dt>Dimensions (L × W × H)</dt><dd><?= $num($p['length_cm']) ?> × <?= $num($p['width_cm']) ?> × <?= $num($p['height_cm']) ?> cm</dd></div>
        <div><dt>Picking list</dt><dd class="text-mono"><?= $p['picking_task_id'] ? '<a href="' . e(route('sales.picking.show', ['id' => $p['picking_task_id']])) . '">' . e($p['picking_no']) . '</a>' : '—' ?></dd></div>
        <div><dt>Packing date</dt><dd><?= e(format_date($p['packing_date'])) ?></dd></div>
        <div><dt>Packed by</dt><dd><?= e($p['packed_by_name'] ?? '—') ?><?= $p['packed_at'] ? '<span class="d-block small text-secondary">' . e(format_datetime($p['packed_at'])) . '</span>' : '' ?></dd></div>
        <?php if ($p['notes']): ?><div><dt>Notes</dt><dd class="small"><?= nl2br(e($p['notes'])) ?></dd></div><?php endif; ?>
    </dl></div></div>
    <?php if ($st === 'open' || ($st === 'packed' && !$p['dispatch_id'])): ?><?php if (can('sales_fulfillment.manage_packing')): ?>
        <details class="inline-edit"><summary class="btn btn-light text-danger"><i data-lucide="package-x" class="icon-sm"></i>Unpack</summary>
            <form method="post" action="<?= e(route('sales.packages.cancel', ['id' => $id])) ?>" class="inline-edit-body"><?= csrf_field() ?><input class="form-control form-control-sm mb-2" name="reason" placeholder="Reason (required)" required maxlength="255" aria-label="Reason"><button class="btn btn-sm btn-outline-secondary w-100" type="submit">Unpack</button></form></details>
    <?php endif; ?><?php endif; ?>
    </div>
    <div class="col-lg-8">
        <div class="card app-card mb-4"><div class="card-header">Contents</div>
            <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Item</th><th>Batch</th><th class="text-end">Quantity</th><th>Serials</th></tr></thead><tbody>
                <?php foreach ($items as $k): ?><tr><td data-label="#"><?= (int) $k['line_no'] ?></td><td data-label="Item"><?= e($k['product_name']) ?><span class="d-block small text-mono text-secondary"><?= e($k['sku'] ?? '') ?></span></td><td data-label="Batch" class="text-mono"><?= e($k['batch_no'] ?? '—') ?></td>
                    <td data-label="Quantity" class="text-end"><?= SalesView::qty($k['quantity']) ?> <span class="small text-secondary"><?= e($k['unit']) ?></span></td><td data-label="Serials" class="small text-mono"><?= nl2br(e((string) ($k['serial_numbers'] ?? ''))) ?: '—' ?></td></tr><?php endforeach; ?>
            </tbody></table></div></div>
        <div class="card app-card mb-4"><div class="card-header">Images and documents</div><div class="card-body">
            <?php if (can('sales_fulfillment.manage_packing') && $st !== 'cancelled'): ?><form method="post" action="<?= e(route('sales.packages.documents', ['id' => $id])) ?>" enctype="multipart/form-data" class="row g-2 align-items-end mb-3" data-loading><?= csrf_field() ?>
                <div class="col-md-3"><select class="form-select form-select-sm" name="document_type" aria-label="Type"><option value="image">Package image</option><option value="supporting">Supporting document</option></select></div>
                <div class="col-md-3"><input class="form-control form-control-sm" name="title" maxlength="150" placeholder="Title (optional)" aria-label="Title"></div>
                <div class="col-md-4"><input class="form-control form-control-sm<?= invalid('file') ?>" type="file" name="file" required aria-label="File"><?= $view->partial('partials/field-error', ['field' => 'file']) ?></div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit"><i data-lucide="upload" class="icon-sm"></i>Upload</button></div></form><?php endif; ?>
            <?php if ($documents === []): ?><p class="small text-secondary mb-0">No files.</p><?php else: ?><ul class="list-unstyled small mb-0"><?php foreach ($documents as $d): ?><li class="mb-1"><a href="<?= e(route('sales.fulfillment.document', ['doc' => $d['id'], 'inline' => 1])) ?>" target="_blank" rel="noopener"><?= e($d['title']) ?></a> · <?= e($d['original_name']) ?> · <?= e($d['uploaded_by_name'] ?? '') ?> · <?= e(format_datetime($d['created_at'])) ?></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div>
        <div class="card app-card"><div class="card-header">History</div><div class="card-body">
            <?php if ($history === []): ?><p class="small text-secondary mb-0">No history.</p><?php else: ?><ul class="activity-list mb-0"><?php foreach ($history as $h): ?><li><span class="activity-icon tone-slate"><i data-lucide="history"></i></span><div class="min-w-0 flex-grow-1"><div class="small"><?= e($h['description']) ?></div><div class="small text-secondary"><?= e($h['user_name'] ?? 'System') ?> · <?= e(format_datetime($h['created_at'])) ?></div></div></li><?php endforeach; ?></ul><?php endif; ?>
        </div></div>
    </div>
</div>
