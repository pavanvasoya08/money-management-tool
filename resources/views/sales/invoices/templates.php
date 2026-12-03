<?php
/**
 * Invoice templates: title, accent colour, header/footer notes, terms, signature and (optionally) bank details.
 * The template is copied onto each invoice's PDF when it is posted; editing it never changes posted invoices.
 * @var list<array<string, mixed>> $templates @var array<string, mixed>|null $edit @var bool $new @var list<array<string, mixed>> $banks
 */
use App\Support\SalesView;

$form = $edit !== null || $new;
$e = $edit ?? ['id' => 0, 'name' => '', 'title' => 'Tax Invoice', 'accent_color' => '#1d4ed8', 'header_note' => '', 'terms' => '', 'footer_note' => '', 'bank_account_id' => null, 'show_bank_details' => 0, 'show_signature' => 1, 'signature_label' => 'Authorised Signatory', 'is_default' => 0, 'status' => 'active'];
$v = static fn (string $k): string => (string) old($k, $e[$k] ?? '');
?>
<div class="page-head">
    <div><h1>Invoice templates</h1><p>How invoice PDFs look. A posted invoice keeps the PDF it was posted with.</p></div>
    <div class="page-actions"><a class="btn btn-primary" href="<?= e(route('sales.invoices.templates', ['new' => 1])) ?>"><i data-lucide="plus" class="icon-sm"></i>New template</a></div>
</div>
<div class="row g-4">
    <div class="col-xl-<?= $form ? '5' : '12' ?>"><div class="card app-card list-card">
        <?php if ($templates === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'layout-template', 'text' => 'No templates. Invoices use the standard layout.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0"><thead><tr><th>Template</th><th>Title</th><th>Bank details</th><th>Status</th></tr></thead><tbody>
            <?php foreach ($templates as $t): ?><tr><td><a class="fw-semibold" href="<?= e(route('sales.invoices.templates', ['edit' => $t['id']])) ?>"><?= e($t['name']) ?></a><?= (int) $t['is_default'] ? ' ' . SalesView::pill('active', 'Default') : '' ?></td>
                <td><?= e($t['title']) ?></td><td><?= (int) $t['show_bank_details'] ? 'Printed' : 'Not printed' ?></td><td><?= SalesView::pill((string) $t['status']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
    </div></div>
    <?php if ($form): ?><div class="col-xl-7"><div class="card app-card"><div class="card-header"><?= $edit === null ? 'New template' : 'Edit ' . e($edit['name']) ?></div><div class="card-body">
        <form method="post" action="<?= e(route('sales.invoices.templates.save')) ?>" class="row g-3"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $e['id'] ?>">
            <div class="col-md-6"><label class="form-label" for="t-name">Name</label><input class="form-control<?= invalid('name') ?>" id="t-name" name="name" value="<?= e($v('name')) ?>" maxlength="100" required><?= $view->partial('partials/field-error', ['field' => 'name']) ?></div>
            <div class="col-md-4"><label class="form-label" for="t-title">Title on the PDF</label><input class="form-control<?= invalid('title') ?>" id="t-title" name="title" value="<?= e($v('title')) ?>" maxlength="60" required><?= $view->partial('partials/field-error', ['field' => 'title']) ?></div>
            <div class="col-md-2"><label class="form-label" for="t-color">Accent</label><input class="form-control form-control-color<?= invalid('accent_color') ?>" type="color" id="t-color" name="accent_color" value="<?= e($v('accent_color')) ?>"></div>
            <div class="col-12"><label class="form-label" for="t-head">Header note</label><input class="form-control" id="t-head" name="header_note" value="<?= e($v('header_note')) ?>" maxlength="255" placeholder="e.g. Original for recipient"></div>
            <div class="col-12"><label class="form-label" for="t-terms">Terms</label><textarea class="form-control" id="t-terms" name="terms" rows="3" maxlength="4000"><?= e($v('terms')) ?></textarea></div>
            <div class="col-12"><label class="form-label" for="t-foot">Footer note</label><input class="form-control" id="t-foot" name="footer_note" value="<?= e($v('footer_note')) ?>" maxlength="255"></div>
            <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="t-sig" name="show_signature" value="1" <?= (int) $e['show_signature'] ? 'checked' : '' ?>><label class="form-check-label" for="t-sig">Signature block</label></div>
                <input class="form-control form-control-sm mt-1" name="signature_label" value="<?= e($v('signature_label')) ?>" maxlength="60" aria-label="Signature label"></div>
            <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="t-bank" name="show_bank_details" value="1" <?= (int) $e['show_bank_details'] ? 'checked' : '' ?>><label class="form-check-label" for="t-bank">Print bank details</label></div>
                <select class="form-select form-select-sm mt-1<?= invalid('bank_account_id') ?>" name="bank_account_id" aria-label="Bank account"><option value="">Choose account…</option><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (string) $e['bank_account_id'] === (string) $b['id'] ? 'selected' : '' ?>><?= e($b['display_name'] . ' · ' . $b['bank_name'] . ' ••••' . $b['account_number_last4']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'bank_account_id']) ?>
                <div class="form-text">Only the account number, IFSC and branch are printed — never passwords, PINs or card data.</div></div>
            <div class="col-md-6"><div class="form-check"><input class="form-check-input" type="checkbox" id="t-def" name="is_default" value="1" <?= (int) $e['is_default'] ? 'checked' : '' ?>><label class="form-check-label" for="t-def">Default template</label></div></div>
            <div class="col-md-6"><select class="form-select form-select-sm" name="status" aria-label="Status"><option value="active" <?= $e['status'] === 'active' ? 'selected' : '' ?>>Active</option><option value="inactive" <?= $e['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option></select></div>
            <div class="col-12 d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="save" class="icon-sm"></i>Save template</button><a class="btn btn-light" href="<?= e(route('sales.invoices.templates')) ?>">Close</a></div>
        </form>
    </div></div></div><?php endif; ?>
</div>
