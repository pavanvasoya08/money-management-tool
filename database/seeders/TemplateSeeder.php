<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Core\Config;
use App\Core\Seeder;

/** Starter permission templates (inserted once; freely editable afterwards). */
final class TemplateSeeder extends Seeder
{
    /** Phase 7 actions of the Inventory Manager template (also re-applied once to existing installs by InventorySeeder). */
    public const INVENTORY_MANAGER = [
        'dashboard.view', 'inventory.view_dashboard', 'inventory.view', 'inventory.view_assigned', 'inventory.view_stock_ledger', 'inventory.view_stock_cost',
        'inventory.manage_locations', 'inventory.manage_stock_inward', 'inventory.manage_stock_outward', 'inventory.manage_stock_transfers', 'inventory.approve_stock_transfers',
        'inventory.receive_stock_transfers', 'inventory.manage_stock_adjustments', 'inventory.approve_stock_adjustments', 'inventory.manage_batches', 'inventory.manage_serial_numbers',
        'inventory.manage_reservations', 'inventory.release_reservations', 'inventory.manage_reorder_settings', 'inventory.manage_documents', 'inventory.download_documents',
        'inventory.view_history', 'inventory.export', 'inventory.print',
        'products.view', 'products.view_all', 'suppliers.view', 'suppliers.view_all', 'purchases.view', 'purchases.view_assigned', 'purchases.create',
    ];

    public function run(): void
    {
        $modules = array_keys((array) Config::get('modules', []));
        $readOnly = [];
        foreach ((array) Config::get('modules', []) as $key => $def) {
            if (!empty($def['super_admin_only'])) {
                continue;
            }
            foreach (['view', 'view_all', 'export'] as $a) {
                if (isset($def['actions'][$a])) {
                    $readOnly[] = "{$key}.{$a}";
                }
            }
        }
        unset($modules);

        $templates = [
            'standard-accountant' => ['Standard Accountant', 'Day-to-day bookkeeping on assigned records.', [
                'dashboard.view', 'expenses.view', 'expenses.view_assigned', 'expenses.create', 'expenses.edit', 'expenses.export',
                'purchases.view', 'purchases.view_assigned', 'purchases.create', 'accounting.view', 'accounting.view_assigned', 'accounting.create',
                'gst_reports.view', 'gst_reports.view_assigned', 'gst_reports.export',
            ]],
            'senior-accountant' => ['Senior Accountant', 'Full accounting access including approvals.', [
                'dashboard.view', 'expenses.view', 'expenses.view_all', 'expenses.create', 'expenses.edit', 'expenses.approve', 'expenses.reject', 'expenses.export',
                'purchases.view', 'purchases.view_all', 'purchases.create', 'purchases.edit', 'purchases.approve', 'purchases.reject',
                'accounting.view', 'accounting.view_all', 'accounting.create', 'accounting.edit', 'accounting.approve', 'accounting.reject', 'accounting.export',
                'gst_reports.view', 'gst_reports.view_all', 'gst_reports.export', 'financial_reports.view', 'financial_reports.view_all', 'financial_reports.export',
            ]],
            'inventory-manager' => ['Inventory Manager', 'Runs assigned warehouses: stock in and out, transfers, counts, batches, serials and reservations, with approval rights for transfers and adjustments.', self::INVENTORY_MANAGER],
            'stock-operator' => ['Stock Operator', 'Records stock inward, outward and transfer requests for assigned warehouses; cannot approve, adjust or see costs.', [
                'dashboard.view', 'inventory.view_dashboard', 'inventory.view', 'inventory.view_assigned', 'inventory.manage_stock_inward', 'inventory.manage_stock_outward',
                'inventory.manage_stock_transfers', 'inventory.receive_stock_transfers', 'inventory.manage_batches', 'inventory.manage_serial_numbers', 'inventory.download_documents',
                'products.view', 'products.view_all',
            ]],
            'sales-manager' => ['Sales Manager', 'Orders, returns and settlements for assigned seller accounts.', [
                'dashboard.view', 'sales_orders.view_dashboard', 'sales_orders.view', 'sales_orders.view_assigned', 'sales_orders.create', 'sales_orders.edit_draft',
                'sales_orders.edit_confirmed', 'sales_orders.confirm', 'sales_orders.manage_status', 'sales_orders.hold', 'sales_orders.release_hold', 'sales_orders.cancel',
                'sales_orders.approve_cancellation', 'sales_orders.approve_orders', 'sales_orders.manage_customers', 'sales_orders.view_customer_details',
                'sales_orders.view_customer_sensitive_fields', 'sales_orders.manage_order_items', 'sales_orders.manage_discounts', 'sales_orders.manage_warehouse_allocation',
                'sales_orders.reserve_stock', 'sales_orders.release_reservation', 'sales_orders.import_marketplace_orders', 'sales_orders.retry_import',
                'sales_orders.view_import_errors', 'sales_orders.manage_documents', 'sales_orders.export', 'sales_orders.view_history',
                'sales_refunds.view_dashboard', 'sales_refunds.view', 'sales_refunds.view_assigned', 'sales_refunds.create', 'sales_refunds.edit_draft', 'sales_refunds.approve',
                'sales_refunds.reject', 'sales_refunds.cancel', 'sales_refunds.manage_documents', 'sales_refunds.view_reports', 'sales_refunds.export_csv', 'sales_refunds.view_history',
                'sales_adjustment_notes.view', 'sales_adjustment_notes.view_assigned', 'sales_adjustment_notes.create_credit', 'sales_adjustment_notes.edit_draft',
                'sales_adjustment_notes.download_pdf', 'sales_adjustment_notes.view_history',
                'sales_returns.view_dashboard', 'sales_returns.view', 'sales_returns.view_assigned', 'sales_returns.create', 'sales_returns.edit_draft', 'sales_returns.approve',
                'sales_returns.reject', 'sales_returns.cancel', 'sales_returns.manage_pickup', 'sales_returns.complete', 'sales_returns.add_notes', 'sales_returns.manage_documents',
                'sales_returns.view_values', 'sales_returns.view_reports', 'sales_returns.export_csv', 'sales_returns.view_history',
                'platforms.view', 'platforms.view_assigned', 'settlements.view', 'settlements.view_assigned',
            ]],
            'refund-officer' => ['Refund Officer', 'Records refund payments and confirms them against bank or provider evidence; cannot approve refund requests.', [
                'dashboard.view', 'sales_orders.view', 'sales_orders.view_all', 'sales_invoices.view', 'sales_invoices.view_all', 'sales_invoices.download_pdf',
                'sales_returns.view', 'sales_returns.view_all', 'sales_returns.view_values',
                'sales_refunds.view_dashboard', 'sales_refunds.view', 'sales_refunds.view_all', 'sales_refunds.record_payment', 'sales_refunds.confirm_payment',
                'sales_refunds.mark_failed', 'sales_refunds.manage_documents', 'sales_refunds.view_bank_details', 'sales_refunds.view_reports', 'sales_refunds.export_csv',
                'sales_refunds.export_excel', 'sales_refunds.view_history',
                'sales_adjustment_notes.view', 'sales_adjustment_notes.view_all', 'sales_adjustment_notes.download_pdf', 'sales_adjustment_notes.view_history',
                'bank_accounts.view', 'bank_accounts.view_all', 'bank_accounts.create_withdrawal',
            ]],
            'sales-operator' => ['Sales Operator', 'Creates and edits draft orders and customers; cannot approve, override prices or tax, or approve cancellations.', [
                'dashboard.view', 'sales_orders.view_dashboard', 'sales_orders.view', 'sales_orders.view_own', 'sales_orders.create', 'sales_orders.edit_draft',
                'sales_orders.manage_customers', 'sales_orders.view_customer_details', 'sales_orders.view_customer_sensitive_fields', 'sales_orders.manage_order_items',
                'sales_orders.manage_warehouse_allocation', 'sales_orders.cancel', 'sales_orders.manage_documents', 'sales_orders.view_history',
            ]],
            'warehouse-operator' => ['Warehouse Operator', 'Picks, packs and updates shipment tracking for assigned warehouses; cannot create dispatches, deduct stock or approve.', [
                'dashboard.view', 'sales_fulfillment.view', 'sales_fulfillment.view_assigned', 'sales_fulfillment.confirm_picking', 'sales_fulfillment.manage_packing',
                'sales_fulfillment.confirm_packing', 'sales_dispatch.view', 'sales_dispatch.view_assigned', 'sales_dispatch.update_tracking', 'sales_dispatch.confirm_delivery',
            ]],
            'billing-clerk' => ['Billing Clerk', 'Prepares draft invoices from orders of assigned GST registrations and prints posted invoices; cannot approve, post, cancel or change numbering.', [
                'dashboard.view', 'sales_invoices.view_dashboard', 'sales_invoices.view', 'sales_invoices.view_assigned', 'sales_invoices.create', 'sales_invoices.edit_draft',
                'sales_invoices.download_pdf', 'sales_invoices.view_history', 'sales_orders.view', 'sales_orders.view_all',
            ]],
            'sales-analyst' => ['Sales Analyst', 'Sales dashboards and reports for all orders with values and tax, exports and saved filters; no customer names, costs or margins.', [
                'dashboard.view', 'sales_analytics.view', 'sales_analytics.view_all', 'sales_analytics.view_dashboard', 'sales_analytics.view_reports', 'sales_analytics.view_sales_values',
                'sales_analytics.view_tax_values', 'sales_analytics.view_product_analytics', 'sales_analytics.view_platform_analytics', 'sales_analytics.view_seller_analytics',
                'sales_analytics.export_csv', 'sales_analytics.export_excel', 'sales_analytics.export_pdf', 'sales_analytics.print', 'sales_analytics.manage_saved_reports',
            ]],
            'product-sales-viewer' => ['Product Sales Viewer', 'Product, category and brand quantities sold (ordered, invoiced, cancelled) without any amounts — e.g. for inventory managers.', [
                'dashboard.view', 'sales_analytics.view', 'sales_analytics.view_all', 'sales_analytics.view_reports', 'sales_analytics.view_product_analytics', 'sales_analytics.print',
            ]],
            'returns-inspector' => ['Returns Receiving & Inspection', 'Receives and inspects returned goods in assigned warehouses (posts the customer-return stock document); no approvals, values or restocking.', [
                'dashboard.view', 'sales_returns.view', 'sales_returns.view_assigned', 'sales_returns.view_dashboard', 'sales_returns.manage_pickup', 'sales_returns.receive',
                'sales_returns.inspect', 'sales_returns.manage_documents', 'sales_returns.add_notes', 'sales_returns.view_history',
            ]],
            'partner-limited' => ['Partner Limited Access', 'A partner\'s own profile, capital and reports.', [
                'dashboard.view', 'partners.view', 'partners.view_own', 'capital_contributions.view', 'capital_contributions.view_own',
                'financial_reports.view', 'financial_reports.view_assigned',
            ]],
            'read-only-auditor' => ['Read-Only Auditor', 'View and export everything; change nothing.', array_merge($readOnly, ['activity_logs.view', 'activity_logs.export'])],
        ];

        $now = now();
        foreach ($templates as $slug => [$name, $description, $permissions]) {
            if ($this->db->scalar('SELECT 1 FROM permission_templates WHERE slug = ?', [$slug])) {
                continue;
            }
            $id = $this->db->insert('permission_templates', ['name' => $name, 'slug' => $slug, 'description' => $description, 'created_at' => $now, 'updated_at' => $now]);
            foreach (array_unique($permissions) as $p) {
                $pid = $this->db->scalar('SELECT id FROM permissions WHERE slug = ?', [$p]);
                if ($pid !== null) {
                    $this->db->insert('permission_template_items', ['template_id' => $id, 'permission_id' => $pid]);
                }
            }
        }
    }
}
