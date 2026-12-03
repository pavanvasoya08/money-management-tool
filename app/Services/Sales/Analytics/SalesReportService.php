<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Core\Database;
use App\Exceptions\HttpException;
use App\Services\Export\ReportFields;
use App\Services\Sales\DispatchService;
use App\Services\Sales\FulfillmentService;
use App\Services\Sales\InvoiceService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\Qty;

/**
 * Phase 9C sales reports. Every figure is aggregated in SQL from the stored Phase 9A / 9B records (order and item
 * snapshots, posted invoices and their stored tax rows, posted dispatches) and the Phase 7 stock movements — never
 * recalculated from today's product or tax settings, never invented.
 *
 * Rules applied to every report:
 * - Record scope: the user's sales_analytics scope on sales_orders (invoices and dispatches follow their order).
 * - Column permissions: sales amounts need view_sales_values, tax amounts view_tax_values, cost view_cost_data,
 *   estimated profit / margin view_estimated_margins; customer columns need view_customer_analytics and follow the
 *   customer_name field rule. Contact details (phone, e-mail, address) are never part of a report.
 * - Order value is booked sales, not money received. Invoiced value is posted invoices. Nothing here is revenue,
 *   profit or a GST return.
 */
final class SalesReportService
{
    public const EXPORT_CAP = 50000;
    /** key => [title, description, group, required action (besides view_reports), uses dates] */
    public const REPORTS = [
        'daily' => ['Daily sales', 'Orders, booked value, invoiced value and dispatches per day.', 'Period reports', null],
        'weekly' => ['Weekly sales', 'The same figures per week (Monday – Sunday).', 'Period reports', null],
        'monthly' => ['Monthly sales', 'The same figures per calendar month.', 'Period reports', null],
        'quarterly' => ['Quarterly sales', 'Per quarter of the Indian financial year (Q1 = April – June).', 'Period reports', null],
        'fy' => ['Financial year sales', 'Per financial year (April – March).', 'Period reports', null],
        'orders' => ['Sales order register', 'Every order in the period with status, payment and fulfillment status and totals.', 'Registers', null],
        'invoices' => ['Sales invoice register', 'Invoices by invoice date with stored taxable value and CGST / SGST / IGST / cess.', 'Registers', null],
        'product' => ['Product-wise sales', 'Ordered, invoiced, dispatched and cancelled quantities and booked value per product.', 'Products & customers', 'view_product_analytics'],
        'variant' => ['Variant-wise sales', 'The same per product variant.', 'Products & customers', 'view_product_analytics'],
        'category' => ['Category-wise sales', 'Per product category (subcategories roll up to their category).', 'Products & customers', 'view_product_analytics'],
        'brand' => ['Brand-wise sales', 'Per brand.', 'Products & customers', 'view_product_analytics'],
        'customer' => ['Customer-wise sales', 'Orders, value, average order value and cancellations per customer.', 'Products & customers', 'view_customer_analytics'],
        'platform' => ['Platform-wise sales', 'Orders, value, invoiced value, cancellations and contribution per platform (and channels without a platform).', 'Channels', 'view_platform_analytics'],
        'account' => ['Seller account-wise sales', 'The same per seller account.', 'Channels', 'view_seller_analytics'],
        'gst' => ['GST registration-wise sales', 'The same per supplying GST registration.', 'Channels', null],
        'warehouse' => ['Warehouse-wise sales', 'Ordered and dispatched quantities and value per supplying warehouse.', 'Channels', null],
        'status' => ['Order status report', 'Orders and value by order, payment and fulfillment status.', 'Operations', null],
        'cancellations' => ['Cancellation report', 'Cancelled and rejected orders with reason and value.', 'Operations', null],
        'fulfillment' => ['Fulfillment report', 'Per order: ordered, reserved, picked, packed, dispatched, delivered and pending quantities.', 'Operations', null],
        'dispatch' => ['Dispatch report', 'Posted and draft dispatches with provider, AWB, quantities and tracking status.', 'Operations', null],
        'delivery' => ['Shipment delivery report', 'Shipped dispatches with expected and actual delivery, days in transit and on-time status.', 'Operations', null],
        'discounts' => ['Discount report', 'Item and order discounts by product, platform, seller account or category.', 'Tax & discounts', null],
        'tax' => ['Tax summary', 'Taxable value and CGST / SGST / IGST / cess from stored invoice (or order) tax rows.', 'Tax & discounts', 'view_tax_values'],
        'hsn' => ['HSN-wise sales summary', 'Posted invoice lines per HSN / SAC code and rate.', 'Tax & discounts', 'view_tax_values'],
        'outstanding' => ['Outstanding invoices', 'Posted invoices whose order is not marked paid — by recorded payment status, not bank receipts.', 'Finance (preliminary)', null],
        'profitability' => ['Estimated profitability', 'Dispatched sales value against inventory cost of goods: estimated gross profit and margin.', 'Finance (preliminary)', 'view_profitability'],
    ];
    public const GROUPS = [
        'discounts' => ['product' => 'Product', 'platform' => 'Platform', 'account' => 'Seller account', 'category' => 'Category', 'customer' => 'Customer'],
        'tax' => ['gst' => 'GST registration (invoices)', 'rate' => 'Tax rate (invoices)', 'orders' => 'GST registration (committed orders)'],
        'profitability' => ['product' => 'Product', 'category' => 'Category', 'brand' => 'Brand', 'platform' => 'Platform', 'account' => 'Seller account'],
    ];
    /** Reports listing individual records: paginated in SQL. */
    public const REGISTERS = ['orders', 'invoices', 'cancellations', 'fulfillment', 'dispatch', 'delivery', 'outstanding'];
    private const PERM = ['sales' => 'view_sales_values', 'tax' => 'view_tax_values', 'cost' => 'view_cost_data', 'margin' => 'view_estimated_margins', 'customer' => 'view_customer_analytics'];

    public function __construct(private readonly Database $db)
    {
    }

    /** @param array<string, mixed> $user */
    public static function can(array $user, string $action): bool
    {
        return App::gate()->allows($user, AnalyticsFilter::MODULE . '.' . $action);
    }

    /** @param array<string, mixed> $user */
    public function allowed(array $user, string $key): bool
    {
        if (!isset(self::REPORTS[$key]) || !self::can($user, 'view_reports')) {
            return false;
        }
        $need = self::REPORTS[$key][3];
        return $need === null || self::can($user, $need);
    }

    /**
     * Run one report. Registers return one page ($page ≥ 1) or everything up to EXPORT_CAP ($page null).
     * @param array<string, mixed> $user @param array<string, mixed> $f normalised filters
     * @return array{title: string, columns: array<string, array<string, mixed>>, rows: list<array<string, mixed>>, totals: ?array<string, mixed>, meta: list<string>, notice: ?string, total: int}
     */
    public function run(array $user, string $key, array $f, ?int $page = null, int $per = 50): array
    {
        if (!$this->allowed($user, $key)) {
            throw new HttpException(isset(self::REPORTS[$key]) ? 403 : 404, isset(self::REPORTS[$key]) ? 'You do not have access to this report.' : 'Report not found.');
        }
        $limit = $page === null ? [self::EXPORT_CAP + 1, 0] : [$per, ($page - 1) * $per];
        $out = match ($key) {
            'daily', 'weekly', 'monthly', 'quarterly', 'fy' => $this->periods($user, $f, ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'quarterly' => 'quarter', 'fy' => 'fy'][$key]),
            'orders' => $this->orderRegister($user, $f, $limit),
            'invoices' => $this->invoiceRegister($user, $f, $limit),
            'product', 'variant', 'category', 'brand', 'warehouse' => $this->itemGroups($user, $f, $key),
            'customer', 'platform', 'account', 'gst' => $this->orderGroups($user, $f, $key),
            'status' => $this->statuses($user, $f),
            'cancellations' => $this->cancellations($user, $f, $limit),
            'fulfillment' => $this->fulfillment($user, $f, $limit),
            'dispatch' => $this->dispatches($user, $f, $limit, false),
            'delivery' => $this->dispatches($user, $f, $limit, true),
            'discounts' => $this->discounts($user, $f),
            'tax' => $this->tax($user, $f),
            'hsn' => $this->hsn($user, $f),
            'outstanding' => $this->outstanding($user, $f, $limit),
            'profitability' => $this->profitability($user, $f),
        };
        $out += ['totals' => null, 'notice' => null];
        $out['total'] ??= count($out['rows']);
        if ($page === null && count($out['rows']) > self::EXPORT_CAP) {
            $out['rows'] = array_slice($out['rows'], 0, self::EXPORT_CAP);
            $out['notice'] = trim(($out['notice'] ?? '') . ' Only the first ' . number_format(self::EXPORT_CAP) . ' rows are included — narrow the filters.');
        }
        $out = $this->gate($user, $out);
        $out['title'] = self::REPORTS[$key][0] . (isset(self::GROUPS[$key][$f['group'] ?? '']) ? ' — by ' . strtolower(self::GROUPS[$key][$f['group']]) : '');
        $scope = App::dataAccess()->resolve($user, AnalyticsFilter::MODULE);
        $out['meta'] = array_merge(AnalyticsFilter::describe($f), [($scope->all ? 'All orders' : 'Orders in your scope') . ' · generated by ' . $user['name'] . ' · ' . format_datetime(now())]);
        return $out;
    }

    /** Remove columns the user may not see and apply field rules. @param array<string, mixed> $user @param array<string, mixed> $out @return array<string, mixed> */
    private function gate(array $user, array $out): array
    {
        foreach ($out['columns'] as $col => $def) {
            if (isset($def['perm']) && !self::can($user, self::PERM[$def['perm']])) {
                unset($out['columns'][$col]);
                foreach ($out['rows'] as &$r) {
                    unset($r[$col]);
                }
                unset($r);
                if (is_array($out['totals'])) {
                    unset($out['totals'][$col]);
                }
            }
        }
        return ReportFields::apply($user, $out);
    }

    // ------------------------------------------------------------------ helpers

    private static function m(mixed $v): int
    {
        return Money::fromDb($v);
    }

    private static function q(mixed $v): string
    {
        return Qty::toInput(Qty::fromDb($v));
    }

    /** Percentage with one decimal, '' when the base is zero. */
    public static function pct(int|float $part, int|float $base): string
    {
        return $base == 0 ? '' : number_format($part * 100 / $base, 1) . '%';
    }

    /** Gross line value before discounts as entered (incl. tax for tax-inclusive prices) — Σ equals the order's items_gross. */
    private const GROSS = "(CASE WHEN i.price_inclusion = 'inclusive' THEN i.line_total ELSE i.taxable_value END + i.discount_amount + i.order_discount_share)";

    /** @return array<string, array<string, mixed>> */
    private static function valueCols(bool $withShipping = false): array
    {
        $c = ['gross' => ['label' => 'Gross value', 'type' => 'money', 'perm' => 'sales'], 'discount' => ['label' => 'Discounts', 'type' => 'money', 'perm' => 'sales'],
            'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'tax' => ['label' => 'Tax', 'type' => 'money', 'perm' => 'tax']];
        if ($withShipping) {
            $c['shipping'] = ['label' => 'Shipping & other charges', 'type' => 'money', 'perm' => 'sales'];
        }
        $c['total'] = ['label' => 'Order value', 'type' => 'money', 'perm' => 'sales'];
        return $c;
    }

    private function customerCol(): array
    {
        return ['label' => 'Customer', 'perm' => 'customer', 'field' => [AnalyticsFilter::MODULE, 'customer_name']];
    }

    private static function customerName(?string $name, ?string $business): string
    {
        return trim((string) ($business ?: $name));
    }

    /** Platform / channel label: the platform, else the order source. */
    private static function channel(?string $platform, ?string $source): string
    {
        return $platform !== null && $platform !== '' ? $platform : (SalesOrderService::SOURCES[$source ?? ''] ?? 'Other') . ' (no platform)';
    }

    /** Links for the screen (ignored by exports): only to pages the user may open. @return array<string, string> */
    private static function links(?int $orderId = null, ?int $invoiceId = null, ?int $dispatchId = null): array
    {
        $l = [];
        if ($orderId !== null && can('sales_orders.view')) {
            $l['order'] = route('sales.orders.show', ['id' => $orderId]);
        }
        if ($invoiceId !== null && can('sales_invoices.view')) {
            $l['invoice'] = route('sales.invoices.show', ['id' => $invoiceId]);
        }
        if ($dispatchId !== null && can('sales_dispatch.view')) {
            $l['dispatch'] = route('sales.dispatches.show', ['id' => $dispatchId]);
        }
        return $l;
    }

    // ------------------------------------------------------------------ period reports

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function periods(array $user, array $f, string $granularity): array
    {
        $series = (new SalesAnalyticsService($this->db))->daily($user, $f);
        $buckets = AnalyticsFilter::buckets((string) $f['from'], (string) $f['to'], $granularity);
        $blank = ['orders' => 0, 'committed' => 0, 'cancelled' => 0, 'qty' => 0, 'gross' => 0, 'discount' => 0, 'taxable' => 0, 'tax' => 0, 'shipping' => 0, 'total' => 0, 'invoiced' => 0, 'invoices' => 0, 'dispatches' => 0];
        $rows = [];
        foreach ($buckets as $k => $label) {
            $rows[$k] = ['period' => $label] + $blank;
        }
        foreach ($series as $day => $d) {
            $k = AnalyticsFilter::bucket($day, $granularity)[0];
            if (!isset($rows[$k])) {
                continue;
            }
            foreach ($blank as $c => $_) {
                $rows[$k][$c] += $d[$c] ?? 0;
            }
        }
        $tot = ['period' => 'Total'] + $blank;
        foreach ($rows as &$r) {
            foreach ($blank as $c => $_) {
                $tot[$c] += $r[$c];
            }
            $r['aov'] = $r['committed'] > 0 ? intdiv($r['total'], $r['committed']) : 0;
            $r['qty'] = Qty::toInput($r['qty']);
        }
        unset($r);
        $tot['aov'] = $tot['committed'] > 0 ? intdiv($tot['total'], $tot['committed']) : 0;
        $tot['qty'] = Qty::toInput($tot['qty']);
        return [
            'columns' => ['period' => ['label' => 'Period'], 'orders' => ['label' => 'Orders', 'type' => 'number'], 'committed' => ['label' => 'Committed', 'type' => 'number'],
                'cancelled' => ['label' => 'Cancelled', 'type' => 'number'], 'qty' => ['label' => 'Quantity', 'type' => 'number']] + self::valueCols(true)
                + ['aov' => ['label' => 'Avg order value', 'type' => 'money', 'perm' => 'sales'], 'invoices' => ['label' => 'Invoices posted', 'type' => 'number'],
                'invoiced' => ['label' => 'Invoiced value', 'type' => 'money', 'perm' => 'sales'], 'dispatches' => ['label' => 'Dispatches', 'type' => 'number']],
            'rows' => array_values($rows), 'totals' => $tot,
            'notice' => 'Orders and values by order date (committed orders only for values: confirmed or later, not cancelled); invoices by invoice date (posted); dispatches by dispatch date (posted). Order value is booked sales, not money received.',
        ];
    }

    // ------------------------------------------------------------------ registers

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function orderRegister(array $user, array $f, array $limit): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        if ($f['q'] !== '') {
            $w .= ' AND (o.order_number LIKE ? OR o.external_order_id LIKE ?)';
            array_push($p, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        }
        $from = "FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id
            LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $tot = $this->db->first("SELECT SUM(o.total_quantity) q, SUM(o.taxable_total) t, SUM(o.tax_total) x, SUM(o.grand_total) g {$from} AND " . AnalyticsFilter::committed(), $p) ?? [];
        $rows = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, o.order_date, o.order_source, o.external_order_id, o.status, o.payment_status, o.fulfillment_status, o.total_quantity, o.taxable_total,
                o.tax_total, o.grand_total, c.customer_code, c.name AS cname, c.business_name, pf.name AS platform, sa.name AS account
                {$from} ORDER BY o.order_date DESC, o.id DESC LIMIT {$limit[0]} OFFSET {$limit[1]}", $p) as $o) {
            $rows[] = ['order' => $o['order_number'], 'date' => $o['order_date'], 'channel' => self::channel($o['platform'], $o['order_source']), 'account' => $o['account'] ?? '',
                'external' => $o['external_order_id'] ?? '', 'code' => $o['customer_code'] ?? '', 'customer' => self::customerName($o['cname'], $o['business_name']),
                'status' => SalesOrderService::STATUSES[$o['status']] ?? $o['status'], 'payment' => SalesOrderService::PAYMENT[$o['payment_status']] ?? $o['payment_status'],
                'fulfillment' => SalesOrderService::FULFILLMENT[$o['fulfillment_status']] ?? $o['fulfillment_status'], 'qty' => self::q($o['total_quantity']),
                'taxable' => self::m($o['taxable_total']), 'tax' => self::m($o['tax_total']), 'total' => self::m($o['grand_total']), '_links' => self::links((int) $o['id'])];
        }
        return [
            'columns' => ['order' => ['label' => 'Order'], 'date' => ['label' => 'Date', 'type' => 'date'], 'channel' => ['label' => 'Platform / channel'], 'account' => ['label' => 'Seller account'],
                'external' => ['label' => 'Marketplace order id'], 'code' => ['label' => 'Customer code', 'perm' => 'customer'], 'customer' => $this->customerCol(), 'status' => ['label' => 'Status'],
                'payment' => ['label' => 'Payment'], 'fulfillment' => ['label' => 'Fulfillment'], 'qty' => ['label' => 'Quantity', 'type' => 'number'],
                'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'tax' => ['label' => 'Tax', 'type' => 'money', 'perm' => 'tax'],
                'total' => ['label' => 'Order value', 'type' => 'money', 'perm' => 'sales']],
            'rows' => $rows, 'total' => $total,
            'totals' => ['order' => 'Committed orders', 'qty' => self::q($tot['q'] ?? 0), 'taxable' => self::m($tot['t'] ?? 0), 'tax' => self::m($tot['x'] ?? 0), 'total' => self::m($tot['g'] ?? 0)],
            'notice' => 'Totals count committed orders only (confirmed or later, not cancelled / rejected); drafts and cancelled orders are listed but not added up.',
        ];
    }

    /** Invoice WHERE: order scope and order filters (not the order date), invoice date and status. @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public static function invoiceWhere(array $user, array $f, ?string $status = 'posted'): array
    {
        $g = $f;
        $g['status'] = '';
        [$w, $p] = AnalyticsFilter::orders($user, $g, false);
        $w .= ' AND v.invoice_date BETWEEN ? AND ?';
        array_push($p, $f['from'], $f['to']);
        $st = ($f['invoice_status'] ?? '') !== '' ? $f['invoice_status'] : $status;
        if ($st !== null) {
            $w .= ' AND v.status = ?';
            $p[] = $st;
        }
        return [$w, $p];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function invoiceRegister(array $user, array $f, array $limit): array
    {
        [$w, $p] = self::invoiceWhere($user, $f, null);
        $w .= " AND v.status <> 'draft'";
        if ($f['q'] !== '') {
            $w .= ' AND (v.invoice_number LIKE ? OR o.order_number LIKE ?)';
            array_push($p, '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        }
        $from = "FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id LEFT JOIN sales_customers c ON c.id = v.customer_id JOIN gst_registrations g ON g.id = v.gst_registration_id WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $sum = "SUM(v.taxable_total) t, SUM(v.cgst_total) cg, SUM(v.sgst_total) sg, SUM(v.igst_total) ig, SUM(v.cess_total) ce, SUM(v.tax_total) x, SUM(v.grand_total) g";
        $tot = $this->db->first("SELECT {$sum} {$from} AND v.status = 'posted'", $p) ?? [];
        $rows = [];
        foreach ($this->db->select("SELECT v.invoice_number, v.id, v.invoice_date, v.status, v.document_type, v.place_of_supply, v.taxable_total, v.cgst_total, v.sgst_total, v.igst_total, v.cess_total,
                v.tax_total, v.grand_total, o.id AS order_id, o.order_number, g.gstin, c.customer_code, c.name AS cname, c.business_name
                {$from} ORDER BY v.invoice_date DESC, v.id DESC LIMIT {$limit[0]} OFFSET {$limit[1]}", $p) as $v) {
            $rows[] = ['invoice' => $v['invoice_number'] ?? 'Draft #' . $v['id'], 'date' => $v['invoice_date'], 'status' => InvoiceService::STATUSES[$v['status']] ?? $v['status'],
                'order' => $v['order_number'], 'gstin' => $v['gstin'], 'code' => $v['customer_code'] ?? '', 'customer' => self::customerName($v['cname'], $v['business_name']),
                'pos' => $v['place_of_supply'] ?? '', 'taxable' => self::m($v['taxable_total']), 'cgst' => self::m($v['cgst_total']), 'sgst' => self::m($v['sgst_total']),
                'igst' => self::m($v['igst_total']), 'cess' => self::m($v['cess_total']), 'tax' => self::m($v['tax_total']), 'total' => self::m($v['grand_total']),
                '_links' => self::links((int) $v['order_id'], (int) $v['id'])];
        }
        return [
            'columns' => ['invoice' => ['label' => 'Invoice'], 'date' => ['label' => 'Date', 'type' => 'date'], 'status' => ['label' => 'Status'], 'order' => ['label' => 'Order'],
                'gstin' => ['label' => 'Supplier GSTIN'], 'code' => ['label' => 'Customer code', 'perm' => 'customer'], 'customer' => $this->customerCol(), 'pos' => ['label' => 'Place of supply'],
                'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'cgst' => ['label' => 'CGST', 'type' => 'money', 'perm' => 'tax'],
                'sgst' => ['label' => 'SGST', 'type' => 'money', 'perm' => 'tax'], 'igst' => ['label' => 'IGST', 'type' => 'money', 'perm' => 'tax'], 'cess' => ['label' => 'Cess', 'type' => 'money', 'perm' => 'tax'],
                'tax' => ['label' => 'Total tax', 'type' => 'money', 'perm' => 'tax'], 'total' => ['label' => 'Invoice value', 'type' => 'money', 'perm' => 'sales']],
            'rows' => $rows, 'total' => $total,
            'totals' => ['invoice' => 'Posted invoices', 'taxable' => self::m($tot['t'] ?? 0), 'cgst' => self::m($tot['cg'] ?? 0), 'sgst' => self::m($tot['sg'] ?? 0), 'igst' => self::m($tot['ig'] ?? 0),
                'cess' => self::m($tot['ce'] ?? 0), 'tax' => self::m($tot['x'] ?? 0), 'total' => self::m($tot['g'] ?? 0)],
            'notice' => 'Amounts are the stored invoice values. Totals add up posted invoices only; pending, approved, cancelled and reversed invoices are listed but not added. Not a GST return (Phase 13).',
        ];
    }

    // ------------------------------------------------------------------ dimension reports

    /** Item-level groups (product, variant, category, brand, warehouse) of committed orders. @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function itemGroups(array $user, array $f, string $dim): array
    {
        [$w, $p] = AnalyticsFilter::items($user, $f);
        [$key, $label, $join, $extra] = match ($dim) {
            'product' => ['i.product_id', 'MAX(i.product_name)', '', 'MAX(COALESCE(p.sku, i.sku)) AS sku, MAX(pb.name) AS brand, MAX(pc.name) AS category'],
            'variant' => ['COALESCE(i.variant_id, 0)', "MAX(i.product_name)", 'LEFT JOIN product_variants pv ON pv.id = i.variant_id', 'MAX(i.sku) AS sku, MAX(pv.name) AS variant'],
            'category' => ['COALESCE(pcr.id, 0)', "MAX(COALESCE(pcr.name, 'Uncategorised'))", 'LEFT JOIN product_categories pcx ON pcx.id = p.category_id LEFT JOIN product_categories pcr ON pcr.id = COALESCE(pcx.parent_id, pcx.id)', "'' AS sku"],
            'brand' => ['COALESCE(p.brand_id, 0)', "MAX(COALESCE(pb.name, 'No brand'))", '', "'' AS sku"],
            'warehouse' => ['COALESCE(i.warehouse_id, o.warehouse_id, 0)', "MAX(COALESCE(w.code || ' · ' || w.name, 'No warehouse'))", 'LEFT JOIN warehouses w ON w.id = COALESCE(i.warehouse_id, o.warehouse_id)', "'' AS sku"],
        };
        if ($this->db->driver() === 'mysql') {
            $label = str_replace("w.code || ' · ' || w.name", "CONCAT(w.code, ' · ', w.name)", $label);
        }
        $base = "FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN products p ON p.id = i.product_id LEFT JOIN product_brands pb ON pb.id = p.brand_id
            LEFT JOIN product_categories pc ON pc.id = p.category_id {$join} WHERE {$w}";
        $inv = "(SELECT COALESCE(SUM(ii.quantity), 0) FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id WHERE ii.order_item_id = i.id AND v.status = 'posted')";
        $committed = AnalyticsFilter::committed();
        $sql = "SELECT {$key} AS k, {$label} AS label, {$extra},
                COUNT(DISTINCT CASE WHEN {$committed} THEN o.id END) AS orders,
                SUM(CASE WHEN {$committed} THEN i.quantity ELSE 0 END) AS qty,
                SUM(CASE WHEN {$committed} THEN {$inv} ELSE 0 END) AS invoiced,
                SUM(CASE WHEN {$committed} THEN i.fulfilled_quantity ELSE 0 END) AS dispatched,
                SUM(CASE WHEN o.status = 'cancelled' THEN i.quantity ELSE 0 END) AS cancelled_qty,
                COUNT(DISTINCT CASE WHEN o.status = 'cancelled' THEN o.id END) AS cancelled_orders,
                SUM(CASE WHEN {$committed} THEN " . self::GROSS . " ELSE 0 END) AS gross,
                SUM(CASE WHEN {$committed} THEN i.discount_amount + i.order_discount_share ELSE 0 END) AS discount,
                SUM(CASE WHEN {$committed} THEN i.taxable_value ELSE 0 END) AS taxable,
                SUM(CASE WHEN {$committed} THEN i.tax_amount ELSE 0 END) AS tax,
                SUM(CASE WHEN {$committed} THEN i.line_total ELSE 0 END) AS total
            {$base} AND (o.status = 'cancelled' OR {$committed})" . ($dim === 'variant' ? ' AND i.variant_id IS NOT NULL' : '') . "
            GROUP BY {$key} ORDER BY taxable DESC, qty DESC";
        $rows = [];
        $t = ['qty' => 0, 'invoiced' => 0, 'dispatched' => 0, 'cancelled_qty' => 0, 'gross' => 0, 'discount' => 0, 'taxable' => 0, 'tax' => 0, 'total' => 0];
        $raw = $this->db->select($sql, $p);
        $allTaxable = array_sum(array_map(static fn ($r) => self::m($r['taxable']), $raw));
        foreach ($raw as $r) {
            $row = ['name' => (string) $r['label']];
            if ($dim === 'product' || $dim === 'variant') {
                $row['sku'] = (string) ($r['sku'] ?? '');
            }
            if ($dim === 'variant') {
                $row['variant'] = (string) ($r['variant'] ?? '');
            }
            if ($dim === 'product') {
                $row['category'] = (string) ($r['category'] ?? '');
                $row['brand'] = (string) ($r['brand'] ?? '');
            }
            $row += ['orders' => (int) $r['orders'], 'qty' => self::q($r['qty']), 'invoiced' => self::q($r['invoiced']), 'dispatched' => self::q($r['dispatched']),
                'cancelled_qty' => self::q($r['cancelled_qty']), 'gross' => self::m($r['gross']), 'discount' => self::m($r['discount']), 'taxable' => self::m($r['taxable']),
                'tax' => self::m($r['tax']), 'total' => self::m($r['total']), 'share' => self::pct(self::m($r['taxable']), $allTaxable), '_id' => (int) $r['k']];
            foreach (['qty', 'invoiced', 'dispatched', 'cancelled_qty'] as $c) {
                $t[$c] += Qty::fromDb($r[$c]);
            }
            foreach (['gross', 'discount', 'taxable', 'tax', 'total'] as $c) {
                $t[$c] += $row[$c];
            }
            $rows[] = $row;
        }
        $cols = ['name' => ['label' => match ($dim) { 'product', 'variant' => 'Product', 'category' => 'Category', 'brand' => 'Brand', 'warehouse' => 'Warehouse' }]];
        if ($dim === 'variant') {
            $cols['variant'] = ['label' => 'Variant'];
        }
        if ($dim === 'product' || $dim === 'variant') {
            $cols['sku'] = ['label' => 'SKU'];
        }
        if ($dim === 'product') {
            $cols['category'] = ['label' => 'Category'];
            $cols['brand'] = ['label' => 'Brand'];
        }
        $cols += ['orders' => ['label' => 'Orders', 'type' => 'number'], 'qty' => ['label' => 'Ordered qty', 'type' => 'number'], 'invoiced' => ['label' => 'Invoiced qty', 'type' => 'number'],
            'dispatched' => ['label' => 'Dispatched qty', 'type' => 'number'], 'cancelled_qty' => ['label' => 'Cancelled qty', 'type' => 'number'],
            'gross' => ['label' => 'Gross value', 'type' => 'money', 'perm' => 'sales'], 'discount' => ['label' => 'Discounts', 'type' => 'money', 'perm' => 'sales'],
            'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'tax' => ['label' => 'Tax', 'type' => 'money', 'perm' => 'tax'],
            'total' => ['label' => 'Value incl. tax', 'type' => 'money', 'perm' => 'sales'], 'share' => ['label' => 'Share of taxable', 'type' => 'number', 'perm' => 'sales']];
        foreach (['qty', 'invoiced', 'dispatched', 'cancelled_qty'] as $c) {
            $t[$c] = Qty::toInput($t[$c]);
        }
        return ['columns' => $cols, 'rows' => $rows, 'totals' => ['name' => 'Total'] + $t + ['share' => $rows === [] ? '' : '100.0%'],
            'notice' => 'Committed orders (confirmed or later) by order date; cancelled quantities from cancelled orders in the same period. Invoiced = posted invoices; dispatched = posted dispatches. Values are the stored order-line snapshots (shipping and other charges are order-level and not included).'];
    }

    /** Order-level groups (customer, platform, seller account, GST registration). @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function orderGroups(array $user, array $f, string $dim): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        [$key, $label, $join] = match ($dim) {
            'customer' => ['COALESCE(o.customer_id, 0)', "MAX(c.customer_code) AS code, MAX(COALESCE(c.business_name, c.name)) AS label", 'LEFT JOIN sales_customers c ON c.id = o.customer_id'],
            'platform' => ["COALESCE(o.platform_id, 0) || ':' || CASE WHEN o.platform_id IS NULL THEN o.order_source ELSE '' END", 'MAX(pf.name) AS label, MAX(o.order_source) AS source, MAX(o.platform_id) AS pid', 'LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id'],
            'account' => ['COALESCE(o.seller_account_id, 0)', "MAX(COALESCE(sa.name, 'No seller account')) AS label, MAX(pf.name) AS platform", 'LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id'],
            'gst' => ['COALESCE(o.gst_registration_id, 0)', "MAX(COALESCE(g.gstin, 'No GST registration')) AS label, MAX(g.legal_name) AS legal", 'LEFT JOIN gst_registrations g ON g.id = o.gst_registration_id'],
        };
        if ($this->db->driver() === 'mysql') {
            $key = str_replace(" || ':' || ", ", ':', ", 'CONCAT(' . $key . ')');
        }
        $committed = AnalyticsFilter::committed();
        $inv = "(SELECT COALESCE(SUM(v.grand_total), 0) FROM sales_invoices v WHERE v.order_id = o.id AND v.status = 'posted')";
        $sql = "SELECT {$key} AS k, {$label},
                SUM(CASE WHEN o.status NOT IN ('draft') THEN 1 ELSE 0 END) AS orders,
                SUM(CASE WHEN {$committed} THEN 1 ELSE 0 END) AS committed,
                SUM(CASE WHEN o.status IN ('cancelled', 'rejected') THEN 1 ELSE 0 END) AS cancelled,
                SUM(CASE WHEN o.status = 'fulfilled' THEN 1 ELSE 0 END) AS fulfilled,
                SUM(CASE WHEN {$committed} THEN o.total_quantity ELSE 0 END) AS qty,
                SUM(CASE WHEN {$committed} THEN o.items_gross ELSE 0 END) AS gross,
                SUM(CASE WHEN {$committed} THEN o.item_discount_total + o.order_discount_amount ELSE 0 END) AS discount,
                SUM(CASE WHEN {$committed} THEN o.taxable_total ELSE 0 END) AS taxable,
                SUM(CASE WHEN {$committed} THEN o.tax_total ELSE 0 END) AS tax,
                SUM(CASE WHEN {$committed} THEN o.shipping_charges + o.other_charges ELSE 0 END) AS shipping,
                SUM(CASE WHEN {$committed} THEN o.grand_total ELSE 0 END) AS total,
                SUM(CASE WHEN {$committed} THEN {$inv} ELSE 0 END) AS invoiced
            FROM sales_orders o {$join} WHERE {$w} GROUP BY {$key} ORDER BY total DESC, orders DESC";
        $raw = $this->db->select($sql, $p);
        $all = array_sum(array_map(static fn ($r) => self::m($r['total']), $raw));
        $rows = [];
        $sumCols = ['orders', 'committed', 'cancelled', 'fulfilled'];
        $mCols = ['gross', 'discount', 'taxable', 'tax', 'shipping', 'total', 'invoiced'];
        $t = array_fill_keys(array_merge($sumCols, $mCols), 0) + ['qty' => 0];
        foreach ($raw as $r) {
            $row = match ($dim) {
                'customer' => ['code' => (string) ($r['code'] ?? ''), 'name' => (string) ($r['label'] ?? 'Walk-in / no customer')],
                'platform' => ['name' => self::channel($r['label'] ?? null, $r['source'] ?? null)],
                'account' => ['name' => (string) $r['label'], 'platform' => (string) ($r['platform'] ?? '')],
                'gst' => ['name' => (string) $r['label'], 'legal' => (string) ($r['legal'] ?? '')],
            };
            foreach ($sumCols as $c) {
                $row[$c] = (int) $r[$c];
                $t[$c] += (int) $r[$c];
            }
            $row['qty'] = self::q($r['qty']);
            $t['qty'] += Qty::fromDb($r['qty']);
            foreach ($mCols as $c) {
                $row[$c] = self::m($r[$c]);
                $t[$c] += $row[$c];
            }
            $row['aov'] = $row['committed'] > 0 ? intdiv($row['total'], $row['committed']) : 0;
            $row['cancel_rate'] = self::pct($row['cancelled'], $row['orders']);
            $row['share'] = self::pct($row['total'], $all);
            $row['_id'] = $dim === 'platform' ? (string) $r['k'] : (int) $r['k'];
            $rows[] = $row;
        }
        $cols = match ($dim) {
            'customer' => ['code' => ['label' => 'Customer code'], 'name' => $this->customerCol()],
            'platform' => ['name' => ['label' => 'Platform / channel']],
            'account' => ['name' => ['label' => 'Seller account'], 'platform' => ['label' => 'Platform']],
            'gst' => ['name' => ['label' => 'GSTIN'], 'legal' => ['label' => 'Legal name']],
        };
        $cols += ['orders' => ['label' => 'Orders', 'type' => 'number'], 'committed' => ['label' => 'Committed', 'type' => 'number'], 'cancelled' => ['label' => 'Cancelled / rejected', 'type' => 'number'],
            'fulfilled' => ['label' => 'Fulfilled', 'type' => 'number'], 'qty' => ['label' => 'Quantity', 'type' => 'number']] + self::valueCols(true)
            + ['invoiced' => ['label' => 'Invoiced value', 'type' => 'money', 'perm' => 'sales'], 'aov' => ['label' => 'Avg order value', 'type' => 'money', 'perm' => 'sales'],
            'cancel_rate' => ['label' => 'Cancellation rate', 'type' => 'number'], 'share' => ['label' => 'Contribution', 'type' => 'number', 'perm' => 'sales']];
        $tot = ['name' => 'Total'] + $t;
        $tot['qty'] = Qty::toInput($t['qty']);
        $tot['aov'] = $t['committed'] > 0 ? intdiv($t['total'], $t['committed']) : 0;
        $tot['cancel_rate'] = self::pct($t['cancelled'], $t['orders']);
        $tot['share'] = $rows === [] ? '' : '100.0%';
        return ['columns' => $cols, 'rows' => $rows, 'totals' => $tot,
            'notice' => 'Orders: all orders except drafts, by order date. Values and quantities: committed orders only. Invoiced value: posted invoices of those orders. Contribution = share of the committed order value. Marketplace commissions and settlements are not deducted (Phase 10).'];
    }

    // ------------------------------------------------------------------ operations

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function statuses(array $user, array $f): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $rows = [];
        foreach (['status' => ['Order status', SalesOrderService::STATUSES], 'payment_status' => ['Payment status', SalesOrderService::PAYMENT], 'fulfillment_status' => ['Fulfillment status', SalesOrderService::FULFILLMENT]] as $col => [$label, $names]) {
            $found = [];
            foreach ($this->db->select("SELECT o.{$col} AS s, COUNT(*) AS n, SUM(o.total_quantity) AS q, SUM(o.grand_total) AS g FROM sales_orders o WHERE {$w} GROUP BY o.{$col}", $p) as $r) {
                $found[(string) $r['s']] = $r;
            }
            foreach ($names as $k => $name) {
                if (!isset($found[$k])) {
                    continue;
                }
                $rows[] = ['dimension' => $label, 'status' => $name, 'orders' => (int) $found[$k]['n'], 'qty' => self::q($found[$k]['q']), 'total' => self::m($found[$k]['g'])];
            }
        }
        return ['columns' => ['dimension' => ['label' => 'Status type'], 'status' => ['label' => 'Status'], 'orders' => ['label' => 'Orders', 'type' => 'number'],
            'qty' => ['label' => 'Quantity', 'type' => 'number'], 'total' => ['label' => 'Order value', 'type' => 'money', 'perm' => 'sales']], 'rows' => $rows,
            'notice' => 'All orders of the period (by order date) in every status, so values here include drafts and cancelled orders. Payment status is what is recorded on the order — not bank receipts.'];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function cancellations(array $user, array $f, array $limit): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $w .= " AND o.status IN ('cancelled', 'rejected')";
        $from = "FROM sales_orders o LEFT JOIN sales_customers c ON c.id = o.customer_id LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id LEFT JOIN users u ON u.id = o.cancelled_by WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $all = (int) $this->db->scalar('SELECT COUNT(*) FROM sales_orders o WHERE ' . AnalyticsFilter::orders($user, $f)[0] . " AND o.status <> 'draft'", AnalyticsFilter::orders($user, $f)[1]);
        $tot = $this->db->first("SELECT SUM(o.total_quantity) q, SUM(o.grand_total) g {$from}", $p) ?? [];
        $rows = [];
        foreach ($this->db->select("SELECT o.id, o.order_number, o.order_date, o.status, o.cancelled_at, o.cancel_reason, o.external_cancelled, o.order_source, o.total_quantity, o.grand_total, pf.name AS platform,
                c.customer_code, c.name AS cname, c.business_name, u.name AS by_name {$from} ORDER BY o.order_date DESC, o.id DESC LIMIT {$limit[0]} OFFSET {$limit[1]}", $p) as $o) {
            $rows[] = ['order' => $o['order_number'], 'date' => $o['order_date'], 'status' => SalesOrderService::STATUSES[$o['status']], 'when' => $o['cancelled_at'] ? format_datetime($o['cancelled_at']) : '',
                'by' => (int) $o['external_cancelled'] ? 'Marketplace' : (string) ($o['by_name'] ?? ''), 'reason' => (string) ($o['cancel_reason'] ?? ''),
                'channel' => self::channel($o['platform'], $o['order_source']), 'code' => $o['customer_code'] ?? '', 'customer' => self::customerName($o['cname'], $o['business_name']),
                'qty' => self::q($o['total_quantity']), 'total' => self::m($o['grand_total']), '_links' => self::links((int) $o['id'])];
        }
        return ['columns' => ['order' => ['label' => 'Order'], 'date' => ['label' => 'Order date', 'type' => 'date'], 'status' => ['label' => 'Status'], 'when' => ['label' => 'Cancelled at'],
            'by' => ['label' => 'Cancelled by'], 'reason' => ['label' => 'Reason'], 'channel' => ['label' => 'Platform / channel'], 'code' => ['label' => 'Customer code', 'perm' => 'customer'],
            'customer' => $this->customerCol(), 'qty' => ['label' => 'Quantity', 'type' => 'number'], 'total' => ['label' => 'Order value', 'type' => 'money', 'perm' => 'sales']],
            'rows' => $rows, 'total' => $total, 'totals' => ['order' => 'Total', 'qty' => self::q($tot['q'] ?? 0), 'total' => self::m($tot['g'] ?? 0)],
            'notice' => 'Cancellation rate for the period: ' . (self::pct($total, $all) ?: '0.0%') . " ({$total} of {$all} non-draft orders). Returns and refunds after delivery are Phase 10."];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function fulfillment(array $user, array $f, array $limit): array
    {
        [$w, $p] = AnalyticsFilter::orders($user, $f);
        $w .= ' AND ' . AnalyticsFilter::committed();
        $from = "FROM sales_orders o LEFT JOIN warehouses w ON w.id = o.warehouse_id WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $shipped = "'" . implode("', '", AnalyticsFilter::SHIPPED) . "'";
        $sql = "SELECT o.id, o.order_number, o.order_date, o.status, o.fulfillment_stage, o.confirmed_at, o.total_quantity, w.code AS warehouse,
                (SELECT COALESCE(SUM(ri.quantity - ri.qty_fulfilled - ri.qty_released), 0) FROM sales_order_warehouse_allocations a JOIN inventory_reservation_items ri ON ri.id = a.reservation_item_id
                    JOIN sales_order_items si ON si.id = a.item_id WHERE si.order_id = o.id AND ri.status IN ('active', 'partially_fulfilled')) AS reserved,
                (SELECT COALESCE(SUM(pi.picked_quantity), 0) FROM sales_picking_items pi JOIN sales_picking_tasks t ON t.id = pi.task_id WHERE t.order_id = o.id AND t.status <> 'cancelled') AS picked,
                (SELECT COALESCE(SUM(k.quantity), 0) FROM sales_packing_items k JOIN sales_packing_records pk ON pk.id = k.package_id WHERE pk.order_id = o.id AND pk.status <> 'cancelled') AS packed,
                (SELECT COALESCE(SUM(di.quantity), 0) FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE d.order_id = o.id AND d.status IN ({$shipped})) AS dispatched,
                (SELECT COALESCE(SUM(di.delivered_quantity), 0) FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id WHERE d.order_id = o.id AND d.status = 'delivered') AS delivered,
                (SELECT MAX(d.posted_at) FROM sales_dispatches d WHERE d.order_id = o.id AND d.status IN ({$shipped})) AS last_dispatch
            {$from} ORDER BY o.order_date DESC, o.id DESC LIMIT {$limit[0]} OFFSET {$limit[1]}";
        $rows = [];
        foreach ($this->db->select($sql, $p) as $o) {
            $ordered = Qty::fromDb($o['total_quantity']);
            $disp = Qty::fromDb($o['dispatched']);
            $days = '';
            if ($o['status'] === 'fulfilled' && $o['confirmed_at'] && $o['last_dispatch']) {
                $days = number_format(max(0, strtotime((string) $o['last_dispatch']) - strtotime((string) $o['confirmed_at'])) / 86400, 1);
            }
            $rows[] = ['order' => $o['order_number'], 'date' => $o['order_date'], 'warehouse' => $o['warehouse'] ?? '', 'stage' => FulfillmentService::STAGES[$o['fulfillment_stage']] ?? $o['fulfillment_stage'],
                'ordered' => Qty::toInput($ordered), 'reserved' => self::q($o['reserved']), 'picked' => self::q($o['picked']), 'packed' => self::q($o['packed']), 'dispatched' => Qty::toInput($disp),
                'delivered' => self::q($o['delivered']), 'pending' => Qty::toInput(max(0, $ordered - $disp)), 'days' => $days, '_links' => self::links((int) $o['id'])];
        }
        return ['columns' => ['order' => ['label' => 'Order'], 'date' => ['label' => 'Order date', 'type' => 'date'], 'warehouse' => ['label' => 'Warehouse'], 'stage' => ['label' => 'Stage'],
            'ordered' => ['label' => 'Ordered', 'type' => 'number'], 'reserved' => ['label' => 'Reserved', 'type' => 'number'], 'picked' => ['label' => 'Picked', 'type' => 'number'],
            'packed' => ['label' => 'Packed', 'type' => 'number'], 'dispatched' => ['label' => 'Dispatched', 'type' => 'number'], 'delivered' => ['label' => 'Delivered', 'type' => 'number'],
            'pending' => ['label' => 'Pending', 'type' => 'number'], 'days' => ['label' => 'Days to fulfil', 'type' => 'number']], 'rows' => $rows, 'total' => $total,
            'notice' => 'Committed orders by order date. Pending = ordered − dispatched. Days to fulfil = from confirmation to the last posted dispatch of fully dispatched orders.'];
    }

    /** Dispatch WHERE: order scope and filters (not the order date), dispatch date. @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public static function dispatchWhere(array $user, array $f): array
    {
        $g = $f;
        $g['status'] = '';
        $g['warehouse'] = '';
        [$w, $p] = AnalyticsFilter::orders($user, $g, false);
        $w .= ' AND COALESCE(d.dispatch_date, ' . (App::db()->driver() === 'mysql' ? 'DATE(d.created_at)' : 'substr(d.created_at, 1, 10)') . ') BETWEEN ? AND ?';
        array_push($p, $f['from'], $f['to']);
        if (($f['warehouse'] ?? '') !== '') {
            $w .= ' AND d.warehouse_id = ?';
            $p[] = $f['warehouse'];
        }
        return [$w, $p];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function dispatches(array $user, array $f, array $limit, bool $delivery): array
    {
        [$w, $p] = self::dispatchWhere($user, $f);
        if ($delivery) {
            $w .= " AND d.status IN ('" . implode("', '", AnalyticsFilter::SHIPPED) . "')";
        } else {
            $w .= " AND d.status <> 'cancelled'";
        }
        if ($f['q'] !== '') {
            $w .= ' AND (d.dispatch_no LIKE ? OR d.awb_number LIKE ? OR o.order_number LIKE ?)';
            array_push($p, '%' . $f['q'] . '%', '%' . $f['q'] . '%', '%' . $f['q'] . '%');
        }
        $from = "FROM sales_dispatches d JOIN sales_orders o ON o.id = d.order_id JOIN warehouses w ON w.id = d.warehouse_id LEFT JOIN sales_shipping_providers sp ON sp.id = d.provider_id
            LEFT JOIN sales_shipments s ON s.dispatch_id = d.id WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $rows = [];
        $onTime = 0;
        $late = 0;
        $delivered = 0;
        $days = [];
        foreach ($this->db->select("SELECT d.id, d.dispatch_no, d.dispatch_date, d.status, d.shipping_mode, d.awb_number, d.shipping_charges, d.expected_delivery_date, d.actual_delivery_date,
                o.id AS order_id, o.order_number, w.code AS warehouse, sp.name AS provider, s.tracking_status,
                (SELECT COALESCE(SUM(di.quantity), 0) FROM sales_dispatch_items di WHERE di.dispatch_id = d.id) AS qty,
                (SELECT COUNT(*) FROM sales_dispatch_packages dp WHERE dp.dispatch_id = d.id) AS packages
                {$from} ORDER BY COALESCE(d.dispatch_date, d.created_at) DESC, d.id DESC LIMIT {$limit[0]} OFFSET {$limit[1]}", $p) as $d) {
            $row = ['dispatch' => $d['dispatch_no'], 'date' => $d['dispatch_date'] ?? '', 'order' => $d['order_number'], 'warehouse' => $d['warehouse'], 'provider' => $d['provider'] ?? (DispatchService::MODES[$d['shipping_mode']] ?? ''),
                'awb' => $d['awb_number'] ?? '', 'packages' => (int) $d['packages'], 'qty' => self::q($d['qty']), 'status' => DispatchService::STATUSES[$d['status']] ?? $d['status'],
                'tracking' => DispatchService::TRACKING[$d['tracking_status'] ?? ''] ?? '', 'expected' => $d['expected_delivery_date'] ?? '', 'delivered' => $d['actual_delivery_date'] ?? '',
                '_links' => self::links((int) $d['order_id'], null, (int) $d['id'])];
            if ($delivery) {
                $row['days'] = '';
                $row['on_time'] = '';
                if ($d['actual_delivery_date'] && $d['dispatch_date']) {
                    $n = (int) round((strtotime((string) $d['actual_delivery_date']) - strtotime((string) $d['dispatch_date'])) / 86400);
                    $row['days'] = (string) $n;
                    $days[] = $n;
                    $delivered++;
                    if ($d['expected_delivery_date']) {
                        $ok = $d['actual_delivery_date'] <= $d['expected_delivery_date'];
                        $row['on_time'] = $ok ? 'On time' : 'Late';
                        $ok ? $onTime++ : $late++;
                    }
                } elseif ($d['status'] === 'failed') {
                    $row['on_time'] = 'Failed';
                } elseif ($d['expected_delivery_date'] && $d['expected_delivery_date'] < BusinessDate::today()) {
                    $row['on_time'] = 'Overdue';
                }
            } else {
                $row['charges'] = self::m($d['shipping_charges']);
            }
            $rows[] = $row;
        }
        $cols = ['dispatch' => ['label' => 'Dispatch'], 'date' => ['label' => 'Dispatch date', 'type' => 'date'], 'order' => ['label' => 'Order'], 'warehouse' => ['label' => 'Warehouse'],
            'provider' => ['label' => 'Provider / mode'], 'awb' => ['label' => 'AWB'], 'packages' => ['label' => 'Packages', 'type' => 'number'], 'qty' => ['label' => 'Quantity', 'type' => 'number'],
            'status' => ['label' => 'Status'], 'tracking' => ['label' => 'Tracking'], 'expected' => ['label' => 'Expected', 'type' => 'date'], 'delivered' => ['label' => 'Delivered', 'type' => 'date']];
        if ($delivery) {
            $cols += ['days' => ['label' => 'Days in transit', 'type' => 'number'], 'on_time' => ['label' => 'On time']];
            $notice = 'Shipped dispatches by dispatch date. Delivered = confirmed by a user (never automatic); days in transit = delivery date − dispatch date. '
                . ($delivered > 0 ? 'On this page: ' . $delivered . ' delivered, average ' . number_format(array_sum($days) / count($days), 1) . ' days' . ($onTime + $late > 0 ? ', ' . self::pct($onTime, $onTime + $late) . ' on time.' : '.') : '');
        } else {
            $cols['charges'] = ['label' => 'Shipping charges (entered)', 'type' => 'money', 'perm' => 'sales', 'field' => [DispatchService::MODULE, 'shipping_charges']];
            $notice = 'Dispatches (not cancelled) by dispatch date — drafts by creation date. Shipping charges are the amounts entered on the dispatch, not verified courier invoices.';
        }
        return ['columns' => $cols, 'rows' => $rows, 'total' => $total, 'notice' => $notice];
    }

    // ------------------------------------------------------------------ discounts and tax

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function discounts(array $user, array $f): array
    {
        $group = isset(self::GROUPS['discounts'][$f['group']]) ? $f['group'] : 'product';
        if ($group === 'customer' && !self::can($user, 'view_customer_analytics')) {
            $group = 'product';
        }
        [$w, $p] = AnalyticsFilter::items($user, $f);
        $concat = $this->db->driver() === 'mysql';
        [$key, $label, $join] = match ($group) {
            'product' => ['i.product_id', 'MAX(i.product_name)', ''],
            'platform' => ["COALESCE(o.platform_id, 0)", "MAX(COALESCE(pf.name, 'No platform'))", 'LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id'],
            'account' => ['COALESCE(o.seller_account_id, 0)', "MAX(COALESCE(sa.name, 'No seller account'))", 'LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id'],
            'category' => ['COALESCE(pcr.id, 0)', "MAX(COALESCE(pcr.name, 'Uncategorised'))", 'LEFT JOIN product_categories pcx ON pcx.id = p.category_id LEFT JOIN product_categories pcr ON pcr.id = COALESCE(pcx.parent_id, pcx.id)'],
            'customer' => ['COALESCE(o.customer_id, 0)', $concat ? "MAX(CONCAT(c.customer_code, ' · ', COALESCE(c.business_name, c.name)))" : "MAX(c.customer_code || ' · ' || COALESCE(c.business_name, c.name))", 'LEFT JOIN sales_customers c ON c.id = o.customer_id'],
        };
        $rows = [];
        $t = ['gross' => 0, 'item' => 0, 'order' => 0, 'discount' => 0, 'taxable' => 0, 'lines' => 0, 'discounted' => 0];
        foreach ($this->db->select("SELECT {$label} AS label, COUNT(*) AS lines, SUM(CASE WHEN i.discount_amount + i.order_discount_share > 0 THEN 1 ELSE 0 END) AS discounted,
                SUM(" . self::GROSS . ") AS gross, SUM(i.discount_amount) AS item_d, SUM(i.order_discount_share) AS order_d, SUM(i.taxable_value) AS taxable
                FROM sales_order_items i JOIN sales_orders o ON o.id = i.order_id LEFT JOIN products p ON p.id = i.product_id {$join}
                WHERE {$w} AND " . AnalyticsFilter::committed() . " GROUP BY {$key} ORDER BY SUM(i.discount_amount + i.order_discount_share) DESC", $p) as $r) {
            $row = ['name' => (string) ($r['label'] ?? '—'), 'lines' => (int) $r['lines'], 'discounted' => (int) $r['discounted'], 'gross' => self::m($r['gross']), 'item' => self::m($r['item_d']),
                'order' => self::m($r['order_d'])];
            $row['discount'] = $row['item'] + $row['order'];
            $row['taxable'] = self::m($r['taxable']);
            $row['rate'] = self::pct($row['discount'], $row['gross']);
            foreach ($t as $k => $_) {
                $t[$k] += $row[$k];
            }
            $rows[] = $row;
        }
        $nameCol = $group === 'customer' ? $this->customerCol() : ['label' => self::GROUPS['discounts'][$group]];
        return ['columns' => ['name' => $nameCol, 'lines' => ['label' => 'Order lines', 'type' => 'number'], 'discounted' => ['label' => 'Discounted lines', 'type' => 'number'],
            'gross' => ['label' => 'Gross value', 'type' => 'money', 'perm' => 'sales'], 'item' => ['label' => 'Item discounts', 'type' => 'money', 'perm' => 'sales'],
            'order' => ['label' => 'Order discounts (share)', 'type' => 'money', 'perm' => 'sales'], 'discount' => ['label' => 'Total discounts', 'type' => 'money', 'perm' => 'sales'],
            'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'rate' => ['label' => 'Discount % of gross', 'type' => 'number', 'perm' => 'sales']],
            'rows' => $rows, 'totals' => ['name' => 'Total'] + $t + ['rate' => self::pct($t['discount'], $t['gross'])],
            'notice' => 'Committed orders by order date. Item discounts are given on a line; order discounts are spread over the lines by net value (as stored on each line).'];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function tax(array $user, array $f): array
    {
        $group = isset(self::GROUPS['tax'][$f['group']]) ? $f['group'] : 'gst';
        $rows = [];
        $t = ['taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0, 'tax' => 0, 'docs' => 0];
        if ($group === 'orders') {
            [$w, $p] = AnalyticsFilter::orders($user, $f);
            $sql = "SELECT COALESCE(g.gstin, 'No GST registration') AS label, o.supply_type AS supply, '' AS rate, COUNT(*) AS docs, SUM(o.taxable_total) AS taxable, SUM(o.cgst_total) AS cgst, SUM(o.sgst_total) AS sgst,
                SUM(o.igst_total) AS igst, SUM(o.cess_total) AS cess, SUM(o.tax_total) AS tax FROM sales_orders o LEFT JOIN gst_registrations g ON g.id = o.gst_registration_id
                WHERE {$w} AND " . AnalyticsFilter::committed() . ' GROUP BY g.gstin, o.supply_type ORDER BY g.gstin, o.supply_type';
        } else {
            [$w, $p] = self::invoiceWhere($user, $f);
            [$iw, $ip] = AnalyticsFilter::itemConditions($f, 'ii', 'p');
            $p = array_merge($p, $ip);
            $byRate = $group === 'rate';
            $taxSum = static fn (string $type): string => "SUM((SELECT COALESCE(SUM(x.amount), 0) FROM sales_invoice_item_taxes x WHERE x.item_id = ii.id AND x.tax_type = '{$type}'))";
            $sql = 'SELECT ' . ($byRate ? "'All GSTINs' AS label, ii.tax_rate AS rate" : 'g.gstin AS label, \'\' AS rate') . ", v.supply_type AS supply, COUNT(DISTINCT v.id) AS docs, SUM(ii.taxable_value) AS taxable,
                {$taxSum('cgst')} AS cgst, {$taxSum('sgst')} AS sgst, {$taxSum('igst')} AS igst, {$taxSum('cess')} AS cess, SUM(ii.tax_amount) AS tax
                FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id JOIN sales_orders o ON o.id = v.order_id JOIN gst_registrations g ON g.id = v.gst_registration_id
                LEFT JOIN products p ON p.id = ii.product_id WHERE {$w}{$iw} GROUP BY " . ($byRate ? 'ii.tax_rate, v.supply_type ORDER BY ii.tax_rate, v.supply_type' : 'g.gstin, v.supply_type ORDER BY g.gstin, v.supply_type');
        }
        foreach ($this->db->select($sql, $p) as $r) {
            $row = ['name' => (string) $r['label'], 'rate' => $r['rate'] === '' || $r['rate'] === null ? '' : rtrim(rtrim(number_format((float) $r['rate'], 4, '.', ''), '0'), '.') . '%',
                'supply' => ['intra_state' => 'Intra-state', 'inter_state' => 'Inter-state', 'unknown' => 'Unknown'][$r['supply']] ?? (string) $r['supply'], 'docs' => (int) $r['docs']];
            foreach (['taxable', 'cgst', 'sgst', 'igst', 'cess', 'tax'] as $c) {
                $row[$c] = self::m($r[$c]);
                $t[$c] += $row[$c];
            }
            $t['docs'] += $row['docs'];
            $rows[] = $row;
        }
        $cols = ['name' => ['label' => $group === 'rate' ? 'Scope' : 'GSTIN']];
        if ($group === 'rate') {
            $cols['rate'] = ['label' => 'Tax rate'];
        }
        $cols += ['supply' => ['label' => 'Supply'], 'docs' => ['label' => $group === 'orders' ? 'Orders' : 'Invoices', 'type' => 'number'],
            'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'cgst' => ['label' => 'CGST', 'type' => 'money', 'perm' => 'tax'],
            'sgst' => ['label' => 'SGST / UTGST', 'type' => 'money', 'perm' => 'tax'], 'igst' => ['label' => 'IGST', 'type' => 'money', 'perm' => 'tax'],
            'cess' => ['label' => 'Cess', 'type' => 'money', 'perm' => 'tax'], 'tax' => ['label' => 'Total tax', 'type' => 'money', 'perm' => 'tax']];
        return ['columns' => $cols, 'rows' => $rows, 'totals' => ['name' => 'Total'] + $t,
            'notice' => ($group === 'orders' ? 'Committed orders by order date, from the tax stored on each order (estimate of tax on booked sales).' : 'Posted invoices by invoice date, from the CGST / SGST / IGST / cess rows stored on each invoice line — never recalculated with today\'s rates.')
                . ' Shipping and other charges carry no tax in this system yet. This is a summary for review, not a GST return or reconciliation (Phase 13).'];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed> */
    private function hsn(array $user, array $f): array
    {
        [$w, $p] = self::invoiceWhere($user, $f);
        [$iw, $ip] = AnalyticsFilter::itemConditions($f, 'ii', 'p');
        $taxSum = static fn (string $type): string => "SUM((SELECT COALESCE(SUM(x.amount), 0) FROM sales_invoice_item_taxes x WHERE x.item_id = ii.id AND x.tax_type = '{$type}'))";
        $rows = [];
        $t = ['qty' => 0, 'taxable' => 0, 'cgst' => 0, 'sgst' => 0, 'igst' => 0, 'cess' => 0, 'tax' => 0, 'total' => 0];
        foreach ($this->db->select("SELECT COALESCE(NULLIF(ii.hsn_code, ''), 'Not set') AS hsn, ii.unit, ii.tax_rate, SUM(ii.quantity) AS qty, SUM(ii.taxable_value) AS taxable,
                {$taxSum('cgst')} AS cgst, {$taxSum('sgst')} AS sgst, {$taxSum('igst')} AS igst, {$taxSum('cess')} AS cess, SUM(ii.tax_amount) AS tax, SUM(ii.line_total) AS total
                FROM sales_invoice_items ii JOIN sales_invoices v ON v.id = ii.invoice_id JOIN sales_orders o ON o.id = v.order_id LEFT JOIN products p ON p.id = ii.product_id
                WHERE {$w}{$iw} GROUP BY COALESCE(NULLIF(ii.hsn_code, ''), 'Not set'), ii.unit, ii.tax_rate ORDER BY hsn, ii.tax_rate", array_merge($p, $ip)) as $r) {
            $row = ['hsn' => (string) $r['hsn'], 'unit' => (string) $r['unit'], 'rate' => rtrim(rtrim(number_format((float) $r['tax_rate'], 4, '.', ''), '0'), '.') . '%', 'qty' => self::q($r['qty'])];
            $t['qty'] += Qty::fromDb($r['qty']);
            foreach (['taxable', 'cgst', 'sgst', 'igst', 'cess', 'tax', 'total'] as $c) {
                $row[$c] = self::m($r[$c]);
                $t[$c] += $row[$c];
            }
            $rows[] = $row;
        }
        $t['qty'] = Qty::toInput($t['qty']);
        return ['columns' => ['hsn' => ['label' => 'HSN / SAC'], 'unit' => ['label' => 'Unit'], 'rate' => ['label' => 'Rate'], 'qty' => ['label' => 'Quantity', 'type' => 'number'],
            'taxable' => ['label' => 'Taxable value', 'type' => 'money', 'perm' => 'sales'], 'cgst' => ['label' => 'CGST', 'type' => 'money', 'perm' => 'tax'], 'sgst' => ['label' => 'SGST', 'type' => 'money', 'perm' => 'tax'],
            'igst' => ['label' => 'IGST', 'type' => 'money', 'perm' => 'tax'], 'cess' => ['label' => 'Cess', 'type' => 'money', 'perm' => 'tax'], 'tax' => ['label' => 'Total tax', 'type' => 'money', 'perm' => 'tax'],
            'total' => ['label' => 'Value incl. tax', 'type' => 'money', 'perm' => 'sales']], 'rows' => $rows, 'totals' => ['hsn' => 'Total'] + $t,
            'notice' => 'Posted invoice lines by invoice date with the HSN code and rate stored on the invoice. Lines without an HSN code are shown as "Not set". Prepared for review; GST returns are Phase 13.'];
    }

    // ------------------------------------------------------------------ finance (preliminary)

    /** @param array<string, mixed> $user @param array<string, mixed> $f @param array{0: int, 1: int} $limit @return array<string, mixed> */
    private function outstanding(array $user, array $f, array $limit): array
    {
        [$w, $p] = self::invoiceWhere($user, $f);
        $w .= " AND o.payment_status NOT IN ('paid', 'refunded')";
        $from = "FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id LEFT JOIN sales_customers c ON c.id = v.customer_id WHERE {$w}";
        $total = (int) $this->db->scalar("SELECT COUNT(*) {$from}", $p);
        $tot = $this->db->first("SELECT SUM(v.grand_total) g FROM sales_invoices v JOIN sales_orders o ON o.id = v.order_id WHERE {$w}", $p) ?? [];
        $today = BusinessDate::today();
        $rows = [];
        foreach ($this->db->select("SELECT v.id, v.invoice_number, v.invoice_date, v.grand_total, o.id AS order_id, o.order_number, o.payment_status, c.customer_code, c.name AS cname, c.business_name
                {$from} ORDER BY v.invoice_date, v.id LIMIT {$limit[0]} OFFSET {$limit[1]}", $p) as $v) {
            $age = (int) round((strtotime($today) - strtotime((string) $v['invoice_date'])) / 86400);
            $rows[] = ['invoice' => $v['invoice_number'], 'date' => $v['invoice_date'], 'age' => (string) $age, 'bucket' => $age <= 30 ? '0–30 days' : ($age <= 60 ? '31–60 days' : ($age <= 90 ? '61–90 days' : 'Over 90 days')),
                'order' => $v['order_number'], 'code' => $v['customer_code'] ?? '', 'customer' => self::customerName($v['cname'], $v['business_name']),
                'payment' => SalesOrderService::PAYMENT[$v['payment_status']] ?? $v['payment_status'], 'total' => self::m($v['grand_total']),
                '_links' => self::links((int) $v['order_id'], (int) $v['id'])];
        }
        return ['columns' => ['invoice' => ['label' => 'Invoice'], 'date' => ['label' => 'Invoice date', 'type' => 'date'], 'age' => ['label' => 'Days since invoice', 'type' => 'number'],
            'bucket' => ['label' => 'Age'], 'order' => ['label' => 'Order'], 'code' => ['label' => 'Customer code', 'perm' => 'customer'], 'customer' => $this->customerCol(),
            'payment' => ['label' => 'Payment status (recorded)'], 'total' => ['label' => 'Invoice value', 'type' => 'money', 'perm' => 'sales']],
            'rows' => $rows, 'total' => $total, 'totals' => ['invoice' => 'Total', 'total' => self::m($tot['g'] ?? 0)],
            'notice' => 'Posted invoices whose order is not marked "Paid", using the payment status recorded on the order. No payment receipts are recorded in the system yet, so partly paid invoices show their full value and nothing here is matched to the bank. Receivables accounting is Phase 12.'];
    }

    /**
     * Estimated profitability of dispatched goods: sales value of the dispatched quantity (the order line's taxable
     * value pro rata) against the cost the Phase 7 ledger posted for that dispatch line. Lines without a posted cost
     * (non-stock items) are shown but left out of the margin.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array<string, mixed>
     */
    private function profitability(array $user, array $f): array
    {
        $group = isset(self::GROUPS['profitability'][$f['group']]) ? $f['group'] : 'product';
        $rows = [];
        foreach ($this->profitRows($user, $f, $group) as $r) {
            $rows[] = $r;
        }
        $t = ['qty' => 0, 'sales' => 0, 'sales_costed' => 0, 'cost' => 0, 'profit' => 0, 'uncosted' => 0];
        foreach ($rows as $r) {
            $t['qty'] += Qty::fromDb($r['qty']);
            $t['uncosted'] += Qty::fromDb($r['uncosted']);
            foreach (['sales', 'sales_costed', 'cost', 'profit'] as $c) {
                $t[$c] += $r[$c];
            }
        }
        $t['qty'] = Qty::toInput($t['qty']);
        $t['uncosted'] = Qty::toInput($t['uncosted']);
        $t['margin'] = self::pct($t['profit'], $t['sales_costed']);
        $ship = (new SalesAnalyticsService($this->db))->recordedShippingCharges($user, $f);
        return ['columns' => ['name' => ['label' => self::GROUPS['profitability'][$group]], 'qty' => ['label' => 'Dispatched qty', 'type' => 'number'],
            'sales' => ['label' => 'Sales value (excl. tax)', 'type' => 'money', 'perm' => 'sales'], 'uncosted' => ['label' => 'Qty without cost', 'type' => 'number'],
            'sales_costed' => ['label' => 'Sales value with cost', 'type' => 'money', 'perm' => 'sales'], 'cost' => ['label' => 'Cost of goods (inventory)', 'type' => 'money', 'perm' => 'cost'],
            'profit' => ['label' => 'Estimated gross profit', 'type' => 'money', 'perm' => 'margin'], 'margin' => ['label' => 'Estimated margin', 'type' => 'number', 'perm' => 'margin']],
            'rows' => $rows, 'totals' => ['name' => 'Total'] + $t,
            'notice' => 'ESTIMATE — dispatched goods (posted dispatches, by dispatch date). Sales value = the order line\'s taxable value for the dispatched quantity (tax is not income). Cost = the value the inventory ledger posted for the same dispatch line (the warehouse\'s valuation method). '
                . 'Estimated gross profit = sales value with cost − cost of goods. Not deducted: marketplace commissions and fees (no verified records before Phase 10), courier costs'
                . ($ship > 0 && self::can($user, 'view_sales_values') ? ' (shipping charges entered on these dispatches: ' . Money::format($ship) . ', unverified)' : '')
                . ', returns and overheads. Not net profit; financial statements are Phase 12.'];
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $f @return list<array<string, mixed>> */
    public function profitRows(array $user, array $f, string $group): array
    {
        [$w, $p] = self::dispatchWhere($user, $f);
        [$iw, $ip] = AnalyticsFilter::itemConditions($f);
        $w .= " AND d.status IN ('" . implode("', '", AnalyticsFilter::SHIPPED) . "')" . $iw;
        $p = array_merge($p, $ip);
        [$key, $label, $join] = match ($group) {
            'product' => ['i.product_id', 'MAX(i.product_name)', ''],
            'category' => ['COALESCE(pcr.id, 0)', "MAX(COALESCE(pcr.name, 'Uncategorised'))", 'LEFT JOIN product_categories pcx ON pcx.id = p.category_id LEFT JOIN product_categories pcr ON pcr.id = COALESCE(pcx.parent_id, pcx.id)'],
            'brand' => ['COALESCE(p.brand_id, 0)', "MAX(COALESCE(pb.name, 'No brand'))", 'LEFT JOIN product_brands pb ON pb.id = p.brand_id'],
            'platform' => ["COALESCE(o.platform_id, 0)", "MAX(COALESCE(pf.name, 'No platform'))", 'LEFT JOIN ecommerce_platforms pf ON pf.id = o.platform_id'],
            'account' => ['COALESCE(o.seller_account_id, 0)', "MAX(COALESCE(sa.name, 'No seller account'))", 'LEFT JOIN ecommerce_seller_accounts sa ON sa.id = o.seller_account_id'],
        };
        $cost = "(SELECT -SUM(m.total_cost) FROM inventory_stock_movements m WHERE m.source_type = 'outward' AND m.source_line_id = di.entry_item_id AND m.qty_out > 0)";
        $sales = '(di.quantity * 1.0 * i.taxable_value / i.quantity)';
        $rows = [];
        foreach ($this->db->select("SELECT {$key} AS k, {$label} AS label, SUM(di.quantity) AS qty, SUM({$sales}) AS sales,
                SUM(CASE WHEN {$cost} IS NOT NULL THEN {$sales} ELSE 0 END) AS sales_costed, SUM(COALESCE({$cost}, 0)) AS cost,
                SUM(CASE WHEN {$cost} IS NULL THEN di.quantity ELSE 0 END) AS uncosted
                FROM sales_dispatch_items di JOIN sales_dispatches d ON d.id = di.dispatch_id JOIN sales_orders o ON o.id = d.order_id JOIN sales_order_items i ON i.id = di.order_item_id
                LEFT JOIN products p ON p.id = i.product_id {$join} WHERE {$w} GROUP BY {$key} ORDER BY sales DESC", $p) as $r) {
            $row = ['name' => (string) $r['label'], 'qty' => self::q($r['qty']), 'sales' => self::m($r['sales']), 'uncosted' => self::q($r['uncosted']), 'sales_costed' => self::m($r['sales_costed']),
                'cost' => self::m($r['cost'])];
            $row['profit'] = $row['sales_costed'] - $row['cost'];
            $row['margin'] = self::pct($row['profit'], $row['sales_costed']);
            $rows[] = $row;
        }
        return $rows;
    }
}
