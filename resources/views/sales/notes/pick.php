<?php
/** Pick the posted invoice a note is issued against. @var string $type @var list<array<string, mixed>> $invoices @var string $q */
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Support\RefundView;

$me = auth_user();
?>
<div class="page-head"><div><h1>New <?= e($type) ?> note</h1><p><?= $type === 'credit' ? 'A credit note reduces what the customer owes on a posted invoice: returned goods, a quantity, price or discount correction, or a cancelled / reversed invoice.' : 'A debit note adds to a posted invoice for a legitimate sales adjustment only: an additional charge or a price that was under-billed.' ?></p></div></div>
<form method="get" action="<?= e(route('sales.notes.create')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end"><input type="hidden" name="type" value="<?= e($type) ?>">
    <div class="col-md-6"><label class="form-label small" for="i-q">Find the invoice</label><input class="form-control" id="i-q" name="q" value="<?= e($q) ?>" placeholder="Invoice or order number" autofocus></div>
    <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><i data-lucide="search" class="icon-sm"></i>Search</button></div>
</div></form>
<div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">Posted invoices</h2></div>
<?php if ($invoices === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'search', 'text' => 'No posted invoices match.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Invoice</th><th>Date</th><th>Order</th><th>Customer</th><th>GSTIN</th><th class="text-end">Total</th><th>Notes</th><th></th></tr></thead><tbody>
<?php foreach ($invoices as $i): ?><tr><td data-label="Invoice" class="text-mono fw-semibold"><?= e($i['invoice_number']) ?><?= $i['status'] === 'reversed' ? ' <span class="badge rounded-pill badge-soft-secondary">Reversed</span>' : '' ?></td>
    <td data-label="Date"><?= e(format_date($i['invoice_date'])) ?></td><td data-label="Order" class="text-mono"><?= e($i['order_number']) ?></td><td data-label="Customer"><?= e(RefundView::customer($me, $i['customer_name'], AdjustmentNoteService::MODULE)) ?></td>
    <td data-label="GSTIN" class="text-mono small"><?= e($i['gstin']) ?></td><td data-label="Total" class="text-end"><?= RefundView::amount($i['grand_total']) ?></td><td data-label="Notes"><?= (int) $i['notes'] ?: '—' ?></td>
    <td class="text-end"><a class="btn btn-sm btn-primary" href="<?= e(route('sales.notes.create', ['type' => $type, 'invoice_id' => $i['id']])) ?>"><?= e(ucfirst($type)) ?> note</a></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?></div>
