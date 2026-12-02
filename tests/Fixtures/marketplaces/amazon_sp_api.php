<?php

declare(strict_types=1);

/*
 * TEST FIXTURE — recorded example responses in the shape documented for Login with Amazon and the Selling Partner
 * API (Sellers v1, Listings Items 2021-08-01, Orders v2026-01-01). Used ONLY by automated tests and "fixture"
 * integrations. Not Amazon, and nothing here is real.
 */

use App\Services\Integrations\Http\FixtureState;
use App\Services\Integrations\Http\HttpRequest;

$qty = static fn (string $sku, int $default): int => (int) FixtureState::get('amazon_sp_api', 'qty:' . $sku, $default);
$items = static fn () => [
    ['sku' => 'MUG-00001', 'summaries' => [['marketplaceId' => 'A21TJRUUN4KGV', 'asin' => 'B0FIXTURE01', 'productType' => 'DRINKING_CUP', 'conditionType' => 'new_new', 'status' => ['BUYABLE', 'DISCOVERABLE'], 'itemName' => 'Stoneware Coffee Mug 350 ml, Blue']],
        'offers' => [['marketplaceId' => 'A21TJRUUN4KGV', 'offerType' => 'B2C', 'price' => ['currencyCode' => 'INR', 'amount' => '529.00']]],
        'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => $qty('MUG-00001', 12)]]],
    ['sku' => 'LAMP-00001', 'summaries' => [['marketplaceId' => 'A21TJRUUN4KGV', 'asin' => 'B0FIXTURE02', 'productType' => 'LAMP', 'conditionType' => 'new_new', 'status' => ['BUYABLE'], 'itemName' => 'Linen Shade Table Lamp']],
        'offers' => [['marketplaceId' => 'A21TJRUUN4KGV', 'offerType' => 'B2C', 'price' => ['currencyCode' => 'INR', 'amount' => '2599.00']]],
        'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'DEFAULT', 'quantity' => $qty('LAMP-00001', 3)]]],
    ['sku' => 'FBA-CUSH-16', 'summaries' => [['marketplaceId' => 'A21TJRUUN4KGV', 'asin' => 'B0FIXTURE03', 'productType' => 'PILLOW', 'conditionType' => 'new_new', 'status' => ['BUYABLE'], 'itemName' => 'Indigo Cushion Cover 16 in (FBA)']],
        'offers' => [['marketplaceId' => 'A21TJRUUN4KGV', 'offerType' => 'B2C', 'price' => ['currencyCode' => 'INR', 'amount' => '699.00']]],
        'fulfillmentAvailability' => [['fulfillmentChannelCode' => 'AMAZON_IN', 'quantity' => 30]]],
];
$money = static fn (string $a): array => ['amount' => $a, 'currencyCode' => 'INR'];
$orders = [
    ['orderId' => '408-1234567-1234567', 'createdTime' => '2026-11-29T05:30:00Z', 'lastUpdatedTime' => '2026-11-29T06:00:00Z', 'salesChannel' => ['marketplaceId' => 'A21TJRUUN4KGV'],
        'fulfillment' => ['fulfillmentStatus' => 'UNSHIPPED', 'fulfilledBy' => 'MERCHANT'], 'proceeds' => ['grandTotal' => $money('1058.00')],
        'orderItems' => [['orderItemId' => '12345678901234', 'quantityOrdered' => 2, 'product' => ['asin' => 'B0FIXTURE01', 'title' => 'Stoneware Coffee Mug 350 ml, Blue', 'sellerSku' => 'MUG-00001', 'condition' => ['conditionType' => 'NEW'],
            'price' => ['unitPrice' => $money('529.00')]], 'proceeds' => ['breakdowns' => [['type' => 'ITEM', 'subtotal' => $money('1058.00')]]]]]],
    ['orderId' => '408-7654321-7654321', 'createdTime' => '2026-11-30T11:00:00Z', 'lastUpdatedTime' => '2026-11-30T11:00:00Z', 'salesChannel' => ['marketplaceId' => 'A21TJRUUN4KGV'],
        'fulfillment' => ['fulfillmentStatus' => 'PENDING', 'fulfilledBy' => 'MERCHANT'],
        'orderItems' => [['orderItemId' => '22345678901234', 'quantityOrdered' => 1, 'product' => ['asin' => 'B0FIXTURE02', 'title' => 'Linen Shade Table Lamp', 'sellerSku' => 'LAMP-00001']]]],
];
$token = static fn (HttpRequest $r): bool => str_starts_with((string) $r->header('x-amz-access-token'), 'Atza|');
$denied = ['status' => 403, 'body' => ['errors' => [['code' => 'Unauthorized', 'message' => 'Access to requested resource is denied.', 'details' => 'The access token you provided has expired.']]]];

return [
    ['POST', '#^https://api\.amazon\.com/auth/o2/token$#', static function (HttpRequest $r): array {
        parse_str((string) $r->body, $f);
        if (($f['client_secret'] ?? '') === '' || str_contains((string) ($f['refresh_token'] ?? ''), 'revoked')) {
            return ['status' => 400, 'body' => ['error' => 'invalid_grant', 'error_description' => 'The request has an invalid grant parameter']];
        }
        return ['status' => 200, 'body' => ['access_token' => 'Atza|fixture' . bin2hex(random_bytes(10)), 'token_type' => 'bearer', 'expires_in' => 3600]
            + (($f['grant_type'] ?? '') === 'authorization_code' ? ['refresh_token' => 'Atzr|fixture' . bin2hex(random_bytes(10))] : [])];
    }],
    ['GET', '#/sellers/v1/marketplaceParticipations#', static fn (HttpRequest $r) => $token($r) ? ['status' => 200, 'headers' => ['x-amzn-ratelimit-limit' => '0.016'], 'body' => ['payload' => [
        ['marketplace' => ['id' => 'A21TJRUUN4KGV', 'countryCode' => 'IN', 'name' => 'Amazon.in', 'defaultCurrencyCode' => 'INR', 'defaultLanguageCode' => 'en_IN', 'domainName' => 'www.amazon.in'],
            'participation' => ['isParticipating' => true, 'hasSuspendedListings' => false]]]]] : $denied],
    ['GET', '#/listings/2021-08-01/items/[A-Z0-9]+\?#', static fn (HttpRequest $r) => $token($r) ? ['status' => 200, 'headers' => ['x-amzn-ratelimit-limit' => '5'], 'body' => ['numberOfResults' => 3, 'pagination' => [], 'items' => $items()]] : $denied],
    ['GET', '#/listings/2021-08-01/items/[A-Z0-9]+/([^?]+)\?#', static function (HttpRequest $r) use ($token, $items, $denied): array {
        if (!$token($r)) {
            return $denied;
        }
        preg_match('#/items/[A-Z0-9]+/([^?]+)\?#', $r->fullUrl(), $m);
        foreach ($items() as $it) {
            if ($it['sku'] === rawurldecode($m[1])) {
                return ['status' => 200, 'body' => ['sku' => $it['sku'], 'fulfillmentAvailability' => $it['fulfillmentAvailability']]];
            }
        }
        return ['status' => 404, 'body' => ['errors' => [['code' => 'NOT_FOUND', 'message' => 'SKU not found']]]];
    }],
    ['PATCH', '#/listings/2021-08-01/items/[A-Z0-9]+/([^?]+)\?#', static function (HttpRequest $r) use ($token, $denied): array {
        if (!$token($r)) {
            return $denied;
        }
        preg_match('#/items/[A-Z0-9]+/([^?]+)\?#', $r->fullUrl(), $m);
        $b = (array) json_decode((string) $r->body, true);
        $q = $b['patches'][0]['value'][0]['quantity'] ?? null;
        if (!is_int($q) || $q < 0) {
            return ['status' => 200, 'body' => ['sku' => rawurldecode($m[1]), 'status' => 'INVALID', 'submissionId' => 'fixture-sub-0', 'issues' => [['code' => '90220', 'message' => 'quantity is invalid', 'severity' => 'ERROR']]]];
        }
        FixtureState::set('amazon_sp_api', 'qty:' . rawurldecode($m[1]), $q);
        return ['status' => 200, 'body' => ['sku' => rawurldecode($m[1]), 'status' => 'ACCEPTED', 'submissionId' => 'fixture-' . bin2hex(random_bytes(6)), 'issues' => []]];
    }],
    ['GET', '#/orders/2026-01-01/orders\?#', static fn (HttpRequest $r) => $token($r) ? ['status' => 200, 'headers' => ['x-amzn-ratelimit-limit' => '0.0056'], 'body' => ['orders' => $orders, 'pagination' => [], 'lastUpdatedBefore' => gmdate('Y-m-d\TH:i:s\Z')]] : $denied],
];
