<?php
/** Refund payments by status (awaiting confirmation by default). @var list<array<string, mixed>> $rows @var string $status */
use App\Services\Sales\Refunds\RefundPaymentService;
use App\Support\RefundView;

$me = auth_user();
$tabs = ['recorded' => 'Awaiting confirmation', 'confirmed' => 'Confirmed', 'failed' => 'Failed', 'reversed' => 'Reversed'];
?>
<div class="page-head"><div><h1>Refund payments</h1><p>Payments recorded against approved refunds. A payment is confirmed by someone other than the person who recorded it; bank-paid ones only after their bank withdrawal is posted. Failed payments stay here and are retried with a new payment on the refund.</p></div></div>
<ul class="nav app-tabs mb-3"><?php foreach ($tabs as $k => $l): ?><li class="nav-item"><a class="nav-link <?= $status === $k ? 'active' : '' ?>" href="<?= e(route('sales.refunds.payments', ['status' => $k])) ?>"><?= e($l) ?></a></li><?php endforeach; ?></ul>
<div class="card app-card list-card">
<?php if ($rows === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'banknote', 'text' => 'No payments in this list.']) ?></div><?php else: ?>
<div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Payment</th><th>Refund / order</th><th>Customer</th><th>Method</th><th>Reference</th><th>Paid from / bank entry</th><th class="text-end">Amount</th><th>Recorded by</th><th>Status</th></tr></thead><tbody>
<?php foreach ($rows as $t): ?><tr>
    <td data-label="Payment" class="text-mono"><?= e($t['transaction_no']) ?><span class="d-block small text-secondary"><?= e(format_date($t['transaction_date'])) ?></span></td>
    <td data-label="Refund / order"><a class="text-mono" href="<?= e(route('sales.refunds.show', ['id' => $t['rid']])) ?>"><?= e($t['refund_no']) ?></a><span class="d-block small text-mono text-secondary"><?= e($t['order_number']) ?></span></td>
    <td data-label="Customer"><?= e(RefundView::customer($me, $t['customer_name'])) ?></td><td data-label="Method" class="small"><?= e($t['method_name']) ?></td>
    <td data-label="Reference" class="small text-mono"><?= e(RefundView::reference($me, $t['reference'] ?? $t['external_transaction_id'])) ?></td>
    <td data-label="Paid from" class="small"><?= $t['bank_account_name'] ? e($t['bank_account_name'] . ' ••' . $t['account_number_last4']) . '<span class="d-block text-secondary">' . e($t['bank_transaction_no'] . ' · ' . str_replace('_', ' ', (string) $t['bank_status'])) . '</span>' : '<span class="text-secondary">' . ($t['method_kind'] === 'marketplace' ? 'Marketplace settlement' : 'No bank entry') . '</span>' ?></td>
    <td data-label="Amount" class="text-end"><?= RefundView::amount($t['amount']) ?></td><td data-label="Recorded by" class="small"><?= e($t['created_by_name'] ?? '') ?></td>
    <td data-label="Status"><?= RefundView::payment((string) $t['status']) ?><?= $t['failure_reason'] ? '<span class="d-block small text-danger">' . e($t['failure_reason']) . '</span>' : '' ?></td>
</tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
