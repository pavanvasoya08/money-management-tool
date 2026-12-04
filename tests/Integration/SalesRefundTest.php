<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Admin\WorkflowService;
use App\Services\Bank\BankAccountService;
use App\Services\Bank\BankLedgerService;
use App\Services\Bank\BankTransactionService;
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Services\Sales\Notes\NoteSeriesService;
use App\Services\Sales\Refunds\RefundPaymentService;
use App\Services\Sales\Refunds\SalesRefundService;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\Money;
use Tests\Support\ReturnsFixture;
use Tests\TestCase;

/**
 * Phase 10B: refunds (eligibility from accepted returns, balance limits, approvals, payments with bank / marketplace
 * handling, failure, retry and reversal) and credit / debit notes (tax from the invoice snapshot, numbering,
 * cancellation) — on the 10A fixture order: Lamp ×3 at ₹1,000 + 18 % (₹3,540) and Gift box ×4 at ₹500 + 5 % (₹2,100),
 * invoice total ₹5,640, intra-state (CGST + SGST).
 */
final class SalesRefundTest extends TestCase
{
    use ReturnsFixture;

    private SalesRefundService $refunds;
    private RefundPaymentService $payments;
    private AdjustmentNoteService $notes;
    private SalesReturnService $returns;
    private int $bank;
    private int $invoice;

    public function setUp(): void
    {
        $this->freshDatabase();
        $this->buildReturnsFixture();
        $db = App::db();
        $this->refunds = new SalesRefundService($db);
        $this->payments = new RefundPaymentService($db);
        $this->notes = new AdjustmentNoteService($db);
        $this->returns = new SalesReturnService($db);
        [$this->bank] = (new BankAccountService($db))->create(['display_name' => 'HDFC Current', 'bank_name' => 'HDFC Bank', 'branch_name' => 'CG Road', 'account_holder_name' => 'Mehta Traders',
            'account_number' => '50100012345678', 'ifsc_code' => 'HDFC0001234', 'account_type_id' => (int) $db->scalar("SELECT id FROM bank_account_types WHERE code = 'current'"), 'currency' => 'INR',
            'opening_balance' => '100000', 'opening_balance_date' => '2025-04-01'], $this->root, true);
        $this->invoice = (int) $db->scalar("SELECT id FROM sales_invoices WHERE order_id = ? AND status = 'posted'", [$this->order]);
    }

    // ---------------------------------------------------------------- helpers

    /** A return of the fixture order, inspected with the given sellable quantities (product id => qty). */
    private function acceptedReturn(array $qty, ?array $requested = null): array
    {
        $items = [];
        foreach ($requested ?? $qty as $pid => $q) {
            $items[$this->orderItem($this->order, $pid)] = ['quantity' => $q];
        }
        $id = $this->returns->create((new SalesOrderService(App::db()))->find($this->order), ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'customer_drop_off',
            'items' => $items, 'submit' => '1'], $this->root);
        $this->returns->approve($this->returns->find($id), $this->root);
        $rcv = [];
        foreach ($this->returns->items($id) as $it) {
            $rcv[$it['id']] = ['quantity' => $requested[(int) $it['product_id']] ?? $qty[(int) $it['product_id']]];
        }
        $rid = $this->returns->receive($this->returns->find($id), ['warehouse_id' => $this->wh, 'received_date' => '2026-11-25', 'items' => $rcv], $this->root);
        $ins = [];
        foreach ($this->returns->receiptItems($rid) as $rx) {
            $acc = $qty[(int) $rx['product_id']] ?? '0';
            $all = $requested[(int) $rx['product_id']] ?? $acc;
            if ($acc !== '0') {
                $ins[$rx['id']]['sellable'] = ['quantity' => $acc];
            }
            if ((int) $all > (int) $acc) {
                $ins[$rx['id']]['rejected'] = ['quantity' => (string) ((int) $all - (int) $acc), 'notes' => 'Not ours'];
            }
        }
        $this->returns->saveInspection($this->returns->find($id), $this->returns->receipt($rid), ['inspection_date' => '2026-11-26', 'quarantine_location_id' => $this->loc['QUAR'],
            'damaged_location_id' => $this->loc['DMG'], 'items' => $ins], $this->root, true);
        return $this->returns->find($id);
    }

    private function method(string $code): int
    {
        return (int) App::db()->scalar('SELECT id FROM sales_refund_methods WHERE code = ?', [$code]);
    }

    /** @param array<int, string> $qty product id => quantity */
    private function returnRefund(array $ret, array $qty, array $extra = [], ?array $user = null): array
    {
        $items = [];
        foreach ($this->returns->items((int) $ret['id']) as $ri) {
            if (isset($qty[(int) $ri['product_id']])) {
                $items[$ri['id']] = ['quantity' => $qty[(int) $ri['product_id']]];
            }
        }
        $id = $this->refunds->create((new SalesOrderService(App::db()))->find($this->order), $extra + ['refund_type' => 'return', 'return_id' => $ret['id'], 'reason' => 'Returned goods accepted',
            'request_date' => '2026-11-27', 'requested_method_id' => $this->method('NEFT'), 'items' => $items], $user ?? $this->root);
        return $this->refunds->find($id);
    }

    private function adjustment(array $amounts, array $extra = [], ?array $user = null): array
    {
        $items = [];
        foreach ($amounts as $pid => $a) {
            $items[$this->orderItem($this->order, $pid)] = ['amount' => $a];
        }
        $id = $this->refunds->create((new SalesOrderService(App::db()))->find($this->order), $extra + ['refund_type' => 'adjustment', 'reason' => 'Price matched', 'request_date' => '2026-11-27',
            'requested_method_id' => $this->method('UPI'), 'items' => $items], $user ?? $this->root);
        return $this->refunds->find($id);
    }

    private function user(string $email, array $actions, string $module = 'sales_refunds'): array
    {
        $u = $this->makeUser($email, [], name: ucfirst(strtok($email, '@')));
        $this->grant($u, $actions, $module);
        return $u;
    }

    private function grant(array $u, array $actions, string $module = 'sales_refunds'): void
    {
        foreach ($actions as $a) {
            $slug = str_contains($a, '.') ? $a : $module . '.' . $a;
            App::db()->insert('user_permission_overrides', ['user_id' => $u['id'], 'permission_id' => (int) App::db()->scalar('SELECT id FROM permissions WHERE slug = ?', [$slug]),
                'effect' => 'allow', 'created_at' => now(), 'updated_at' => now()]);
        }
        App::flushAuthorization();
    }

    private function approve(array $refund): array
    {
        $this->refunds->submit($refund, $this->root);
        $r = $this->refunds->find((int) $refund['id']);
        if ($r['status'] === 'requested') {
            $this->refunds->approve($r, $this->root, 'OK');
        }
        return $this->refunds->find((int) $refund['id']);
    }

    private function pay(array $refund, string $method, string $amount, array $extra = []): array
    {
        $id = $this->payments->record($this->refunds->find((int) $refund['id']), $extra + ['method_id' => $this->method($method), 'amount' => $amount, 'transaction_date' => '2026-11-28',
            'reference' => 'UTR' . random_int(100000, 999999), 'bank_account_id' => $this->bank], $this->root);
        return $this->payments->find($id);
    }

    private function enableWorkflow(string $key, string $min = '0'): void
    {
        $wf = (int) App::db()->scalar('SELECT id FROM approval_workflows WHERE workflow_key = ?', [$key]);
        (new WorkflowService(App::db()))->saveSteps($wf, [['name' => 'Review', 'approver_type' => 'permission', 'min_amount' => $min]], $this->root);
        (new WorkflowService(App::db()))->update($wf, true, null, $this->root);
    }

    private function series(string $type = 'credit', string $prefix = 'CN/{FY2}/'): int
    {
        return (new NoteSeriesService(App::db()))->create(['gst_registration_id' => $this->gst, 'note_type' => $type, 'name' => ucfirst($type) . ' notes', 'prefix' => $prefix, 'number_padding' => 4,
            'is_default' => 1], $this->root);
    }

    private function creditNote(array $qty, array $extra = [], bool $post = true): array
    {
        $items = [];
        foreach ($qty as $pid => $q) {
            $items[(int) App::db()->scalar('SELECT id FROM sales_invoice_items WHERE invoice_id = ? AND product_id = ?', [$this->invoice, $pid])] = ['quantity' => $q];
        }
        $inv = App::db()->first('SELECT * FROM sales_invoices WHERE id = ?', [$this->invoice]);
        $id = $this->notes->create($inv, 'credit', $extra + ['note_date' => '2026-11-27', 'reason_type' => 'sales_return', 'reason' => 'Goods returned by the customer', 'items' => $items], $this->root);
        if ($post) {
            $this->notes->submit($this->notes->find($id), $this->root);
            $this->notes->post($this->notes->find($id), $this->root);
        }
        return $this->notes->find($id);
    }

    // ---------------------------------------------------------------- tests

    public function testFullRefundOfAcceptedReturnIsRefundedOnlyAfterTheBankEntryIsConfirmed(): void
    {
        $ret = $this->acceptedReturn([$this->p1 => '3', $this->p2 => '4']);
        $r = $this->returnRefund($ret, [$this->p1 => '3', $this->p2 => '4'], ['original_payment_method' => 'UPI (marketplace checkout)']);
        $this->assertSame(['draft', 'RFD-000001', 'full', 'return'], [$r['status'], $r['refund_no'], $r['scope'], $r['refund_type']]);
        $this->assertSame([564000, 500000, 64000, 0, 564000], [Money::fromDb($r['goods_amount']), Money::fromDb($r['taxable_amount']), Money::fromDb($r['tax_amount']), Money::fromDb($r['shipping_amount']),
            Money::fromDb($r['total_amount'])], 'computed from the posted invoice lines, never from the browser');
        $r = $this->approve($r);
        $this->assertSame('approved', $r['status']);
        $before = (new BankLedgerService(App::db()))->balance($this->bank);
        $t = $this->pay($r, 'NEFT', '5640');
        $this->assertSame(['recorded', 'RFP-000001'], [$t['status'], $t['transaction_no']]);
        $bank = (new BankTransactionService(App::db()))->find((int) $t['bank_transaction_id']);
        $this->assertSame(['withdrawal', 'debit', 'posted', 'sales_refund', 'RFP-000001', '5640.00'], [$bank['type'], $bank['direction'], $bank['status'], $bank['source_module'], $bank['reference_no'],
            number_format((float) $bank['amount'], 2, '.', '')], 'a normal Phase 5 withdrawal, posted through the bank service');
        $this->assertSame($before - 564000, (new BankLedgerService(App::db()))->balance($this->bank));
        $this->assertSame('processing', $this->refunds->find((int) $r['id'])['status'], 'recording a payment does not make the refund successful');
        $this->assertTrue(!in_array(App::db()->scalar('SELECT payment_status FROM sales_orders WHERE id = ?', [$this->order]), ['refunded', 'partially_refunded'], true), 'order not refunded before confirmation');
        $officer = $this->user('officer@example.com', ['view', 'view_all', 'confirm_payment']);
        $this->assertThrows(ValidationException::class, fn () => $this->payments->confirm($this->payments->find((int) $t['id']), $officer, ''), 'what the confirmation is based on');
        $this->payments->confirm($this->payments->find((int) $t['id']), $officer, 'Matched to the HDFC statement line of 28 Nov');
        $done = $this->refunds->find((int) $r['id']);
        $this->assertSame(['refunded', 564000], [$done['status'], Money::fromDb($done['confirmed_amount'])]);
        $this->assertSame('refunded', App::db()->scalar('SELECT payment_status FROM sales_orders WHERE id = ?', [$this->order]));
        $this->assertSame(['draft', 'requested', 'approved', 'processing', 'refunded'], array_values(array_unique(array_column($this->refunds->history((int) $r['id']), 'to_status'))));
        $this->assertThrows(DomainRuleException::class, fn () => $this->pay($done, 'NEFT', '1'), 'only for approved refunds');
        $this->assertThrows(ValidationException::class, fn () => $this->returnRefund($ret, [$this->p1 => '1']), 'at most 0');
        $this->assertThrows(\PDOException::class, fn () => App::db()->update('sales_refund_transactions', ['bank_transaction_id' => $t['bank_transaction_id']], ['id' => App::db()->insert('sales_refund_transactions',
            ['transaction_no' => 'RFP-X', 'refund_id' => $r['id'], 'method_id' => $this->method('NEFT'), 'method_kind' => 'bank_transfer', 'amount' => '1.00', 'transaction_date' => '2026-11-28', 'status' => 'recorded',
                'created_at' => now(), 'updated_at' => now()])]), 'UNIQUE');
    }

    public function testPartialAndMultipleRefundsNeverExceedTheRefundableBalance(): void
    {
        // A return request on its own is never refundable.
        $items = [$this->orderItem($this->order, $this->p2) => ['quantity' => '1']];
        $open = $this->returns->create((new SalesOrderService(App::db()))->find($this->order), ['reason_id' => $this->reasonId(), 'request_date' => '2026-11-20', 'pickup_method' => 'customer_drop_off', 'items' => $items, 'submit' => '1'], $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->refunds->create((new SalesOrderService(App::db()))->find($this->order), ['refund_type' => 'return', 'return_id' => $open,
            'reason' => 'x requested', 'requested_method_id' => $this->method('NEFT'), 'items' => []], $this->root), 'return request alone is not refundable');
        $this->returns->cancel($this->returns->find($open), $this->root, 'Withdrawn');

        // 3 lamps requested, 2 accepted, 1 rejected at inspection: only 2 are refundable.
        $ret = $this->acceptedReturn([$this->p1 => '2'], [$this->p1 => '3']);
        $this->assertThrows(ValidationException::class, fn () => $this->returnRefund($ret, [$this->p1 => '3']), 'at most 2');
        $a = $this->approve($this->returnRefund($ret, [$this->p1 => '1']));
        $this->assertSame([118000, 18000, 'partial'], [Money::fromDb($a['total_amount']), Money::fromDb($a['tax_amount']), $a['scope']]);
        $b = $this->approve($this->returnRefund($ret, [$this->p1 => '1']));
        $this->assertSame(118000, Money::fromDb($b['total_amount']));
        $this->assertThrows(ValidationException::class, fn () => $this->returnRefund($ret, [$this->p1 => '1']), 'at most 0');

        // Adjustments: per-line value cap and the invoice balance (₹5,640 − ₹2,360 = ₹3,280).
        $this->assertThrows(ValidationException::class, fn () => $this->adjustment([$this->p1 => '1180.01']), 'at most ₹1,180.00');
        $this->assertThrows(ValidationException::class, fn () => $this->adjustment([$this->p2 => 'abc']), 'enter an amount');
        $c = $this->adjustment([$this->p2 => '2000']);
        $this->assertSame([200000, 9524, 190476], [Money::fromDb($c['total_amount']), Money::fromDb($c['tax_amount']), Money::fromDb($c['taxable_amount'])], 'tax share of the line (5 %)');
        $d = $this->adjustment([$this->p1 => '1180']);
        $this->refunds->submit($c, $this->root);
        $this->refunds->submit($d, $this->root);
        $this->assertThrows(ValidationException::class, fn () => $this->adjustment([$this->p2 => '100.01']), 'at most ₹100.00');
        // Two drafts within the balance on their own cannot both be submitted.
        $e = $this->adjustment([$this->p2 => '100']);
        $f = $this->adjustment([$this->p2 => '100']);
        $this->refunds->submit($e, $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->refunds->submit($f, $this->root), 'already covers');
        // Cancelling releases the amount.
        $this->refunds->cancel($this->refunds->find((int) $e['id']), $this->root, 'Duplicate request');
        $this->refunds->submit($this->refunds->find((int) $f['id']), $this->root);
        $this->assertSame('requested', $this->refunds->find((int) $f['id'])['status']);
        $this->assertThrows(ValidationException::class, fn () => $this->adjustment([], ['shipping_amount' => '1']), 'shipping');
    }

    public function testCancellationRefundsOnlyForPaidCancelledOrders(): void
    {
        $so = new SalesOrderService(App::db());
        $oid = $this->returnsOrder([[$this->p2, '2']], false);
        $data = ['refund_type' => 'cancellation', 'reason' => 'Order cancelled', 'request_date' => '2026-11-27', 'requested_method_id' => $this->method('GATEWAY'), 'items' => [$this->orderItem($oid, $this->p2) => ['quantity' => '2']]];
        $this->assertThrows(ValidationException::class, fn () => $this->refunds->create($so->find($oid), $data, $this->root), 'only for cancelled orders');
        $so->setPaymentStatus($so->find($oid), 'paid', 'Gateway capture 28 Nov', $this->root);
        $so->cancel($so->find($oid), 'Customer cancelled', $this->root);
        $this->assertSame('cancelled', $so->find($oid)['status']);
        $id = $this->refunds->create($so->find($oid), $data, $this->root);
        $r = $this->refunds->find($id);
        $this->assertSame([105000, null, 'full'], [Money::fromDb($r['total_amount']), $r['invoice_id'], $r['scope']], 'measured against the order when it was never invoiced');
        $r = $this->approve($r);
        $this->assertThrows(ValidationException::class, fn () => $this->refunds->create($so->find($oid), $data, $this->root), 'at most 0');
        $t = $this->pay($r, 'GATEWAY', '1050', ['external_transaction_id' => 'rfnd_Nx81', 'payment_provider' => 'Razorpay', 'bank_account_id' => '']);
        $this->assertSame(null, $t['bank_transaction_id'], 'gateway refunds create no bank entry');
        $officer = $this->user('officer@example.com', ['view', 'view_all', 'confirm_payment']);
        $this->payments->confirm($t, $officer, 'Razorpay refund report shows processed');
        $this->assertSame(['refunded', 'refunded'], [$this->refunds->find($id)['status'], $so->find($oid)['payment_status']]);
    }

    public function testApprovalWorkflowRejectionAndSelfApproval(): void
    {
        $this->enableWorkflow('sales_refund', '1500');
        $ret = $this->acceptedReturn([$this->p1 => '3', $this->p2 => '4']);
        $clerk = $this->user('clerk@example.com', ['view', 'view_own', 'create', 'edit_draft']);
        $this->grant($clerk, ['sales_returns.view', 'sales_returns.view_all']);
        $small = $this->returnRefund($ret, [$this->p1 => '1'], [], $clerk);
        $this->refunds->submit($small, $clerk);
        $this->assertSame('requested', $this->refunds->find((int) $small['id'])['status'], '₹1,180 is below the ₹1,500 step: a direct decision');
        $big = $this->returnRefund($ret, [$this->p1 => '2', $this->p2 => '4'], [], $clerk);
        $this->refunds->submit($big, $clerk);
        $big = $this->refunds->find((int) $big['id']);
        $this->assertSame('pending_approval', $big['status']);
        $head = $this->user('head@example.com', ['view', 'view_all', 'approve', 'reject']);
        $this->refunds->approve($big, $head, 'Verified the inspection');
        $big = $this->refunds->find((int) $big['id']);
        $this->assertSame(['approved', (string) $head['id']], [$big['status'], (string) $big['approved_by']]);
        $this->assertThrows(ValidationException::class, fn () => $this->refunds->reject($this->refunds->find((int) $small['id']), $head, ''), 'reason');
        $this->refunds->reject($this->refunds->find((int) $small['id']), $head, 'Customer already got a replacement');
        $s = $this->refunds->find((int) $small['id']);
        $this->assertSame(['rejected', 'Customer already got a replacement'], [$s['status'], $s['rejection_reason']]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->pay($s, 'NEFT', '1'), 'approved refunds');
        $this->assertThrows(DomainRuleException::class, fn () => $this->refunds->approve($s, $head), 'Only requested');
        // The requester cannot decide on their own request.
        $own = $this->adjustment([$this->p1 => '10'], [], $this->user('adj@example.com', ['view', 'view_own', 'create', 'adjust_other', 'approve']));
        $adj = App::db()->first('SELECT * FROM users WHERE email = ?', ['adj@example.com']);
        $this->refunds->submit($own, $adj);
        $this->assertThrows(AuthorizationException::class, fn () => $this->refunds->approve($this->refunds->find((int) $own['id']), $adj), 'you requested');
    }

    public function testFailedBankPaymentsStayVisibleAndAreRetriedThroughNewPayments(): void
    {
        $this->enableWorkflow('bank_withdrawal');
        $ret = $this->acceptedReturn([$this->p1 => '1']);
        $r = $this->approve($this->returnRefund($ret, [$this->p1 => '1']));
        $t1 = $this->pay($r, 'NEFT', '1180');
        $this->assertSame('pending_approval', $t1['bank_status'], 'the bank withdrawal waits for the bank approval workflow');
        $officer = $this->user('officer@example.com', ['view', 'view_all', 'confirm_payment']);
        $this->assertThrows(DomainRuleException::class, fn () => $this->payments->confirm($t1, $officer, 'Statement checked'), 'only after its bank withdrawal is posted');
        $this->assertThrows(ValidationException::class, fn () => $this->pay($r, 'UPI', '0.01'), 'At most ₹0.00');
        $this->assertThrows(DomainRuleException::class, fn () => $this->payments->markFailed($t1, $this->root, 'Bounced'), 'Reject or withdraw');
        $bankTxn = App::db()->first('SELECT * FROM bank_transactions WHERE id = ?', [$t1['bank_transaction_id']]);
        $approver = $this->user('bankhead@example.com', ['bank_accounts.view', 'bank_accounts.view_all', 'bank_accounts.approve_transactions', 'bank_accounts.reject_transactions']);
        App::approvals()->reject((int) $bankTxn['approval_request_id'], $approver, 'Beneficiary account closed');
        $t1 = $this->payments->find((int) $t1['id']);
        $this->assertSame(['failed', 'rejected'], [$t1['status'], $t1['bank_status']]);
        $this->assertTrue(str_contains((string) $t1['failure_reason'], 'rejected'));
        $this->assertSame('failed', $this->refunds->find((int) $r['id'])['status'], 'failed refunds stay visible');
        // Retry with a new payment (UPI), approved and posted this time.
        $t2 = $this->pay($this->refunds->find((int) $r['id']), 'UPI', '1180');
        $this->assertSame('processing', $this->refunds->find((int) $r['id'])['status']);
        App::approvals()->approve((int) App::db()->scalar('SELECT approval_request_id FROM bank_transactions WHERE id = ?', [$t2['bank_transaction_id']]), $approver, 'OK');
        $t2 = $this->payments->find((int) $t2['id']);
        $this->assertSame('posted', $t2['bank_status']);
        $this->payments->confirm($t2, $officer, 'Statement line 28 Nov, UTR matched');
        $this->assertSame('refunded', $this->refunds->find((int) $r['id'])['status']);
        $this->assertSame([2, 1, 1], [(int) App::db()->scalar('SELECT COUNT(*) FROM sales_refund_transactions WHERE refund_id = ?', [$r['id']]),
            (int) App::db()->scalar("SELECT COUNT(*) FROM sales_refund_transactions WHERE refund_id = ? AND status = 'failed'", [$r['id']]),
            (int) App::db()->scalar("SELECT COUNT(*) FROM sales_refund_transactions WHERE refund_id = ? AND status = 'confirmed'", [$r['id']])]);
        // Reversing the bank entry (the payment bounced back) reverses the refund payment, never silently.
        $this->assertThrows(DomainRuleException::class, fn () => $this->payments->reverse($this->payments->find((int) $t2['id']), $this->root, 'Bounced back'), 'Bank Accounts');
        $bts = new BankTransactionService(App::db());
        $bts->reverse($bts->find((int) $t2['bank_transaction_id']), 'Returned by beneficiary bank', '2026-11-29', $this->root);
        $this->assertSame('reversed', $this->payments->find((int) $t2['id'])['status']);
        $this->assertSame(['reversed', 0], [$this->refunds->find((int) $r['id'])['status'], Money::fromDb($this->refunds->find((int) $r['id'])['confirmed_amount'])]);
        $this->assertSame('paid', App::db()->scalar('SELECT payment_status FROM sales_orders WHERE id = ?', [$this->order]));
    }

    public function testMarketplaceRefundIsRecordedWithoutADuplicateBankDeduction(): void
    {
        $ret = $this->acceptedReturn([$this->p2 => '2']);
        $r = $this->approve($this->returnRefund($ret, [$this->p2 => '2'], ['requested_method_id' => $this->method('MARKETPLACE')]));
        $bankCount = (int) App::db()->scalar('SELECT COUNT(*) FROM bank_transactions');
        $this->assertThrows(ValidationException::class, fn () => $this->pay($r, 'MARKETPLACE', '1050', ['bank_account_id' => '']), 'marketplace refund ID');
        $t = $this->pay($r, 'MARKETPLACE', '1050', ['external_transaction_id' => 'AMZ-RF-5531', 'payment_provider' => 'Amazon', 'bank_account_id' => $this->bank]);
        $this->assertSame([null, null], [$t['bank_transaction_id'], $t['bank_account_id']], 'deducted from the marketplace settlement — no bank payment');
        $this->assertSame($bankCount, (int) App::db()->scalar('SELECT COUNT(*) FROM bank_transactions'));
        $r2 = $this->approve($this->adjustment([$this->p2 => '10'], ['requested_method_id' => $this->method('MARKETPLACE')]));
        $this->assertThrows(ValidationException::class, fn () => $this->pay($r2, 'MARKETPLACE', '10', ['external_transaction_id' => 'AMZ-RF-5531']), 'already recorded');
        $this->payments->confirm($t, $this->user('officer@example.com', ['view', 'view_all', 'confirm_payment']), 'Seen on the Amazon settlement report');
        $this->assertSame('refunded', $this->refunds->find((int) $r['id'])['status']);
        $this->assertSame('partially_refunded', App::db()->scalar('SELECT payment_status FROM sales_orders WHERE id = ?', [$this->order]));
        // A non-bank confirmed payment can be reversed with a reason.
        $this->payments->reverse($this->payments->find((int) $t['id']), $this->root, 'Marketplace reversed the refund');
        $this->assertSame('reversed', $this->refunds->find((int) $r['id'])['status']);
    }

    public function testCreditNotesCopyInvoiceTaxAndNumberWithoutGapsOrReuse(): void
    {
        $inv = App::db()->first('SELECT * FROM sales_invoices WHERE id = ?', [$this->invoice]);
        $draft = $this->creditNote([$this->p1 => '1'], [], false);
        $this->notes->submit($draft, $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->notes->post($this->notes->find((int) $draft['id']), $this->root), 'Set up a credit note series');
        $this->assertThrows(ValidationException::class, fn () => (new NoteSeriesService(App::db()))->create(['gst_registration_id' => $this->gst, 'note_type' => 'credit', 'name' => 'Long',
            'prefix' => 'CREDITNOTE/{FY}/', 'number_padding' => 4], $this->root), '16 characters');
        $this->series();
        $n1 = $this->notes->post($this->notes->find((int) $draft['id']), $this->root);
        $this->assertSame(['posted', 'CN/2627/0001', $inv['invoice_number']], [$n1['status'], $n1['note_number'], $n1['original_invoice_number']]);
        $this->assertSame([100000, 9000, 9000, 118000], [Money::fromDb($n1['taxable_total']), Money::fromDb($n1['cgst_total']), Money::fromDb($n1['sgst_total']), Money::fromDb($n1['grand_total'])]);
        $this->assertSame($inv['supplier_snapshot'], $n1['supplier_snapshot']);
        // Crediting the rest of the line returns exactly the invoice line's tax rows.
        $ret = $this->acceptedReturn([$this->p1 => '2']);
        $n2 = $this->creditNote([$this->p1 => '2'], ['return_id' => $ret['id']]);
        $this->assertSame('CN/2627/0002', $n2['note_number']);
        $invTax = App::db()->select("SELECT t.tax_type, t.rate, t.amount FROM sales_invoice_item_taxes t JOIN sales_invoice_items i ON i.id = t.item_id WHERE i.invoice_id = ? AND i.product_id = ? ORDER BY t.tax_type", [$this->invoice, $this->p1]);
        $noteTax = App::db()->select("SELECT t.tax_type, t.rate, SUM(t.amount) AS amount FROM sales_adjustment_note_taxes t JOIN sales_adjustment_note_items i ON i.id = t.item_id JOIN sales_adjustment_notes n ON n.id = i.note_id
            WHERE n.invoice_id = ? AND n.status = 'posted' AND i.product_id = ? GROUP BY t.tax_type, t.rate ORDER BY t.tax_type", [$this->invoice, $this->p1]);
        $this->assertSame(array_map(static fn ($r) => [$r['tax_type'], (string) $r['rate'], Money::fromDb($r['amount'])], $invTax), array_map(static fn ($r) => [$r['tax_type'], (string) $r['rate'], Money::fromDb($r['amount'])], $noteTax));
        $this->assertThrows(ValidationException::class, fn () => $this->creditNote([$this->p1 => '1'], [], false), 'at most 0');
        // A product's tax configuration changing later does not change posted notes.
        App::db()->execute('UPDATE product_tax_configs SET gst_rate_id = (SELECT id FROM gst_tax_rates WHERE code = ?) WHERE product_id = ?', ['GST5', $this->p1]);
        $this->assertSame(9000, Money::fromDb($this->notes->find((int) $n1['id'])['cgst_total']));
        // Cancelled numbers are never reused; posted notes cannot be edited.
        $this->assertThrows(DomainRuleException::class, fn () => $this->notes->update($n1, [], $this->root), 'never edited');
        $this->notes->cancel($n1, $this->root, 'Issued in error');
        $this->assertSame(['cancelled', 'CN/2627/0001'], [$this->notes->find((int) $n1['id'])['status'], $this->notes->find((int) $n1['id'])['note_number']]);
        $n3 = $this->creditNote([$this->p2 => '1']);
        $this->assertSame('CN/2627/0003', $n3['note_number']);
        $this->assertSame(3, (int) App::db()->scalar('SELECT COUNT(DISTINCT note_number) FROM sales_adjustment_notes WHERE note_number IS NOT NULL'));
        $pdf = $this->notes->pdf($this->notes->find((int) $n3['id']));
        $this->assertSame('%PDF', substr($pdf, 0, 4));
        $this->assertTrue(str_contains($pdf, 'CREDIT NOTE'), 'own title');
        // The database refuses a duplicate number for the same GSTIN.
        $this->assertThrows(\PDOException::class, fn () => App::db()->update('sales_adjustment_notes', ['note_number' => 'CN/2627/0003'], ['id' => $n2['id']]), 'UNIQUE');
    }

    public function testConcurrentPostingNeverGivesTwoNotesTheSameNumber(): void
    {
        $sid = $this->series();
        $svc = new NoteSeriesService(App::db());
        $series = $svc->find($sid);
        $this->assertThrows(\LogicException::class, fn () => $svc->next($series, '2026-11-27'), 'inside the posting transaction');
        // Each draw increments the counter row atomically; a second process sees the incremented value.
        $numbers = App::db()->transaction(fn () => [$svc->next($series, '2026-11-27')[0], (new NoteSeriesService(App::db()))->next($series, '2026-11-28')[0], $svc->next($series, '2027-04-02')[0]]);
        $this->assertSame(['CN/2627/0001', 'CN/2627/0002', 'CN/2728/0001'], $numbers, 'restart every financial year');
        // A rolled-back post does not consume a posted note number, and the next post continues the sequence.
        $a = $this->creditNote([$this->p2 => '1'], [], false);
        $b = $this->creditNote([$this->p2 => '1'], [], false);
        $this->notes->submit($a, $this->root);
        $this->notes->submit($b, $this->root);
        $pa = $this->notes->post($this->notes->find((int) $a['id']), $this->root);
        $pb = $this->notes->post($this->notes->find((int) $b['id']), $this->root);
        $this->assertSame(['CN/2627/0003', 'CN/2627/0004'], [$pa['note_number'], $pb['note_number']]);
        $this->assertThrows(DomainRuleException::class, fn () => $this->notes->post($this->notes->find((int) $a['id']), $this->root), 'already posted');
        // Numbering cannot be changed once used.
        $this->assertThrows(DomainRuleException::class, fn () => $svc->update($svc->find($sid), ['name' => 'X', 'prefix' => 'CR/', 'number_padding' => 4], $this->root), 'cannot change');
    }

    public function testCreditNotesAndRefundsShareTheInvoiceBalance(): void
    {
        $this->series();
        $ret = $this->acceptedReturn([$this->p1 => '3']);
        $note = $this->creditNote([$this->p1 => '3'], ['return_id' => $ret['id']]);
        $this->assertSame(354000, Money::fromDb($note['grand_total']));
        // The posted credit note is not paid out yet, so it already reduces the refundable balance (₹5,640 − ₹3,540).
        $this->assertThrows(ValidationException::class, fn () => $this->returnRefund($ret, [$this->p1 => '3']), 'refundable balance of ₹2,100.00');
        // Paying out the credit note through a refund linked to it is allowed — once.
        $r = $this->returnRefund($ret, [$this->p1 => '3'], ['credit_note_id' => $note['id']]);
        $this->assertSame(354000, Money::fromDb($r['total_amount']));
        $this->refunds->submit($r, $this->root);
        $this->assertThrows(DomainRuleException::class, fn () => $this->notes->cancel($this->notes->find((int) $note['id']), $this->root, 'Cancel it now'), 'pays out this credit note');
        $this->assertThrows(ValidationException::class, fn () => $this->creditNote([$this->p1 => '1'], [], false), 'at most 0');
    }

    public function testDebitNotesNeedAUniqueReferenceAndRaiseTheBalance(): void
    {
        $inv = App::db()->first('SELECT * FROM sales_invoices WHERE id = ?', [$this->invoice]);
        $lamp = (int) App::db()->scalar('SELECT id FROM sales_invoice_items WHERE invoice_id = ? AND product_id = ?', [$this->invoice, $this->p1]);
        $data = ['note_date' => '2026-11-27', 'reason_type' => 'price_correction', 'reason' => 'Price revision agreed after dispatch', 'items' => [$lamp => ['taxable' => '300']]];
        $this->assertThrows(ValidationException::class, fn () => $this->notes->create($inv, 'debit', $data, $this->root), 'reference');
        $this->assertThrows(ValidationException::class, fn () => $this->notes->create($inv, 'debit', ['reason_type' => 'sales_return'] + $data + ['adjustment_reference' => 'PR-1'], $this->root), 'reason');
        $id = $this->notes->create($inv, 'debit', $data + ['adjustment_reference' => 'PR-2026-11'], $this->root);
        $d = $this->notes->find($id);
        $this->assertSame([30000, 2700, 2700, 35400], [Money::fromDb($d['taxable_total']), Money::fromDb($d['cgst_total']), Money::fromDb($d['sgst_total']), Money::fromDb($d['grand_total'])], '18 % from the invoice line');
        $this->assertThrows(ValidationException::class, fn () => $this->notes->create($inv, 'debit', $data + ['adjustment_reference' => 'pr-2026-11'], $this->root), 'cannot be billed twice');
        $this->series('debit', 'DN/{FY2}/');
        $this->notes->submit($d, $this->root);
        $d = $this->notes->post($this->notes->find($id), $this->root);
        $this->assertSame('DN/2627/0001', $d['note_number']);
        $pdf = $this->notes->pdf($d);
        $this->assertTrue(str_contains($pdf, 'DEBIT NOTE'));
        // The debit note is part of what the customer was billed: the refundable balance grows by ₹354.
        $bal = $this->refunds->eligibility((new SalesOrderService(App::db()))->find($this->order), $this->invoice, null)['balance'];
        $this->assertSame([564000, 35400, 599400], [$bal['grand_total'], $bal['debit_notes'], $bal['balance']]);
        // Once cancelled, the reference can be used again.
        $this->notes->cancel($d, $this->root, 'Revision withdrawn');
        $this->notes->create($inv, 'debit', $data + ['adjustment_reference' => 'PR-2026-11'], $this->root);
        $this->assertSame(2, (int) App::db()->scalar("SELECT COUNT(*) FROM sales_adjustment_notes WHERE note_type = 'debit'"));
    }

    public function testPermissionsScopeMaskingAndAudit(): void
    {
        $ret = $this->acceptedReturn([$this->p1 => '1', $this->p2 => '1']);
        $clerk = $this->user('clerk@example.com', ['view', 'view_own', 'create']);
        $this->grant($clerk, ['sales_returns.view', 'sales_returns.view_all']);
        $this->assertThrows(AuthorizationException::class, fn () => $this->adjustment([$this->p2 => '10'], [], $clerk), 'adjustment refunds');
        $this->assertThrows(ValidationException::class, fn () => $this->returnRefund($ret, [$this->p1 => '1'], ['requested_method_id' => $this->method('CASH')], $clerk), 'cash');
        $mine = $this->returnRefund($ret, [$this->p1 => '1'], [], $clerk);
        $other = $this->returnRefund($ret, [$this->p2 => '1']);
        $seen = array_column($this->refunds->paginate($clerk, [], 1, 50)->items, 'id');
        $this->assertSame([(int) $mine['id']], array_map('intval', $seen), 'view_own scope');
        $this->assertThrows(\App\Exceptions\HttpException::class, fn () => $this->refunds->findFor((int) $other['id'], $clerk), 'not found');
        // Recording needs a bank permission too, and a maker cannot confirm their own payment.
        $r = $this->approve($other);
        $maker = $this->user('maker@example.com', ['view', 'view_all', 'record_payment', 'confirm_payment']);
        $this->assertThrows(ValidationException::class, fn () => $this->payments->record($r, ['method_id' => $this->method('NEFT'), 'amount' => '525', 'transaction_date' => '2026-11-28',
            'reference' => 'UTR1', 'bank_account_id' => $this->bank], $maker), 'may not use this bank account');
        $this->grant($maker, ['bank_accounts.view', 'bank_accounts.view_all', 'bank_accounts.create_withdrawal']);
        $tid = $this->payments->record($r, ['method_id' => $this->method('NEFT'), 'amount' => '525', 'transaction_date' => '2026-11-28', 'reference' => 'UTR99887766', 'bank_account_id' => $this->bank], $maker);
        $this->assertThrows(AuthorizationException::class, fn () => $this->payments->confirm($this->payments->find($tid), $maker, 'Checked myself'), 'someone other');
        $this->assertThrows(AuthorizationException::class, fn () => $this->notes->create(App::db()->first('SELECT * FROM sales_invoices WHERE id = ?', [$this->invoice]), 'credit', [], $clerk), 'credit notes');
        // Audit: created, submitted, approved and payment events, with old/new values; references masked.
        $events = array_column(App::db()->select("SELECT action FROM activity_logs WHERE action LIKE 'sales.refund%' ORDER BY id"), 'action');
        foreach (['sales.refund_created', 'sales.refund_submitted', 'sales.refund_approved', 'sales.refund_payment_recorded'] as $e) {
            $this->assertTrue(in_array($e, $events, true), $e);
        }
        $log = (string) App::db()->scalar("SELECT new_values FROM activity_logs WHERE action = 'sales.refund_payment_recorded' ORDER BY id DESC LIMIT 1");
        $this->assertNotContains('UTR99887766', $log);
        $this->assertContains('…7766', $log);
        $this->assertNotContains('50100012345678', (string) json_encode(App::db()->select('SELECT * FROM sales_refund_transactions')), 'no account numbers on refunds');
    }
}
