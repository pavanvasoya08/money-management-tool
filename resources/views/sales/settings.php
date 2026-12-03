<?php
/** @var array<string, array<string, mixed>> $defs @var array<string, mixed> $values @var list<array<string, mixed>> $workflows */
$editable = can('settings.edit');
$dis = $editable ? '' : ' disabled';
$choices = ['sales_rounding' => ['nearest_rupee' => 'Round the total to the nearest rupee', 'none' => 'No rounding of the total'],
    'sales_customer_duplicate_rule' => ['mobile_or_email' => 'Same mobile or e-mail', 'mobile' => 'Same mobile', 'email' => 'Same e-mail', 'gstin_mobile_email' => 'Same GSTIN, mobile or e-mail', 'none' => 'Do not check'],
    'sales_confirmed_edit_policy' => ['approval' => 'Allowed with modification approval', 'not_allowed' => 'Not allowed — cancel and re-create']];
?>
<div class="page-head"><div><h1>Sales settings</h1><p>Order numbering, discount limit, rounding, duplicate customers, reservations, imports, invoicing and dispatch. Approval steps and thresholds are set in Control Center → Approval workflows.</p></div></div>
<div class="row g-4">
    <div class="col-xl-7"><form class="card app-card" method="post" action="<?= e(route('sales.settings.save')) ?>" data-loading><?= csrf_field() ?><div class="card-header">Rules</div><div class="card-body">
        <?php foreach ($defs as $k => $d): $val = $values[$k]; ?>
            <div class="mb-3"><?php if ($d['type'] === 'boolean'): ?>
                <input type="hidden" name="<?= e($k) ?>" value="0"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="s-<?= e($k) ?>" name="<?= e($k) ?>" value="1" <?= $val ? 'checked' : '' ?><?= $dis ?>><label class="form-check-label" for="s-<?= e($k) ?>"><?= e($d['label']) ?></label></div>
            <?php elseif ($d['type'] === 'text'): ?>
                <label class="form-label" for="s-<?= e($k) ?>"><?= e($d['label']) ?></label><textarea class="form-control<?= invalid($k) ?>" id="s-<?= e($k) ?>" name="<?= e($k) ?>" rows="3"<?= $dis ?>><?= e((string) old($k, (string) $val)) ?></textarea>
            <?php elseif (isset($choices[$k])): ?>
                <label class="form-label" for="s-<?= e($k) ?>"><?= e($d['label']) ?></label><select class="form-select<?= invalid($k) ?>" id="s-<?= e($k) ?>" name="<?= e($k) ?>"<?= $dis ?>><?php foreach ($choices[$k] as $ck => $cl): ?><option value="<?= e($ck) ?>" <?= (string) $val === $ck ? 'selected' : '' ?>><?= e($cl) ?></option><?php endforeach; ?></select>
            <?php else: ?>
                <label class="form-label" for="s-<?= e($k) ?>"><?= e($d['label']) ?></label><input class="form-control<?= invalid($k) ?>" id="s-<?= e($k) ?>" name="<?= e($k) ?>" value="<?= e((string) old($k, (string) $val)) ?>"<?= $dis ?>>
            <?php endif; ?>
            <?= $view->partial('partials/field-error', ['field' => $k]) ?><?php if (!empty($d['help'])): ?><div class="form-text"><?= e($d['help']) ?></div><?php endif; ?></div>
        <?php endforeach; ?>
        <?php if ($editable): ?><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save settings</button><?php else: ?><p class="small text-secondary mb-0">Changing settings needs the Settings → Edit permission.</p><?php endif; ?>
    </div></form></div>
    <div class="col-xl-5"><div class="card app-card"><div class="card-header">Approval workflows</div><div class="card-body">
        <ul class="list-unstyled mb-3"><?php foreach ($workflows as $w): ?><li class="d-flex justify-content-between py-1"><span><?= e($w['name']) ?></span><?= \App\Support\SalesView::pill((int) $w['is_active'] ? 'active' : 'inactive', (int) $w['is_active'] ? 'Active' : 'Inactive') ?></li><?php endforeach; ?></ul>
        <p class="small text-secondary mb-0">While a workflow is inactive, its step is approved automatically. Activate it and set amount thresholds (e.g. orders above ₹1,00,000) in Control Center. Nobody approves their own request.</p>
        <?php if (\App\Core\App::gate()->isSuperAdmin(auth_user())): ?><a class="btn btn-sm btn-light mt-3" href="<?= e(route('admin.workflows')) ?>"><i data-lucide="stamp" class="icon-sm"></i>Approval workflows</a><?php endif; ?>
    </div></div></div>
</div>
