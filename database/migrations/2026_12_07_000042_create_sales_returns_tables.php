<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 10A — Sales Returns Management.
 *
 * Returns reference the existing sales orders and order lines (Phase 9A), invoices and invoice lines, dispatches and
 * dispatch lines (Phase 9B), customers, products, variants, warehouses, storage locations, platforms, seller accounts
 * and GST registrations. Nothing is duplicated. Returned goods reach the stock ledger only through a Phase 7 inward
 * "customer return" document posted from a completed inspection (inventory_entries.source_document_type =
 * 'customer_return', unique per inspection); restocking is a Phase 7 condition-change adjustment (unique per
 * inspection). Approvals use the shared approval engine (approval_requests), so there is no separate approvals table.
 *
 * Money DECIMAL(15,2), quantities DECIMAL(18,4). No refunds, credit notes or accounting entries (Phases 10B / 12).
 */
return new class extends Migration {
    private const TABLES = ['sales_return_notes', 'sales_return_documents', 'sales_return_inspection_items', 'sales_return_inspections', 'sales_return_receipt_items',
        'sales_return_receipts', 'sales_return_pickups', 'sales_return_status_history', 'sales_return_items', 'sales_returns', 'sales_return_reasons'];

    public function up(Schema $schema, Database $db): void
    {
        $money = static fn (Blueprint $t, string $n): \App\Core\Schema\Column => $t->decimal($n, 15, 2);
        $qty = static fn (Blueprint $t, string $n): \App\Core\Schema\Column => $t->decimal($n, 18, 4);
        $audit = static function (Blueprint $t): void {
            $t->foreignId('created_by', 'users', 'id', 'SET NULL')->nullable();
            $t->foreignId('updated_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
        };

        $schema->create('sales_return_reasons', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->string('description', 255)->nullable();
            $t->enum('responsibility', ['seller', 'customer', 'logistics', 'other'])->default('other')->comment('Who caused the return, for analysis');
            $t->boolean('requires_comment')->default(false);
            $t->unsignedInteger('sort_order')->default(0);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
            $t->unique('code', 'ux_sales_return_reason_code');
        });

        $schema->create('sales_returns', static function (Blueprint $t) use ($money, $audit): void {
            $t->id();
            $t->string('return_no', 30);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT')->nullable()->comment('Posted invoice of the order, when there is one');
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $t->string('order_source', 20)->comment('Snapshot of the order source');
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT')->nullable()->comment('Receiving warehouse');
            $t->foreignId('reason_id', 'sales_return_reasons', 'id', 'RESTRICT');
            $t->string('external_return_id', 100)->nullable()->comment('Marketplace return / RMA reference');
            $t->text('customer_comments')->nullable();
            $t->date('request_date');
            $t->date('expected_return_date')->nullable();
            $t->enum('pickup_method', ['customer_drop_off', 'seller_pickup', 'courier_pickup', 'marketplace_pickup'])->default('courier_pickup');
            $t->enum('return_type', ['full', 'partial'])->default('partial');
            $t->enum('status', ['draft', 'requested', 'pending_approval', 'approved', 'rejected', 'pickup_scheduled', 'in_transit', 'received', 'under_inspection',
                'accepted', 'partially_accepted', 'rejected_after_inspection', 'completed', 'cancelled'])->default('draft');
            $money($t, 'items_taxable')->default('0.00')->comment('Taxable value of the requested quantities (estimate)');
            $money($t, 'items_tax')->default('0.00');
            $money($t, 'items_discount')->default('0.00');
            $money($t, 'return_value')->default('0.00')->comment('Estimated value incl. tax — not a refund');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('approved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('rejection_reason', 500)->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->foreignId('completed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->string('idempotency_key', 64)->nullable()->comment('Prevents a double-submitted form from creating two returns');
            $audit($t);
            $t->unique('return_no', 'ux_sales_return_no');
            $t->unique('idempotency_key', 'ux_sales_return_idem');
            $t->index(['order_id'], 'ix_sales_return_order');
            $t->index(['status', 'request_date'], 'ix_sales_return_status');
            $t->index(['platform_id', 'request_date'], 'ix_sales_return_platform');
            $t->index(['seller_account_id', 'request_date'], 'ix_sales_return_account');
            $t->index(['warehouse_id', 'status'], 'ix_sales_return_wh');
            $t->index(['gst_registration_id', 'request_date'], 'ix_sales_return_gst');
            $t->index(['customer_id'], 'ix_sales_return_customer');
        });

        $schema->create('sales_return_items', static function (Blueprint $t) use ($money, $qty): void {
            $t->id();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->unsignedInteger('line_no');
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT');
            $t->foreignId('invoice_item_id', 'sales_invoice_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('dispatch_item_id', 'sales_dispatch_items', 'id', 'RESTRICT')->nullable()->comment('Original dispatch line (cost, batch, serials)');
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT');
            $t->foreignId('variant_id', 'product_variants', 'id', 'RESTRICT')->nullable();
            $t->string('sku', 100)->nullable()->comment('Snapshot');
            $t->string('product_name', 255)->comment('Snapshot');
            $t->string('unit', 20);
            $t->boolean('tracks_inventory')->default(true);
            $qty($t, 'ordered_quantity');
            $qty($t, 'dispatched_quantity')->comment('At the time of the request');
            $qty($t, 'previously_returned')->comment('Other returns of this line at the time of the request');
            $qty($t, 'quantity')->comment('Requested');
            $qty($t, 'received_quantity')->default('0.0000');
            $qty($t, 'accepted_quantity')->default('0.0000');
            $qty($t, 'rejected_quantity')->default('0.0000');
            $qty($t, 'damaged_quantity')->default('0.0000')->comment('Accepted into damaged stock');
            $qty($t, 'restocked_quantity')->default('0.0000');
            $money($t, 'unit_price');
            $money($t, 'discount_value')->default('0.00');
            $money($t, 'taxable_value')->default('0.00');
            $money($t, 'tax_value')->default('0.00');
            $money($t, 'line_value')->default('0.00');
            $t->foreignId('reason_id', 'sales_return_reasons', 'id', 'RESTRICT')->nullable()->comment('Line reason when different from the return');
            $t->string('notes', 500)->nullable();
            $t->unique(['return_id', 'order_item_id'], 'ux_sales_return_item');
            $t->index(['order_item_id'], 'ix_sales_return_item_oi');
            $t->index(['product_id', 'variant_id'], 'ix_sales_return_item_product');
        });

        $schema->create('sales_return_status_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->string('note', 500)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['return_id', 'id'], 'ix_sales_return_hist');
        });

        $schema->create('sales_return_pickups', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->enum('pickup_method', ['customer_drop_off', 'seller_pickup', 'courier_pickup', 'marketplace_pickup']);
            $t->foreignId('provider_id', 'sales_shipping_providers', 'id', 'RESTRICT')->nullable();
            $t->string('carrier_name', 100)->nullable()->comment('When no provider record is used');
            $t->string('tracking_number', 100)->nullable();
            $t->date('pickup_date')->nullable();
            $t->date('expected_delivery_date')->nullable();
            $t->dateTime('picked_up_at')->nullable();
            $t->enum('status', ['scheduled', 'in_transit', 'delivered', 'cancelled'])->default('scheduled');
            $t->unsignedBigInteger('active_key')->nullable()->comment('= return_id while not cancelled: one active pickup per return');
            $t->string('notes', 500)->nullable();
            $audit($t);
            $t->unique('active_key', 'ux_sales_return_pickup_active');
            $t->index(['return_id'], 'ix_sales_return_pickup');
        });

        $schema->create('sales_return_receipts', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('receipt_no', 30);
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->foreignId('warehouse_id', 'warehouses', 'id', 'RESTRICT');
            $t->date('received_date');
            $t->foreignId('received_by', 'users', 'id', 'SET NULL')->nullable();
            $t->string('package_condition', 30)->default('intact')->comment('intact, damaged_package, opened, missing_items');
            $t->string('notes', 500)->nullable();
            $audit($t);
            $t->unique('receipt_no', 'ux_sales_return_receipt_no');
            $t->index(['return_id'], 'ix_sales_return_receipt');
            $t->index(['warehouse_id', 'received_date'], 'ix_sales_return_receipt_wh');
        });

        $schema->create('sales_return_receipt_items', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('receipt_id', 'sales_return_receipts', 'id', 'RESTRICT');
            $t->foreignId('return_item_id', 'sales_return_items', 'id', 'RESTRICT');
            $qty($t, 'quantity');
            $t->string('batch_no', 60)->nullable();
            $t->text('serial_numbers')->nullable();
            $t->string('notes', 255)->nullable();
            $t->unique(['receipt_id', 'return_item_id'], 'ux_sales_return_receipt_item');
        });

        $schema->create('sales_return_inspections', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('inspection_no', 30);
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->foreignId('receipt_id', 'sales_return_receipts', 'id', 'RESTRICT');
            $t->unsignedBigInteger('active_key')->nullable()->comment('= receipt_id while not reversed: one inspection per receipt');
            $t->enum('status', ['draft', 'completed', 'reversed'])->default('draft');
            $t->foreignId('inspector_id', 'users', 'id', 'SET NULL')->nullable();
            $t->date('inspection_date');
            $t->foreignId('quarantine_location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable()->comment('Sellable / needs-repair / further-inspection goods');
            $t->foreignId('damaged_location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable()->comment('Damaged, missing parts, non-resellable');
            $t->foreignId('defective_location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable()->comment('Defective goods, kept apart');
            $t->text('notes')->nullable();
            $t->foreignId('inventory_entry_id', 'inventory_entries', 'id', 'RESTRICT')->nullable()->comment('Phase 7 customer-return document');
            $t->enum('restock_status', ['none', 'pending_approval', 'restocked', 'rejected'])->default('none');
            $t->foreignId('restock_adjustment_id', 'inventory_adjustments', 'id', 'RESTRICT')->nullable();
            $t->foreignId('restock_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('completed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->foreignId('reversed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('reversed_at')->nullable();
            $t->string('reversal_reason', 500)->nullable();
            $audit($t);
            $t->unique('inspection_no', 'ux_sales_return_insp_no');
            $t->unique('active_key', 'ux_sales_return_insp_active');
            $t->unique('inventory_entry_id', 'ux_sales_return_insp_entry');
            $t->unique('restock_adjustment_id', 'ux_sales_return_insp_restock');
            $t->index(['return_id'], 'ix_sales_return_insp');
        });

        $schema->create('sales_return_inspection_items', static function (Blueprint $t) use ($qty): void {
            $t->id();
            $t->foreignId('inspection_id', 'sales_return_inspections', 'id', 'RESTRICT');
            $t->foreignId('receipt_item_id', 'sales_return_receipt_items', 'id', 'RESTRICT');
            $t->foreignId('return_item_id', 'sales_return_items', 'id', 'RESTRICT');
            $t->enum('outcome', ['sellable', 'damaged', 'defective', 'missing_parts', 'needs_repair', 'further_inspection', 'non_resellable', 'rejected']);
            $qty($t, 'quantity');
            $t->text('serial_numbers')->nullable()->comment('Serial-tracked products: which returned serials have this outcome');
            $t->string('stock_state', 20)->nullable()->comment('sellable stock waits in quarantine until restocked; null = not taken into stock');
            $t->foreignId('location_id', 'warehouse_locations', 'id', 'RESTRICT')->nullable();
            $t->foreignId('entry_item_id', 'inventory_entry_items', 'id', 'RESTRICT')->nullable()->comment('Line of the customer-return stock document');
            $qty($t, 'restocked_quantity')->default('0.0000');
            $t->string('notes', 500)->nullable();
            $t->unique(['inspection_id', 'receipt_item_id', 'outcome'], 'ux_sales_return_insp_item');
            $t->index(['return_item_id'], 'ix_sales_return_insp_item');
        });

        $schema->create('sales_return_documents', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->string('owner_type', 20)->default('return')->comment('return, pickup, receipt, inspection');
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->enum('document_type', ['customer_images', 'inspection_images', 'courier_receipt', 'return_receipt', 'supporting']);
            $t->string('title', 150);
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['return_id', 'status'], 'ix_sales_return_doc');
        });

        $schema->create('sales_return_notes', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT');
            $t->text('note');
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['return_id', 'id'], 'ix_sales_return_note');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (self::TABLES as $t) {
            $schema->drop($t);
        }
    }
};
