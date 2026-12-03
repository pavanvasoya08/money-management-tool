<?php
/** Printable package labels: one per package with sender, recipient, AWB and package details. @var array<string, mixed> $d @var array<string, mixed> $o @var list<array<string, mixed>> $packages @var array<string, mixed>|null $from */
use App\Support\SalesView;

$me = auth_user();
$count = count($packages);
?>
<div class="d-flex justify-content-between align-items-center mb-3 no-print"><h1 class="h5 mb-0">Labels for <span class="text-mono"><?= e($d['dispatch_no']) ?></span></h1><button class="btn btn-sm btn-primary" type="button" data-print><i data-lucide="printer" class="icon-sm"></i>Print</button></div>
<div class="label-sheet"><?php foreach ($packages as $i => $p): ?><div class="label">
    <div class="d-flex justify-content-between"><div><small>FROM</small><br><b><?= e($from['name'] ?? '') ?></b><br><small><?= e(trim(($from['line1'] ?? '') . ', ' . ($from['city'] ?? '') . ', ' . ($from['state_name'] ?? '') . ' ' . ($from['pin_code'] ?? ''), ', ')) ?></small></div>
        <div class="text-end"><small>PACKAGE</small><br><b><?= $i + 1 ?> / <?= $count ?></b><br><small class="text-mono"><?= e($p['package_ref']) ?></small></div></div>
    <hr><small>TO</small><br><b><?= e(SalesView::customer($me, 'customer_name', $o['customer_name'] ?? '') ?: '—') ?></b><br><?= e(SalesView::address($me, $o['shipping_snapshot']) ?: '—') ?>
    <hr><div class="d-flex justify-content-between align-items-end"><div><small><?= e($d['provider_name'] ?? 'Hand delivery') ?> · AWB</small><div class="awb"><?= e($d['awb_number'] ?? $d['tracking_number'] ?? '—') ?></div></div>
        <div class="text-end small">Order <b class="text-mono"><?= e($o['order_number']) ?></b><br><?= $p['weight_kg'] !== null ? e(rtrim(rtrim((string) $p['weight_kg'], '0'), '.')) . ' kg' : '' ?></div></div>
</div><?php endforeach; ?></div>
<p class="small text-secondary no-print">These are the business's own labels. Courier-generated labels (with barcodes from the courier) require a courier integration, which is not installed.</p>
