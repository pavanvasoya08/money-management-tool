<?php
/** Return reason master. @var list<array<string, mixed>> $reasons @var array<string, mixed>|null $edit */
use App\Services\Sales\Returns\ReturnReasonService;
use App\Support\ReturnView;

$manage = can('sales_returns.manage_reasons');
$v = static fn (string $k, mixed $d = ''): string => (string) old($k, (string) ($edit[$k] ?? $d));
?>
<div class="page-head"><div><h1>Return reasons</h1><p>The reasons offered when a return is requested. Deactivated reasons stay on past returns but cannot be chosen any more.</p></div></div>
<div class="row g-4">
    <div class="<?= $manage ? 'col-xl-8' : 'col-12' ?>"><div class="card app-card list-card"><div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Code</th><th>Reason</th><th>Responsibility</th><th>Comment</th><th class="text-end">Used</th><th>Status</th><?php if ($manage): ?><th></th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($reasons as $r): ?><tr class="<?= $r['status'] !== 'active' ? 'text-secondary' : '' ?>"><td data-label="Code" class="text-mono"><?= e($r['code']) ?></td><td data-label="Reason"><?= e($r['name']) ?><?= $r['description'] ? '<span class="d-block small text-secondary">' . e($r['description']) . '</span>' : '' ?></td>
            <td data-label="Responsibility"><?= e(ReturnReasonService::RESPONSIBILITY[$r['responsibility']] ?? '') ?></td><td data-label="Comment"><?= (int) $r['requires_comment'] ? 'Required' : 'Optional' ?></td>
            <td data-label="Used" class="text-end"><?= (int) $r['used'] ?></td><td data-label="Status"><?= ReturnView::pill($r['status'] === 'active' ? 'accepted' : 'cancelled', $r['status'] === 'active' ? 'Active' : 'Inactive') ?></td>
            <?php if ($manage): ?><td class="text-end text-nowrap"><a class="btn btn-sm btn-light" href="<?= e(route('sales.returns.reasons', ['edit' => $r['id']])) ?>">Edit</a>
                <form class="d-inline" method="post" action="<?= e(route('sales.returns.reasons.status', ['id' => $r['id']])) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="<?= $r['status'] === 'active' ? 'inactive' : 'active' ?>"><button class="btn btn-sm btn-light" type="submit"><?= $r['status'] === 'active' ? 'Deactivate' : 'Activate' ?></button></form></td><?php endif; ?></tr><?php endforeach; ?>
        </tbody></table></div></div></div>
    <?php if ($manage): ?><div class="col-xl-4"><form class="card app-card" method="post" action="<?= e(route('sales.returns.reasons.save')) ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="card-header"><?= $edit ? 'Edit reason' : 'Add a reason' ?></div><div class="card-body vstack gap-3">
        <div><label class="form-label" for="rs-code">Code</label><input class="form-control text-mono<?= invalid('code') ?>" id="rs-code" name="code" maxlength="30" value="<?= e($v('code')) ?>" required><?= $view->partial('partials/field-error', ['field' => 'code']) ?></div>
        <div><label class="form-label" for="rs-name">Name</label><input class="form-control<?= invalid('name') ?>" id="rs-name" name="name" maxlength="100" value="<?= e($v('name')) ?>" required><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
        <div><label class="form-label" for="rs-desc">Description</label><input class="form-control" id="rs-desc" name="description" maxlength="255" value="<?= e($v('description')) ?>"></div>
        <div><label class="form-label" for="rs-resp">Responsibility</label><select class="form-select" id="rs-resp" name="responsibility"><?php foreach (ReturnReasonService::RESPONSIBILITY as $k => $l): ?><option value="<?= e($k) ?>" <?= $v('responsibility', 'other') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div><label class="form-label" for="rs-sort">Sort order</label><input class="form-control" id="rs-sort" name="sort_order" inputmode="numeric" value="<?= e($v('sort_order', '100')) ?>"></div>
        <div class="form-check form-switch"><input type="hidden" name="requires_comment" value="0"><input class="form-check-input" type="checkbox" id="rs-c" name="requires_comment" value="1" <?= $v('requires_comment') === '1' ? 'checked' : '' ?>><label class="form-check-label" for="rs-c">Customer comments required</label></div>
        <div class="d-flex gap-2"><button class="btn btn-primary" type="submit">Save reason</button><?php if ($edit): ?><a class="btn btn-link" href="<?= e(route('sales.returns.reasons')) ?>">New reason</a><?php endif; ?></div>
    </div></form></div><?php endif; ?>
</div>
