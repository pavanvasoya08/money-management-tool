<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Migration;
use App\Core\Schema\Blueprint;
use App\Core\Schema\Schema;

/**
 * Phase 9C: indexes for date-based sales analytics (platform / GSTIN / warehouse by order date, invoices by GSTIN
 * and date, dispatches by status and date, the dispatch → stock-document line link used for cost of goods).
 */
return new class extends Migration {
    public function up(Schema $schema, Database $db): void
    {
        $schema->table('sales_orders', static function (Blueprint $t): void {
            $t->index(['platform_id', 'order_date'], 'ix_sales_order_platform_date');
            $t->index(['gst_registration_id', 'order_date'], 'ix_sales_order_gst_date');
            $t->index(['warehouse_id', 'order_date'], 'ix_sales_order_wh_date');
        });
        $schema->table('sales_invoices', static function (Blueprint $t): void {
            $t->index(['gst_registration_id', 'invoice_date'], 'ix_sales_invoice_gst_date');
        });
        $schema->table('sales_dispatches', static function (Blueprint $t): void {
            $t->index(['status', 'dispatch_date'], 'ix_sales_dispatch_status_date');
        });
        $schema->table('sales_dispatch_items', static function (Blueprint $t): void {
            $t->index(['entry_item_id'], 'ix_sales_dispatch_item_entry');
        });
        $schema->table('inventory_stock_movements', static function (Blueprint $t): void {
            $t->index(['source_type', 'source_line_id'], 'ix_inv_movements_source_line');
        });
    }

    public function down(Schema $schema, Database $db): void
    {
        $schema->dropColumns('inventory_stock_movements', [], [], ['ix_inv_movements_source_line']);
        $schema->dropColumns('sales_dispatch_items', [], [], ['ix_sales_dispatch_item_entry']);
        $schema->dropColumns('sales_dispatches', [], [], ['ix_sales_dispatch_status_date']);
        $schema->dropColumns('sales_invoices', [], [], ['ix_sales_invoice_gst_date']);
        $schema->dropColumns('sales_orders', [], [], ['ix_sales_order_platform_date', 'ix_sales_order_gst_date', 'ix_sales_order_wh_date']);
    }
};
