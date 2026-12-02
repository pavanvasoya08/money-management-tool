<?php
/** @var \App\Core\Paginator $rows @var array<string, mixed> $f */
use App\Services\Sales\CustomerService;
use App\Support\SalesView;

$me = auth_user();
$sel = static fn (string $k, string $v): string => (string) ($f[$k] ?? '') === $v ? 'selected' : '';
?>
<div class="card app-card list-card">
    <div class="list-card-head"><div><h1>Customers</h1><p>Individuals, businesses, marketplace buyers and guests. Only what orders need is stored; contact details are masked for users without access.</p></div>
        <div class="page-actions"><?php if (can('sales_orders.manage_customers')): ?><a class="btn btn-primary" href="<?= e(route('sales.customers.create')) ?>"><i data-lucide="plus" class="icon-sm"></i>Add customer</a><?php endif; ?></div></div>
    <form class="table-toolbar flex-wrap" method="get" action="<?= e(route('sales.customers.index')) ?>" role="search">
        <div class="input-icon toolbar-search"><i data-lucide="search"></i><input class="form-control" type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Name, business or code<?= $f['sensitive'] ? ', mobile, e-mail, GSTIN' : '' ?>" aria-label="Search"></div>
        <select class="form-select toolbar-select" name="type" aria-label="Type"><option value="">All types</option><?php foreach (CustomerService::TYPES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('type', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <select class="form-select toolbar-select" name="status" aria-label="Status"><option value="">Active &amp; inactive</option><?php foreach (CustomerService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <button class="btn btn-outline-secondary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
    </form>
    <?php if ($rows->items === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'users', 'text' => 'No customers found.']) ?></div><?php else: ?>
    <div class="table-responsive"><table class="table app-table mb-0 table-stack">
        <thead><tr><th>Customer</th><th>Type</th><th>Mobile</th><th>E-mail</th><th>City</th><th class="text-end">Orders</th><th>Status</th></tr></thead>
        <tbody><?php foreach ($rows->items as $c): ?><tr>
            <td data-label="Customer"><a class="fw-semibold" href="<?= e(route('sales.customers.show', ['id' => $c['id']])) ?>"><?= e(SalesView::customer($me, 'customer_name', $c['name'])) ?></a><span class="d-block small text-mono text-secondary"><?= e($c['customer_code']) ?></span><?php if ($c['business_name']): ?><span class="d-block small"><?= e($c['business_name']) ?></span><?php endif; ?></td>
            <td data-label="Type"><?= e(CustomerService::TYPES[$c['customer_type']] ?? $c['customer_type']) ?></td>
            <td data-label="Mobile"><?= e(SalesView::customer($me, 'customer_phone', $c['mobile']) ?: '—') ?></td>
            <td data-label="E-mail"><?= e(SalesView::customer($me, 'customer_email', $c['email']) ?: '—') ?></td>
            <td data-label="City"><?= e($c['city'] ?? '—') ?></td>
            <td data-label="Orders" class="text-end"><?= (int) $c['order_count'] ?></td>
            <td data-label="Status"><?= SalesView::pill((string) $c['status']) ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?= $view->partial('partials/pagination', ['paginator' => $rows]) ?>
    <?php endif; ?>
</div>
