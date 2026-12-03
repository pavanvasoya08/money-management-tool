<?php
/**
 * Shipping fields shared by the create and edit forms.
 * @var array<string, mixed> $d @var list<array<string, mixed>> $providers @var list<array<string, mixed>> $invoices
 */
use App\Core\App;
use App\Services\Sales\DispatchService;

$v = static fn (string $k): string => (string) old($k, $d[$k] ?? '');
$canCharge = App::fields()->access(auth_user(), DispatchService::MODULE, 'shipping_charges')->canEdit();
?>
<div class="col-md-4"><label class="form-label" for="d-prov">Shipping provider</label><select class="form-select<?= invalid('provider_id') ?>" id="d-prov" name="provider_id"><option value="">None (hand delivery / pickup)</option><?php foreach ($providers as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $v('provider_id') === (string) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'provider_id']) ?></div>
<div class="col-md-4"><label class="form-label" for="d-mode">Mode</label><select class="form-select" id="d-mode" name="shipping_mode"><?php foreach (DispatchService::MODES as $k => $l): ?><option value="<?= e($k) ?>" <?= ($v('shipping_mode') ?: 'surface') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
<div class="col-md-4"><label class="form-label" for="d-inv">Invoice</label><select class="form-select<?= invalid('invoice_id') ?>" id="d-inv" name="invoice_id"><option value="">None</option><?php foreach ($invoices as $i): ?><option value="<?= (int) $i['id'] ?>" <?= $v('invoice_id') === (string) $i['id'] ? 'selected' : '' ?>><?= e($i['invoice_number'] ?? 'Approved draft #' . $i['id']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'invoice_id']) ?>
    <?php if ((bool) setting('sales_dispatch_requires_invoice', false)): ?><div class="form-text">A posted invoice is required before dispatch.</div><?php endif; ?></div>
<div class="col-md-4"><label class="form-label" for="d-awb">AWB number</label><input class="form-control text-mono<?= invalid('awb_number') ?>" id="d-awb" name="awb_number" value="<?= e($v('awb_number')) ?>" maxlength="50"><?= $view->partial('partials/field-error', ['field' => 'awb_number']) ?></div>
<div class="col-md-4"><label class="form-label" for="d-trk">Tracking number</label><input class="form-control text-mono<?= invalid('tracking_number') ?>" id="d-trk" name="tracking_number" value="<?= e($v('tracking_number')) ?>" maxlength="80"><?= $view->partial('partials/field-error', ['field' => 'tracking_number']) ?></div>
<?php if ($canCharge): ?><div class="col-md-4"><label class="form-label" for="d-chg">Shipping charges (₹)</label><input class="form-control<?= invalid('shipping_charges') ?>" id="d-chg" name="shipping_charges" value="<?= e($v('shipping_charges')) ?>" inputmode="decimal" placeholder="0.00"><?= $view->partial('partials/field-error', ['field' => 'shipping_charges']) ?>
    <div class="form-text">Charges above the approval limit need shipping approval.</div></div><?php endif; ?>
<div class="col-md-4"><label class="form-label" for="d-date">Dispatch date</label><input class="form-control<?= invalid('dispatch_date') ?>" type="date" id="d-date" name="dispatch_date" value="<?= e($v('dispatch_date') ?: \App\Support\BusinessDate::today()) ?>"><?= $view->partial('partials/field-error', ['field' => 'dispatch_date']) ?></div>
<div class="col-md-4"><label class="form-label" for="d-exp">Expected delivery</label><input class="form-control<?= invalid('expected_delivery_date') ?>" type="date" id="d-exp" name="expected_delivery_date" value="<?= e($v('expected_delivery_date')) ?>"><?= $view->partial('partials/field-error', ['field' => 'expected_delivery_date']) ?></div>
<div class="col-12"><label class="form-label" for="d-notes">Notes</label><input class="form-control" id="d-notes" name="notes" value="<?= e($v('notes')) ?>" maxlength="2000"></div>
