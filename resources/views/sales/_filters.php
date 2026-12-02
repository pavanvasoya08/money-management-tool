<?php
/**
 * Shared filter bar for the sales dashboard and order list.
 * @var array<string, mixed> $f @var array<string, list<array<string, mixed>>> $opt @var list<array<string, mixed>> $customers @var string $action @var bool $search
 */
use App\Services\Sales\SalesOrderService;

$sel = static fn (string $k, int|string $v): string => (string) ($f[$k] ?? '') === (string) $v ? 'selected' : '';
$search ??= false;
?>
<form class="card app-card mb-4" method="get" action="<?= e($action) ?>" role="search">
    <div class="card-body row g-2 align-items-end">
        <?php if ($search): ?><div class="col-12 col-md-6 col-xl-4"><label class="form-label small" for="f-q">Search</label><div class="input-icon"><i data-lucide="search"></i><input class="form-control" type="search" id="f-q" name="q" value="<?= e($f['q']) ?>" placeholder="Order no., external ID, customer, mobile, SKU, product…"></div></div><?php endif; ?>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-from">From</label><input class="form-control" type="date" id="f-from" name="from" value="<?= e($f['from']) ?>"></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-to">To</label><input class="form-control" type="date" id="f-to" name="to" value="<?= e($f['to']) ?>"></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-src">Source</label><select class="form-select" id="f-src" name="source"><option value="">Any source</option><?php foreach (SalesOrderService::SOURCES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('source', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-pl">Platform</label><select class="form-select" id="f-pl" name="platform"><option value="">All platforms</option><?php foreach ($opt['platforms'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('platform', $o['id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-acc">Seller account</label><select class="form-select" id="f-acc" name="account"><option value="">All accounts</option><?php foreach ($opt['accounts'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('account', $o['id']) ?>><?= e($o['platform_name'] . ' · ' . $o['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-gst">GST registration</label><select class="form-select" id="f-gst" name="gst"><option value="">All GSTINs</option><?php foreach ($opt['gsts'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('gst', $o['id']) ?>><?= e($o['gstin']) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-wh">Warehouse</label><select class="form-select" id="f-wh" name="warehouse"><option value="">All warehouses</option><?php foreach ($opt['warehouses'] as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('warehouse', $o['id']) ?>><?= e($o['code'] . ' · ' . $o['name']) ?></option><?php endforeach; ?></select></div>
        <?php if ($customers !== []): ?><div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-cus">Customer</label><select class="form-select" id="f-cus" name="customer"><option value="">All customers</option><?php foreach ($customers as $o): ?><option value="<?= (int) $o['id'] ?>" <?= $sel('customer', $o['id']) ?>><?= e($o['name'] . ' (' . $o['customer_code'] . ')') ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-st">Order status</label><select class="form-select" id="f-st" name="status"><option value="">Any status</option><?php foreach (SalesOrderService::STATUSES as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('status', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-pay">Payment</label><select class="form-select" id="f-pay" name="payment"><option value="">Any payment</option><?php foreach (SalesOrderService::PAYMENT as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('payment', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-ful">Fulfillment</label><select class="form-select" id="f-ful" name="fulfillment"><option value="">Any fulfillment</option><?php foreach (SalesOrderService::FULFILLMENT as $k => $l): ?><option value="<?= e($k) ?>" <?= $sel('fulfillment', $k) ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
        <?php if ($search): ?>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-min">Total from (₹)</label><input class="form-control" id="f-min" name="min" value="<?= e($f['min']) ?>" inputmode="decimal"></div>
        <div class="col-6 col-md-3 col-xl-2"><label class="form-label small" for="f-max">Total up to (₹)</label><input class="form-control" id="f-max" name="max" value="<?= e($f['max']) ?>" inputmode="decimal"></div>
        <?php endif; ?>
        <div class="col-12 col-md-6 col-xl-2 d-flex gap-2"><button class="btn btn-primary" type="submit"><i data-lucide="filter" class="icon-sm"></i>Apply</button><?php if (array_filter($f) !== []): ?><a class="btn btn-link text-secondary" href="<?= e($action) ?>">Clear</a><?php endif; ?></div>
    </div>
</form>
