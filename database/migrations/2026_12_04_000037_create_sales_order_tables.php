<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 9A — Sales Order Management.
 *
 * One central order system for manual, offline, website and marketplace orders. Orders reuse the Phase 8A
 * platforms, Phase 8B seller accounts, Phase 4 GST registrations / states / business activities, Phase 6
 * products, variants and tax configuration, Phase 7 warehouses and the Phase 7 reservation service (allocations
 * only LINK to inventory_reservations — there is no second reservation or stock ledger). Phase 8C imports are
 * linked through ecommerce_order_imports.
 *
 * Money: DECIMAL(15,2). Quantities: DECIMAL(18,4). Rates: DECIMAL(7,4). No FLOAT anywhere.
 * Duplicates: unique order number, unique (platform, seller account, external order id), unique idempotency key,
 * one allocation per item and warehouse, one open import error per import / type / SKU.
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $money = static fn (Blueprint $t, string $n): \App\Core\Schema\Column => $t->decimal($n, 15, 2);
        $qty = static fn (Blueprint $t, string $n): \App\Core\Schema\Column => $t->decimal($n, 18, 4);
        $rate = static fn (Blueprint $t, string $n): \App\Core\Schema\Column => $t->decimal($n, 7, 4);
        $audit = static function (Blueprint $t): void {
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('updated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
        };

        $schema->create('sales_customers', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->char('uuid', 36);
            $t->string('customer_code', 20);
            $t->enum('customer_type', ['individual', 'business', 'marketplace', 'guest', 'other'])->default('individual');
            $t->string('name', 150);
            $t->string('business_name', 200)->nullable();
            $t->string('email', 190)->nullable();
            $t->string('mobile', 20)->nullable();
            $t->string('gstin', 15)->nullable();
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable()->comment('Marketplace customers: the platform they bought on');
            $t->string('email_key', 190)->nullable()->comment('Normalised e-mail for duplicate checks');
            $t->string('mobile_key', 20)->nullable()->comment('Last 10 digits for duplicate checks');
            $t->text('notes')->nullable();
            $t->enum('status', ['active', 'inactive', 'merged'])->default('active');
            $t->foreignId('merged_into_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $audit($t);
            $t->unique('uuid', 'ux_sales_customer_uuid');
            $t->unique('customer_code', 'ux_sales_customer_code');
            $t->index(['mobile_key'], 'ix_sales_customer_mobile');
            $t->index(['email_key'], 'ix_sales_customer_email');
            $t->index(['gstin'], 'ix_sales_customer_gstin');
            $t->index(['status', 'name'], 'ix_sales_customer_status');
        });

        $schema->create('sales_customer_addresses', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT');
            $t->enum('address_type', ['billing', 'shipping'])->default('shipping');
            $t->string('label', 60)->nullable();
            $t->string('contact_name', 150)->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('line1', 200)->nullable();
            $t->string('line2', 200)->nullable();
            $t->string('city', 100)->nullable();
            $t->foreignId('state_id', 'gst_states', 'id', 'RESTRICT')->nullable()->comment('Place of supply for tax');
            $t->string('pin_code', 10)->nullable();
            $t->char('country', 2)->default('IN');
            $t->boolean('is_default')->default(false);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
            $t->index(['customer_id', 'address_type', 'status'], 'ix_sales_address_customer');
        });

        $schema->create('sales_orders', static function (Blueprint $t) use ($audit, $money, $qty, $rate): void {
            $t->id();
            $t->char('uuid', 36);
            $t->string('order_number', 30)->comment('ERP order number');
            $t->enum('order_source', ['manual', 'marketplace', 'website', 'offline', 'other'])->default('manual');
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->string('external_order_id', 100)->nullable();
            $t->string('import_reference', 100)->nullable()->comment('Phase 8C import uuid / file reference');
            $t->string('idempotency_key', 191)->nullable();
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $t->foreignId('billing_address_id', 'sales_customer_addresses', 'id', 'RESTRICT')->nullable();
            $t->foreignId('shipping_address_id', 'sales_customer_addresses', 'id', 'RESTRICT')->nullable();
            $t->text('billing_snapshot')->nullable()->comment('JSON copy of the billing address at order time');
            $t->text('shipping_snapshot')->nullable();
            $t->foreignId('place_of_supply_state_id', 'gst_states', 'id', 'RESTRICT')->nullable();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('business_activity_id', 'gst_business_activities', 'id', 'RESTRICT')->nullable();
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT')->nullable()->comment('Default warehouse for allocations');
            $t->date('order_date');
            $t->date('requested_delivery_date')->nullable();
            $t->char('currency', 3)->default('INR');
            $t->enum('status', ['draft', 'pending_confirmation', 'confirmed', 'on_hold', 'processing', 'ready_for_fulfillment', 'partially_fulfilled', 'fulfilled', 'cancelled', 'rejected'])->default('draft');
            $t->string('status_before_hold', 30)->nullable();
            $t->enum('payment_status', ['unpaid', 'partially_paid', 'paid', 'payment_pending', 'failed', 'refunded', 'partially_refunded'])->default('unpaid');
            $t->enum('fulfillment_status', ['not_started', 'pending', 'partially_fulfilled', 'fulfilled', 'cancelled'])->default('not_started');
            $qty($t, 'total_quantity')->default('0.0000');
            $money($t, 'items_gross')->default('0.00')->comment('Σ quantity × unit price');
            $money($t, 'item_discount_total')->default('0.00');
            $t->enum('order_discount_type', ['none', 'percent', 'amount'])->default('none');
            $rate($t, 'order_discount_percent')->nullable();
            $money($t, 'order_discount_amount')->default('0.00')->comment('Resolved order-level discount');
            $money($t, 'shipping_charges')->default('0.00');
            $money($t, 'other_charges')->default('0.00');
            $t->string('other_charges_label', 100)->nullable();
            $money($t, 'taxable_total')->default('0.00');
            $money($t, 'cgst_total')->default('0.00');
            $money($t, 'sgst_total')->default('0.00');
            $money($t, 'igst_total')->default('0.00');
            $money($t, 'cess_total')->default('0.00');
            $money($t, 'tax_total')->default('0.00');
            $money($t, 'round_off')->default('0.00');
            $money($t, 'grand_total')->default('0.00');
            $t->enum('supply_type', ['intra_state', 'inter_state', 'unknown'])->default('unknown');
            $t->enum('tax_status', ['calculated', 'review_required', 'overridden'])->default('review_required');
            $t->text('calculation')->nullable()->comment('JSON: rules, rounding and per-line working');
            $t->text('approval_reasons')->nullable()->comment('JSON list of reasons the order needs approval');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->string('approval_stage', 30)->nullable()->comment('exception | value | modification | cancellation');
            $t->text('pending_change')->nullable()->comment('JSON of a confirmed-order change waiting for approval');
            $money($t, 'source_grand_total')->nullable()->comment('Total reported by the marketplace');
            $t->dateTime('imported_at')->nullable();
            $t->boolean('manually_modified')->default(false)->comment('Corrected in the ERP: marketplace updates are not applied automatically');
            $t->boolean('external_cancelled')->default(false)->comment('The marketplace reported a cancellation');
            $t->text('internal_notes')->nullable();
            $t->text('customer_notes')->nullable();
            $t->foreignId('confirmed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('confirmed_at')->nullable();
            $t->foreignId('cancelled_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $audit($t);
            $t->unique('uuid', 'ux_sales_order_uuid');
            $t->unique('order_number', 'ux_sales_order_number');
            $t->unique('idempotency_key', 'ux_sales_order_idempotency');
            $t->unique(['platform_id', 'seller_account_id', 'external_order_id'], 'ux_sales_order_external');
            $t->index(['status', 'order_date'], 'ix_sales_order_status');
            $t->index(['seller_account_id', 'order_date'], 'ix_sales_order_account');
            $t->index(['customer_id'], 'ix_sales_order_customer');
            $t->index(['order_date'], 'ix_sales_order_date');
        });

        $schema->create('sales_order_items', static function (Blueprint $t) use ($money, $qty, $rate): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->unsignedInteger('line_no');
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->string('sku', 100)->nullable()->comment('Snapshot');
            $t->string('product_name', 255)->comment('Snapshot');
            $t->string('description', 500)->nullable()->comment('Snapshot');
            $t->string('hsn_code', 8)->nullable()->comment('Snapshot');
            $t->string('unit', 20);
            $qty($t, 'quantity');
            $money($t, 'unit_price');
            $money($t, 'list_price')->nullable()->comment('Standard selling price on the order date (snapshot)');
            $t->boolean('price_overridden')->default(false);
            $t->enum('discount_type', ['none', 'percent', 'amount'])->default('none');
            $rate($t, 'discount_percent')->nullable();
            $money($t, 'discount_amount')->default('0.00');
            $money($t, 'order_discount_share')->default('0.00');
            $money($t, 'taxable_value')->default('0.00');
            $t->enum('tax_applicability', ['taxable', 'exempt', 'nil_rated', 'zero_rated', 'non_gst', 'unknown'])->default('unknown');
            $t->enum('price_inclusion', ['exclusive', 'inclusive'])->default('exclusive');
            $rate($t, 'tax_rate')->default('0.0000');
            $rate($t, 'cess_rate')->default('0.0000');
            $money($t, 'tax_amount')->default('0.00');
            $money($t, 'line_total')->default('0.00');
            $t->enum('tax_source', ['config', 'override', 'missing'])->default('missing');
            $t->foreignId('tax_config_id', 'product_tax_configs', 'id', 'RESTRICT')->nullable();
            $t->string('tax_override_reason', 255)->nullable();
            $money($t, 'source_unit_price')->nullable()->comment('Marketplace-reported values');
            $money($t, 'source_tax_amount')->nullable();
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT')->nullable();
            $t->boolean('tracks_inventory')->default(true);
            $qty($t, 'fulfilled_quantity')->default('0.0000')->comment('Posted by Phase 9B dispatch');
            $t->timestamps();
            $t->unique(['order_id', 'line_no'], 'ux_sales_item_line');
            $t->index(['product_id', 'variant_id'], 'ix_sales_item_product');
        });

        $schema->create('sales_order_item_taxes', static function (Blueprint $t) use ($money, $rate): void {
            $t->id();
            $t->foreignId('item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->enum('tax_type', ['cgst', 'sgst', 'igst', 'cess']);
            $rate($t, 'rate');
            $money($t, 'taxable_value');
            $money($t, 'amount');
            $t->unique(['item_id', 'tax_type'], 'ux_sales_item_tax');
        });

        $schema->create('sales_order_warehouse_allocations', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT');
            $qty($t, 'quantity');
            $t->foreignId('reservation_id', 'inventory_reservations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('reservation_item_id', 'inventory_reservation_items', 'id', 'RESTRICT')->nullable();
            $t->enum('status', ['planned', 'reserved', 'not_reserved', 'released', 'fulfilled'])->default('planned')
                ->comment('not_reserved = the product does not track inventory');
            $t->timestamps();
            $t->unique(['item_id', 'warehouse_id'], 'ux_sales_allocation');
            $t->index(['order_id'], 'ix_sales_allocation_order');
        });

        $schema->create('sales_order_status_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->enum('status_kind', ['order', 'payment', 'fulfillment']);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->string('reason', 255)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['order_id', 'created_at'], 'ix_sales_status_order');
        });

        $schema->create('sales_order_activity_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->string('event', 40);
            $t->string('description', 500);
            $t->text('old_values')->nullable();
            $t->text('new_values')->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['order_id', 'created_at'], 'ix_sales_activity_order');
        });

        $schema->create('sales_order_imports', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('ecommerce_order_import_id', 'ecommerce_order_imports', 'id', 'RESTRICT')->nullable()->comment('Phase 8C import');
            $t->unsignedInteger('source_revision')->default(1);
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->string('external_order_id', 100);
            $t->foreignId('sales_order_id', 'sales_orders', 'id', 'RESTRICT')->nullable();
            $t->enum('outcome', ['created', 'already_imported', 'update_recorded', 'exception', 'failed']);
            $t->string('message', 500)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['ecommerce_order_import_id'], 'ix_sales_import_source');
            $t->index(['outcome', 'created_at'], 'ix_sales_import_outcome');
        });

        $schema->create('sales_order_import_items', static function (Blueprint $t) use ($qty, $money): void {
            $t->id();
            $t->foreignId('import_id', 'sales_order_imports', 'id', 'RESTRICT');
            $t->string('external_item_id', 100)->nullable();
            $t->string('sku', 100)->nullable();
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT')->nullable();
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $qty($t, 'quantity');
            $money($t, 'unit_price')->default('0.00');
            $t->enum('mapping', ['mapped', 'unmapped']);
        });

        $schema->create('sales_order_import_errors', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('ecommerce_order_import_id', 'ecommerce_order_imports', 'id', 'RESTRICT')->nullable();
            $t->foreignId('import_id', 'sales_order_imports', 'id', 'SET NULL')->nullable();
            $t->string('external_order_id', 100);
            $t->string('error_type', 30)->comment('unmapped_sku | missing_gst_registration | missing_warehouse | missing_customer | validation | tax | other');
            $t->string('sku', 100)->nullable();
            $t->string('message', 500);
            $t->enum('status', ['open', 'resolved', 'ignored'])->default('open');
            $t->string('open_key', 191)->nullable()->comment('import:type:sku while open');
            $t->unsignedInteger('attempts')->default(1);
            $t->string('resolution_note', 255)->nullable();
            $t->foreignId('resolved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('resolved_at')->nullable();
            $t->timestamps();
            $t->unique('open_key', 'ux_sales_import_error_open');
            $t->index(['status', 'created_at'], 'ix_sales_import_error_status');
        });

        $schema->create('sales_order_documents', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->string('document_type', 30);
            $t->string('title', 150);
            $t->string('description', 500)->nullable();
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->string('archive_reason', 255)->nullable();
            $t->foreignId('archived_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('archived_at')->nullable();
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['order_id', 'status'], 'ix_sales_document_order');
        });

        $schema->create('sales_order_notes', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->enum('note_type', ['internal', 'comment'])->default('internal');
            $t->text('body');
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['order_id', 'created_at'], 'ix_sales_note_order');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (['sales_order_notes', 'sales_order_documents', 'sales_order_import_errors', 'sales_order_import_items', 'sales_order_imports', 'sales_order_activity_history',
            'sales_order_status_history', 'sales_order_warehouse_allocations', 'sales_order_item_taxes', 'sales_order_items', 'sales_orders', 'sales_customer_addresses', 'sales_customers'] as $t) {
            $schema->drop($t);
        }
    }
};
