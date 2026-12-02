<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Services\Integrations\Adapters\AmazonSpApiAdapter;
use App\Services\Integrations\Adapters\MarketplaceAdapter;
use App\Services\Integrations\Adapters\ShopifyAdapter;
use App\Services\Integrations\Adapters\WooCommerceAdapter;
use App\Services\Integrations\Http\HttpResponse;
use Closure;

/**
 * The adapters the ERP really implements, and the platforms it does NOT support. A platform is listed as
 * unsupported when no public, official seller API with documentation and self-service credentials was
 * available to build against — the ERP never pretends to integrate with it.
 */
final class AdapterRegistry
{
    public const ADAPTERS = [
        'shopify' => ShopifyAdapter::class,
        'woocommerce' => WooCommerceAdapter::class,
        'amazon_sp_api' => AmazonSpApiAdapter::class,
    ];

    /** platform => reason it is not supported */
    public const UNSUPPORTED = [
        'Flipkart' => 'Flipkart\'s Marketplace Seller API is available only to sellers / partners Flipkart approves; its documentation and credentials are not public, so no adapter was built or tested.',
        'Meesho' => 'Meesho does not publish an official public seller API; supplier data is managed in the Meesho Supplier Panel.',
        'Myntra' => 'No public, self-service seller API (partner onboarding only).',
        'JioMart' => 'No public, self-service seller API (partner onboarding only).',
        'Snapdeal' => 'No public seller API documentation available to build against.',
    ];

    /** Capability → Phase 8A platform capability keys it makes operational. */
    public const CAPABILITY_MAP = [
        'products' => ['product_listing', 'sku_mapping'], 'inventory' => ['inventory_sync'], 'orders' => ['order_sync'], 'webhooks' => ['webhooks'],
    ];

    /** @var array<string, MarketplaceAdapter> */
    private static array $instances = [];

    public static function has(string $key): bool
    {
        return isset(self::ADAPTERS[$key]);
    }

    public static function get(string $key): MarketplaceAdapter
    {
        if (!isset(self::ADAPTERS[$key])) {
            throw IntegrationException::unsupported('This platform is not supported by the ERP.');
        }
        return self::$instances[$key] ??= new (self::ADAPTERS[$key])();
    }

    /** @return array<string, MarketplaceAdapter> */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::ADAPTERS) as $k) {
            $out[$k] = self::get($k);
        }
        return $out;
    }

    /** @return array<string, string> key => name */
    public static function options(): array
    {
        return array_map(static fn (MarketplaceAdapter $a): string => $a->name(), self::all());
    }

    /** Platform capability keys the adapter makes operational. @return list<string> */
    public static function platformCapabilities(string $key): array
    {
        $out = ['api_integration'];
        foreach (self::get($key)->capabilities() as $c) {
            foreach (self::CAPABILITY_MAP[$c] ?? [] as $p) {
                $out[] = $p;
            }
        }
        return array_values(array_unique($out));
    }

    /** Rate-limit headers worth recording for a platform. @return (Closure(HttpResponse): ?string)|null */
    public static function rateState(string $key): ?Closure
    {
        return match ($key) {
            'amazon_sp_api' => static fn (HttpResponse $r): ?string => $r->header('x-amzn-ratelimit-limit') !== null ? 'limit ' . $r->header('x-amzn-ratelimit-limit') . ' rps' : null,
            'woocommerce' => null,
            default => null,
        };
    }

    public static function authLabel(string $type): string
    {
        return match ($type) {
            'oauth2_authorization_code' => 'OAuth 2.0 (authorization code, expiring tokens)',
            'lwa_refresh_token' => 'Login with Amazon (refresh token → 1-hour access tokens)',
            'api_key_secret' => 'REST API consumer key & secret (HTTP Basic over HTTPS)',
            default => $type,
        };
    }
}
