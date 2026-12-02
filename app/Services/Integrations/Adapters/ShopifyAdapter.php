<?php

declare(strict_types=1);

namespace App\Services\Integrations\Adapters;

use App\Exceptions\ValidationException;
use App\Services\Integrations\Http\HttpRequest;
use App\Services\Integrations\Http\HttpResponse;
use App\Services\Integrations\IntegrationContext;
use App\Services\Integrations\IntegrationException;
use App\Support\Money;
use App\Support\Qty;

/**
 * Shopify Admin API (GraphQL), version 2026-10.
 *
 * - Authorization: OAuth 2.0 authorization-code grant with EXPIRING offline tokens (expiring=1). The callback is
 *   verified with the HMAC Shopify signs over the query string (client secret) and the shop host is checked
 *   against the configured *.myshopify.com domain. Access tokens last 1 hour; each refresh returns a new refresh token.
 * - Products: productVariants (cursor pagination), one listing per variant, keyed by the variant GID.
 * - Inventory: inventorySetQuantities on the "available" quantity at the configured location, with
 *   changeFromQuantity (compare-and-set) and the @idempotent directive (both required since 2026-04).
 * - Orders: orders query filtered by updated_at, sorted by UPDATED_AT.
 * - Webhooks: X-Shopify-Hmac-Sha256 (base64 HMAC-SHA256 of the raw body with the client secret), deduplicated on
 *   X-Shopify-Webhook-Id; the X-Shopify-Shop-Domain must be the configured shop.
 * - Rate limits: cost-based; the throttle status in every response slows the client down before Shopify throttles.
 */
final class ShopifyAdapter implements MarketplaceAdapter
{
    public const VERSION = '2026-10';
    public const DEFAULT_SCOPES = 'read_products,read_inventory,write_inventory,read_locations,read_orders';
    private const SHOP_RE = '/^[a-zA-Z0-9][a-zA-Z0-9\-]*\.myshopify\.com$/';

    public function key(): string
    {
        return 'shopify';
    }

    public function name(): string
    {
        return 'Shopify Admin API';
    }

    public function apiVersion(): string
    {
        return self::VERSION;
    }

    public function authType(): string
    {
        return 'oauth2_authorization_code';
    }

    public function capabilities(): array
    {
        return ['products', 'inventory', 'orders', 'webhooks'];
    }

    public function docs(): array
    {
        return [
            'Authorization code grant' => 'https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/authorization-code-grant',
            'Expiring offline access tokens' => 'https://shopify.dev/docs/apps/build/authentication-authorization/access-tokens/offline-access-tokens',
            'GraphQL Admin API' => 'https://shopify.dev/docs/api/admin-graphql',
            'inventorySetQuantities' => 'https://shopify.dev/docs/api/admin-graphql/latest/mutations/inventorySetQuantities',
            'Webhook verification' => 'https://shopify.dev/docs/apps/build/webhooks/subscribe/https',
            'API rate limits' => 'https://shopify.dev/docs/api/usage/limits',
        ];
    }

    public function configFields(): array
    {
        return [
            'shop_domain' => ['label' => 'Shop domain', 'required' => true, 'help' => 'The store\'s permanent domain, e.g. my-store.myshopify.com'],
            'location_id' => ['label' => 'Inventory location ID', 'required' => false, 'help' => 'gid://shopify/Location/… — the location whose "available" quantity the ERP sets. Needed for inventory sync.'],
            'scopes' => ['label' => 'Access scopes', 'required' => false, 'help' => 'Default: ' . self::DEFAULT_SCOPES],
        ];
    }

    public function credentialTypes(): array
    {
        return [
            'client_id' => ['label' => 'Client ID (API key of the app)', 'required' => true, 'help' => 'From the app in the Shopify Dev Dashboard / Partner Dashboard'],
            'client_secret' => ['label' => 'Client secret', 'required' => true, 'help' => 'Also used to verify OAuth callbacks and webhook signatures'],
        ];
    }

    public function normalizeConfig(array $config, string $environment): array
    {
        $shop = strtolower(trim((string) ($config['shop_domain'] ?? '')));
        $shop = (string) preg_replace('#^https?://#', '', rtrim($shop, '/'));
        if (!preg_match(self::SHOP_RE, $shop)) {
            throw ValidationException::withMessage('config.shop_domain', 'Enter the shop\'s myshopify.com domain (letters, digits and hyphens), e.g. my-store.myshopify.com.');
        }
        $loc = trim((string) ($config['location_id'] ?? ''));
        if ($loc !== '' && !preg_match('#^gid://shopify/Location/\d+$#', $loc)) {
            throw ValidationException::withMessage('config.location_id', 'Use the location GID, e.g. gid://shopify/Location/123456789.');
        }
        $scopes = strtolower(trim((string) ($config['scopes'] ?? '')));
        if ($scopes !== '' && !preg_match('/^[a-z_]+(,[a-z_]+)*$/', str_replace(' ', '', $scopes))) {
            throw ValidationException::withMessage('config.scopes', 'Comma-separated scopes, e.g. ' . self::DEFAULT_SCOPES);
        }
        return ['shop_domain' => $shop, 'location_id' => $loc, 'scopes' => str_replace(' ', '', $scopes)];
    }

    public function authorizationUrl(IntegrationContext $ctx, string $state, string $redirectUri): string
    {
        $q = http_build_query(['client_id' => $ctx->requireSecret('client_id', 'client ID'), 'scope' => $ctx->config('scopes', self::DEFAULT_SCOPES),
            'redirect_uri' => $redirectUri, 'state' => $state], '', '&', PHP_QUERY_RFC3986);
        return 'https://' . $this->shop($ctx) . '/admin/oauth/authorize?' . $q;
    }

    public function completeAuthorization(IntegrationContext $ctx, array $query, string $redirectUri): array
    {
        $secret = $ctx->requireSecret('client_secret', 'client secret');
        if (!self::validCallbackHmac($query, $secret)) {
            throw new IntegrationException('The authorization callback signature is not valid.', 'authentication', false, 'invalid_hmac');
        }
        $shop = strtolower((string) ($query['shop'] ?? ''));
        if (!preg_match(self::SHOP_RE, $shop) || $shop !== $this->shop($ctx)) {
            throw new IntegrationException('The authorization came from a different shop than the one configured.', 'authentication', false, 'shop_mismatch');
        }
        $code = (string) ($query['code'] ?? '');
        if ($code === '') {
            throw new IntegrationException('Shopify did not return an authorization code.', 'authentication', false, 'missing_code');
        }
        return $this->tokenRequest($ctx, ['client_id' => $ctx->requireSecret('client_id', 'client ID'), 'client_secret' => $secret, 'code' => $code, 'expiring' => '1'], 'Exchange authorization code');
    }

    public function refreshAccessToken(IntegrationContext $ctx, string $refreshToken): array
    {
        return $this->tokenRequest($ctx, ['client_id' => $ctx->requireSecret('client_id', 'client ID'), 'client_secret' => $ctx->requireSecret('client_secret', 'client secret'),
            'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken], 'Refresh access token');
    }

    public function testConnection(IntegrationContext $ctx): array
    {
        $d = $this->graphql($ctx, 'query { shop { name myshopifyDomain currencyCode } }', [], 'Test connection');
        $shop = $d['shop'] ?? null;
        if (!is_array($shop) || !isset($shop['myshopifyDomain'])) {
            throw new IntegrationException('Shopify did not return the shop details.', 'data', false, 'missing_shop');
        }
        $details = ['Shop' => (string) $shop['name'], 'Domain' => (string) $shop['myshopifyDomain'], 'Currency' => (string) ($shop['currencyCode'] ?? '')];
        if ($ctx->config('location_id') !== '') {
            $loc = $this->graphql($ctx, 'query($id: ID!) { location(id: $id) { id name isActive } }', ['id' => $ctx->config('location_id')], 'Check inventory location');
            if (!is_array($loc['location'] ?? null)) {
                throw new IntegrationException('The configured inventory location does not exist in this shop.', 'configuration', false, 'location_not_found');
            }
            $details['Location'] = (string) $loc['location']['name'];
        }
        return ['account' => (string) $shop['myshopifyDomain'], 'details' => $details];
    }

    public function fetchListings(IntegrationContext $ctx, ?string $cursor): array
    {
        $loc = $ctx->config('location_id');
        $level = $loc !== '' ? ' inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { name quantity } }' : '';
        $q = 'query($first: Int!, $after: String' . ($loc !== '' ? ', $loc: ID!' : '') . ') { productVariants(first: $first, after: $after) {
            nodes { id sku title displayName price inventoryQuantity inventoryItem { id tracked' . $level . ' } product { id title status } }
            pageInfo { hasNextPage endCursor } } }';
        $vars = ['first' => 100, 'after' => $cursor] + ($loc !== '' ? ['loc' => $loc] : []);
        $d = $this->graphql($ctx, $q, $vars, 'Import product variants');
        $conn = $d['productVariants'] ?? null;
        if (!is_array($conn) || !is_array($conn['nodes'] ?? null)) {
            throw new IntegrationException('Shopify returned no product variant list.', 'data', false, 'missing_variants');
        }
        $items = [];
        foreach ($conn['nodes'] as $v) {
            if (!is_array($v) || !isset($v['id'], $v['product']['id'])) {
                continue;
            }
            $qty = null;
            if ($loc !== '') {
                foreach ((array) ($v['inventoryItem']['inventoryLevel']['quantities'] ?? []) as $qrow) {
                    if (($qrow['name'] ?? '') === 'available') {
                        $qty = (int) $qrow['quantity'] * Qty::SCALE;
                    }
                }
            }
            $items[] = [
                'listing_key' => (string) $v['id'], 'external_product_id' => (string) $v['product']['id'], 'external_variant_id' => (string) $v['id'],
                'external_listing_id' => (string) $v['product']['id'], 'catalog_id' => null, 'inventory_item_id' => isset($v['inventoryItem']['id']) ? (string) $v['inventoryItem']['id'] : null,
                'sku' => ($v['sku'] ?? '') !== '' ? (string) $v['sku'] : null, 'title' => (string) ($v['displayName'] ?? $v['title'] ?? ''),
                'listing_status' => strtolower((string) ($v['product']['status'] ?? '')), 'price' => self::money($v['price'] ?? null), 'currency' => null,
                'marketplace_qty' => $qty, 'manages_stock' => (bool) ($v['inventoryItem']['tracked'] ?? false),
                'attributes' => ['product_title' => (string) ($v['product']['title'] ?? ''), 'variant_title' => (string) ($v['title'] ?? '')],
            ];
        }
        $next = !empty($conn['pageInfo']['hasNextPage']) ? (string) $conn['pageInfo']['endCursor'] : null;
        return ['items' => $items, 'next' => $next];
    }

    public function currentQuantity(IntegrationContext $ctx, array $listing): ?int
    {
        $loc = $this->location($ctx);
        if (($listing['inventory_item_id'] ?? '') === '') {
            return null;
        }
        $d = $this->graphql($ctx, 'query($id: ID!, $loc: ID!) { inventoryItem(id: $id) { tracked inventoryLevel(locationId: $loc) { quantities(names: ["available"]) { name quantity } } } }',
            ['id' => $listing['inventory_item_id'], 'loc' => $loc], 'Read available quantity');
        $item = $d['inventoryItem'] ?? null;
        if (!is_array($item)) {
            throw new IntegrationException('The inventory item no longer exists in Shopify.', 'not_found', false, 'inventory_item_missing');
        }
        foreach ((array) ($item['inventoryLevel']['quantities'] ?? []) as $q) {
            if (($q['name'] ?? '') === 'available') {
                return (int) $q['quantity'] * Qty::SCALE;
            }
        }
        return null; // not stocked at this location
    }

    public function pushInventory(IntegrationContext $ctx, array $listing, int $qty, ?int $compareQty, string $idempotencyKey): array
    {
        $loc = $this->location($ctx);
        if (($listing['inventory_item_id'] ?? '') === '') {
            throw new IntegrationException('This variant has no inventory item in Shopify.', 'data', false, 'no_inventory_item');
        }
        $whole = intdiv(max(0, $qty), Qty::SCALE); // Shopify quantities are whole units; never round up
        $mutation = 'mutation inventorySetQuantities($input: InventorySetQuantitiesInput!, $idempotencyKey: String!) {
            inventorySetQuantities(input: $input) @idempotent(key: $idempotencyKey) {
              inventoryAdjustmentGroup { reason changes { name delta quantityAfterChange } }
              userErrors { code field message } } }';
        $input = ['name' => 'available', 'reason' => 'correction', 'referenceDocumentUri' => 'erp://business-erp/inventory-sync/' . $idempotencyKey,
            'quantities' => [['inventoryItemId' => (string) $listing['inventory_item_id'], 'locationId' => $loc, 'quantity' => $whole,
                'changeFromQuantity' => $compareQty === null ? null : intdiv($compareQty, Qty::SCALE)]]];
        $d = $this->graphql($ctx, $mutation, ['input' => $input, 'idempotencyKey' => substr($idempotencyKey, 0, 64)], 'Set available quantity');
        $res = $d['inventorySetQuantities'] ?? null;
        if (!is_array($res)) {
            throw new IntegrationException('Shopify did not confirm the quantity change.', 'data', false, 'no_result');
        }
        foreach ((array) ($res['userErrors'] ?? []) as $e) {
            $code = (string) ($e['code'] ?? '');
            if ($code === 'CHANGE_FROM_QUANTITY_STALE') {
                throw new IntegrationException('The quantity on Shopify changed since the ERP last read it.', 'conflict', false, $code);
            }
            throw new IntegrationException('Shopify rejected the quantity: ' . (string) ($e['message'] ?? $code), 'validation', false, $code !== '' ? $code : 'user_error');
        }
        return ['pushed_qty' => $whole * Qty::SCALE, 'message' => 'Shopify available quantity set to ' . $whole];
    }

    public function fetchOrders(IntegrationContext $ctx, ?string $since, ?string $cursor): array
    {
        $filter = $since !== null ? "updated_at:>='" . gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($since . ' UTC')) . "'" : null;
        $q = 'query($first: Int!, $after: String, $query: String) { orders(first: $first, after: $after, query: $query, sortKey: UPDATED_AT) {
            nodes { ' . self::ORDER_FIELDS . ' } pageInfo { hasNextPage endCursor } } }';
        $d = $this->graphql($ctx, $q, ['first' => 50, 'after' => $cursor, 'query' => $filter], 'Import orders');
        $conn = $d['orders'] ?? null;
        if (!is_array($conn) || !is_array($conn['nodes'] ?? null)) {
            throw new IntegrationException('Shopify returned no order list.', 'data', false, 'missing_orders');
        }
        $items = [];
        $high = null;
        foreach ($conn['nodes'] as $o) {
            $n = $this->normalizeOrder($o);
            $items[] = $n;
            if ($n['updated_at'] !== null && ($high === null || $n['updated_at'] > $high)) {
                $high = $n['updated_at'];
            }
        }
        return ['items' => $items, 'next' => !empty($conn['pageInfo']['hasNextPage']) ? (string) $conn['pageInfo']['endCursor'] : null, 'high_water' => $high];
    }

    public function fetchOrder(IntegrationContext $ctx, string $externalOrderId): array
    {
        $id = str_starts_with($externalOrderId, 'gid://') ? $externalOrderId : 'gid://shopify/Order/' . preg_replace('/\D/', '', $externalOrderId);
        $d = $this->graphql($ctx, 'query($id: ID!) { order(id: $id) { ' . self::ORDER_FIELDS . ' } }', ['id' => $id], 'Read order');
        if (!is_array($d['order'] ?? null)) {
            throw new IntegrationException('The order was not found in Shopify.', 'not_found', false, 'order_not_found');
        }
        return $this->normalizeOrder($d['order']);
    }

    public function verifyWebhook(IntegrationContext $ctx, array $headers, string $body): array
    {
        $sig = (string) ($headers['x-shopify-hmac-sha256'] ?? '');
        if ($sig === '') {
            throw new IntegrationException('The webhook has no signature.', 'authentication', false, 'missing_signature');
        }
        $expected = base64_encode(hash_hmac('sha256', $body, $ctx->requireSecret('client_secret', 'client secret'), true));
        if (!hash_equals($expected, $sig)) {
            throw new IntegrationException('The webhook signature is not valid.', 'authentication', false, 'invalid_signature');
        }
        $shop = strtolower((string) ($headers['x-shopify-shop-domain'] ?? ''));
        if ($shop !== $this->shop($ctx)) {
            throw new IntegrationException('The webhook came from a different shop.', 'authentication', false, 'shop_mismatch');
        }
        $id = (string) ($headers['x-shopify-webhook-id'] ?? '');
        $topic = (string) ($headers['x-shopify-topic'] ?? '');
        if ($id === '' || $topic === '') {
            throw new IntegrationException('The webhook is missing its id or topic header.', 'validation', false, 'malformed');
        }
        $at = (string) ($headers['x-shopify-triggered-at'] ?? '');
        $kind = match (true) {
            str_starts_with($topic, 'orders/') => 'order',
            str_starts_with($topic, 'products/'), str_starts_with($topic, 'inventory_levels/'), str_starts_with($topic, 'inventory_items/') => 'product',
            default => 'other',
        };
        return ['event_id' => $id, 'topic' => $topic, 'triggered_at' => $at !== '' && strtotime($at) !== false ? gmdate('Y-m-d H:i:s', (int) strtotime($at)) : null, 'kind' => $kind];
    }

    /** OAuth callback HMAC: all query params except hmac, sorted, joined as name=value with &, HMAC-SHA256 hex. @param array<string, mixed> $query */
    public static function validCallbackHmac(array $query, string $secret): bool
    {
        $hmac = (string) ($query['hmac'] ?? '');
        if ($hmac === '') {
            return false;
        }
        $params = $query;
        unset($params['hmac'], $params['signature']);
        ksort($params);
        $pairs = [];
        foreach ($params as $k => $v) {
            $pairs[] = $k . '=' . (is_array($v) ? '["' . implode('", "', $v) . '"]' : (string) $v);
        }
        return hash_equals(hash_hmac('sha256', implode('&', $pairs), $secret), strtolower($hmac));
    }

    // ---------------------------------------------------------------- internals

    private const ORDER_FIELDS = 'id name createdAt updatedAt cancelledAt displayFinancialStatus displayFulfillmentStatus currencyCode
        subtotalPriceSet { shopMoney { amount currencyCode } } totalDiscountsSet { shopMoney { amount } } totalTaxSet { shopMoney { amount } }
        totalShippingPriceSet { shopMoney { amount } } totalPriceSet { shopMoney { amount currencyCode } }
        shippingAddress { city province zip countryCodeV2 }
        lineItems(first: 100) { nodes { id sku name quantity variant { id } product { id } originalUnitPriceSet { shopMoney { amount } }
          totalDiscountSet { shopMoney { amount } } taxLines { priceSet { shopMoney { amount } } } } pageInfo { hasNextPage } }';

    /** @param mixed $o @return array<string, mixed> */
    public function normalizeOrder(mixed $o): array
    {
        if (!is_array($o) || !isset($o['id'])) {
            throw new IntegrationException('Shopify returned an order without an id.', 'data', false, 'order_without_id');
        }
        $warnings = [];
        $items = [];
        foreach ((array) ($o['lineItems']['nodes'] ?? []) as $li) {
            $qty = (int) ($li['quantity'] ?? 0);
            $unit = self::money($li['originalUnitPriceSet']['shopMoney']['amount'] ?? null) ?? 0;
            $disc = self::money($li['totalDiscountSet']['shopMoney']['amount'] ?? null) ?? 0;
            $tax = 0;
            foreach ((array) ($li['taxLines'] ?? []) as $tl) {
                $tax += self::money($tl['priceSet']['shopMoney']['amount'] ?? null) ?? 0;
            }
            $items[] = ['external_item_id' => (string) ($li['id'] ?? ''), 'sku' => ($li['sku'] ?? '') !== '' ? (string) $li['sku'] : null,
                'external_product_id' => isset($li['variant']['id']) ? (string) $li['variant']['id'] : (isset($li['product']['id']) ? (string) $li['product']['id'] : null),
                'listing_key' => isset($li['variant']['id']) ? (string) $li['variant']['id'] : null, 'title' => (string) ($li['name'] ?? ''),
                'quantity' => $qty * Qty::SCALE, 'unit_price' => $unit, 'discount' => $disc, 'tax' => $tax, 'shipping' => 0, 'line_total' => $unit * $qty - $disc];
        }
        if (!empty($o['lineItems']['pageInfo']['hasNextPage'])) {
            $warnings[] = 'The order has more than 100 line items; only the first 100 were imported.';
        }
        $addr = is_array($o['shippingAddress'] ?? null) ? $o['shippingAddress'] : [];
        $fin = strtolower((string) ($o['displayFinancialStatus'] ?? ''));
        return [
            'external_order_id' => (string) $o['id'], 'display_ref' => (string) ($o['name'] ?? ''),
            'order_date' => self::time($o['createdAt'] ?? null), 'updated_at' => self::time($o['updatedAt'] ?? null),
            'order_status' => !empty($o['cancelledAt']) ? 'cancelled' : 'open', 'payment_status' => $fin !== '' ? $fin : null,
            'fulfillment_status' => strtolower((string) ($o['displayFulfillmentStatus'] ?? '')) ?: null, 'fulfillment_channel' => 'merchant',
            'currency' => (string) ($o['currencyCode'] ?? $o['totalPriceSet']['shopMoney']['currencyCode'] ?? ''),
            'items_total' => self::money($o['subtotalPriceSet']['shopMoney']['amount'] ?? null) ?? 0, 'discount_total' => self::money($o['totalDiscountsSet']['shopMoney']['amount'] ?? null) ?? 0,
            'tax_total' => self::money($o['totalTaxSet']['shopMoney']['amount'] ?? null) ?? 0, 'shipping_total' => self::money($o['totalShippingPriceSet']['shopMoney']['amount'] ?? null) ?? 0,
            'fee_total' => null, 'grand_total' => self::money($o['totalPriceSet']['shopMoney']['amount'] ?? null) ?? 0,
            'ship_city' => $addr['city'] ?? null, 'ship_state' => $addr['province'] ?? null, 'ship_postal_code' => $addr['zip'] ?? null, 'ship_country' => $addr['countryCodeV2'] ?? null,
            'customer' => [], 'items' => $items, 'raw' => $o, 'warnings' => $warnings,
        ];
    }

    /** @param array<string, mixed> $vars @return array<string, mixed> data */
    private function graphql(IntegrationContext $ctx, string $query, array $vars, string $purpose): array
    {
        $req = new HttpRequest('POST', 'https://' . $this->shop($ctx) . '/admin/api/' . self::VERSION . '/graphql.json',
            ['Content-Type' => 'application/json', 'Accept' => 'application/json', 'X-Shopify-Access-Token' => $ctx->accessToken()],
            (string) json_encode(['query' => $query, 'variables' => (object) array_filter($vars, static fn ($v) => $v !== null)], JSON_UNESCAPED_SLASHES));
        $res = $ctx->http->send($req, $purpose);
        $this->check($res);
        $json = $res->json();
        $this->throttle($ctx, $json);
        foreach ((array) ($json['errors'] ?? []) as $e) {
            $code = (string) ($e['extensions']['code'] ?? '');
            $msg = is_array($e) ? (string) ($e['message'] ?? 'GraphQL error') : (string) $e;
            throw match ($code) {
                'THROTTLED' => new IntegrationException('Shopify throttled the request.', 'rate_limit', true, $code, 200, 2),
                'ACCESS_DENIED' => new IntegrationException('The app is missing an access scope: ' . $msg, 'authorization', false, $code),
                default => new IntegrationException('Shopify rejected the request: ' . $msg, 'validation', false, $code !== '' ? $code : 'graphql_error'),
            };
        }
        if (!isset($json['data']) || !is_array($json['data'])) {
            throw new IntegrationException('Shopify returned no data.', 'data', false, 'no_data');
        }
        return $json['data'];
    }

    /** @param array<string, string> $form @return array<string, mixed> */
    private function tokenRequest(IntegrationContext $ctx, array $form, string $purpose): array
    {
        $req = new HttpRequest('POST', 'https://' . $this->shop($ctx) . '/admin/oauth/access_token',
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], http_build_query($form, '', '&', PHP_QUERY_RFC3986));
        $res = $ctx->http->send($req, $purpose);
        if ($res->status === 400 || $res->status === 401) {
            throw new IntegrationException('Shopify refused the token request — authorize the store again.', 'authentication', false, 'token_' . $res->status, $res->status);
        }
        $this->check($res);
        $j = $res->json();
        if (!is_string($j['access_token'] ?? null) || $j['access_token'] === '') {
            throw new IntegrationException('Shopify did not return an access token.', 'authentication', false, 'no_access_token');
        }
        return ['access_token' => $j['access_token'], 'refresh_token' => is_string($j['refresh_token'] ?? null) ? $j['refresh_token'] : null,
            'expires_in' => isset($j['expires_in']) ? (int) $j['expires_in'] : null, 'refresh_expires_in' => isset($j['refresh_token_expires_in']) ? (int) $j['refresh_token_expires_in'] : null,
            'scopes' => is_string($j['scope'] ?? null) ? $j['scope'] : null, 'account_ref' => $this->shop($ctx)];
    }

    private function check(HttpResponse $res): void
    {
        if ($res->ok()) {
            return;
        }
        $msg = match ($res->status) {
            401 => 'Shopify rejected the access token.',
            402 => 'The Shopify store is frozen (payment required).',
            403 => 'The app is not allowed to do this in the store.',
            404 => 'Not found in Shopify (check the shop domain and API version).',
            423 => 'The Shopify store is locked.',
            default => 'Shopify returned HTTP ' . $res->status . '.',
        };
        if (in_array($res->status, [402, 423], true)) {
            throw new IntegrationException($msg, 'authorization', false, 'http_' . $res->status, $res->status);
        }
        throw IntegrationException::fromStatus($res->status, $msg);
    }

    /** Keep a margin in the cost bucket: wait when what is left would not cover another call of the same cost. @param array<string, mixed> $json */
    private function throttle(IntegrationContext $ctx, array $json): void
    {
        $cost = $json['extensions']['cost'] ?? null;
        if (!is_array($cost) || !is_array($cost['throttleStatus'] ?? null)) {
            return;
        }
        $available = (float) ($cost['throttleStatus']['currentlyAvailable'] ?? 0);
        $restore = max(1.0, (float) ($cost['throttleStatus']['restoreRate'] ?? 50));
        $need = (float) ($cost['requestedQueryCost'] ?? 0);
        if ($need > 0 && $available < $need) {
            $ctx->http->throttleFor((int) ceil(($need - $available) / $restore), 'cost ' . $available . '/' . ($cost['throttleStatus']['maximumAvailable'] ?? '?'));
        }
    }

    private function shop(IntegrationContext $ctx): string
    {
        $shop = $ctx->config('shop_domain');
        if (!preg_match(self::SHOP_RE, $shop)) {
            throw IntegrationException::configuration('Set the shop domain (…myshopify.com) in the integration settings.');
        }
        return $shop;
    }

    private function location(IntegrationContext $ctx): string
    {
        $loc = $ctx->config('location_id');
        if ($loc === '') {
            throw IntegrationException::configuration('Set the Shopify inventory location ID in the integration settings before syncing inventory.');
        }
        return $loc;
    }

    private static function money(mixed $v): ?int
    {
        if (!is_numeric($v)) {
            return null;
        }
        try {
            return Money::fromDb((string) $v);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function time(mixed $v): ?string
    {
        $t = is_string($v) ? strtotime($v) : false;
        return $t === false ? null : gmdate('Y-m-d H:i:s', $t);
    }
}
