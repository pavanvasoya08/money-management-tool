<?php
/** Refund method master. @var list<array<string, mixed>> $methods @var array<string, mixed>|null $edit */
use App\Services\Sales\Refunds\RefundMethodService;

$m = $edit;
?>
<div class="page-head"><div><h1>Refund methods</h1><p>How customers can be refunded. Bank transfer and UPI pay from a bank account through a bank withdrawal; payment gateway and marketplace refunds never create a bank entry and need their refund ID; cash needs its own permission. Methods in use are deactivated, never deleted.</p></div></div>
<div class="row g-4">
    <div class="col-lg-8"><div class="card app-card list-card"><div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Code</th><th>Name</th><th>Kind</th><th>Bank account</th><th>Reference required</th><th>Used</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($methods as $x): ?><tr><td data-label="Code" class="text-mono"><?= e($x['code']) ?></td><td data-label="Name"><?= e($x['name']) ?></td><td data-label="Kind" class="small"><?= e(RefundMethodService::KINDS[$x['kind']]) ?></td>
        <td data-label="Bank account"><?= (int) $x['needs_bank_account'] ? 'Yes' : '—' ?></td><td data-label="Reference"><?= (int) $x['requires_reference'] ? 'Yes' : '—' ?></td><td data-label="Used"><?= (int) $x['used'] ?: '—' ?></td>
        <td data-label="Status"><?= \App\Support\RefundView::pill($x['status'] === 'active' ? 'confirmed' : 'cancelled', ucfirst($x['status'])) ?></td>
        <td class="text-end"><?php if (can('sales_refunds.manage_methods')): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.refunds.methods', ['edit' => $x['id']])) ?>">Edit</a><?php endif; ?></td></tr><?php endforeach; ?>
    </tbody></table></div></div></div>
    <?php if (can('sales_refunds.manage_methods')): ?><div class="col-lg-4"><form method="post" action="<?= e(route('sales.refunds.methods.save')) ?>" class="card app-card"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($m['id'] ?? 0) ?>">
        <div class="card-header"><?= $m ? 'Edit ' . e($m['code']) : 'Add a method' ?></div><div class="card-body vstack gap-3">
        <div><label class="form-label" for="m-c">Code</label><input class="form-control<?= invalid('code') ?>" id="m-c" name="code" maxlength="30" required value="<?= e((string) old('code', $m['code'] ?? '')) ?>"><?= $view->partial('partials/field-error', ['field' => 'code']) ?></div>
        <div><label class="form-label" for="m-n">Name</label><input class="form-control<?= invalid('name') ?>" id="m-n" name="name" maxlength="100" required value="<?= e((string) old('name', $m['name'] ?? '')) ?>"><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
        <div><label class="form-label" for="m-k">Kind</label><select class="form-select<?= invalid('kind') ?>" id="m-k" name="kind"><?php foreach (RefundMethodService::KINDS as $k => $l): ?><option value="<?= e($k) ?>" <?= (string) old('kind', $m['kind'] ?? '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'kind']) ?></div>
        <div><label class="form-label" for="m-o">Sort order</label><input class="form-control" type="number" id="m-o" name="sort_order" min="0" value="<?= e((string) old('sort_order', (string) ($m['sort_order'] ?? 100))) ?>"></div>
        <div><label class="form-label" for="m-s">Status</label><select class="form-select" id="m-s" name="status"><option value="active">Active</option><option value="inactive" <?= ($m['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
        </div><div class="card-footer bg-white"><button class="btn btn-primary" type="submit">Save</button><?php if ($m): ?> <a class="btn btn-link" href="<?= e(route('sales.refunds.methods')) ?>">New method</a><?php endif; ?></div></form></div><?php endif; ?>
</div>
