<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 9B — Invoicing, Dispatch & Fulfillment.
 *
 * Extends the Phase 9A sales orders. Nothing is duplicated: invoices, picking tasks, packages and dispatches
 * reference sales_orders / sales_order_items, products, variants, warehouses, storage locations, batches and
 * GST registrations. Stock leaves the warehouse only through a Phase 7 outward "sales dispatch" document
 * (inventory_entries → inventory_stock_movements); dispatches only LINK to it. The order itself is the
 * fulfillment header (no separate fulfillment table): its picked / packed / dispatched / delivered quantities are
 * derived from the records below, and the order keeps a detailed fulfillment stage.
 *
 * Money DECIMAL(15,2), quantities DECIMAL(18,4), rates DECIMAL(7,4), weights / dimensions DECIMAL(10,3).
 * Unique: invoice numbers per GST registration and per series, series counters per financial year, picking /
 * package / dispatch references, one dispatch per package, one stock document per dispatch, idempotency keys.
 */
return new class extends Migration {
    private const TABLES = ['sales_shipment_tracking_history', 'sales_shipments', 'sales_dispatch_items', 'sales_dispatch_packages', 'sales_dispatches', 'sales_shipping_providers',
        'sales_packing_items', 'sales_packing_records', 'sales_picking_items', 'sales_picking_tasks', 'sales_fulfillment_documents', 'sales_fulfillment_history',
        'sales_invoice_history', 'sales_invoice_documents', 'sales_invoice_item_taxes', 'sales_invoice_items', 'sales_invoices', 'sales_invoice_templates',
        'sales_invoice_series_history', 'sales_invoice_series_counters', 'sales_invoice_series'];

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

        // ------------------------------------------------------------ invoice numbering
        $schema->create('sales_invoice_series', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT');
            $t->string('name', 100);
            $t->enum('document_type', ['tax_invoice', 'bill_of_supply'])->default('tax_invoice');
            $t->string('prefix', 20)->default('')->comment('May contain {FY} (2026-27) or {FY2} (2627)');
            $t->string('suffix', 10)->default('');
            $t->unsignedInteger('number_padding')->default(4);
            $t->enum('reset_policy', ['financial_year', 'never'])->default('financial_year');
            $t->unsignedInteger('start_number')->default(1);
            $t->boolean('is_default')->default(false);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $t->text('pending_change')->nullable()->comment('JSON change waiting for numbering approval');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $audit($t);
            $t->index(['gst_registration_id', 'status'], 'ix_sales_series_gst');
        });
        $schema->create('sales_invoice_series_counters', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('series_id', 'sales_invoice_series', 'id', 'RESTRICT');
            $t->string('period', 10)->comment('Financial year (2026-27) or ALL when the series never resets');
            $t->unsignedInteger('last_number')->default(0);
            $t->timestamps();
            $t->unique(['series_id', 'period'], 'ux_sales_series_counter');
        });
        $schema->create('sales_invoice_series_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('series_id', 'sales_invoice_series', 'id', 'RESTRICT');
            $t->string('event', 40);
            $t->text('old_values')->nullable();
            $t->text('new_values')->nullable();
            $t->string('note', 255)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['series_id', 'id'], 'ix_sales_series_hist');
        });

        // ------------------------------------------------------------ invoice templates
        $schema->create('sales_invoice_templates', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('name', 100);
            $t->string('title', 60)->default('Tax Invoice');
            $t->string('accent_color', 7)->default('#1d4ed8');
            $t->string('header_note', 255)->nullable();
            $t->text('terms')->nullable();
            $t->string('footer_note', 255)->nullable();
            $t->foreignId('bank_account_id', 'bank_accounts', 'id', 'RESTRICT')->nullable()->comment('Printed for payment when set');
            $t->boolean('show_bank_details')->default(false);
            $t->boolean('show_signature')->default(true);
            $t->string('signature_label', 100)->default('Authorised Signatory');
            $t->boolean('is_default')->default(false);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
        });

        // ------------------------------------------------------------ invoices
        $schema->create('sales_invoices', static function (Blueprint $t) use ($audit, $money): void {
            $t->id();
            $t->char('uuid', 36);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('series_id', 'sales_invoice_series', 'id', 'RESTRICT');
            $t->foreignId('template_id', 'sales_invoice_templates', 'id', 'RESTRICT')->nullable();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT');
            $t->string('invoice_number', 30)->nullable()->comment('Assigned when posted; never reused');
            $t->unsignedInteger('sequence_no')->nullable();
            $t->string('financial_year', 7);
            $t->date('invoice_date');
            $t->enum('document_type', ['tax_invoice', 'bill_of_supply'])->default('tax_invoice');
            $t->enum('status', ['draft', 'pending_approval', 'approved', 'posted', 'cancelled', 'reversed'])->default('draft');
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->text('supplier_snapshot')->comment('JSON: legal / trade name, GSTIN, address, state');
            $t->text('customer_snapshot')->comment('JSON: name, business, GSTIN, code');
            $t->text('billing_snapshot')->nullable();
            $t->text('shipping_snapshot')->nullable();
            $t->text('bank_snapshot_encrypted')->nullable()->comment('Encrypted bank details printed for payment');
            $t->foreignId('place_of_supply_state_id', 'gst_states', 'id', 'RESTRICT')->nullable();
            $t->string('place_of_supply', 80)->nullable();
            $t->enum('supply_type', ['intra_state', 'inter_state', 'unknown'])->default('unknown');
            $t->char('currency', 3)->default('INR');
            $money($t, 'items_gross')->default('0.00');
            $money($t, 'discount_total')->default('0.00');
            $money($t, 'taxable_total')->default('0.00');
            $money($t, 'cgst_total')->default('0.00');
            $money($t, 'sgst_total')->default('0.00');
            $money($t, 'igst_total')->default('0.00');
            $money($t, 'cess_total')->default('0.00');
            $money($t, 'tax_total')->default('0.00');
            $money($t, 'shipping_charges')->default('0.00');
            $money($t, 'other_charges')->default('0.00');
            $money($t, 'round_off')->default('0.00');
            $money($t, 'grand_total')->default('0.00');
            $t->enum('tax_status', ['verified', 'review_required', 'overridden'])->default('verified');
            $t->text('calculation')->nullable();
            $t->text('terms')->nullable();
            $t->text('notes')->nullable();
            $t->string('approval_stage', 20)->nullable();
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('approved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->foreignId('posted_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('posted_at')->nullable();
            $t->foreignId('cancelled_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->foreignId('reversed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('reversed_at')->nullable();
            $t->string('reversal_reason', 255)->nullable();
            $t->string('credit_note_reference', 60)->nullable()->comment('Reference prepared for the Phase 10 credit note');
            $t->string('pdf_stored_name', 100)->nullable();
            $t->char('pdf_sha256', 64)->nullable();
            $t->unsignedInteger('version')->default(1);
            $audit($t);
            $t->unique('uuid', 'ux_sales_invoice_uuid');
            $t->unique(['gst_registration_id', 'invoice_number'], 'ux_sales_invoice_number');
            $t->unique(['series_id', 'financial_year', 'sequence_no'], 'ux_sales_invoice_sequence');
            $t->index(['order_id', 'status'], 'ix_sales_invoice_order');
            $t->index(['status', 'invoice_date'], 'ix_sales_invoice_status');
            $t->index(['customer_id'], 'ix_sales_invoice_customer');
        });
        $schema->create('sales_invoice_items', static function (Blueprint $t) use ($money, $qty, $rate): void {
            $t->id();
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT');
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->unsignedInteger('line_no');
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->string('sku', 100)->nullable();
            $t->string('product_name', 255);
            $t->string('description', 500)->nullable();
            $t->string('hsn_code', 8)->nullable();
            $t->string('unit', 20);
            $qty($t, 'quantity');
            $money($t, 'unit_price');
            $money($t, 'gross_value');
            $money($t, 'discount_amount')->default('0.00');
            $money($t, 'taxable_value');
            $t->enum('tax_applicability', ['taxable', 'exempt', 'nil_rated', 'zero_rated', 'non_gst', 'unknown'])->default('taxable');
            $t->enum('price_inclusion', ['exclusive', 'inclusive'])->default('exclusive');
            $rate($t, 'tax_rate')->default('0.0000');
            $rate($t, 'cess_rate')->default('0.0000');
            $money($t, 'tax_amount')->default('0.00');
            $money($t, 'line_total');
            $t->enum('tax_source', ['config', 'order_override', 'override', 'missing'])->default('config');
            $t->foreignId('tax_config_id', 'product_tax_configs', 'id', 'RESTRICT')->nullable();
            $t->string('tax_note', 255)->nullable();
            $t->unique(['invoice_id', 'line_no'], 'ux_sales_invoice_item_line');
            $t->index(['order_item_id'], 'ix_sales_invoice_item_order_item');
        });
        $schema->create('sales_invoice_item_taxes', static function (Blueprint $t) use ($money, $rate): void {
            $t->id();
            $t->foreignId('item_id', 'sales_invoice_items', 'id', 'RESTRICT');
            $t->enum('tax_type', ['cgst', 'sgst', 'igst', 'cess']);
            $rate($t, 'rate');
            $money($t, 'taxable_value');
            $money($t, 'amount');
            $t->unique(['item_id', 'tax_type'], 'ux_sales_invoice_item_tax');
        });
        $schema->create('sales_invoice_documents', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT');
            $t->string('document_type', 30);
            $t->string('title', 150);
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['invoice_id', 'status'], 'ix_sales_invoice_doc');
        });
        $schema->create('sales_invoice_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT');
            $t->string('event', 40);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30)->nullable();
            $t->string('description', 500);
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['invoice_id', 'id'], 'ix_sales_invoice_hist');
        });

        // ------------------------------------------------------------ picking
        $schema->create('sales_picking_tasks', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('picking_no', 20);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT');
            $t->foreignId('assigned_to', 'users', 'id', 'SET NULL')->nullable();
            $t->enum('status', ['open', 'picking', 'partially_picked', 'picked', 'verified', 'cancelled'])->default('open');
            $t->date('picking_date');
            $t->boolean('has_discrepancy')->default(false);
            $t->string('approval_stage', 20)->nullable()->comment('expired_override / discrepancy while waiting for approval');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('verified_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('verified_at')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->text('notes')->nullable();
            $audit($t);
            $t->unique('picking_no', 'ux_sales_picking_no');
            $t->index(['order_id', 'status'], 'ix_sales_picking_order');
            $t->index(['warehouse_id', 'status'], 'ix_sales_picking_wh');
        });
        $schema->create('sales_picking_items', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('task_id', 'sales_picking_tasks', 'id', 'RESTRICT');
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->foreignId('allocation_id', 'sales_order_warehouse_allocations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->foreignId('location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('batch_id', 'inventory_batches', 'id', 'RESTRICT')->nullable();
            $t->boolean('tracks_inventory')->default(true);
            $qty($t, 'required_quantity');
            $qty($t, 'reserved_quantity')->default('0.0000');
            $qty($t, 'picked_quantity')->default('0.0000');
            $t->text('serial_numbers')->nullable();
            $t->string('discrepancy_reason', 255)->nullable();
            $t->enum('exception', ['none', 'expired_pending', 'expired_approved'])->default('none');
            $t->string('suggestion', 255)->nullable()->comment('Batch / location suggested by the removal policy');
            $t->timestamps();
            $t->index(['task_id'], 'ix_sales_picking_item_task');
            $t->index(['order_item_id'], 'ix_sales_picking_item_oi');
        });

        // ------------------------------------------------------------ packing
        $schema->create('sales_packing_records', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('package_ref', 20);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('picking_task_id', 'sales_picking_tasks', 'id', 'RESTRICT')->nullable();
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT');
            $t->unsignedInteger('package_no');
            $t->enum('package_type', ['box', 'envelope', 'pouch', 'pallet', 'crate', 'other'])->default('box');
            $t->decimal('weight_kg', 10, 3)->nullable();
            $t->decimal('length_cm', 10, 3)->nullable();
            $t->decimal('width_cm', 10, 3)->nullable();
            $t->decimal('height_cm', 10, 3)->nullable();
            $t->enum('status', ['open', 'packed', 'dispatched', 'cancelled'])->default('open');
            $t->date('packing_date');
            $t->foreignId('packed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('packed_at')->nullable();
            $t->text('notes')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $audit($t);
            $t->unique('package_ref', 'ux_sales_package_ref');
            $t->unique(['order_id', 'package_no'], 'ux_sales_package_no');
            $t->index(['warehouse_id', 'status'], 'ix_sales_package_wh');
        });
        $schema->create('sales_packing_items', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('package_id', 'sales_packing_records', 'id', 'RESTRICT');
            $t->foreignId('picking_item_id', 'sales_picking_items', 'id', 'RESTRICT');
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT');
            $qty($t, 'quantity');
            $t->text('serial_numbers')->nullable();
            $t->unique(['package_id', 'picking_item_id'], 'ux_sales_packing_item');
        });

        // ------------------------------------------------------------ shipping and dispatch
        $schema->create('sales_shipping_providers', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('code', 20);
            $t->string('name', 100);
            $t->enum('provider_type', ['courier', 'aggregator', 'logistics', 'postal', 'own_fleet', 'other'])->default('courier');
            $t->string('adapter', 30)->default('manual')->comment('Only "manual" exists: no live courier connection');
            $t->string('tracking_url_template', 255)->nullable()->comment('URL with {awb}');
            $t->string('contact_name', 100)->nullable();
            $t->string('contact_phone', 20)->nullable();
            $t->string('contact_email', 190)->nullable();
            $t->text('notes')->nullable();
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
            $t->unique('code', 'ux_sales_provider_code');
        });
        $schema->create('sales_dispatches', static function (Blueprint $t) use ($audit, $money): void {
            $t->id();
            $t->string('dispatch_no', 20);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT')->nullable();
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT');
            $t->foreignId('provider_id', 'sales_shipping_providers', 'id', 'RESTRICT')->nullable();
            $t->enum('shipping_mode', ['surface', 'air', 'express', 'hand_delivery', 'customer_pickup', 'other'])->default('surface');
            $t->string('tracking_number', 60)->nullable();
            $t->string('awb_number', 60)->nullable();
            $t->date('dispatch_date');
            $t->date('expected_delivery_date')->nullable();
            $t->date('actual_delivery_date')->nullable();
            $money($t, 'shipping_charges')->default('0.00');
            $t->enum('status', ['draft', 'pending_approval', 'approved', 'dispatched', 'delivered', 'failed', 'cancelled'])->default('draft');
            $t->string('approval_stage', 20)->nullable();
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->boolean('reservation_override')->default(false)->comment('Approved stock dispatch exception');
            $t->foreignId('inventory_entry_id', 'inventory_entries', 'id', 'RESTRICT')->nullable()->comment('The Phase 7 outward document that deducted the stock');
            $t->string('posting_key', 60)->nullable()->comment('Idempotency: set once when stock is deducted');
            $t->foreignId('posted_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('posted_at')->nullable();
            $t->string('receiver_name', 150)->nullable();
            $t->text('delivery_notes')->nullable();
            $t->foreignId('delivered_confirmed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->string('cancel_reason', 255)->nullable();
            $t->text('notes')->nullable();
            $audit($t);
            $t->unique('dispatch_no', 'ux_sales_dispatch_no');
            $t->unique('posting_key', 'ux_sales_dispatch_posting');
            $t->unique('inventory_entry_id', 'ux_sales_dispatch_entry');
            $t->index(['order_id', 'status'], 'ix_sales_dispatch_order');
            $t->index(['warehouse_id', 'status'], 'ix_sales_dispatch_wh');
            $t->index(['awb_number'], 'ix_sales_dispatch_awb');
        });
        $schema->create('sales_dispatch_packages', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('dispatch_id', 'sales_dispatches', 'id', 'RESTRICT');
            $t->foreignId('package_id', 'sales_packing_records', 'id', 'RESTRICT');
            $t->string('active_key', 30)->nullable()->comment('package id while the dispatch is not cancelled: one dispatch per package');
            $t->unique('active_key', 'ux_sales_dispatch_package_active');
            $t->index(['dispatch_id'], 'ix_sales_dispatch_pkg');
        });
        $schema->create('sales_dispatch_items', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('dispatch_id', 'sales_dispatches', 'id', 'RESTRICT');
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->foreignId('package_id', 'sales_packing_records', 'id', 'RESTRICT');
            $t->foreignId('picking_item_id', 'sales_picking_items', 'id', 'RESTRICT');
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->foreignId('location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('batch_id', 'inventory_batches', 'id', 'RESTRICT')->nullable();
            $t->text('serial_numbers')->nullable();
            $qty($t, 'quantity');
            $qty($t, 'delivered_quantity')->default('0.0000');
            $t->boolean('tracks_inventory')->default(true);
            $t->unsignedBigInteger('reservation_item_id')->nullable();
            $t->unsignedBigInteger('entry_item_id')->nullable()->comment('Line of the Phase 7 outward document');
            $t->index(['dispatch_id'], 'ix_sales_dispatch_item');
            $t->index(['order_item_id'], 'ix_sales_dispatch_item_oi');
        });
        $schema->create('sales_shipments', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('dispatch_id', 'sales_dispatches', 'id', 'RESTRICT');
            $t->foreignId('provider_id', 'sales_shipping_providers', 'id', 'RESTRICT')->nullable();
            $t->string('awb_number', 60)->nullable();
            $t->string('tracking_number', 60)->nullable();
            $t->string('tracking_url', 255)->nullable();
            $t->enum('tracking_status', ['label_created', 'ready_for_pickup', 'picked_up', 'in_transit', 'out_for_delivery', 'delivered', 'delivery_failed', 'rto_initiated', 'returned_to_origin', 'lost', 'cancelled'])->default('label_created');
            $t->enum('source', ['manual', 'courier_api'])->default('manual');
            $t->date('expected_delivery_date')->nullable();
            $t->date('actual_delivery_date')->nullable();
            $t->dateTime('last_event_at')->nullable();
            $t->text('notes')->nullable();
            $audit($t);
            $t->unique('dispatch_id', 'ux_sales_shipment_dispatch');
            $t->index(['tracking_status'], 'ix_sales_shipment_status');
        });
        $schema->create('sales_shipment_tracking_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('shipment_id', 'sales_shipments', 'id', 'RESTRICT');
            $t->string('status', 30);
            $t->dateTime('event_at');
            $t->string('location', 150)->nullable();
            $t->string('notes', 500)->nullable();
            $t->enum('source', ['manual', 'courier_api', 'system'])->default('manual');
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['shipment_id', 'event_at'], 'ix_sales_tracking');
        });

        // ------------------------------------------------------------ shared history and documents
        $schema->create('sales_fulfillment_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->string('record_type', 20)->comment('picking / package / dispatch / shipment');
            $t->unsignedBigInteger('record_id');
            $t->string('event', 40);
            $t->string('description', 500);
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['order_id', 'id'], 'ix_sales_ful_hist_order');
            $t->index(['record_type', 'record_id'], 'ix_sales_ful_hist_record');
        });
        $schema->create('sales_fulfillment_documents', static function (Blueprint $t): void {
            $t->id();
            $t->string('owner_type', 20)->comment('package / dispatch');
            $t->unsignedBigInteger('owner_id');
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->string('document_type', 30);
            $t->string('title', 150);
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['owner_type', 'owner_id', 'status'], 'ix_sales_ful_doc');
        });

    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (self::TABLES as $t) {
            $schema->drop($t);
        }
    }
};
