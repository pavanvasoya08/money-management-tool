<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\Database;
use App\Exceptions\DomainRuleException;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 10B — what can still be refunded or credited, computed on the server from stored documents only.
 *
 * The "basis" of a refund is the posted (or reversed) invoice it is made against, or — when the order was never
 * invoiced (e.g. a paid order cancelled before invoicing) — the order itself. Every amount is derived from the basis
 * line values (taxable value, tax and line total as stored on the invoice / order line), split proportionally by
 * quantity with cumulative rounding, so refunding a line in several parts adds up to exactly the line value.
 *
 * Refundable balance of a basis = grand total + posted debit notes − refunds already counted − posted credit notes
 * that are not being paid out by a refund (they were settled otherwise). Refunds count from submission until they
 * are rejected or cancelled; drafts do not reserve anything and are re-checked when submitted, approved and paid.
 */
final class RefundBalanceService
{
    /** Refund statuses whose amount counts against the refundable balance. */
    public const COUNTED = ['requested', 'pending_approval', 'approved', 'processing', 'partially_refunded', 'refunded', 'failed', 'reversed'];
    public const QTY_KINDS = ['returned_goods', 'cancelled_goods'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The values a refund is measured against.
     * @param array<string, mixed> $order
     * @return array{type: string, invoice: array<string, mixed>|null, lines: array<int, array<string, mixed>>, charges: int, grand_total: int}
     */
    public function basis(array $order, ?int $invoiceId): array
    {
        if ($invoiceId !== null) {
            $inv = $this->db->first('SELECT * FROM sales_invoices WHERE id = ?', [$invoiceId]);
            if ($inv === null || (int) $inv['order_id'] !== (int) $order['id']) {
                throw new DomainRuleException('The invoice does not belong to this order.');
            }
            if (!in_array($inv['status'], ['posted', 'reversed'], true)) {
                throw new DomainRuleException('Refunds and notes are made against posted invoices only (invoice ' . ($inv['invoice_number'] ?? '#' . $inv['id']) . ' is ' . $inv['status'] . ').');
            }
            $lines = [];
            foreach ($this->db->select('SELECT ii.*, oi.fulfilled_quantity FROM sales_invoice_items ii JOIN sales_order_items oi ON oi.id = ii.order_item_id WHERE ii.invoice_id = ? ORDER BY ii.line_no', [$invoiceId]) as $r) {
                $lines[(int) $r['order_item_id']] = $this->line($r, (int) $r['id']);
            }
            return ['type' => 'invoice', 'invoice' => $inv, 'lines' => $lines, 'charges' => Money::fromDb($inv['shipping_charges']) + Money::fromDb($inv['other_charges']),
                'grand_total' => Money::fromDb($inv['grand_total'])];
        }
        $lines = [];
        foreach ($this->db->select('SELECT * FROM sales_order_items WHERE order_id = ? ORDER BY line_no', [$order['id']]) as $r) {
            $lines[(int) $r['id']] = $this->line($r, null);
        }
        return ['type' => 'order', 'invoice' => null, 'lines' => $lines, 'charges' => Money::fromDb($order['shipping_charges']) + Money::fromDb($order['other_charges']),
            'grand_total' => Money::fromDb($order['grand_total'])];
    }

    /** The invoice a refund of this order is measured against by default: its latest posted / reversed invoice. */
    public function defaultInvoice(int $orderId): ?int
    {
        $v = $this->db->scalar("SELECT id FROM sales_invoices WHERE order_id = ? AND status IN ('posted', 'reversed') ORDER BY id DESC LIMIT 1", [$orderId]);
        return $v !== null ? (int) $v : null;
    }

    /**
     * Quantity and amounts already refunded per order line, per return line and for charges, on the same basis.
     * @return array{lines: array<int, array{qty: int, amount: int, taxable: int, tax: int}>, return_lines: array<int, int>, charges: int, total: int}
     */
    public function refunded(int $orderId, ?int $invoiceId, ?int $exceptRefundId = null): array
    {
        $in = "'" . implode("','", self::COUNTED) . "'";
        $where = 'r.order_id = ? AND ' . ($invoiceId !== null ? 'r.invoice_id = ?' : 'r.invoice_id IS NULL') . " AND r.status IN ({$in})" . ($exceptRefundId !== null ? ' AND r.id <> ?' : '');
        $p = array_values(array_filter([$orderId, $invoiceId, $exceptRefundId], static fn ($v) => $v !== null));
        $out = ['lines' => [], 'return_lines' => [], 'charges' => 0, 'total' => 0];
        foreach ($this->db->select("SELECT ri.* FROM sales_refund_items ri JOIN sales_refunds r ON r.id = ri.refund_id WHERE {$where}", $p) as $it) {
            $amt = Money::fromDb($it['amount']);
            $out['total'] += $amt;
            if ($it['kind'] === 'shipping') {
                $out['charges'] += $amt;
                continue;
            }
            $oi = (int) $it['order_item_id'];
            $out['lines'][$oi] ??= ['qty' => 0, 'amount' => 0, 'taxable' => 0, 'tax' => 0];
            $out['lines'][$oi]['amount'] += $amt;
            $out['lines'][$oi]['taxable'] += Money::fromDb($it['taxable_amount']);
            $out['lines'][$oi]['tax'] += Money::fromDb($it['tax_amount']);
            if (in_array($it['kind'], self::QTY_KINDS, true)) {
                $out['lines'][$oi]['qty'] += Qty::fromDb($it['quantity']);
                if ($it['return_item_id'] !== null) {
                    $out['return_lines'][(int) $it['return_item_id']] = ($out['return_lines'][(int) $it['return_item_id']] ?? 0) + Qty::fromDb($it['quantity']);
                }
            }
        }
        return $out;
    }

    /** Total of posted debit notes on the invoice (paise). */
    public function debitNotes(int $invoiceId): int
    {
        return Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(grand_total), 0) FROM sales_adjustment_notes WHERE invoice_id = ? AND note_type = 'debit' AND status = 'posted'", [$invoiceId]));
    }

    /** Posted credit notes on the invoice that no counted refund pays out (settled otherwise), except one. */
    public function unpaidCreditNotes(int $invoiceId, ?int $exceptNoteId = null): int
    {
        $in = "'" . implode("','", self::COUNTED) . "'";
        $sql = "SELECT COALESCE(SUM(n.grand_total), 0) FROM sales_adjustment_notes n WHERE n.invoice_id = ? AND n.note_type = 'credit' AND n.status = 'posted'
            AND NOT EXISTS (SELECT 1 FROM sales_refunds r WHERE r.credit_note_id = n.id AND r.status IN ({$in}))" . ($exceptNoteId !== null ? ' AND n.id <> ?' : '');
        return Money::fromDb($this->db->scalar($sql, $exceptNoteId !== null ? [$invoiceId, $exceptNoteId] : [$invoiceId]));
    }

    /** Refunds already counted against a credit note (paise). */
    public function refundedOnNote(int $noteId, ?int $exceptRefundId = null): int
    {
        $in = "'" . implode("','", self::COUNTED) . "'";
        return Money::fromDb($this->db->scalar("SELECT COALESCE(SUM(total_amount), 0) FROM sales_refunds WHERE credit_note_id = ? AND status IN ({$in})" . ($exceptRefundId !== null ? ' AND id <> ?' : ''),
            $exceptRefundId !== null ? [$noteId, $exceptRefundId] : [$noteId]));
    }

    /**
     * Remaining refundable amount on the basis.
     * @param array<string, mixed> $order @param array<string, mixed> $basis
     * @return array{grand_total: int, debit_notes: int, refunded: int, credit_notes: int, balance: int}
     */
    public function balance(array $order, array $basis, ?int $exceptRefundId = null, ?int $creditNoteId = null): array
    {
        $invoiceId = $basis['invoice'] !== null ? (int) $basis['invoice']['id'] : null;
        $refunded = $this->refunded((int) $order['id'], $invoiceId, $exceptRefundId)['total'];
        $debit = $invoiceId !== null ? $this->debitNotes($invoiceId) : 0;
        $credit = $invoiceId !== null ? $this->unpaidCreditNotes($invoiceId, $creditNoteId) : 0;
        return ['grand_total' => $basis['grand_total'], 'debit_notes' => $debit, 'refunded' => $refunded, 'credit_notes' => $credit,
            'balance' => max(0, $basis['grand_total'] + $debit - $refunded - $credit)];
    }

    /**
     * Value of $q more units of a line after $prev units were already taken: cumulative proportional rounding, so
     * the parts always add up to the line value.
     * @param array<string, mixed> $line @return array{taxable: int, tax: int, amount: int}
     */
    public static function portion(array $line, int $prev, int $q): array
    {
        $qty = max(1, (int) $line['qty']);
        $cum = static fn (int $v, int $x): int => (int) round($v * $x / $qty);
        $taxable = $cum($line['taxable'], $prev + $q) - $cum($line['taxable'], $prev);
        $tax = $cum($line['tax'], $prev + $q) - $cum($line['tax'], $prev);
        return ['taxable' => $taxable, 'tax' => $tax, 'amount' => $taxable + $tax];
    }

    /** Split an amount that includes tax by the line's own tax share. @param array<string, mixed> $line @return array{taxable: int, tax: int, amount: int} */
    public static function splitInclusive(array $line, int $amount): array
    {
        $tax = $line['total'] > 0 ? (int) round($amount * $line['tax'] / $line['total']) : 0;
        return ['taxable' => $amount - $tax, 'tax' => $tax, 'amount' => $amount];
    }

    /** @param array<string, mixed> $r @return array<string, mixed> */
    private function line(array $r, ?int $invoiceItemId): array
    {
        $taxable = Money::fromDb($r['taxable_value']);
        $tax = Money::fromDb($r['tax_amount']);
        return ['order_item_id' => (int) ($r['order_item_id'] ?? $r['id']), 'invoice_item_id' => $invoiceItemId, 'product_id' => $r['product_id'] !== null ? (int) $r['product_id'] : null,
            'line_no' => (int) $r['line_no'], 'description' => trim(($r['sku'] ? $r['sku'] . ' — ' : '') . $r['product_name']), 'qty' => Qty::fromDb($r['quantity']),
            'fulfilled' => Qty::fromDb($r['fulfilled_quantity'] ?? '0'), 'taxable' => $taxable, 'tax' => $tax, 'total' => $taxable + $tax];
    }
}
