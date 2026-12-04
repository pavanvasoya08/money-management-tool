<?php
/** Refund and note reports index. @var array<string, mixed> $f */
use App\Services\Sales\Refunds\RefundReportService;

$qs = RefundReportService::query($f);
$icons = ['register' => 'list', 'customer' => 'users-round', 'order' => 'shopping-bag', 'return' => 'package-open', 'platform' => 'store', 'method' => 'credit-card', 'failed' => 'circle-alert',
    'credit_notes' => 'file-minus', 'debit_notes' => 'file-plus', 'bank' => 'landmark', 'tax' => 'percent'];
?>
<div class="page-head"><div><h1>Refund reports</h1><p>Calculated from the stored refunds, refund payments and notes within your access. "Refunded" always means confirmed payments. Export as CSV or Excel where you are allowed to.</p></div></div>
<div class="row g-3">
<?php foreach (RefundReportService::REPORTS as $k => [$title, $desc]): if (in_array($k, ['credit_notes', 'debit_notes'], true) && !can('sales_adjustment_notes.view')) { continue; } ?>
    <div class="col-md-6 col-xl-3"><a class="card app-card h-100 text-decoration-none report-link" href="<?= e(route('sales.refunds.report', ['report' => $k] + $qs)) ?>"><div class="card-body">
        <i data-lucide="<?= e($icons[$k]) ?>" class="mb-2"></i><h2 class="h6"><?= e($title) ?></h2><p class="small text-secondary mb-0"><?= e($desc) ?></p></div></a></div>
<?php endforeach; ?>
</div>
