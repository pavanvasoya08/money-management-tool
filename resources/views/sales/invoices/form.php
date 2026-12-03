<?php
/**
 * Create / edit a draft invoice. The server recalculates everything from the order snapshot and the tax configuration
 * on the invoice date; the browser only chooses quantities (when partial invoicing is enabled), series, template and dates.
 * @var array<string, mixed> $order @var array<string, mixed>|null $inv @var string|null $why @var array<int, array<string, mixed>> $avail
 * @var array<int, array<string, mixed>> $current @var list<array<string, mixed>> $series @var list<array<string, mixed>> $templates @var bool $partial @var callable $qtyFormat
 */
use App\Support\BusinessDate;
use App\Support\Percent;
use App\Support\Qty;
use App\Support\SalesView;

$me = auth_user();
$isNew = $inv === null;
$action = $isNew ? route('sales.invoices.store') : route('sales.invoices.update', ['id' => $inv['id']]);
$val = static fn (string $k, mixed $d = ''): string => (string) old($k, $d);
?>
<div class="page-head">
    <div><h1><?= $isNew ? 'New invoice' : 'Edit draft invoice' ?></h1><p>Order <span class="text-mono"><?= e($order['order_number']) ?></span> · <?= e(SalesView::customer($me, 'customer_name', $order['customer_name'] ?? '') ?: 'No customer') ?> · supplied from <span class="text-mono"><?= e($order['gstin'] ?? '—') ?></span></p></div>
    <div class="page-actions"><a class="btn btn-light" href="<?= e($isNew ? route('sales.orders.show', ['id' => $order['id'], 'tab' => 'invoices']) : route('sales.invoices.show', ['id' => $inv['id']])) ?>">Cancel</a></div>
</div>
<?php if ($why !== null && $isNew): ?><div class="alert alert-danger"><i data-lucide="ban" class="icon-sm"></i> <?= e($why) ?></div><?php return; endif; ?>
<?php if ($series === []): ?><div class="alert alert-warning small"><i data-lucide="list-ordered" class="icon-sm"></i> There is no active invoice series for <?= e($order['gstin'] ?? 'this GSTIN') ?>. The draft can be saved only after a series exists<?= can('sales_invoices.manage_numbering') ? ' — <a href="' . e(route('sales.invoices.series')) . '">create one</a>' : '' ?>.</div><?php endif; ?>
<form method="post" action="<?= e($action) ?>" data-loading><?= csrf_field() ?>
    <?php if ($isNew): ?><input type="hidden" name="order_id" value="<?= (int) $order['id'] ?>"><?php else: ?><input type="hidden" name="version" value="<?= (int) $inv['version'] ?>"><?php endif; ?>
    <div class="card app-card mb-4"><div class="card-header">Invoice</div><div class="card-body row g-3">
        <div class="col-md-3"><label class="form-label" for="i-date">Invoice date</label><input class="form-control<?= invalid('invoice_date') ?>" type="date" id="i-date" name="invoice_date" value="<?= e($val('invoice_date', $inv['invoice_date'] ?? BusinessDate::today())) ?>" required><?= $view->partial('partials/field-error', ['field' => 'invoice_date']) ?>
            <div class="form-text">Tax rates are taken as on this date.</div></div>
        <div class="col-md-3"><label class="form-label" for="i-series">Series</label><select class="form-select<?= invalid('series_id') ?>" id="i-series" name="series_id"><?php foreach ($series as $s): ?><option value="<?= (int) $s['id'] ?>" <?= (string) $val('series_id', $inv['series_id'] ?? '') === (string) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= (int) $s['is_default'] ? ' (default)' : '' ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'series_id']) ?>
            <div class="form-text">The number is assigned when the invoice is posted.</div></div>
        <div class="col-md-3"><label class="form-label" for="i-tpl">Template</label><select class="form-select" id="i-tpl" name="template_id"><?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" <?= (string) $val('template_id', $inv['template_id'] ?? '') === (string) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?><?= (int) $t['is_default'] ? ' (default)' : '' ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><label class="form-label">Invoicing</label><div class="form-control-plaintext small"><?= $partial ? 'Partial invoicing is allowed — choose the quantities below.' : 'All remaining quantities are invoiced (partial invoicing is off in Sales settings).' ?></div></div>
        <div class="col-md-6"><label class="form-label" for="i-notes">Notes on the invoice</label><textarea class="form-control" id="i-notes" name="notes" rows="2" maxlength="2000"><?= e($val('notes', $inv['notes'] ?? '')) ?></textarea></div>
        <div class="col-md-6"><label class="form-label" for="i-terms">Terms</label><textarea class="form-control" id="i-terms" name="terms" rows="2" maxlength="4000" placeholder="Leave empty to use the default terms"><?= e($val('terms', $inv['terms'] ?? '')) ?></textarea></div>
    </div></div>
    <div class="card app-card mb-4"><div class="card-header">Items</div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack">
            <thead><tr><th>#</th><th>Item</th><th class="text-end">Ordered</th><th class="text-end">Already invoiced</th><th class="text-end">This invoice</th><th>Tax override <span class="small text-secondary fw-normal">(only if the configuration is missing or wrong)</span></th></tr></thead>
            <tbody><?php foreach ($avail as $oid => $a): $i = $a['item']; $cur = $current[$oid] ?? null; $rem = $a['remaining']; if ($rem <= 0 && $cur === null) { continue; }
                $defQty = $cur !== null ? Qty::fromDb($cur['quantity']) : $rem; $ovr = $cur !== null && $cur['tax_source'] === 'override'; ?><tr>
                <td data-label="#"><?= (int) $i['line_no'] ?></td>
                <td data-label="Item"><span class="fw-semibold"><?= e($i['product_name']) ?></span><span class="d-block small text-mono text-secondary"><?= e($i['sku'] ?? '') ?> · HSN <?= e($i['hsn_code'] ?? '—') ?></span></td>
                <td data-label="Ordered" class="text-end"><?= e(Qty::format($a['ordered'])) ?> <span class="small text-secondary"><?= e($i['unit']) ?></span></td>
                <td data-label="Already invoiced" class="text-end"><?= e(Qty::format($a['invoiced'])) ?></td>
                <td data-label="This invoice" class="qty-col text-end"><?php if ($partial): ?><input class="form-control form-control-sm text-end<?= invalid("items.{$oid}.quantity") ?>" name="items[<?= (int) $oid ?>][quantity]" value="<?= e($val("items.{$oid}.quantity", $qtyFormat($defQty))) ?>" inputmode="decimal" aria-label="Quantity for line <?= (int) $i['line_no'] ?>"><span class="small text-secondary">max <?= e(Qty::format($rem)) ?></span><?= $view->partial('partials/field-error', ['field' => "items.{$oid}.quantity"]) ?>
                    <?php else: ?><input type="hidden" name="items[<?= (int) $oid ?>][quantity]" value="<?= e($qtyFormat($rem)) ?>"><?= e(Qty::format($rem)) ?><?php endif; ?></td>
                <td data-label="Tax override"><?php if (can('sales_invoices.edit_draft')): ?><div class="d-flex gap-1"><input class="form-control form-control-sm rate-input<?= invalid("items.{$oid}.tax_rate_override") ?>" name="items[<?= (int) $oid ?>][tax_rate_override]" value="<?= e($val("items.{$oid}.tax_rate_override", $ovr ? rtrim(Percent::format(Percent::fromDb($cur['tax_rate'])), '%') : '')) ?>" placeholder="GST %" inputmode="decimal" aria-label="GST rate override">
                    <input class="form-control form-control-sm<?= invalid("items.{$oid}.tax_override_reason") ?>" name="items[<?= (int) $oid ?>][tax_override_reason]" value="<?= e($val("items.{$oid}.tax_override_reason", $ovr ? (string) $cur['tax_note'] : '')) ?>" maxlength="255" placeholder="Reason" aria-label="Override reason"></div>
                    <?= $view->partial('partials/field-error', ['field' => "items.{$oid}.tax_rate_override"]) ?><?= $view->partial('partials/field-error', ['field' => "items.{$oid}.tax_override_reason"]) ?><?php endif; ?></td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <div class="card-body small text-secondary border-top"><i data-lucide="info" class="icon-sm"></i> Prices and discounts come from the order; tax is calculated by the server from the Phase 6 tax configuration on the invoice date. A tax override must be approved (Tax override workflow) before the invoice can be approved. Shipping and other charges go on the first invoice of the order.</div>
    </div>
    <?= $view->partial('partials/field-error', ['field' => 'items']) ?>
    <div class="d-flex gap-2"><button class="btn btn-primary" type="submit" <?= $series === [] ? 'disabled' : '' ?>><i data-lucide="save" class="icon-sm"></i><?= $isNew ? 'Save draft' : 'Save and recalculate' ?></button></div>
</form>
