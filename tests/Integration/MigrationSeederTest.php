<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\App;
use App\Core\Migrator;
use App\Core\Schema\Schema;
use Database\Seeders\DatabaseSeeder;
use Tests\TestCase;

final class MigrationSeederTest extends TestCase
{
    public function setUp(): void
    {
        $this->freshDatabase();
    }

    public function testAllTablesExist(): void
    {
        $schema = new Schema(App::db());
        foreach (['users', 'roles', 'permissions', 'user_roles', 'role_permissions', 'user_permission_overrides', 'login_attempts', 'password_reset_tokens', 'activity_logs', 'system_settings', 'remember_tokens', 'migrations',
            'modules', 'role_data_scopes', 'user_data_scope_overrides', 'module_fields', 'role_field_permissions', 'user_field_overrides', 'user_resource_assignments',
            'approval_workflows', 'approval_workflow_steps', 'approval_requests', 'approval_actions', 'permission_templates', 'permission_template_items',
            'permission_template_scopes', 'user_sessions', 'access_requests', 'products', 'product_variants', 'product_sku_registry', 'product_prices',
            'product_tax_configs', 'suppliers', 'supplier_bank_details', 'product_supplier_mappings', 'product_history', 'supplier_history',
            'ecommerce_platform_categories', 'ecommerce_platforms', 'ecommerce_platform_capabilities', 'ecommerce_platform_settings', 'ecommerce_platform_gst_mappings',
            'ecommerce_platform_business_mappings', 'ecommerce_platform_partner_mappings', 'ecommerce_platform_warehouse_mappings', 'ecommerce_platform_documents',
            'ecommerce_platform_notes', 'ecommerce_platform_history',
            'ecommerce_seller_accounts', 'ecommerce_seller_account_gst_mappings', 'ecommerce_seller_account_business_mappings', 'ecommerce_seller_account_partner_mappings',
            'ecommerce_seller_account_warehouse_mappings', 'ecommerce_seller_account_settings', 'ecommerce_seller_account_credentials', 'ecommerce_seller_account_documents',
            'ecommerce_seller_account_user_assignments', 'ecommerce_seller_account_history',
            'sales_customers', 'sales_customer_addresses', 'sales_orders', 'sales_order_items', 'sales_order_item_taxes', 'sales_order_status_history', 'sales_order_imports',
            'sales_order_import_items', 'sales_order_import_errors', 'sales_order_documents', 'sales_order_notes', 'sales_order_warehouse_allocations', 'sales_order_activity_history',
            'sales_invoice_series', 'sales_invoice_series_counters', 'sales_invoice_series_history', 'sales_invoice_templates', 'sales_invoices', 'sales_invoice_items', 'sales_invoice_item_taxes',
            'sales_invoice_documents', 'sales_invoice_history', 'sales_picking_tasks', 'sales_picking_items', 'sales_packing_records', 'sales_packing_items', 'sales_shipping_providers',
            'sales_dispatches', 'sales_dispatch_packages', 'sales_dispatch_items', 'sales_shipments', 'sales_shipment_tracking_history', 'sales_fulfillment_history', 'sales_fulfillment_documents',
            'sales_report_saved_filters', 'sales_report_schedules', 'sales_report_schedule_recipients', 'sales_report_execution_logs', 'sales_data_reconciliation_logs',
            'sales_return_reasons', 'sales_returns', 'sales_return_items', 'sales_return_status_history', 'sales_return_pickups', 'sales_return_receipts', 'sales_return_receipt_items',
            'sales_return_inspections', 'sales_return_inspection_items', 'sales_return_documents', 'sales_return_notes',
            'sales_refund_methods', 'sales_refunds', 'sales_refund_items', 'sales_refund_transactions', 'sales_refund_status_history', 'sales_refund_documents', 'sales_adjustment_note_series',
            'sales_adjustment_note_series_counters', 'sales_adjustment_notes', 'sales_adjustment_note_items', 'sales_adjustment_note_taxes', 'sales_adjustment_note_history'] as $t) {
            $this->assertTrue($schema->hasTable($t), "missing table {$t}");
        }
    }

    public function testSeedersCreateRolesPermissionsSettingsButNoUsers(): void
    {
        $db = App::db();
        $this->assertSame(5, (int) $db->scalar('SELECT COUNT(*) FROM roles'));
        $this->assertSame(['accountant', 'manager', 'partner', 'super-admin', 'viewer'], array_column($db->select('SELECT slug FROM roles ORDER BY slug'), 'slug'));
        $this->assertSame(1, (int) $db->scalar('SELECT COUNT(*) FROM roles WHERE is_super_admin = 1'));
        $modules = count((array) \App\Core\Config::get('modules'));
        $actions = array_sum(array_map(static fn (array $m): int => count($m['actions']), (array) \App\Core\Config::get('modules')));
        $this->assertSame(35, $modules); // + Refunds, Credit & Debit Notes, − the Refunds placeholder (Phase 10B); + Sales returns (Phase 10A); + Sales analytics (Phase 9C); + Sales invoices, fulfillment and dispatch (Phase 9B); Phase 3 added withdrawals, adjustments, ledger, profit sharing, partner reports; + Help & User Guide; + Seller Accounts (Phase 8B); + Marketplace Integrations (Phase 8C)
        $this->assertSame($modules, (int) $db->scalar('SELECT COUNT(*) FROM modules'));
        $this->assertSame($actions, (int) $db->scalar('SELECT COUNT(*) FROM permissions'));
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM permissions WHERE module_id IS NULL'), 'every permission belongs to a module');
        // Every definition is seeded, plus the one-time markers of Phase 4 (Partner GST scope), Phase 5 (bank role defaults), Phase 6 (product role defaults), Phase 7 (inventory defaults), Phase 8A (e-commerce defaults), Phase 8B (seller account defaults), Phase 8C (integration defaults), Phase 9A (sales order defaults) and Phase 9B (invoice, fulfillment and dispatch defaults).
        $this->assertSame(count(\App\Services\SettingsService::definitions()) + 13, (int) $db->scalar('SELECT COUNT(*) FROM system_settings'));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'bank_role_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'gst_partner_scope_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'product_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'inventory_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'ecommerce_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'seller_accounts_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'integrations_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'sales_analytics_defaults_released'"));
        $this->assertSame('1', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'sales_returns_defaults_released'"));
        $this->assertSame(9, (int) $db->scalar('SELECT COUNT(*) FROM sales_return_reasons'));
        $this->assertSame(6, (int) $db->scalar('SELECT COUNT(*) FROM sales_refund_methods'));
        $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM modules WHERE module_key = 'returns_refunds'"), 'the Phase 10 placeholder is not created on new installs');
        $this->assertSame('sales_refunds', (string) $db->scalar("SELECT m.module_key FROM approval_workflows w JOIN modules m ON m.id = w.module_id WHERE w.workflow_key = 'sales_refund'"));
        $this->assertSame('sales_returns', (string) $db->scalar("SELECT m.module_key FROM approval_workflows w JOIN modules m ON m.id = w.module_id WHERE w.workflow_key = 'sales_return'"));
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_seller_accounts'), 'no seller accounts are seeded');
        $this->assertSame(7, (int) $db->scalar('SELECT COUNT(*) FROM ecommerce_platform_categories'), 'editable platform categories seeded');
        $this->assertSame(58, (int) $db->scalar('SELECT COUNT(*) FROM approval_workflows WHERE is_active = 0'), 'workflow types seeded inactive'); // + refund, credit note, debit note (Phase 10B) + return restock (Phase 10A) + seller account activation (Phase 8B) + 4 sales order workflows (Phase 9A) + 10 invoice/dispatch workflows (Phase 9B)
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM approval_requests'), 'no fake transactions');
        foreach (['partners', 'partner_capital_transactions', 'profit_sharing_arrangements', 'profit_sharing_allocations', 'partner_documents', 'accounting_posting_queue', 'gst_registrations', 'gst_registration_partner_mappings', 'gst_registration_documents', 'gst_registration_links', 'bank_accounts', 'bank_transactions', 'bank_transfers', 'bank_statement_rows', 'bank_reconciliation_matches',
            'products', 'product_variants', 'product_categories', 'product_brands', 'product_prices', 'product_tax_configs', 'gst_hsn_sac_codes', 'product_attribute_values',
            'suppliers', 'supplier_bank_details', 'product_supplier_mappings', 'supplier_bank_transaction_links',
            'warehouses', 'warehouse_locations', 'inventory_entries', 'inventory_stock_items', 'inventory_stock_movements', 'inventory_stock_balances', 'inventory_cost_layers', 'inventory_batches', 'inventory_serial_numbers', 'inventory_transfers', 'inventory_adjustments', 'inventory_reservations', 'product_inventory_settings',
            'ecommerce_platforms', 'ecommerce_platform_capabilities', 'ecommerce_platform_gst_mappings', 'ecommerce_platform_warehouse_mappings', 'ecommerce_platform_documents', 'ecommerce_platform_history',
            'ecommerce_seller_accounts', 'ecommerce_seller_account_credentials', 'ecommerce_seller_account_user_assignments', 'ecommerce_seller_account_history',
            'ecommerce_integrations', 'ecommerce_api_connections', 'ecommerce_sync_jobs', 'ecommerce_sync_logs', 'ecommerce_marketplace_listings', 'ecommerce_product_mappings',
            'ecommerce_inventory_sync_records', 'ecommerce_order_imports', 'ecommerce_webhook_events', 'ecommerce_integration_errors'] as $table) {
            $this->assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM {$table}"), "no example business data in {$table}");
        }
        $this->assertSame(0, (int) $db->scalar('SELECT COUNT(*) FROM users'), 'no hardcoded user accounts');
        // Phase 1 permission slugs are preserved
        foreach (['dashboard.view', 'users.view', 'users.create', 'users.edit', 'users.change_status', 'users.assign_roles', 'users.reset_password', 'users.view_login_history', 'activity_logs.view', 'settings.view', 'settings.edit'] as $slug) {
            $this->assertTrue((bool) $db->scalar('SELECT 1 FROM permissions WHERE slug = ?', [$slug]), $slug);
        }
    }

    public function testSeedersAreIdempotentAndPreserveAdminChanges(): void
    {
        $db = App::db();
        $db->update('system_settings', ['value' => '7'], ['setting_key' => 'login_max_attempts']);
        $grants = (int) $db->scalar('SELECT COUNT(*) FROM role_permissions');
        $perms = (int) $db->scalar('SELECT COUNT(*) FROM permissions');
        // An administrator removes a default grant; re-seeding must not bring it back.
        $managerId = $db->scalar("SELECT id FROM roles WHERE slug = 'manager'");
        $pid = $db->scalar("SELECT id FROM permissions WHERE slug = 'users.view_all'");
        $db->delete('role_permissions', ['role_id' => $managerId, 'permission_id' => $pid]);
        $db->update('modules', ['is_active' => 0], ['module_key' => 'inventory']);
        $legacy = $db->insert('modules', ['module_key' => 'returns_refunds', 'name' => 'Refunds & Credit Notes', 'phase' => 10, 'is_active' => 1, 'sort_order' => 999, 'created_at' => now(), 'updated_at' => now()]);
        $db->insert('permissions', ['module' => 'returns_refunds', 'action' => 'view', 'slug' => 'returns_refunds.view', 'name' => 'Legacy', 'module_id' => $legacy, 'is_active' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $perms++;
        (new DatabaseSeeder($db))->run();
        (new DatabaseSeeder($db))->run();
        $this->assertSame(5, (int) $db->scalar('SELECT COUNT(*) FROM roles'));
        $this->assertSame($perms, (int) $db->scalar('SELECT COUNT(*) FROM permissions'));
        $this->assertSame($grants - 1, (int) $db->scalar('SELECT COUNT(*) FROM role_permissions'), 'removed grant stays removed');
        $this->assertSame(0, (int) $db->scalar("SELECT is_active FROM modules WHERE module_key = 'inventory'"), 'disabled module stays disabled');
        $this->assertSame([0, 0], [(int) $db->scalar("SELECT is_active FROM modules WHERE module_key = 'returns_refunds'"), (int) $db->scalar("SELECT is_active FROM permissions WHERE slug = 'returns_refunds.view'")],
            'an existing placeholder module is switched off, not deleted');
        $this->assertSame(14, (int) $db->scalar('SELECT COUNT(*) FROM permission_templates')); // + refund officer (Phase 10B); + returns inspector (Phase 10A); + sales analyst, product sales viewer (Phase 9C) + sales operator (Phase 9A) + warehouse operator, billing clerk (Phase 9B)
        $this->assertSame('7', (string) $db->scalar("SELECT value FROM system_settings WHERE setting_key = 'login_max_attempts'"));
    }

    public function testRollbackAndRemigrate(): void
    {
        $migrator = new Migrator(App::db(), App::basePath('database/migrations'));
        $count = count($migrator->files());
        $rolled = $migrator->rollback(1);
        $this->assertSame($count, count($rolled));
        $this->assertFalse((new Schema(App::db()))->hasTable('users'));
        $this->assertSame($count, count($migrator->migrate()));
        $this->assertSame([], $migrator->migrate());
    }
}
