<?php

declare(strict_types=1);

namespace App\Services\Sales\Analytics;

use App\Core\App;
use App\Services\Sales\InvoiceSeriesService;
use App\Services\Sales\SalesOrderService;
use App\Support\BusinessDate;
use DateTimeImmutable;

/**
 * Report filters for sales analytics: normalisation (only known keys, valid values), periods and financial years,
 * and the SQL conditions every report uses. All filtering happens on the server; the record scope is the
 * user's sales_analytics scope (all / own orders / orders of assigned seller accounts), applied to sales_orders.
 */
final class AnalyticsFilter
{
    public const MODULE = 'sales_analytics';
    /** Orders whose value counts as booked sales: confirmed or later, not cancelled / rejected. */
    public const COMMITTED = ['confirmed', 'on_hold', 'processing', 'ready_for_fulfillment', 'partially_fulfilled', 'fulfilled'];
    /** Posted dispatches (stock deducted). */
    public const SHIPPED = ['dispatched', 'delivered', 'failed'];
    public const GRANULARITY = ['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly', 'quarter' => 'Quarterly', 'fy' => 'Financial year'];
    public const PRESETS = ['today' => 'Today', 'yesterday' => 'Yesterday', 'last_7_days' => 'Last 7 days', 'last_30_days' => 'Last 30 days', 'this_month' => 'This month',
        'last_month' => 'Last month', 'this_quarter' => 'This quarter', 'last_quarter' => 'Last quarter', 'this_fy' => 'This financial year', 'last_fy' => 'Last financial year'];
    /** Filter keys a user may set (and save). */
    public const KEYS = ['from', 'to', 'preset', 'fy', 'source', 'platform', 'account', 'customer', 'product', 'variant', 'category', 'brand', 'gst', 'activity', 'warehouse',
        'status', 'payment', 'fulfillment', 'invoice_status', 'group', 'granularity', 'compare_from', 'compare_to', 'q'];
    private const INTS = ['platform', 'account', 'customer', 'product', 'variant', 'category', 'brand', 'gst', 'activity', 'warehouse'];

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public static function normalize(array $in): array
    {
        $f = array_fill_keys(self::KEYS, '');
        foreach (self::INTS as $k) {
            $v = $in[$k] ?? '';
            $f[$k] = is_scalar($v) && ctype_digit((string) $v) && (int) $v > 0 ? (int) $v : '';
        }
        $pick = static fn (string $k, array $allowed): string => is_string($in[$k] ?? null) && isset($allowed[$in[$k]]) ? $in[$k] : '';
        $f['source'] = $pick('source', SalesOrderService::SOURCES);
        $f['status'] = $pick('status', SalesOrderService::STATUSES);
        $f['payment'] = $pick('payment', SalesOrderService::PAYMENT);
        $f['fulfillment'] = $pick('fulfillment', SalesOrderService::FULFILLMENT);
        $f['invoice_status'] = $pick('invoice_status', \App\Services\Sales\InvoiceService::STATUSES);
        $f['granularity'] = $pick('granularity', self::GRANULARITY);
        $f['preset'] = $pick('preset', self::PRESETS);
        $f['group'] = is_string($in['group'] ?? null) && preg_match('/^[a-z_]{1,20}$/', $in['group']) ? $in['group'] : '';
        $f['q'] = is_string($in['q'] ?? null) ? mb_substr(trim($in['q']), 0, 100) : '';
        $f['fy'] = is_string($in['fy'] ?? null) && preg_match('/^(\d{4})-(\d{2})$/', $in['fy'], $m) && ((int) $m[1] + 1) % 100 === (int) $m[2] ? $in['fy'] : '';
        foreach (['from', 'to', 'compare_from', 'compare_to'] as $k) {
            $f[$k] = is_string($in[$k] ?? null) && BusinessDate::isValid($in[$k]) ? $in[$k] : '';
        }
        // Period precedence: financial year, then preset, then explicit dates, then this financial year to date.
        if ($f['fy'] !== '') {
            [$f['from'], $f['to']] = self::fyRange($f['fy']);
        } elseif ($f['preset'] !== '') {
            [$f['from'], $f['to']] = self::preset($f['preset']);
        }
        if ($f['to'] === '') {
            $f['to'] = BusinessDate::today();
        }
        if ($f['from'] === '') {
            $f['from'] = self::fyRange(InvoiceSeriesService::financialYear($f['to']))[0];
        }
        if ($f['from'] > $f['to']) {
            [$f['from'], $f['to']] = [$f['to'], $f['from']];
        }
        if (($f['compare_from'] === '') !== ($f['compare_to'] === '')) {
            $f['compare_from'] = $f['compare_to'] = '';
        } elseif ($f['compare_from'] > $f['compare_to']) {
            [$f['compare_from'], $f['compare_to']] = [$f['compare_to'], $f['compare_from']];
        }
        return $f;
    }

    /** Only the filters worth saving or putting into a URL. @param array<string, mixed> $f @return array<string, mixed> */
    public static function query(array $f): array
    {
        $q = array_filter(array_intersect_key($f, array_flip(self::KEYS)), static fn ($v) => $v !== '' && $v !== null);
        if (($q['fy'] ?? '') !== '' || ($q['preset'] ?? '') !== '') {
            unset($q['from'], $q['to']);
        }
        return $q;
    }

    /** "2026-27" → ['2026-04-01', '2027-03-31']. @return array{0: string, 1: string} */
    public static function fyRange(string $fy): array
    {
        $y = (int) substr($fy, 0, 4);
        return [sprintf('%04d-04-01', $y), sprintf('%04d-03-31', $y + 1)];
    }

    /** @return array{0: string, 1: string} */
    public static function preset(string $key, ?string $today = null): array
    {
        $t = $today ?? BusinessDate::today();
        $d = new DateTimeImmutable($t);
        $qStart = static function (DateTimeImmutable $x): DateTimeImmutable {
            $m = (int) $x->format('n');
            $start = [1 => 1, 2 => 1, 3 => 1, 4 => 4, 5 => 4, 6 => 4, 7 => 7, 8 => 7, 9 => 7, 10 => 10, 11 => 10, 12 => 10][$m];
            return $x->setDate((int) $x->format('Y'), $start, 1);
        };
        $fy = InvoiceSeriesService::financialYear($t);
        return match ($key) {
            'today' => [$t, $t],
            'yesterday' => [BusinessDate::addDays($t, -1), BusinessDate::addDays($t, -1)],
            'last_7_days' => [BusinessDate::addDays($t, -6), $t],
            'last_30_days' => [BusinessDate::addDays($t, -29), $t],
            'this_month' => [$d->format('Y-m-01'), $t],
            'last_month' => [$d->modify('first day of last month')->format('Y-m-d'), $d->modify('last day of last month')->format('Y-m-d')],
            'this_quarter' => [$qStart($d)->format('Y-m-d'), $t],
            'last_quarter' => [$qStart($d)->modify('-3 months')->format('Y-m-d'), $qStart($d)->modify('-1 day')->format('Y-m-d')],
            'this_fy' => [self::fyRange($fy)[0], $t],
            'last_fy' => self::fyRange(sprintf('%04d-%02d', (int) substr($fy, 0, 4) - 1, ((int) substr($fy, 0, 4)) % 100)),
            default => [$t, $t],
        };
    }

    /** The bucket key and label of a date for a granularity. @return array{0: string, 1: string} */
    public static function bucket(string $date, string $granularity): array
    {
        $d = new DateTimeImmutable($date);
        return match ($granularity) {
            'week' => (static function () use ($d): array {
                $mon = $d->modify('-' . ((int) $d->format('N') - 1) . ' days');
                return [$mon->format('Y-m-d'), 'Week of ' . $mon->format('d M Y')];
            })(),
            'month' => [$d->format('Y-m'), $d->format('M Y')],
            'quarter' => (static function () use ($d): array {
                $m = (int) $d->format('n');
                $fyStart = $m >= 4 ? (int) $d->format('Y') : (int) $d->format('Y') - 1;
                $q = intdiv(($m + 8) % 12, 3) + 1; // Apr–Jun = Q1 of the Indian financial year
                return [sprintf('%04d-Q%d', $fyStart, $q), sprintf('Q%d FY %d-%02d', $q, $fyStart, ($fyStart + 1) % 100)];
            })(),
            'fy' => (static function () use ($date): array {
                $fy = InvoiceSeriesService::financialYear($date);
                return [$fy, 'FY ' . $fy];
            })(),
            default => [$date, $d->format('d M Y')],
        };
    }

    /** All bucket keys between two dates, in order (so empty periods show as zero). @return array<string, string> key => label */
    public static function buckets(string $from, string $to, string $granularity): array
    {
        $out = [];
        $limit = 0;
        for ($d = $from; $d <= $to && $limit < 4000; $d = BusinessDate::addDays($d, 1), $limit++) {
            [$k, $l] = self::bucket($d, $granularity);
            $out[$k] ??= $l;
        }
        return $out;
    }

    /**
     * WHERE for sales_orders (alias o): analytics record scope + header filters + order-date range. Product,
     * variant, category and brand filters keep orders that contain a matching item.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>}
     */
    public static function orders(array $user, array $f, bool $dates = true, string $dateColumn = 'o.order_date'): array
    {
        [$w, $p] = App::dataAccess()->constrain($user, self::MODULE, 'o');
        $map = ['source' => 'o.order_source', 'platform' => 'o.platform_id', 'account' => 'o.seller_account_id', 'customer' => 'o.customer_id', 'gst' => 'o.gst_registration_id',
            'activity' => 'o.business_activity_id', 'warehouse' => 'o.warehouse_id', 'status' => 'o.status', 'payment' => 'o.payment_status', 'fulfillment' => 'o.fulfillment_status'];
        foreach ($map as $k => $col) {
            if (($f[$k] ?? '') !== '') {
                $w .= " AND {$col} = ?";
                $p[] = $f[$k];
            }
        }
        if ($dates) {
            $w .= " AND {$dateColumn} BETWEEN ? AND ?";
            array_push($p, $f['from'], $f['to']);
        }
        [$iw, $ip] = self::itemConditions($f, 'xi', 'xp');
        if ($iw !== '') {
            $w .= " AND EXISTS (SELECT 1 FROM sales_order_items xi LEFT JOIN products xp ON xp.id = xi.product_id WHERE xi.order_id = o.id{$iw})";
            array_push($p, ...$ip);
        }
        return [$w, $p];
    }

    /** Conditions on order items (alias i) and products (alias p), each starting with " AND". @param array<string, mixed> $f @return array{0: string, 1: list<mixed>} */
    public static function itemConditions(array $f, string $i = 'i', string $pr = 'p'): array
    {
        $w = '';
        $p = [];
        if (($f['product'] ?? '') !== '') {
            $w .= " AND {$i}.product_id = ?";
            $p[] = $f['product'];
        }
        if (($f['variant'] ?? '') !== '') {
            $w .= " AND {$i}.variant_id = ?";
            $p[] = $f['variant'];
        }
        if (($f['category'] ?? '') !== '') {
            $w .= " AND ({$pr}.category_id = ? OR {$pr}.subcategory_id = ? OR {$pr}.category_id IN (SELECT id FROM product_categories WHERE parent_id = ?))";
            array_push($p, $f['category'], $f['category'], $f['category']);
        }
        if (($f['brand'] ?? '') !== '') {
            $w .= " AND {$pr}.brand_id = ?";
            $p[] = $f['brand'];
        }
        return [$w, $p];
    }

    /**
     * Item-level WHERE (aliases i, o, p) for reports that aggregate order lines: order WHERE without the item
     * EXISTS plus the item conditions themselves.
     * @param array<string, mixed> $user @param array<string, mixed> $f @return array{0: string, 1: list<mixed>}
     */
    public static function items(array $user, array $f): array
    {
        $g = $f;
        foreach (['product', 'variant', 'category', 'brand'] as $k) {
            $g[$k] = '';
        }
        [$w, $p] = self::orders($user, $g);
        [$iw, $ip] = self::itemConditions($f);
        return [$w . $iw, array_merge($p, $ip)];
    }

    /** Committed-orders condition. */
    public static function committed(string $alias = 'o'): string
    {
        return "{$alias}.status IN ('" . implode("', '", self::COMMITTED) . "')";
    }

    /** Human-readable summary of the active filters (for report headers and exports). @param array<string, mixed> $f @return list<string> */
    public static function describe(array $f): array
    {
        $db = App::db();
        $out = [BusinessDate::format((string) $f['from']) . ' – ' . BusinessDate::format((string) $f['to']) . ($f['fy'] !== '' ? ' (FY ' . $f['fy'] . ')' : '')];
        $names = ['platform' => ['ecommerce_platforms', 'name', 'Platform'], 'account' => ['ecommerce_seller_accounts', 'name', 'Seller account'], 'customer' => ['sales_customers', 'customer_code', 'Customer'],
            'product' => ['products', 'name', 'Product'], 'variant' => ['product_variants', 'name', 'Variant'], 'category' => ['product_categories', 'name', 'Category'], 'brand' => ['product_brands', 'name', 'Brand'],
            'gst' => ['gst_registrations', 'gstin', 'GSTIN'], 'activity' => ['gst_business_activities', 'name', 'Business activity'], 'warehouse' => ['warehouses', 'code', 'Warehouse']];
        foreach ($names as $k => [$table, $col, $label]) {
            if (($f[$k] ?? '') !== '') {
                $out[] = $label . ': ' . (string) ($db->scalar("SELECT {$col} FROM {$table} WHERE id = ?", [$f[$k]]) ?? '#' . $f[$k]);
            }
        }
        foreach (['source' => [SalesOrderService::SOURCES, 'Source'], 'status' => [SalesOrderService::STATUSES, 'Order status'], 'payment' => [SalesOrderService::PAYMENT, 'Payment status'],
            'fulfillment' => [SalesOrderService::FULFILLMENT, 'Fulfillment'], 'invoice_status' => [\App\Services\Sales\InvoiceService::STATUSES, 'Invoice status']] as $k => [$list, $label]) {
            if (($f[$k] ?? '') !== '') {
                $out[] = $label . ': ' . $list[$f[$k]];
            }
        }
        return $out;
    }
}
