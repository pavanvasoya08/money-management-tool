<?php

declare(strict_types=1);

namespace App\Services\Sales\Refunds;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\HttpException;
use App\Services\Export\ReportFields;
use App\Services\Sales\Notes\AdjustmentNoteService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 10B dashboard and the eleven refund / note reports. Every figure is an aggregate over stored refunds, refund
 * payments and notes within the user's refund scope (note registers also need the note view permission and use the
 * note scope). "Refunded" always means CONFIRMED payments — recorded payments are shown separately as awaiting
 * confirmation. Customer names follow the customer_name field rule and payment references the payment_reference
 * rule; bank account numbers never appear (only the account's name and last four digits).
 */
final class RefundReportService
{
    public const MODULE = SalesRefundService::MODULE;
    public const REPORTS = [
        'register' => ['Refund register', 'Every refund request with its order, invoice, return, customer, method, amounts and status.'],
        'customer' => ['Customer-wise refunds', 'Refund requests, requested and confirmed amounts per customer.'],
        'order' => ['Order-wise refunds', 'Per order: invoice value, refunds requested, confirmed and still open.'],
        'return' => ['Return-wise refunds', 'Per return: accepted value and what was refunded against it.'],
        'platform' => ['Platform-wise refunds', 'Refunds per platform or order source.'],
        'method' => ['Payment-method-wise refunds', 'Refund payments per method and status.'],
        'failed' => ['Failed refunds', 'Failed and reversed refund payments with their reasons, for follow-up.'],
        'credit_notes' => ['Credit note register', 'Every credit note with its number, invoice, taxable value and tax.'],
        'debit_notes' => ['Debit note register', 'Every debit note with its number, invoice, reference, taxable value and tax.'],
        'bank' => ['Bank-linked refunds', 'Refund payments made from bank accounts with their bank entries and reconciliation status.'],
        'tax' => ['Tax adjustment report', 'Taxable value and tax (CGST, SGST, IGST, cess) adjusted by refunds and posted notes, per GST registration and rate.'],
    ];
    public const FILTERS = ['from', 'to', 'status', 'customer', 'platform', 'account', 'bank', 'gst', 'partner', 'method'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function normalize(array $in): array
    {
        $today = BusinessDate::today();
        $f = ['from' => BusinessDate::isValid((string) ($in['from'] ?? '')) ? (string) $in['from'] : date('Y-m-d', strtotime($today . ' -89 days')),
            'to' => BusinessDate::isValid((string) ($in['to'] ?? '')) ? (string) $in['to'] : $today];
        if ($f['to'] < $f['from']) {
            [$f['from'], $f['to']] = [$f['to'], $f['from']];
        }
        $f['status'] = isset(SalesRefundService::STATUSES[$in['status'] ?? '']) ? (string) $in['status'] : '';
        foreach (['customer', 'platform', 'account', 'bank', 'gst', 'partner', 'method'] as $k) {
            $v = $in[$k] ?? '';
            $f[$k] = is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0 ? (int) $v : '';
        }
        return $f;
    }

    /** @param array<string, mixed> $f @return array<string, string> */
    public static function query(array $f): array
    {
        return array_filter(array_map(static fn ($v): string => (string) $v, array_intersect_key($f, array_flip(self::FILTERS))), static fn (string $v): bool => $v !== '');
    }

    /** @param array<string, mixed> $user */
    public static function can(array $user, string $action): bool
    {
        return App::gate()->allows($user, self::MODULE . '.' . $action);
    }

    /** WHERE for refunds (alias r): scope + filters, request date in range, drafts excluded. @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public function where(array $user, array $f): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        $w .= " AND r.status <> 'draft' AND r.request_date BETWEEN ? AND ?";
        array_push($p, $f['from'], $f['to']);
        foreach (['status' => 'r.status', 'customer' => 'r.customer_id', 'platform' => 'r.platform_id', 'account' => 'r.seller_account_id', 'gst' => 'r.gst_registration_id',
            'method' => 'r.requested_method_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['bank'] ?? '') !== '') {
            $w .= ' AND r.id IN (SELECT refund_id FROM sales_refund_transactions WHERE bank_account_id = ?)';
            $p[] = $f['bank'];
        }
        if (($f['partner'] ?? '') !== '') {
            $w .= " AND r.gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id = ?)";
            $p[] = $f['partner'];
        }
        return [$w, $p];
    }

    /** WHERE for notes (alias n): note scope + filters, note date in range. @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    private function noteWhere(array $user, array $f, string $type): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, AdjustmentNoteService::MODULE, 'n');
        $w .= " AND n.note_type = ? AND n.status IN ('posted', 'cancelled') AND n.note_date BETWEEN ? AND ?";
        array_push($p, $type, $f['from'], $f['to']);
        foreach (['customer' => 'n.customer_id', 'platform' => 'n.platform_id', 'account' => 'n.seller_account_id', 'gst' => 'n.gst_registration_id'] as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['partner'] ?? '') !== '') {
            $w .= " AND n.gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id = ?)";
            $p[] = $f['partner'];
        }
        return [$w, $p];
    }

    // ================================================================ dashboard

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function dashboard(array $user, array $f): array
    {
        [$w, $p] = $this->where($user, $f);
        $by = [];
        foreach ($this->db->select("SELECT r.status, COUNT(*) AS n, SUM(r.total_amount) AS v FROM sales_refunds r WHERE {$w} GROUP BY r.status", $p) as $row) {
            $by[$row['status']] = ['n' => (int) $row['n'], 'v' => Money::fromDb($row['v'] ?? 0)];
        }
        $n = static fn (array $s): int => array_sum(array_map(static fn (string $k): int => $by[$k]['n'] ?? 0, $s));
        $v = static fn (array $s): int => array_sum(array_map(static fn (string $k): int => $by[$k]['v'] ?? 0, $s));
        $pay = $this->db->first("SELECT COALESCE(SUM(CASE WHEN t.status = 'confirmed' THEN t.amount END), 0) AS confirmed, COALESCE(SUM(CASE WHEN t.status = 'recorded' THEN t.amount END), 0) AS awaiting,
            SUM(CASE WHEN t.status = 'failed' THEN 1 ELSE 0 END) AS failed FROM sales_refund_transactions t JOIN sales_refunds r ON r.id = t.refund_id WHERE {$w}", $p) ?? [];
        $notes = ['credit' => ['n' => 0, 'v' => 0], 'debit' => ['n' => 0, 'v' => 0]];
        if (App::gate()->allows($user, AdjustmentNoteService::MODULE . '.view')) {
            foreach (['credit', 'debit'] as $type) {
                [$nw, $np] = $this->noteWhere($user, $f, $type);
                $row = $this->db->first("SELECT COUNT(*) AS n, COALESCE(SUM(n.grand_total), 0) AS v FROM sales_adjustment_notes n WHERE {$nw} AND n.status = 'posted'", $np);
                $notes[$type] = ['n' => (int) ($row['n'] ?? 0), 'v' => Money::fromDb($row['v'] ?? 0)];
            }
        }
        $src = SalesOrderService::SOURCES;
        $group = function (string $dim, string $join) use ($w, $p): array {
            return $this->db->select("SELECT {$dim} AS name, COUNT(DISTINCT r.id) AS n, SUM(r.total_amount) AS v, SUM(r.confirmed_amount) AS c FROM sales_refunds r {$join}
                WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY {$dim} ORDER BY SUM(r.total_amount) DESC LIMIT 8", $p);
        };
        $byPlatform = $group('COALESCE(pf.name, r.order_source)', 'LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id');
        foreach ($byPlatform as &$row) {
            $row['name'] = $src[$row['name']] ?? $row['name'];
        }
        unset($row);
        $byGst = $group("COALESCE(g.gstin, '—')", 'LEFT JOIN gst_registrations g ON g.id = r.gst_registration_id');
        $byPartner = $group("COALESCE((SELECT GROUP_CONCAT(pa.name, ', ') FROM gst_registration_partner_mappings pm JOIN partners pa ON pa.id = pm.partner_id WHERE pm.gst_registration_id = r.gst_registration_id AND pm.status = 'active'), 'Not mapped')", '');
        $byMethod = $this->db->select("SELECT m.name, COUNT(*) AS n, SUM(CASE WHEN t.status = 'confirmed' THEN t.amount ELSE 0 END) AS c, SUM(CASE WHEN t.status = 'recorded' THEN t.amount ELSE 0 END) AS a,
            SUM(CASE WHEN t.status = 'failed' THEN 1 ELSE 0 END) AS f FROM sales_refund_transactions t JOIN sales_refunds r ON r.id = t.refund_id JOIN sales_refund_methods m ON m.id = t.method_id
            WHERE {$w} GROUP BY m.id, m.name ORDER BY SUM(t.amount) DESC", $p);
        return ['counts' => ['total' => array_sum(array_column($by, 'n')), 'pending_approval' => $n(['requested', 'pending_approval']), 'approved' => $n(['approved']),
                'processing' => $n(['processing']), 'successful' => $n(['refunded']), 'partial' => $n(['partially_refunded']), 'failed' => $n(['failed']), 'reversed' => $n(['reversed']),
                'rejected' => $n(['rejected']), 'cancelled' => $n(['cancelled'])],
            'values' => ['requested' => $v(array_diff(array_keys(SalesRefundService::STATUSES), ['draft', 'rejected', 'cancelled'])), 'refunded' => Money::fromDb($pay['confirmed'] ?? 0),
                'awaiting' => Money::fromDb($pay['awaiting'] ?? 0)],
            'failed_payments' => (int) ($pay['failed'] ?? 0), 'notes' => $notes,
            'by_platform' => $byPlatform, 'by_method' => $byMethod, 'by_partner' => $byPartner, 'by_gst' => $byGst];
    }

    // ================================================================ reports

    /**
     * @param array<string, mixed> $user @param array<string, mixed> $f
     * @return array{title: string, columns: array<string, array<string, mixed>>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>, meta: list<string>, notice: string}
     */
    public function run(array $user, string $key, array $f): array
    {
        if (!isset(self::REPORTS[$key])) {
            throw new HttpException(404, 'Report not found.');
        }
        if (!self::can($user, 'view_reports')) {
            throw new HttpException(403, 'You are not allowed to view refund reports.');
        }
        if (in_array($key, ['credit_notes', 'debit_notes'], true) && !App::gate()->allows($user, AdjustmentNoteService::MODULE . '.view')) {
            throw new HttpException(403, 'You are not allowed to view credit and debit notes.');
        }
        $m = static fn (mixed $v): int => Money::fromDb($v ?? 0);
        $money = static fn (string $l): array => ['label' => $l, 'type' => 'money'];
        $num = static fn (string $l): array => ['label' => $l, 'type' => 'number'];
        $cust = ['label' => 'Customer', 'field' => [self::MODULE, 'customer_name']];
        $ref = ['label' => 'Reference', 'field' => [self::MODULE, 'payment_reference']];
        $st = SalesRefundService::STATUSES;
        $src = SalesOrderService::SOURCES;
        $out = ['title' => self::REPORTS[$key][0], 'totals' => null, 'notice' => ''];
        [$w, $p] = $this->where($user, $f);
        $sumCols = static function (array $rows, array $cols): array {
            $t = [];
            foreach ($cols as $c) {
                $t[$c] = array_sum(array_column($rows, $c));
            }
            return $t;
        };
        switch ($key) {
            case 'register':
                $rows = $this->db->select("SELECT r.*, o.order_number, i.invoice_number, rt.return_no, COALESCE(c.business_name, c.name) AS customer, pf.name AS platform, m.name AS method
                    FROM sales_refunds r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_invoices i ON i.id = r.invoice_id LEFT JOIN sales_returns rt ON rt.id = r.return_id
                    LEFT JOIN sales_customers c ON c.id = r.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id JOIN sales_refund_methods m ON m.id = r.requested_method_id
                    WHERE {$w} ORDER BY r.request_date DESC, r.id DESC LIMIT 5000", $p);
                $out['columns'] = ['refund' => ['label' => 'Refund'], 'date' => ['label' => 'Requested', 'type' => 'date'], 'type' => ['label' => 'Type'], 'order' => ['label' => 'Order'],
                    'invoice' => ['label' => 'Invoice'], 'return' => ['label' => 'Return'], 'customer' => $cust, 'platform' => ['label' => 'Platform / source'], 'method' => ['label' => 'Requested method'],
                    'taxable' => $money('Taxable'), 'tax' => $money('Tax'), 'shipping' => $money('Shipping'), 'total' => $money('Total'), 'refunded' => $money('Confirmed refunded'), 'status' => ['label' => 'Status']];
                $out['rows'] = array_map(static fn (array $r): array => ['refund' => $r['refund_no'], 'date' => $r['request_date'], 'type' => SalesRefundService::TYPES[$r['refund_type']], 'order' => $r['order_number'],
                    'invoice' => $r['invoice_number'], 'return' => $r['return_no'], 'customer' => $r['customer'], 'platform' => $r['platform'] ?? ($src[$r['order_source']] ?? $r['order_source']), 'method' => $r['method'],
                    'taxable' => $m($r['taxable_amount']), 'tax' => $m($r['tax_amount']), 'shipping' => $m($r['shipping_amount']), 'total' => $m($r['total_amount']), 'refunded' => $m($r['confirmed_amount']),
                    'status' => $st[$r['status']], '_links' => ['refund' => route('sales.refunds.show', ['id' => $r['id']])]], $rows);
                $out['totals'] = ['refund' => count($rows) . ' refunds'] + $sumCols($out['rows'], ['taxable', 'tax', 'shipping', 'total', 'refunded']);
                $out['notice'] = 'Confirmed refunded = payments verified by an authorised user (bank-paid ones only after their bank entry was posted). Rejected and cancelled requests are listed but not refunds.';
                break;
            case 'customer':
            case 'platform':
                $dim = $key === 'customer' ? ['r.customer_id', 'MAX(COALESCE(c.business_name, c.name))', 'MAX(c.customer_code)', 'LEFT JOIN sales_customers c ON c.id = r.customer_id']
                    : ['COALESCE(pf.name, r.order_source)', 'MAX(COALESCE(pf.name, r.order_source))', "''", 'LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id'];
                $rows = $this->db->select("SELECT {$dim[0]} AS k, {$dim[1]} AS name, {$dim[2]} AS code, COUNT(*) AS n, SUM(r.total_amount) AS v, SUM(r.confirmed_amount) AS c, SUM(r.tax_amount) AS t,
                        SUM(CASE WHEN r.status = 'failed' THEN 1 ELSE 0 END) AS f FROM sales_refunds r {$dim[3]} WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY {$dim[0]} ORDER BY SUM(r.total_amount) DESC", $p);
                $out['columns'] = ($key === 'customer' ? ['code' => ['label' => 'Customer code'], 'name' => $cust] : ['name' => ['label' => 'Platform / source']])
                    + ['refunds' => $num('Refunds'), 'requested' => $money('Requested'), 'tax' => $money('Of which tax'), 'refunded' => $money('Confirmed refunded'), 'open' => $money('Not yet refunded'), 'failed' => $num('Failed')];
                $out['rows'] = array_map(static fn (array $r): array => ['code' => $r['code'], 'name' => $key === 'platform' ? ($src[$r['name']] ?? $r['name']) : $r['name'], 'refunds' => (int) $r['n'],
                    'requested' => $m($r['v']), 'tax' => $m($r['t']), 'refunded' => $m($r['c']), 'open' => max(0, $m($r['v']) - $m($r['c'])), 'failed' => (int) $r['f']], $rows);
                $out['totals'] = ['name' => 'Total'] + $sumCols($out['rows'], ['refunds', 'requested', 'tax', 'refunded', 'open']);
                break;
            case 'order':
                $rows = $this->db->select("SELECT o.id, o.order_number, o.order_date, o.grand_total, o.payment_status, COALESCE(c.business_name, c.name) AS customer, COUNT(*) AS n, SUM(r.total_amount) AS v,
                        SUM(r.confirmed_amount) AS cf FROM sales_refunds r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = o.customer_id
                    WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY o.id, o.order_number, o.order_date, o.grand_total, o.payment_status, c.business_name, c.name ORDER BY o.order_date DESC LIMIT 5000", $p);
                $out['columns'] = ['order' => ['label' => 'Order'], 'date' => ['label' => 'Order date', 'type' => 'date'], 'customer' => $cust, 'value' => $money('Order value'), 'refunds' => $num('Refunds'),
                    'requested' => $money('Requested'), 'refunded' => $money('Confirmed refunded'), 'payment' => ['label' => 'Payment status']];
                $out['rows'] = array_map(static fn (array $r): array => ['order' => $r['order_number'], 'date' => $r['order_date'], 'customer' => $r['customer'], 'value' => $m($r['grand_total']), 'refunds' => (int) $r['n'],
                    'requested' => $m($r['v']), 'refunded' => $m($r['cf']), 'payment' => ucfirst(str_replace('_', ' ', (string) $r['payment_status'])), '_links' => ['order' => route('sales.orders.show', ['id' => $r['id']])]], $rows);
                $out['totals'] = ['order' => count($rows) . ' orders'] + $sumCols($out['rows'], ['value', 'requested', 'refunded']);
                break;
            case 'return':
                $rows = $this->db->select("SELECT rt.id, rt.return_no, rt.status AS return_status, o.order_number, COALESCE(c.business_name, c.name) AS customer,
                        (SELECT SUM(CASE WHEN x.quantity > 0 THEN x.line_value * 1.0 * x.accepted_quantity / x.quantity ELSE 0 END) FROM sales_return_items x WHERE x.return_id = rt.id) AS accepted_value,
                        (SELECT SUM(x.accepted_quantity) FROM sales_return_items x WHERE x.return_id = rt.id) AS aq,
                        (SELECT SUM(ri.quantity) FROM sales_refund_items ri WHERE ri.refund_id IN (SELECT id FROM sales_refunds r2 WHERE r2.return_id = rt.id AND r2.status NOT IN ('draft', 'rejected', 'cancelled')) AND ri.kind = 'returned_goods') AS rq,
                        COUNT(*) AS n, SUM(r.total_amount) AS v, SUM(r.confirmed_amount) AS cf
                    FROM sales_refunds r JOIN sales_returns rt ON rt.id = r.return_id JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id
                    WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY rt.id, rt.return_no, rt.status, o.order_number, c.business_name, c.name ORDER BY rt.id DESC LIMIT 5000", $p);
                $out['columns'] = ['return' => ['label' => 'Return'], 'order' => ['label' => 'Order'], 'customer' => $cust, 'status' => ['label' => 'Return status'], 'accepted' => $num('Accepted qty'),
                    'refunded_qty' => $num('Refunded qty'), 'accepted_value' => $money('Accepted value (est.)'), 'requested' => $money('Refund requested'), 'refunded' => $money('Confirmed refunded')];
                $out['rows'] = array_map(static fn (array $r): array => ['return' => $r['return_no'], 'order' => $r['order_number'], 'customer' => $r['customer'],
                    'status' => \App\Services\Sales\Returns\SalesReturnService::STATUSES[$r['return_status']] ?? $r['return_status'], 'accepted' => Qty::format(Qty::fromDb($r['aq'] ?? 0)),
                    'refunded_qty' => Qty::format(Qty::fromDb($r['rq'] ?? 0)), 'accepted_value' => (int) round((float) ($r['accepted_value'] ?? 0) * 100), 'requested' => $m($r['v']), 'refunded' => $m($r['cf']),
                    '_links' => ['return' => route('sales.returns.show', ['id' => $r['id']])]], $rows);
                $out['totals'] = ['return' => count($rows) . ' returns'] + $sumCols($out['rows'], ['accepted_value', 'requested', 'refunded']);
                $out['notice'] = 'Only returns with refund requests. Accepted value is estimated from the return lines; refunds are computed from the invoice lines.';
                break;
            case 'method':
            case 'failed':
            case 'bank':
                $cond = ['method' => '', 'failed' => " AND t.status IN ('failed', 'reversed')", 'bank' => ' AND t.bank_account_id IS NOT NULL'][$key];
                $rows = $this->db->select("SELECT t.*, r.id AS rid, r.refund_no, o.order_number, COALESCE(c.business_name, c.name) AS customer, mm.name AS method, ba.display_name AS bank, ba.account_number_last4,
                        bt.transaction_no AS bank_no, bt.status AS bank_status,
                        (SELECT COUNT(*) FROM bank_reconciliation_matches bm WHERE bm.bank_transaction_id = t.bank_transaction_id AND bm.status = 'active') AS reconciled
                    FROM sales_refund_transactions t JOIN sales_refunds r ON r.id = t.refund_id JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_customers c ON c.id = r.customer_id
                    JOIN sales_refund_methods mm ON mm.id = t.method_id LEFT JOIN bank_accounts ba ON ba.id = t.bank_account_id LEFT JOIN bank_transactions bt ON bt.id = t.bank_transaction_id
                    WHERE {$w}{$cond} ORDER BY t.transaction_date DESC, t.id DESC LIMIT 5000", $p);
                if ($key === 'method') {
                    $agg = [];
                    foreach ($rows as $r) {
                        $k = $r['method'] . '|' . $r['status'];
                        $agg[$k] ??= ['method' => $r['method'], 'status' => RefundPaymentService::STATUSES[$r['status']], 'payments' => 0, 'amount' => 0];
                        $agg[$k]['payments']++;
                        $agg[$k]['amount'] += $m($r['amount']);
                    }
                    $out['columns'] = ['method' => ['label' => 'Method'], 'status' => ['label' => 'Payment status'], 'payments' => $num('Payments'), 'amount' => $money('Amount')];
                    $out['rows'] = array_values($agg);
                    $out['notice'] = 'Only "Confirmed" amounts were verified as refunded. "Recorded" payments still wait for confirmation.';
                    break;
                }
                $out['columns'] = ['payment' => ['label' => 'Payment'], 'date' => ['label' => 'Date', 'type' => 'date'], 'refund' => ['label' => 'Refund'], 'order' => ['label' => 'Order'], 'customer' => $cust,
                    'method' => ['label' => 'Method'], 'amount' => $money('Amount'), 'status' => ['label' => 'Status'], 'reference' => $ref]
                    + ($key === 'failed' ? ['reason' => ['label' => 'Reason']] : ['bank' => ['label' => 'Bank account'], 'bank_entry' => ['label' => 'Bank entry'], 'bank_status' => ['label' => 'Bank status'], 'reconciled' => ['label' => 'Reconciled']]);
                $out['rows'] = array_map(static fn (array $r): array => ['payment' => $r['transaction_no'], 'date' => $r['transaction_date'], 'refund' => $r['refund_no'], 'order' => $r['order_number'],
                    'customer' => $r['customer'], 'method' => $r['method'], 'amount' => $m($r['amount']), 'status' => RefundPaymentService::STATUSES[$r['status']], 'reference' => $r['reference'] ?? $r['external_transaction_id'],
                    'reason' => $r['failure_reason'] ?? $r['reversal_reason'], 'bank' => $r['bank'] !== null ? $r['bank'] . ' ••' . $r['account_number_last4'] : null, 'bank_entry' => $r['bank_no'],
                    'bank_status' => $r['bank_status'] !== null ? ucfirst(str_replace('_', ' ', $r['bank_status'])) : null, 'reconciled' => (int) $r['reconciled'] > 0 ? 'Yes' : 'No',
                    '_links' => ['refund' => route('sales.refunds.show', ['id' => $r['rid']])]], $rows);
                $out['totals'] = ['payment' => count($rows) . ' payments', 'amount' => array_sum(array_column($out['rows'], 'amount'))];
                $out['notice'] = $key === 'failed' ? 'Failed payments are retried by recording a new payment on the refund. Reversed payments were confirmed earlier and later bounced or were taken back.'
                    : 'Each bank-paid refund is a Phase 5 bank withdrawal; "Reconciled" shows whether that entry is matched to a statement line.';
                break;
            case 'credit_notes':
            case 'debit_notes':
                $type = $key === 'credit_notes' ? 'credit' : 'debit';
                [$nw, $np] = $this->noteWhere($user, $f, $type);
                $rows = $this->db->select("SELECT n.*, i.invoice_number, o.order_number, COALESCE(c.business_name, c.name) AS customer, g.gstin, rt.return_no
                    FROM sales_adjustment_notes n JOIN sales_invoices i ON i.id = n.invoice_id JOIN sales_orders o ON o.id = n.order_id LEFT JOIN sales_customers c ON c.id = n.customer_id
                    JOIN gst_registrations g ON g.id = n.gst_registration_id LEFT JOIN sales_returns rt ON rt.id = n.return_id WHERE {$nw} ORDER BY n.note_date DESC, n.id DESC LIMIT 5000", $np);
                $out['columns'] = ['number' => ['label' => 'Note No.'], 'date' => ['label' => 'Date', 'type' => 'date'], 'gstin' => ['label' => 'GSTIN'], 'invoice' => ['label' => 'Original invoice'],
                    'order' => ['label' => 'Order'], 'customer' => ['label' => 'Customer', 'field' => [AdjustmentNoteService::MODULE, 'customer_name']], 'reason' => ['label' => 'Reason']]
                    + ($type === 'debit' ? ['reference' => ['label' => 'Adjustment reference']] : ['return' => ['label' => 'Return']])
                    + ['taxable' => $money('Taxable'), 'cgst' => $money('CGST'), 'sgst' => $money('SGST'), 'igst' => $money('IGST'), 'cess' => $money('Cess'), 'other' => $money('Charges'), 'total' => $money('Total'),
                        'status' => ['label' => 'Status']];
                $out['rows'] = array_map(static fn (array $r): array => ['number' => $r['note_number'], 'date' => $r['note_date'], 'gstin' => $r['gstin'], 'invoice' => $r['invoice_number'], 'order' => $r['order_number'],
                    'customer' => $r['customer'], 'reason' => AdjustmentNoteService::REASONS[$type][$r['reason_type']] ?? $r['reason_type'], 'reference' => $r['adjustment_reference'], 'return' => $r['return_no'],
                    'taxable' => $m($r['taxable_total']), 'cgst' => $m($r['cgst_total']), 'sgst' => $m($r['sgst_total']), 'igst' => $m($r['igst_total']), 'cess' => $m($r['cess_total']), 'other' => $m($r['other_amount']),
                    'total' => $m($r['grand_total']), 'status' => $r['status'] === 'cancelled' ? 'Cancelled' : 'Posted', '_links' => ['number' => route('sales.notes.show', ['id' => $r['id']])]], $rows);
                $posted = array_values(array_filter($out['rows'], static fn (array $r): bool => $r['status'] === 'Posted'));
                $out['totals'] = ['number' => count($posted) . ' posted'] + $sumCols($posted, ['taxable', 'cgst', 'sgst', 'igst', 'cess', 'other', 'total']);
                $out['notice'] = 'Posted and cancelled notes (cancelled numbers stay used and are not in the totals). Figures come from the notes; GST returns are not prepared in this phase.';
                break;
            case 'tax':
                $rows = [];
                $refundTax = $this->db->select("SELECT g.gstin, ii.tax_rate, SUM(ri.taxable_amount) AS taxable, SUM(ri.tax_amount) AS tax FROM sales_refund_items ri JOIN sales_refunds r ON r.id = ri.refund_id
                    LEFT JOIN sales_invoice_items ii ON ii.id = ri.invoice_item_id LEFT JOIN sales_order_items oi ON oi.id = ri.order_item_id LEFT JOIN gst_registrations g ON g.id = r.gst_registration_id
                    WHERE {$w} AND r.status IN ('partially_refunded', 'refunded') AND ri.kind <> 'shipping' GROUP BY g.gstin, ii.tax_rate ORDER BY g.gstin, ii.tax_rate", $p);
                foreach ($refundTax as $r) {
                    $rows[] = ['source' => 'Refunds (confirmed, whole requests)', 'gstin' => $r['gstin'], 'rate' => $r['tax_rate'] !== null ? rtrim(rtrim((string) $r['tax_rate'], '0'), '.') . '%' : 'Order basis',
                        'taxable' => $m($r['taxable']), 'cgst' => null, 'sgst' => null, 'igst' => null, 'cess' => null, 'tax' => $m($r['tax'])];
                }
                if (App::gate()->allows($user, AdjustmentNoteService::MODULE . '.view')) {
                    foreach (['credit' => -1, 'debit' => 1] as $type => $sign) {
                        [$nw, $np] = $this->noteWhere($user, $f, $type);
                        $agg = [];
                        foreach ($this->db->select("SELECT g.gstin, i.tax_rate, SUM(i.taxable_value) AS taxable FROM sales_adjustment_note_items i JOIN sales_adjustment_notes n ON n.id = i.note_id
                            JOIN gst_registrations g ON g.id = n.gst_registration_id WHERE {$nw} AND n.status = 'posted' AND i.line_kind <> 'charge' GROUP BY g.gstin, i.tax_rate", $np) as $r) {
                            $agg[$r['gstin'] . '|' . $r['tax_rate']] = ['gstin' => $r['gstin'], 'rate' => $r['tax_rate'], 'taxable' => $m($r['taxable']), 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0];
                        }
                        foreach ($this->db->select("SELECT g.gstin, i.tax_rate, t.tax_type, SUM(t.amount) AS amount FROM sales_adjustment_note_taxes t JOIN sales_adjustment_note_items i ON i.id = t.item_id
                            JOIN sales_adjustment_notes n ON n.id = i.note_id JOIN gst_registrations g ON g.id = n.gst_registration_id WHERE {$nw} AND n.status = 'posted' GROUP BY g.gstin, i.tax_rate, t.tax_type", $np) as $r) {
                            $k = $r['gstin'] . '|' . $r['tax_rate'];
                            $agg[$k] ??= ['gstin' => $r['gstin'], 'rate' => $r['tax_rate'], 'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0];
                            $agg[$k][$r['tax_type']] += $m($r['amount']);
                        }
                        foreach ($agg as $r) {
                            $rows[] = ['source' => $type === 'credit' ? 'Credit notes (reduce tax)' : 'Debit notes (add tax)', 'gstin' => $r['gstin'], 'rate' => rtrim(rtrim((string) $r['rate'], '0'), '.') . '%',
                                'taxable' => $sign * $r['taxable'], 'cgst' => $sign * $r['cgst'], 'sgst' => $sign * $r['sgst'], 'igst' => $sign * $r['igst'], 'cess' => $sign * $r['cess'],
                                'tax' => $sign * ($r['cgst'] + $r['sgst'] + $r['igst'] + $r['cess'])];
                        }
                    }
                }
                $out['columns'] = ['source' => ['label' => 'Source'], 'gstin' => ['label' => 'GSTIN'], 'rate' => ['label' => 'Rate'], 'taxable' => $money('Taxable value'), 'cgst' => $money('CGST'),
                    'sgst' => $money('SGST'), 'igst' => $money('IGST'), 'cess' => $money('Cess'), 'tax' => $money('Total tax')];
                $out['rows'] = $rows;
                $out['notice'] = 'Tax inside refunds (from the invoice lines) is shown for information: the tax document is the credit note. Credit notes reduce and debit notes add tax, each from the invoice snapshot. Not a GST return (Phase 13).';
                break;
        }
        $out['meta'] = [BusinessDate::format($f['from']) . ' – ' . BusinessDate::format($f['to']), 'generated ' . BusinessDate::format(BusinessDate::today()) . ' by ' . ($user['name'] ?? 'user')];
        return ReportFields::apply($user, $out);
    }
}
