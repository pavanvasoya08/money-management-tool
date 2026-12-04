<?php
/**
 * Refund: progress, amounts, lines, payments (record / confirm / fail / reverse), documents, linked notes and history.
 * @var array<string, mixed> $r @var list<array<string, mixed>> $items @var list<array<string, mixed>> $payments @var int $payable @var list<array<string, mixed>> $history
 * @var list<array<string, mixed>> $documents @var array<string, mixed>|null $pending @var array<string, int>|null $balance @var bool|null $canDecide
 * @var list<array<string, mixed>> $methods @var list<array<string, mixed>> $banks @var list<array<string, mixed>> $notes
 */
use App\Services\Sales\Refunds\RefundDocumentService;
use App\Services\Sales\Refunds\RefundPaymentService;
use App\Services\Sales\Refunds\SalesRefundService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;
use App\Support\RefundView;

$me = auth_user();
$id = (int) $r['id'];
$st = (string) $r['status'];
$X = 'sales_refunds.';
$steps = ['Requested', 'Approved', 'Payment recorded', 'Confirmed'];
$pos = match ($st) { 'draft' => -1, 'requested', 'pending_approval' => 0, 'approved', 'failed', 'reversed' => 1, 'processing' => 2, 'partially_refunded' => 2, 'refunded' => 4, default => -2 };
$showBank = can($X . 'view_bank_details');
?>
<div class="page-head">
    <div><h1 class="text-mono"><?= e($r['refund_no']) ?></h1><p><?= e(SalesRefundService::TYPES[$r['refund_type']]) ?> · order <?= can('sales_orders.view') ? '<a class="text-mono" href="' . e(route('sales.orders.show', ['id' => $r['order_id']])) . '">' . e($r['order_number']) . '</a>' : e($r['order_number']) ?>
        <?= $r['return_no'] ? ' · return <a class="text-mono" href="' . e(route('sales.returns.show', ['id' => $r['return_id']])) . '">' . e($r['return_no']) . '</a>' : '' ?>
        · <?= e(RefundView::customer($me, $r['customer_name'])) ?> · <?= RefundView::status($st) ?> <?= RefundView::pill($r['scope'] === 'full' ? 'refunded' : 'approved', $r['scope'] === 'full' ? 'Full refund' : 'Partial refund') ?></p></div>
    <div class="page-actions">
        <?php if ($st === 'draft' && can($X . 'edit_draft')): ?><a class="btn btn-light" href="<?= e(route('sales.refunds.edit', ['id' => $id])) ?>"><i data-lucide="pencil" class="icon-sm"></i>Edit</a><?php endif; ?>
        <?php if ($st === 'draft' && can($X . 'create')): ?><form method="post" action="<?= e(route('sales.refunds.submit', ['id' => $id])) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><i data-lucide="send" class="icon-sm"></i>Submit for approval</button></form><?php endif; ?>
        <?php if ($r['invoice_id'] !== null && $r['credit_note_id'] === null && in_array($st, ['approved', 'processing', 'partially_refunded', 'refunded'], true) && can('sales_adjustment_notes.create_credit')): ?>
            <a class="btn btn-light" href="<?= e(route('sales.notes.create', ['type' => 'credit', 'invoice_id' => $r['invoice_id'], 'return_id' => $r['return_id'], 'refund_id' => $id])) ?>"><i data-lucide="file-minus" class="icon-sm"></i>Issue credit note</a><?php endif; ?>
    </div>
</div>
<ol class="return-steps mb-4" aria-label="Refund progress">
    <?php foreach ($steps as $i => $label): $cls = in_array($st, ['rejected', 'cancelled'], true) ? ($i === 0 ? 'done' : '') : ($i < $pos ? 'done' : ($i === $pos ? 'current' : '')); ?>
    <li class="<?= $cls ?>"><span class="return-step-dot"><?= $cls === 'done' ? '<i data-lucide="check" class="icon-sm"></i>' : $i + 1 ?></span><span><?= e($label) ?></span></li>
    <?php endforeach; ?>
</ol>
<?php if ($st === 'pending_approval' && $pending !== null): ?><div class="alert alert-warning small"><i data-lucide="hourglass" class="icon-sm"></i> Waiting for the refund approval workflow (step <?= (int) $pending['current_step'] ?>). <a href="<?= e(route('approvals.show', ['id' => $pending['id']])) ?>">Open the request</a></div><?php endif; ?>
<?php if ($st === 'rejected'): ?><div class="alert alert-danger small"><i data-lucide="circle-x" class="icon-sm"></i> Rejected: <?= e($r['rejection_reason'] ?? '') ?></div><?php endif; ?>
<?php if ($st === 'cancelled'): ?><div class="alert alert-secondary small"><i data-lucide="circle-x" class="icon-sm"></i> Cancelled: <?= e($r['cancel_reason'] ?? '') ?></div><?php endif; ?>
<?php if ($st === 'failed'): ?><div class="alert alert-danger small"><i data-lucide="circle-alert" class="icon-sm"></i> The last payment failed. Nothing has been refunded. Record a new payment to retry.</div><?php endif; ?>
<?php if ($st === 'reversed'): ?><div class="alert alert-danger small"><i data-lucide="undo-2" class="icon-sm"></i> The confirmed payment was reversed — the money did not stay with the customer. Record a new payment or cancel the refund.</div><?php endif; ?>
<?php if ($st === 'processing'): ?><div class="alert alert-info small"><i data-lucide="loader" class="icon-sm"></i> A payment has been recorded but not yet confirmed. The refund is not shown as successful until it is confirmed.</div><?php endif; ?>

<?php if (($st === 'requested' && (can($X . 'approve') || can($X . 'reject'))) || ($st === 'pending_approval' && $canDecide)): ?>
<div class="card app-card mb-4 border-warning"><div class="card-header">Decision</div><div class="card-body row g-3">
    <?php if (can($X . 'approve')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.refunds.approve', ['id' => $id])) ?>"><?= csrf_field() ?>
        <label class="form-label small" for="ap-c">Comment (optional)</label><input class="form-control form-control-sm mb-2" id="ap-c" name="comment" maxlength="500">
        <button class="btn btn-success" type="submit"><i data-lucide="check" class="icon-sm"></i>Approve refund</button></form><?php endif; ?>
    <?php if (can($X . 'reject')): ?><form class="col-md-6" method="post" action="<?= e(route('sales.refunds.reject', ['id' => $id])) ?>"><?= csrf_field() ?>
        <label class="form-label small" for="rj-r">Reason for rejecting</label><input class="form-control form-control-sm mb-2<?= invalid('reason') ?>" id="rj-r" name="reason" maxlength="500" required>
        <button class="btn btn-outline-danger" type="submit"><i data-lucide="x" class="icon-sm"></i>Reject refund</button></form><?php endif; ?>
    <p class="small text-secondary mb-0 col-12">You cannot decide on a refund you requested. The amount is checked against the refundable balance again when it is approved.</p>
</div></div><?php endif; ?>

<div class="row g-4">
    <div class="col-xxl-4"><div class="row g-4 row-cols-1 row-cols-lg-2 row-cols-xxl-1"><div class="col">
        <div class="card app-card mb-4"><div class="card-header">Amounts</div><div class="card-body"><dl class="detail-stack mb-0">
            <div><dt>Goods (incl. tax)</dt><dd><?= RefundView::amount($r['goods_amount']) ?><span class="d-block small text-secondary">Taxable <?= RefundView::amount($r['taxable_amount']) ?> + tax <?= RefundView::amount($r['tax_amount']) ?></span></dd></div>
            <div><dt>Shipping &amp; other charges</dt><dd><?= RefundView::amount($r['shipping_amount']) ?></dd></div>
            <div><dt>Refund total</dt><dd class="fw-semibold"><?= RefundView::amount($r['total_amount']) ?></dd></div>
            <div><dt>Confirmed refunded</dt><dd class="<?= Money::fromDb($r['confirmed_amount']) > 0 ? 'text-success fw-semibold' : '' ?>"><?= RefundView::amount($r['confirmed_amount']) ?></dd></div>
            <?php if (in_array($st, SalesRefundService::PAYABLE, true)): ?><div><dt>Still to pay</dt><dd><?= RefundView::money($payable) ?></dd></div><?php endif; ?>
            <?php if ($balance !== null): ?><div><dt><?= $r['invoice_number'] ? 'Invoice ' . e($r['invoice_number']) : 'Order' ?></dt><dd class="small"><?= RefundView::money($balance['grand_total']) ?> · refundable balance now <?= RefundView::money($balance['balance']) ?></dd></div><?php endif; ?>
        </dl></div></div></div>
        <div class="col"><div class="card app-card mb-4"><div class="card-header">Request</div><div class="card-body"><dl class="detail-stack mb-0">
            <div><dt>Reason</dt><dd><?= e($r['reason']) ?></dd></div>
            <div><dt>Requested</dt><dd><?= e(format_date($r['request_date'])) ?> by <?= e($r['created_by_name'] ?? '') ?></dd></div>
            <div><dt>Original payment method</dt><dd><?= e($r['original_payment_method'] ?? '—') ?></dd></div>
            <div><dt>Refund by</dt><dd><?= e($r['method_name']) ?></dd></div>
            <?php if ($r['approved_by_name']): ?><div><dt>Approved</dt><dd><?= e($r['approved_by_name']) ?> · <?= e(format_datetime($r['approved_at'])) ?></dd></div><?php endif; ?>
            <?php if ($r['credit_note_number']): ?><div><dt>Pays out credit note</dt><dd class="text-mono"><a href="<?= e(route('sales.notes.show', ['id' => $r['credit_note_id']])) ?>"><?= e($r['credit_note_number']) ?></a></dd></div><?php endif; ?>
            <?php if ($r['notes']): ?><div><dt>Notes</dt><dd class="small"><?= nl2br(e($r['notes'])) ?></dd></div><?php endif; ?>
            <?php if ($r['platform_name'] || $r['account_name']): ?><div><dt>Channel</dt><dd><?= e(trim(($r['platform_name'] ?? '') . ($r['account_name'] ? ' · ' . $r['account_name'] : ''))) ?></dd></div><?php endif; ?>
            <?php if ($r['gstin']): ?><div><dt>GSTIN</dt><dd class="text-mono"><?= e($r['gstin']) ?></dd></div><?php endif; ?>
        </dl></div>
        <?php if (in_array($st, ['draft', 'requested', 'approved', 'failed', 'reversed'], true) && can($X . 'cancel')): ?><div class="card-footer bg-white"><form method="post" action="<?= e(route('sales.refunds.cancel', ['id' => $id])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
            <input class="form-control form-control-sm" name="reason" maxlength="500" placeholder="Reason for cancelling" aria-label="Reason for cancelling" required><button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Cancel request</button></form></div><?php endif; ?>
        </div></div></div>
        <?php if ($notes !== []): ?><div class="card app-card mb-4"><div class="card-header">Credit / debit notes</div><ul class="list-group list-group-flush">
            <?php foreach ($notes as $n): ?><li class="list-group-item d-flex justify-content-between"><a class="text-mono" href="<?= e(route('sales.notes.show', ['id' => $n['id']])) ?>"><?= e($n['note_number'] ?? ucfirst($n['note_type']) . ' note (draft)') ?></a><span><?= RefundView::amount($n['grand_total']) ?> <?= RefundView::note($n['status']) ?></span></li><?php endforeach; ?>
        </ul></div><?php endif; ?>
    </div>
    <div class="col-xxl-8">
        <div class="card app-card list-card mb-4"><div class="list-card-head"><h2 class="h6 mb-0">Refund lines</h2><span class="small text-secondary">Values from <?= $r['invoice_number'] ? 'invoice ' . e($r['invoice_number']) : 'the order (not invoiced)' ?></span></div>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>#</th><th>Kind</th><th>Description</th><th class="text-end">Qty</th><th class="text-end">Taxable</th><th class="text-end">Tax</th><th class="text-end">Amount</th></tr></thead><tbody>
        <?php foreach ($items as $it): ?><tr><td data-label="#"><?= (int) $it['line_no'] ?></td><td data-label="Kind" class="small"><?= e(SalesRefundService::KINDS[$it['kind']]) ?><?= $it['return_line_no'] ? '<span class="d-block text-secondary">Return line ' . (int) $it['return_line_no'] . '</span>' : '' ?></td>
            <td data-label="Description"><?= e($it['description']) ?></td><td data-label="Qty" class="text-end"><?= Qty::fromDb($it['quantity']) > 0 ? e(Qty::format(Qty::fromDb($it['quantity']))) : '—' ?></td>
            <td data-label="Taxable" class="text-end"><?= RefundView::amount($it['taxable_amount']) ?></td><td data-label="Tax" class="text-end"><?= RefundView::amount($it['tax_amount']) ?></td><td data-label="Amount" class="text-end fw-semibold"><?= RefundView::amount($it['amount']) ?></td></tr><?php endforeach; ?>
        </tbody><tfoot><tr><th colspan="4">Total</th><th class="text-end"><?= RefundView::money(Money::fromDb($r['taxable_amount']) + Money::fromDb($r['shipping_amount'])) ?></th><th class="text-end"><?= RefundView::amount($r['tax_amount']) ?></th><th class="text-end"><?= RefundView::amount($r['total_amount']) ?></th></tr></tfoot></table></div></div>

        <div class="card app-card list-card mb-4"><div class="list-card-head"><h2 class="h6 mb-0">Payments</h2><span class="small text-secondary">Only confirmed payments count as refunded</span></div>
        <?php if ($payments === []): ?><div class="card-body"><?= $view->partial('partials/empty', ['icon' => 'banknote', 'text' => in_array($st, SalesRefundService::PAYABLE, true) ? 'No payment recorded yet. Record it after the money has been sent.' : 'Payments can be recorded once the refund is approved.']) ?></div><?php else: ?>
        <div class="table-responsive"><table class="table app-table mb-0 table-stack"><thead><tr><th>Payment</th><th>Method &amp; reference</th><th>Paid from / bank entry</th><th class="text-end">Amount</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($payments as $t):
            $act = ($t['status'] === 'recorded' && (can($X . 'confirm_payment') || can($X . 'mark_failed'))) || ($t['status'] === 'confirmed' && ($t['bank_transaction_id'] !== null || can($X . 'reverse_payment'))); ?>
        <tr class="<?= $act ? 'border-bottom-0' : '' ?>">
            <td data-label="Payment" class="text-mono text-nowrap"><?= e($t['transaction_no']) ?><span class="d-block small text-secondary"><?= e(format_date($t['transaction_date'])) ?></span><span class="d-block small text-secondary text-wrap" style="font-family:inherit"><?= e($t['created_by_name'] ?? '') ?></span></td>
            <td data-label="Method &amp; reference" class="small"><?= e($t['method_name']) ?><?= $t['payment_provider'] ? ' · ' . e($t['payment_provider']) : '' ?>
                <?php foreach (array_filter([$t['reference'], $t['external_transaction_id'], $t['gateway_reference']]) as $ref): ?><span class="d-block text-mono text-secondary"><?= e(RefundView::reference($me, $ref)) ?></span><?php endforeach; ?></td>
            <td data-label="Paid from" class="small"><?php if ($t['bank_transaction_id'] !== null): ?><?= $showBank ? e($t['bank_account_name'] . ' ••' . $t['account_number_last4']) : 'Bank account' ?>
                <span class="d-block"><?= can('bank_accounts.view') ? '<a class="text-mono" href="' . e(route('bank.transactions.show', ['id' => $t['bank_transaction_id']])) . '">' . e($t['bank_transaction_no']) . '</a>' : e($t['bank_transaction_no']) ?> · <?= e(str_replace('_', ' ', (string) $t['bank_status'])) ?><?= $t['reconciliation_status'] === 'active' ? ' · reconciled' : '' ?></span>
                <?= $t['bank_posting_error'] ? '<span class="d-block text-danger">' . e($t['bank_posting_error']) . '</span>' : '' ?>
                <?php else: ?><span class="text-secondary"><?= $t['method_kind'] === 'marketplace' ? 'Marketplace settlement — no bank entry' : ($t['method_kind'] === 'payment_gateway' ? 'Gateway payout — no bank entry' : 'No bank entry') ?></span><?php endif; ?></td>
            <td data-label="Amount" class="text-end text-nowrap"><?= RefundView::amount($t['amount']) ?></td>
            <td data-label="Status"><?= RefundView::payment((string) $t['status']) ?>
                <?= $t['status'] === 'confirmed' ? '<span class="d-block small text-secondary">' . e(($t['confirmed_by_name'] ?? '') . ' · ' . format_datetime($t['confirmed_at'])) . '</span><span class="d-block small text-secondary">' . e($t['confirmation_note'] ?? '') . '</span>' : '' ?>
                <?= $t['failure_reason'] ? '<span class="d-block small text-danger">' . e($t['failure_reason']) . '</span>' : '' ?><?= $t['reversal_reason'] ? '<span class="d-block small text-danger">' . e($t['reversal_reason']) . '</span>' : '' ?></td></tr>
        <?php if ($act): ?><tr><td colspan="5" class="pt-0"><div class="d-flex flex-wrap gap-2 justify-content-end">
            <?php if ($t['status'] === 'recorded' && can($X . 'confirm_payment')): ?><form method="post" action="<?= e(route('sales.refunds.payment.confirm', ['txn' => $t['id']])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
                <input class="form-control form-control-sm" style="min-width:16rem" name="confirmation_note" maxlength="500" required placeholder="Verified against… (statement line, report)" aria-label="What the confirmation is based on"><button class="btn btn-sm btn-success text-nowrap" type="submit">Confirm payment</button></form><?php endif; ?>
            <?php if ($t['status'] === 'recorded' && can($X . 'mark_failed')): ?><form method="post" action="<?= e(route('sales.refunds.payment.fail', ['txn' => $t['id']])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
                <input class="form-control form-control-sm" style="min-width:12rem" name="reason" maxlength="500" required placeholder="Failure reason" aria-label="Failure reason"><button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Mark failed</button></form><?php endif; ?>
            <?php if ($t['status'] === 'confirmed' && $t['bank_transaction_id'] === null && can($X . 'reverse_payment')): ?><form method="post" action="<?= e(route('sales.refunds.payment.reverse', ['txn' => $t['id']])) ?>" class="d-flex gap-2"><?= csrf_field() ?>
                <input class="form-control form-control-sm" style="min-width:14rem" name="reason" maxlength="500" required placeholder="Why it was reversed" aria-label="Reversal reason"><button class="btn btn-sm btn-outline-danger text-nowrap" type="submit">Reverse</button></form><?php endif; ?>
            <?php if ($t['status'] === 'confirmed' && $t['bank_transaction_id'] !== null): ?><span class="small text-secondary">To reverse this payment, reverse its bank entry in Bank Accounts — the refund follows automatically.</span><?php endif; ?>
        </div></td></tr><?php endif; ?>
        <?php endforeach; ?>
        </tbody></table></div><?php endif; ?>
        <?php if (in_array($st, SalesRefundService::PAYABLE, true) && $payable > 0 && can($X . 'record_payment')): ?>
        <form method="post" action="<?= e(route('sales.refunds.payment.record', ['id' => $id])) ?>" enctype="multipart/form-data" class="card-body border-top row g-2" data-loading><?= csrf_field() ?>
            <h3 class="h6 col-12 mb-0">Record a payment</h3>
            <p class="small text-secondary col-12 mb-1">Record the refund after the money has been sent. Bank transfers and UPI create a bank withdrawal from the chosen account (bank approval and balance checks apply). Marketplace and gateway refunds create no bank entry — enter their refund ID.</p>
            <div class="col-md-4"><label class="form-label small" for="p-m">Method</label><select class="form-select form-select-sm<?= invalid('method_id') ?>" id="p-m" name="method_id" required><?php foreach ($methods as $m): if ($m['kind'] === 'original' || ($m['kind'] === 'cash' && !can($X . 'refund_cash'))) { continue; } ?><option value="<?= (int) $m['id'] ?>" <?= (string) old('method_id', (string) ($r['method_kind'] !== 'original' ? $r['requested_method_id'] : '')) === (string) $m['id'] ? 'selected' : '' ?>><?= e($m['name']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'method_id']) ?></div>
            <div class="col-md-2"><label class="form-label small" for="p-a">Amount</label><input class="form-control form-control-sm text-end<?= invalid('amount') ?>" id="p-a" name="amount" inputmode="decimal" required value="<?= e((string) old('amount', Money::toDb($payable))) ?>"><?= $view->partial('partials/field-error', ['field' => 'amount']) ?></div>
            <div class="col-md-3"><label class="form-label small" for="p-d">Payment date</label><input class="form-control form-control-sm<?= invalid('transaction_date') ?>" type="date" id="p-d" name="transaction_date" max="<?= e(BusinessDate::today()) ?>" required value="<?= e((string) old('transaction_date', BusinessDate::today())) ?>"><?= $view->partial('partials/field-error', ['field' => 'transaction_date']) ?></div>
            <div class="col-md-3"><label class="form-label small" for="p-b">Paid from bank account <span class="text-secondary">(bank / UPI)</span></label><select class="form-select form-select-sm<?= invalid('bank_account_id') ?>" id="p-b" name="bank_account_id"><option value="">—</option><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>" <?= (string) old('bank_account_id') === (string) $b['id'] ? 'selected' : '' ?>><?= e($b['display_name'] . ' ••' . $b['account_number_last4']) ?></option><?php endforeach; ?></select><?= $view->partial('partials/field-error', ['field' => 'bank_account_id']) ?></div>
            <div class="col-md-3"><label class="form-label small" for="p-r">Transaction reference (UTR / RRN)</label><input class="form-control form-control-sm<?= invalid('reference') ?>" id="p-r" name="reference" maxlength="100" value="<?= e((string) old('reference')) ?>"><?= $view->partial('partials/field-error', ['field' => 'reference']) ?></div>
            <div class="col-md-3"><label class="form-label small" for="p-x">Marketplace / gateway refund ID</label><input class="form-control form-control-sm<?= invalid('external_transaction_id') ?>" id="p-x" name="external_transaction_id" maxlength="100" value="<?= e((string) old('external_transaction_id')) ?>"><?= $view->partial('partials/field-error', ['field' => 'external_transaction_id']) ?></div>
            <div class="col-md-3"><label class="form-label small" for="p-g">Gateway reference <span class="text-secondary">(optional)</span></label><input class="form-control form-control-sm" id="p-g" name="gateway_reference" maxlength="100" value="<?= e((string) old('gateway_reference')) ?>"></div>
            <div class="col-md-3"><label class="form-label small" for="p-pr">Provider <span class="text-secondary">(optional)</span></label><input class="form-control form-control-sm" id="p-pr" name="payment_provider" maxlength="100" placeholder="e.g. Razorpay, Amazon" value="<?= e((string) old('payment_provider')) ?>"></div>
            <?php if (can($X . 'manage_documents')): ?><div class="col-md-6"><label class="form-label small" for="p-f">Proof <span class="text-secondary">(PDF / image, optional)</span></label><input class="form-control form-control-sm" type="file" id="p-f" name="proof" accept=".pdf,.png,.jpg,.jpeg,.webp"></div><?php endif; ?>
            <div class="col-md-6 form-check align-self-end ms-2"><input class="form-check-input" type="checkbox" id="p-dup" name="duplicate_ok" value="1"><label class="form-check-label small" for="p-dup">This is not a duplicate of a similar bank entry</label><?= $view->partial('partials/field-error', ['field' => 'duplicate_ok']) ?></div>
            <div class="col-12"><button class="btn btn-primary btn-sm" type="submit"><i data-lucide="banknote" class="icon-sm"></i>Record payment</button></div>
        </form><?php endif; ?>
        </div>

        <div class="card app-card list-card mb-4"><div class="list-card-head"><h2 class="h6 mb-0">Documents</h2></div>
        <?php if ($documents === []): ?><div class="card-body small text-secondary">No documents.</div><?php else: ?><ul class="list-group list-group-flush">
            <?php foreach ($documents as $d): ?><li class="list-group-item d-flex justify-content-between align-items-center gap-2"><span><a href="<?= e(route('sales.refunds.document', ['doc' => $d['id']])) ?>"><?= e($d['title']) ?></a>
                <span class="d-block small text-secondary"><?= e(RefundDocumentService::TYPES[$d['document_type']] ?? $d['document_type']) ?><?= $d['transaction_no'] ? ' · ' . e($d['transaction_no']) : '' ?> · <?= e($d['uploaded_by_name'] ?? '') ?> · <?= e(format_datetime($d['created_at'])) ?></span></span>
                <?php if (can($X . 'manage_documents')): ?><form method="post" action="<?= e(route('sales.refunds.document.archive', ['doc' => $d['id']])) ?>"><?= csrf_field() ?><button class="btn btn-sm btn-link text-danger" type="submit">Archive</button></form><?php endif; ?></li><?php endforeach; ?>
        </ul><?php endif; ?>
        <?php if (can($X . 'manage_documents') && !in_array($st, ['cancelled'], true)): ?><form method="post" action="<?= e(route('sales.refunds.upload', ['id' => $id])) ?>" enctype="multipart/form-data" class="card-body border-top row g-2 align-items-end"><?= csrf_field() ?>
            <div class="col-md-3"><label class="form-label small" for="d-t">Type</label><select class="form-select form-select-sm" id="d-t" name="document_type"><?php foreach (RefundDocumentService::TYPES as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-3"><label class="form-label small" for="d-ti">Title</label><input class="form-control form-control-sm" id="d-ti" name="title" maxlength="150"></div>
            <div class="col-md-4"><label class="form-label small" for="d-f">File</label><input class="form-control form-control-sm" type="file" id="d-f" name="file" required accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.xlsx"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-light w-100" type="submit">Upload</button></div></form><?php endif; ?>
        </div>

        <?php if (can($X . 'view_history')): ?><div class="card app-card list-card"><div class="list-card-head"><h2 class="h6 mb-0">History</h2></div><ul class="list-group list-group-flush">
            <?php foreach (array_reverse($history) as $h): ?><li class="list-group-item small"><span class="text-secondary"><?= e(format_datetime($h['created_at'])) ?> · <?= e($h['user_name'] ?? 'System') ?></span>
                <span class="d-block"><?= $h['from_status'] !== $h['to_status'] ? RefundView::status((string) $h['to_status']) . ' ' : '' ?><?= e($h['note'] ?? '') ?></span></li><?php endforeach; ?>
        </ul></div><?php endif; ?>
    </div>
</div>
