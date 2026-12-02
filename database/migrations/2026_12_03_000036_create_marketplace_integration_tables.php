<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 8C — Marketplace Integration & Synchronization.
 *
 * One integration = one Phase 8B seller account connected through one platform adapter (Shopify Admin API,
 * WooCommerce REST API, Amazon Selling Partner API). Nothing here duplicates master data:
 *
 * - products / variants stay in the Phase 6 tables; listings only point at them through approved mappings;
 * - stock stays in the Phase 7 ledger; inventory sync only READS available stock (sellable − expired − on hold −
 *   reserved) and records what was pushed — it never writes stock movements (no second stock ledger);
 * - seller accounts stay in Phase 8B; long-lived secrets stay in the 8B credential vault. Tokens issued by an
 *   authorization (OAuth) are kept encrypted with the same vault (CREDENTIALS_KEY) on the connection row;
 * - imported orders wait in ecommerce_order_imports for the Phase 9 ingestion service — no sales orders here.
 *
 * Unique keys make every sync idempotent: one listing per external id, one active mapping per listing and per
 * product, one import per external order, one webhook event per event id, one active job per integration + type.
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $qty = static fn (Blueprint $t, string $name): \App\Core\Schema\Column => $t->decimal($name, 18, 4);
        $money = static fn (Blueprint $t, string $name): \App\Core\Schema\Column => $t->decimal($name, 15, 2);
        $audit = static function (Blueprint $t): void {
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('updated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
        };

        $schema->create('ecommerce_integrations', static function (Blueprint $t) use ($audit, $qty): void {
            $t->id();
            $t->char('uuid', 36);
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('adapter', 30)->comment('shopify | woocommerce | amazon_sp_api — see AdapterRegistry');
            $t->string('name', 150);
            $t->enum('environment', ['production', 'sandbox', 'fixture'])->default('production')
                ->comment('fixture = automated-test / demo responses, refused when APP_ENV=production; never a real marketplace');
            $t->enum('status', ['draft', 'active', 'paused', 'archived'])->default('draft');
            $t->enum('connection_state', ['not_connected', 'connected', 'disconnected', 'authentication_failed', 'error'])->default('not_connected')
                ->comment('Set only from real API results');
            $t->string('api_version', 20)->nullable();
            $t->json('config')->nullable()->comment('Non-secret settings (shop domain, site URL, marketplace id, location id …). Secrets live in the vault.');
            $t->char('webhook_token', 40)->comment('Public path segment of the webhook endpoint; deliveries are still verified by signature');
            $t->boolean('product_sync_enabled')->default(true);
            $t->boolean('inventory_sync_enabled')->default(false);
            $t->boolean('order_sync_enabled')->default(false);
            $t->boolean('price_sync_enabled')->default(false)->comment('Prices are never pushed unless this is on AND the adapter supports it');
            $t->unsignedInteger('product_interval_minutes')->nullable()->comment('NULL = manual only');
            $t->unsignedInteger('inventory_interval_minutes')->nullable();
            $t->unsignedInteger('order_interval_minutes')->nullable();
            $qty($t, 'safety_stock')->default('0.0000');
            $qty($t, 'max_qty_limit')->nullable()->comment('Never offer more than this per listing');
            $t->enum('conflict_policy', ['erp', 'marketplace', 'manual_review'])->default('manual_review');
            $t->string('order_cursor', 100)->nullable()->comment('Incremental order sync: last update time seen');
            $t->string('product_cursor', 100)->nullable();
            $t->dateTime('last_product_sync_at')->nullable();
            $t->dateTime('last_inventory_sync_at')->nullable();
            $t->dateTime('last_order_sync_at')->nullable();
            $t->dateTime('last_sync_at')->nullable();
            $t->string('status_reason', 255)->nullable();
            $t->dateTime('archived_at')->nullable();
            $audit($t);
            $t->unique('uuid', 'ux_integration_uuid');
            $t->unique('webhook_token', 'ux_integration_webhook_token');
            $t->unique(['seller_account_id', 'adapter'], 'ux_integration_account_adapter');
            $t->index(['status', 'connection_state'], 'ix_integration_status');
        });

        $schema->create('ecommerce_api_connections', static function (Blueprint $t): void {
            $t->id();
            $t->char('uuid', 36)->comment('Bound into the token encryption (AAD)');
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->string('auth_type', 30)->comment('oauth2_authorization_code | lwa_refresh_token | api_key_secret');
            $t->enum('auth_status', ['not_authorized', 'authorized', 'refresh_required', 'expired', 'failed', 'revoked'])->default('not_authorized');
            $t->text('access_token_ciphertext')->nullable()->comment('AES-256-GCM with CREDENTIALS_KEY; never shown, never logged');
            $t->text('refresh_token_ciphertext')->nullable();
            $t->char('token_key_id', 16)->nullable();
            $t->string('access_token_hint', 24)->nullable();
            $t->string('refresh_token_hint', 24)->nullable();
            $t->dateTime('access_expires_at')->nullable();
            $t->dateTime('refresh_expires_at')->nullable();
            $t->string('scopes', 500)->nullable();
            $t->string('external_account_ref', 150)->nullable()->comment('Shop domain / selling partner id / site the authorization belongs to');
            $t->dateTime('authorized_at')->nullable();
            $t->foreignId('authorized_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('last_refreshed_at')->nullable();
            $t->unsignedInteger('auth_failures')->default(0);
            $t->string('last_auth_error', 255)->nullable();
            $t->enum('health', ['unknown', 'healthy', 'degraded', 'down'])->default('unknown');
            $t->dateTime('last_success_at')->nullable();
            $t->dateTime('last_failure_at')->nullable();
            $t->string('last_error_category', 30)->nullable();
            $t->unsignedInteger('consecutive_failures')->default(0);
            $t->unsignedInteger('last_latency_ms')->nullable();
            $t->dateTime('throttled_until')->nullable()->comment('No calls before this time (Retry-After / throttle status)');
            $t->string('rate_limit_state', 100)->nullable();
            $t->timestamps();
            $t->unique('uuid', 'ux_api_connection_uuid');
            $t->unique('integration_id', 'ux_api_connection_integration');
        });

        $schema->create('ecommerce_oauth_states', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('user_id', 'users', 'id', 'RESTRICT');
            $t->char('state_hash', 64)->comment('SHA-256 of the random state; the state itself is never stored');
            $t->string('redirect_uri', 255);
            $t->dateTime('expires_at');
            $t->dateTime('used_at')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->unique('state_hash', 'ux_oauth_state');
        });

        $schema->create('ecommerce_sync_jobs', static function (Blueprint $t): void {
            $t->id();
            $t->char('uuid', 36);
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->string('job_type', 30)->comment('product_import | inventory_push | order_import | webhook_process | connection_test');
            $t->enum('mode', ['full', 'incremental', 'selective'])->default('incremental');
            $t->enum('trigger_source', ['manual', 'scheduled', 'retry', 'webhook', 'system'])->default('manual');
            $t->enum('status', ['pending', 'processing', 'completed', 'partially_completed', 'failed', 'retry_scheduled', 'cancelled'])->default('pending');
            $t->string('active_lock', 80)->nullable()->comment('integration:type while pending / processing / retry scheduled — blocks duplicate and overlapping jobs');
            $t->string('idempotency_key', 100)->nullable();
            $t->json('parameters')->nullable();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedInteger('max_attempts')->default(5);
            $t->dateTime('run_after')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->dateTime('heartbeat_at')->nullable();
            $t->string('locked_by', 64)->nullable();
            $t->unsignedInteger('total_items')->default(0);
            $t->unsignedInteger('succeeded_items')->default(0);
            $t->unsignedInteger('failed_items')->default(0);
            $t->unsignedInteger('skipped_items')->default(0);
            $t->string('summary', 500)->nullable();
            $t->string('error_category', 30)->nullable();
            $t->string('error_message', 500)->nullable();
            $t->unsignedBigInteger('retry_of_id')->nullable();
            $t->foreignId('requested_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('cancelled_by', 'users', 'id', 'SET NULL')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->timestamps();
            $t->unique('uuid', 'ux_sync_job_uuid');
            $t->unique('active_lock', 'ux_sync_job_active_lock');
            $t->unique('idempotency_key', 'ux_sync_job_idempotency');
            $t->index(['status', 'run_after'], 'ix_sync_job_due');
            $t->index(['integration_id', 'job_type', 'created_at'], 'ix_sync_job_integration');
        });

        $schema->create('ecommerce_sync_job_items', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('job_id', 'ecommerce_sync_jobs', 'id', 'RESTRICT');
            $t->string('item_type', 30)->comment('listing | inventory | order | webhook_event');
            $t->string('external_ref', 150)->nullable();
            $t->string('internal_type', 40)->nullable();
            $t->unsignedBigInteger('internal_id')->nullable();
            $t->enum('status', ['pending', 'succeeded', 'failed', 'skipped'])->default('pending');
            $t->string('message', 500)->nullable();
            $t->string('error_category', 30)->nullable();
            $t->boolean('retryable')->default(false);
            $t->unsignedInteger('attempts')->default(0);
            $t->timestamps();
            $t->index(['job_id', 'status'], 'ix_sync_item_job');
            $t->index(['external_ref'], 'ix_sync_item_ref');
        });

        $schema->create('ecommerce_sync_logs', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->foreignId('job_id', 'ecommerce_sync_jobs', 'id', 'SET NULL')->nullable();
            $t->string('log_type', 20)->comment('auth | product | inventory | order | webhook | request | response | rate_limit | error | retry | system');
            $t->enum('level', ['info', 'warning', 'error'])->default('info');
            $t->string('message', 500);
            $t->string('external_ref', 150)->nullable();
            $t->string('error_category', 30)->nullable();
            $t->string('http_method', 10)->nullable();
            $t->string('endpoint', 255)->nullable()->comment('Host + path only; query strings and secrets removed');
            $t->unsignedInteger('http_status')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->text('context')->nullable()->comment('JSON, masked (tokens, secrets, buyer contact data removed)');
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['integration_id', 'created_at'], 'ix_sync_log_integration');
            $t->index(['log_type', 'level', 'created_at'], 'ix_sync_log_type');
            $t->index(['external_ref'], 'ix_sync_log_ref');
        });

        $schema->create('ecommerce_marketplace_listings', static function (Blueprint $t) use ($qty, $money): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->string('listing_key', 191)->comment('Canonical external identity, e.g. variant GID / product:variation / seller SKU');
            $t->string('external_product_id', 150)->nullable();
            $t->string('external_variant_id', 150)->nullable();
            $t->string('external_listing_id', 150)->nullable();
            $t->string('catalog_id', 60)->nullable()->comment('ASIN or the platform catalogue id');
            $t->string('inventory_item_id', 150)->nullable()->comment('Shopify inventory item GID');
            $t->string('sku', 100)->nullable();
            $t->string('title', 255)->nullable();
            $t->string('listing_status', 40)->nullable();
            $money($t, 'price')->nullable()->comment('As reported by the marketplace; read-only');
            $t->char('currency', 3)->nullable();
            $qty($t, 'marketplace_qty')->nullable()->comment('Last quantity the marketplace reported');
            $t->boolean('manages_stock')->default(true);
            $t->text('attributes')->nullable()->comment('JSON of imported attributes');
            $t->dateTime('last_seen_at')->nullable();
            $t->dateTime('removed_at')->nullable();
            $t->timestamps();
            $t->unique(['integration_id', 'listing_key'], 'ux_listing_key');
            $t->index(['integration_id', 'sku'], 'ix_listing_sku');
        });

        $schema->create('ecommerce_product_mappings', static function (Blueprint $t) use ($audit, $qty): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('listing_id', 'ecommerce_marketplace_listings', 'id', 'RESTRICT');
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->string('sku', 100)->nullable()->comment('Marketplace SKU at the time of mapping');
            $t->enum('source', ['manual', 'sku_suggestion'])->default('manual');
            $t->enum('status', ['suggested', 'pending_approval', 'approved', 'rejected', 'ended'])->default('pending_approval');
            $t->string('listing_lock', 40)->nullable()->comment('listing id while suggested / pending / approved — one open mapping per listing');
            $t->string('product_lock', 80)->nullable()->comment('integration:product:variant while approved — one listing per ERP product per integration');
            $qty($t, 'safety_stock_override')->nullable();
            $qty($t, 'max_qty_override')->nullable();
            $t->boolean('inventory_sync')->default(true);
            $t->foreignId('approved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('decision_note', 255)->nullable();
            $t->dateTime('ended_at')->nullable();
            $audit($t);
            $t->unique('listing_lock', 'ux_mapping_listing_lock');
            $t->unique('product_lock', 'ux_mapping_product_lock');
            $t->index(['integration_id', 'status'], 'ix_mapping_status');
            $t->index(['product_id', 'variant_id'], 'ix_mapping_product');
        });

        $schema->create('ecommerce_product_mapping_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('mapping_id', 'ecommerce_product_mappings', 'id', 'RESTRICT');
            $t->string('action', 30);
            $t->string('from_status', 20)->nullable();
            $t->string('to_status', 20)->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['mapping_id'], 'ix_mapping_history');
        });

        $schema->create('ecommerce_sync_field_rules', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->string('field', 30);
            $t->enum('direction', ['import_only', 'erp_to_marketplace', 'disabled'])->default('import_only');
            $audit($t);
            $t->unique(['integration_id', 'field'], 'ux_field_rule');
        });

        $schema->create('ecommerce_inventory_sync_records', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('mapping_id', 'ecommerce_product_mappings', 'id', 'RESTRICT');
            $t->foreignId('job_id', 'ecommerce_sync_jobs', 'id', 'SET NULL')->nullable();
            $t->string('warehouse_ids', 255)->nullable()->comment('Seller-account warehouses counted');
            $qty($t, 'erp_available')->comment('Sellable − expired − on hold − reserved, from the Phase 7 ledger');
            $qty($t, 'reserved_qty');
            $qty($t, 'safety_stock');
            $qty($t, 'max_limit')->nullable();
            $qty($t, 'computed_qty')->comment('What may be offered; never negative');
            $qty($t, 'marketplace_qty_before')->nullable();
            $qty($t, 'pushed_qty')->nullable();
            $t->enum('status', ['pending', 'pushed', 'unchanged', 'skipped', 'failed', 'conflict'])->default('pending');
            $t->string('idempotency_key', 100);
            $t->string('message', 500)->nullable();
            $t->dateTime('created_at')->nullable();
            $t->unique('idempotency_key', 'ux_inventory_sync_idem');
            $t->index(['mapping_id', 'created_at'], 'ix_inventory_sync_mapping');
        });

        $schema->create('ecommerce_sync_conflicts', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('listing_id', 'ecommerce_marketplace_listings', 'id', 'RESTRICT');
            $t->foreignId('mapping_id', 'ecommerce_product_mappings', 'id', 'RESTRICT')->nullable();
            $t->string('field', 30)->comment('inventory_quantity | title | listing_status | sku …');
            $t->string('erp_value', 255)->nullable();
            $t->string('marketplace_value', 255)->nullable();
            $t->enum('status', ['open', 'resolved_erp', 'resolved_marketplace', 'dismissed'])->default('open');
            $t->string('open_key', 80)->nullable()->comment('listing:field while open — one open conflict per listing field');
            $t->string('resolution_note', 255)->nullable();
            $t->foreignId('resolved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('resolved_at')->nullable();
            $t->timestamps();
            $t->unique('open_key', 'ux_conflict_open');
            $t->index(['integration_id', 'status'], 'ix_conflict_status');
        });

        $schema->create('ecommerce_order_imports', static function (Blueprint $t) use ($money): void {
            $t->id();
            $t->char('uuid', 36);
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT');
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT');
            $t->string('external_order_id', 100);
            $t->string('idempotency_key', 191)->comment('adapter:seller account:external order id');
            $t->dateTime('order_date')->nullable();
            $t->dateTime('external_updated_at')->nullable();
            $t->string('order_status', 40)->nullable();
            $t->string('payment_status', 40)->nullable();
            $t->string('fulfillment_status', 40)->nullable();
            $t->string('fulfillment_channel', 40)->nullable();
            $t->char('currency', 3)->nullable();
            $money($t, 'items_total')->default('0.00');
            $money($t, 'discount_total')->default('0.00');
            $money($t, 'tax_total')->default('0.00');
            $money($t, 'shipping_total')->default('0.00');
            $money($t, 'fee_total')->nullable()->comment('Only when the marketplace reports fees on the order');
            $money($t, 'grand_total')->default('0.00');
            $t->unsignedInteger('item_count')->default(0);
            $t->string('ship_city', 100)->nullable();
            $t->string('ship_state', 100)->nullable();
            $t->string('ship_postal_code', 20)->nullable();
            $t->char('ship_country', 2)->nullable();
            $t->text('customer_ciphertext')->nullable()->comment('Minimal buyer data (name) encrypted with APP_KEY; never logged');
            $t->text('raw_ciphertext')->nullable()->comment('Raw marketplace payload encrypted with APP_KEY');
            $t->char('payload_hash', 64)->nullable();
            $t->enum('import_status', ['pending_ingestion', 'ingested', 'needs_review', 'ignored'])->default('pending_ingestion');
            $t->text('validation_errors')->nullable();
            $t->string('ingestion_ref', 100)->nullable()->comment('Reference returned by the Phase 9 ingestion service');
            $t->unsignedInteger('revision')->default(1);
            $t->dateTime('first_seen_at')->nullable();
            $t->dateTime('last_seen_at')->nullable();
            $t->timestamps();
            $t->unique('uuid', 'ux_order_import_uuid');
            $t->unique('idempotency_key', 'ux_order_import_idem');
            $t->unique(['integration_id', 'external_order_id'], 'ux_order_import_external');
            $t->index(['import_status', 'order_date'], 'ix_order_import_status');
        });

        $schema->create('ecommerce_order_import_items', static function (Blueprint $t) use ($money, $qty): void {
            $t->id();
            $t->foreignId('order_import_id', 'ecommerce_order_imports', 'id', 'RESTRICT');
            $t->string('external_item_id', 100)->nullable();
            $t->string('sku', 100)->nullable();
            $t->string('external_product_id', 150)->nullable();
            $t->foreignId('mapping_id', 'ecommerce_product_mappings', 'id', 'SET NULL')->nullable();
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT')->nullable();
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->string('title', 255)->nullable();
            $qty($t, 'quantity');
            $money($t, 'unit_price')->default('0.00');
            $money($t, 'discount')->default('0.00');
            $money($t, 'tax')->default('0.00');
            $money($t, 'shipping')->default('0.00');
            $money($t, 'line_total')->default('0.00');
            $t->index(['order_import_id'], 'ix_order_item_import');
        });

        $schema->create('ecommerce_webhook_events', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->string('external_event_id', 150)->comment('X-Shopify-Webhook-Id / X-WC-Webhook-Delivery-ID');
            $t->string('topic', 80);
            $t->dateTime('triggered_at')->nullable();
            $t->dateTime('received_at');
            $t->text('payload_ciphertext')->nullable()->comment('Encrypted with APP_KEY');
            $t->char('payload_hash', 64);
            $t->enum('status', ['queued', 'processing', 'processed', 'failed', 'ignored'])->default('queued');
            $t->unsignedInteger('attempts')->default(0);
            $t->foreignId('job_id', 'ecommerce_sync_jobs', 'id', 'SET NULL')->nullable();
            $t->dateTime('processed_at')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->unique(['integration_id', 'external_event_id'], 'ux_webhook_event');
            $t->index(['status', 'received_at'], 'ix_webhook_status');
        });

        $schema->create('ecommerce_webhook_logs', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('webhook_event_id', 'ecommerce_webhook_events', 'id', 'SET NULL')->nullable();
            $t->string('topic', 80)->nullable();
            $t->string('external_event_id', 150)->nullable();
            $t->enum('outcome', ['accepted', 'duplicate', 'invalid_signature', 'stale', 'unknown_endpoint', 'disabled', 'unsupported', 'malformed', 'ping']);
            $t->unsignedInteger('http_status');
            $t->string('remote_ip', 45)->nullable();
            $t->string('message', 255)->nullable();
            $t->text('headers')->nullable()->comment('JSON of non-secret headers; signatures removed');
            $t->dateTime('received_at');
            $t->index(['integration_id', 'received_at'], 'ix_webhook_log_integration');
        });

        $schema->create('ecommerce_integration_errors', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->foreignId('job_id', 'ecommerce_sync_jobs', 'id', 'SET NULL')->nullable();
            $t->foreignId('job_item_id', 'ecommerce_sync_job_items', 'id', 'SET NULL')->nullable();
            $t->string('category', 30)->comment('authentication | authorization | rate_limit | network | timeout | validation | not_found | conflict | server | configuration | data | unsupported');
            $t->string('error_code', 60)->nullable();
            $t->string('message', 500);
            $t->string('external_ref', 150)->nullable();
            $t->boolean('retryable')->default(false);
            $t->unsignedInteger('retry_count')->default(0);
            $t->unsignedInteger('max_retries')->default(5);
            $t->dateTime('next_retry_at')->nullable();
            $t->dateTime('last_retry_at')->nullable();
            $t->enum('status', ['open', 'retry_scheduled', 'resolved', 'ignored', 'permanent'])->default('open');
            $t->string('resolution_note', 500)->nullable();
            $t->foreignId('resolved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('resolved_at')->nullable();
            $t->timestamps();
            $t->index(['integration_id', 'status'], 'ix_integration_error_status');
            $t->index(['status', 'next_retry_at'], 'ix_integration_error_retry');
        });

        $schema->create('ecommerce_api_rate_limit_logs', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('integration_id', 'ecommerce_integrations', 'id', 'RESTRICT');
            $t->string('endpoint', 255)->nullable();
            $t->unsignedInteger('http_status')->nullable();
            $t->string('limit_state', 120)->nullable()->comment('e.g. x-amzn-RateLimit-Limit, Shopify throttle status');
            $t->unsignedInteger('retry_after_seconds')->nullable();
            $t->dateTime('throttled_until')->nullable();
            $t->dateTime('created_at')->nullable();
            $t->index(['integration_id', 'created_at'], 'ix_rate_limit_integration');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (['ecommerce_api_rate_limit_logs', 'ecommerce_integration_errors', 'ecommerce_webhook_logs', 'ecommerce_webhook_events', 'ecommerce_order_import_items',
            'ecommerce_order_imports', 'ecommerce_sync_conflicts', 'ecommerce_inventory_sync_records', 'ecommerce_sync_field_rules', 'ecommerce_product_mapping_history',
            'ecommerce_product_mappings', 'ecommerce_marketplace_listings', 'ecommerce_sync_logs', 'ecommerce_sync_job_items', 'ecommerce_sync_jobs', 'ecommerce_oauth_states',
            'ecommerce_api_connections', 'ecommerce_integrations'] as $table) {
            $schema->drop($table);
        }
    }
};
