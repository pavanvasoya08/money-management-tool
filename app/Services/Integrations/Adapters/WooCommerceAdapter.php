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
 * WooCommerce REST API v3 (/wp-json/wc/v3) on the merchant's own WordPress site.
 *
 * - Authentication: REST API consumer key + consumer secret (generated in WooCommerce → Settings → Advanced →
 *   REST API) sent with HTTP Basic authentication — over HTTPS only. There is no OAuth flow and no token refresh.
 * - Products: /products (page pagination, X-WP-TotalPages) and /products/{id}/variations for variable products.
 * - Inventory: PUT stock_quantity with manage_stock on the product or variation. WooCommerce has no
 *   compare-and-set, so the engine reads the current quantity first and raises a conflict instead of overwriting.
 * - Orders: /orders with modified_after (GMT), ordered by modification date.
 * - Webhooks: X-WC-Webhook-Signature = base64 HMAC-SHA256 of the raw body with the webhook secret; deduplicated on
 *   X-WC-Webhook-Delivery-ID; X-WC-Webhook-Source must be the configured site. The activation ping is unsigned.
 */
final class WooCommerceAdapter implements MarketplaceAdapter
{
    public const VERSION = 'wc/v3';

    public function key(): string
    {
        return 'woocommerce';
    }

    public function name(): string
    {
        return 'WooCommerce REST API';
    }

    public function apiVersion(): string
    {
        return self::VERSION;
    }

    public function authType(): string
    {
        return 'api_key_secret';
    }

    public function capabilities(): array
    {
        return ['products', 'inventory', 'orders', 'webhooks'];
    }

    public function docs(): array
    {
        return [
            'REST API documentation (v3)' => 'https://woocommerce.github.io/woocommerce-rest-api-docs/',
            'Authentication over HTTPS' => 'https://woocommerce.github.io/woocommerce-rest-api-docs/#authentication-over-https',
            'Pagination' => 'https://woocommerce.github.io/woocommerce-rest-api-docs/#pagination',
            'Webhooks' => 'https://woocommerce.com/document/webhooks/',
        ];
    }

    public function configFields(): array
    {
        return [
            'site_url' => ['label' => 'Store URL', 'required' => true, 'help' => 'https:// address of the WordPress site, e.g. https://shop.example.com'],
        ];
    }

    public function credentialTypes(): array
    {
        return [
            'api_key' => ['label' => 'Consumer key (ck_…)', 'required' => true, 'help' => 'WooCommerce → Settings → Advanced → REST API; Read/Write permission'],
            'api_secret' => ['label' => 'Consumer secret (cs_…)', 'required' => true, 'help' => 'Shown once by WooCommerce when the key is created'],
            'webhook_secret' => ['label' => 'Webhook secret', 'required' => false, 'help' => 'The secret entered for each webhook in WooCommerce → Settings → Advanced → Webhooks'],
        ];
    }

    public function normalizeConfig(array $config, string $environment): array
    {
        $url = rtrim(trim((string) ($config['site_url'] ?? '')), '/');
        $p = parse_url($url);
        if ($url === '' || !is_array($p) || ($p['scheme'] ?? '') !== 'https' || ($p['host'] ?? '') === '' || isset($p['query']) || isset($p['user'])) {
            throw ValidationException::withMessage('config.site_url', 'Enter the store\'s https:// address (no query string). Plain http is not allowed for API keys.');
        }
        return ['site_url' => 'https://' . strtolower($p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . rtrim($p['path'] ?? '', '/')];
    }

    public function authorizationUrl(IntegrationContext $ctx, string $state, string $redirectUri): string
    {
        throw IntegrationException::unsupported('WooCommerce uses REST API keys: add the consumer key and secret as credentials, then test the connection.');
    }

    public function completeAuthorization(IntegrationContext $ctx, array $query, string $redirectUri): array
    {
        throw IntegrationException::unsupported('WooCommerce has no authorization callback in this integration.');
    }

    public function refreshAccessToken(IntegrationContext $ctx, string $refreshToken): array
    {
        throw IntegrationException::unsupported('WooCommerce API keys do not expire and are not refreshed.');
    }

    public function testConnection(IntegrationContext $ctx): array
    {
        $res = $this->call($ctx, 'GET', '/products', ['per_page' => 1], null, 'Test connection');
        $res->json();
        return ['account' => $this->site($ctx), 'details' => ['Store' => $this->site($ctx), 'Products' => (string) ($res->header('x-wp-total') ?? '?'), 'API' => self::VERSION]];
    }

    public function fetchListings(IntegrationContext $ctx, ?string $cursor): array
    {
        $page = max(1, (int) ($cursor ?? 1));
        $res = $this->call($ctx, 'GET', '/products', ['per_page' => 50, 'page' => $page, 'orderby' => 'id', 'order' => 'asc'], null, 'Import products (page ' . $page . ')');
        $rows = $res->json();
        if (!array_is_list($rows)) {
            throw new IntegrationException('WooCommerce returned no product list.', 'data', false, 'missing_products');
        }
        $items = [];
        foreach ($rows as $p) {
            if (!is_array($p) || !isset($p['id'])) {
                continue;
            }
            if (($p['type'] ?? '') === 'variable') {
                $vp = 1;
                do {
                    $vr = $this->call($ctx, 'GET', '/products/' . (int) $p['id'] . '/variations', ['per_page' => 100, 'page' => $vp], null, 'Import variations of product ' . (int) $p['id']);
                    foreach ($vr->json() as $v) {
                        if (is_array($v) && isset($v['id'])) {
                            $items[] = $this->listing($p, $v);
                        }
                    }
                    $pages = (int) ($vr->header('x-wp-totalpages') ?? 1);
                    $vp++;
                } while ($vp <= $pages && $vp <= 50);
                continue;
            }
            $items[] = $this->listing($p, null);
        }
        $total = (int) ($res->header('x-wp-totalpages') ?? 1);
        return ['items' => $items, 'next' => $page < $total ? (string) ($page + 1) : null];
    }

    public function currentQuantity(IntegrationContext $ctx, array $listing): ?int
    {
        $j = $this->call($ctx, 'GET', $this->path($listing), [], null, 'Read stock quantity')->json();
        if (empty($j['manage_stock']) || !isset($j['stock_quantity'])) {
            return null;
        }
        return (int) $j['stock_quantity'] * Qty::SCALE;
    }

    public function pushInventory(IntegrationContext $ctx, array $listing, int $qty, ?int $compareQty, string $idempotencyKey): array
    {
        $whole = intdiv(max(0, $qty), Qty::SCALE);
        $j = $this->call($ctx, 'PUT', $this->path($listing), [], ['manage_stock' => true, 'stock_quantity' => $whole], 'Set stock quantity')->json();
        if (!isset($j['stock_quantity']) || (int) $j['stock_quantity'] !== $whole) {
            throw new IntegrationException('WooCommerce did not confirm the new stock quantity.', 'data', false, 'not_confirmed');
        }
        return ['pushed_qty' => $whole * Qty::SCALE, 'message' => 'WooCommerce stock quantity set to ' . $whole];
    }

    public function fetchOrders(IntegrationContext $ctx, ?string $since, ?string $cursor): array
    {
        $page = max(1, (int) ($cursor ?? 1));
        $q = ['per_page' => 50, 'page' => $page, 'orderby' => 'modified', 'order' => 'asc', 'dates_are_gmt' => 'true'];
        if ($since !== null) {
            $q['modified_after'] = gmdate('Y-m-d\TH:i:s', (int) strtotime($since . ' UTC'));
        }
        $res = $this->call($ctx, 'GET', '/orders', $q, null, 'Import orders (page ' . $page . ')');
        $rows = $res->json();
        if (!array_is_list($rows)) {
            throw new IntegrationException('WooCommerce returned no order list.', 'data', false, 'missing_orders');
        }
        $items = [];
        $high = null;
        foreach ($rows as $o) {
            $n = $this->normalizeOrder($o);
            $items[] = $n;
            if ($n['updated_at'] !== null && ($high === null || $n['updated_at'] > $high)) {
                $high = $n['updated_at'];
            }
        }
        $total = (int) ($res->header('x-wp-totalpages') ?? 1);
        return ['items' => $items, 'next' => $page < $total ? (string) ($page + 1) : null, 'high_water' => $high];
    }

    public function fetchOrder(IntegrationContext $ctx, string $externalOrderId): array
    {
        if (!ctype_digit($externalOrderId)) {
            throw new IntegrationException('Not a WooCommerce order id.', 'validation', false, 'bad_id');
        }
        return $this->normalizeOrder($this->call($ctx, 'GET', '/orders/' . $externalOrderId, [], null, 'Read order')->json());
    }

    public function verifyWebhook(IntegrationContext $ctx, array $headers, string $body): array
    {
        $sig = (string) ($headers['x-wc-webhook-signature'] ?? '');
        if ($sig === '') {
            if (preg_match('/^webhook_id=\d+$/', trim($body)) === 1) {
                return ['event_id' => 'ping:' . sha1($body), 'topic' => 'ping', 'triggered_at' => null, 'kind' => 'ping', 'ping' => true];
            }
            throw new IntegrationException('The webhook has no signature.', 'authentication', false, 'missing_signature');
        }
        $expected = base64_encode(hash_hmac('sha256', $body, $ctx->requireSecret('webhook_secret', 'webhook secret'), true));
        if (!hash_equals($expected, $sig)) {
            throw new IntegrationException('The webhook signature is not valid.', 'authentication', false, 'invalid_signature');
        }
        $source = rtrim(strtolower((string) ($headers['x-wc-webhook-source'] ?? '')), '/');
        if ($source !== '' && $source !== strtolower($this->site($ctx))) {
            throw new IntegrationException('The webhook came from a different site.', 'authentication', false, 'source_mismatch');
        }
        $id = (string) ($headers['x-wc-webhook-delivery-id'] ?? '');
        $topic = (string) ($headers['x-wc-webhook-topic'] ?? '');
        if ($id === '' || $topic === '') {
            throw new IntegrationException('The webhook is missing its delivery id or topic.', 'validation', false, 'malformed');
        }
        $kind = str_starts_with($topic, 'order.') ? 'order' : (str_starts_with($topic, 'product.') ? 'product' : 'other');
        return ['event_id' => $id, 'topic' => $topic, 'triggered_at' => null, 'kind' => $kind];
    }

    // ---------------------------------------------------------------- internals

    /** @param array<string, mixed> $p @param array<string, mixed>|null $v @return array<string, mixed> */
    private function listing(array $p, ?array $v): array
    {
        $src = $v ?? $p;
        $title = (string) ($p['name'] ?? '');
        if ($v !== null) {
            $opts = [];
            foreach ((array) ($v['attributes'] ?? []) as $a) {
                $opts[] = (string) ($a['option'] ?? '');
            }
            $title .= $opts !== [] ? ' — ' . implode(' / ', array_filter($opts)) : '';
        }
        $manages = ($src['manage_stock'] ?? false) === true;
        return [
            'listing_key' => 'p:' . (int) $p['id'] . ($v !== null ? ':v:' . (int) $v['id'] : ''), 'external_product_id' => (string) (int) $p['id'],
            'external_variant_id' => $v !== null ? (string) (int) $v['id'] : null, 'external_listing_id' => (string) (int) $p['id'], 'catalog_id' => null, 'inventory_item_id' => null,
            'sku' => ($src['sku'] ?? '') !== '' ? (string) $src['sku'] : null, 'title' => mb_substr($title, 0, 255), 'listing_status' => (string) ($src['status'] ?? $p['status'] ?? ''),
            'price' => self::money($src['price'] ?? null), 'currency' => null,
            'marketplace_qty' => $manages && isset($src['stock_quantity']) ? (int) $src['stock_quantity'] * Qty::SCALE : null, 'manages_stock' => $manages,
            'attributes' => ['type' => (string) ($p['type'] ?? ''), 'stock_status' => (string) ($src['stock_status'] ?? '')],
        ];
    }

    /** @param array<string, mixed> $listing */
    private function path(array $listing): string
    {
        $pid = (string) ($listing['external_product_id'] ?? '');
        if (!ctype_digit($pid)) {
            throw new IntegrationException('The listing has no WooCommerce product id.', 'data', false, 'no_product_id');
        }
        $vid = (string) ($listing['external_variant_id'] ?? '');
        return '/products/' . $pid . ($vid !== '' && ctype_digit($vid) ? '/variations/' . $vid : '');
    }

    /** @param mixed $o @return array<string, mixed> */
    public function normalizeOrder(mixed $o): array
    {
        if (!is_array($o) || !isset($o['id'])) {
            throw new IntegrationException('WooCommerce returned an order without an id.', 'data', false, 'order_without_id');
        }
        $items = [];
        $sum = 0;
        foreach ((array) ($o['line_items'] ?? []) as $li) {
            $qty = (int) ($li['quantity'] ?? 0);
            $sub = self::money($li['subtotal'] ?? null) ?? 0;
            $total = self::money($li['total'] ?? null) ?? 0;
            $sum += $sub;
            $pid = (int) ($li['product_id'] ?? 0);
            $vid = (int) ($li['variation_id'] ?? 0);
            $items[] = ['external_item_id' => (string) ($li['id'] ?? ''), 'sku' => ($li['sku'] ?? '') !== '' ? (string) $li['sku'] : null,
                'external_product_id' => (string) $pid, 'listing_key' => $pid > 0 ? 'p:' . $pid . ($vid > 0 ? ':v:' . $vid : '') : null, 'title' => (string) ($li['name'] ?? ''),
                'quantity' => $qty * Qty::SCALE, 'unit_price' => $qty > 0 ? intdiv($sub, $qty) : $sub, 'discount' => max(0, $sub - $total),
                'tax' => self::money($li['total_tax'] ?? null) ?? 0, 'shipping' => 0, 'line_total' => $total];
        }
        $ship = is_array($o['shipping'] ?? null) ? $o['shipping'] : [];
        $bill = is_array($o['billing'] ?? null) ? $o['billing'] : [];
        $name = trim((string) ($bill['first_name'] ?? '') . ' ' . (string) ($bill['last_name'] ?? ''));
        return [
            'external_order_id' => (string) (int) $o['id'], 'display_ref' => (string) ($o['number'] ?? $o['id']),
            'order_date' => self::time($o['date_created_gmt'] ?? null), 'updated_at' => self::time($o['date_modified_gmt'] ?? null),
            'order_status' => (string) ($o['status'] ?? ''), 'payment_status' => !empty($o['date_paid_gmt']) ? 'paid' : 'unpaid',
            'fulfillment_status' => in_array($o['status'] ?? '', ['completed'], true) ? 'fulfilled' : 'unfulfilled', 'fulfillment_channel' => 'merchant',
            'currency' => (string) ($o['currency'] ?? ''), 'items_total' => $sum, 'discount_total' => self::money($o['discount_total'] ?? null) ?? 0,
            'tax_total' => self::money($o['total_tax'] ?? null) ?? 0, 'shipping_total' => self::money($o['shipping_total'] ?? null) ?? 0, 'fee_total' => null,
            'grand_total' => self::money($o['total'] ?? null) ?? 0, 'ship_city' => ($ship['city'] ?? '') ?: null, 'ship_state' => ($ship['state'] ?? '') ?: null,
            'ship_postal_code' => ($ship['postcode'] ?? '') ?: null, 'ship_country' => ($ship['country'] ?? '') ?: null,
            'customer' => ['name' => $name !== '' ? $name : null], 'items' => $items, 'raw' => $o, 'warnings' => [],
        ];
    }

    /** @param array<string, scalar> $query @param array<string, mixed>|null $body */
    private function call(IntegrationContext $ctx, string $method, string $path, array $query, ?array $body, string $purpose): HttpResponse
    {
        $auth = base64_encode($ctx->requireSecret('api_key', 'consumer key') . ':' . $ctx->requireSecret('api_secret', 'consumer secret'));
        $req = new HttpRequest($method, $this->site($ctx) . '/wp-json/' . self::VERSION . $path,
            ['Authorization' => 'Basic ' . $auth, 'Accept' => 'application/json'] + ($body !== null ? ['Content-Type' => 'application/json'] : []),
            $body !== null ? (string) json_encode($body) : null, $query);
        $res = $ctx->http->send($req, $purpose);
        if ($res->ok()) {
            return $res;
        }
        $j = json_decode($res->body, true);
        $code = is_array($j) ? (string) ($j['code'] ?? '') : '';
        $msg = is_array($j) && isset($j['message']) ? strip_tags((string) $j['message']) : 'WooCommerce returned HTTP ' . $res->status . '.';
        if ($res->status === 401 || $code === 'woocommerce_rest_authentication_error') {
            throw new IntegrationException('WooCommerce rejected the consumer key / secret.', 'authentication', false, $code ?: 'http_401', $res->status);
        }
        if ($res->status === 403 || str_starts_with($code, 'woocommerce_rest_cannot')) {
            throw new IntegrationException('The REST API key does not have permission for this (needs Read/Write).', 'authorization', false, $code ?: 'http_403', $res->status);
        }
        throw IntegrationException::fromStatus($res->status, mb_substr($msg, 0, 300), $code !== '' ? $code : null);
    }

    private function site(IntegrationContext $ctx): string
    {
        $s = $ctx->config('site_url');
        if (!str_starts_with($s, 'https://')) {
            throw IntegrationException::configuration('Set the store\'s https:// URL in the integration settings.');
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
        if (!is_string($v) || $v === '') {
            return null;
        }
        $t = strtotime($v . (preg_match('/(Z|[+-]\d\d:?\d\d)$/', $v) ? '' : ' UTC'));
        return $t === false ? null : gmdate('Y-m-d H:i:s', $t);
    }
}
