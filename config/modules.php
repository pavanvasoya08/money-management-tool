<?php

declare(strict_types=1);

/*
 * ERP module registry — the single source for modules, their actions
 * (permissions), protectable fields and record-level data mapping.
 * `php bin/console db:seed` syncs it into the modules / permissions /
 * module_fields tables (idempotent; never removes administrator choices).
 *
 * actions : action key => label. Modules have different action sets.
 * fields  : field key => [label, sensitive, mask, default access]
 *           mask: full | last4 | email | phone | amount
 *           access: visible | hidden | masked | read_only | editable
 * data    : how record-level visibility maps onto the module's table
 *           table        – main table (null = no records, e.g. reports)
 *           owner_column – column used by the "Own records" scope
 *           resource     – resource type whose assignment = "Assigned records"
 *           columns      – resource type => column, used by "Selected partners/GST/bank/platform" scopes
 *           owner_via    – "Own records" through a parent: column IN (SELECT id FROM table WHERE owner_column = me)
 *           resource_column – column matched by "Assigned records" (default id)
 */

$std = [
    'view' => 'View', 'view_all' => 'View all records', 'view_own' => 'View own records', 'view_assigned' => 'View assigned records',
    'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'export' => 'Export', 'download' => 'Download',
    'print' => 'Print', 'import' => 'Import', 'manage_settings' => 'Manage settings',
];
$approvals = ['approve' => 'Approve', 'reject' => 'Reject'];
$report = [
    'view' => 'View', 'view_all' => 'View all records', 'view_own' => 'View own records', 'view_assigned' => 'View assigned records',
    'export' => 'Export', 'download' => 'Download', 'print' => 'Print',
];
// Partner capital register (one table; module = transaction type). Own = the linked partner's records.
$capital = [
    'view' => 'View', 'view_all' => 'View all records', 'view_own' => 'View own records', 'view_assigned' => 'View assigned records',
    'create' => 'Record & submit', 'edit' => 'Edit drafts', 'cancel' => 'Cancel drafts',
    'approve' => 'Approve', 'reject' => 'Reject', 'post' => 'Post to capital ledger', 'reverse' => 'Reverse posted entries',
    'export' => 'Export', 'print' => 'Print',
];
$capitalData = [
    'table' => 'partner_capital_transactions', 'owner_column' => null,
    'owner_via' => ['column' => 'partner_id', 'table' => 'partners', 'owner_column' => 'user_id'],
    'resource' => 'partner', 'resource_column' => 'partner_id',
    'columns' => ['partner' => 'partner_id', 'bank_account' => 'bank_account_id'],
];
$f = static fn (string $label, bool $sensitive = false, string $mask = 'full', string $default = 'editable'): array => [$label, $sensitive, $mask, $default];
$capitalFields = [
    'amount' => $f('Amount', true, 'amount', 'visible'),
    'payment_reference' => $f('Payment reference', true, 'last4', 'visible'),
    'payment_source_ref' => $f('Payment source / bank reference', true, 'last4', 'visible'),
    'notes' => $f('Notes', false, 'full', 'visible'),
];

return [
    'dashboard' => [
        'name' => 'Dashboard', 'icon' => 'layout-dashboard', 'phase' => 1,
        'actions' => ['view' => 'View'],
    ],
    'partners' => [
        'name' => 'Partners', 'icon' => 'users-round', 'phase' => 3,
        'actions' => $std + [
            'change_status' => 'Activate / deactivate', 'suspend' => 'Suspend partner access', 'archive' => 'Archive / restore',
            'link_account' => 'Link & manage login accounts', 'view_financial_summary' => 'View financial summary',
            'view_documents' => 'View & download documents', 'upload_documents' => 'Upload documents', 'delete_documents' => 'Remove documents',
        ],
        'fields' => [
            'name' => $f('Partner name'),
            'email' => $f('Email', true, 'email'),
            'mobile' => $f('Mobile number', true, 'phone'),
            'address' => $f('Street address', true, 'full'),
            'pan_number' => $f('PAN', true, 'last4', 'masked'),
            'notes' => $f('Internal notes', true, 'full', 'visible'),
            'total_contributed' => $f('Total capital contributed', true, 'amount', 'visible'),
            'total_withdrawn' => $f('Total capital withdrawn', true, 'amount', 'visible'),
            'capital_balance' => $f('Capital balance', true, 'amount', 'visible'),
            'identity_documents' => $f('PAN & identity documents', true, 'full', 'visible'),
        ],
        'data' => ['table' => 'partners', 'owner_column' => 'user_id', 'resource' => 'partner', 'columns' => ['partner' => 'id']],
    ],
    'capital_contributions' => [
        'name' => 'Capital Contributions', 'icon' => 'piggy-bank', 'phase' => 3,
        'actions' => $capital,
        'fields' => $capitalFields,
        'data' => $capitalData,
    ],
    'capital_withdrawals' => [
        'name' => 'Capital Withdrawals', 'icon' => 'hand-coins', 'phase' => 3,
        'actions' => $capital + ['override_limit' => 'Exceed available capital (exception policy)'],
        'fields' => $capitalFields,
        'data' => $capitalData,
    ],
    'capital_adjustments' => [
        'name' => 'Capital Adjustments', 'icon' => 'scale', 'phase' => 3,
        'actions' => $capital,
        'fields' => $capitalFields,
        'data' => $capitalData,
    ],
    'capital_ledger' => [
        'name' => 'Capital Ledger & Balances', 'icon' => 'book-text', 'phase' => 3,
        'actions' => $report,
        'fields' => [
            'amount' => $f('Debit / credit amounts', true, 'amount', 'visible'),
            'running_balance' => $f('Running & closing balance', true, 'amount', 'visible'),
        ],
        'data' => $capitalData,
    ],
    'profit_sharing' => [
        'name' => 'Profit Sharing', 'icon' => 'pie-chart', 'phase' => 3,
        'actions' => ['view' => 'View', 'create' => 'Create arrangements & allocations', 'edit' => 'Edit future allocations',
            'change_status' => 'Activate / deactivate', 'export' => 'Export', 'print' => 'Print'],
        'fields' => [
            'percentage' => $f('Profit-sharing %', true, 'full', 'visible'),
            'notes' => $f('Agreement notes', true, 'full', 'visible'),
        ],
    ],
    'partner_reports' => [
        'name' => 'Partner Reports', 'icon' => 'file-bar-chart', 'phase' => 3,
        'actions' => ['view' => 'View', 'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print'],
    ],
    // Phase 4. Many-to-many with partners (gst_registration_partner_mappings); never stores portal passwords/OTPs.
    'gst_registrations' => [
        'name' => 'GST Registrations', 'icon' => 'file-badge', 'phase' => 4,
        'prune_actions' => true, // drop the generic placeholder actions reserved in Phase 2 (delete, download, import)
        'actions' => [
            'view' => 'View', 'view_all' => 'View all records', 'view_own' => 'View own records (mapped partner / created by me)', 'view_assigned' => 'View assigned records',
            'create' => 'Add registrations', 'edit' => 'Edit registration details',
            'activate' => 'Activate', 'deactivate' => 'Deactivate', 'suspend' => 'Suspend', 'cancel' => 'Mark as cancelled', 'archive' => 'Archive / restore',
            'approve' => 'Approve requests', 'reject' => 'Reject requests',
            'manage_partners' => 'Manage partner mappings', 'manage_business_mappings' => 'Manage business-activity mappings',
            'manage_locations' => 'Manage business locations', 'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents',
            'manage_settings' => 'Manage registration settings', 'view_history' => 'View history & audit', 'manage_masters' => 'Manage GST masters & rules',
            'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print',
        ],
        'fields' => [
            'gstin' => $f('GSTIN'),
            'legal_name' => $f('Legal business name'),
            'trade_name' => $f('Trade name'),
            'pan' => $f('PAN', true, 'last4', 'visible'),
            'contact_person' => $f('Primary contact person', true, 'full', 'visible'),
            'contact_phone' => $f('Contact number', true, 'phone', 'visible'),
            'contact_email' => $f('Email address', true, 'email', 'visible'),
            'address' => $f('Business addresses', true, 'full', 'visible'),
            'portal_reference' => $f('GST portal reference (ARN, application ref.)', true, 'full', 'visible'),
            'internal_notes' => $f('Internal notes', true, 'full', 'visible'),
        ],
        'data' => [
            'table' => 'gst_registrations', 'owner_column' => null, 'resource' => 'gst_registration',
            // Own = registrations actively mapped to the partner linked to my login, or created by me.
            'owner_sql' => "SELECT m.gst_registration_id FROM gst_registration_partner_mappings m JOIN partners p ON p.id = m.partner_id WHERE p.user_id = ? AND m.status = 'active'"
                . ' UNION SELECT g.id FROM gst_registrations g WHERE g.created_by = ?',
            'columns' => ['gst_registration' => 'id'],
            'columns_via' => ['partner' => "SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id IN (%s)"],
        ],
    ],
    // Phase 5. Bank accounts, ledger, transfers, statements and reconciliation. Never stores banking passwords, PINs or OTPs.
    'bank_accounts' => [
        'name' => 'Bank Accounts', 'icon' => 'landmark', 'phase' => 5,
        'prune_actions' => true, // drop the generic placeholder actions reserved in Phase 2 (delete, download, import, transfer)
        'actions' => [
            'view_dashboard' => 'View bank dashboard', 'view' => 'View bank accounts', 'view_all' => 'View all records',
            'view_own' => 'View own records (mapped partner / created by me)', 'view_assigned' => 'View assigned records',
            'create' => 'Add bank accounts', 'edit' => 'Edit account details',
            'activate' => 'Activate', 'deactivate' => 'Deactivate', 'freeze' => 'Freeze / unfreeze', 'close' => 'Close accounts', 'archive' => 'Archive / restore',
            'approve' => 'Approve account requests', 'reject' => 'Reject account requests',
            'manage_central_account' => 'Designate the central funding account',
            'manage_account_types' => 'Manage account types', 'manage_settings' => 'Manage bank settings',
            'manage_partners' => 'Manage partner mappings', 'manage_gst_mappings' => 'Manage GST mappings', 'manage_business_mappings' => 'Manage business-activity mappings',
            'view_full_account_number' => 'View full account numbers',
            'manage_transactions' => 'Record transactions (all types)', 'create_deposit' => 'Record deposits', 'create_withdrawal' => 'Record withdrawals',
            'approve_transactions' => 'Approve transactions', 'reject_transactions' => 'Reject transactions', 'reverse_transactions' => 'Reverse posted transactions',
            'manage_transfers' => 'Create internal transfers', 'approve_transfers' => 'Approve transfers', 'reject_transfers' => 'Reject transfers',
            'manage_statements' => 'Upload & archive statements', 'import_statements' => 'Import statement CSV files',
            'manage_reconciliation' => 'Reconcile', 'reopen_reconciliation' => 'Reopen completed reconciliations',
            'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents and statement files',
            'view_history' => 'View history & audit', 'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print',
        ],
        'fields' => [
            // The full number additionally needs bank_accounts.view_full_account_number.
            'account_number' => $f('Account number', true, 'last4', 'visible'),
            'ifsc_code' => $f('IFSC code', true, 'full', 'visible'),
            'micr_code' => $f('MICR code', true, 'full', 'visible'),
            'account_holder_name' => $f('Account holder name', true, 'full', 'visible'),
            'branch_name' => $f('Branch name'),
            'opening_balance' => $f('Opening balance', true, 'amount', 'visible'),
            'current_balance' => $f('Balances', true, 'amount', 'visible'),
            'counterparty_name' => $f('Counterparty name', true, 'full', 'visible'),
            'internal_notes' => $f('Internal notes', true, 'full', 'visible'),
        ],
        'data' => [
            'table' => 'bank_accounts', 'owner_column' => null, 'resource' => 'bank_account',
            // Own = accounts actively mapped to the partner linked to my login, or created by me.
            'owner_sql' => "SELECT m.bank_account_id FROM bank_account_partner_mappings m JOIN partners p ON p.id = m.partner_id WHERE p.user_id = ? AND m.status = 'active'"
                . ' UNION SELECT a.id FROM bank_accounts a WHERE a.created_by = ?',
            'columns' => ['bank_account' => 'id'],
            'columns_via' => [
                'partner' => "SELECT bank_account_id FROM bank_account_partner_mappings WHERE status = 'active' AND partner_id IN (%s)",
                'gst_registration' => "SELECT bank_account_id FROM bank_account_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)",
            ],
        ],
    ],
    // Phase 6. Products, variants, SKUs, pricing, GST/HSN configuration, categories, brands and attributes.
    'products' => [
        'name' => 'Products', 'icon' => 'package', 'phase' => 6,
        'prune_actions' => true, // drop the generic placeholder actions reserved in Phase 2 (delete, download, import)
        'actions' => [
            'view_dashboard' => 'View product dashboard', 'view' => 'View products', 'view_all' => 'View all records',
            'view_own' => 'View own records (created by me)', 'view_assigned' => 'View assigned records',
            'create' => 'Add products', 'edit' => 'Edit product details',
            'activate' => 'Activate', 'deactivate' => 'Deactivate / discontinue', 'archive' => 'Archive', 'restore' => 'Restore archived products',
            'approve' => 'Approve product requests', 'reject' => 'Reject product requests',
            'manage_categories' => 'Manage categories', 'manage_brands' => 'Manage brands', 'manage_attributes' => 'Manage attributes',
            'manage_variants' => 'Manage variants', 'manage_sku' => 'Change SKUs', 'manage_pricing' => 'Manage prices',
            'manage_hsn' => 'Set HSN / SAC codes', 'manage_gst' => 'Set GST rates & tax categories',
            'manage_supplier_mappings' => 'Manage product-supplier mappings', 'manage_gst_mappings' => 'Manage GST-registration mappings',
            'manage_business_mappings' => 'Manage business-activity mappings',
            'manage_documents' => 'Upload & archive images and documents', 'download_documents' => 'View & download documents',
            'manage_settings' => 'Manage product settings & tax masters', 'view_history' => 'View history & audit',
            'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print',
        ],
        'fields' => [
            // Kept from Phase 2 so existing field rules carry over: covers standard and supplier-specific purchase prices.
            'purchase_cost' => $f('Purchase prices (standard & supplier-specific)', true, 'amount'),
            'selling_price' => $f('Selling prices (all selling price types)', true, 'amount'),
            'supplier_details' => $f('Supplier mapping details (codes, order quantities, lead time)', true),
            'tax_configuration' => $f('GST / HSN configuration'),
            'internal_notes' => $f('Internal notes', true),
        ],
        'data' => [
            'table' => 'products', 'owner_column' => 'created_by', 'resource' => 'product',
            'columns' => ['product' => 'id'],
            'columns_via' => ['gst_registration' => "SELECT product_id FROM product_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)"],
        ],
    ],
    // Phase 6. Suppliers are separate from partners and from the company's own bank accounts.
    'suppliers' => [
        'name' => 'Suppliers', 'icon' => 'truck', 'phase' => 6,
        'prune_actions' => true,
        'actions' => [
            'view_dashboard' => 'View supplier dashboard', 'view' => 'View suppliers', 'view_all' => 'View all records',
            'view_own' => 'View own records (created by me)', 'view_assigned' => 'View assigned records',
            'create' => 'Add suppliers', 'edit' => 'Edit supplier details',
            'activate' => 'Activate', 'deactivate' => 'Deactivate / block', 'archive' => 'Archive', 'restore' => 'Restore archived suppliers',
            'approve' => 'Approve supplier requests', 'reject' => 'Reject supplier requests',
            'manage_supplier_types' => 'Manage supplier types', 'manage_gst_details' => 'Change GSTIN & PAN', 'manage_addresses' => 'Manage addresses',
            'manage_bank_details' => 'Manage bank details', 'view_bank_details' => 'View bank details & download bank proofs',
            'view_full_account_number' => 'View full supplier account numbers',
            'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents',
            'manage_product_mappings' => 'Manage supplier-product mappings', 'manage_business_mappings' => 'Manage GST & business-activity mappings',
            'link_bank_transactions' => 'Link existing bank transactions as supplier payment references',
            'view_history' => 'View history & audit', 'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print',
        ],
        'fields' => [
            'contact_email' => $f('Email', true, 'email'),
            'contact_phone' => $f('Mobile number', true, 'phone'),
            'contact_person' => $f('Contact person', true),
            'gstin' => $f('GSTIN'),
            'pan' => $f('PAN', true, 'last4'),
            'addresses' => $f('Addresses', true),
            'payment_terms' => $f('Payment terms & credit period', true),
            // The full number additionally needs suppliers.view_full_account_number.
            'bank_account_number' => $f('Bank account number', true, 'last4', 'visible'),
            'internal_notes' => $f('Internal notes', true),
        ],
        'data' => [
            'table' => 'suppliers', 'owner_column' => 'created_by', 'resource' => 'supplier',
            'columns' => ['supplier' => 'id'],
            'columns_via' => ['gst_registration' => "SELECT supplier_id FROM supplier_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)"],
        ],
    ],
    'purchases' => [
        'name' => 'Purchases', 'icon' => 'shopping-cart', 'phase' => 11,
        'actions' => $std + $approvals,
        'fields' => [
            'amount' => $f('Purchase amount'),
            'unit_cost' => $f('Unit cost', true, 'amount'),
            'supplier_name' => $f('Supplier'),
        ],
        'data' => ['table' => 'purchases', 'owner_column' => 'created_by', 'resource' => null, 'columns' => ['gst_registration' => 'gst_registration_id', 'bank_account' => 'bank_account_id', 'supplier' => 'supplier_id']],
    ],
    // Phase 7. Records are warehouses: record scope (all / own / assigned warehouses / GST registration)
    // limits every stock figure, document and report to the warehouses a user may see.
    'inventory' => [
        'name' => 'Inventory', 'icon' => 'boxes', 'phase' => 7,
        'prune_actions' => true, // drop the Phase 2 placeholder actions (create, edit, adjust_stock, transfer_stock, …)
        'actions' => [
            'view_dashboard' => 'View inventory dashboard', 'view' => 'View stock & warehouses', 'view_all' => 'View all warehouses',
            'view_own' => 'View own warehouses (created by me)', 'view_assigned' => 'View assigned warehouses',
            'manage_warehouses' => 'Activate / deactivate warehouses & manage mappings', 'create_warehouse' => 'Add warehouses', 'edit_warehouse' => 'Edit warehouses',
            'archive_warehouse' => 'Archive / restore warehouses', 'manage_locations' => 'Manage storage locations',
            'manage_inventory_settings' => 'Manage product inventory settings & inventory settings', 'manage_units' => 'Manage units & conversions',
            'manage_opening_stock' => 'Record opening stock', 'approve_opening_stock' => 'Approve opening stock',
            'manage_stock_inward' => 'Record stock inward', 'manage_stock_outward' => 'Record stock outward',
            'manage_stock_transfers' => 'Create stock transfers', 'approve_stock_transfers' => 'Approve stock transfers', 'receive_stock_transfers' => 'Dispatch & receive transfers',
            'manage_stock_adjustments' => 'Create stock adjustments', 'approve_stock_adjustments' => 'Approve stock adjustments',
            'approve' => 'Approve other inventory requests (inward, outward, corrections, overrides)',
            'override_stock_rules' => 'Request negative-stock, reserved-stock and expired-stock overrides',
            'manage_batches' => 'Manage batches', 'manage_serial_numbers' => 'Manage serial numbers',
            'manage_reservations' => 'Create reservations', 'release_reservations' => 'Release & cancel reservations',
            'manage_stock_valuation' => 'Valuation methods & revaluation', 'view_stock_cost' => 'View stock cost & valuation',
            'view_stock_ledger' => 'View stock ledger', 'reverse_stock_movements' => 'Reverse posted stock documents',
            'manage_reorder_settings' => 'Manage reorder levels', 'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents',
            'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print', 'view_history' => 'View history & audit',
        ],
        'fields' => [
            // Kept from Phase 2 so existing field rules carry over. Seeing them also needs inventory.view_stock_cost.
            'stock_value' => $f('Stock value & valuation', true, 'amount'),
            'unit_cost' => $f('Unit cost', true, 'amount'),
            'warehouse_contact' => $f('Warehouse contact person, mobile & email', true),
            'internal_notes' => $f('Internal notes', true),
        ],
        'data' => [
            'table' => 'warehouses', 'owner_column' => 'created_by', 'resource' => 'warehouse',
            'columns' => ['warehouse' => 'id'],
            'columns_via' => ['gst_registration' => "SELECT warehouse_id FROM warehouse_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)"],
        ],
    ],
    // Phase 8A. Records are platforms: record scope (all / own / assigned platforms / GST registration)
    // limits lists, the dashboard, exports and every platform page. Seller accounts arrive in 8B.
    'platforms' => [
        'name' => 'E-commerce Platforms', 'icon' => 'store', 'phase' => 8,
        'prune_actions' => true, // drop the Phase 2 placeholder actions (delete, download, import, manage_settings)
        'actions' => [
            'view_dashboard' => 'View e-commerce dashboard', 'view' => 'View platforms', 'view_all' => 'View all platforms',
            'view_own' => 'View own platforms (created by me)', 'view_assigned' => 'View assigned platforms',
            'create' => 'Add platforms', 'edit' => 'Edit platform details & logo', 'activate' => 'Activate platforms', 'deactivate' => 'Deactivate platforms',
            'archive' => 'Archive / restore platforms', 'manage_categories' => 'Manage platform categories',
            'manage_configurations' => 'Manage configuration, capabilities & settings', 'manage_gst_mappings' => 'Manage GST registration mappings',
            'manage_business_mappings' => 'Manage business activity, partner & currency mappings', 'manage_warehouse_mappings' => 'Manage warehouse mappings',
            'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents', 'manage_notes' => 'Add notes & read restricted notes',
            'view_history' => 'View history & audit', 'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print',
        ],
        'fields' => [
            'internal_notes' => $f('Internal notes', true, 'full', 'hidden'),
            'partner_mappings' => $f('Partner mappings', true, 'full', 'hidden'),
            'website_url' => $f('Website URL'),
        ],
        'data' => [
            'table' => 'ecommerce_platforms', 'owner_column' => 'created_by', 'resource' => 'platform',
            'columns' => ['platform' => 'id'],
            'columns_via' => ['gst_registration' => "SELECT platform_id FROM ecommerce_platform_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)"],
        ],
    ],
    // Phase 8B. Records are seller accounts (stores) under a platform. Record scope (all / own / assigned accounts /
    // platform / GST registration / warehouse) limits every list, export and page. Per-account access levels
    // (edit, configure, credentials, documents, export) come from ecommerce_seller_account_user_assignments.
    // Credential actions also need a credentials assignment on the account (or Super Admin) — stricter than viewing.
    'ecommerce_seller_accounts' => [
        'name' => 'Seller Accounts', 'icon' => 'user-round', 'phase' => 8,
        'actions' => [
            'view_dashboard' => 'View seller account dashboard', 'view' => 'View seller accounts', 'view_all' => 'View all seller accounts',
            'view_own' => 'View own seller accounts (created by me)', 'view_assigned' => 'View assigned seller accounts',
            'create' => 'Add seller accounts', 'edit' => 'Edit seller account details', 'activate' => 'Activate seller accounts (request approval)',
            'deactivate' => 'Deactivate seller accounts', 'archive' => 'Archive / restore seller accounts', 'approve' => 'Approve seller account activation',
            'manage_settings' => 'Manage account configuration & settings', 'manage_gst_mappings' => 'Manage GST registration mappings',
            'manage_business_mappings' => 'Manage business activity, partner & currency mappings', 'manage_warehouse_mappings' => 'Manage warehouse mappings',
            'manage_credentials' => 'Add & update credentials', 'rotate_credentials' => 'Rotate credentials', 'delete_credentials' => 'Revoke (delete) credentials',
            'view_masked_credentials' => 'See masked credentials', 'manage_documents' => 'Upload & archive documents', 'download_documents' => 'View & download documents',
            'manage_users' => 'Assign users to seller accounts', 'export' => 'Export (CSV / Excel / PDF)', 'print' => 'Print', 'view_history' => 'View history & audit',
        ],
        'fields' => [
            'external_seller_id' => $f('External seller ID', true),
            'internal_description' => $f('Internal description & notes', true, 'full', 'hidden'),
            'partner_mappings' => $f('Partner mappings', true, 'full', 'hidden'),
            'store_url' => $f('Store URL'),
        ],
        'data' => [
            'table' => 'ecommerce_seller_accounts', 'owner_column' => 'created_by', 'resource' => 'seller_account',
            'columns' => ['seller_account' => 'id', 'platform' => 'platform_id'],
            'columns_via' => [
                'gst_registration' => "SELECT seller_account_id FROM ecommerce_seller_account_gst_mappings WHERE status = 'active' AND gst_registration_id IN (%s)",
                'warehouse' => "SELECT seller_account_id FROM ecommerce_seller_account_warehouse_mappings WHERE status = 'active' AND warehouse_id IN (%s)",
            ],
        ],
    ],
    // Phase 8C. Marketplace integrations (Shopify, WooCommerce, Amazon SP-API) for seller accounts. Visibility follows
    // the seller-account record scope: an integration is visible exactly when its seller account is. Authorizing and
    // configuring API access also needs credential access on the seller account (Phase 8B assignment).
    'marketplace_integrations' => [
        'name' => 'Marketplace Integrations', 'icon' => 'plug', 'phase' => 8,
        'actions' => [
            'view_integrations' => 'View integrations, sync status & dashboards', 'manage_integrations' => 'Add, edit, activate, pause & archive integrations',
            'configure_api' => 'Configure API settings & test connections', 'authorize_accounts' => 'Authorize marketplace accounts (OAuth / LWA)',
            'reauthorize_accounts' => 'Reauthorize & remove authorizations', 'manage_product_mappings' => 'Map listings to products',
            'approve_product_mappings' => 'Approve / reject product mappings', 'sync_products' => 'Run product imports', 'sync_inventory' => 'Run inventory sync & resolve conflicts',
            'sync_orders' => 'Run order imports & see imported orders', 'manage_sync_jobs' => 'Manage sync schedules & jobs', 'retry_sync' => 'Retry failed syncs',
            'cancel_sync' => 'Cancel sync jobs', 'manage_webhooks' => 'Manage webhooks', 'view_logs' => 'View integration logs', 'export_logs' => 'Export integration logs',
            'manage_error_queue' => 'Resolve / ignore failed sync records',
        ],
    ],
    // Phase 9A. Central sales orders for manual, offline, website and marketplace orders. Record scope: all, own
    // (created by me) or assigned (orders of seller accounts assigned to me). Customer personal data is protected by
    // the view_customer_* permissions AND the field rules below (masked in lists, logs and exports).
    'sales_orders' => [
        'name' => 'Sales Orders', 'icon' => 'receipt', 'phase' => 9,
        'prune_actions' => true,
        'actions' => [
            'view_dashboard' => 'View the sales dashboard', 'view' => 'View orders', 'view_all' => 'View all records', 'view_own' => 'View own records',
            'view_assigned' => 'View orders of assigned seller accounts', 'create' => 'Create orders', 'edit_draft' => 'Edit draft orders',
            'edit_confirmed' => 'Change confirmed orders (with approval)', 'confirm' => 'Confirm orders', 'manage_status' => 'Move orders to processing / ready for fulfillment',
            'hold' => 'Put orders on hold', 'release_hold' => 'Release holds', 'cancel' => 'Cancel orders', 'approve_cancellation' => 'Approve cancellations',
            'approve_orders' => 'Approve orders, discounts, overrides and changes', 'manage_customers' => 'Manage customers', 'view_customer_details' => 'View customer details',
            'view_customer_sensitive_fields' => 'View customer contact details (phone, e-mail, address)', 'manage_order_items' => 'Manage order items',
            'manage_discounts' => 'Give discounts', 'override_pricing' => 'Override selling prices', 'override_tax' => 'Override tax on items',
            'manage_warehouse_allocation' => 'Allocate warehouses', 'reserve_stock' => 'Reserve stock', 'release_reservation' => 'Release reservations',
            'import_marketplace_orders' => 'Import marketplace orders', 'retry_import' => 'Retry failed imports', 'view_import_errors' => 'View the import exception queue',
            'manage_documents' => 'Manage order documents', 'export' => 'Export', 'view_history' => 'View order history',
        ],
        'fields' => [
            'order_amount' => $f('Order amount'),
            'customer_name' => $f('Customer name', true),
            'customer_phone' => $f('Customer phone', true, 'phone', 'masked'),
            'customer_email' => $f('Customer e-mail', true, 'email', 'masked'),
            'customer_address' => $f('Customer address', true, 'full', 'masked'),
            'customer_gstin' => $f('Customer GSTIN', true),
        ],
        'data' => ['table' => 'sales_orders', 'owner_column' => 'created_by', 'resource' => 'seller_account', 'resource_column' => 'seller_account_id',
            'columns' => ['platform' => 'platform_id', 'seller_account' => 'seller_account_id', 'gst_registration' => 'gst_registration_id', 'warehouse' => 'warehouse_id']],
    ],
    // Phase 9B. Invoices: record scope by creator or assigned GST registration. Fulfillment and dispatch: records are
    // warehouses (all / own / assigned warehouses) — warehouse operators only see their warehouses' picking, packing and dispatch.
    'sales_invoices' => [
        'name' => 'Sales Invoices', 'icon' => 'file-text', 'phase' => 9,
        'actions' => [
            'view_dashboard' => 'View the invoice dashboard', 'view' => 'View invoices', 'view_all' => 'View all invoices', 'view_own' => 'View own invoices',
            'view_assigned' => 'View invoices of assigned GST registrations', 'create' => 'Create invoices from orders', 'edit_draft' => 'Edit draft invoices',
            'approve' => 'Approve invoices, cancellations, corrections, numbering and tax overrides', 'post' => 'Post invoices (assign the number)',
            'cancel' => 'Cancel invoices', 'reverse' => 'Reverse posted invoices (correction)', 'manage_numbering' => 'Manage invoice series and numbering',
            'manage_templates' => 'Manage invoice templates', 'download_pdf' => 'Download and print invoice PDFs', 'export' => 'Export invoices', 'view_history' => 'View invoice history',
        ],
        'fields' => [
            'invoice_amount' => $f('Invoice amounts'),
            'customer_gstin' => $f('Customer GSTIN on invoices', true),
            'bank_details' => $f('Bank details printed on invoices', true, 'last4', 'masked'),
        ],
        'data' => ['table' => 'sales_invoices', 'owner_column' => 'created_by', 'resource' => 'gst_registration', 'resource_column' => 'gst_registration_id',
            'columns' => ['gst_registration' => 'gst_registration_id', 'seller_account' => 'seller_account_id', 'platform' => 'platform_id']],
    ],
    'sales_fulfillment' => [
        'name' => 'Fulfillment (Picking & Packing)', 'icon' => 'package-check', 'phase' => 9,
        'actions' => [
            'view' => 'View fulfillment', 'view_all' => 'All warehouses', 'view_own' => 'Warehouses created by me', 'view_assigned' => 'Assigned warehouses only',
            'create_picking' => 'Create picking lists', 'assign_picking' => 'Assign pickers', 'confirm_picking' => 'Record and verify picked quantities',
            'manage_packing' => 'Create and edit packages', 'confirm_packing' => 'Confirm packed packages', 'approve_exceptions' => 'Approve expired-batch picks and discrepancies',
            'view_reports' => 'View fulfillment reports', 'view_history' => 'View fulfillment history',
        ],
        'fields' => [],
        'data' => ['table' => 'warehouses', 'owner_column' => 'created_by', 'resource' => 'warehouse', 'columns' => ['warehouse' => 'id']],
    ],
    'sales_dispatch' => [
        'name' => 'Dispatch & Shipments', 'icon' => 'truck', 'phase' => 9,
        'actions' => [
            'view' => 'View dispatches and shipments', 'view_all' => 'All warehouses', 'view_own' => 'Warehouses created by me', 'view_assigned' => 'Assigned warehouses only',
            'create_dispatch' => 'Create dispatches', 'approve_dispatch' => 'Approve dispatches, shipping adjustments and dispatch exceptions',
            'post_dispatch' => 'Confirm dispatch (deducts stock)', 'update_tracking' => 'Update shipment tracking', 'confirm_delivery' => 'Confirm delivery',
            'cancel_dispatch' => 'Cancel dispatches', 'manage_providers' => 'Manage shipping providers', 'export' => 'Export dispatch reports', 'view_history' => 'View dispatch history',
        ],
        'fields' => [
            'shipping_charges' => $f('Shipping charges'),
            'receiver_details' => $f('Receiver name and delivery notes', true, 'full', 'masked'),
        ],
        'data' => ['table' => 'warehouses', 'owner_column' => 'created_by', 'resource' => 'warehouse', 'columns' => ['warehouse' => 'id']],
    ],
    // Phase 9C. Analytics read orders, invoices and dispatches within the user's analytics record scope (all / own
    // orders / orders of assigned seller accounts). Value, tax, cost and margin columns each need their own action;
    // customer names follow the customer_name field rule; contact details are never part of a report.
    'sales_analytics' => [
        'name' => 'Sales Analytics & Reports', 'icon' => 'chart-column', 'phase' => 9,
        'actions' => [
            'view' => 'Open sales analytics', 'view_all' => 'All orders', 'view_own' => 'Orders created by me', 'view_assigned' => 'Orders of assigned seller accounts',
            'view_dashboard' => 'View the sales analytics dashboard', 'view_reports' => 'View sales reports', 'view_sales_values' => 'See sales amounts (order, invoice, discount values)',
            'view_tax_values' => 'See tax amounts and tax summaries', 'view_customer_analytics' => 'View customer analytics', 'view_product_analytics' => 'View product, category and brand analytics',
            'view_platform_analytics' => 'View platform analytics', 'view_seller_analytics' => 'View seller account analytics', 'view_profitability' => 'Open profitability analysis',
            'view_cost_data' => 'See cost of goods from inventory', 'view_estimated_margins' => 'See estimated gross profit and margin', 'export_csv' => 'Export reports as CSV',
            'export_excel' => 'Export reports as Excel', 'export_pdf' => 'Export reports as PDF', 'print' => 'Print reports', 'schedule_reports' => 'Create and manage scheduled reports',
            'manage_saved_reports' => 'Save report filters', 'view_reconciliation' => 'Run sales data consistency checks', 'view_history' => 'View report execution history',
        ],
        'fields' => [
            'customer_name' => $f('Customer names in analytics', true),
        ],
        'data' => ['table' => 'sales_orders', 'owner_column' => 'created_by', 'resource' => 'seller_account', 'resource_column' => 'seller_account_id',
            'columns' => ['platform' => 'platform_id', 'seller_account' => 'seller_account_id', 'gst_registration' => 'gst_registration_id', 'warehouse' => 'warehouse_id']],
    ],
    // Phase 10A. Records are returns; scope by creator, by assigned seller accounts or assigned receiving warehouses
    // ("assigned"), or by selected platforms, GST registrations or partners (through the partners' GST registrations). Return values need
    // view_values; customer names follow the customer_name field rule. No refunds or credit notes (Phase 10B).
    'sales_returns' => [
        'name' => 'Sales Returns', 'icon' => 'package-open', 'phase' => 10,
        'actions' => [
            'view_dashboard' => 'View the returns dashboard', 'view' => 'View returns', 'view_all' => 'View all returns', 'view_own' => 'View returns created by me',
            'view_assigned' => 'View returns of assigned seller accounts or received at assigned warehouses', 'create' => 'Create and submit return requests', 'edit_draft' => 'Edit draft return requests',
            'approve' => 'Approve return requests and restocking', 'reject' => 'Reject return requests and restocking', 'cancel' => 'Cancel return requests',
            'manage_pickup' => 'Schedule pickups and update return transit', 'receive' => 'Receive returned goods', 'inspect' => 'Inspect returned goods (posts the customer-return stock document)',
            'restock' => 'Request restocking of sellable returned goods', 'reverse_inspection' => 'Reverse a completed inspection (reverses its stock document)',
            'complete' => 'Complete returns', 'manage_reasons' => 'Manage return reasons', 'manage_documents' => 'Upload and archive return documents',
            'add_notes' => 'Add notes to returns', 'view_values' => 'View return values', 'view_reports' => 'View return reports',
            'export_csv' => 'Export return reports as CSV', 'export_excel' => 'Export return reports as Excel', 'view_history' => 'View return history',
        ],
        'fields' => [
            'customer_name' => $f('Customer name', true),
            'return_value' => $f('Return values'),
        ],
        'data' => ['table' => 'sales_returns', 'owner_column' => 'created_by', 'resource' => 'seller_account', 'resource_column' => 'seller_account_id',
            'also_assigned' => ['warehouse' => 'warehouse_id'],
            'columns' => ['platform' => 'platform_id', 'seller_account' => 'seller_account_id', 'gst_registration' => 'gst_registration_id', 'warehouse' => 'warehouse_id'],
            'columns_via' => ['partner' => "SELECT id FROM sales_returns WHERE gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id IN (%s))"]],
    ],
    // Phase 10B. Refund requests and their payments. Scope by creator, assigned seller accounts, or selected platforms,
    // GST registrations, partners (through the partners' GST registrations) or bank accounts (refunds paid from them).
    // No refund is "refunded" until its payment is confirmed by an authorised user (and, for bank payments, posted).
    'sales_refunds' => [
        'name' => 'Refunds', 'icon' => 'hand-coins', 'phase' => 10,
        'actions' => [
            'view_dashboard' => 'View the refunds dashboard', 'view' => 'View refunds', 'view_all' => 'View all refunds', 'view_own' => 'View refunds created by me',
            'view_assigned' => 'View refunds of assigned seller accounts', 'create' => 'Create and submit refund requests', 'edit_draft' => 'Edit draft refund requests',
            'adjust_other' => 'Request price, discount and other adjustment refunds', 'approve' => 'Approve refund requests', 'reject' => 'Reject refund requests',
            'cancel' => 'Cancel refund requests', 'record_payment' => 'Record refund payments (execute refunds)', 'refund_cash' => 'Record cash refunds',
            'confirm_payment' => 'Confirm (verify) refund payments', 'mark_failed' => 'Mark refund payments as failed', 'reverse_payment' => 'Reverse confirmed refund payments',
            'manage_methods' => 'Manage refund methods', 'manage_documents' => 'Upload and archive refund documents', 'view_bank_details' => 'View bank account details on refunds',
            'view_reports' => 'View refund and adjustment reports', 'export_csv' => 'Export refund reports as CSV', 'export_excel' => 'Export refund reports as Excel', 'view_history' => 'View refund history',
        ],
        'fields' => [
            'customer_name' => $f('Customer name', true),
            'payment_reference' => $f('Payment references (UTR, refund IDs)', true, 'last4', 'visible'),
        ],
        'data' => ['table' => 'sales_refunds', 'owner_column' => 'created_by', 'resource' => 'seller_account', 'resource_column' => 'seller_account_id',
            'columns' => ['platform' => 'platform_id', 'seller_account' => 'seller_account_id', 'gst_registration' => 'gst_registration_id'],
            'columns_via' => ['partner' => "SELECT id FROM sales_refunds WHERE gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id IN (%s))",
                'bank_account' => 'SELECT refund_id FROM sales_refund_transactions WHERE bank_account_id IN (%s)']],
    ],
    // Phase 10B. Credit and debit notes against posted invoices, numbered per GST registration and financial year.
    'sales_adjustment_notes' => [
        'name' => 'Credit & Debit Notes', 'icon' => 'file-minus', 'phase' => 10,
        'actions' => [
            'view' => 'View credit and debit notes', 'view_all' => 'View all notes', 'view_own' => 'View notes created by me', 'view_assigned' => 'View notes of assigned seller accounts',
            'create_credit' => 'Create credit notes', 'create_debit' => 'Create debit notes', 'edit_draft' => 'Edit draft notes', 'approve' => 'Approve notes', 'reject' => 'Reject notes',
            'cancel' => 'Cancel notes (posted notes keep their number)', 'manage_series' => 'Manage credit / debit note numbering', 'download_pdf' => 'Download note PDFs',
            'view_history' => 'View note history',
        ],
        'fields' => [
            'customer_name' => $f('Customer name', true),
        ],
        'data' => ['table' => 'sales_adjustment_notes', 'owner_column' => 'created_by', 'resource' => 'seller_account', 'resource_column' => 'seller_account_id',
            'columns' => ['platform' => 'platform_id', 'seller_account' => 'seller_account_id', 'gst_registration' => 'gst_registration_id'],
            'columns_via' => ['partner' => "SELECT id FROM sales_adjustment_notes WHERE gst_registration_id IN (SELECT gst_registration_id FROM gst_registration_partner_mappings WHERE status = 'active' AND partner_id IN (%s))"]],
    ],
    'settlements' => [
        'name' => 'Settlements', 'icon' => 'handshake', 'phase' => 10,
        'actions' => $std + $approvals + ['reconcile' => 'Reconcile settlements'],
        'fields' => [
            'net_amount' => $f('Net settlement'),
            'charges' => $f('Marketplace charges', true, 'amount'),
        ],
        'data' => ['table' => 'settlements', 'owner_column' => 'created_by', 'resource' => null, 'columns' => ['platform' => 'platform_id', 'bank_account' => 'bank_account_id', 'gst_registration' => 'gst_registration_id']],
    ],
    'expenses' => [
        'name' => 'Expenses', 'icon' => 'wallet', 'phase' => 11,
        'actions' => $std + $approvals,
        'fields' => [
            'amount' => $f('Amount'),
            'receipt' => $f('Receipt attachment'),
            'paid_from_account' => $f('Paid from bank account', true, 'last4'),
        ],
        'data' => ['table' => 'expenses', 'owner_column' => 'created_by', 'resource' => null, 'columns' => ['gst_registration' => 'gst_registration_id', 'bank_account' => 'bank_account_id', 'partner' => 'partner_id']],
    ],
    'accounting' => [
        'name' => 'Accounting', 'icon' => 'book-open', 'phase' => 12,
        'actions' => $std + $approvals + ['close_period' => 'Close accounting period'],
        'fields' => [
            'journal_entries' => $f('Journal entries', true, 'full', 'hidden'),
            'ledger_balances' => $f('Ledger balances', true, 'amount', 'hidden'),
            'financial_statements' => $f('Financial statements', true, 'full', 'hidden'),
        ],
        'data' => ['table' => 'journal_entries', 'owner_column' => 'created_by', 'resource' => null, 'columns' => ['gst_registration' => 'gst_registration_id']],
    ],
    'gst_reports' => [
        'name' => 'GST Reports', 'icon' => 'percent', 'phase' => 13,
        'actions' => $report,
        'fields' => [
            'tax_liability' => $f('Tax liability', true, 'amount'),
        ],
    ],
    'financial_reports' => [
        'name' => 'Financial Reports', 'icon' => 'chart-line', 'phase' => 14,
        'actions' => $report,
        'fields' => [
            'profit_loss' => $f('Profit & loss', true, 'amount', 'hidden'),
            'balance_sheet' => $f('Balance sheet', true, 'amount', 'hidden'),
            'partner_capital' => $f('Partner capital balances', true, 'amount', 'hidden'),
        ],
    ],
    'users' => [
        'name' => 'User Management', 'icon' => 'user-cog', 'phase' => 1,
        'actions' => [
            'view' => 'View', 'view_all' => 'View all records', 'view_own' => 'View own records', 'view_assigned' => 'View assigned records',
            'create' => 'Create', 'edit' => 'Edit', 'delete' => 'Delete', 'restore' => 'Restore deleted users', 'export' => 'Export',
            'change_status' => 'Activate / deactivate', 'suspend' => 'Suspend', 'assign_roles' => 'Assign roles',
            'reset_password' => 'Reset passwords', 'force_logout' => 'Force logout', 'view_login_history' => 'View login history',
        ],
        'fields' => [
            'name' => $f('Name'),
            'email' => $f('Email', true, 'email'),
            'phone' => $f('Phone', true, 'phone'),
            'last_login_ip' => $f('Last sign-in IP', true, 'full', 'visible'),
        ],
        'data' => ['table' => 'users', 'owner_column' => 'id', 'resource' => 'user', 'columns' => []],
    ],
    'activity_logs' => [
        'name' => 'Activity Logs', 'icon' => 'scroll-text', 'phase' => 1,
        'actions' => ['view' => 'View', 'export' => 'Export'],
    ],
    'settings' => [
        'name' => 'Settings', 'icon' => 'settings', 'phase' => 1,
        'actions' => ['view' => 'View', 'edit' => 'Edit'],
    ],
    // Help & User Guide. Reading published guides needs NO permission (every signed-in user);
    // these actions only cover managing the documentation and can be granted like any other.
    'documentation' => [
        'name' => 'Help & User Guide', 'icon' => 'life-buoy', 'phase' => 3,
        'actions' => [
            'manage' => 'Create & edit guides (drafts, steps, screenshots, FAQs)',
            'publish' => 'Publish & unpublish guides',
            'delete' => 'Delete guides, categories & screenshots',
        ],
    ],
    'super_admin' => [
        'name' => 'Super Admin Control Center', 'icon' => 'shield-check', 'phase' => 2, 'super_admin_only' => true,
        'actions' => [
            'view' => 'Open control center', 'manage_roles' => 'Manage roles', 'manage_permissions' => 'Manage permissions',
            'manage_data_visibility' => 'Manage data visibility', 'manage_field_access' => 'Manage field access',
            'manage_resources' => 'Manage resource assignments', 'manage_workflows' => 'Manage approval workflows',
            'manage_templates' => 'Manage permission templates', 'preview_access' => 'Preview user access',
            'manage_sessions' => 'Manage sessions', 'view_audit' => 'View audit logs', 'manage_security' => 'Manage security settings',
        ],
    ],
];
