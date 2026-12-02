# Phase 8C — Marketplace Integration & Synchronization

Phase 8C connects Phase 8B seller accounts to marketplace APIs through one integration engine with platform
adapters. It imports listings, maps them to Phase 6 products, sends available-to-sell quantities from the Phase 7
ledger, imports orders into a safe queue for Phase 9, receives signed webhooks, and runs everything as background
jobs with logs, retries and a failed-sync queue.

**Out of scope (later phases):** sales orders, invoices, returns, refunds, settlements, fees, accounting, GST filing,
price updates on marketplaces.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 18 new ecommerce_* integration tables
php bin/console db:seed          # module, 17 permissions, manager defaults (once), 2 settings, 11 guides
php bin/console app:check        # now also reports ext-curl
```

Then:

1. **APP_URL** must be the public `https://` address — OAuth callbacks (Shopify, Amazon) and webhooks need HTTPS.
2. Add the **worker** to cron (every minute):
   `* * * * * php /path/to/bin/console integrations:run >> /path/to/storage/logs/integrations.log 2>&1`
3. Optional: `INTEGRATION_CA_BUNDLE` for outgoing HTTPS through a corporate proxy.
4. `CREDENTIALS_KEY` (Phase 8B) also encrypts marketplace tokens; `credentials:rekey` now re-keys them too.

## Adapters (real, built from official documentation)

| Platform | Auth | Products | Inventory | Orders | Webhooks |
|---|---|---|---|---|---|
| **Shopify Admin API** (GraphQL 2026-10) | OAuth 2.0 authorization code, expiring offline tokens (1 h) + rotating refresh token; callback HMAC; shop host check | `productVariants`, cursor pages | `inventorySetQuantities` on *available* at the configured location, `changeFromQuantity` compare-and-set + `@idempotent` key | `orders` (updated_at filter, UPDATED_AT sort), `order(id)` | `X-Shopify-Hmac-Sha256` (base64 HMAC of raw body, client secret), dedupe on `X-Shopify-Webhook-Id`, shop-domain check |
| **WooCommerce REST API v3** | Consumer key / secret, HTTP Basic over HTTPS only | `/products`, `/products/{id}/variations` (X-WP-TotalPages) | `PUT stock_quantity` + `manage_stock`; read-before-write conflict check (no CAS in the API) | `/orders` with `modified_after`, `orderby=modified` | `X-WC-Webhook-Signature` (base64 HMAC, webhook secret), dedupe on `X-WC-Webhook-Delivery-ID`, source check, unsigned ping |
| **Amazon SP-API** (EU endpoint, India `A21TJRUUN4KGV`) | Login with Amazon: website authorization (`spapi_oauth_code` → refresh token) or self-authorized refresh token; 1-h access tokens in `x-amz-access-token` | Listings Items 2021-08-01 `searchListingsItems` | `patchListingsItem` `fulfillment_availability` (DEFAULT channel only; FBA never touched) | Orders **v2026-01-01** `searchOrders` (v0 is deprecated) | none — SP-API uses SQS/EventBridge; orders are polled |

Official documentation used (also linked in the app under Integration settings):
- Shopify: authorization-code grant, expiring offline tokens, GraphQL Admin API, `inventorySetQuantities`, HTTPS webhook verification, rate limits (shopify.dev).
- WooCommerce: REST API v3 docs (authentication over HTTPS, pagination), webhooks (woocommerce.github.io / woocommerce.com).
- Amazon: connecting to the SP-API, website authorization workflow, self-authorization, endpoints & marketplace IDs, `searchOrders`, Listings Items 2021-08-01, usage plans and rate limits (developer-docs.amazon.com).

**Not supported (listed honestly, never simulated):** Flipkart (partner-only API), Meesho (no public seller API),
Myntra, JioMart, Snapdeal. Their seller accounts stay in the ERP without a connection, and their platform
capabilities cannot be marked operational.

**Not verified against live stores.** No marketplace credentials were available while building Phase 8C, and the
build sandbox cannot reach marketplace hosts. Request/response shapes follow the official documentation and are
exercised against recorded fixtures; the first real connection should be tested on a Shopify development store, a
WooCommerce staging site and the Amazon SP-API sandbox. One detail was written from documentation memory because the
reference page could not be fetched: the `searchListingsItems` query parameters (`pageSize`, `pageToken`) and
`pagination.nextToken`.

## Architecture

`app/Services/Integrations/`

- `Adapters/MarketplaceAdapter` (interface) + `ShopifyAdapter`, `WooCommerceAdapter`, `AmazonSpApiAdapter`; `AdapterRegistry` (adapters, unsupported list, capability map, rate-limit header readers).
- `Http/HttpClient` (HTTPS only, 30 s / 10 s timeouts, ≤3 attempts with exponential backoff + jitter for network / timeout / 5xx / short 429, Retry-After, stored throttle, masked request logs, connection health), `Http/CurlTransport` (HTTPS-only protocols incl. redirects, no redirects followed, peer + host verification), `Http/FixtureTransport` + `FixtureState` (**test fixtures only**, refused when `APP_ENV=production`).
- `AuthManager` (tokens, refresh with a 30-second single-refresh claim, OAuth state, revoke, failures), `IntegrationRuntime` (context factory), `IntegrationContext`, `IntegrationException` (12 normalized categories, retryable flag), `Masker`, `IntegrationLogger`.
- `IntegrationService`, `SyncJobService`, `SyncRunner` (worker), `SyncScheduler`, `ProductMappingService`, `InventorySyncService`, `ConflictService`, `OrderImportService`, `OrderIngestionInterface` + `OrderIngestion` (Phase 9 contract — nothing registered), `WebhookService`, `IntegrationErrorService`, `IntegrationDashboardService`, `IntegrationLogQuery`.

Console: `integrations:run` (schedule + work, file lock), `integrations:schedule`, `integrations:work [--max-jobs --max-seconds]`, `integrations:ingest` (Phase 9).

### Database (migration `2026_12_03_000036`)

`ecommerce_integrations` (unique seller account + adapter, unique webhook token), `ecommerce_api_connections`
(encrypted tokens, health, throttle), `ecommerce_oauth_states` (SHA-256 only, single use), `ecommerce_sync_jobs`
(unique `active_lock` = no duplicate/overlapping jobs, unique idempotency key), `ecommerce_sync_job_items`,
`ecommerce_sync_logs`, `ecommerce_marketplace_listings` (unique integration + listing key),
`ecommerce_product_mappings` (unique `listing_lock` and `product_lock`), `ecommerce_product_mapping_history`,
`ecommerce_sync_field_rules`, `ecommerce_inventory_sync_records` (unique idempotency key),
`ecommerce_sync_conflicts` (unique open key), `ecommerce_order_imports` (unique integration + external id and
idempotency key), `ecommerce_order_import_items`, `ecommerce_webhook_events` (unique integration + delivery id),
`ecommerce_webhook_logs`, `ecommerce_integration_errors`, `ecommerce_api_rate_limit_logs`. Amounts are
DECIMAL(15,2), quantities DECIMAL(18,4) — no FLOAT. `down()` drops all 18 tables. No products, stock movements,
seller accounts or sales orders are duplicated.

Changed existing code: `StockQueryService::availableFor()` (read-only, same formula as the stock pages);
`SellerCredentialService::secretFor()` + `webhook_secret` type; `SellerAccountService::recordVerifiedConnection()`
(only the engine sets *connected* / *authentication failed*); `PlatformService::implementedFor()` (8A capabilities
operational only when an adapter of the platform provides them); `VerifyCsrfToken::EXCEPT` (only the webhook route).

## Behaviour

- **Authentication.** State = 32 random bytes, only its hash stored, bound to user + integration, 10 minutes, consumed atomically. Shopify callback HMAC + shop check; Amazon selling-partner check. Tokens encrypted (AES-256-GCM, CREDENTIALS_KEY, AAD = connection uuid + kind); only masked hints shown. Refresh 5 minutes before expiry; a rejected token is refreshed once and retried; a rejected refresh marks connection, integration and seller account *authentication failed* and stops scheduled syncs. Revoke/archive erases tokens.
- **Connection state** only from real results: test connection (read-only call), authorization, successful syncs. Fixture integrations never change the Phase 8B seller account.
- **Products.** Listings upserted by external identity; imported fields live on the listing only (field rules: import / disabled; price can never be pushed). Suggestions only on an exact, unique SKU match; approval (optional four-eyes); one open mapping per listing, one approved listing per product per integration; SKU change on a mapped listing → conflict; full import marks removed listings; unmapped report export.
- **Inventory.** Offered = Σ over the seller account's mapped warehouses of max(0, sellable − expired − on hold − reserved) − safety stock, capped by the limit (integration or per listing), rounded down, never negative. Read-only: no stock movement. Current marketplace quantity is read first; if it differs from what the ERP last set → conflict queue (manual review, default) / logged overwrite (ERP wins) / skip (marketplace wins). Shopify CAS-stale → conflict. One record per job + mapping, so a retried job never pushes twice.
- **Orders.** Normalized (ids, dates, statuses, items, unit price, discounts, taxes, shipping, totals, ship-to city/state/PIN/country, buyer name); payload hash → unchanged / new revision; validation (date, currency, items, quantities, non-negative amounts, approved mapping per item) → *pending ingestion* or *needs review*; buyer name and raw payload encrypted (APP_KEY); masked raw view is permission-gated and logged. Incremental cursor advances only after a clean run. Nothing is ingested until Phase 9 registers an `OrderIngestionInterface`.
- **Webhooks.** Unknown token 404, bad signature 401, stale/future timestamp 400 (configurable age), paused 503 (platform retries), duplicate 200 (stored once), body ≤ 2 MB; payload encrypted, signatures never logged; processing re-reads orders from the API.
- **Jobs.** Statuses Pending, Processing, Completed, Partially completed, Failed, Retry scheduled, Cancelled. Conditional claim (no double run), heartbeat, stale recovery after 15 min, cancellation checkpoints, job retries up to 5 attempts with 1/2/4/8/16-minute backoff (+jitter, ≤1 h, ≥ Retry-After); permanent categories (validation, configuration, data, unsupported, authorization) fail at once. Record-level errors retried as selective jobs (≤5), manual retry, resolve/ignore with a note.
- **Logs** for auth, product, inventory, order, webhook, request, rate limit, error, retry, system — masked (tokens, secrets, signatures, query strings, buyer contact data). Filters: integration, platform, seller account, type, sync type, job status, level, error category, external ref, text, dates; CSV/Excel/PDF export (permission).

## UI (15 pages, all actions working)

Integration dashboard · All integrations · Integration details (+ add / settings form) · Authentication
configuration · Product mapping · Inventory sync (+ conflict queue) · Order sync (+ order detail) · Sync scheduler ·
Sync jobs + Sync job details · Webhook management · Integration logs · Failed sync queue · API health monitoring ·
Retry management · Integration settings.

## Permissions

Module `marketplace_integrations` (Phase 2 engine): `view_integrations, manage_integrations, configure_api,
authorize_accounts, reauthorize_accounts, manage_product_mappings, approve_product_mappings, sync_products,
sync_inventory, sync_orders, manage_sync_jobs, retry_sync, cancel_sync, manage_webhooks, view_logs, export_logs,
manage_error_queue`. Super Admin has all; **Manager** gets view, map, run syncs, retry and view logs (released once);
Accountant / Viewer get nothing by default. Record scope = Phase 8B seller-account scope (404 outside). Configuring
needs the seller account's *configure* level; credentials and authorization need its *credentials* level.

## Tests

- `tests/Integration/MarketplaceIntegrationTest.php` — 13 tests: adapters & capability gate, validation & uniqueness, OAuth state/HMAC/shop/expiry/reuse and encrypted tokens, token refresh / expiry / rejected refresh / revoke, WooCommerce keys and Amazon LWA, HTTPS-only / 5xx retry / 429 throttle / error normalization / masking, product import & SKU suggestions & approval & duplicates & removal, inventory available-to-sell with reservations, safety stock, limits, unmapped warehouses, no stock movements, conflicts and resolution, CAS-stale, order idempotency / validation / encryption / Phase 9 contract, Amazon listings/FBA/orders/ERP-wins, webhook signature / replay / stale / duplicate / processing, job locks / cancel / backoff / permanent errors / manual retry / recovery / record retries / scheduler, scope / permissions / secrecy.
- `tests/Feature/MarketplaceIntegrationHttpTest.php` — 3 tests over real HTTP: every page renders, the whole flow works through the UI, no secret on any page, exports, CSRF still enforced, permissions/scope, public webhook endpoint without session/CSRF but with signature.
- All marketplace responses in tests are **TEST FIXTURES** (`tests/Fixtures/marketplaces/*.php`, labelled in each file) — no real marketplace is contacted.
- Full suite: see the Phase 8C commit message (244 tests).

## Help & User Guide

New category **Phase 8C – Marketplace Integration & Synchronization** with 11 guides and 16 real screenshots,
taken from a demo database whose integrations are labelled *Test fixture* on every page, plus one real production
WooCommerce integration whose connection genuinely failed (no network in the build sandbox).
