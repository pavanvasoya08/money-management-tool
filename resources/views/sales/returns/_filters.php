<?php
/** Server-side filters for the returns dashboard and reports. @var array<string, mixed> $f @var array<string, list<array<string, mixed>>> $opts @var string $action */
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;

$sel = static fn (string $name, string $label, array $items, string $valueKey, callable $text, mixed $cur): string => '<div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="rf-' . $name . '">' . e($label) . '</label><select class="form-select form-select-sm" id="rf-' . $name . '" name="' . $name . '"><option value="">All</option>'
    . implode('', array_map(static fn (array $i): string => '<option value="' . e((string) $i[$valueKey]) . '"' . ((string) $cur === (string) $i[$valueKey] ? ' selected' : '') . '>' . e($text($i)) . '</option>', $items)) . '</select></div>';
?>
<form method="get" action="<?= e($action) ?>" class="card app-card filter-card mb-4 d-print-none"><div class="card-body row g-2 align-items-end">
    <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="rf-from">Requested from</label><input class="form-control form-control-sm" type="date" id="rf-from" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="rf-to">to</label><input class="form-control form-control-sm" type="date" id="rf-to" name="to" value="<?= e($f['to']) ?>"></div>
    <?= $sel('status', 'Status', array_map(static fn ($k, $l) => ['k' => $k, 'l' => $l], array_keys(SalesReturnService::STATUSES), SalesReturnService::STATUSES), 'k', static fn ($i) => $i['l'], $f['status']) ?>
    <?= $sel('source', 'Order source', array_map(static fn ($k, $l) => ['k' => $k, 'l' => $l], array_keys(SalesOrderService::SOURCES), SalesOrderService::SOURCES), 'k', static fn ($i) => $i['l'], $f['source']) ?>
    <?= $sel('platform', 'Platform', $opts['platforms'], 'id', static fn ($i) => $i['name'], $f['platform']) ?>
    <?= $sel('account', 'Seller account', $opts['accounts'], 'id', static fn ($i) => $i['platform_name'] . ' · ' . $i['name'], $f['account']) ?>
    <?= $sel('customer', 'Customer', $opts['customers'], 'id', static fn ($i) => $i['customer_code'] . ' · ' . \App\Support\ReturnView::customer(auth_user(), $i['business_name'] ?: $i['name']), $f['customer']) ?>
    <?= $sel('product', 'Product', $opts['products'], 'id', static fn ($i) => $i['name'] . ($i['sku'] ? ' (' . $i['sku'] . ')' : ''), $f['product']) ?>
    <?= $sel('warehouse', 'Warehouse', $opts['warehouses'], 'id', static fn ($i) => $i['code'] . ' · ' . $i['name'], $f['warehouse']) ?>
    <?= $sel('partner', 'Partner', $opts['partners'], 'id', static fn ($i) => $i['name'], $f['partner']) ?>
    <?= $sel('gst', 'GST registration', $opts['gsts'], 'id', static fn ($i) => $i['gstin'], $f['gst']) ?>
    <div class="col-6 col-md-3 col-xl-2 d-flex gap-2"><button class="btn btn-sm btn-primary flex-fill" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button><a class="btn btn-sm btn-light" href="<?= e($action) ?>">Reset</a></div>
</div></form>
