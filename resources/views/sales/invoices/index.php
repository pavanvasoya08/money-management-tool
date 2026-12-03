<?php
/** All invoices. @var \App\Core\Paginator $rows @var array<string, mixed> $f @var list<array<string, mixed>> $gsts */
use App\Services\Sales\InvoiceService;
use App\Support\SalesView;

$me = auth_user();
$amt = static fn (mixed $v, string $c = 'INR'): string => SalesView::amountFor($me, InvoiceService::MODULE, 'invoice_amount', $v, $c);
?>
<div class="page-head">
    <div><h1>All invoices</h1><p>Drafts, approved and posted invoices with their order, customer and supplier GSTIN.</p></div>
    <div class="page-actions"><?php if (can('sales_invoices.export')): ?><a class="btn btn-light" href="<?= e(route('sales.invoices.export', array_filter($f))) ?>"><i data-lucide="download" class="icon-sm"></i>Export CSV</a><?php endif; ?></div>
</div>
<form method="get" action="<?= e(route('sales.invoices.index')) ?>" class="card app-card filter-card mb-3"><div class="card-body row g-2 align-items-end">
    <div class="col-md-3"><label class="form-label small" for="f-q">Search</label><input class="form-control form-control-sm" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Invoice, order, customer"></div>
    <div class="col-md-2"><label class="form-label small" for="f-status">Status</label><select class="form-select form-select-sm" id="f-status" name="status"><option value="">All</option><?php foreach (InvoiceService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $f['status'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-gst">GSTIN</label><select class="form-select form-select-sm" id="f-gst" name="gst"><option value="">All</option><?php foreach ($gsts as $g): ?><option value="<?= (int) $g['id'] ?>" <?= (string) $f['gst'] === (string) $g['id'] ? 'selected' : '' ?>><?= e($g['gstin']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label small" for="f-from">From</label><input class="form-control form-control-sm" type="date" id="f-from" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="col-md-2"><label class="form-label small" for="f-to">To</label><input class="form-control form-control-sm" type="date" id="f-to" name="to" value="<?= e($f['to']) ?>"></div>
    <div class="col-md-1"><button class="btn btn-sm btn-primary w-100" type="submit">Filter</button></div>
</div></form>
<div class="card app-card list-card">
    <?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'file-text', 'text' => array_filter($f) !== [] ? 'No invoices match the filters.' : 'No invoices yet. Open a confirmed order and choose “Create invoice”.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Invoice</th><th>Date</th><th>Order</th><th>Customer</th><th>Supplier GSTIN</th><th>Status</th><th class="text-end">Taxable</th><th class="text-end">Tax</th><th class="text-end">Total</th></tr></thead>
        <tbody><?php foreach ($rows->items as $r): ?><tr>
            <td data-label="Invoice"><a class="fw-semibold text-mono" href="<?= e(route('sales.invoices.show', ['id' => $r['id']])) ?>"><?= e($r['invoice_number'] ?? 'Draft #' . $r['id']) ?></a><?= $r['document_type'] === 'bill_of_supply' ? '<span class="d-block small text-secondary">Bill of supply</span>' : '' ?><?= $r['tax_status'] === 'review_required' ? '<span class="d-block">' . SalesView::pill('review_required', 'Tax review') . '</span>' : '' ?></td>
            <td data-label="Date"><?= e(format_date($r['invoice_date'])) ?></td>
            <td data-label="Order" class="text-mono"><?= can('sales_orders.view') ? '<a href="' . e(route('sales.orders.show', ['id' => $r['order_id']])) . '">' . e($r['order_number']) . '</a>' : e($r['order_number']) ?></td>
            <td data-label="Customer"><?= e(SalesView::customer($me, 'customer_name', $r['customer_name']) ?: '—') ?></td>
            <td data-label="GSTIN" class="text-mono small"><?= e($r['gstin']) ?></td>
            <td data-label="Status"><?= SalesView::pill((string) $r['status'], InvoiceService::STATUSES[$r['status']]) ?></td>
            <td data-label="Taxable" class="text-end"><?= $amt($r['taxable_total'], (string) $r['currency']) ?></td>
            <td data-label="Tax" class="text-end"><?= $amt($r['tax_total'], (string) $r['currency']) ?></td>
            <td data-label="Total" class="text-end fw-semibold"><?= $amt($r['grand_total'], (string) $r['currency']) ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?= $view->partial('partials/pagination', ['paginator' => $rows]) ?>
    <?php endif; ?>
</div>
