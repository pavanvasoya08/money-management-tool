<?php

declare(strict_types=1);

/*
 * Initial roles and their DEFAULT grants.
 * The module/action catalogue itself lives in config/modules.php.
 *
 * Defaults are applied only when a role is first created, or when a
 * permission is introduced for the first time (e.g. by an upgrade). Grants
 * an administrator removed later are never re-added by re-seeding.
 */
return [
    /*
     * Initial roles. Super Admin bypasses all checks (no grants needed).
     * Grants are a minimal starting point — no role gets every module by default.
     * Phase 2 makes roles and grants fully editable and allows unlimited custom roles.
     */
    'roles' => [
        'super-admin' => [
            'name' => 'Super Admin',
            'description' => 'Unrestricted access to the entire system. Can only be granted by another Super Admin.',
            'is_super_admin' => true,
            'grants' => [],
        ],
        'partner' => [
            'name' => 'Partner',
            'description' => 'Business partner. Sees only their own linked partner profile, capital and documents.',
            'is_super_admin' => false,
            'grants' => [
                'dashboard.view',
                // Phase 3: a partner sees only the partner profile linked to their login, and its capital.
                'partners.view', 'partners.view_own', 'partners.view_financial_summary', 'partners.view_documents',
                'capital_contributions.view', 'capital_contributions.view_own',
                'capital_withdrawals.view', 'capital_withdrawals.view_own',
                'capital_ledger.view', 'capital_ledger.view_own',
                // Phase 4: GST registrations mapped to the partner's own record (read-only).
                'gst_registrations.view', 'gst_registrations.view_own', 'gst_registrations.download_documents',
                // Phase 5: bank accounts mapped to the partner's own record (read-only).
                'bank_accounts.view', 'bank_accounts.view_assigned', 'bank_accounts.view_own',
                'financial_reports.view', 'financial_reports.view_assigned',
            ],
        ],
        'accountant' => [
            'name' => 'Accountant',
            'description' => 'Accounting staff. Sees assigned expenses and authorised accounting records.',
            'is_super_admin' => false,
            'grants' => [
                'dashboard.view',
                // Phase 9A: order values and tax breakdowns, read-only; customer contact details stay hidden.
                'sales_orders.view_dashboard', 'sales_orders.view', 'sales_orders.view_all', 'sales_orders.view_customer_details', 'sales_orders.export', 'sales_orders.view_history',
                // Phase 9B: all invoices read-only with PDFs; dispatch costs read-only. Cannot create, post, cancel or reverse.
                'sales_invoices.view_dashboard', 'sales_invoices.view', 'sales_invoices.view_all', 'sales_invoices.download_pdf', 'sales_invoices.export', 'sales_invoices.view_history',
                'sales_dispatch.view', 'sales_dispatch.view_all', 'sales_dispatch.export',
                'sales_analytics.view', 'sales_analytics.view_all', 'sales_analytics.view_dashboard', 'sales_analytics.view_reports', 'sales_analytics.view_sales_values',
                'sales_analytics.view_tax_values', 'sales_analytics.view_product_analytics', 'sales_analytics.view_platform_analytics', 'sales_analytics.view_seller_analytics',
                'sales_analytics.view_profitability', 'sales_analytics.view_cost_data', 'sales_analytics.view_estimated_margins', 'sales_analytics.export_csv',
                'sales_analytics.export_excel', 'sales_analytics.export_pdf', 'sales_analytics.print', 'sales_analytics.manage_saved_reports', 'sales_analytics.view_reconciliation',
                'sales_analytics.view_history',
                'sales_returns.view', 'sales_returns.view_all', 'sales_returns.view_dashboard', 'sales_returns.view_values', 'sales_returns.view_reports',
                'sales_returns.export_csv', 'sales_returns.export_excel', 'sales_returns.view_history',
                // Phase 10B: all refunds and notes; records and confirms refund payments; issues credit / debit notes. Cannot approve.
                'sales_refunds.view', 'sales_refunds.view_all', 'sales_refunds.view_dashboard', 'sales_refunds.record_payment', 'sales_refunds.confirm_payment',
                'sales_refunds.mark_failed', 'sales_refunds.manage_documents', 'sales_refunds.view_bank_details', 'sales_refunds.view_reports', 'sales_refunds.export_csv',
                'sales_refunds.export_excel', 'sales_refunds.view_history',
                'sales_adjustment_notes.view', 'sales_adjustment_notes.view_all', 'sales_adjustment_notes.create_credit', 'sales_adjustment_notes.create_debit',
                'sales_adjustment_notes.edit_draft', 'sales_adjustment_notes.download_pdf', 'sales_adjustment_notes.view_history',
                'expenses.view', 'expenses.view_assigned', 'expenses.create', 'expenses.edit', 'expenses.export',
                'purchases.view', 'purchases.view_assigned', 'purchases.create',
                'accounting.view', 'accounting.view_assigned', 'accounting.create', 'accounting.export',
                'gst_reports.view', 'gst_reports.view_assigned', 'gst_reports.export',
                // Phase 3: assigned partners' capital (read + record drafts); cannot change partner profiles.
                'partners.view', 'partners.view_assigned', 'partners.view_financial_summary',
                'capital_contributions.view', 'capital_contributions.view_assigned', 'capital_contributions.create', 'capital_contributions.edit',
                'capital_withdrawals.view', 'capital_withdrawals.view_assigned', 'capital_withdrawals.create', 'capital_withdrawals.edit',
                'capital_ledger.view', 'capital_ledger.view_assigned', 'capital_ledger.export',
                'partner_reports.view', 'partner_reports.export',
                // Phase 4: assigned GST registrations, read-only, with documents and export.
                'gst_registrations.view', 'gst_registrations.view_assigned', 'gst_registrations.download_documents', 'gst_registrations.view_history', 'gst_registrations.export', 'gst_registrations.print',
                // Phase 5: assigned bank accounts — record transactions, statements and reconciliation; cannot approve, reverse or see full account numbers.
                'bank_accounts.view_dashboard', 'bank_accounts.view', 'bank_accounts.view_assigned', 'bank_accounts.manage_transactions', 'bank_accounts.create_deposit',
                'bank_accounts.create_withdrawal', 'bank_accounts.manage_statements', 'bank_accounts.import_statements', 'bank_accounts.manage_reconciliation',
                'bank_accounts.download_documents', 'bank_accounts.view_history', 'bank_accounts.export', 'bank_accounts.print',
                // Phase 6: product catalogue read-only; assigned suppliers read-only (prices, GST and mappings are managed by others).
                'products.view_dashboard', 'products.view', 'products.view_all', 'products.download_documents', 'products.view_history', 'products.export', 'products.print',
                'suppliers.view_dashboard', 'suppliers.view', 'suppliers.view_assigned', 'suppliers.download_documents', 'suppliers.view_history', 'suppliers.export', 'suppliers.print',
                // Phase 7: stock and valuation read-only; moves no stock.
                'inventory.view_dashboard', 'inventory.view', 'inventory.view_all', 'inventory.view_stock_cost', 'inventory.view_stock_ledger', 'inventory.download_documents',
                'inventory.view_history', 'inventory.export', 'inventory.print',
                // Phase 8A: e-commerce platform master read-only (no internal notes field, no partner mappings).
                'platforms.view_dashboard', 'platforms.view', 'platforms.view_all', 'platforms.download_documents', 'platforms.view_history', 'platforms.export', 'platforms.print',
                // Phase 8B: seller accounts read-only. No credentials (not even masked), no partner mappings.
                'ecommerce_seller_accounts.view_dashboard', 'ecommerce_seller_accounts.view', 'ecommerce_seller_accounts.view_all', 'ecommerce_seller_accounts.download_documents',
                'ecommerce_seller_accounts.view_history', 'ecommerce_seller_accounts.export', 'ecommerce_seller_accounts.print',
            ],
        ],
        'manager' => [
            'name' => 'Manager',
            'description' => 'Operations manager with read access to users and activity.',
            'is_super_admin' => false,
            'grants' => [
                'dashboard.view', 'users.view', 'users.view_all', 'users.view_login_history', 'activity_logs.view',
                // Phase 9A: run orders of assigned seller accounts and orders they created. No approvals, overrides, sensitive customer fields or reservation release.
                'sales_orders.view_dashboard', 'sales_orders.view', 'sales_orders.view_own', 'sales_orders.view_assigned', 'sales_orders.create', 'sales_orders.edit_draft',
                'sales_orders.confirm', 'sales_orders.manage_status', 'sales_orders.hold', 'sales_orders.release_hold', 'sales_orders.cancel', 'sales_orders.manage_customers',
                'sales_orders.view_customer_details', 'sales_orders.manage_order_items', 'sales_orders.manage_discounts', 'sales_orders.manage_warehouse_allocation',
                'sales_orders.reserve_stock', 'sales_orders.import_marketplace_orders', 'sales_orders.view_import_errors', 'sales_orders.manage_documents',
                'sales_orders.export', 'sales_orders.view_history',
                // Phase 9B: draft invoices for own / assigned GSTINs (no approval, posting, cancellation or numbering); picking, packing and
                // dispatch in assigned warehouses (no dispatch approval, cancellation or provider management).
                'sales_invoices.view_dashboard', 'sales_invoices.view', 'sales_invoices.view_own', 'sales_invoices.view_assigned', 'sales_invoices.create', 'sales_invoices.edit_draft',
                'sales_invoices.download_pdf', 'sales_invoices.export', 'sales_invoices.view_history',
                'sales_fulfillment.view', 'sales_fulfillment.view_assigned', 'sales_fulfillment.create_picking', 'sales_fulfillment.assign_picking', 'sales_fulfillment.confirm_picking',
                'sales_fulfillment.manage_packing', 'sales_fulfillment.confirm_packing', 'sales_fulfillment.view_reports', 'sales_fulfillment.view_history',
                'sales_dispatch.view', 'sales_dispatch.view_assigned', 'sales_dispatch.create_dispatch', 'sales_dispatch.post_dispatch', 'sales_dispatch.update_tracking',
                'sales_dispatch.confirm_delivery', 'sales_dispatch.export', 'sales_dispatch.view_history',
                'sales_analytics.view', 'sales_analytics.view_assigned', 'sales_analytics.view_own', 'sales_analytics.view_dashboard', 'sales_analytics.view_reports',
                'sales_analytics.view_sales_values', 'sales_analytics.view_customer_analytics', 'sales_analytics.view_product_analytics', 'sales_analytics.view_platform_analytics',
                'sales_analytics.view_seller_analytics', 'sales_analytics.export_csv', 'sales_analytics.print', 'sales_analytics.manage_saved_reports', 'sales_analytics.schedule_reports',
                'sales_analytics.view_history',
                'sales_returns.view', 'sales_returns.view_assigned', 'sales_returns.view_own', 'sales_returns.view_dashboard', 'sales_returns.create', 'sales_returns.edit_draft',
                'sales_returns.cancel', 'sales_returns.manage_pickup', 'sales_returns.receive', 'sales_returns.manage_documents', 'sales_returns.add_notes',
                'sales_returns.view_values', 'sales_returns.view_reports', 'sales_returns.export_csv', 'sales_returns.view_history',
                'sales_refunds.view', 'sales_refunds.view_assigned', 'sales_refunds.view_own', 'sales_refunds.view_dashboard', 'sales_refunds.create', 'sales_refunds.edit_draft',
                'sales_refunds.cancel', 'sales_refunds.manage_documents', 'sales_refunds.view_reports', 'sales_refunds.export_csv', 'sales_refunds.view_history',
                'sales_adjustment_notes.view', 'sales_adjustment_notes.view_assigned', 'sales_adjustment_notes.view_own', 'sales_adjustment_notes.download_pdf', 'sales_adjustment_notes.view_history',
                // Phase 3: partner directory only — no capital figures, no profit sharing.
                'partners.view', 'partners.view_all',
                // Phase 4: GST register, read-only.
                'gst_registrations.view', 'gst_registrations.view_all',
                // Phase 5: bank accounts read-only.
                'bank_accounts.view_dashboard', 'bank_accounts.view', 'bank_accounts.view_all',
                // Phase 6: maintain products and suppliers; no pricing, GST/HSN, SKU, bank-detail or approval rights.
                'products.view_dashboard', 'products.view', 'products.view_all', 'products.create', 'products.edit', 'products.manage_variants', 'products.manage_supplier_mappings',
                'products.manage_documents', 'products.download_documents', 'products.view_history', 'products.export', 'products.print',
                'suppliers.view_dashboard', 'suppliers.view', 'suppliers.view_all', 'suppliers.create', 'suppliers.edit', 'suppliers.manage_addresses', 'suppliers.manage_product_mappings',
                'suppliers.manage_documents', 'suppliers.download_documents', 'suppliers.view_history', 'suppliers.export', 'suppliers.print',
                // Phase 7: run the warehouses — record inward, outward, transfers and counts; no approvals, costs, opening stock or settings.
                'inventory.view_dashboard', 'inventory.view', 'inventory.view_all', 'inventory.view_stock_ledger', 'inventory.manage_locations',
                'inventory.manage_stock_inward', 'inventory.manage_stock_outward', 'inventory.manage_stock_transfers', 'inventory.receive_stock_transfers',
                'inventory.manage_stock_adjustments', 'inventory.manage_batches', 'inventory.manage_serial_numbers', 'inventory.manage_reservations', 'inventory.release_reservations',
                'inventory.manage_documents', 'inventory.download_documents', 'inventory.view_history', 'inventory.export', 'inventory.print',
                // Phase 8A: maintain platforms and their warehouse mappings; no activation, archiving, GST, business or partner mappings.
                'platforms.view_dashboard', 'platforms.view', 'platforms.view_all', 'platforms.create', 'platforms.edit', 'platforms.manage_configurations',
                'platforms.manage_warehouse_mappings', 'platforms.manage_documents', 'platforms.download_documents', 'platforms.manage_notes', 'platforms.view_history',
                'platforms.export', 'platforms.print',
                // Phase 8B: maintain seller accounts, configuration, warehouse mappings and documents. No activation, archiving,
                // GST / business / partner mappings, credentials or user assignments.
                'ecommerce_seller_accounts.view_dashboard', 'ecommerce_seller_accounts.view', 'ecommerce_seller_accounts.view_all', 'ecommerce_seller_accounts.create',
                'ecommerce_seller_accounts.edit', 'ecommerce_seller_accounts.manage_settings', 'ecommerce_seller_accounts.manage_warehouse_mappings',
                'ecommerce_seller_accounts.manage_documents', 'ecommerce_seller_accounts.download_documents', 'ecommerce_seller_accounts.view_history',
                'ecommerce_seller_accounts.export', 'ecommerce_seller_accounts.print',
                // Phase 8C: watch integrations, map listings and run syncs. No API configuration, authorization, mapping approval or webhooks.
                'marketplace_integrations.view_integrations', 'marketplace_integrations.manage_product_mappings', 'marketplace_integrations.sync_products',
                'marketplace_integrations.sync_inventory', 'marketplace_integrations.sync_orders', 'marketplace_integrations.retry_sync', 'marketplace_integrations.view_logs',
            ],
        ],
        'viewer' => [
            'name' => 'Viewer',
            'description' => 'Read-only access to the dashboard.',
            'is_super_admin' => false,
            'grants' => ['dashboard.view'],
        ],
    ],
];
