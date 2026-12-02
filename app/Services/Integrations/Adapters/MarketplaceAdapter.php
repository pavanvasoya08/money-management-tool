<?php

declare(strict_types=1);

namespace App\Services\Integrations\Adapters;

use App\Services\Integrations\IntegrationContext;

/**
 * The common contract every platform adapter implements. Adapters translate between one marketplace API and
 * the ERP's normalized shapes; they hold no state and never touch the database (the engine does).
 *
 * Normalized shapes (amounts in paise, quantities scaled by Qty::SCALE):
 *  - listing: listing_key, external_product_id, external_variant_id, external_listing_id, catalog_id, inventory_item_id,
 *             sku, title, listing_status, price (?int), currency, marketplace_qty (?int), manages_stock (bool), attributes (array)
 *  - page:    ['items' => list, 'next' => ?string cursor, 'high_water' => ?string (orders: latest update time seen)]
 *  - order:   external_order_id, order_date, updated_at, order_status, payment_status, fulfillment_status, fulfillment_channel,
 *             currency, items_total, discount_total, tax_total, shipping_total, fee_total (?int), grand_total, ship_city, ship_state,
 *             ship_postal_code, ship_country, customer (['name' => ?string]), items (list), raw (array), warnings (list<string>)
 *  - tokens:  access_token, refresh_token (?), expires_in (?int s), refresh_expires_in (?int s), scopes (?string), account_ref (?string)
 *
 * Every failure is thrown as an IntegrationException with a normalized category.
 */
interface MarketplaceAdapter
{
    public function key(): string;

    public function name(): string;

    /** API version the adapter is written against (e.g. Shopify 2026-10). */
    public function apiVersion(): string;

    /** oauth2_authorization_code | lwa_refresh_token | api_key_secret */
    public function authType(): string;

    /** Subset of products, inventory, orders, webhooks, prices. @return list<string> */
    public function capabilities(): array;

    /** Official documentation the adapter follows. @return array<string, string> label => URL */
    public function docs(): array;

    /** Non-secret settings. @return array<string, array{label: string, required: bool, help: string}> */
    public function configFields(): array;

    /** Phase 8B credential types this adapter reads. @return array<string, array{label: string, required: bool, help: string}> */
    public function credentialTypes(): array;

    /** Validate and normalize the settings; throws ValidationException. @param array<string, mixed> $config @return array<string, string> */
    public function normalizeConfig(array $config, string $environment): array;

    /** URL the user is sent to for consent (OAuth / website authorization). Throws unsupported for API-key platforms. */
    public function authorizationUrl(IntegrationContext $ctx, string $state, string $redirectUri): string;

    /** Validate the callback (signature, shop) and exchange the code. @param array<string, string> $query @return array<string, mixed> tokens */
    public function completeAuthorization(IntegrationContext $ctx, array $query, string $redirectUri): array;

    /** @return array<string, mixed> tokens */
    public function refreshAccessToken(IntegrationContext $ctx, string $refreshToken): array;

    /** A real, read-only call proving the credentials work. @return array{account: string, details: array<string, string>} */
    public function testConnection(IntegrationContext $ctx): array;

    /** @return array{items: list<array<string, mixed>>, next: ?string} */
    public function fetchListings(IntegrationContext $ctx, ?string $cursor): array;

    /** Quantity the marketplace currently reports for a listing (null when it does not track stock). @param array<string, mixed> $listing */
    public function currentQuantity(IntegrationContext $ctx, array $listing): ?int;

    /**
     * Set the sellable quantity of one listing. $compareQty is the quantity the ERP last saw on the marketplace
     * (compare-and-set where the API supports it, so a concurrent change is reported as a conflict, not overwritten).
     * @param array<string, mixed> $listing @return array{pushed_qty: int, message: string}
     */
    public function pushInventory(IntegrationContext $ctx, array $listing, int $qty, ?int $compareQty, string $idempotencyKey): array;

    /** Orders created or updated after $since (ISO 8601 UTC), oldest first. @return array{items: list<array<string, mixed>>, next: ?string, high_water: ?string} */
    public function fetchOrders(IntegrationContext $ctx, ?string $since, ?string $cursor): array;

    /** Normalize a raw order payload as returned by this API (used again when an import is re-validated). @return array<string, mixed> */
    public function normalizeOrder(mixed $raw): array;

    /** @return array<string, mixed> normalized order */
    public function fetchOrder(IntegrationContext $ctx, string $externalOrderId): array;

    /**
     * Verify a webhook delivery (signature over the raw body, source, timestamp). Returns the event identity;
     * throws IntegrationException 'authentication' for a bad signature, 'validation' for a malformed / stale delivery.
     * @param array<string, string> $headers lower-case names @return array{event_id: string, topic: string, triggered_at: ?string, kind: string, ping?: bool}
     */
    public function verifyWebhook(IntegrationContext $ctx, array $headers, string $body): array;
}
