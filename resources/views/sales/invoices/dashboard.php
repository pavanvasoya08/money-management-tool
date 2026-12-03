<?php
/**
 * Invoice dashboard (Phase 9B). Invoice totals are what was invoiced — not payments, settlements or a GST return.
 * @var array<string, int> $byStatus @var array<string, mixed> $posted @var list<array<string, mixed>> $awaiting @var list<array<string, mixed>> $recent
 */
use App\Services\Sales\InvoiceService;
use App\Support\SalesView;

$me = auth_user();
$amt = static fn (mixed $v, string $c = 'INR'): string => SalesView::amountFor($me, InvoiceService::MODULE, 'invoice_amount', $v, $c);
$list = static fn (array $q = []): string => route('sales.invoices.index', $q);
$tiles = [
    ['Draft', $byStatus['draft'], 'file-pen', 'tone-slate', $list(['status' => 'draft'])],
    ['Pending approval', $byStatus['pending_approval'], 'hourglass', 'tone-violet', $list(['status' => 'pending_approval'])],
    ['Approved — not posted', $byStatus['approved'], 'stamp', 'tone-blue', $list(['status' => 'approved'])],
    ['Posted', $byStatus['posted'], 'file-check', 'tone-green', $list(['status' => 'posted'])],
    ['Cancelled', $byStatus['cancelled'], 'circle-x', 'tone-red', $list(['status' => 'cancelled'])],
    ['Reversed', $byStatus['reversed'], 'undo-2', 'tone-amber', $list(['status' => 'reversed'])],
];
?>
<div class="page-head">
    <div><h1>Invoices</h1><p>GST invoices raised from confirmed sales orders. A number is given only when an approved invoice is posted; posted invoices never change.</p></div>
    <div class="page-actions">
        <a class="btn btn-light" href="<?= e($list()) ?>"><i data-lucide="list" class="icon-sm"></i>All invoices</a>
        <?php if (can('sales_invoices.manage_numbering')): ?><a class="btn btn-light" href="<?= e(route('sales.invoices.series')) ?>"><i data-lucide="list-ordered" class="icon-sm"></i>Series</a><?php endif; ?>
    </div>
</div>
<?php if ($reviews > 0 || $series === 0): ?><div class="alert alert-warning small d-flex flex-wrap gap-3"><i data-lucide="triangle-alert" class="icon-sm"></i>
    <?php if ($reviews > 0): ?><a href="<?= e($list(['status' => 'draft'])) ?>"><?= (int) $reviews ?> draft(s) need a tax review</a><?php endif; ?>
    <?php if ($series === 0): ?><span>No active invoice series — <?= can('sales_invoices.manage_numbering') ? '<a href="' . e(route('sales.invoices.series', ['new' => 1])) . '">create one per GSTIN</a>' : 'ask an administrator to create one' ?> before posting invoices.</span><?php endif; ?>
</div><?php endif; ?>

<div class="card app-card mb-4"><div class="card-header">Invoices by status</div><div class="card-body"><div class="kpi-group product-kpis">
    <?php foreach ($tiles as [$label, $value, $icon, $tone, $url]): ?><a class="stat-card" href="<?= e($url) ?>"><span class="stat-icon <?= e($tone) ?>"><i data-lucide="<?= e($icon) ?>"></i></span><span class="stat-label"><?= e($label) ?></span><span class="stat-value"><?= number_format((int) $value) ?></span></a><?php endforeach; ?>
</div></div></div>

<div class="card app-card mb-4"><div class="card-header">Posted this month</div><div class="card-body">
    <div class="kpi-group product-kpis">
        <div class="stat-card"><span class="stat-icon tone-blue"><i data-lucide="hash"></i></span><span class="stat-label">Invoices</span><span class="stat-value"><?= number_format((int) $posted['n']) ?></span></div>
        <div class="stat-card"><span class="stat-icon tone-blue"><i data-lucide="indian-rupee"></i></span><span class="stat-label">Taxable value</span><span class="stat-value"><?= $amt($posted['taxable']) ?></span></div>
        <div class="stat-card"><span class="stat-icon tone-violet"><i data-lucide="percent"></i></span><span class="stat-label">GST charged</span><span class="stat-value"><?= $amt($posted['tax']) ?></span></div>
        <div class="stat-card"><span class="stat-icon tone-green"><i data-lucide="receipt-indian-rupee"></i></span><span class="stat-label">Invoice value</span><span class="stat-value"><?= $amt($posted['total']) ?></span></div>
    </div>
    <p class="small text-secondary mt-3 mb-0"><i data-lucide="info" class="icon-sm"></i> Invoiced amounts are not payments received. GST returns (GSTR-1/3B), e-invoicing and input tax credit are not part of this module (Phase 13).</p>
</div></div>

<div class="row g-4">
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Orders waiting for an invoice</div>
        <?php if ($awaiting === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'circle-check', 'text' => can('sales_orders.view') ? 'Every confirmed order is fully invoiced.' : 'You cannot see sales orders.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Order</th><th>Customer</th><th>Date</th><th></th></tr></thead><tbody>
            <?php foreach ($awaiting as $o): ?><tr><td data-label="Order"><a class="text-mono fw-semibold" href="<?= e(route('sales.orders.show', ['id' => $o['id'], 'tab' => 'invoices'])) ?>"><?= e($o['order_number']) ?></a></td>
                <td data-label="Customer"><?= e(SalesView::customer($me, 'customer_name', $o['customer_name']) ?: '—') ?></td><td data-label="Date"><?= e(format_date($o['order_date'])) ?></td>
                <td class="text-end"><?php if (can('sales_invoices.create')): ?><a class="btn btn-sm btn-light" href="<?= e(route('sales.invoices.create', ['order' => $o['id']])) ?>"><i data-lucide="file-plus" class="icon-sm"></i>Invoice</a><?php endif; ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
    <div class="col-xl-6"><div class="card app-card h-100"><div class="card-header">Recent invoices</div>
        <?php if ($recent === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'file-text', 'text' => 'No invoices yet.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Invoice</th><th>Order</th><th>Status</th><th class="text-end">Total</th></tr></thead><tbody>
            <?php foreach ($recent as $r): ?><tr><td data-label="Invoice"><a class="text-mono fw-semibold" href="<?= e(route('sales.invoices.show', ['id' => $r['id']])) ?>"><?= e($r['invoice_number'] ?? 'Draft #' . $r['id']) ?></a><span class="d-block small text-secondary"><?= e(format_date($r['invoice_date'])) ?></span></td>
                <td data-label="Order" class="text-mono"><?= e($r['order_number']) ?></td><td data-label="Status"><?= SalesView::pill((string) $r['status'], InvoiceService::STATUSES[$r['status']]) ?></td><td data-label="Total" class="text-end"><?= $amt($r['grand_total'], (string) $r['currency']) ?></td></tr><?php endforeach; ?>
        </tbody></table></div><?php endif; ?></div></div>
</div>
