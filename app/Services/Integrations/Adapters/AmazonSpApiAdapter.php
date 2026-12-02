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
 * Amazon Selling Partner API (SP-API) — India marketplace by default (A21TJRUUN4KGV, EU endpoint).
 *
 * - Authorization: Login with Amazon (LWA). Either the seller authorizes the application through the website
 *   authorization workflow (Seller Central consent page → spapi_oauth_code, exchanged within 5 minutes for a
 *   refresh token) or a private (self-authorized) application stores its refresh token as a credential.
 *   Access tokens (1 hour) are obtained from https://api.amazon.com/auth/o2/token and sent as x-amz-access-token.
 * - Listings Items API 2021-08-01: searchListingsItems to import SKUs, getListingsItem to read the merchant-
 *   fulfilled quantity, patchListingsItem to set fulfillment_availability (DEFAULT channel only — FBA stock is
 *   Amazon's and is never set by the ERP).
 * - Orders API v2026-01-01 searchOrders (Orders v0 is deprecated).
 * - No HTTP webhooks: SP-API notifications are delivered through Amazon SQS / EventBridge, which this ERP does
 *   not consume — order sync is scheduled polling.
 * - Rate limits: per-operation usage plans; x-amzn-RateLimit-Limit is recorded and 429 responses are honoured.
 */
final class AmazonSpApiAdapter implements MarketplaceAdapter
{
    public const ORDERS_VERSION = '2026-01-01';
    public const LISTINGS_VERSION = '2021-08-01';
    public const LWA_TOKEN_URL = 'https://api.amazon.com/auth/o2/token';
    public const REGIONS = [
        'eu' => ['Europe / India / Middle East', 'sellingpartnerapi-eu.amazon.com'],
        'na' => ['North America / Brazil', 'sellingpartnerapi-na.amazon.com'],
        'fe' => ['Far East (Japan, Singapore, Australia)', 'sellingpartnerapi-fe.amazon.com'],
    ];
    public const INDIA = 'A21TJRUUN4KGV';
    /** Days looked back on the first (full) order sync: searchOrders requires a start time. */
    public const FIRST_SYNC_DAYS = 30;

    public function key(): string
    {
        return 'amazon_sp_api';
    }

    public function name(): string
    {
        return 'Amazon Selling Partner API';
    }

    public function apiVersion(): string
    {
        return 'orders ' . self::ORDERS_VERSION . ' · listings ' . self::LISTINGS_VERSION;
    }

    public function authType(): string
    {
        return 'lwa_refresh_token';
    }

    public function capabilities(): array
    {
        return ['products', 'inventory', 'orders'];
    }

    public function docs(): array
    {
        return [
            'Connect to the SP-API (LWA access tokens)' => 'https://developer-docs.amazon.com/sp-api/docs/connecting-to-the-selling-partner-api',
            'Website authorization workflow' => 'https://developer-docs.amazon.com/sp-api/docs/website-authorization-workflow',
            'Self-authorization' => 'https://developer-docs.amazon.com/sp-api/docs/self-authorization',
            'SP-API endpoints & marketplace IDs' => 'https://developer-docs.amazon.com/sp-api/docs/sp-api-endpoints',
            'Orders API v2026-01-01' => 'https://developer-docs.amazon.com/sp-api/reference/searchorders',
            'Listings Items API 2021-08-01' => 'https://developer-docs.amazon.com/sp-api/docs/listings-items-api-v2021-08-01-reference',
            'Usage plans and rate limits' => 'https://developer-docs.amazon.com/sp-api/docs/usage-plans-and-rate-limits',
        ];
    }

    public function configFields(): array
    {
        return [
            'region' => ['label' => 'SP-API region', 'required' => true, 'help' => 'eu for India (sellingpartnerapi-eu.amazon.com)'],
            'marketplace_id' => ['label' => 'Marketplace ID', 'required' => true, 'help' => 'A21TJRUUN4KGV = Amazon.in'],
            'selling_partner_id' => ['label' => 'Selling partner (merchant) ID', 'required' => false, 'help' => 'Filled in by the website authorization; needed for the Listings API'],
            'application_id' => ['label' => 'Application ID', 'required' => false, 'help' => 'amzn1.sp.solution.… — only for the website authorization workflow'],
            'seller_central_url' => ['label' => 'Seller Central URL', 'required' => false, 'help' => 'Default https://sellercentral.amazon.in'],
            'draft_app' => ['label' => 'Application is in draft', 'required' => false, 'help' => '"yes" adds version=beta to the consent URL'],
        ];
    }

    public function credentialTypes(): array
    {
        return [
            'client_id' => ['label' => 'LWA client identifier', 'required' => true, 'help' => 'From the app in Solution Provider Portal / Seller Central Developer Central'],
            'client_secret' => ['label' => 'LWA client secret', 'required' => true, 'help' => 'Rotate it before it expires (Amazon requires periodic rotation)'],
            'refresh_token' => ['label' => 'LWA refresh token (self-authorized app)', 'required' => false, 'help' => 'Only for a private app authorized in Seller Central; otherwise use "Authorize"'],
        ];
    }

    public function normalizeConfig(array $config, string $environment): array
    {
        $region = strtolower(trim((string) ($config['region'] ?? 'eu')));
        if (!isset(self::REGIONS[$region])) {
            throw ValidationException::withMessage('config.region', 'Choose eu, na or fe.');
        }
        $mp = strtoupper(trim((string) ($config['marketplace_id'] ?? self::INDIA))) ?: self::INDIA;
        if (!preg_match('/^[A-Z0-9]{10,16}$/', $mp)) {
            throw ValidationException::withMessage('config.marketplace_id', 'Enter an Amazon marketplace ID, e.g. A21TJRUUN4KGV.');
        }
        $sp = strtoupper(trim((string) ($config['selling_partner_id'] ?? '')));
        if ($sp !== '' && !preg_match('/^[A-Z0-9]{8,20}$/', $sp)) {
            throw ValidationException::withMessage('config.selling_partner_id', 'The selling partner ID has letters and digits only.');
        }
        $app = trim((string) ($config['application_id'] ?? ''));
        if ($app !== '' && !preg_match('/^amzn1\.sp\.solution\.[a-z0-9\-]+$/i', $app)) {
            throw ValidationException::withMessage('config.application_id', 'The application ID looks like amzn1.sp.solution.…');
        }
        $sc = rtrim(trim((string) ($config['seller_central_url'] ?? '')), '/') ?: 'https://sellercentral.amazon.in';
        if (!preg_match('#^https://sellercentral(-europe)?\.amazon\.[a-z.]+$#', $sc)) {
            throw ValidationException::withMessage('config.seller_central_url', 'Enter the https:// Seller Central address, e.g. https://sellercentral.amazon.in.');
        }
        return ['region' => $region, 'marketplace_id' => $mp, 'selling_partner_id' => $sp, 'application_id' => $app, 'seller_central_url' => $sc,
            'draft_app' => in_array(strtolower((string) ($config['draft_app'] ?? '')), ['1', 'yes', 'true', 'on'], true) ? 'yes' : ''];
    }

    public function authorizationUrl(IntegrationContext $ctx, string $state, string $redirectUri): string
    {
        $app = $ctx->config('application_id');
        if ($app === '') {
            throw IntegrationException::configuration('Set the application ID to use the website authorization workflow, or store a self-authorization refresh token as a credential.');
        }
        $q = ['application_id' => $app, 'state' => $state, 'redirect_uri' => $redirectUri] + ($ctx->config('draft_app') === 'yes' ? ['version' => 'beta'] : []);
        return $ctx->config('seller_central_url', 'https://sellercentral.amazon.in') . '/apps/authorize/consent?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    public function completeAuthorization(IntegrationContext $ctx, array $query, string $redirectUri): array
    {
        $code = (string) ($query['spapi_oauth_code'] ?? '');
        $sp = strtoupper((string) ($query['selling_partner_id'] ?? ''));
        if ($code === '' || !preg_match('/^[A-Z0-9]{8,20}$/', $sp)) {
            throw new IntegrationException('Amazon did not return an authorization code and selling partner ID.', 'authentication', false, 'missing_code');
        }
        $configured = $ctx->config('selling_partner_id');
        if ($configured !== '' && $configured !== $sp) {
            throw new IntegrationException('The authorization belongs to a different selling partner than the one configured.', 'authentication', false, 'seller_mismatch');
        }
        $t = $this->lwa($ctx, ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri], 'Exchange authorization code');
        if ($t['refresh_token'] === null) {
            throw new IntegrationException('Amazon did not return a refresh token.', 'authentication', false, 'no_refresh_token');
        }
        return $t + ['account_ref' => $sp];
    }

    public function refreshAccessToken(IntegrationContext $ctx, string $refreshToken): array
    {
        return $this->lwa($ctx, ['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken], 'Get access token (LWA)');
    }

    public function testConnection(IntegrationContext $ctx): array
    {
        $j = $this->call($ctx, 'GET', '/sellers/v1/marketplaceParticipations', [], null, 'Test connection')->json();
        $found = null;
        foreach ((array) ($j['payload'] ?? []) as $p) {
            if (($p['marketplace']['id'] ?? '') === $ctx->config('marketplace_id')) {
                $found = $p;
            }
        }
        if (!is_array($j['payload'] ?? null)) {
            throw new IntegrationException('Amazon returned no marketplace participations.', 'data', false, 'no_payload');
        }
        if ($found === null) {
            throw new IntegrationException('This seller does not participate in marketplace ' . $ctx->config('marketplace_id') . '.', 'configuration', false, 'not_participating');
        }
        return ['account' => $ctx->config('selling_partner_id') ?: (string) ($found['marketplace']['name'] ?? ''),
            'details' => ['Marketplace' => (string) ($found['marketplace']['name'] ?? $ctx->config('marketplace_id')), 'Country' => (string) ($found['marketplace']['countryCode'] ?? ''),
                'Participating' => !empty($found['participation']['isParticipating']) ? 'Yes' : 'No', 'Region endpoint' => $this->host($ctx)]];
    }

    public function fetchListings(IntegrationContext $ctx, ?string $cursor): array
    {
        $q = ['marketplaceIds' => $ctx->config('marketplace_id'), 'includedData' => 'summaries,offers,fulfillmentAvailability', 'pageSize' => 20];
        if ($cursor !== null) {
            $q['pageToken'] = $cursor;
        }
        $j = $this->call($ctx, 'GET', '/listings/' . self::LISTINGS_VERSION . '/items/' . rawurlencode($this->seller($ctx)), $q, null, 'Import listings')->json();
        if (!is_array($j['items'] ?? null)) {
            throw new IntegrationException('Amazon returned no listing list.', 'data', false, 'no_items');
        }
        $items = [];
        foreach ($j['items'] as $it) {
            if (!is_array($it) || ($it['sku'] ?? '') === '') {
                continue;
            }
            $items[] = $this->listing($ctx, $it);
        }
        $next = $j['pagination']['nextToken'] ?? null;
        return ['items' => $items, 'next' => is_string($next) && $next !== '' ? $next : null];
    }

    public function currentQuantity(IntegrationContext $ctx, array $listing): ?int
    {
        $j = $this->call($ctx, 'GET', '/listings/' . self::LISTINGS_VERSION . '/items/' . rawurlencode($this->seller($ctx)) . '/' . rawurlencode((string) $listing['sku']),
            ['marketplaceIds' => $ctx->config('marketplace_id'), 'includedData' => 'fulfillmentAvailability'], null, 'Read listing quantity')->json();
        foreach ((array) ($j['fulfillmentAvailability'] ?? []) as $fa) {
            if (($fa['fulfillmentChannelCode'] ?? '') === 'DEFAULT' && isset($fa['quantity'])) {
                return (int) $fa['quantity'] * Qty::SCALE;
            }
        }
        return null;
    }

    public function pushInventory(IntegrationContext $ctx, array $listing, int $qty, ?int $compareQty, string $idempotencyKey): array
    {
        $attrs = is_array($listing['attributes'] ?? null) ? $listing['attributes'] : (array) json_decode((string) ($listing['attributes'] ?? ''), true);
        if (($attrs['fulfillment_channel'] ?? 'DEFAULT') !== 'DEFAULT') {
            throw new IntegrationException('This SKU is fulfilled by Amazon; its quantity is managed by Amazon, not the ERP.', 'unsupported', false, 'afn_listing');
        }
        $whole = intdiv(max(0, $qty), Qty::SCALE);
        $body = ['productType' => (string) ($attrs['product_type'] ?? 'PRODUCT') ?: 'PRODUCT', 'patches' => [[
            'op' => 'replace', 'path' => '/attributes/fulfillment_availability',
            'value' => [['fulfillment_channel_code' => 'DEFAULT', 'quantity' => $whole]],
        ]]];
        $j = $this->call($ctx, 'PATCH', '/listings/' . self::LISTINGS_VERSION . '/items/' . rawurlencode($this->seller($ctx)) . '/' . rawurlencode((string) $listing['sku']),
            ['marketplaceIds' => $ctx->config('marketplace_id')], $body, 'Set merchant-fulfilled quantity')->json();
        $status = (string) ($j['status'] ?? '');
        if ($status !== 'ACCEPTED') {
            $issues = [];
            foreach ((array) ($j['issues'] ?? []) as $i) {
                $issues[] = (string) ($i['message'] ?? $i['code'] ?? '');
            }
            throw new IntegrationException('Amazon did not accept the quantity: ' . ($issues !== [] ? implode('; ', $issues) : ($status ?: 'no status')), 'validation', false, 'listing_' . strtolower($status ?: 'unknown'));
        }
        return ['pushed_qty' => $whole * Qty::SCALE, 'message' => 'Amazon accepted quantity ' . $whole . ' (submission ' . (string) ($j['submissionId'] ?? '?') . '; applied asynchronously)'];
    }

    public function fetchOrders(IntegrationContext $ctx, ?string $since, ?string $cursor): array
    {
        $q = ['marketplaceIds' => $ctx->config('marketplace_id'), 'maxResultsPerPage' => 100, 'includedData' => 'PROCEEDS,FULFILLMENT'];
        if ($cursor !== null) {
            $q['paginationToken'] = $cursor;
        } else {
            $from = $since ?? gmdate('Y-m-d H:i:s', time() - self::FIRST_SYNC_DAYS * 86400);
            $q['lastUpdatedAfter'] = gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($from . ' UTC'));
        }
        $j = $this->call($ctx, 'GET', '/orders/' . self::ORDERS_VERSION . '/orders', $q, null, 'Import orders')->json();
        if (!is_array($j['orders'] ?? null)) {
            throw new IntegrationException('Amazon returned no order list.', 'data', false, 'no_orders');
        }
        $items = [];
        $high = null;
        foreach ($j['orders'] as $o) {
            $n = $this->normalizeOrder($o);
            $items[] = $n;
            if ($n['updated_at'] !== null && ($high === null || $n['updated_at'] > $high)) {
                $high = $n['updated_at'];
            }
        }
        $next = $j['pagination']['nextToken'] ?? null;
        return ['items' => $items, 'next' => is_string($next) && $next !== '' ? $next : null, 'high_water' => $high];
    }

    public function fetchOrder(IntegrationContext $ctx, string $externalOrderId): array
    {
        if (!preg_match('/^\d{3}-\d{7}-\d{7}$/', $externalOrderId)) {
            throw new IntegrationException('Not an Amazon order id.', 'validation', false, 'bad_id');
        }
        $j = $this->call($ctx, 'GET', '/orders/' . self::ORDERS_VERSION . '/orders/' . $externalOrderId, ['includedData' => 'PROCEEDS,FULFILLMENT'], null, 'Read order')->json();
        return $this->normalizeOrder($j['order'] ?? $j);
    }

    public function verifyWebhook(IntegrationContext $ctx, array $headers, string $body): array
    {
        throw IntegrationException::unsupported('Amazon SP-API sends notifications through Amazon SQS / EventBridge, not HTTP webhooks. Orders are synced on a schedule.');
    }

    // ---------------------------------------------------------------- internals

    /** @param array<string, mixed> $it @return array<string, mixed> */
    private function listing(IntegrationContext $ctx, array $it): array
    {
        $mp = $ctx->config('marketplace_id');
        $sum = [];
        foreach ((array) ($it['summaries'] ?? []) as $s) {
            if (($s['marketplaceId'] ?? '') === $mp) {
                $sum = $s;
            }
        }
        $price = null;
        $currency = null;
        foreach ((array) ($it['offers'] ?? []) as $o) {
            if (($o['marketplaceId'] ?? $mp) === $mp && ($o['offerType'] ?? 'B2C') === 'B2C' && isset($o['price']['amount'])) {
                $price = self::money($o['price']['amount']);
                $currency = (string) ($o['price']['currencyCode'] ?? '');
            }
        }
        $qty = null;
        $channel = null;
        foreach ((array) ($it['fulfillmentAvailability'] ?? []) as $fa) {
            $channel ??= (string) ($fa['fulfillmentChannelCode'] ?? '');
            if (($fa['fulfillmentChannelCode'] ?? '') === 'DEFAULT') {
                $channel = 'DEFAULT';
                $qty = isset($fa['quantity']) ? (int) $fa['quantity'] * Qty::SCALE : null;
            }
        }
        $status = (array) ($sum['status'] ?? []);
        return [
            'listing_key' => 'sku:' . (string) $it['sku'], 'external_product_id' => isset($sum['asin']) ? (string) $sum['asin'] : null, 'external_variant_id' => null,
            'external_listing_id' => (string) $it['sku'], 'catalog_id' => isset($sum['asin']) ? (string) $sum['asin'] : null, 'inventory_item_id' => null,
            'sku' => (string) $it['sku'], 'title' => mb_substr((string) ($sum['itemName'] ?? ''), 0, 255),
            'listing_status' => $status !== [] ? strtolower(implode(',', array_map('strval', $status))) : null, 'price' => $price, 'currency' => $currency ?: null,
            'marketplace_qty' => $qty, 'manages_stock' => $channel === 'DEFAULT' || $channel === null,
            'attributes' => ['product_type' => (string) ($sum['productType'] ?? ''), 'condition' => (string) ($sum['conditionType'] ?? ''), 'fulfillment_channel' => $channel ?? 'DEFAULT'],
        ];
    }

    /** @param mixed $o @return array<string, mixed> */
    public function normalizeOrder(mixed $o): array
    {
        if (!is_array($o) || ($o['orderId'] ?? '') === '') {
            throw new IntegrationException('Amazon returned an order without an orderId.', 'data', false, 'order_without_id');
        }
        $warnings = [];
        $items = [];
        $itemsTotal = $discount = $tax = $shipping = 0;
        foreach ((array) ($o['orderItems'] ?? []) as $li) {
            $qty = (int) ($li['quantityOrdered'] ?? 0);
            $unit = self::money($li['product']['price']['unitPrice']['amount'] ?? null);
            $b = ['ITEM' => 0, 'SHIPPING' => 0, 'DISCOUNT' => 0, 'TAX' => 0];
            foreach ((array) ($li['proceeds']['breakdowns'] ?? []) as $bd) {
                $type = strtoupper((string) ($bd['type'] ?? ''));
                $amt = self::money($bd['subtotal']['amount'] ?? null) ?? 0;
                if (isset($b[$type])) {
                    $b[$type] += $amt;
                }
            }
            if ($unit === null && $qty > 0 && $b['ITEM'] !== 0) {
                $unit = intdiv($b['ITEM'], $qty);
            }
            if ($unit === null) {
                $warnings[] = 'Item ' . (string) ($li['orderItemId'] ?? '?') . ' has no price yet (pending orders often do not).';
            }
            $lineDiscount = abs($b['DISCOUNT']);
            $items[] = ['external_item_id' => (string) ($li['orderItemId'] ?? ''), 'sku' => ($li['product']['sellerSku'] ?? '') !== '' ? (string) $li['product']['sellerSku'] : null,
                'external_product_id' => isset($li['product']['asin']) ? (string) $li['product']['asin'] : null,
                'listing_key' => ($li['product']['sellerSku'] ?? '') !== '' ? 'sku:' . $li['product']['sellerSku'] : null, 'title' => (string) ($li['product']['title'] ?? ''),
                'quantity' => $qty * Qty::SCALE, 'unit_price' => $unit ?? 0, 'discount' => $lineDiscount, 'tax' => $b['TAX'], 'shipping' => $b['SHIPPING'],
                'line_total' => ($b['ITEM'] !== 0 ? $b['ITEM'] : ($unit ?? 0) * $qty) - $lineDiscount];
            $itemsTotal += $b['ITEM'] !== 0 ? $b['ITEM'] : ($unit ?? 0) * $qty;
            $discount += $lineDiscount;
            $tax += $b['TAX'];
            $shipping += $b['SHIPPING'];
        }
        $grand = self::money($o['proceeds']['grandTotal']['amount'] ?? null);
        $addr = is_array($o['recipient']['deliveryAddress'] ?? null) ? $o['recipient']['deliveryAddress'] : [];
        return [
            'external_order_id' => (string) $o['orderId'], 'display_ref' => (string) $o['orderId'],
            'order_date' => self::time($o['createdTime'] ?? null), 'updated_at' => self::time($o['lastUpdatedTime'] ?? null),
            'order_status' => strtolower((string) ($o['fulfillment']['fulfillmentStatus'] ?? '')) ?: null, 'payment_status' => null,
            'fulfillment_status' => strtolower((string) ($o['fulfillment']['fulfillmentStatus'] ?? '')) ?: null,
            'fulfillment_channel' => strtolower((string) ($o['fulfillment']['fulfilledBy'] ?? '')) ?: null,
            'currency' => (string) ($o['proceeds']['grandTotal']['currencyCode'] ?? ''), 'items_total' => $itemsTotal, 'discount_total' => $discount, 'tax_total' => $tax,
            'shipping_total' => $shipping, 'fee_total' => null, 'grand_total' => $grand ?? ($itemsTotal - $discount + $tax + $shipping),
            'ship_city' => $addr['city'] ?? null, 'ship_state' => $addr['stateOrRegion'] ?? null, 'ship_postal_code' => $addr['postalCode'] ?? null, 'ship_country' => $addr['countryCode'] ?? null,
            'customer' => [], 'items' => $items, 'raw' => $o, 'warnings' => $warnings,
        ];
    }

    /** @param array<string, string> $form @return array<string, mixed> */
    private function lwa(IntegrationContext $ctx, array $form, string $purpose): array
    {
        $form += ['client_id' => $ctx->requireSecret('client_id', 'LWA client identifier'), 'client_secret' => $ctx->requireSecret('client_secret', 'LWA client secret')];
        $res = $ctx->http->send(new HttpRequest('POST', self::LWA_TOKEN_URL, ['Content-Type' => 'application/x-www-form-urlencoded;charset=UTF-8', 'Accept' => 'application/json'],
            http_build_query($form, '', '&', PHP_QUERY_RFC3986)), $purpose);
        if (in_array($res->status, [400, 401], true)) {
            $j = json_decode($res->body, true);
            $err = is_array($j) ? (string) ($j['error'] ?? '') : '';
            throw new IntegrationException('Login with Amazon refused the token request' . ($err !== '' ? ' (' . $err . ')' : '') . ' — authorize the account again or check the client credentials.',
                'authentication', false, $err !== '' ? 'lwa_' . $err : 'lwa_' . $res->status, $res->status);
        }
        if (!$res->ok()) {
            throw IntegrationException::fromStatus($res->status, 'Login with Amazon returned HTTP ' . $res->status . '.');
        }
        $j = $res->json();
        if (!is_string($j['access_token'] ?? null) || $j['access_token'] === '') {
            throw new IntegrationException('Login with Amazon did not return an access token.', 'authentication', false, 'no_access_token');
        }
        return ['access_token' => $j['access_token'], 'refresh_token' => is_string($j['refresh_token'] ?? null) ? $j['refresh_token'] : null,
            'expires_in' => isset($j['expires_in']) ? (int) $j['expires_in'] : 3600, 'refresh_expires_in' => null, 'scopes' => null, 'account_ref' => null];
    }

    /** @param array<string, scalar> $query @param array<string, mixed>|null $body */
    private function call(IntegrationContext $ctx, string $method, string $path, array $query, ?array $body, string $purpose): HttpResponse
    {
        $req = new HttpRequest($method, 'https://' . $this->host($ctx) . $path, [
            'x-amz-access-token' => $ctx->accessToken(), 'x-amz-date' => gmdate('Ymd\THis\Z'), 'Accept' => 'application/json',
        ] + ($body !== null ? ['Content-Type' => 'application/json'] : []), $body !== null ? (string) json_encode($body, JSON_UNESCAPED_SLASHES) : null, $query);
        $res = $ctx->http->send($req, $purpose);
        if ($res->ok()) {
            return $res;
        }
        $j = json_decode($res->body, true);
        $first = is_array($j['errors'][0] ?? null) ? $j['errors'][0] : [];
        $code = (string) ($first['code'] ?? '');
        $msg = mb_substr((string) ($first['message'] ?? ('Amazon returned HTTP ' . $res->status . '.')), 0, 300);
        if ($res->status === 403 && (stripos($msg, 'expired') !== false || stripos($msg, 'access token') !== false)) {
            throw new IntegrationException('Amazon rejected the access token: ' . $msg, 'authentication', false, $code ?: 'token_rejected', 403);
        }
        if ($res->status === 403) {
            throw new IntegrationException('The application is not authorized for this operation (check its roles): ' . $msg, 'authorization', false, $code ?: 'http_403', 403);
        }
        throw IntegrationException::fromStatus($res->status, $msg, $code !== '' ? $code : null);
    }

    private function host(IntegrationContext $ctx): string
    {
        $h = self::REGIONS[$ctx->config('region', 'eu')][1] ?? self::REGIONS['eu'][1];
        return $ctx->environment() === 'sandbox' ? 'sandbox.' . $h : $h;
    }

    private function seller(IntegrationContext $ctx): string
    {
        $s = $ctx->config('selling_partner_id');
        if ($s === '') {
            throw IntegrationException::configuration('Set the selling partner (merchant) ID — it is filled in automatically by the website authorization.');
        }
        return $s;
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
