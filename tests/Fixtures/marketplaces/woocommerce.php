<?php

declare(strict_types=1);

/*
 * TEST FIXTURE — recorded example responses in the shape documented for the WooCommerce REST API v3
 * (/wp-json/wc/v3). Used ONLY by automated tests and "fixture" integrations. Not a real store.
 */

use App\Services\Integrations\Http\FixtureState;
use App\Services\Integrations\Http\HttpRequest;

$authOk = static fn (HttpRequest $r): bool => str_starts_with((string) $r->header('Authorization'), 'Basic ')
    && str_starts_with((string) base64_decode(substr((string) $r->header('Authorization'), 6)), 'ck_');
$stock = static fn (string $key, int $default): int => (int) FixtureState::get('woocommerce', 'stock:' . $key, $default);
$products = static fn () => [
    ['id' => 501, 'name' => 'Jute Table Runner', 'type' => 'simple', 'status' => 'publish', 'sku' => 'HF-00002', 'price' => '899', 'manage_stock' => true, 'stock_quantity' => $stock('501', 12), 'stock_status' => 'instock'],
    ['id' => 502, 'name' => 'Cotton Double Bedsheet', 'type' => 'variable', 'status' => 'publish', 'sku' => 'BED-00001', 'price' => '1799', 'manage_stock' => false, 'stock_quantity' => null, 'stock_status' => 'instock'],
    ['id' => 503, 'name' => 'Organic Neem Soap 100 g', 'type' => 'simple', 'status' => 'draft', 'sku' => 'HF-00003', 'price' => '120', 'manage_stock' => true, 'stock_quantity' => $stock('503', 40), 'stock_status' => 'instock'],
];
$variations = static fn () => [
    ['id' => 601, 'sku' => 'BED-00001-01', 'status' => 'publish', 'price' => '1799', 'manage_stock' => true, 'stock_quantity' => $stock('502:601', 7), 'stock_status' => 'instock', 'attributes' => [['name' => 'Size', 'option' => 'Queen']]],
    ['id' => 602, 'sku' => 'BED-00001-02', 'status' => 'publish', 'price' => '1999', 'manage_stock' => true, 'stock_quantity' => $stock('502:602', 3), 'stock_status' => 'instock', 'attributes' => [['name' => 'Size', 'option' => 'King']]],
];
$orders = [
    ['id' => 7001, 'number' => '7001', 'status' => 'processing', 'currency' => 'INR', 'date_created_gmt' => '2026-11-29T10:00:00', 'date_modified_gmt' => '2026-11-29T10:05:00', 'date_paid_gmt' => '2026-11-29T10:01:00',
        'discount_total' => '100.00', 'shipping_total' => '50.00', 'total_tax' => '0.00', 'total' => '1748.00',
        'billing' => ['first_name' => 'Asha', 'last_name' => 'Kulkarni', 'email' => 'asha@example.com', 'phone' => '9800000000'], 'shipping' => ['first_name' => 'Asha', 'city' => 'Nashik', 'state' => 'MH', 'postcode' => '422001', 'country' => 'IN'],
        'line_items' => [['id' => 9101, 'product_id' => 501, 'variation_id' => 0, 'sku' => 'HF-00002', 'name' => 'Jute Table Runner', 'quantity' => 2, 'subtotal' => '1798.00', 'total' => '1698.00', 'total_tax' => '0.00', 'price' => 849]]],
    ['id' => 7002, 'number' => '7002', 'status' => 'pending', 'currency' => 'INR', 'date_created_gmt' => '2026-11-30T16:30:00', 'date_modified_gmt' => '2026-11-30T16:30:00', 'date_paid_gmt' => null,
        'discount_total' => '0.00', 'shipping_total' => '0.00', 'total_tax' => '0.00', 'total' => '1999.00',
        'billing' => ['first_name' => 'Ravi', 'last_name' => 'Shah'], 'shipping' => ['city' => 'Surat', 'state' => 'GJ', 'postcode' => '395003', 'country' => 'IN'],
        'line_items' => [['id' => 9102, 'product_id' => 502, 'variation_id' => 602, 'sku' => 'BED-00001-02', 'name' => 'Cotton Double Bedsheet - King', 'quantity' => 1, 'subtotal' => '1999.00', 'total' => '1999.00', 'total_tax' => '0.00', 'price' => 1999]]],
];
$unauth = ['status' => 401, 'body' => ['code' => 'woocommerce_rest_authentication_error', 'message' => 'Invalid signature - provided signature does not match.', 'data' => ['status' => 401]]];
$list = static fn (array $rows): array => ['status' => 200, 'headers' => ['content-type' => 'application/json', 'x-wp-total' => (string) count($rows), 'x-wp-totalpages' => '1'], 'body' => $rows];

return [
    ['GET', '#/wp-json/wc/v3/products\?#', static fn (HttpRequest $r) => $authOk($r) ? $list($products()) : $unauth],
    ['GET', '#/wp-json/wc/v3/products/502/variations\?#', static fn (HttpRequest $r) => $authOk($r) ? $list($variations()) : $unauth],
    ['GET', '#/wp-json/wc/v3/products/(\d+)(/variations/(\d+))?$#', static function (HttpRequest $r) use ($authOk, $products, $variations, $unauth): array {
        if (!$authOk($r)) {
            return $unauth;
        }
        preg_match('#/products/(\d+)(?:/variations/(\d+))?$#', $r->url, $m);
        $rows = isset($m[2]) ? $variations() : $products();
        foreach ($rows as $row) {
            if ($row['id'] === (int) ($m[2] ?? $m[1])) {
                return ['status' => 200, 'body' => $row];
            }
        }
        return ['status' => 404, 'body' => ['code' => 'woocommerce_rest_product_invalid_id', 'message' => 'Invalid ID.']];
    }],
    ['PUT', '#/wp-json/wc/v3/products/(\d+)(/variations/(\d+))?$#', static function (HttpRequest $r) use ($authOk, $unauth): array {
        if (!$authOk($r)) {
            return $unauth;
        }
        preg_match('#/products/(\d+)(?:/variations/(\d+))?$#', $r->url, $m);
        $b = (array) json_decode((string) $r->body, true);
        if (!isset($b['stock_quantity']) || !is_int($b['stock_quantity']) || $b['stock_quantity'] < 0) {
            return ['status' => 400, 'body' => ['code' => 'rest_invalid_param', 'message' => 'Invalid parameter(s): stock_quantity']];
        }
        FixtureState::set('woocommerce', 'stock:' . $m[1] . (isset($m[2]) ? ':' . $m[2] : ''), $b['stock_quantity']);
        return ['status' => 200, 'body' => ['id' => (int) ($m[2] ?? $m[1]), 'manage_stock' => true, 'stock_quantity' => $b['stock_quantity']]];
    }],
    ['GET', '#/wp-json/wc/v3/orders\?#', static fn (HttpRequest $r) => $authOk($r) ? $list($orders) : $unauth],
    ['GET', '#/wp-json/wc/v3/orders/(\d+)$#', static function (HttpRequest $r) use ($authOk, $orders, $unauth): array {
        if (!$authOk($r)) {
            return $unauth;
        }
        foreach ($orders as $o) {
            if (str_ends_with($r->url, '/orders/' . $o['id'])) {
                return ['status' => 200, 'body' => $o];
            }
        }
        return ['status' => 404, 'body' => ['code' => 'woocommerce_rest_shop_order_invalid_id', 'message' => 'Invalid ID.']];
    }],
];
