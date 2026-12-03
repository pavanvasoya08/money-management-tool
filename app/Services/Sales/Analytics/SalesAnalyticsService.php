<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Core\Database;
use App\Services\Sales\DispatchService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Sales analytics figures (dashboard, trends, comparisons, customer, invoice, fulfillment and dispatch KPIs).
 * Everything is aggregated in SQL from stored records within the user's analytics scope; PHP only sums
 * per-day aggregates into weeks / months / quarters / financial years. See docs/PHASE-9C.md for every definition.
 *
 * Date basis: orders by order date, invoices by invoice date, dispatches by dispatch date.
 * "Committed" orders (confirmed or later, not cancelled / rejected) are the basis of all value figures.
 */
final class SalesAnalyticsService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $f */
    private static function hasItemFilter(array $f): bool
    {
        return ($f['product'] ?? '') !== '' || ($f['variant'] ?? '') !== '' || ($f['category'] ?? '') !== '' || ($f['brand'] ?? '') !== '';
    }

    /**
     * Per-day figures between from and to. Money in paise, quantities in Qty units.
     * With a product / variant / category / brand filter the values are those of the matching lines only.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, array<string, int>>
     */
    public function daily(array $user, array $f): array
    {
        $out = [];
        $add = static function (string $day, string $k, int $v) use (&$out): void {
            $out[$day][$k] = ($out[$day][$k] ?? 0) + $v;
        };
        $committed = AnalyticsFilter::committed();
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        foreach ($this->db->select("SELECT o.order_date AS d, SUM(CASE WHEN o.status <> 'draft' THEN 1 ELSE 0 END) AS orders, SUM(CASE WHEN {$committed} THEN 1 ELSE 0 END) AS committed,
                SUM(CASE WHEN o.status IN ('cancelled', 'rejected') THEN 1 ELSE 0 END) AS cancelled FROM sales_orders o WHERE {$w} GROUP BY o.order_date", $p) as $r) {
            foreach (['orders', 'committed', 'cancelled'] as $k) {
                $add((string) $r['d'], $k, (int) $r[$k]);
            }
        }
        if (self::hasItemFilter($f)) {
            [$iw, $ip] = AnalyticsFilter::items($user, $f);
            $sql = "SELECT o.order_date AS d, SUM(i.quantity) AS qty, SUM(CASE WHEN i.price_inclusion = 'inclusive' THEN i.line_total ELSE i.taxable_value END + i.discount_amount + i.order_discount_share) AS gross,
                SUM(i.discount_amount + i.order_discount_share) AS discount, SUM(i.taxable_value) AS taxable, SUM(i.tax_amount) AS tax, 0 AS shipping, SUM(i.line_total) AS total
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN products p ON p.id = i.product_id WHERE {$iw} AND {$committed} GROUP BY o.order_date";
            $params = $ip;
        } else {
            $sql = "SELECT o.order_date AS d, SUM(o.total_quantity) AS qty, SUM(o.items_gross) AS gross, SUM(o.item_discount_total + o.order_discount_amount) AS discount, SUM(o.taxable_total) AS taxable,
                SUM(o.tax_total) AS tax, SUM(o.shipping_charges + o.other_charges) AS shipping, SUM(o.grand_total) AS total FROM sales_orders o WHERE {$w} AND {$committed} GROUP BY o.order_date";
            $params = $p;
        }
        foreach ($this->db->select($sql, $params) as $r) {
            $add((string) $r['d'], 'qty', Qty::fromDb($r['qty']));
            foreach (['gross', 'discount', 'taxable', 'tax', 'shipping', 'total'] as $k) {
                $add((string) $r['d'], $k, Money::fromDb($r[$k]));
            }
        }
        foreach ($this->invoiceDaily($user, $f) as $d => $r) {
            $add($d, 'invoices', $r['invoices']);
            $add($d, 'invoiced', $r['invoiced']);
        }
        [$dw, $dp] = SalesReportService::dispatchWhere($user, $f);
        foreach ($this->db->select("SELECT d.dispatch_date AS d, COUNT(*) AS n FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id WHERE {$dw} AND d.status IN ('"
                . implode("', '", AnalyticsFilter::SHIPPED) . "') GROUP BY d.dispatch_date", $dp) as $r) {
            $add((string) $r['d'], 'dispatches', (int) $r['n']);
        }
        ksort($out);
        return $out;
    }

    /** Posted invoices per day (value of matching lines when an item filter is set). @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, array{invoices: int, invoiced: int, qty: int}> */
    private function invoiceDaily(array $user, array $f): array
    {
        [$w, $p] = SalesReportService::invoiceWhere($user, $f);
        $out = [];
        if (self::hasItemFilter($f)) {
            [$iw, $ip] = AnalyticsFilter::itemConditions($f, 'ii', 'p');
            $rows = $this->db->select("SELECT v.invoice_date AS d, COUNT(DISTINCT v.id) AS n, SUM(ii.line_total) AS g, SUM(ii.quantity) AS q FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id
                JOIN sales_orders o ON o.id = v.order_id LEFT JOIN products p ON p.id = ii.product_id WHERE {$w}{$iw} GROUP BY v.invoice_date", array_merge($p, $ip));
        } else {
            $rows = $this->db->select("SELECT v.invoice_date AS d, COUNT(*) AS n, SUM(v.grand_total) AS g,
                SUM((SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii WHERE ii.invoice_id = v.id)) AS q
                FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$w} GROUP BY v.invoice_date", $p);
        }
        foreach ($rows as $r) {
            $out[(string) $r['d']] = ['invoices' => (int) $r['n'], 'invoiced' => Money::fromDb($r['g']), 'qty' => Qty::fromDb($r['q'])];
        }
        return $out;
    }

    /** @param array<string, array<string, int>> $daily @return array<string, int> */
    private static function sum(array $daily): array
    {
        $t = array_fill_keys(['orders', 'committed', 'cancelled', 'qty', 'gross', 'discount', 'taxable', 'tax', 'shipping', 'total', 'invoices', 'invoiced', 'dispatches'], 0);
        foreach ($daily as $d) {
            foreach ($d as $k => $v) {
                $t[$k] = ($t[$k] ?? 0) + $v;
            }
        }
        return $t;
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function dashboard(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $byStatus = [];
        foreach ($this->db->select("SELECT o.status, COUNT(*) AS n FROM sales_orders o WHERE {$w} GROUP BY o.status", $p) as $r) {
            $byStatus[(string) $r['status']] = (int) $r['n'];
        }
        $s = static fn (string ...$k): int => array_sum(array_map(static fn ($x) => $byStatus[$x] ?? 0, $k));
        $daily = $this->daily($user, $f);
        $t = self::sum($daily);
        $nonDraft = array_sum($byStatus) - ($byStatus['draft'] ?? 0);
        $committed = $s(...AnalyticsFilter::COMMITTED);
        $inv = $this->invoices($user, $f);
        $pay = $this->payments($user, $f);
        $ful = $this->fulfillmentKpis($user, $f);
        return [
            'orders' => ['total' => array_sum($byStatus), 'new' => $s('draft', 'pending_confirmation'), 'confirmed' => $s('confirmed'), 'processing' => $s('processing', 'ready_for_fulfillment'),
                'on_hold' => $s('on_hold'), 'fulfilled' => $s('fulfilled'), 'partially' => $s('partially_fulfilled'), 'cancelled' => $s('cancelled'), 'rejected' => $s('rejected'),
                'pending' => $s('confirmed', 'processing', 'ready_for_fulfillment', 'on_hold'), 'committed' => $committed],
            'sales' => ['gross' => $t['gross'], 'discount' => $t['discount'], 'taxable' => $t['taxable'], 'tax' => $t['tax'], 'shipping' => $t['shipping'], 'total' => $t['total'], 'qty' => $t['qty'],
                'aov' => $committed > 0 ? intdiv($t['total'], $committed) : 0],
            'invoices' => $inv,
            'payments' => $pay,
            'fulfillment' => $ful,
            'rates' => ['cancellation' => SalesReportService::pct($s('cancelled', 'rejected'), $nonDraft), 'fulfillment' => SalesReportService::pct($s('fulfilled'), $committed),
                'invoicing' => SalesReportService::pct($inv['orders_invoiced'], $committed)],
            'daily' => $daily,
        ];
    }

    /** Invoice KPIs (posted invoices by invoice date) and invoicing progress of the period's committed orders. @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function invoices(array $user, array $f): array
    {
        $byDay = $this->invoiceDaily($user, $f);
        $count = array_sum(array_column($byDay, 'invoices'));
        $value = array_sum(array_column($byDay, 'invoiced'));
        $qty = array_sum(array_column($byDay, 'qty'));
        [$w, $p] = SalesReportService::invoiceWhere($user, $f, null);
        $byStatus = [];
        foreach ($this->db->select("SELECT v.status, COUNT(*) AS n, SUM(v.grand_total) AS g FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$w} GROUP BY v.status", $p) as $r) {
            $byStatus[(string) $r['status']] = ['n' => (int) $r['n'], 'value' => Money::fromDb($r['g'])];
        }
        [$pw, $pp] = SalesReportService::invoiceWhere($user, $f);
        $sums = $this->db->first("SELECT SUM(v.taxable_total) t, SUM(v.tax_total) x FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$pw}", $pp) ?? [];
        [$ow, $op] = AnalyticsFilter::orders($user, $f);
        $posted = "SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id WHERE v.status = 'posted' AND ii.order_item_id IN (SELECT si.id FROM sales_order_items si WHERE si.order_id = o.id)";
        $prog = $this->db->first("SELECT COUNT(*) AS n, SUM(CASE WHEN ({$posted}) >= o.total_quantity THEN 1 ELSE 0 END) AS full_n, SUM(CASE WHEN ({$posted}) > 0 THEN 1 ELSE 0 END) AS any_n,
                SUM(o.total_quantity) AS ordered, SUM(({$posted})) AS invoiced FROM sales_orders o WHERE {$ow} AND " . AnalyticsFilter::committed(), $op) ?? [];
        return ['count' => $count, 'value' => $value, 'qty' => $qty, 'taxable' => Money::fromDb($sums['t'] ?? 0), 'tax' => Money::fromDb($sums['x'] ?? 0), 'avg' => $count > 0 ? intdiv($value, $count) : 0,
            'by_status' => $byStatus, 'orders_invoiced' => (int) ($prog['full_n'] ?? 0), 'orders_partly' => (int) ($prog['any_n'] ?? 0) - (int) ($prog['full_n'] ?? 0),
            'orders_uninvoiced' => (int) ($prog['n'] ?? 0) - (int) ($prog['any_n'] ?? 0), 'ordered_qty' => Qty::fromDb($prog['ordered'] ?? 0), 'invoiced_qty_of_orders' => Qty::fromDb($prog['invoiced'] ?? 0)];
    }

    /** Payment status as recorded on committed orders, and posted invoices not marked paid. @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function payments(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $out = [];
        foreach ($this->db->select("SELECT o.payment_status AS s, COUNT(*) AS n, SUM(o.grand_total) AS g FROM sales_orders o WHERE {$w} AND " . AnalyticsFilter::committed() . ' GROUP BY o.payment_status', $p) as $r) {
            $out[(string) $r['s']] = ['n' => (int) $r['n'], 'value' => Money::fromDb($r['g'])];
        }
        [$iw, $ip] = SalesReportService::invoiceWhere($user, $f);
        $o = $this->db->first("SELECT COUNT(*) AS n, SUM(v.grand_total) AS g FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$iw} AND o.payment_status NOT IN ('paid', 'refunded')", $ip) ?? [];
        return ['by_status' => $out, 'outstanding_n' => (int) ($o['n'] ?? 0), 'outstanding' => Money::fromDb($o['g'] ?? 0)];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function fulfillmentKpis(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $committed = AnalyticsFilter::committed();
        $st = [];
        foreach ($this->db->select("SELECT o.fulfillment_status AS s, COUNT(*) AS n FROM sales_orders o WHERE {$w} AND {$committed} GROUP BY o.fulfillment_status", $p) as $r) {
            $st[(string) $r['s']] = (int) $r['n'];
        }
        $stages = [];
        foreach ($this->db->select("SELECT o.fulfillment_stage AS s, COUNT(*) AS n FROM sales_orders o WHERE {$w} AND {$committed} GROUP BY o.fulfillment_stage", $p) as $r) {
            $stages[(string) $r['s']] = (int) $r['n'];
        }
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        // Fulfillment time: confirmation → last posted dispatch, for fully dispatched orders of the period.
        $hours = [];
        foreach ($this->db->select("SELECT o.confirmed_at, (SELECT MAX(d.posted_at) FROM sales_dispatches d WHERE d.order_id = o.id AND d.status IN ({$shipped})) AS done
                FROM sales_orders o WHERE {$w} AND o.status = 'fulfilled' AND o.confirmed_at IS NOT NULL", $p) as $r) {
            if ($r['done'] !== null) {
                $hours[] = max(0, strtotime((string) $r['done']) - strtotime((string) $r['confirmed_at'])) / 3600;
            }
        }
        [$dw, $dp] = SalesReportService::dispatchWhere($user, $f);
        $d = $this->db->first("SELECT SUM(CASE WHEN d.status IN ({$shipped}) THEN 1 ELSE 0 END) AS shipped, SUM(CASE WHEN d.status = 'delivered' THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN d.status = 'failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN d.status IN ('draft', 'pending_approval', 'approved') THEN 1 ELSE 0 END) AS pending,
                SUM(CASE WHEN d.status = 'delivered' AND d.expected_delivery_date IS NOT NULL AND d.actual_delivery_date <= d.expected_delivery_date THEN 1 ELSE 0 END) AS on_time,
                SUM(CASE WHEN d.status = 'delivered' AND d.expected_delivery_date IS NOT NULL THEN 1 ELSE 0 END) AS with_expected
                FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id WHERE {$dw}", $dp) ?? [];
        $days = [];
        foreach ($this->db->select("SELECT d.dispatch_date, d.actual_delivery_date FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id WHERE {$dw} AND d.status = 'delivered'
                AND d.dispatch_date IS NOT NULL AND d.actual_delivery_date IS NOT NULL", $dp) as $r) {
            $days[] = (strtotime((string) $r['actual_delivery_date']) - strtotime((string) $r['dispatch_date'])) / 86400;
        }
        return [
            'fully' => $st['fulfilled'] ?? 0, 'partially' => $st['partially_fulfilled'] ?? 0, 'pending' => ($st['not_started'] ?? 0) + ($st['pending'] ?? 0),
            'delivered_orders' => $stages['delivered'] ?? 0, 'stages' => $stages,
            'dispatches' => (int) ($d['shipped'] ?? 0), 'dispatches_pending' => (int) ($d['pending'] ?? 0), 'delivered' => (int) ($d['delivered'] ?? 0), 'failed' => (int) ($d['failed'] ?? 0),
            'on_time' => SalesReportService::pct((int) ($d['on_time'] ?? 0), (int) ($d['with_expected'] ?? 0)),
            'avg_fulfil_days' => $hours === [] ? null : round(array_sum($hours) / count($hours) / 24, 1), 'fulfil_sample' => count($hours),
            'avg_delivery_days' => $days === [] ? null : round(array_sum($days) / count($days), 1), 'delivery_sample' => count($days),
        ];
    }

    /** Picking and packing activity in the period (by picking / packing date). @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function warehouseKpis(array $user, array $f): array
    {
        $g = $f;
        $g['status'] = '';
        $g['warehouse'] = '';
        [$w, $p] = AnalyticsFilter::orders($user, $g, false);
        $wh = ($f['warehouse'] ?? '') !== '' ? ' AND t.warehouse_id = ' . (int) $f['warehouse'] : '';
        $pick = $this->db->first("SELECT COUNT(*) AS n, SUM(CASE WHEN t.status = 'verified' THEN 1 ELSE 0 END) AS verified, SUM(CASE WHEN t.has_discrepancy = 1 THEN 1 ELSE 0 END) AS short
                FROM sales_picking_tasks t JOIN sales_orders o ON o.id = t.order_id WHERE {$w}{$wh} AND t.status <> 'cancelled' AND t.picking_date BETWEEN ? AND ?", array_merge($p, [$f['from'], $f['to']])) ?? [];
        $whp = str_replace('t.warehouse_id', 'k.warehouse_id', $wh);
        $pack = $this->db->first("SELECT COUNT(*) AS n, SUM(CASE WHEN k.status IN ('packed', 'dispatched') THEN 1 ELSE 0 END) AS packed FROM sales_packing_records k JOIN sales_orders o ON o.id = k.order_id
                WHERE {$w}{$whp} AND k.status <> 'cancelled' AND k.packing_date BETWEEN ? AND ?", array_merge($p, [$f['from'], $f['to']])) ?? [];
        return ['picking_lists' => (int) ($pick['n'] ?? 0), 'verified' => (int) ($pick['verified'] ?? 0), 'short_picks' => (int) ($pick['short'] ?? 0),
            'packages' => (int) ($pack['n'] ?? 0), 'packed' => (int) ($pack['packed'] ?? 0)];
    }

    /** Dispatches per provider and per tracking status in the period. @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    public function dispatchBreakdown(array $user, array $f): array
    {
        [$w, $p] = SalesReportService::dispatchWhere($user, $f);
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        $providers = [];
        foreach ($this->db->select("SELECT COALESCE(sp.name, 'No provider (hand delivery / pickup)') AS name, COUNT(*) AS n, SUM(CASE WHEN d.status = 'delivered' THEN 1 ELSE 0 END) AS delivered,
                SUM(CASE WHEN d.status = 'failed' THEN 1 ELSE 0 END) AS failed FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id LEFT JOIN sales_shipping_providers sp ON sp.id = d.provider_id
                WHERE {$w} AND d.status IN ({$shipped}) GROUP BY sp.name ORDER BY n DESC", $p) as $r) {
            $providers[] = ['name' => (string) $r['name'], 'n' => (int) $r['n'], 'delivered' => (int) $r['delivered'], 'failed' => (int) $r['failed'], 'rate' => SalesReportService::pct((int) $r['delivered'], (int) $r['n'])];
        }
        $tracking = [];
        foreach ($this->db->select("SELECT s.tracking_status AS s, COUNT(*) AS n FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN sales_shipments s ON s.dispatch_id = d.id
                WHERE {$w} AND d.status IN ({$shipped}) GROUP BY s.tracking_status", $p) as $r) {
            $tracking[DispatchService::TRACKING[$r['s']] ?? (string) $r['s']] = (int) $r['n'];
        }
        return ['providers' => $providers, 'tracking' => $tracking];
    }

    /** Shipping charges entered on posted dispatches of the period (unverified courier cost). @param array<string, mixed> $user @param array<string, mixed> $f */
    public function recordedShippingCharges(array $user, array $f): int
    {
        [$w, $p] = SalesReportService::dispatchWhere($user, $f);
        return Money::fromDb($this->db->scalar("SELECT SUM(d.shipping_charges) FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id WHERE {$w} AND d.status IN ('"
            . implode("', '", AnalyticsFilter::SHIPPED) . "')", $p));
    }

    /**
     * Customer analytics for the period: totals, new / returning, frequency, cancellation frequency and segments
     * from the configurable rules (Sales settings). Counts only — no personal data.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed>
     */
    public function customers(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $committed = AnalyticsFilter::committed();
        $per = $this->db->select("SELECT o.customer_id AS c, SUM(CASE WHEN {$committed} THEN 1 ELSE 0 END) AS orders, SUM(CASE WHEN {$committed} THEN o.grand_total ELSE 0 END) AS value,
                SUM(CASE WHEN o.status IN ('cancelled', 'rejected') THEN 1 ELSE 0 END) AS cancelled FROM sales_orders o WHERE {$w} AND o.customer_id IS NOT NULL GROUP BY o.customer_id", $p);
        $g = $f;
        $g['from'] = '0001-01-01';
        [$aw, $ap] = AnalyticsFilter::orders($user, $g);
        $first = [];
        foreach ($this->db->select("SELECT o.customer_id AS c, MIN(o.order_date) AS first_date FROM sales_orders o WHERE {$aw} AND {$committed} AND o.customer_id IS NOT NULL GROUP BY o.customer_id", $ap) as $r) {
            $first[(int) $r['c']] = (string) $r['first_date'];
        }
        $high = (int) App::settings()->get('sales_segment_high_value', 25000) * 100;
        $freq = (int) App::settings()->get('sales_segment_frequent_orders', 3);
        $out = ['total' => 0, 'new' => 0, 'returning' => 0, 'orders' => 0, 'value' => 0, 'with_cancellations' => 0, 'segments' => ['high_value' => 0, 'frequent' => 0, 'one_time' => 0, 'new' => 0]];
        foreach ($per as $r) {
            $orders = (int) $r['orders'];
            if ((int) $r['cancelled'] > 0) {
                $out['with_cancellations']++;
            }
            if ($orders === 0) {
                continue;
            }
            $out['total']++;
            $out['orders'] += $orders;
            $v = Money::fromDb($r['value']);
            $out['value'] += $v;
            $isNew = ($first[(int) $r['c']] ?? '') >= $f['from'];
            $isNew ? $out['new']++ : $out['returning']++;
            if ($isNew) {
                $out['segments']['new']++;
            }
            if ($v >= $high) {
                $out['segments']['high_value']++;
            }
            if ($orders >= $freq) {
                $out['segments']['frequent']++;
            }
            if ($orders === 1) {
                $out['segments']['one_time']++;
            }
        }
        $dormantDays = (int) App::settings()->get('sales_segment_dormant_days', 90);
        $cutoff = BusinessDate::addDays((string) $f['to'], -$dormantDays);
        $g['to'] = $f['to'];
        [$dw, $dp] = AnalyticsFilter::orders($user, $g);
        $out['segments']['dormant'] = (int) $this->db->scalar("SELECT COUNT(*) FROM (SELECT o.customer_id, MAX(o.order_date) AS last_date FROM sales_orders o WHERE {$dw} AND {$committed}
                AND o.customer_id IS NOT NULL GROUP BY o.customer_id) t WHERE t.last_date < ?", array_merge($dp, [$cutoff]));
        $out['all_time'] = count($first);
        $out['frequency'] = $out['total'] > 0 ? round($out['orders'] / $out['total'], 2) : 0;
        $out['aov'] = $out['orders'] > 0 ? intdiv($out['value'], $out['orders']) : 0;
        $out['rules'] = ['high_value' => $high, 'frequent' => $freq, 'dormant_days' => $dormantDays];
        // Customer growth: first committed orders per day within the period.
        $growth = [];
        foreach ($first as $date) {
            if ($date >= $f['from'] && $date <= $f['to']) {
                $growth[$date] = ($growth[$date] ?? 0) + 1;
            }
        }
        ksort($growth);
        $out['growth'] = $growth;
        return $out;
    }

    /**
     * Chart series per bucket. Money is returned in rupees (float) for Chart.js; tables use paise.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed>
     */
    public function trend(array $user, array $f, string $granularity, ?array $daily = null): array
    {
        $daily ??= $this->daily($user, $f);
        $buckets = AnalyticsFilter::buckets((string) $f['from'], (string) $f['to'], $granularity);
        $keys = ['orders', 'committed', 'cancelled', 'qty', 'taxable', 'total', 'invoiced', 'dispatches'];
        $series = array_fill_keys($keys, array_fill_keys(array_keys($buckets), 0));
        foreach ($daily as $day => $d) {
            $b = AnalyticsFilter::bucket($day, $granularity)[0];
            if (!isset($series['orders'][$b])) {
                continue;
            }
            foreach ($keys as $k) {
                $series[$k][$b] += $d[$k] ?? 0;
            }
        }
        $toRupees = static fn (array $a): array => array_map(static fn (int $v): float => $v / 100, array_values($a));
        return ['labels' => array_values($buckets), 'keys' => array_keys($buckets),
            'orders' => array_values($series['orders']), 'committed' => array_values($series['committed']), 'cancelled' => array_values($series['cancelled']),
            'qty' => array_map(static fn (int $q): float => $q / Qty::SCALE, array_values($series['qty'])), 'taxable' => $toRupees($series['taxable']), 'total' => $toRupees($series['total']),
            'invoiced' => $toRupees($series['invoiced']), 'dispatches' => array_values($series['dispatches'])];
    }

    /**
     * Committed order value per platform / channel and bucket (top $limit channels, the rest as "Other").
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array{labels: list<string>, series: list<array{label: string, values: list<float>}>}
     */
    public function platformSeries(array $user, array $f, string $granularity, int $limit = 5): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $buckets = AnalyticsFilter::buckets((string) $f['from'], (string) $f['to'], $granularity);
        $per = [];
        $totals = [];
        foreach ($this->db->select('SELECT o.order_date AS d, o.platform_id, MAX(pf.name) AS name, MAX(o.order_source) AS source, SUM(o.grand_total) AS g FROM sales_orders o
                LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id WHERE ' . $w . ' AND ' . AnalyticsFilter::committed() . '
                GROUP BY o.order_date, o.platform_id' . ', CASE WHEN o.platform_id IS NULL THEN o.order_source ELSE \'\' END', $p) as $r) {
            $label = $r['name'] !== null ? (string) $r['name'] : (\App\Services\Sales\SalesOrderService::SOURCES[$r['source']] ?? 'Other') . ' (no platform)';
            $b = AnalyticsFilter::bucket((string) $r['d'], $granularity)[0];
            $v = Money::fromDb($r['g']);
            $per[$label][$b] = ($per[$label][$b] ?? 0) + $v;
            $totals[$label] = ($totals[$label] ?? 0) + $v;
        }
        arsort($totals);
        $top = array_slice(array_keys($totals), 0, $limit);
        $series = [];
        $other = array_fill_keys(array_keys($buckets), 0);
        foreach ($per as $label => $vals) {
            if (!in_array($label, $top, true)) {
                foreach ($vals as $b => $v) {
                    if (isset($other[$b])) {
                        $other[$b] += $v;
                    }
                }
            }
        }
        foreach ($top as $label) {
            $series[] = ['label' => $label, 'values' => array_map(static fn ($b) => ($per[$label][$b] ?? 0) / 100, array_keys($buckets))];
        }
        if (array_sum($other) > 0) {
            $series[] = ['label' => 'Other', 'values' => array_map(static fn (int $v) => $v / 100, array_values($other))];
        }
        return ['labels' => array_values($buckets), 'series' => $series];
    }

    /** Totals of two periods side by side. @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed>|null */
    public function compare(array $user, array $f, string $granularity): ?array
    {
        if ($f['compare_from'] === '' || $f['compare_to'] === '') {
            return null;
        }
        $g = $f;
        $g['from'] = $f['compare_from'];
        $g['to'] = $f['compare_to'];
        $a = self::sum($this->daily($user, $f));
        $b = self::sum($this->daily($user, $g));
        $rows = [];
        foreach (['orders' => ['Orders', false], 'committed' => ['Committed orders', false], 'cancelled' => ['Cancelled / rejected', false], 'qty' => ['Quantity', false], 'taxable' => ['Taxable value', true],
            'total' => ['Order value', true], 'invoiced' => ['Invoiced value', true], 'dispatches' => ['Dispatches', false]] as $k => [$label, $money]) {
            $rows[] = ['key' => $k, 'label' => $label, 'money' => $money, 'a' => $a[$k], 'b' => $b[$k], 'change' => $b[$k] === 0 ? '' : (($a[$k] - $b[$k]) >= 0 ? '+' : '') . number_format(($a[$k] - $b[$k]) * 100 / $b[$k], 1) . '%'];
        }
        $ta = $this->trend($user, $f, $granularity);
        $tb = $this->trend($user, $g, $granularity);
        return ['rows' => $rows, 'a' => $ta, 'b' => $tb, 'a_label' => BusinessDate::format((string) $f['from']) . ' – ' . BusinessDate::format((string) $f['to']),
            'b_label' => BusinessDate::format((string) $g['from']) . ' – ' . BusinessDate::format((string) $g['to'])];
    }

    /** Products with active status that sold at most the slow-moving quantity in the period (incl. not at all). @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function slowProducts(array $user, array $f, int $limit = 15): array
    {
        $max = (int) App::settings()->get('sales_slow_moving_quantity', 2) * Qty::SCALE;
        [$w, $p] = AnalyticsFilter::items($user, $f);
        $sold = [];
        foreach ($this->db->select("SELECT i.product_id AS pid, SUM(i.quantity) AS q FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN products p ON p.id = i.product_id
                WHERE {$w} AND " . AnalyticsFilter::committed() . ' GROUP BY i.product_id', $p) as $r) {
            $sold[(int) $r['pid']] = Qty::fromDb($r['q']);
        }
        [$cw, $cp] = AnalyticsFilter::itemConditions(['product' => $f['product'], 'variant' => '', 'category' => $f['category'], 'brand' => $f['brand']], 'x', 'p');
        $cw = str_replace('x.product_id', 'p.id', $cw);
        $out = [];
        foreach ($this->db->select("SELECT p.id, p.name, p.sku FROM products p WHERE p.status = 'active'{$cw} ORDER BY p.name", $cp) as $pr) {
            $q = $sold[(int) $pr['id']] ?? 0;
            if ($q <= $max) {
                $out[] = ['name' => (string) $pr['name'], 'sku' => (string) ($pr['sku'] ?? ''), 'qty' => Qty::toInput($q), '_q' => $q];
            }
        }
        usort($out, static fn ($a, $b) => [$a['_q'], $a['name']] <=> [$b['_q'], $b['name']]);
        return array_slice($out, 0, $limit);
    }
}
