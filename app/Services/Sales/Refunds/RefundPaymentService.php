<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Bank\BankTransactionService;
use App\Support\BusinessDate;
use App\Support\Money;

/**
 * Phase 10B — refund payments (execution).
 *
 * A payment is first RECORDED (what was sent, how, with which reference); it becomes CONFIRMED only when a user with
 * sales_refunds.confirm_payment — other than the one who recorded it — verifies it, and for money paid from a bank
 * account only after its Phase 5 bank withdrawal is POSTED. Nothing is marked refunded because a button was clicked.
 *
 *  - Bank transfer / UPI (bank-paid methods): a bank withdrawal is created through BankTransactionService (source
 *    "sales_refund", one per payment — unique link), so it goes through the bank approval workflow, the balance
 *    check and the ledger lock; bank balances are never written directly. If the bank entry is rejected or
 *    cancelled the payment becomes FAILED; if a posted entry is reversed in the bank module the payment is REVERSED.
 *  - Payment gateway / marketplace-managed: no bank entry is ever created (the gateway or the marketplace pays the
 *    customer and deducts it from its payout / settlement); the external refund id is required and unique per
 *    method, so the same marketplace refund cannot be recorded twice. No gateway API is called in this phase.
 *  - Cash needs sales_refunds.refund_cash.
 * Failed payments stay visible; the refund is retried by recording a new payment. No card data, banking passwords,
 * PINs or OTPs are asked for or stored.
 */
final class RefundPaymentService
{
    public const STATUSES = ['recorded' => 'Recorded — awaiting confirmation', 'confirmed' => 'Confirmed', 'failed' => 'Failed', 'reversed' => 'Reversed'];
    public const BANK_KINDS = ['bank_transfer', 'upi'];
    public const EXTERNAL_KINDS = ['payment_gateway', 'marketplace'];
    private static bool $listening = false;

    public function __construct(private readonly Database $db)
    {
    }

    /** React to the bank entries this module created (posted / rejected / cancelled / reversed). */
    public static function registerBankListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        BankTransactionService::onSourceEvent('sales_refund', static function (array $bankTxn, string $event): void {
            (new self(App::db()))->onBankEvent($bankTxn, $event);
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first('SELECT t.*, m.name AS method_name, ba.display_name AS bank_account_name, ba.account_number_last4, bt.transaction_no AS bank_transaction_no,
            bt.status AS bank_status, bt.posting_error AS bank_posting_error, u.name AS created_by_name, cu.name AS confirmed_by_name, r.refund_no
            FROM sales_refund_transactions t JOIN sales_refund_methods m ON m.id = t.method_id JOIN sales_refunds r ON r.id = t.refund_id LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id
            LEFT JOIN bank_transactions bt ON bt.id = t.bank_transaction_id LEFT JOIN users u ON u.id = t.created_by LEFT JOIN users cu ON cu.id = t.confirmed_by WHERE t.id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function forRefund(int $refundId): array
    {
        return $this->db->select('SELECT t.*, m.name AS method_name, ba.display_name AS bank_account_name, ba.account_number_last4, bt.transaction_no AS bank_transaction_no,
            bt.status AS bank_status, bt.posting_error AS bank_posting_error, u.name AS created_by_name, cu.name AS confirmed_by_name,
            (SELECT status FROM bank_reconciliation_matches WHERE bank_transaction_id = t.bank_transaction_id ORDER BY id DESC LIMIT 1) AS reconciliation_status
            FROM sales_refund_transactions t JOIN sales_refund_methods m ON m.id = t.method_id LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id
            LEFT JOIN bank_transactions bt ON bt.id = t.bank_transaction_id LEFT JOIN users u ON u.id = t.created_by LEFT JOIN users cu ON cu.id = t.confirmed_by
            WHERE t.refund_id = ? ORDER BY t.id', [$refundId]);
    }

    /** Amount that can still be paid: total − confirmed − recorded (awaiting confirmation). @param array<string, mixed> $refund */
    public function payable(array $refund): int
    {
        $taken = Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(amount), 0) FROM sales_refund_transactions WHERE refund_id = ? AND status IN ('recorded', 'confirmed')", [$refund['id']]));
        return max(0, Money::fromDb($refund['total_amount']) - $taken);
    }

    /**
     * Record a payment. $data: method_id, amount, transaction_date, reference, gateway_reference, external_transaction_id,
     * payment_provider, bank_account_id, duplicate_ok.
     * @param array<string, mixed> $refund @param array<string, mixed> $data @param array<string, mixed> $actor
     */
    public function record(array $refund, array $data, array $actor): int
    {
        if (!in_array($refund['status'], SalesRefundService::PAYABLE, true)) {
            throw new DomainRuleException('Payments can be recorded only for approved refunds (this one is ' . strtolower(SalesRefundService::STATUSES[$refund['status']] ?? $refund['status']) . ').');
        }
        $method = $this->db->first("SELECT * FROM sales_refund_methods WHERE id = ? AND status = 'active'", [(int) ($data['method_id'] ?? 0)]);
        if ($method === null) {
            throw ValidationException::withMessage('method_id', 'Choose how the refund was paid.');
        }
        if ($method['kind'] === 'original') {
            throw ValidationException::withMessage('method_id', '"Original payment method" is a request; record the channel the money actually went through (bank transfer, UPI, gateway or marketplace).');
        }
        if ($method['kind'] === 'cash' && !App::gate()->allows($actor, SalesRefundService::MODULE . '.refund_cash')) {
            throw new AuthorizationException(SalesRefundService::MODULE . '.refund_cash', 'You may not record cash refunds.');
        }
        $errors = [];
        $amount = 0;
        try {
            $amount = Money::parse(str_replace(',', '', trim((string) ($data['amount'] ?? ''))));
        } catch (\InvalidArgumentException) {
            $errors['amount'] = ['Enter the amount refunded.'];
        }
        if ($amount <= 0 && !isset($errors['amount'])) {
            $errors['amount'] = ['The amount must be greater than zero.'];
        }
        $date = (string) ($data['transaction_date'] ?? '');
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today() || $date < $refund['request_date']) {
            $errors['transaction_date'] = ['Enter the payment date (not before the request date and not in the future).'];
        }
        $str = static fn (string $k, int $max): ?string => ($v = trim((string) ($data[$k] ?? ''))) !== '' ? mb_substr($v, 0, $max) : null;
        $reference = $str('reference', 100);
        $external = $str('external_transaction_id', 100);
        $bankAccount = null;
        if (in_array($method['kind'], self::BANK_KINDS, true) || (int) $method['needs_bank_account'] === 1) {
            $bankAccount = $this->db->first("SELECT * FROM bank_accounts WHERE id = ? AND status = 'active' AND is_archived = 0", [(int) ($data['bank_account_id'] ?? 0)]);
            if ($bankAccount === null) {
                $errors['bank_account_id'] = ['Choose the active bank account the refund was paid from.'];
            } elseif (!App::dataAccess()->canAccess($actor, 'bank_accounts', (int) $bankAccount['id'])) {
                $errors['bank_account_id'] = ['You may not use this bank account.'];
            }
        }
        if (in_array($method['kind'], self::EXTERNAL_KINDS, true) && $external === null) {
            $errors['external_transaction_id'] = [$method['kind'] === 'marketplace' ? 'Enter the marketplace refund ID (it proves the marketplace refunded the customer).' : 'Enter the gateway refund ID.'];
        }
        if ((int) $method['requires_reference'] === 1 && $reference === null && $external === null) {
            $errors['reference'] = ['Enter the transaction reference (UTR / RRN / ARN).'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($external !== null && $this->db->scalar('SELECT 1 FROM sales_refund_transactions WHERE method_id = ? AND external_transaction_id = ?', [$method['id'], $external])) {
            throw ValidationException::withMessage('external_transaction_id', 'This refund ID is already recorded — the same refund cannot be recorded twice.');
        }
        $id = $this->db->transaction(function (Database $db) use ($refund, $method, $amount, $date, $data, $str, $reference, $external, $bankAccount, $actor): int {
            (new SalesRefundService($db))->lockOrder((int) $refund['order_id']);
            $fresh = (new SalesRefundService($db))->find((int) $refund['id']);
            if (!in_array($fresh['status'], SalesRefundService::PAYABLE, true)) {
                throw new DomainRuleException('This refund was changed by someone else. Please refresh.');
            }
            $left = $this->payable($fresh);
            if ($amount > $left) {
                throw ValidationException::withMessage('amount', 'At most ' . Money::format($left) . ' can still be paid on this refund (total ' . Money::format(Money::fromDb($fresh['total_amount']))
                    . ', less payments already confirmed or awaiting confirmation).');
            }
            $no = $this->nextNumber();
            $id = $db->insert('sales_refund_transactions', ['transaction_no' => $no, 'refund_id' => (int) $refund['id'], 'method_id' => (int) $method['id'], 'method_kind' => $method['kind'],
                'amount' => Money::toDb($amount), 'transaction_date' => $date, 'payment_provider' => $str('payment_provider', 100), 'reference' => $reference,
                'gateway_reference' => $str('gateway_reference', 100), 'external_transaction_id' => $external, 'bank_account_id' => $bankAccount !== null ? (int) $bankAccount['id'] : null,
                'status' => 'recorded', 'created_by' => (int) $actor['id'], 'updated_by' => (int) $actor['id'], 'created_at' => now(), 'updated_at' => now()]);
            if ($bankAccount !== null) {
                // The bank side is a normal Phase 5 withdrawal: approval workflow, balance check, ledger lock, duplicate check.
                $customer = $fresh['customer_name'] !== null ? mb_substr((string) $fresh['customer_name'], 0, 200) : null;
                $bank = (new BankTransactionService($db))->create(['type' => 'withdrawal', 'bank_account_id' => (int) $bankAccount['id'], 'transaction_date' => $date, 'amount' => Money::toDb($amount),
                    'reference_no' => $no, 'utr_cheque_no' => $reference !== null ? mb_substr($reference, 0, 60) : null, 'counterparty_name' => $customer,
                    'description' => "Customer refund {$fresh['refund_no']} ({$no}) for order {$fresh['order_number']}", 'gst_registration_id' => $fresh['gst_registration_id'],
                    'source_module' => 'sales_refund', 'duplicate_ok' => !empty($data['duplicate_ok'])], $actor, false);
                $db->update('sales_refund_transactions', ['bank_transaction_id' => (int) $bank['id']], ['id' => $id]);
                return $id;
            }
            return $id;
        });
        $txn = $this->find($id);
        // Submit the bank entry after the refund payment exists, so the bank listener can find it if it posts at once.
        if ($txn['bank_transaction_id'] !== null) {
            $bts = new BankTransactionService($this->db);
            try {
                $bts->submit($bts->find((int) $txn['bank_transaction_id']), $actor);
            } catch (\Throwable $e) {
                $this->note((int) $refund['id'], "Bank entry {$txn['bank_transaction_no']} was created as a draft but could not be submitted: " . $e->getMessage(), $actor);
            }
        }
        (new SalesRefundService($this->db))->syncPaymentStatus((int) $refund['id'], $actor, "Payment {$txn['transaction_no']} recorded (" . Money::format($amount) . ' via ' . $method['name'] . ')');
        App::activity()->log('sales.refund_payment_recorded', "Recorded refund payment {$txn['transaction_no']} of " . Money::format($amount) . " on {$refund['refund_no']} via {$method['name']}"
            . ($txn['bank_transaction_no'] ? " (bank entry {$txn['bank_transaction_no']})" : ''), SalesRefundService::SUBJECT, (int) $refund['id'], module: SalesRefundService::MODULE,
            newValues: self::auditView($this->find($id)), userId: (int) $actor['id']);
        return $id;
    }

    /**
     * Confirm (verify) a recorded payment. For bank-paid refunds the bank withdrawal must be posted.
     * @param array<string, mixed> $txn @param array<string, mixed> $actor
     */
    public function confirm(array $txn, array $actor, string $note): void
    {
        if ($txn['status'] !== 'recorded') {
            throw new DomainRuleException('Only recorded payments can be confirmed (this one is ' . $txn['status'] . ').');
        }
        if ((int) $txn['created_by'] === (int) $actor['id'] && !App::gate()->isSuperAdmin($actor)) {
            throw new AuthorizationException(SalesRefundService::MODULE . '.confirm_payment', 'A payment must be confirmed by someone other than the person who recorded it.');
        }
        $note = trim($note);
        if (mb_strlen($note) < 5) {
            throw ValidationException::withMessage('confirmation_note', 'Note what the confirmation is based on (bank statement line, gateway report, marketplace settlement…).');
        }
        if ($txn['bank_transaction_id'] !== null && $txn['bank_status'] !== 'posted') {
            throw new DomainRuleException("The bank entry {$txn['bank_transaction_no']} is " . str_replace('_', ' ', (string) $txn['bank_status'])
                . '. A bank-paid refund is confirmed only after its bank withdrawal is posted' . ($txn['bank_posting_error'] ? ' (posting error: ' . $txn['bank_posting_error'] . ')' : '') . '.');
        }
        $this->db->transaction(function () use ($txn, $actor, $note): void {
            $n = $this->db->execute("UPDATE sales_refund_transactions SET status = 'confirmed', confirmed_by = ?, confirmed_at = ?, confirmation_note = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = 'recorded'",
                [$actor['id'], now(), mb_substr($note, 0, 500), $actor['id'], now(), $txn['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This payment was changed by someone else. Please refresh.');
            }
            (new SalesRefundService($this->db))->syncPaymentStatus((int) $txn['refund_id'], $actor, "Payment {$txn['transaction_no']} confirmed: {$note}");
        });
        App::activity()->log('sales.refund_payment_confirmed', "Confirmed refund payment {$txn['transaction_no']} (" . Money::format(Money::fromDb($txn['amount'])) . ')', SalesRefundService::SUBJECT,
            (int) $txn['refund_id'], module: SalesRefundService::MODULE, oldValues: ['status' => 'recorded'], newValues: ['status' => 'confirmed', 'note' => $note], userId: (int) $actor['id']);
    }

    /**
     * Mark a recorded payment as failed. A bank entry that is still a draft is cancelled; one that is waiting for
     * approval must be rejected first; a posted one is corrected by reversing it in the bank module.
     * @param array<string, mixed> $txn @param array<string, mixed>|null $actor
     */
    public function markFailed(array $txn, ?array $actor, string $reason, bool $fromBank = false): void
    {
        if ($txn['status'] !== 'recorded') {
            throw new DomainRuleException('Only payments awaiting confirmation can be marked as failed.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessage('reason', 'Give the failure reason.');
        }
        $bankDraft = null;
        if (!$fromBank && $txn['bank_transaction_id'] !== null) {
            $bts = new BankTransactionService($this->db);
            $bank = $bts->find((int) $txn['bank_transaction_id']);
            if ($bank['status'] === 'draft') {
                $bankDraft = $bank;
            } elseif (!in_array($bank['status'], ['rejected', 'cancelled'], true)) {
                throw new DomainRuleException("Bank entry {$bank['transaction_no']} is " . str_replace('_', ' ', $bank['status']) . '. '
                    . ($bank['status'] === 'posted' ? 'Money left the account — reverse the bank entry in Bank Accounts if the payment bounced.' : 'Reject or withdraw it in Approvals first.'));
            }
        }
        $this->db->transaction(function () use ($txn, $actor, $reason, $bankDraft): void {
            $n = $this->db->execute("UPDATE sales_refund_transactions SET status = 'failed', failure_reason = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = 'recorded'",
                [mb_substr($reason, 0, 500), $actor['id'] ?? null, now(), $txn['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This payment was changed by someone else. Please refresh.');
            }
            (new SalesRefundService($this->db))->syncPaymentStatus((int) $txn['refund_id'], $actor, "Payment {$txn['transaction_no']} failed: {$reason}");
            if ($bankDraft !== null) {
                // The unsent draft bank entry is cancelled (its listener finds the payment already failed).
                (new BankTransactionService($this->db))->cancel($bankDraft, $actor ?? ['id' => null], 'Refund payment failed: ' . $reason);
            }
        });
        App::activity()->log('sales.refund_payment_failed', "Refund payment {$txn['transaction_no']} failed: {$reason}", SalesRefundService::SUBJECT, (int) $txn['refund_id'],
            module: SalesRefundService::MODULE, oldValues: ['status' => 'recorded'], newValues: ['status' => 'failed', 'reason' => $reason], userId: isset($actor['id']) ? (int) $actor['id'] : null);
    }

    /**
     * Reverse a confirmed payment that did not reach the customer (bounced, returned by the marketplace / gateway).
     * Bank-paid payments are reversed by reversing their bank entry in the bank module, which calls back here.
     * @param array<string, mixed> $txn @param array<string, mixed>|null $actor
     */
    public function reverse(array $txn, ?array $actor, string $reason, bool $fromBank = false): void
    {
        if ($txn['status'] !== 'confirmed') {
            throw new DomainRuleException('Only confirmed payments can be reversed.');
        }
        if (!$fromBank && $txn['bank_transaction_id'] !== null) {
            throw new DomainRuleException("Reverse bank entry {$txn['bank_transaction_no']} in Bank Accounts — the refund payment follows it, so the ledger and the refund stay in step.");
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 5) {
            throw ValidationException::withMessage('reason', 'Give the reversal reason (at least 5 characters).');
        }
        $this->db->transaction(function () use ($txn, $actor, $reason): void {
            $n = $this->db->execute("UPDATE sales_refund_transactions SET status = 'reversed', reversed_by = ?, reversed_at = ?, reversal_reason = ?, updated_by = ?, updated_at = ? WHERE id = ? AND status = 'confirmed'",
                [$actor['id'] ?? null, now(), mb_substr($reason, 0, 500), $actor['id'] ?? null, now(), $txn['id']]);
            if ($n !== 1) {
                throw new DomainRuleException('This payment was changed by someone else. Please refresh.');
            }
            (new SalesRefundService($this->db))->syncPaymentStatus((int) $txn['refund_id'], $actor, "Payment {$txn['transaction_no']} reversed: {$reason}");
        });
        App::activity()->log('sales.refund_payment_reversed', "Reversed refund payment {$txn['transaction_no']}: {$reason}", SalesRefundService::SUBJECT, (int) $txn['refund_id'],
            module: SalesRefundService::MODULE, oldValues: ['status' => 'confirmed'], newValues: ['status' => 'reversed', 'reason' => $reason], userId: isset($actor['id']) ? (int) $actor['id'] : null);
    }

    /** @param array<string, mixed> $bankTxn */
    public function onBankEvent(array $bankTxn, string $event): void
    {
        $id = $this->db->scalar('SELECT id FROM sales_refund_transactions WHERE bank_transaction_id = ?', [$bankTxn['id']]);
        if ($id === null) {
            return;
        }
        $txn = $this->find((int) $id);
        $actor = isset($bankTxn['updated_by']) && $bankTxn['updated_by'] !== null ? ['id' => (int) $bankTxn['updated_by']] : null;
        if (in_array($event, ['rejected', 'cancelled'], true) && $txn['status'] === 'recorded') {
            $this->markFailed($txn, $actor, 'Bank entry ' . $bankTxn['transaction_no'] . ' was ' . $event . ($bankTxn['rejection_reason'] ?? null ? ': ' . $bankTxn['rejection_reason'] : ''), true);
        } elseif ($event === 'reversed' && $txn['status'] === 'confirmed') {
            $this->reverse($txn, $actor, 'Bank entry ' . $bankTxn['transaction_no'] . ' reversed: ' . ($bankTxn['reversal_reason'] ?? 'reversed in the bank module'), true);
        } elseif ($event === 'reversed' && $txn['status'] === 'recorded') {
            $this->markFailed($txn, $actor, 'Bank entry ' . $bankTxn['transaction_no'] . ' was reversed before the payment was confirmed', true);
        } elseif ($event === 'posted') {
            $this->note((int) $txn['refund_id'], "Bank entry {$bankTxn['transaction_no']} for payment {$txn['transaction_no']} is posted — the payment can now be confirmed.", $actor);
        }
    }

    /** @param array<string, mixed>|null $user */
    private function note(int $refundId, string $text, ?array $user): void
    {
        $status = (string) $this->db->scalar('SELECT status FROM sales_refunds WHERE id = ?', [$refundId]);
        (new SalesRefundService($this->db))->statusLog($refundId, $status, $status, $text, $user);
    }

    /** @param array<string, mixed> $t @return array<string, mixed> */
    public static function auditView(array $t): array
    {
        $out = array_intersect_key($t, array_flip(['transaction_no', 'refund_id', 'method_kind', 'amount', 'transaction_date', 'payment_provider', 'bank_account_id', 'bank_transaction_id', 'status']));
        // References are masked in the audit trail (the full value stays on the payment record).
        foreach (['reference', 'gateway_reference', 'external_transaction_id'] as $k) {
            if (!empty($t[$k])) {
                $out[$k] = '…' . mb_substr((string) $t[$k], -4);
            }
        }
        return $out;
    }

    private function nextNumber(): string
    {
        $max = (int) $this->db->scalar("SELECT COALESCE(MAX(CAST(SUBSTR(transaction_no, 5) AS UNSIGNED)), 0) FROM sales_refund_transactions WHERE transaction_no LIKE 'RFP-%'");
        return 'RFP-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }
}
