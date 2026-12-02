<?php

declare(strict_types=1);

/*
 * TEST FIXTURE — recorded example responses in the shape documented for the Shopify Admin GraphQL API 2026-10
 * and the OAuth token endpoint. Used ONLY by automated tests and by integrations whose environment is
 * "fixture" (training data). It is not a Shopify store and nothing here is real.
 *
 * Routes: [method, URL regex, responder]. The GraphQL endpoint answers by inspecting the query text.
 */

use App\Services\Integrations\Http\FixtureState;
use App\Services\Integrations\Http\HttpRequest;

$variants = [
    ['id' => 'gid://shopify/ProductVariant/41000000001', 'sku' => 'MUG-00001', 'title' => 'Default Title', 'displayName' => 'Stoneware Coffee Mug 350 ml', 'price' => '499.00', 'inventoryQuantity' => 18,
        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/43000000001', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/8000000001', 'title' => 'Stoneware Coffee Mug 350 ml', 'status' => 'ACTIVE']],
    ['id' => 'gid://shopify/ProductVariant/41000000002', 'sku' => 'LAMP-00001', 'title' => 'Default Title', 'displayName' => 'Linen Shade Table Lamp', 'price' => '2499.00', 'inventoryQuantity' => 4,
        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/43000000002', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/8000000002', 'title' => 'Linen Shade Table Lamp', 'status' => 'ACTIVE']],
    ['id' => 'gid://shopify/ProductVariant/41000000003', 'sku' => 'CUSH-00001-01', 'title' => '16 x 16 in / Indigo', 'displayName' => 'Indigo Block-Print Cushion Cover - 16 x 16 in / Indigo', 'price' => '649.00', 'inventoryQuantity' => 25,
        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/43000000003', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/8000000003', 'title' => 'Indigo Block-Print Cushion Cover', 'status' => 'ACTIVE']],
    ['id' => 'gid://shopify/ProductVariant/41000000004', 'sku' => 'CUSH-00001-02', 'title' => '18 x 18 in / Indigo', 'displayName' => 'Indigo Block-Print Cushion Cover - 18 x 18 in / Indigo', 'price' => '749.00', 'inventoryQuantity' => 10,
        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/43000000004', 'tracked' => true], 'product' => ['id' => 'gid://shopify/Product/8000000003', 'title' => 'Indigo Block-Print Cushion Cover', 'status' => 'ACTIVE']],
    ['id' => 'gid://shopify/ProductVariant/41000000005', 'sku' => 'GIFT-CARD-500', 'title' => 'Default Title', 'displayName' => 'Store Gift Card ₹500', 'price' => '500.00', 'inventoryQuantity' => 0,
        'inventoryItem' => ['id' => 'gid://shopify/InventoryItem/43000000005', 'tracked' => false], 'product' => ['id' => 'gid://shopify/Product/8000000005', 'title' => 'Store Gift Card', 'status' => 'ACTIVE']],
];

$order = static fn (string $id, string $name, string $created, string $updated, array $lines, string $total, string $tax, string $ship, string $disc, string $fin = 'PAID'): array => [
    'id' => 'gid://shopify/Order/' . $id, 'name' => $name, 'createdAt' => $created, 'updatedAt' => $updated, 'cancelledAt' => null, 'displayFinancialStatus' => $fin, 'displayFulfillmentStatus' => 'UNFULFILLED',
    'currencyCode' => 'INR', 'subtotalPriceSet' => ['shopMoney' => ['amount' => (string) array_sum(array_map(static fn ($l) => (float) $l[3] * $l[2], $lines)), 'currencyCode' => 'INR']],
    'totalDiscountsSet' => ['shopMoney' => ['amount' => $disc]], 'totalTaxSet' => ['shopMoney' => ['amount' => $tax]], 'totalShippingPriceSet' => ['shopMoney' => ['amount' => $ship]],
    'totalPriceSet' => ['shopMoney' => ['amount' => $total, 'currencyCode' => 'INR']], 'shippingAddress' => ['city' => 'Pune', 'province' => 'Maharashtra', 'zip' => '411001', 'countryCodeV2' => 'IN'],
    'lineItems' => ['nodes' => array_map(static fn ($l) => ['id' => 'gid://shopify/LineItem/' . $l[0], 'sku' => $l[1], 'name' => $l[4], 'quantity' => $l[2], 'variant' => ['id' => $l[5]], 'product' => ['id' => 'gid://shopify/Product/1'],
        'originalUnitPriceSet' => ['shopMoney' => ['amount' => $l[3]]], 'totalDiscountSet' => ['shopMoney' => ['amount' => '0.00']], 'taxLines' => []], $lines), 'pageInfo' => ['hasNextPage' => false]],
];
$orders = [
    $order('5600000001', '#1001', '2026-11-28T09:12:00Z', '2026-11-28T09:15:00Z', [['13000000001', 'MUG-00001', 2, '499.00', 'Stoneware Coffee Mug 350 ml', 'gid://shopify/ProductVariant/41000000001']], '1098.00', '0.00', '100.00', '0.00'),
    $order('5600000002', '#1002', '2026-11-29T14:40:00Z', '2026-11-30T08:05:00Z', [['13000000002', 'LAMP-00001', 1, '2499.00', 'Linen Shade Table Lamp', 'gid://shopify/ProductVariant/41000000002'],
        ['13000000003', 'CUSH-00001-01', 2, '649.00', 'Indigo Block-Print Cushion Cover - 16 x 16 in / Indigo', 'gid://shopify/ProductVariant/41000000003']], '3797.00', '0.00', '0.00', '0.00'),
    $order('5600000003', '#1003', '2026-11-30T18:22:00Z', '2026-11-30T18:22:00Z', [['13000000004', 'GIFT-CARD-500', 1, '500.00', 'Store Gift Card ₹500', 'gid://shopify/ProductVariant/41000000005']], '500.00', '0.00', '0.00', '0.00', 'PENDING'),
];

return [
    ['POST', '#^https://[a-z0-9-]+\.myshopify\.com/admin/oauth/access_token$#', static function (HttpRequest $r): array {
        parse_str((string) $r->body, $form);
        if (($form['client_secret'] ?? '') === '' || (($form['grant_type'] ?? '') === 'refresh_token' && str_contains((string) ($form['refresh_token'] ?? ''), 'revoked'))) {
            return ['status' => 401, 'body' => ['error' => 'invalid_request']];
        }
        return ['status' => 200, 'body' => ['access_token' => 'shpat_fixture' . bin2hex(random_bytes(8)), 'scope' => 'read_products,read_inventory,write_inventory,read_locations,read_orders',
            'expires_in' => 3600, 'refresh_token' => 'shprt_fixture' . bin2hex(random_bytes(8)), 'refresh_token_expires_in' => 7776000]];
    }],
    ['POST', '#^https://[a-z0-9-]+\.myshopify\.com/admin/api/2026-10/graphql\.json$#', static function (HttpRequest $r) use ($variants, $orders): array {
        $levels = (array) FixtureState::get('shopify', 'levels', ['gid://shopify/InventoryItem/43000000001' => 18, 'gid://shopify/InventoryItem/43000000002' => 4,
            'gid://shopify/InventoryItem/43000000003' => 25, 'gid://shopify/InventoryItem/43000000004' => 10]);
        if ($r->header('X-Shopify-Access-Token') === null || $r->header('X-Shopify-Access-Token') === '') {
            return ['status' => 401, 'body' => ['errors' => '[API] Invalid API key or access token (unrecognized login or wrong password)']];
        }
        $p = (array) json_decode((string) $r->body, true);
        $q = (string) ($p['query'] ?? '');
        $v = (array) ($p['variables'] ?? []);
        $cost = ['requestedQueryCost' => 12, 'actualQueryCost' => 8, 'throttleStatus' => ['maximumAvailable' => 2000.0, 'currentlyAvailable' => 1988.0, 'restoreRate' => 100.0]];
        $data = match (true) {
            str_contains($q, 'inventorySetQuantities') => (static function () use ($v, &$levels): array {
                $row = $v['input']['quantities'][0];
                $current = $levels[$row['inventoryItemId']] ?? 0;
                if ($row['changeFromQuantity'] !== null && (int) $row['changeFromQuantity'] !== $current) {
                    return ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => null, 'userErrors' => [['code' => 'CHANGE_FROM_QUANTITY_STALE', 'field' => ['input', 'quantities', '0', 'changeFromQuantity'], 'message' => 'The changeFromQuantity is stale.']]]];
                }
                $levels[$row['inventoryItemId']] = (int) $row['quantity'];
                FixtureState::set('shopify', 'levels', $levels);
                return ['inventorySetQuantities' => ['inventoryAdjustmentGroup' => ['reason' => 'correction', 'changes' => [['name' => 'available', 'delta' => (int) $row['quantity'] - $current, 'quantityAfterChange' => (int) $row['quantity']]]], 'userErrors' => []]];
            })(),
            str_contains($q, 'inventoryItem(id') => ['inventoryItem' => ['tracked' => true, 'inventoryLevel' => ['quantities' => [['name' => 'available', 'quantity' => $levels[$v['id']] ?? 0]]]]],
            str_contains($q, 'location(id') => ['location' => ['id' => $v['id'], 'name' => 'Ahmedabad Warehouse', 'isActive' => true]],
            str_contains($q, 'shop {') => ['shop' => ['name' => 'Mehta Home Store (test fixture)', 'myshopifyDomain' => 'mehta-home-fixture.myshopify.com', 'currencyCode' => 'INR']],
            str_contains($q, 'productVariants') => ['productVariants' => ['nodes' => array_map(static function (array $x) use ($levels): array {
                $x['inventoryItem']['inventoryLevel'] = ['quantities' => [['name' => 'available', 'quantity' => $levels[$x['inventoryItem']['id']] ?? 0]]];
                return $x;
            }, $variants), 'pageInfo' => ['hasNextPage' => false, 'endCursor' => 'eyJsYXN0X2lkIjo0MTAwMDAwMDAwNX0=']]],
            str_contains($q, 'order(id') => ['order' => array_values(array_filter($orders, static fn ($o) => $o['id'] === $v['id']))[0] ?? null],
            str_contains($q, 'orders(') => ['orders' => ['nodes' => $orders, 'pageInfo' => ['hasNextPage' => false, 'endCursor' => null]]],
            default => null,
        };
        if ($data === null) {
            return ['status' => 200, 'body' => ['errors' => [['message' => 'Unknown fixture query', 'extensions' => ['code' => 'BAD_REQUEST']]]]];
        }
        return ['status' => 200, 'body' => ['data' => $data, 'extensions' => ['cost' => $cost]]];
    }],
];
