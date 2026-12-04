<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\AuthorizationException;
use App\Exceptions\DomainRuleException;
use App\Exceptions\ValidationException;
use App\Services\Approval\ApprovalEngine;
use App\Services\Sales\Returns\SalesReturnService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Core\Paginator;
use App\Exceptions\HttpException;
use App\Support\Qty;

/**
 * Phase 10B — refund requests.
 *
 * A refund is requested against an order (and its posted invoice, when there is one) for one of three reasons:
 *  - return: accepted quantities of an inspected return (a return request alone is never refundable);
 *  - cancellation: a cancelled order that had been paid;
 *  - adjustment: a price / discount / other adjustment on a posted invoice line (separate permission).
 * Shipping / other charges of the invoice may be added. Every amount is computed on the server from the invoice
 * (or order) line values — the browser only sends quantities, or for adjustments an amount that is checked against
 * the line's remaining value — and the total never exceeds the refundable balance (RefundBalanceService).
 *
 * Draft → requested → (pending approval through the "sales_refund" workflow when its steps apply) → approved, or
 * rejected. Requests are approved directly by a user with sales_refunds.approve (not the requester while
 * self-approval is blocked). After approval money moves only through refund payments (RefundPaymentService); the
 * statuses processing / partially refunded / refunded / failed / reversed are derived from those payments and are
 * never set by hand.
 */
final class SalesRefundService
{
    public const MODULE = 'sales_refunds';
    public const SUBJECT = 'sales_refund';
    public const STATUSES = ['draft' => 'Draft', 'requested' => 'Requested', 'pending_approval' => 'Pending approval', 'approved' => 'Approved', 'rejected' => 'Rejected',
        'processing' => 'Processing', 'partially_refunded' => 'Partially refunded', 'refunded' => 'Refunded', 'failed' => 'Failed', 'cancelled' => 'Cancelled', 'reversed' => 'Reversed'];
    public const TYPES = ['return' => 'Returned goods', 'cancellation' => 'Order cancellation', 'adjustment' => 'Price / other adjustment'];
    public const KINDS = ['returned_goods' => 'Returned goods', 'cancelled_goods' => 'Cancelled goods', 'price_adjustment' => 'Price / discount adjustment', 'shipping' => 'Shipping & other charges'];
    /** Statuses in which refund payments can be recorded. */
    public const PAYABLE = ['approved', 'processing', 'partially_refunded', 'failed', 'reversed'];
    public const TRANSITIONS = [
        'draft' => ['requested', 'cancelled'],
        'requested' => ['pending_approval', 'approved', 'rejected', 'cancelled'],
        'pending_approval' => ['approved', 'rejected', 'requested'],
        'approved' => ['processing', 'partially_refunded', 'refunded', 'failed', 'cancelled'],
        'processing' => ['approved', 'partially_refunded', 'refunded', 'failed', 'reversed'],
        'partially_refunded' => ['processing', 'refunded', 'reversed', 'approved', 'failed'],
        'refunded' => ['partially_refunded', 'reversed', 'processing', 'approved'],
        'failed' => ['processing', 'partially_refunded', 'refunded', 'approved', 'cancelled'],
        'reversed' => ['processing', 'partially_refunded', 'refunded', 'approved', 'cancelled'],
        'rejected' => [], 'cancelled' => [],
    ];
    private static bool $listening = false;

    public function __construct(private readonly Database $db)
    {
    }

    public static function registerApprovalListener(): void
    {
        if (self::$listening) {
            return;
        }
        self::$listening = true;
        ApprovalEngine::onDecision(self::SUBJECT, static function (array $request, string $status): void {
            (new self(App::db()))->applyDecision($request, $status);
        });
    }

    // ================================================================ reading

    private const SELECT = 'SELECT r.*, o.order_number, o.order_date, o.status AS order_status, o.payment_status AS order_payment_status, o.grand_total AS order_total, o.external_order_id,
        c.name AS customer_name, c.customer_code, pf.name AS platform_name, sa.name AS account_name, g.gstin, i.invoice_number, i.invoice_date, i.grand_total AS invoice_total,
        rt.return_no, m.name AS method_name, m.kind AS method_kind, cn.note_number AS credit_note_number, u.name AS created_by_name, ap.name AS approved_by_name
        FROM sales_refunds r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id
        LEFT JOIN ecommerce_seller_accounts sa ON sa.id = r.seller_account_id LEFT JOIN gst_registrations g ON g.id = r.gst_registration_id LEFT JOIN sales_invoices i ON i.id = r.invoice_id
        LEFT JOIN sales_returns rt ON rt.id = r.return_id JOIN sales_refund_methods m ON m.id = r.requested_method_id LEFT JOIN sales_adjustment_notes cn ON cn.id = r.credit_note_id
        LEFT JOIN users u ON u.id = r.created_by LEFT JOIN users ap ON ap.id = r.approved_by';

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->db->first(self::SELECT . ' WHERE r.id = ?', [$id]);
    }

    /** The refund, if the user may see it (permission + record scope). @param array<string, mixed> $user @return array<string, mixed> */
    public function findFor(int $id, array $user): array
    {
        $r = $this->find($id);
        if ($r === null || !App::dataAccess()->canAccess($user, self::MODULE, $id)) {
            throw new HttpException(404, 'Refund not found.');
        }
        return $r;
    }

    /** @return list<array<string, mixed>> */
    public function items(int $refundId): array
    {
        return $this->db->select('SELECT ri.*, rti.line_no AS return_line_no FROM sales_refund_items ri LEFT JOIN sales_return_items rti ON rti.id = ri.return_item_id WHERE ri.refund_id = ? ORDER BY ri.line_no', [$refundId]);
    }

    /** @return list<array<string, mixed>> */
    public function history(int $refundId): array
    {
        return $this->db->select('SELECT h.*, u.name AS user_name FROM sales_refund_status_history h LEFT JOIN users u ON u.id = h.user_id WHERE h.refund_id = ? ORDER BY h.id', [$refundId]);
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f */
    public function paginate(array $user, array $f, int $page, int $perPage): Paginator
    {
        [$w, $p] = $this->where($user, $f);
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM sales_refunds r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id WHERE {$w}", $p);
        $rows = $this->db->select(self::SELECT . " WHERE {$w} ORDER BY r.id DESC LIMIT " . (int) $perPage . ' OFFSET ' . (int) (($page - 1) * $perPage), $p);
        return new Paginator($rows, $total, $page, $perPage);
    }

    /** Refunds of an order the user may see. @param array<string, mixed> $user @return list<array<string, mixed>> */
    public function forOrder(int $orderId, array $user): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        return $this->db->select(self::SELECT . " WHERE r.order_id = ? AND {$w} ORDER BY r.id DESC", array_merge([$orderId], $p));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public function where(array $user, array $f): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        $c = [$w];
        if (($f['status'] ?? '') !== '' && isset(self::STATUSES[$f['status']])) {
            $c[] = 'r.status = ?';
            $p[] = $f['status'];
        }
        if (($f['type'] ?? '') !== '' && isset(self::TYPES[$f['type']])) {
            $c[] = 'r.refund_type = ?';
            $p[] = $f['type'];
        }
        foreach (['platform_id' => 'r.platform_id', 'seller_account_id' => 'r.seller_account_id', 'gst_registration_id' => 'r.gst_registration_id', 'customer_id' => 'r.customer_id',
            'method_id' => 'r.requested_method_id', 'order_id' => 'r.order_id', 'return_id' => 'r.return_id'] as $k => $col) {
            if ((int) ($f[$k] ?? 0) > 0) {
                $c[] = "{$col} = ?";
                $p[] = (int) $f[$k];
            }
        }
        if ((int) ($f['bank_account_id'] ?? 0) > 0) {
            $c[] = 'r.id IN (SELECT refund_id FROM sales_refund_transactions WHERE bank_account_id = ?)';
            $p[] = (int) $f['bank_account_id'];
        }
        foreach (['from' => '>=', 'to' => '<='] as $k => $op) {
            if (BusinessDate::isValid((string) ($f[$k] ?? ''))) {
                $c[] = "r.request_date {$op} ?";
                $p[] = $f[$k];
            }
        }
        $q = trim((string) ($f['q'] ?? ''));
        if ($q !== '') {
            $c[] = '(r.refund_no LIKE ? OR o.order_number LIKE ? OR o.external_order_id LIKE ?)';
            array_push($p, "%{$q}%", "%{$q}%", "%{$q}%");
        }
        return [implode(' AND ', $c), $p];
    }

    /**
     * What can be refunded on an order: the basis, the refundable lines per type and the remaining balance.
     * @param array<string, mixed> $order @return array<string, mixed>
     */
    public function eligibility(array $order, ?int $invoiceId, ?array $return, ?int $exceptRefundId = null, ?int $creditNoteId = null): array
    {
        $bal = new RefundBalanceService($this->db);
        $invoiceId ??= $return['invoice_id'] ?? null;
        $invoiceId = $invoiceId !== null ? (int) $invoiceId : $bal->defaultInvoice((int) $order['id']);
        $basis = $bal->basis($order, $invoiceId);
        $done = $bal->refunded((int) $order['id'], $invoiceId, $exceptRefundId);
        $returnLines = [];
        if ($return !== null) {
            foreach ((new SalesReturnService($this->db))->items((int) $return['id']) as $ri) {
                $line = $basis['lines'][(int) $ri['order_item_id']] ?? null;
                $accepted = Qty::fromDb($ri['accepted_quantity']);
                $left = $accepted - ($done['return_lines'][(int) $ri['id']] ?? 0);
                $returnLines[(int) $ri['id']] = ['return_item' => $ri, 'line' => $line, 'accepted' => $accepted, 'refunded' => $done['return_lines'][(int) $ri['id']] ?? 0,
                    'refundable' => $line !== null ? max(0, min($left, $line['qty'] - ($done['lines'][$line['order_item_id']]['qty'] ?? 0))) : 0];
            }
        }
        $lines = [];
        foreach ($basis['lines'] as $oid => $line) {
            $d = $done['lines'][$oid] ?? ['qty' => 0, 'amount' => 0, 'taxable' => 0, 'tax' => 0];
            $lines[$oid] = $line + ['refunded_qty' => $d['qty'], 'refunded_amount' => $d['amount'], 'value_left' => max(0, $line['total'] - $d['amount']),
                'cancel_qty_left' => max(0, $line['qty'] - $line['fulfilled'] - $d['qty'])];
        }
        return ['basis' => $basis, 'lines' => $lines, 'return_lines' => $returnLines, 'charges_left' => max(0, $basis['charges'] - $done['charges']),
            'balance' => $bal->balance($order, $basis, $exceptRefundId, $creditNoteId)];
    }

    // ================================================================ creating and editing

    /**
     * Create a draft. $data: refund_type, invoice_id, return_id, credit_note_id, reason, request_date, original_payment_method,
     * requested_method_id, notes, shipping_amount, items[...] (return: return_item_id => quantity; cancellation:
     * order_item_id => quantity; adjustment: order_item_id => amount incl. tax), idempotency_key.
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     */
    public function create(array $order, array $data, array $user, bool $submit = false): int
    {
        $key = trim((string) ($data['idempotency_key'] ?? ''));
        if ($key !== '' && ($existing = $this->db->scalar('SELECT id FROM sales_refunds WHERE idempotency_key = ?', [$key]))) {
            return (int) $existing;
        }
        $id = $this->db->transaction(function () use ($order, $data, $user, $key): int {
            $this->lockOrder((int) $order['id']);
            [$header, $lines] = $this->validate($order, $data, $user, null);
            $id = $this->db->insert('sales_refunds', $header + ['refund_no' => $this->nextNumber(), 'status' => 'draft', 'idempotency_key' => $key !== '' ? mb_substr($key, 0, 64) : null,
                'created_by' => (int) $user['id'], 'updated_by' => (int) $user['id'], 'created_at' => now(), 'updated_at' => now()]);
            $this->saveLines($id, $lines);
            $this->statusLog($id, null, 'draft', 'Refund request created', $user);
            return $id;
        });
        $r = $this->find($id);
        App::activity()->log('sales.refund_created', "Created refund request {$r['refund_no']} for order {$r['order_number']} (" . Money::format(Money::fromDb($r['total_amount'])) . ')',
            self::SUBJECT, $id, module: self::MODULE, newValues: self::auditView($r), userId: (int) $user['id']);
        (new SalesOrderService($this->db))->activityLog((int) $order['id'], 'refund_requested', "Refund request {$r['refund_no']} created (" . Money::format(Money::fromDb($r['total_amount'])) . ')', $user);
        if ($submit) {
            $this->submit($r, $user);
        }
        return $id;
    }

    /** @param array<string, mixed> $refund @param array<string, mixed> $data @param array<string, mixed> $user */
    public function update(array $refund, array $data, array $user): void
    {
        if ($refund['status'] !== 'draft') {
            throw new DomainRuleException('Only draft refund requests can be edited.');
        }
        $order = (new SalesOrderService($this->db))->find((int) $refund['order_id']);
        $this->db->transaction(function () use ($refund, $order, $data, $user): void {
            $this->lockOrder((int) $order['id']);
            [$header, $lines] = $this->validate($order, $data + ['refund_type' => $refund['refund_type']], $user, (int) $refund['id']);
            $n = $this->db->execute('UPDATE sales_refunds SET ' . implode(', ', array_map(static fn (string $k): string => "{$k} = ?", array_keys($header)))
                . ", updated_by = ?, updated_at = ?, lock_version = lock_version + 1 WHERE id = ? AND status = 'draft'", array_merge(array_values($header), [$user['id'], now(), $refund['id']]));
            if ($n !== 1) {
                throw new DomainRuleException('This refund was changed by someone else. Please refresh.');
            }
            $this->db->execute('DELETE FROM sales_refund_items WHERE refund_id = ?', [$refund['id']]);
            $this->saveLines((int) $refund['id'], $lines);
        });
        $new = $this->find((int) $refund['id']);
        App::activity()->log('sales.refund_updated', "Edited draft refund {$refund['refund_no']}", self::SUBJECT, (int) $refund['id'], module: self::MODULE,
            oldValues: self::auditView($refund), newValues: self::auditView($new), userId: (int) $user['id']);
    }

    /** Submit a draft: amounts are re-checked against the balance under the order lock. @param array<string, mixed> $refund @param array<string, mixed> $user */
    public function submit(array $refund, array $user): void
    {
        if ($refund['status'] !== 'draft') {
            throw new DomainRuleException('Only draft refund requests can be submitted.');
        }
        $this->db->transaction(function () use ($refund, $user): void {
            $this->lockOrder((int) $refund['order_id']);
            $this->recheck($refund);
            $this->transition($refund, 'requested', 'Submitted for approval', $user);
        });
        $request = App::approvals()->submit('sales_refund', self::SUBJECT, (int) $refund['id'], Money::toFloat(Money::fromDb($refund['total_amount'])),
            'Refund ' . $refund['refund_no'] . ' — ' . Money::format(Money::fromDb($refund['total_amount'])), $user, self::MODULE . '.create');
        if ($request['status'] === 'pending') {
            $this->db->update('sales_refunds', ['approval_request_id' => $request['id']], ['id' => $refund['id']]);
            $this->transition($this->find((int) $refund['id']), 'pending_approval', 'Waiting for the refund approval workflow', $user, 'requested');
        }
        App::activity()->log('sales.refund_submitted', "Submitted refund {$refund['refund_no']}", self::SUBJECT, (int) $refund['id'], module: self::MODULE, userId: (int) $user['id']);
    }

    /**
     * Approve directly (requested) or as the current step of the approval workflow (pending approval). The balance
     * is checked again, so two requests approved at the same time can never exceed it together.
     * @param array<string, mixed> $refund @param array<string, mixed> $user
     */
    public function approve(array $refund, array $user, ?string $comment = null): void
    {
        if ($refund['status'] === 'pending_approval' && $refund['approval_request_id'] !== null) {
            App::approvals()->approve((int) $refund['approval_request_id'], $user, $comment);
            return;
        }
        if ($refund['status'] !== 'requested') {
            throw new DomainRuleException('Only requested refunds can be approved.');
        }
        $this->assertNotOwn($refund, $user);
        $this->db->transaction(function () use ($refund, $user, $comment): void {
            $this->lockOrder((int) $refund['order_id']);
            $this->recheck($refund);
            $this->db->update('sales_refunds', ['approved_by' => (int) $user['id'], 'approved_at' => now()], ['id' => $refund['id']]);
            $this->transition($refund, 'approved', $comment ?: 'Approved', $user);
        });
        App::activity()->log('sales.refund_approved', "Approved refund {$refund['refund_no']}", self::SUBJECT, (int) $refund['id'], module: self::MODULE,
            oldValues: ['status' => 'requested'], newValues: ['status' => 'approved', 'comment' => $comment], userId: (int) $user['id']);
    }

    /** @param array<string, mixed> $refund @param array<string, mixed> $user */
    public function reject(array $refund, array $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for rejecting the refund.');
        }
        if ($refund['status'] === 'pending_approval' && $refund['approval_request_id'] !== null) {
            App::approvals()->reject((int) $refund['approval_request_id'], $user, $reason);
            return;
        }
        if ($refund['status'] !== 'requested') {
            throw new DomainRuleException('Only requested refunds can be rejected.');
        }
        $this->assertNotOwn($refund, $user);
        $this->db->transaction(function () use ($refund, $user, $reason): void {
            $this->db->update('sales_refunds', ['rejection_reason' => mb_substr($reason, 0, 500)], ['id' => $refund['id']]);
            $this->transition($refund, 'rejected', $reason, $user);
        });
        App::activity()->log('sales.refund_rejected', "Rejected refund {$refund['refund_no']}", self::SUBJECT, (int) $refund['id'], module: self::MODULE,
            oldValues: ['status' => 'requested'], newValues: ['status' => 'rejected', 'reason' => $reason], userId: (int) $user['id']);
    }

    /** Approval-engine decision on a refund in the workflow. @param array<string, mixed> $request */
    public function applyDecision(array $request, string $status): void
    {
        $refund = $this->find((int) $request['subject_id']);
        if ($refund === null || $refund['status'] !== 'pending_approval') {
            return;
        }
        $last = $this->db->first('SELECT * FROM approval_actions WHERE request_id = ? ORDER BY id DESC LIMIT 1', [$request['id']]);
        $by = $last !== null ? $this->db->first('SELECT * FROM users WHERE id = ?', [$last['acted_by']]) : null;
        if ($status === 'approved') {
            $this->db->transaction(function () use ($refund, $by): void {
                $this->lockOrder((int) $refund['order_id']);
                try {
                    $this->recheck($refund);
                } catch (DomainRuleException $e) {
                    $this->db->update('sales_refunds', ['rejection_reason' => mb_substr('Approved, but no longer within the refundable balance: ' . $e->getMessage(), 0, 500), 'approval_request_id' => null], ['id' => $refund['id']]);
                    $this->transition($refund, 'rejected', 'Approved in the workflow but no longer within the refundable balance: ' . $e->getMessage(), $by);
                    return;
                }
                $this->db->update('sales_refunds', ['approved_by' => $by['id'] ?? null, 'approved_at' => now(), 'approval_request_id' => null], ['id' => $refund['id']]);
                $this->transition($refund, 'approved', 'Approved through the approval workflow', $by);
            });
        } elseif ($status === 'rejected') {
            $this->db->update('sales_refunds', ['rejection_reason' => mb_substr((string) ($last['comment'] ?? 'Rejected'), 0, 500), 'approval_request_id' => null], ['id' => $refund['id']]);
            $this->transition($refund, 'rejected', (string) ($last['comment'] ?? 'Rejected in the approval workflow'), $by);
        } elseif ($status === 'cancelled') {
            $this->db->update('sales_refunds', ['approval_request_id' => null], ['id' => $refund['id']]);
            $this->transition($refund, 'requested', 'Approval request withdrawn', $by);
        } else {
            return;
        }
        App::activity()->log('sales.refund_' . $status, ucfirst($status) . " refund {$refund['refund_no']} (approval workflow)", self::SUBJECT, (int) $refund['id'], module: self::MODULE,
            userId: isset($by['id']) ? (int) $by['id'] : null);
    }

    /**
     * Cancel a request that has no recorded or confirmed payment. Cancelled requests release their amount.
     * @param array<string, mixed> $refund @param array<string, mixed> $user
     */
    public function cancel(array $refund, array $user, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessage('reason', 'Enter the reason for cancelling.');
        }
        if (!in_array($refund['status'], ['draft', 'requested', 'approved', 'failed', 'reversed'], true)) {
            throw new DomainRuleException($refund['status'] === 'pending_approval' ? 'Reject or withdraw the approval request first.' : 'A refund that is ' . strtolower(self::STATUSES[$refund['status']]) . ' cannot be cancelled.');
        }
        if ($this->db->scalar("SELECT 1 FROM sales_refund_transactions WHERE refund_id = ? AND status IN ('recorded', 'confirmed')", [$refund['id']])) {
            throw new DomainRuleException('This refund has recorded or confirmed payments. Mark them failed or reverse them first.');
        }
        $this->db->transaction(function () use ($refund, $user, $reason): void {
            $this->db->update('sales_refunds', ['cancel_reason' => mb_substr($reason, 0, 500)], ['id' => $refund['id']]);
            $this->transition($refund, 'cancelled', $reason, $user);
        });
        App::activity()->log('sales.refund_cancelled', "Cancelled refund {$refund['refund_no']}", self::SUBJECT, (int) $refund['id'], module: self::MODULE,
            oldValues: ['status' => $refund['status']], newValues: ['status' => 'cancelled', 'reason' => $reason], userId: (int) $user['id']);
    }

    /**
     * Derive the payment status from the refund's payments (called by RefundPaymentService after every change).
     * Also keeps the order's payment status (partially refunded / refunded) in step with confirmed refunds.
     * @param array<string, mixed>|null $user
     */
    public function syncPaymentStatus(int $refundId, ?array $user, string $note): void
    {
        $r = $this->find($refundId);
        if ($r === null || !in_array($r['status'], [...self::PAYABLE, 'refunded'], true)) {
            return;
        }
        $t = $this->db->first("SELECT COALESCE(SUM(CASE WHEN status = 'confirmed' THEN amount END), 0) AS confirmed, COALESCE(SUM(CASE WHEN status = 'recorded' THEN amount END), 0) AS pending,
            SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN status = 'reversed' THEN 1 ELSE 0 END) AS reversed FROM sales_refund_transactions WHERE refund_id = ?", [$refundId]);
        $confirmed = Money::fromDb($t['confirmed']);
        $total = Money::fromDb($r['total_amount']);
        $to = match (true) {
            $confirmed >= $total => 'refunded',
            $confirmed > 0 => 'partially_refunded',
            Money::fromDb($t['pending']) > 0 => 'processing',
            (int) $t['reversed'] > 0 => 'reversed',
            (int) $t['failed'] > 0 => 'failed',
            default => 'approved',
        };
        $this->db->update('sales_refunds', ['confirmed_amount' => Money::toDb($confirmed)], ['id' => $refundId]);
        if ($to !== $r['status']) {
            $this->transition($r, $to, $note, $user);
        }
        $this->syncOrderPaymentStatus((int) $r['order_id'], $user);
    }

    /** @param array<string, mixed>|null $user */
    private function syncOrderPaymentStatus(int $orderId, ?array $user): void
    {
        $order = $this->db->first('SELECT id, order_number, payment_status, grand_total FROM sales_orders WHERE id = ?', [$orderId]);
        $confirmed = Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(t.amount), 0) FROM sales_refund_transactions t JOIN sales_refunds r ON r.id = t.refund_id WHERE r.order_id = ? AND t.status = 'confirmed'", [$orderId]));
        $billed = Money::fromDb($order['grand_total']) + Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(n.grand_total), 0) FROM sales_adjustment_notes n WHERE n.order_id = ? AND n.note_type = 'debit' AND n.status = 'posted'", [$orderId]));
        $current = (string) $order['payment_status'];
        $to = match (true) {
            $confirmed > 0 && $confirmed >= $billed => 'refunded',
            $confirmed > 0 => 'partially_refunded',
            in_array($current, ['refunded', 'partially_refunded'], true) => 'paid',
            default => $current,
        };
        if ($to === $current) {
            return;
        }
        $this->db->update('sales_orders', ['payment_status' => $to, 'updated_at' => now()], ['id' => $orderId]);
        (new SalesOrderService($this->db))->statusLog($orderId, 'payment', $current, $to, 'From confirmed refund payments (' . Money::format($confirmed) . ')', $user);
        App::activity()->log('sales.payment_status', "Payment status of {$order['order_number']}: {$current} → {$to} (refunds)", 'sales_order', $orderId, module: SalesOrderService::MODULE);
    }

    /** Link a posted credit note to the refund it pays out. @param array<string, mixed> $refund */
    public function noteRefundLink(array $refund, int $noteId): void
    {
        $this->db->update('sales_adjustment_notes', ['refund_id' => $refund['id']], ['id' => $noteId, 'refund_id' => null]);
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    public static function auditView(array $r): array
    {
        return array_intersect_key($r, array_flip(['refund_no', 'order_id', 'invoice_id', 'return_id', 'credit_note_id', 'refund_type', 'scope', 'reason', 'request_date', 'requested_method_id',
            'goods_amount', 'taxable_amount', 'tax_amount', 'shipping_amount', 'total_amount', 'status']));
    }

    // ================================================================ internals

    /**
     * @param array<string, mixed> $order @param array<string, mixed> $data @param array<string, mixed> $user
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function validate(array $order, array $data, array $user, ?int $refundId): array
    {
        $type = (string) ($data['refund_type'] ?? '');
        if (!isset(self::TYPES[$type])) {
            throw ValidationException::withMessage('refund_type', 'Choose what the refund is for.');
        }
        $errors = [];
        $reason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($reason) < 3) {
            $errors['reason'] = ['Give the reason for the refund.'];
        }
        $date = (string) ($data['request_date'] ?? '') ?: BusinessDate::today();
        if (!BusinessDate::isValid($date) || $date > BusinessDate::today()) {
            $errors['request_date'] = ['Enter a request date that is not in the future.'];
        }
        $method = $this->db->first("SELECT * FROM sales_refund_methods WHERE id = ? AND status = 'active'", [(int) ($data['requested_method_id'] ?? 0)]);
        if ($method === null) {
            $errors['requested_method_id'] = ['Choose how the customer should be refunded.'];
        } elseif ($method['kind'] === 'cash' && !App::gate()->allows($user, self::MODULE . '.refund_cash')) {
            $errors['requested_method_id'] = ['You may not request cash refunds.'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $return = null;
        if ($type === 'return') {
            $return = $this->db->first('SELECT * FROM sales_returns WHERE id = ? AND order_id = ?', [(int) ($data['return_id'] ?? 0), $order['id']]);
            if ($return === null) {
                throw ValidationException::withMessage('return_id', 'Choose the return of this order the refund is for.');
            }
            if (!in_array($return['status'], SalesReturnService::INSPECTED, true)) {
                throw ValidationException::withMessage('return_id', "Return {$return['return_no']} is " . strtolower(SalesReturnService::STATUSES[$return['status']] ?? $return['status'])
                    . '. Only inspected quantities that were accepted can be refunded — a return request alone is not refundable.');
            }
        } elseif ($type === 'cancellation') {
            if ($order['status'] !== 'cancelled') {
                throw ValidationException::withMessage('refund_type', 'Cancellation refunds are only for cancelled orders (this order is ' . str_replace('_', ' ', $order['status']) . ').');
            }
            if (!in_array($order['payment_status'], ['paid', 'partially_paid', 'partially_refunded'], true)) {
                throw ValidationException::withMessage('refund_type', 'The order is not marked as paid (payment status: ' . str_replace('_', ' ', $order['payment_status']) . '), so there is nothing to refund.');
            }
        } elseif (!App::gate()->allows($user, self::MODULE . '.adjust_other')) {
            throw new AuthorizationException(self::MODULE . '.adjust_other', 'You may not request adjustment refunds.');
        }
        $invoiceId = (int) ($data['invoice_id'] ?? 0) ?: null;
        if ($type === 'adjustment' && $invoiceId === null) {
            $invoiceId = (new RefundBalanceService($this->db))->defaultInvoice((int) $order['id']);
            if ($invoiceId === null) {
                throw ValidationException::withMessage('invoice_id', 'Adjustment refunds are made against a posted invoice, and this order has none.');
            }
        }
        $noteId = (int) ($data['credit_note_id'] ?? 0) ?: null;
        $el = $this->eligibility($order, $invoiceId, $return, $refundId, $noteId);
        $basis = $el['basis'];
        $lines = [];
        $items = (array) ($data['items'] ?? []);
        if ($type === 'return') {
            foreach ($el['return_lines'] as $riId => $rl) {
                $raw = trim((string) ($items[$riId]['quantity'] ?? ''));
                if ($raw === '' || $raw === '0') {
                    continue;
                }
                $q = Qty::parse($raw);
                $label = 'Return line ' . $rl['return_item']['line_no'];
                if ($q === null || $q <= 0) {
                    throw ValidationException::withMessage("items.{$riId}.quantity", "{$label}: enter a quantity greater than zero.");
                }
                if ($rl['line'] === null) {
                    throw ValidationException::withMessage("items.{$riId}.quantity", "{$label}: this product is not on the selected invoice.");
                }
                if ($q > $rl['refundable']) {
                    throw ValidationException::withMessage("items.{$riId}.quantity", "{$label}: at most " . Qty::format($rl['refundable']) . ' can be refunded (accepted ' . Qty::format($rl['accepted'])
                        . ', already refunded ' . Qty::format($rl['refunded']) . ').');
                }
                $line = $el['lines'][$rl['line']['order_item_id']];
                $v = RefundBalanceService::portion($line, $line['refunded_qty'], $q);
                $this->assertLineValue($line, $v['amount'], $label, "items.{$riId}.quantity");
                $lines[] = ['kind' => 'returned_goods', 'order_item_id' => $line['order_item_id'], 'invoice_item_id' => $line['invoice_item_id'], 'return_item_id' => $riId,
                    'product_id' => $line['product_id'], 'description' => $line['description'], 'quantity' => $q] + $v;
            }
        } elseif ($type === 'cancellation') {
            foreach ($el['lines'] as $oid => $line) {
                $raw = trim((string) ($items[$oid]['quantity'] ?? ''));
                if ($raw === '' || $raw === '0') {
                    continue;
                }
                $q = Qty::parse($raw);
                $label = "Line {$line['line_no']}";
                if ($q === null || $q <= 0) {
                    throw ValidationException::withMessage("items.{$oid}.quantity", "{$label}: enter a quantity greater than zero.");
                }
                if ($q > $line['cancel_qty_left']) {
                    throw ValidationException::withMessage("items.{$oid}.quantity", "{$label}: at most " . Qty::format($line['cancel_qty_left']) . ' can be refunded (not dispatched and not refunded yet).');
                }
                $v = RefundBalanceService::portion($line, $line['refunded_qty'], $q);
                $this->assertLineValue($line, $v['amount'], $label, "items.{$oid}.quantity");
                $lines[] = ['kind' => 'cancelled_goods', 'order_item_id' => $oid, 'invoice_item_id' => $line['invoice_item_id'], 'return_item_id' => null, 'product_id' => $line['product_id'],
                    'description' => $line['description'], 'quantity' => $q] + $v;
            }
        } else {
            foreach ($el['lines'] as $oid => $line) {
                $raw = trim((string) ($items[$oid]['amount'] ?? ''));
                if ($raw === '' || $raw === '0') {
                    continue;
                }
                $label = "Line {$line['line_no']}";
                $amt = self::money($raw, "items.{$oid}.amount", $label);
                if ($amt <= 0) {
                    throw ValidationException::withMessage("items.{$oid}.amount", "{$label}: enter an amount greater than zero.");
                }
                $this->assertLineValue($line, $amt, $label, "items.{$oid}.amount");
                $lines[] = ['kind' => 'price_adjustment', 'order_item_id' => $oid, 'invoice_item_id' => $line['invoice_item_id'], 'return_item_id' => null, 'product_id' => $line['product_id'],
                    'description' => $line['description'] . ' — adjustment', 'quantity' => 0] + RefundBalanceService::splitInclusive($line, $amt);
            }
        }
        $ship = trim((string) ($data['shipping_amount'] ?? ''));
        if ($ship !== '' && ($s = self::money($ship, 'shipping_amount', 'Shipping')) !== 0) {
            if ($s > $el['charges_left']) {
                throw ValidationException::withMessage('shipping_amount', 'At most ' . Money::format($el['charges_left']) . ' of shipping and other charges can still be refunded.');
            }
            $lines[] = ['kind' => 'shipping', 'order_item_id' => null, 'invoice_item_id' => null, 'return_item_id' => null, 'product_id' => null,
                'description' => 'Shipping and other charges', 'quantity' => 0, 'taxable' => $s, 'tax' => 0, 'amount' => $s];
        }
        if ($lines === []) {
            throw ValidationException::withMessage('items', 'Enter at least one quantity or amount to refund.');
        }
        $goods = $taxable = $tax = $shipping = 0;
        foreach ($lines as $l) {
            if ($l['kind'] === 'shipping') {
                $shipping += $l['amount'];
            } else {
                $goods += $l['amount'];
                $taxable += $l['taxable'];
                $tax += $l['tax'];
            }
        }
        $total = $goods + $shipping;
        $balance = $el['balance']['balance'];
        if ($noteId !== null) {
            $note = $this->db->first("SELECT * FROM sales_adjustment_notes WHERE id = ? AND note_type = 'credit'", [$noteId]);
            if ($note === null || $note['status'] !== 'posted' || $basis['invoice'] === null || (int) $note['invoice_id'] !== (int) $basis['invoice']['id']) {
                throw ValidationException::withMessage('credit_note_id', 'Choose a posted credit note of the same invoice.');
            }
            $balance = min($balance, Money::fromDb($note['grand_total']) - (new RefundBalanceService($this->db))->refundedOnNote($noteId, $refundId));
        }
        if ($total > $balance) {
            throw ValidationException::withMessage('items', 'The refund of ' . Money::format($total) . ' is more than the refundable balance of ' . Money::format(max(0, $balance)) . '.');
        }
        $header = ['order_id' => (int) $order['id'], 'invoice_id' => $basis['invoice'] !== null ? (int) $basis['invoice']['id'] : null, 'return_id' => $return !== null ? (int) $return['id'] : null,
            'credit_note_id' => $noteId, 'customer_id' => $order['customer_id'], 'order_source' => (string) $order['order_source'], 'platform_id' => $order['platform_id'],
            'seller_account_id' => $order['seller_account_id'], 'gst_registration_id' => $order['gst_registration_id'], 'refund_type' => $type,
            'scope' => $total === $balance ? 'full' : 'partial', 'reason' => mb_substr($reason, 0, 500), 'request_date' => $date,
            'original_payment_method' => ($opm = trim((string) ($data['original_payment_method'] ?? ''))) !== '' ? mb_substr($opm, 0, 60) : null, 'requested_method_id' => (int) $method['id'],
            'notes' => ($n = trim((string) ($data['notes'] ?? ''))) !== '' ? mb_substr($n, 0, 2000) : null,
            'goods_amount' => Money::toDb($goods), 'taxable_amount' => Money::toDb($taxable), 'tax_amount' => Money::toDb($tax), 'shipping_amount' => Money::toDb($shipping), 'total_amount' => Money::toDb($total)];
        return [$header, $lines];
    }

    /** Parse an amount typed by the user (never trusted beyond its format). */
    public static function money(string $raw, string $field, string $label): int
    {
        try {
            return Money::parse(str_replace(',', '', $raw));
        } catch (\InvalidArgumentException) {
            throw ValidationException::withMessage($field, "{$label}: enter an amount such as 250 or 250.50.");
        }
    }

    /** @param array<string, mixed> $line */
    private function assertLineValue(array $line, int $amount, string $label, string $field): void
    {
        if ($amount > $line['value_left']) {
            throw ValidationException::withMessage($field, "{$label}: at most " . Money::format($line['value_left']) . ' of this line can still be refunded (line value ' . Money::format($line['total'])
                . ', already refunded ' . Money::format($line['refunded_amount']) . ').');
        }
    }

    /** Re-validate stored lines against the current balance (inside the order lock). @param array<string, mixed> $refund */
    private function recheck(array $refund): void
    {
        $order = (new SalesOrderService($this->db))->find((int) $refund['order_id']);
        $return = $refund['return_id'] !== null ? $this->db->first('SELECT * FROM sales_returns WHERE id = ?', [$refund['return_id']]) : null;
        if ($return !== null && !in_array($return['status'], SalesReturnService::INSPECTED, true)) {
            throw new DomainRuleException("Return {$return['return_no']} is no longer inspected (" . $return['status'] . ').');
        }
        $el = $this->eligibility($order, $refund['invoice_id'] !== null ? (int) $refund['invoice_id'] : null, $return, (int) $refund['id'], $refund['credit_note_id'] !== null ? (int) $refund['credit_note_id'] : null);
        $byLine = [];
        $byReturnLine = [];
        $charges = 0;
        foreach ($this->items((int) $refund['id']) as $it) {
            if ($it['kind'] === 'shipping') {
                $charges += Money::fromDb($it['amount']);
                continue;
            }
            $byLine[(int) $it['order_item_id']] = ($byLine[(int) $it['order_item_id']] ?? 0) + Money::fromDb($it['amount']);
            if ($it['return_item_id'] !== null) {
                $byReturnLine[(int) $it['return_item_id']] = ($byReturnLine[(int) $it['return_item_id']] ?? 0) + Qty::fromDb($it['quantity']);
            }
        }
        foreach ($byLine as $oid => $amt) {
            if (!isset($el['lines'][$oid]) || $amt > $el['lines'][$oid]['value_left']) {
                throw new DomainRuleException('Another refund already covers part of this order line — the request now exceeds what can be refunded.');
            }
        }
        foreach ($byReturnLine as $riId => $q) {
            if ($q > ($el['return_lines'][$riId]['refundable'] ?? 0)) {
                throw new DomainRuleException('Another refund already covers part of the returned quantity.');
            }
        }
        if ($charges > $el['charges_left']) {
            throw new DomainRuleException('Another refund already covers the shipping charges.');
        }
        $balance = $el['balance']['balance'];
        if ($refund['credit_note_id'] !== null) {
            $note = $this->db->first('SELECT grand_total, status FROM sales_adjustment_notes WHERE id = ?', [$refund['credit_note_id']]);
            if (($note['status'] ?? '') !== 'posted') {
                throw new DomainRuleException('The linked credit note is no longer posted.');
            }
            $balance = min($balance, Money::fromDb($note['grand_total']) - (new RefundBalanceService($this->db))->refundedOnNote((int) $refund['credit_note_id'], (int) $refund['id']));
        }
        if (Money::fromDb($refund['total_amount']) > $balance) {
            throw new DomainRuleException('The refund of ' . Money::format(Money::fromDb($refund['total_amount'])) . ' is now more than the refundable balance of ' . Money::format(max(0, $balance)) . '.');
        }
    }

    /** @param list<array<string, mixed>> $lines */
    private function saveLines(int $refundId, array $lines): void
    {
        foreach (array_values($lines) as $i => $l) {
            $this->db->insert('sales_refund_items', ['refund_id' => $refundId, 'line_no' => $i + 1, 'kind' => $l['kind'], 'order_item_id' => $l['order_item_id'], 'invoice_item_id' => $l['invoice_item_id'],
                'return_item_id' => $l['return_item_id'], 'product_id' => $l['product_id'], 'description' => mb_substr((string) $l['description'], 0, 255), 'quantity' => Qty::toDb((int) $l['quantity']),
                'taxable_amount' => Money::toDb($l['taxable']), 'tax_amount' => Money::toDb($l['tax']), 'amount' => Money::toDb($l['amount'])]);
        }
    }

    /** Guarded status change + history row. @param array<string, mixed> $refund @param array<string, mixed>|null $user */
    public function transition(array $refund, string $to, ?string $note, ?array $user, ?string $from = null): void
    {
        $from ??= (string) $refund['status'];
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw new DomainRuleException('A refund cannot go from "' . (self::STATUSES[$from] ?? $from) . '" to "' . (self::STATUSES[$to] ?? $to) . '".');
        }
        $n = $this->db->execute('UPDATE sales_refunds SET status = ?, updated_by = ?, updated_at = ?, lock_version = lock_version + 1 WHERE id = ? AND status = ?', [$to, $user['id'] ?? null, now(), $refund['id'], $from]);
        if ($n !== 1) {
            throw new DomainRuleException('This refund was changed by someone else. Please refresh.');
        }
        $this->statusLog((int) $refund['id'], $from, $to, $note, $user);
    }

    /** @param array<string, mixed>|null $user */
    public function statusLog(int $refundId, ?string $from, string $to, ?string $note, ?array $user): void
    {
        $this->db->insert('sales_refund_status_history', ['refund_id' => $refundId, 'from_status' => $from, 'to_status' => $to, 'note' => $note !== null ? mb_substr($note, 0, 500) : null,
            'user_id' => $user['id'] ?? null, 'created_at' => now()]);
    }

    /** @param array<string, mixed> $refund @param array<string, mixed> $user */
    private function assertNotOwn(array $refund, array $user): void
    {
        if ((int) $refund['created_by'] === (int) $user['id'] && (bool) App::settings()->get('block_self_approval', true) && !App::gate()->isSuperAdmin($user)) {
            throw new AuthorizationException(self::MODULE . '.approve', 'You cannot approve or reject a refund you requested.');
        }
    }

    /** Row lock on the order (MySQL) / write lock (SQLite), so two refunds of one order are checked one after the other. */
    public function lockOrder(int $orderId): void
    {
        $this->db->execute('UPDATE sales_orders SET updated_at = updated_at WHERE id = ?', [$orderId]);
    }

    private function nextNumber(): string
    {
        $prefix = (string) App::settings()->get('sales_refund_prefix', 'RFD') ?: 'RFD';
        $max = 0;
        foreach ($this->db->select('SELECT refund_no AS n FROM sales_refunds WHERE refund_no LIKE ? ORDER BY id DESC LIMIT 50', [$prefix . '-%']) as $r) {
            $max = max($max, (int) substr((string) $r['n'], strlen($prefix) + 1));
        }
        return $prefix . '-' . str_pad((string) ($max + 1), 6, '0', STR_PAD_LEFT);
    }
}
