<?php

declare(strict_types=1);

namespace App\Services\Sales\Returns;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\HttpException;
use App\Services\Export\ReportFields;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 10A dashboard and reports. Every figure is an aggregate query over the stored returns, return lines,
 * receipts and inspections, within the user's return scope; values need view_values, customer names follow the
 * customer_name field rule, and contact details are never part of a report. Return values are estimates of the
 * goods' value — not refunds.
 */
final class SalesReturnReportService
{
    public const MODULE = SalesReturnService::MODULE;
    public const REPORTS = [
        'register' => ['Return register', 'Every return request with its order, invoice, customer, channel, reason, status and quantities.'],
        'product' => ['Product-wise returns', 'Requested, received, accepted, rejected, damaged and restocked quantities per product.'],
        'platform' => ['Platform-wise returns', 'Returns per platform or order source with their share of all returned quantity.'],
        'customer' => ['Customer-wise returns', 'Returns and returned quantities per customer.'],
        'reasons' => ['Return reasons analysis', 'Returns and quantities per reason, with who was responsible.'],
        'damaged' => ['Damaged and defective products', 'Inspected goods that were damaged, defective, missing parts, non-resellable, need repair or further inspection.'],
        'warehouse' => ['Warehouse-wise returned stock', 'Inspected returned goods per warehouse and outcome, with where they went in stock.'],
        'acceptance' => ['Accepted vs rejected quantities', 'Received, accepted and rejected quantities and the acceptance rate per product.'],
    ];
    public const FILTERS = ['from', 'to', 'status', 'customer', 'product', 'platform', 'account', 'warehouse', 'partner', 'gst', 'source'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function normalize(array $in): array
    {
        $f = [];
        $today = BusinessDate::today();
        $f['from'] = BusinessDate::isValid((string) ($in['from'] ?? '')) ? (string) $in['from'] : date('Y-m-d', strtotime($today . ' -89 days'));
        $f['to'] = BusinessDate::isValid((string) ($in['to'] ?? '')) ? (string) $in['to'] : $today;
        if ($f['to'] < $f['from']) {
            [$f['from'], $f['to']] = [$f['to'], $f['from']];
        }
        $f['status'] = isset(SalesReturnService::STATUSES[$in['status'] ?? '']) ? (string) $in['status'] : '';
        $f['source'] = isset(\App\Services\Sales\SalesOrderService::SOURCES[$in['source'] ?? '']) ? (string) $in['source'] : '';
        foreach (['customer', 'product', 'platform', 'account', 'warehouse', 'partner', 'gst'] as $k) {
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

    public static function can(array $user, string $action): bool
    {
        return App::gate()->allows($user, self::MODULE . '.' . $action);
    }

    /**
     * WHERE for returns (alias r) — scope + filters. With $itemAlias, the product filter is applied to the lines too.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>}
     */
    public function where(array $user, array $f, ?string $itemAlias = null): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'r');
        $w .= ' AND r.status <> ? AND r.request_date BETWEEN ? AND ?';
        array_push($p, 'draft', $f['from'], $f['to']);
        $map = ['status' => 'r.status', 'customer' => 'r.customer_id', 'platform' => 'r.platform_id', 'account' => 'r.seller_account_id', 'warehouse' => 'r.warehouse_id',
            'gst' => 'r.gst_registration_id', 'source' => 'r.order_source'];
        foreach ($map as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if (($f['partner'] ?? '') !== '') {
            $w .= " AND r.gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id = ?)";
            $p[] = $f['partner'];
        }
        if (($f['product'] ?? '') !== '') {
            if ($itemAlias !== null) {
                $w .= " AND {$itemAlias}.product_id = ?";
            } else {
                $w .= ' AND EXISTS (SELECT 1 FROM sales_return_items px WHERE px.return_id = r.id AND px.product_id = ?)';
            }
            $p[] = $f['product'];
        }
        return [$w, $p];
    }

    // ================================================================ dashboard

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function dashboard(array $user, array $f): array
    {
        [$w, $p] = $this->where($user, $f);
        $by = [];
        foreach ($this->db->select("SELECT r.status, COUNT(*) AS n, SUM(r.return_value) AS v FROM sales_returns r WHERE {$w} GROUP BY r.status", $p) as $row) {
            $by[$row['status']] = ['n' => (int) $row['n'], 'v' => Money::fromDb($row['v'] ?? 0)];
        }
        $n = static fn (array $s): int => array_sum(array_map(static fn (string $k): int => $by[$k]['n'] ?? 0, $s));
        $counts = ['total' => array_sum(array_column($by, 'n')), 'pending_approval' => $n(['requested', 'pending_approval']), 'approved' => $n(['approved']),
            'pickup_pending' => $n(['approved', 'pickup_scheduled']), 'in_transit' => $n(['in_transit']), 'received' => $n(['received', 'under_inspection', 'accepted', 'partially_accepted', 'rejected_after_inspection', 'completed']),
            'inspection_pending' => $n(['received', 'under_inspection']), 'accepted' => $n(['accepted', 'partially_accepted']), 'rejected' => $n(['rejected', 'rejected_after_inspection']),
            'completed' => $n(['completed']), 'cancelled' => $n(['cancelled'])];
        [$wi, $pi] = $this->where($user, $f, 'ri');
        $q = $this->db->first("SELECT SUM(ri.quantity) AS q, SUM(ri.received_quantity) AS rcv, SUM(ri.accepted_quantity) AS a, SUM(ri.rejected_quantity) AS x, SUM(ri.damaged_quantity) AS d,
                SUM(ri.restocked_quantity) AS s, SUM(ri.line_value) AS v, SUM(CASE WHEN ri.quantity > 0 THEN ri.line_value * 1.0 * ri.accepted_quantity / ri.quantity ELSE 0 END) AS av
            FROM sales_return_items ri JOIN sales_returns r ON r.id = ri.return_id WHERE {$wi} AND r.status NOT IN ('rejected', 'cancelled')", $pi) ?? [];
        $qty = array_map(static fn ($v): int => Qty::fromDb($v ?? 0), ['requested' => $q['q'] ?? 0, 'received' => $q['rcv'] ?? 0, 'accepted' => $q['a'] ?? 0, 'rejected' => $q['x'] ?? 0,
            'damaged' => $q['d'] ?? 0, 'restocked' => $q['s'] ?? 0]);
        $values = self::can($user, 'view_values') ? ['requested' => Money::fromDb($q['v'] ?? 0), 'accepted' => (int) round((float) ($q['av'] ?? 0) * 100)] : null;
        $top = fn (string $sql, array $params): array => $this->db->select($sql, $params);
        $byProduct = $top("SELECT ri.product_id, MAX(ri.product_name) AS name, MAX(ri.sku) AS sku, SUM(ri.quantity) AS q, SUM(ri.accepted_quantity) AS a, COUNT(DISTINCT r.id) AS n
            FROM sales_return_items ri JOIN sales_returns r ON r.id = ri.return_id WHERE {$wi} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY ri.product_id ORDER BY SUM(ri.quantity) DESC LIMIT 8", $pi);
        $byPlatform = $top("SELECT COALESCE(pf.name, r.order_source) AS name, SUM(ri.quantity) AS q, SUM(ri.accepted_quantity) AS a, COUNT(DISTINCT r.id) AS n FROM sales_return_items ri
            JOIN sales_returns r ON r.id = ri.return_id LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id WHERE {$wi} AND r.status NOT IN ('rejected', 'cancelled')
            GROUP BY COALESCE(pf.name, r.order_source) ORDER BY SUM(ri.quantity) DESC LIMIT 8", $pi);
        $byReason = $top("SELECT rr.name, rr.responsibility, COUNT(*) AS n, SUM((SELECT SUM(x.quantity) FROM sales_return_items x WHERE x.return_id = r.id)) AS q
            FROM sales_returns r JOIN sales_return_reasons rr ON rr.id = r.reason_id WHERE {$w} AND r.status <> 'cancelled' GROUP BY rr.id, rr.name, rr.responsibility ORDER BY COUNT(*) DESC, rr.name", $p);
        $src = \App\Services\Sales\SalesOrderService::SOURCES;
        foreach ($byPlatform as &$r) {
            $r['name'] = $src[$r['name']] ?? $r['name'];
        }
        unset($r);
        return ['counts' => $counts, 'qty' => $qty, 'values' => $values, 'by_product' => $byProduct, 'by_platform' => $byPlatform, 'by_reason' => $byReason,
            'restock_pending' => (int) $this->db->scalar("SELECT COUNT(*) FROM sales_return_inspections ins JOIN sales_returns r ON r.id = ins.return_id WHERE {$w} AND ins.status = 'completed'
                AND ins.restock_status IN ('none', 'pending_approval', 'rejected') AND EXISTS (SELECT 1 FROM sales_return_inspection_items ii WHERE ii.inspection_id = ins.id AND ii.outcome = 'sellable' AND ii.quantity > ii.restocked_quantity)", $p)];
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
            throw new HttpException(403, 'You are not allowed to view return reports.');
        }
        $q = static fn (mixed $v): string => Qty::format(Qty::fromDb($v ?? 0));
        $pct = static fn (int $a, int $b): string => $b > 0 ? number_format($a * 100 / $b, 1) . '%' : '—';
        $cust = ['label' => 'Customer', 'field' => [self::MODULE, 'customer_name']];
        $num = static fn (string $l): array => ['label' => $l, 'type' => 'number'];
        $money = static fn (string $l): array => ['label' => $l, 'type' => 'money', 'values' => true];
        $statuses = SalesReturnService::STATUSES;
        $out = ['title' => self::REPORTS[$key][0], 'totals' => null, 'notice' => ''];
        switch ($key) {
            case 'register':
                [$w, $p] = $this->where($user, $f);
                $rows = $this->db->select("SELECT r.*, o.order_number, i.invoice_number, COALESCE(c.business_name, c.name) AS customer, c.customer_code, pf.name AS platform, sa.name AS account, w.code AS wh,
                        rr.name AS reason, (SELECT SUM(x.quantity) FROM sales_return_items x WHERE x.return_id = r.id) AS q, (SELECT SUM(x.received_quantity) FROM sales_return_items x WHERE x.return_id = r.id) AS rcv,
                        (SELECT SUM(x.accepted_quantity) FROM sales_return_items x WHERE x.return_id = r.id) AS a, (SELECT SUM(x.rejected_quantity) FROM sales_return_items x WHERE x.return_id = r.id) AS x
                    FROM sales_returns r JOIN sales_orders o ON o.id = r.order_id LEFT JOIN sales_invoices i ON i.id = r.invoice_id LEFT JOIN sales_customers c ON c.id = r.customer_id
                    LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id LEFT JOIN ecommerce_seller_accounts sa ON sa.id = r.seller_account_id LEFT JOIN warehouses w ON w.id = r.warehouse_id
                    JOIN sales_return_reasons rr ON rr.id = r.reason_id WHERE {$w} ORDER BY r.request_date DESC, r.id DESC LIMIT 5000", $p);
                $out['columns'] = ['return' => ['label' => 'Return'], 'date' => ['label' => 'Requested', 'type' => 'date'], 'order' => ['label' => 'Order'], 'invoice' => ['label' => 'Invoice'],
                    'code' => ['label' => 'Customer code'], 'customer' => $cust, 'channel' => ['label' => 'Platform / account'], 'warehouse' => ['label' => 'Warehouse'], 'reason' => ['label' => 'Reason'],
                    'status' => ['label' => 'Status'], 'qty' => $num('Requested'), 'received' => $num('Received'), 'accepted' => $num('Accepted'), 'rejected' => $num('Rejected'), 'value' => $money('Est. value')];
                $out['rows'] = array_map(static fn (array $r): array => ['return' => $r['return_no'], 'date' => $r['request_date'], 'order' => $r['order_number'], 'invoice' => $r['invoice_number'],
                    'code' => $r['customer_code'], 'customer' => $r['customer'], 'channel' => trim(($r['platform'] ?? \App\Services\Sales\SalesOrderService::SOURCES[$r['order_source']] ?? $r['order_source']) . ($r['account'] ? ' / ' . $r['account'] : '')),
                    'warehouse' => $r['wh'], 'reason' => $r['reason'], 'status' => $statuses[$r['status']], 'qty' => $q($r['q']), 'received' => $q($r['rcv']), 'accepted' => $q($r['a']),
                    'rejected' => $q($r['x']), 'value' => Money::fromDb($r['return_value']), '_links' => ['return' => route('sales.returns.show', ['id' => $r['id']])]], $rows);
                $out['totals'] = ['return' => count($rows) . ' returns', 'value' => array_sum(array_column($out['rows'], 'value'))];
                $out['notice'] = 'Requested quantities and estimated values of the goods (from the invoice, or the order when not invoiced). Not refunds — refunds and credit notes are Phase 10B.';
                break;
            case 'product':
            case 'acceptance':
                [$w, $p] = $this->where($user, $f, 'ri');
                $rows = $this->db->select("SELECT ri.product_id, MAX(ri.product_name) AS name, MAX(ri.sku) AS sku, COUNT(DISTINCT r.id) AS n, SUM(ri.quantity) AS q, SUM(ri.received_quantity) AS rcv,
                        SUM(ri.accepted_quantity) AS a, SUM(ri.rejected_quantity) AS x, SUM(ri.damaged_quantity) AS d, SUM(ri.restocked_quantity) AS s, SUM(ri.line_value) AS v
                    FROM sales_return_items ri JOIN sales_returns r ON r.id = ri.return_id WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY ri.product_id ORDER BY SUM(ri.quantity) DESC", $p);
                if ($key === 'product') {
                    $out['columns'] = ['name' => ['label' => 'Product'], 'sku' => ['label' => 'SKU'], 'returns' => $num('Returns'), 'qty' => $num('Requested'), 'received' => $num('Received'),
                        'accepted' => $num('Accepted'), 'rejected' => $num('Rejected'), 'damaged' => $num('Damaged / defective'), 'restocked' => $num('Restocked'), 'value' => $money('Est. value')];
                    $out['rows'] = array_map(static fn (array $r): array => ['name' => $r['name'], 'sku' => $r['sku'], 'returns' => (int) $r['n'], 'qty' => $q($r['q']), 'received' => $q($r['rcv']),
                        'accepted' => $q($r['a']), 'rejected' => $q($r['x']), 'damaged' => $q($r['d']), 'restocked' => $q($r['s']), 'value' => Money::fromDb($r['v'])], $rows);
                } else {
                    $out['columns'] = ['name' => ['label' => 'Product'], 'sku' => ['label' => 'SKU'], 'received' => $num('Received'), 'accepted' => $num('Accepted'), 'rejected' => $num('Rejected'),
                        'rate' => ['label' => 'Acceptance rate', 'type' => 'number'], 'pending' => $num('Received, not inspected')];
                    $inspected = [];
                    foreach ($this->db->select("SELECT ri.product_id, SUM(ii.quantity) AS q FROM sales_return_inspection_items ii JOIN sales_return_inspections ins ON ins.id = ii.inspection_id
                        JOIN sales_return_items ri ON ri.id = ii.return_item_id JOIN sales_returns r ON r.id = ri.return_id WHERE {$w} AND ins.status = 'completed' GROUP BY ri.product_id", $p) as $x) {
                        $inspected[(int) $x['product_id']] = Qty::fromDb($x['q']);
                    }
                    $out['rows'] = array_map(static fn (array $r): array => ['name' => $r['name'], 'sku' => $r['sku'], 'received' => $q($r['rcv']), 'accepted' => $q($r['a']), 'rejected' => $q($r['x']),
                        'rate' => $pct(Qty::fromDb($r['a']), Qty::fromDb($r['a']) + Qty::fromDb($r['x'])), 'pending' => Qty::format(max(0, Qty::fromDb($r['rcv']) - ($inspected[(int) $r['product_id']] ?? 0)))], $rows);
                    $out['notice'] = 'Acceptance rate = accepted ÷ (accepted + rejected) of inspected goods.';
                }
                break;
            case 'platform':
            case 'customer':
            case 'reasons':
                [$w, $p] = $this->where($user, $f);
                $dim = ['platform' => ["COALESCE(pf.name, r.order_source)", 'LEFT JOIN ecommerce_platforms pf ON pf.id = r.platform_id'],
                    'customer' => ['r.customer_id', 'LEFT JOIN sales_customers c ON c.id = r.customer_id'],
                    'reasons' => ['r.reason_id', 'JOIN sales_return_reasons rr ON rr.id = r.reason_id']][$key];
                $label = ['platform' => "MAX(COALESCE(pf.name, r.order_source))", 'customer' => "MAX(COALESCE(c.business_name, c.name))", 'reasons' => 'MAX(rr.name)'][$key];
                $extra = ['platform' => "'' AS extra", 'customer' => 'MAX(c.customer_code) AS extra', 'reasons' => 'MAX(rr.responsibility) AS extra'][$key];
                $rows = $this->db->select("SELECT {$dim[0]} AS k, {$label} AS name, {$extra}, COUNT(DISTINCT r.id) AS n, SUM(t.q) AS q, SUM(t.a) AS a, SUM(t.x) AS x, SUM(r.return_value) AS v
                    FROM sales_returns r {$dim[1]} JOIN (SELECT return_id, SUM(quantity) AS q, SUM(accepted_quantity) AS a, SUM(rejected_quantity) AS x FROM sales_return_items GROUP BY return_id) t ON t.return_id = r.id
                    WHERE {$w} AND r.status NOT IN ('rejected', 'cancelled') GROUP BY {$dim[0]} ORDER BY SUM(t.q) DESC", $p);
                $all = array_sum(array_map(static fn (array $r): int => Qty::fromDb($r['q']), $rows));
                $src = \App\Services\Sales\SalesOrderService::SOURCES;
                $out['columns'] = ($key === 'customer' ? ['extra' => ['label' => 'Customer code'], 'name' => $cust] : ['name' => ['label' => $key === 'platform' ? 'Platform / source' : 'Reason']])
                    + ($key === 'reasons' ? ['extra' => ['label' => 'Responsibility']] : [])
                    + ['returns' => $num('Returns'), 'qty' => $num('Requested'), 'accepted' => $num('Accepted'), 'rejected' => $num('Rejected'), 'share' => ['label' => 'Share of quantity', 'type' => 'number'], 'value' => $money('Est. value')];
                $out['rows'] = array_map(static fn (array $r): array => ['extra' => $key === 'reasons' ? (ReturnReasonService::RESPONSIBILITY[$r['extra']] ?? $r['extra']) : $r['extra'],
                    'name' => $key === 'platform' ? ($src[$r['name']] ?? $r['name']) : $r['name'], 'returns' => (int) $r['n'], 'qty' => $q($r['q']), 'accepted' => $q($r['a']), 'rejected' => $q($r['x']),
                    'share' => $pct(Qty::fromDb($r['q']), $all), 'value' => Money::fromDb($r['v'])], $rows);
                $out['notice'] = 'Rejected and cancelled return requests are not counted.';
                break;
            case 'damaged':
            case 'warehouse':
                [$w, $p] = $this->where($user, $f, 'ri');
                $outcomes = $key === 'damaged' ? "AND ii.outcome IN ('damaged', 'defective', 'missing_parts', 'non_resellable', 'needs_repair', 'further_inspection')" : '';
                if ($key === 'damaged') {
                    $rows = $this->db->select("SELECT ins.inspection_date, ins.inspection_no, r.id AS return_id, r.return_no, ri.product_name, ri.sku, ii.outcome, ii.quantity, ii.notes, w.code AS wh, l.code AS loc, e.entry_no
                        FROM sales_return_inspection_items ii JOIN sales_return_inspections ins ON ins.id = ii.inspection_id JOIN sales_return_items ri ON ri.id = ii.return_item_id
                        JOIN sales_returns r ON r.id = ri.return_id JOIN sales_return_receipts rc ON rc.id = ins.receipt_id JOIN warehouses w ON w.id = rc.warehouse_id
                        LEFT JOIN warehouse_locations l ON l.id = ii.location_id LEFT JOIN inventory_entries e ON e.id = ins.inventory_entry_id
                        WHERE {$w} AND ins.status = 'completed' {$outcomes} ORDER BY ins.inspection_date DESC, ii.id DESC LIMIT 5000", $p);
                    $out['columns'] = ['date' => ['label' => 'Inspected', 'type' => 'date'], 'inspection' => ['label' => 'Inspection'], 'return' => ['label' => 'Return'], 'product' => ['label' => 'Product'],
                        'sku' => ['label' => 'SKU'], 'outcome' => ['label' => 'Outcome'], 'qty' => $num('Quantity'), 'stock' => ['label' => 'Stock condition'], 'location' => ['label' => 'Warehouse / location'],
                        'document' => ['label' => 'Stock document'], 'notes' => ['label' => 'Notes']];
                    $out['rows'] = array_map(static fn (array $r): array => ['date' => $r['inspection_date'], 'inspection' => $r['inspection_no'], 'return' => $r['return_no'], 'product' => $r['product_name'],
                        'sku' => $r['sku'], 'outcome' => SalesReturnService::OUTCOMES[$r['outcome']][0], 'qty' => $q($r['quantity']), 'stock' => SalesReturnService::OUTCOMES[$r['outcome']][1] === 'damaged' ? 'Damaged' : 'Quarantine (inspection)',
                        'location' => $r['wh'] . ($r['loc'] ? ' / ' . $r['loc'] : ''), 'document' => $r['entry_no'], 'notes' => $r['notes'], '_links' => ['return' => route('sales.returns.show', ['id' => $r['return_id']])]], $rows);
                    $out['notice'] = 'Only goods that were inspected and posted to stock. Damaged, defective, missing-parts and non-resellable goods are in damaged stock; needs-repair and further-inspection goods are in quarantine.';
                } else {
                    $rows = $this->db->select("SELECT w.code, w.name AS wname, ii.outcome, SUM(ii.quantity) AS q, SUM(ii.restocked_quantity) AS s, COUNT(DISTINCT r.id) AS n
                        FROM sales_return_inspection_items ii JOIN sales_return_inspections ins ON ins.id = ii.inspection_id JOIN sales_return_items ri ON ri.id = ii.return_item_id
                        JOIN sales_returns r ON r.id = ri.return_id JOIN sales_return_receipts rc ON rc.id = ins.receipt_id JOIN warehouses w ON w.id = rc.warehouse_id
                        WHERE {$w} AND ins.status = 'completed' GROUP BY w.code, w.name, ii.outcome ORDER BY w.code, ii.outcome", $p);
                    $out['columns'] = ['warehouse' => ['label' => 'Warehouse'], 'outcome' => ['label' => 'Inspection outcome'], 'returns' => $num('Returns'), 'qty' => $num('Quantity'),
                        'stock' => ['label' => 'Went to'], 'restocked' => $num('Restocked to available')];
                    $out['rows'] = array_map(static fn (array $r): array => ['warehouse' => $r['code'] . ' · ' . $r['wname'], 'outcome' => SalesReturnService::OUTCOMES[$r['outcome']][0], 'returns' => (int) $r['n'],
                        'qty' => $q($r['q']), 'stock' => match (SalesReturnService::OUTCOMES[$r['outcome']][1]) { 'quarantine' => $r['outcome'] === 'sellable' ? 'Quarantine — restock pending' : 'Quarantine (inspection)', 'damaged' => 'Damaged stock', default => 'Not taken into stock' },
                        'restocked' => $q($r['s'])], $rows);
                    $out['notice'] = 'Inspected goods per receiving warehouse. Sellable goods stay in quarantine until restocked.';
                }
                break;
        }
        if (!self::can($user, 'view_values')) {
            $out['columns'] = array_filter($out['columns'], static fn (array $c): bool => empty($c['values']));
        }
        $out['meta'] = ['Requested ' . BusinessDate::format($f['from']) . ' – ' . BusinessDate::format($f['to']), 'generated ' . BusinessDate::format(BusinessDate::today()) . ' by ' . ($user['name'] ?? 'user')];
        return ReportFields::apply($user, $out);
    }
}
