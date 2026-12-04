<?php
/** Return reports index. @var array<string, mixed> $f */
use App\Services\Sales\Returns\SalesReturnReportService;

$qs = SalesReturnReportService::query($f);
$icons = ['register' => 'list', 'product' => 'package', 'platform' => 'store', 'customer' => 'users-round', 'reasons' => 'list-checks', 'damaged' => 'package-x', 'warehouse' => 'warehouse', 'acceptance' => 'scale'];
?>
<div class="page-head"><div><h1>Return reports</h1><p>Every report is calculated from the stored return records within your access, with date and business filters, and can be exported as CSV or Excel where you are allowed to.</p></div></div>
<div class="row g-3">
<?php foreach (SalesReturnReportService::REPORTS as $k => [$title, $desc]): ?>
    <div class="col-md-6 col-xl-3"><a class="card app-card h-100 text-decoration-none report-link" href="<?= e(route('sales.returns.report', ['report' => $k] + $qs)) ?>"><div class="card-body">
        <i data-lucide="<?= e($icons[$k]) ?>" class="mb-2"></i><h2 class="h6"><?= e($title) ?></h2><p class="small text-secondary mb-0"><?= e($desc) ?></p></div></a></div>
<?php endforeach; ?>
</div>
