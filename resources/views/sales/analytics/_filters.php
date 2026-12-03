<?php
/**
 * Analytics filter bar (GET). Every filter is applied on the server; dates default to this financial year.
 * @var array<string, mixed> $f @var array<string, mixed> $opts @var list<string> $filterSet @var string $screen @var list<array<string, mixed>> $saved
 */
use App\Services\Sales\Analytics\AnalyticsFilter;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;

$has = static fn (string $k): bool => in_array($k, $filterSet, true);
$sel = static fn (string $k, mixed $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$action = \App\Core\App::request()->path;
$fyNow = \App\Services\Sales\InvoiceSeriesService::financialYear(BusinessDate::today());
$fys = [];
for ($y = (int) substr($fyNow, 0, 4); $y >= (int) substr($fyNow, 0, 4) - 4; $y--) {
    $fys[] = sprintf('%04d-%02d', $y, ($y + 1) % 100);
}
$query = AnalyticsFilter::query($f);
?>
<form method="get" action="<?= e($action) ?>" class="card app-card filter-card mb-3 d-print-none" data-analytics-filters>
    <div class="card-body row g-2 align-items-end">
        <?php if (($f['group'] ?? '') !== ''): ?><input type="hidden" name="group" value="<?= e($f['group']) ?>"><?php endif; ?>
        <div class="col-6 col-md-2"><label class="form-label small" for="af-preset">Period</label><select class="form-select form-select-sm" id="af-preset" name="preset"><option value=""><?= ($f['fy'] ?? '') !== '' ? 'Financial year →' : 'Custom dates' ?></option><?php foreach (AnalyticsFilter::PRESETS as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('preset', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="af-fy">Financial year</label><select class="form-select form-select-sm" id="af-fy" name="fy"><option value="">—</option><?php foreach ($fys as $y): ?><option value="<?= e($y) ?>" <?= $sel('fy', $y) ?>>FY <?= e($y) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="af-from">From</label><input class="form-control form-control-sm" type="date" id="af-from" name="from" value="<?= e($f['from']) ?>"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="af-to">To</label><input class="form-control form-control-sm" type="date" id="af-to" name="to" value="<?= e($f['to']) ?>"></div>
        <?php if ($has('granularity')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-gran">Group by</label><select class="form-select form-select-sm" id="af-gran" name="granularity"><option value="">Automatic</option><?php foreach (AnalyticsFilter::GRANULARITY as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('granularity', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('source')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-source">Order source</label><select class="form-select form-select-sm" id="af-source" name="source"><option value="">All sources</option><?php foreach (SalesOrderService::SOURCES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('source', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('platform')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-platform">Platform</label><select class="form-select form-select-sm" id="af-platform" name="platform"><option value="">All platforms</option><?php foreach ($opts['platforms'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('platform', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('account')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-account">Seller account</label><select class="form-select form-select-sm" id="af-account" name="account"><option value="">All seller accounts</option><?php foreach ($opts['accounts'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('account', $o['id']) ?>><?= e($o['platform_name'] . ' · ' . $o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('customer') && $opts['customers'] !== []): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-customer">Customer</label><select class="form-select form-select-sm" id="af-customer" name="customer"><option value="">All customers</option><?php foreach ($opts['customers'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('customer', $o['id']) ?>><?= e($o['customer_code']) ?><?= can('sales_analytics.view_customer_analytics') && \App\Core\App::fields()->access(auth_user(), 'sales_analytics', 'customer_name')->showsRealValue() ? ' · ' . e($o['name']) : '' ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('product') && $opts['products'] !== []): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-product">Product</label><select class="form-select form-select-sm" id="af-product" name="product"><option value="">All products</option><?php foreach ($opts['products'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('product', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('variant') && ($opts['variants'] ?? []) !== []): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-variant">Variant</label><select class="form-select form-select-sm" id="af-variant" name="variant"><option value="">All variants</option><?php foreach ($opts['variants'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('variant', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('category') && $opts['categories'] !== []): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-category">Category</label><select class="form-select form-select-sm" id="af-category" name="category"><option value="">All categories</option><?php foreach ($opts['categories'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('category', $o['id']) ?>><?= str_repeat('— ', (int) ($o['depth'] ?? 0)) . e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('brand') && $opts['brands'] !== []): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-brand">Brand</label><select class="form-select form-select-sm" id="af-brand" name="brand"><option value="">All brands</option><?php foreach ($opts['brands'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('brand', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('gst')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-gst">GST registration</label><select class="form-select form-select-sm" id="af-gst" name="gst"><option value="">All GSTINs</option><?php foreach ($opts['gsts'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('gst', $o['id']) ?>><?= e($o['gstin']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('activity')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-activity">Business activity</label><select class="form-select form-select-sm" id="af-activity" name="activity"><option value="">All activities</option><?php foreach ($opts['activities'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('activity', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('warehouse')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-warehouse">Warehouse</label><select class="form-select form-select-sm" id="af-warehouse" name="warehouse"><option value="">All warehouses</option><?php foreach ($opts['warehouses'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('warehouse', $o['id']) ?>><?= e($o['code']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('status')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-status">Order status</label><select class="form-select form-select-sm" id="af-status" name="status"><option value="">All statuses</option><?php foreach (SalesOrderService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('payment')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-payment">Payment status</label><select class="form-select form-select-sm" id="af-payment" name="payment"><option value="">All</option><?php foreach (SalesOrderService::PAYMENT as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('payment', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('fulfillment')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-fulfillment">Fulfillment status</label><select class="form-select form-select-sm" id="af-fulfillment" name="fulfillment"><option value="">All</option><?php foreach (SalesOrderService::FULFILLMENT as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('fulfillment', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('invoice_status')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-inv">Invoice status</label><select class="form-select form-select-sm" id="af-inv" name="invoice_status"><option value="">Posted (values) / all (list)</option><?php foreach (InvoiceService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('invoice_status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($has('q')): ?><div class="col-6 col-md-2"><label class="form-label small" for="af-q">Search</label><input class="form-control form-control-sm" id="af-q" name="q" value="<?= e($f['q']) ?>" placeholder="Number, AWB …"></div><?php endif; ?>
        <?php if ($has('compare')): ?>
            <div class="col-6 col-md-2"><label class="form-label small" for="af-cf">Compare with: from</label><input class="form-control form-control-sm" type="date" id="af-cf" name="compare_from" value="<?= e($f['compare_from']) ?>"></div>
            <div class="col-6 col-md-2"><label class="form-label small" for="af-ct">Compare with: to</label><input class="form-control form-control-sm" type="date" id="af-ct" name="compare_to" value="<?= e($f['compare_to']) ?>"></div>
        <?php endif; ?>
        <div class="col-12 col-md-auto d-flex gap-2">
            <button class="btn btn-sm btn-primary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button>
            <a class="btn btn-sm btn-light" href="<?= e($action) ?>?preset=this_fy">Reset</a>
        </div>
    </div>
    <div class="card-footer bg-white d-flex flex-wrap gap-2 align-items-center small">
        <span class="text-secondary"><i data-lucide="calendar-range" class="icon-sm"></i> <?= e(BusinessDate::format((string) $f['from'])) ?> – <?= e(BusinessDate::format((string) $f['to'])) ?></span>
        <?php foreach ($saved as $sv): ?><a class="badge text-bg-light text-decoration-none" href="<?= e(route('sales.analytics.saved.open', ['id' => $sv['id']])) ?>"><i data-lucide="bookmark" class="icon-sm"></i><?= e($sv['name']) ?><?= (int) $sv['is_default'] ? ' (default)' : '' ?></a><?php endforeach; ?>
        <?php if (can('sales_analytics.manage_saved_reports') && $screen !== 'reconciliation'): ?><button class="btn btn-sm btn-link ms-auto" type="button" data-bs-toggle="collapse" data-bs-target="#save-filters" aria-expanded="false"><i data-lucide="bookmark-plus" class="icon-sm"></i>Save these filters</button><?php endif; ?>
    </div>
</form>
<?php if (can('sales_analytics.manage_saved_reports') && $screen !== 'reconciliation'): ?>
<form method="post" action="<?= e(route('sales.analytics.saved.save')) ?>" class="collapse card app-card mb-3 d-print-none" id="save-filters"><div class="card-body row g-2 align-items-end"><?= csrf_field() ?>
    <input type="hidden" name="report" value="<?= e($screen) ?>"><input type="hidden" name="back" value="<?= e($action . ($query !== [] ? '?' . http_build_query($query) : '')) ?>">
    <?php foreach ($query as $k => $v): ?><input type="hidden" name="filters[<?= e((string) $k) ?>]" value="<?= e((string) $v) ?>"><?php endforeach; ?>
    <div class="col-md-4"><label class="form-label small" for="sf-name">Name</label><input class="form-control form-control-sm" id="sf-name" name="name" maxlength="100" required placeholder="e.g. Amazon this quarter"></div>
    <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="sf-dates" name="keep_dates" value="1"><label class="form-check-label small" for="sf-dates">Keep these exact dates</label></div></div>
    <div class="col-md-3"><div class="form-check"><input class="form-check-input" type="checkbox" id="sf-def" name="is_default" value="1"><label class="form-check-label small" for="sf-def">Open this page with these filters</label></div></div>
    <div class="col-md-2"><button class="btn btn-sm btn-primary w-100" type="submit">Save</button></div>
    <div class="col-12 small text-secondary">Saved filters are yours only and are checked against your permissions every time they are used. A period such as "This month" moves with the calendar.</div>
</div></form>
<?php endif; ?>
