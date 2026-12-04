<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 10B — refunds and credit / debit notes.
 *
 * Refunds reference the existing orders, order lines, invoices, invoice lines, returns and return lines; payments
 * reference the Phase 5 bank accounts and — for bank-paid refunds — exactly one Phase 5 bank transaction (unique),
 * so the bank ledger stays the only record of money leaving a bank account. Credit and debit notes ("adjustment
 * notes", note_type credit / debit) copy the original invoice snapshots and the invoice lines' stored tax rates, and
 * are numbered per GST registration, note type and financial year from their own series with an atomic counter.
 * Approvals use the shared approval engine. Money DECIMAL(15,2), quantities DECIMAL(18,4), rates DECIMAL(7,4).
 * No accounting entries, GST returns or settlement reconciliation (Phases 10C / 12 / 13).
 */
return new class extends Migration {
    private const TABLES = ['sales_adjustment_note_history', 'sales_adjustment_note_taxes', 'sales_adjustment_note_items', 'sales_adjustment_notes', 'sales_adjustment_note_series_counters',
        'sales_adjustment_note_series', 'sales_refund_documents', 'sales_refund_status_history', 'sales_refund_transactions', 'sales_refund_items', 'sales_refunds', 'sales_refund_methods'];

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

        $schema->create('sales_refund_methods', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->string('code', 30);
            $t->string('name', 100);
            $t->enum('kind', ['original', 'bank_transfer', 'upi', 'payment_gateway', 'marketplace', 'cash', 'other'])
                ->comment('bank_transfer / upi pay from a bank account (bank entry); gateway and marketplace refunds never create a bank entry; original is a request-only choice');
            $t->boolean('needs_bank_account')->default(false);
            $t->boolean('requires_reference')->default(true);
            $t->unsignedInteger('sort_order')->default(0);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
            $t->unique('code', 'ux_sales_refund_method_code');
        });

        $schema->create('sales_refunds', static function (Blueprint $t) use ($money, $audit): void {
            $t->id();
            $t->string('refund_no', 30);
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT')->nullable();
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT')->nullable();
            $t->unsignedBigInteger('credit_note_id')->nullable()->comment('Credit note this refund pays out (sales_adjustment_notes.id; no FK — the notes table references refunds)');
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $t->string('order_source', 20);
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT')->nullable();
            $t->enum('refund_type', ['return', 'cancellation', 'adjustment']);
            $t->enum('scope', ['full', 'partial'])->default('partial');
            $t->string('reason', 500);
            $t->date('request_date');
            $t->string('original_payment_method', 60)->nullable()->comment('As known for the order (UPI, card, COD, marketplace…)');
            $t->foreignId('requested_method_id', 'sales_refund_methods', 'id', 'RESTRICT');
            $t->text('notes')->nullable();
            $money($t, 'goods_amount')->default('0.00')->comment('Item value incl. tax');
            $money($t, 'taxable_amount')->default('0.00');
            $money($t, 'tax_amount')->default('0.00')->comment('Tax adjustment within the goods amount');
            $money($t, 'shipping_amount')->default('0.00');
            $money($t, 'total_amount');
            $money($t, 'confirmed_amount')->default('0.00')->comment('Sum of confirmed refund payments (net of reversals)');
            $t->enum('status', ['draft', 'requested', 'pending_approval', 'approved', 'rejected', 'processing', 'partially_refunded', 'refunded', 'failed', 'cancelled', 'reversed'])->default('draft');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('approved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->string('rejection_reason', 500)->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->string('idempotency_key', 64)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $audit($t);
            $t->unique('refund_no', 'ux_sales_refund_no');
            $t->unique('idempotency_key', 'ux_sales_refund_idem');
            $t->index(['order_id'], 'ix_sales_refund_order');
            $t->index(['return_id'], 'ix_sales_refund_return');
            $t->index(['status', 'request_date'], 'ix_sales_refund_status');
            $t->index(['platform_id', 'request_date'], 'ix_sales_refund_platform');
            $t->index(['gst_registration_id', 'request_date'], 'ix_sales_refund_gst');
            $t->index(['customer_id'], 'ix_sales_refund_customer');
            $t->index(['credit_note_id'], 'ix_sales_refund_cn');
        });

        $schema->create('sales_refund_items', static function (Blueprint $t) use ($money, $qty): void {
            $t->id();
            $t->foreignId('refund_id', 'sales_refunds', 'id', 'RESTRICT');
            $t->unsignedInteger('line_no');
            $t->enum('kind', ['returned_goods', 'cancelled_goods', 'price_adjustment', 'shipping']);
            $t->foreignId('order_item_id', 'sales_order_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('invoice_item_id', 'sales_invoice_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('return_item_id', 'sales_return_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT')->nullable();
            $t->string('description', 255);
            $qty($t, 'quantity')->default('0.0000');
            $money($t, 'taxable_amount')->default('0.00');
            $money($t, 'tax_amount')->default('0.00');
            $money($t, 'amount');
            $t->string('notes', 500)->nullable();
            $t->index(['order_item_id'], 'ix_sales_refund_item_oi');
            $t->index(['return_item_id'], 'ix_sales_refund_item_ri');
        });

        $schema->create('sales_refund_transactions', static function (Blueprint $t) use ($money, $audit): void {
            $t->id();
            $t->string('transaction_no', 30);
            $t->foreignId('refund_id', 'sales_refunds', 'id', 'RESTRICT');
            $t->foreignId('method_id', 'sales_refund_methods', 'id', 'RESTRICT');
            $t->string('method_kind', 20)->comment('Snapshot of the method kind');
            $money($t, 'amount');
            $t->date('transaction_date');
            $t->string('payment_provider', 100)->nullable();
            $t->string('reference', 100)->nullable()->comment('Refund transaction reference (UTR, RRN, ARN…)');
            $t->string('gateway_reference', 100)->nullable();
            $t->string('external_transaction_id', 100)->nullable()->comment('Marketplace / gateway refund id — unique per method');
            $t->foreignId('bank_account_id', 'bank_accounts', 'id', 'RESTRICT')->nullable();
            $t->foreignId('bank_transaction_id', 'bank_transactions', 'id', 'RESTRICT')->nullable()->comment('The Phase 5 bank withdrawal — one per refund payment');
            $t->enum('status', ['recorded', 'confirmed', 'failed', 'reversed'])->default('recorded')
                ->comment('recorded = entered, not yet confirmed; confirmed only after verification by an authorised user (and, for bank payments, a posted bank entry)');
            $t->string('failure_reason', 500)->nullable();
            $t->foreignId('confirmed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('confirmed_at')->nullable();
            $t->string('confirmation_note', 500)->nullable();
            $t->foreignId('reversed_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('reversed_at')->nullable();
            $t->string('reversal_reason', 500)->nullable();
            $audit($t);
            $t->unique('transaction_no', 'ux_sales_refund_txn_no');
            $t->unique('bank_transaction_id', 'ux_sales_refund_txn_bank');
            $t->unique(['method_id', 'external_transaction_id'], 'ux_sales_refund_txn_external');
            $t->index(['refund_id'], 'ix_sales_refund_txn_refund');
            $t->index(['status', 'transaction_date'], 'ix_sales_refund_txn_status');
            $t->index(['bank_account_id', 'transaction_date'], 'ix_sales_refund_txn_bank_acc');
        });

        $schema->create('sales_refund_status_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('refund_id', 'sales_refunds', 'id', 'RESTRICT');
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30);
            $t->string('note', 500)->nullable();
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['refund_id', 'id'], 'ix_sales_refund_hist');
        });

        $schema->create('sales_refund_documents', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('refund_id', 'sales_refunds', 'id', 'RESTRICT');
            $t->foreignId('transaction_id', 'sales_refund_transactions', 'id', 'RESTRICT')->nullable();
            $t->enum('document_type', ['payment_proof', 'gateway_report', 'marketplace_report', 'customer_request', 'supporting']);
            $t->string('title', 150);
            $t->string('stored_name', 100);
            $t->string('original_name', 255);
            $t->string('mime_type', 100);
            $t->unsignedBigInteger('size_bytes');
            $t->char('sha256', 64);
            $t->enum('status', ['active', 'archived'])->default('active');
            $t->foreignId('uploaded_by', 'users', 'id', 'SET NULL')->nullable();
            $t->timestamps();
            $t->index(['refund_id', 'status'], 'ix_sales_refund_doc');
        });

        $schema->create('sales_adjustment_note_series', static function (Blueprint $t) use ($audit): void {
            $t->id();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT');
            $t->enum('note_type', ['credit', 'debit']);
            $t->string('name', 100);
            $t->string('prefix', 20)->default('');
            $t->string('suffix', 10)->default('');
            $t->unsignedInteger('number_padding')->default(4);
            $t->enum('reset_policy', ['financial_year', 'never'])->default('financial_year');
            $t->unsignedInteger('start_number')->default(1);
            $t->boolean('is_default')->default(false);
            $t->enum('status', ['active', 'inactive'])->default('active');
            $audit($t);
            $t->index(['gst_registration_id', 'note_type', 'status'], 'ix_sales_note_series_gst');
        });

        $schema->create('sales_adjustment_note_series_counters', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('series_id', 'sales_adjustment_note_series', 'id', 'RESTRICT');
            $t->string('period', 10)->comment('Financial year (2026-27) or ALL');
            $t->unsignedInteger('last_number');
            $t->timestamps();
            $t->unique(['series_id', 'period'], 'ux_sales_note_series_counter');
        });

        $schema->create('sales_adjustment_notes', static function (Blueprint $t) use ($money, $audit): void {
            $t->id();
            $t->enum('note_type', ['credit', 'debit']);
            $t->foreignId('series_id', 'sales_adjustment_note_series', 'id', 'RESTRICT')->nullable();
            $t->foreignId('gst_registration_id', 'gst_registrations', 'id', 'RESTRICT');
            $t->foreignId('invoice_id', 'sales_invoices', 'id', 'RESTRICT');
            $t->foreignId('order_id', 'sales_orders', 'id', 'RESTRICT');
            $t->foreignId('return_id', 'sales_returns', 'id', 'RESTRICT')->nullable();
            $t->foreignId('refund_id', 'sales_refunds', 'id', 'RESTRICT')->nullable();
            $t->foreignId('customer_id', 'sales_customers', 'id', 'RESTRICT')->nullable();
            $t->foreignId('platform_id', 'ecommerce_platforms', 'id', 'RESTRICT')->nullable();
            $t->foreignId('seller_account_id', 'ecommerce_seller_accounts', 'id', 'RESTRICT')->nullable();
            $t->string('note_number', 16)->nullable()->comment('Given when posted');
            $t->unsignedInteger('sequence_no')->nullable();
            $t->string('financial_year', 7)->nullable();
            $t->date('note_date');
            $t->enum('reason_type', ['sales_return', 'quantity_adjustment', 'price_adjustment', 'discount_adjustment', 'tax_adjustment', 'invoice_cancellation', 'additional_charge', 'price_correction', 'other']);
            $t->string('reason', 500);
            $t->string('adjustment_reference', 60)->nullable()->comment('Debit notes: one active note per invoice and reference');
            $t->string('original_invoice_number', 16)->comment('Snapshot');
            $t->date('original_invoice_date');
            $t->text('supplier_snapshot');
            $t->text('customer_snapshot');
            $t->text('billing_snapshot')->nullable();
            $t->foreignId('place_of_supply_state_id', 'gst_states', 'id', 'RESTRICT')->nullable();
            $t->string('place_of_supply', 60)->nullable();
            $t->enum('supply_type', ['intra_state', 'inter_state', 'unknown'])->default('unknown');
            $t->string('currency', 3)->default('INR');
            $money($t, 'taxable_total')->default('0.00');
            $money($t, 'cgst_total')->default('0.00');
            $money($t, 'sgst_total')->default('0.00');
            $money($t, 'igst_total')->default('0.00');
            $money($t, 'cess_total')->default('0.00');
            $money($t, 'tax_total')->default('0.00');
            $money($t, 'other_amount')->default('0.00')->comment('Untaxed shipping / other charges, as on the invoice');
            $money($t, 'grand_total')->default('0.00');
            $t->enum('status', ['draft', 'pending_approval', 'approved', 'posted', 'cancelled'])->default('draft');
            $t->foreignId('approval_request_id', 'approval_requests', 'id', 'SET NULL')->nullable();
            $t->foreignId('approved_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->foreignId('posted_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('posted_at')->nullable();
            $t->foreignId('cancelled_by', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->string('pdf_stored_name', 100)->nullable();
            $t->char('pdf_sha256', 64)->nullable();
            $t->string('active_reference_key', 120)->nullable()->comment('Debit notes: invoice id + reference while not cancelled');
            $t->string('idempotency_key', 64)->nullable();
            $audit($t);
            $t->unique(['gst_registration_id', 'note_type', 'note_number'], 'ux_sales_note_number');
            $t->unique(['series_id', 'financial_year', 'sequence_no'], 'ux_sales_note_sequence');
            $t->unique('active_reference_key', 'ux_sales_note_active_ref');
            $t->unique('idempotency_key', 'ux_sales_note_idem');
            $t->index(['invoice_id', 'note_type', 'status'], 'ix_sales_note_invoice');
            $t->index(['note_type', 'status', 'note_date'], 'ix_sales_note_status');
            $t->index(['gst_registration_id', 'note_date'], 'ix_sales_note_gst');
        });

        $schema->create('sales_adjustment_note_items', static function (Blueprint $t) use ($money, $qty, $rate): void {
            $t->id();
            $t->foreignId('note_id', 'sales_adjustment_notes', 'id', 'RESTRICT');
            $t->unsignedInteger('line_no');
            $t->enum('line_kind', ['quantity', 'value', 'charge']);
            $t->foreignId('invoice_item_id', 'sales_invoice_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('return_item_id', 'sales_return_items', 'id', 'RESTRICT')->nullable();
            $t->foreignId('product_id', 'products', 'id', 'RESTRICT')->nullable();
            $t->string('sku', 100)->nullable();
            $t->string('description', 255);
            $t->string('hsn_code', 8)->nullable();
            $t->string('unit', 20)->nullable();
            $qty($t, 'quantity')->default('0.0000');
            $money($t, 'unit_price')->default('0.00');
            $money($t, 'taxable_value');
            $rate($t, 'tax_rate')->default('0.0000');
            $money($t, 'tax_amount')->default('0.00');
            $money($t, 'line_total');
            $t->index(['invoice_item_id'], 'ix_sales_note_item_ii');
        });

        $schema->create('sales_adjustment_note_taxes', static function (Blueprint $t) use ($money, $rate): void {
            $t->id();
            $t->foreignId('item_id', 'sales_adjustment_note_items', 'id', 'RESTRICT');
            $t->enum('tax_type', ['cgst', 'sgst', 'igst', 'cess']);
            $rate($t, 'rate');
            $money($t, 'taxable_value');
            $money($t, 'amount');
            $t->unique(['item_id', 'tax_type'], 'ux_sales_note_item_tax');
        });

        $schema->create('sales_adjustment_note_history', static function (Blueprint $t): void {
            $t->id();
            $t->foreignId('note_id', 'sales_adjustment_notes', 'id', 'RESTRICT');
            $t->string('event', 30);
            $t->string('from_status', 30)->nullable();
            $t->string('to_status', 30)->nullable();
            $t->string('description', 500);
            $t->foreignId('user_id', 'users', 'id', 'SET NULL')->nullable();
            $t->dateTime('created_at');
            $t->index(['note_id', 'id'], 'ix_sales_note_hist');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        foreach (self::TABLES as $t) {
            $schema->drop($t);
        }
    }
};
