<?php

declare(strict_types=1);

namespace App\Controllers\Sales;

use App\Core\App;
use App\Core\Controller;
use App\Core\Request;
use App\Core\Response;
use App\Services\Inventory\WarehouseService;
use App\Services\Sales\SalesOrderService;

/** Shared helpers for the sales pages (Phase 9A). */
abstract class SalesBaseController extends Controller
{
    protected const M = SalesOrderService::MODULE;
    protected const CRUMB = ['Sales' => '/sales'];
    protected const TEXT = ['q', 'source', 'status', 'payment', 'fulfillment', 'from', 'to', 'min', 'max'];
    protected const INTS = ['platform', 'account', 'customer', 'gst', 'warehouse'];

    /** @return array<string, mixed> */
    protected function filters(Request $request): array
    {
        $f = [];
        foreach (self::TEXT as $k) {
            $f[$k] = mb_substr($request->string($k), 0, 100);
            if (in_array($k, ['from', 'to'], true) && $f[$k] !== '' && !\App\Core\Validator::isDate($f[$k])) {
                $f[$k] = '';
            }
        }
        foreach (self::INTS as $k) {
            $f[$k] = max(0, (int) $request->input($k, 0)) ?: '';
        }
        foreach (['source' => SalesOrderService::SOURCES, 'status' => SalesOrderService::STATUSES, 'payment' => SalesOrderService::PAYMENT, 'fulfillment' => SalesOrderService::FULFILLMENT] as $k => $allowed) {
            if ($f[$k] !== '' && !isset($allowed[$f[$k]])) {
                $f[$k] = '';
            }
        }
        return $f;
    }

    /** Filter / form options. @return array<string, list<array<string, mixed>>> */
    protected function options(): array
    {
        $db = App::db();
        $accounts = $db->select("SELECT a.id, a.name, a.account_code, a.platform_id, a.default_gst_registration_id, a.default_warehouse_id, p.name AS platform_name
            FROM ecommerce_seller_accounts a JOIN ecommerce_platforms p ON p.id = a.platform_id WHERE a.account_status <> 'archived' ORDER BY p.name, a.name");
        $allowed = App::dataAccess()->allowedResourceIds($this->user(), self::M, 'seller_account');
        if ($allowed !== null) {
            $accounts = array_values(array_filter($accounts, static fn ($a) => in_array((int) $a['id'], $allowed, true)));
        }
        return [
            'platforms' => $db->select("SELECT id, name, platform_code FROM ecommerce_platforms WHERE status <> 'archived' ORDER BY display_order, name"),
            'accounts' => $accounts,
            'gsts' => $db->select("SELECT g.id, g.gstin, g.legal_name, g.trade_name, s.name AS state_name FROM gst_registrations g LEFT JOIN gst_states s ON s.id = g.state_id
                WHERE g.is_archived = 0 AND g.status = 'active' ORDER BY g.gstin"),
            'warehouses' => (new WarehouseService($db))->options($this->user(), false) ?: $db->select("SELECT id, code, name FROM warehouses WHERE status = 'active' ORDER BY code"),
            'activities' => $db->select('SELECT id, code, name FROM gst_business_activities WHERE is_active = 1 ORDER BY sort_order, name'),
        ];
    }

    /**
     * Sellable products and variants for the item picker ("productId:variantId"), with the standard selling price as a hint.
     * @return list<array{value: string, label: string, price: string}>
     */
    protected function itemOptions(): array
    {
        $rows = App::db()->select("SELECT p.id, p.name, p.product_code, p.sku, v.id AS variant_id, v.name AS variant_name, v.sku AS variant_sku
            FROM products p LEFT JOIN product_variants v ON v.product_id = p.id AND v.status = 'active'
            WHERE p.status = 'active' ORDER BY p.name, v.name LIMIT 3000");
        $out = [];
        foreach ($rows as $r) {
            $key = $r['id'] . ':' . ($r['variant_id'] ?? '0');
            $out[$key] = ['value' => $key, 'label' => $r['name'] . ($r['variant_id'] !== null ? ' — ' . $r['variant_name'] : '') . ' (' . (($r['variant_sku'] ?? $r['sku']) ?: $r['product_code']) . ')'];
        }
        return array_values($out);
    }

    /** @return list<array<string, mixed>> */
    protected function customerOptions(): array
    {
        return App::db()->select("SELECT id, customer_code, name, business_name, customer_type FROM sales_customers WHERE status = 'active' ORDER BY name LIMIT 3000");
    }

    protected function perPage(): int
    {
        return max(10, (int) setting('records_per_page', 15));
    }

    protected function page(Request $request): int
    {
        return max(1, (int) $request->input('page', 1));
    }

    protected function back(string $url, string $message, string $type = 'success'): Response
    {
        return $this->redirect($url)->with($type, $message);
    }
}
