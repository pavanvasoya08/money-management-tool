/*
 * Fictional demonstration data for the PMM UI prototype.
 * No real people, accounts or financial records. Card numbers show the last four digits only.
 * Nothing here is persisted; reloading the page resets everything.
 */
window.PMM = window.PMM || {};

PMM.data = (() => {
  const today = '2026-12-09';

  /* ---------- Permission catalogue (from Roles & Permissions Matrix Final v1.0) ---------- */
  const ownModules = [
    { key: 'dashboard', label: 'Dashboard / Overview', actions: ['view'] },
    { key: 'transactions', label: 'Transactions', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'accounts', label: 'Bank and cash accounts', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'cards', label: 'Cards', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'contacts', label: 'Payee and payer contacts', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'categories', label: 'Categories and tags', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'recurring', label: 'Recurring transactions', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'budgets', label: 'Budgets', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'goals', label: 'Financial goals', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'net_worth', label: 'Net worth', actions: ['view', 'export'] },
    { key: 'loans', label: 'Lending and borrowing', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'subscriptions', label: 'Subscriptions', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'emi', label: 'EMI', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete', 'export'] },
    { key: 'calendar', label: 'Financial calendar', actions: ['view'] },
    { key: 'reports', label: 'Smart reports', actions: ['view', 'export'] },
    { key: 'analytics', label: 'Expense analytics', actions: ['view', 'export'] },
    { key: 'month_comparison', label: 'Month-to-month comparison', actions: ['view', 'export'] },
    { key: 'annual_review', label: 'Annual financial review', actions: ['view', 'export'] },
    { key: 'reconciliation', label: 'Account reconciliation', actions: ['view', 'create', 'edit'] },
    { key: 'snapshots', label: 'Financial snapshots', actions: ['view', 'create', 'edit', 'export'] },
    { key: 'simulator', label: 'What If simulator', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'notes', label: 'Personal finance notes', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'documents', label: 'Attachments and documents', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'reminders', label: 'Reminders and escalation', actions: ['view', 'create', 'edit', 'delete', 'restore', 'perm_delete'] },
    { key: 'recycle_bin', label: 'Recycle Bin', actions: ['view', 'restore', 'perm_delete'] },
    { key: 'search', label: 'Global search', actions: ['view'] },
    { key: 'financial_year', label: 'Financial year setting', actions: ['view', 'manage'] }
  ];
  const actionLabels = { view: 'View', create: 'Create', edit: 'Edit', delete: 'Delete', restore: 'Restore', perm_delete: 'Perm. delete', export: 'Export', manage: 'Manage' };

  const adminKeys = [
    { key: 'admin.users.view', label: 'View Regular Users list', group: 'Regular Users', grantable: true, def: true },
    { key: 'admin.users.view_profile', label: 'View Regular User profile', group: 'Regular Users', grantable: true, def: true },
    { key: 'admin.users.view_status', label: 'View account status', group: 'Regular Users', grantable: true, def: true },
    { key: 'admin.users.status', label: 'Activate or deactivate Regular Users', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.unlock', label: 'Unlock user accounts', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.password_reset', label: 'Send password reset links', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.revoke_sessions', label: 'Revoke user sessions', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.assign_role', label: 'Assign Regular User role', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.delete', label: 'Permanently delete a Regular User', group: 'Regular Users', grantable: true, def: false },
    { key: 'admin.users.edit', label: 'Edit Regular User profile (incl. email/mobile)', group: 'Regular Users', grantable: false, reserved: 'I-7, U-10, N-3' },
    { key: 'admin.users.create', label: 'Create Regular User', group: 'Regular Users', grantable: false, reserved: 'A1-04' },
    { key: 'admin.users.reset_2fa', label: 'Reset two-factor authentication', group: 'Regular Users', grantable: false, reserved: 'D-06' },
    { key: 'admin.roles.*', label: 'Manage Regular User roles', group: 'Roles and settings', grantable: true, def: false },
    { key: 'admin.settings.*', label: 'Manage application settings', group: 'Roles and settings', grantable: true, def: false },
    { key: 'admin.payment_methods.manage', label: 'Manage payment methods', group: 'Roles and settings', grantable: true, def: false },
    { key: 'admin.login_history.view', label: 'View permitted login history', group: 'Logs', grantable: true, def: true },
    { key: 'admin.activity.view', label: 'View permitted activity logs', group: 'Logs', grantable: true, def: true },
    { key: 'admin.activity.export', label: 'Export activity logs', group: 'Logs', grantable: true, def: false },
    { key: 'admin.audit.view', label: 'View permitted audit logs', group: 'Logs', grantable: true, def: false },
    { key: 'admin.audit.export', label: 'Export audit logs', group: 'Logs', grantable: true, def: false },
    { key: 'admin.admins.*', label: 'Admin accounts and their permissions', group: 'Reserved to Super Admin', grantable: false, reserved: 'U-8, N-1' },
    { key: 'admin.help.*', label: 'Help Center management', group: 'Reserved to Super Admin', grantable: false, reserved: 'A1-11' }
  ];

  const allOwn = ownModules.flatMap(m => m.actions.map(a => `${m.key}.${a}`));
  const defaultAdminGrants = adminKeys.filter(k => k.def).map(k => k.key);

  /* ---------- Demo personas (prototype only; real sign-in is a later phase) ---------- */
  const personas = {
    super_admin: { id: 'super_admin', name: 'Aarav Mehta', email: 'owner@pmm.example', type: 'super_admin', typeLabel: 'Super Admin', role: 'super-admin', ref: 'USR-000001', own: allOwn, admin: adminKeys.map(k => k.key) },
    admin: { id: 'admin', name: 'Neha Kapoor', email: 'neha.k@pmm.example', type: 'admin', typeLabel: 'Admin', role: 'admin', ref: 'USR-000002', own: allOwn, admin: defaultAdminGrants },
    regular: { id: 'regular', name: 'Rohan Sharma', email: 'rohan.s@mail.example', type: 'regular', typeLabel: 'Regular User', role: 'regular-user', ref: 'USR-000014', own: allOwn, admin: [] },
    basic: { id: 'basic', name: 'Priya Nair', email: 'priya.n@mail.example', type: 'regular', typeLabel: 'Regular User', role: 'Basic tracker (custom role)', ref: 'USR-000021', admin: [],
      own: allOwn.filter(p => !/^(loans|emi|subscriptions|simulator|reconciliation|annual_review|month_comparison)\./.test(p)) }
  };

  /* ---------- Own-workspace financial data (fictional) ---------- */
  const institutions = [
    { ref: 'BNK-000001', name: 'Coastal Bank', branch: 'Andheri West', ifsc: 'CSTL0001234' },
    { ref: 'BNK-000002', name: 'Northstar Bank', branch: 'Koramangala', ifsc: 'NSTR0004567' }
  ];
  const accounts = [
    { ref: 'ACC-000001', name: 'Salary Account', type: 'Savings', institution: 'Coastal Bank', last4: '4821', opening: 85000, balance: 182450.75, status: 'Active', reconciled: '30 Nov 2026' },
    { ref: 'ACC-000002', name: 'Household Account', type: 'Current', institution: 'Northstar Bank', last4: '1176', opening: 20000, balance: 46320.00, status: 'Active', reconciled: '31 Oct 2026' },
    { ref: 'ACC-000003', name: 'Cash Wallet', type: 'Cash', institution: '—', last4: '', opening: 5000, balance: 3860.00, status: 'Active', reconciled: '—' },
    { ref: 'ACC-000004', name: 'Fixed Deposit', type: 'Deposit', institution: 'Coastal Bank', last4: '9032', opening: 150000, balance: 158400.00, status: 'Active', reconciled: '30 Sep 2026' }
  ];
  const cards = [
    { ref: 'CRD-000001', name: 'Rewards Credit Card', kind: 'Credit', network: 'Visa', last4: '6165', limit: 150000, outstanding: 23840.50, due: '2026-12-18', minDue: 1200, status: 'Active' },
    { ref: 'CRD-000002', name: 'Travel Credit Card', kind: 'Credit', network: 'Mastercard', last4: '3881', limit: 80000, outstanding: 0, due: '2026-12-24', minDue: 0, status: 'Active' },
    { ref: 'CRD-000003', name: 'Salary Debit Card', kind: 'Debit', network: 'RuPay', last4: '4597', linked: 'Salary Account', status: 'Active' },
    { ref: 'CRD-000004', name: 'Metro Prepaid Card', kind: 'Prepaid', network: 'RuPay', last4: '2214', balance: 640, status: 'Active' }
  ];
  const contacts = [
    { ref: 'CON-000001', name: 'Green Basket Stores', kind: 'Payee', phone: '+91 98200 11223', txns: 14 },
    { ref: 'CON-000002', name: 'Orbit Technologies Pvt Ltd', kind: 'Payer', phone: '+91 22 4000 1100', txns: 12 },
    { ref: 'CON-000003', name: 'Kiran Desai', kind: 'Both', phone: '+91 99300 44556', txns: 5 },
    { ref: 'CON-000004', name: 'City Power Distribution', kind: 'Payee', phone: '1800 200 3000', txns: 12 },
    { ref: 'CON-000005', name: 'Sunrise Apartments Society', kind: 'Payee', phone: '+91 98111 22334', txns: 12 },
    { ref: 'CON-000006', name: 'Meera Iyer', kind: 'Both', phone: '+91 97000 66778', txns: 3 }
  ];
  const categories = [
    { name: 'Salary', type: 'Income', parent: '', txns: 12, color: 'var(--pmm-chart-2)' },
    { name: 'Freelance', type: 'Income', parent: '', txns: 4, color: 'var(--pmm-chart-6)' },
    { name: 'Interest', type: 'Income', parent: '', txns: 6, color: 'var(--pmm-chart-5)' },
    { name: 'Groceries', type: 'Expense', parent: 'Household', txns: 28, color: 'var(--pmm-chart-1)' },
    { name: 'Rent and maintenance', type: 'Expense', parent: 'Household', txns: 12, color: 'var(--pmm-chart-3)' },
    { name: 'Electricity', type: 'Expense', parent: 'Utilities', txns: 12, color: 'var(--pmm-chart-4)' },
    { name: 'Dining out', type: 'Expense', parent: 'Lifestyle', txns: 16, color: 'var(--pmm-chart-7)' },
    { name: 'Fuel and transport', type: 'Expense', parent: 'Travel', txns: 21, color: 'var(--pmm-chart-6)' },
    { name: 'Health', type: 'Expense', parent: '', txns: 5, color: 'var(--pmm-chart-5)' },
    { name: 'Subscriptions', type: 'Expense', parent: 'Lifestyle', txns: 18, color: 'var(--pmm-chart-8)' }
  ];
  const tags = ['family', 'office', 'tax-deductible', 'reimbursable', 'festival', 'travel'];
  const paymentMethods = ['UPI', 'Debit card', 'Credit card', 'Net banking', 'Cash', 'Cheque', 'Bank transfer', 'Prepaid card'];

  const transactions = [
    { ref: 'TXN-000248', date: '2026-12-08 19:42', created: '2026-12-08 19:45', type: 'expense', desc: 'Weekly groceries', category: 'Groceries', account: 'Credit card •••• 6165', contact: 'Green Basket Stores', method: 'Credit card', amount: 3245.60, status: 'completed', tags: ['family'] },
    { ref: 'TXN-000247', date: '2026-12-07 10:15', created: '2026-12-07 10:16', type: 'transfer', desc: 'Move to household account', category: '—', account: 'Salary Account → Household Account', contact: '', method: 'Net banking', amount: 25000, status: 'completed', tags: [] },
    { ref: 'TXN-000246', date: '2026-12-06 13:05', created: '2026-12-06 21:30', type: 'expense', desc: 'Lunch with team', category: 'Dining out', account: 'Cash Wallet', contact: '', method: 'Cash', amount: 1180, status: 'completed', tags: ['office', 'reimbursable'] },
    { ref: 'TXN-000245', date: '2026-12-05 09:00', created: '2026-12-05 09:02', type: 'obligation_out', desc: 'Home loan EMI 8 of 120', category: '—', account: 'Salary Account', contact: 'Coastal Bank', method: 'Bank transfer', amount: 21950, status: 'completed', tags: [] },
    { ref: 'TXN-000244', date: '2026-12-04 18:20', created: '2026-12-04 18:22', type: 'refund', desc: 'Refund — returned headphones', category: 'Electronics', account: 'Credit card •••• 6165', contact: '', method: 'Credit card', amount: 2499, status: 'completed', tags: [] },
    { ref: 'TXN-000243', date: '2026-12-03 08:30', created: '2026-12-03 08:31', type: 'expense', desc: 'Electricity bill — November', category: 'Electricity', account: 'Household Account', contact: 'City Power Distribution', method: 'UPI', amount: 2865, status: 'completed', tags: [] },
    { ref: 'TXN-000242', date: '2026-12-02 11:10', created: '2026-12-02 11:10', type: 'income', desc: 'Website project — milestone 2', category: 'Freelance', account: 'Salary Account', contact: 'Kiran Desai', method: 'Bank transfer', amount: 18000, status: 'pending', tags: ['tax-deductible'] },
    { ref: 'TXN-000241', date: '2026-12-01 09:00', created: '2026-12-01 09:00', type: 'income', desc: 'Salary — December', category: 'Salary', account: 'Salary Account', contact: 'Orbit Technologies Pvt Ltd', method: 'Bank transfer', amount: 112500, status: 'completed', tags: [] },
    { ref: 'TXN-000240', date: '2026-12-01 08:05', created: '2026-12-01 08:05', type: 'expense', desc: 'Monthly rent and maintenance', category: 'Split (2 categories)', account: 'Household Account', contact: 'Sunrise Apartments Society', method: 'Net banking', amount: 28500, status: 'completed', tags: [], split: [{ category: 'Rent and maintenance', amount: 26000 }, { category: 'Electricity', amount: 2500 }] },
    { ref: 'TXN-000239', date: '2026-11-30 20:15', created: '2026-11-30 20:16', type: 'expense', desc: 'Fuel', category: 'Fuel and transport', account: 'Credit card •••• 6165', contact: '', method: 'Credit card', amount: 2400, status: 'completed', tags: ['travel'] },
    { ref: 'TXN-000238', date: '2026-11-28 17:40', created: '2026-11-28 17:41', type: 'expense', desc: 'Pharmacy', category: 'Health', account: 'Salary Account', contact: '', method: 'UPI', amount: 740, status: 'failed', tags: [] },
    { ref: 'TXN-000237', date: '2026-11-27 12:00', created: '2026-11-27 12:00', type: 'obligation_in', desc: 'Repayment from Meera — partial', category: '—', account: 'Salary Account', contact: 'Meera Iyer', method: 'UPI', amount: 5000, status: 'completed', tags: [] },
    { ref: 'TXN-000236', date: '2026-11-25 07:50', created: '2026-11-25 07:51', type: 'expense', desc: 'Streaming plan', category: 'Subscriptions', account: 'Credit card •••• 6165', contact: '', method: 'Credit card', amount: 649, status: 'completed', tags: [] },
    { ref: 'TXN-000235', date: '2026-11-22 19:30', created: '2026-11-22 19:33', type: 'expense', desc: 'Dinner — anniversary', category: 'Dining out', account: 'Credit card •••• 3881', contact: '', method: 'Credit card', amount: 4320, status: 'completed', tags: ['family'] },
    { ref: 'TXN-000234', date: '2026-11-20 10:00', created: '2026-11-20 10:00', type: 'income', desc: 'Fixed deposit interest', category: 'Interest', account: 'Fixed Deposit', contact: 'Coastal Bank', method: 'Bank transfer', amount: 2950, status: 'completed', tags: [] }
  ];

  const corrections = [
    { at: '2026-12-08 21:04', by: 'You', field: 'Amount', from: '₹3,425.60', to: '₹3,245.60', note: 'Typo in amount' },
    { at: '2026-12-08 21:04', by: 'You', field: 'Category', from: 'Household', to: 'Groceries', note: '' },
    { at: '2026-12-08 19:45', by: 'You', field: 'Created', from: '', to: 'Transaction recorded', note: '' }
  ];

  const budgets = [
    { ref: 'BDG-000007', name: 'Household — December', period: 'Monthly', start: '2026-12-01', limit: 45000, spent: 34611, threshold: 80 },
    { ref: 'BDG-000008', name: 'Dining and lifestyle', period: 'Monthly', start: '2026-12-01', limit: 6000, spent: 6829, threshold: 90 },
    { ref: 'BDG-000009', name: 'Fuel and transport', period: 'Monthly', start: '2026-12-01', limit: 8000, spent: 2400, threshold: 80 },
    { ref: 'BDG-000004', name: 'Festival spending', period: 'Custom', start: '2026-10-15', limit: 30000, spent: 21800, threshold: 85 }
  ];
  const goals = [
    { ref: 'GOL-000003', name: 'Emergency fund', target: 300000, saved: 214000, by: '2027-06-30', status: 'On track' },
    { ref: 'GOL-000004', name: 'New laptop', target: 90000, saved: 90000, by: '2026-11-30', status: 'Achieved' },
    { ref: 'GOL-000005', name: 'Goa family trip', target: 120000, saved: 38500, by: '2027-04-15', status: 'Behind' },
    { ref: 'GOL-000006', name: 'Home down-payment top-up', target: 500000, saved: 65000, by: '2028-03-31', status: 'On track' }
  ];
  const loans = [
    { ref: 'LND-000002', direction: 'Lent', party: 'Meera Iyer', principal: 20000, interest: 'None', repaid: 12000, outstanding: 8000, due: '2026-12-20', status: 'Partially repaid' },
    { ref: 'LND-000003', direction: 'Lent', party: 'Kiran Desai', principal: 15000, interest: 'Simple, 6% p.a.', repaid: 0, outstanding: 15450, due: '2026-12-05', status: 'Overdue' },
    { ref: 'BRW-000001', direction: 'Borrowed', party: 'Anil Sharma (family)', principal: 50000, interest: 'None', repaid: 30000, outstanding: 20000, due: '2027-02-28', status: 'Partially repaid' }
  ];
  const emis = [
    { ref: 'EMI-000001', name: 'Home loan', lender: 'Coastal Bank', kind: 'Bank loan', principal: 1800000, rate: 8.4, tenure: 120, paid: 8, emi: 21950, outstanding: 1712430, next: '2027-01-05', status: 'Active' },
    { ref: 'EMI-000002', name: 'Laptop (card EMI)', lender: 'Rewards Credit Card', kind: 'Card EMI', principal: 60000, rate: 14, tenure: 12, paid: 3, emi: 5387.46, outstanding: 46340.12, next: '2026-12-18', status: 'Active' }
  ];
  const subscriptions = [
    { ref: 'SUB-000001', name: 'Streaming plan', cycle: 'Monthly', amount: 649, next: '2026-12-25', method: 'Credit card •••• 6165', status: 'Active' },
    { ref: 'SUB-000002', name: 'Cloud storage 2 TB', cycle: 'Yearly', amount: 6500, next: '2027-03-14', method: 'Credit card •••• 6165', status: 'Active' },
    { ref: 'SUB-000003', name: 'Music family plan', cycle: 'Monthly', amount: 179, next: '2026-12-12', method: 'UPI', status: 'Active' },
    { ref: 'SUB-000004', name: 'News app', cycle: 'Monthly', amount: 99, next: '—', method: 'UPI', status: 'Cancelled' }
  ];
  const recurring = [
    { ref: 'REC-000001', name: 'Salary', type: 'income', amount: 112500, frequency: 'Monthly on day 1', next: '2027-01-01', account: 'Salary Account', status: 'Active' },
    { ref: 'REC-000002', name: 'Rent and maintenance', type: 'expense', amount: 28500, frequency: 'Monthly on day 1', next: '2027-01-01', account: 'Household Account', status: 'Active' },
    { ref: 'REC-000003', name: 'SIP transfer to Fixed Deposit', type: 'transfer', amount: 10000, frequency: 'Monthly on day 10', next: '2026-12-10', account: 'Salary Account', status: 'Awaiting confirmation' }
  ];
  const reminders = [
    { ref: 'REM-000031', title: 'Rewards Credit Card bill', source: 'Credit card due date', due: '2026-12-18', amount: 23840.50, stage: 'Upcoming', lead: 'User setting: 5 days' },
    { ref: 'REM-000032', title: 'Kiran Desai — repayment due', source: 'Lending', due: '2026-12-05', amount: 15450, stage: 'Overdue', lead: 'Repeats every 2 days' },
    { ref: 'REM-000033', title: 'Music family plan', source: 'Subscription', due: '2026-12-12', amount: 179, stage: 'Upcoming', lead: 'System default: 3 days' },
    { ref: 'REM-000034', title: 'Laptop card EMI 4 of 12', source: 'EMI installment', due: '2026-12-18', amount: 5387.46, stage: 'Upcoming', lead: 'This reminder: 1 day' },
    { ref: 'REM-000035', title: 'Property tax', source: 'Custom reminder', due: '2026-12-09', amount: 8200, stage: 'Due today', lead: 'User setting: 5 days' }
  ];
  const notes = [
    { ref: 'NTE-000011', title: 'Tax-saving checklist FY 2026-27', category: 'Tax', updated: '2026-12-02', linked: 'GOL-000003' },
    { ref: 'NTE-000012', title: 'Insurance renewal dates', category: 'Insurance', updated: '2026-11-18', linked: '' },
    { ref: 'NTE-000013', title: 'Questions for the bank about the home loan', category: 'Loans', updated: '2026-11-04', linked: 'EMI-000001' }
  ];
  const documents = [
    { ref: 'ATT-000041', name: 'December rent receipt.pdf', size: '182 KB', linked: 'TXN-000240', uploaded: '2026-12-01' },
    { ref: 'ATT-000040', name: 'Electricity bill Nov.pdf', size: '96 KB', linked: 'TXN-000243', uploaded: '2026-12-03' },
    { ref: 'ATT-000038', name: 'Home loan sanction letter.pdf', size: '1.2 MB', linked: 'EMI-000001', uploaded: '2026-04-10' },
    { ref: 'ATT-000036', name: 'Laptop invoice.jpg', size: '640 KB', linked: 'EMI-000002', uploaded: '2026-09-02' }
  ];
  const notifications = [
    { icon: 'bi-exclamation-octagon', tone: 'expense', title: 'Repayment overdue', text: 'Kiran Desai — ₹15,450.00 was due on 5 Dec.', time: '2 hours ago', unread: true },
    { icon: 'bi-pie-chart', tone: 'warning', title: 'Budget threshold passed', text: 'Dining and lifestyle reached 114% of ₹6,000.00.', time: 'Yesterday', unread: true },
    { icon: 'bi-camera', tone: 'info', title: 'November snapshot created', text: 'Your frozen snapshot for November 2026 is ready.', time: '5 Dec, 02:00', unread: true },
    { icon: 'bi-trophy', tone: 'income', title: 'Goal achieved', text: 'New laptop reached ₹90,000.00.', time: '30 Nov', unread: false },
    { icon: 'bi-download', tone: 'primary', title: 'Export ready', text: 'Transactions CSV is ready to download for 24 hours.', time: '28 Nov', unread: false },
    { icon: 'bi-shield-check', tone: 'muted', title: 'New sign-in', text: 'Chrome on Windows, Mumbai.', time: '27 Nov', unread: false }
  ];
  const recycle = [
    { ref: 'TXN-000229', kind: 'Transaction', title: 'Movie tickets', deleted: '2026-11-21', daysLeft: 42, by: 'You' },
    { ref: 'CON-000009', kind: 'Contact', title: 'Old landlord', deleted: '2026-10-30', daysLeft: 20, by: 'You' },
    { ref: 'BDG-000002', kind: 'Budget', title: 'Wedding gifts', deleted: '2026-10-14', daysLeft: 4, by: 'You' },
    { ref: 'NTE-000006', kind: 'Note', title: 'Old car service log', deleted: '2026-12-01', daysLeft: 52, by: 'You' }
  ];
  const snapshots = [
    { ref: 'SNP-000011', month: 'November 2026', generated: '05 Dec 2026, 02:00', by: 'System', version: 1, income: 117950, expense: 61284, savings: 56666, netWorth: 1934020.42, changed: false },
    { ref: 'SNP-000010', month: 'October 2026', generated: '05 Nov 2026, 02:00', by: 'System', version: 2, income: 112500, expense: 74120, savings: 38380, netWorth: 1871655.10, changed: true },
    { ref: 'SNP-000009', month: 'September 2026', generated: '05 Oct 2026, 02:00', by: 'System', version: 1, income: 115200, expense: 58930, savings: 56270, netWorth: 1832100.75, changed: false }
  ];
  const sessions = [
    { device: 'Chrome on Windows 11', ip: '49.36.xx.xx', place: 'Mumbai, IN', last: 'Active now', current: true },
    { device: 'Safari on iPhone', ip: '106.51.xx.xx', place: 'Mumbai, IN', last: '2 hours ago', current: false },
    { device: 'Edge on Windows 10', ip: '117.99.xx.xx', place: 'Pune, IN', last: '3 days ago', current: false }
  ];
  const loginHistory = [
    { event: 'Signed in', at: '2026-12-09 09:12', device: 'Chrome on Windows 11', ip: '49.36.xx.xx', result: 'Success' },
    { event: 'Email code verified', at: '2026-12-09 09:12', device: 'Chrome on Windows 11', ip: '49.36.xx.xx', result: 'Success' },
    { event: 'Wrong email code', at: '2026-12-09 09:11', device: 'Chrome on Windows 11', ip: '49.36.xx.xx', result: 'Failed' },
    { event: 'Signed out', at: '2026-12-08 22:40', device: 'Safari on iPhone', ip: '106.51.xx.xx', result: 'Success' },
    { event: 'Wrong password', at: '2026-12-07 07:58', device: 'Edge on Windows 10', ip: '117.99.xx.xx', result: 'Failed' }
  ];
  const myActivity = [
    { day: 'Today', items: [
      { icon: 'bi-pencil-square', tone: 'primary', text: 'Corrected amount on <b>TXN-000248</b>', time: '09:20' },
      { icon: 'bi-box-arrow-in-right', tone: 'muted', text: 'Signed in from Chrome on Windows 11', time: '09:12' } ] },
    { day: 'Yesterday', items: [
      { icon: 'bi-plus-circle', tone: 'income', text: 'Recorded expense <b>TXN-000248</b> — Weekly groceries', time: '19:45' },
      { icon: 'bi-paperclip', tone: 'info', text: 'Attached <b>ATT-000041</b> to TXN-000240', time: '18:02' },
      { icon: 'bi-trash', tone: 'expense', text: 'Moved <b>NTE-000006</b> to the Recycle Bin', time: '11:30' } ] }
  ];

  /* ---------- Administration data (non-financial only) ---------- */
  const users = [
    { ref: 'USR-000014', name: 'Rohan Sharma', email: 'rohan.s@mail.example', mobile: '+91 98200 ••• 21', role: 'Regular User', status: 'Active', locked: false, lastSignIn: '2026-12-09 09:12', created: '2026-03-02' },
    { ref: 'USR-000021', name: 'Priya Nair', email: 'priya.n@mail.example', mobile: '+91 99870 ••• 45', role: 'Basic tracker', status: 'Active', locked: false, lastSignIn: '2026-12-08 20:31', created: '2026-05-19' },
    { ref: 'USR-000022', name: 'Vikram Rao', email: 'vikram.rao@mail.example', mobile: '+91 90040 ••• 18', role: 'Regular User', status: 'Active', locked: true, lastSignIn: '2026-12-07 07:58', created: '2026-06-11' },
    { ref: 'USR-000025', name: 'Sneha Kulkarni', email: 'sneha.k@mail.example', mobile: '+91 98330 ••• 02', role: 'Regular User', status: 'Inactive', locked: false, lastSignIn: '2026-09-14 18:05', created: '2026-07-01' },
    { ref: 'USR-000027', name: 'Arjun Menon', email: 'arjun.m@mail.example', mobile: '+91 97690 ••• 77', role: 'Regular User', status: 'Active', locked: false, lastSignIn: '2026-12-06 12:44', created: '2026-08-23' },
    { ref: 'USR-000030', name: 'Fatima Shaikh', email: 'fatima.s@mail.example', mobile: '+91 99200 ••• 63', role: 'Basic tracker', status: 'Active', locked: false, lastSignIn: '—', created: '2026-12-01', pendingSetup: true },
    { ref: 'USR-000031', name: 'Daniel D’Souza', email: 'daniel.d@mail.example', mobile: '+91 98190 ••• 30', role: 'Regular User', status: 'Active', locked: false, lastSignIn: '2026-12-09 08:02', created: '2026-12-03' }
  ];
  const admins = [
    { ref: 'USR-000002', name: 'Neha Kapoor', email: 'neha.k@pmm.example', status: 'Active', grants: defaultAdminGrants.length, lastSignIn: '2026-12-09 10:05', created: '2026-02-14' },
    { ref: 'USR-000003', name: 'Imran Qureshi', email: 'imran.q@pmm.example', status: 'Active', grants: 8, lastSignIn: '2026-12-08 17:22', created: '2026-04-02' },
    { ref: 'USR-000004', name: 'Leena Joseph', email: 'leena.j@pmm.example', status: 'Inactive', grants: 5, lastSignIn: '2026-10-30 11:48', created: '2026-06-20' }
  ];
  const roles = [
    { slug: 'super-admin', name: 'Super Admin', type: 'super_admin', system: true, members: 1, desc: 'Every administration permission plus the Super Admin’s own private workspace. Exactly one account.' },
    { slug: 'admin', name: 'Admin', type: 'admin', system: true, members: 3, desc: 'Own-workspace permissions only. Administrative permissions come from per-Admin grants.' },
    { slug: 'regular-user', name: 'Regular User', type: 'regular', system: true, members: 5, desc: 'Every own-workspace financial and self-service permission.' },
    { slug: 'basic-tracker', name: 'Basic tracker', type: 'regular', system: false, members: 2, desc: 'Custom role. Loans, EMI, subscriptions, simulator, reconciliation and comparison reports switched off.' }
  ];
  const adminActivity = [
    { ref: 'ACT-008812', event: 'Signed in', user: 'Rohan Sharma (USR-000014)', at: '2026-12-09 09:12', safeRef: 'LGN-ok' },
    { ref: 'ACT-008811', event: 'Transaction created', user: 'Daniel D’Souza (USR-000031)', at: '2026-12-09 08:15', safeRef: 'TXN-000006' },
    { ref: 'ACT-008810', event: 'Password changed', user: 'Arjun Menon (USR-000027)', at: '2026-12-08 21:10', safeRef: '—' },
    { ref: 'ACT-008809', event: 'Export requested', user: 'Priya Nair (USR-000021)', at: '2026-12-08 20:40', safeRef: 'EXP-000122' },
    { ref: 'ACT-008808', event: 'Account locked', user: 'Vikram Rao (USR-000022)', at: '2026-12-07 07:59', safeRef: 'LGN-lock' }
  ];
  const auditLogs = [
    { ref: 'AUD-002144', event: 'admin.permission_granted', actor: 'Aarav Mehta (Super Admin)', subject: 'Imran Qureshi (USR-000003)', at: '2026-12-08 16:02', meta: 'key: admin.users.unlock' },
    { ref: 'AUD-002143', event: 'user.email_changed_by_super_admin', actor: 'Aarav Mehta (Super Admin)', subject: 'Arjun Menon (USR-000027)', at: '2026-12-06 11:20', meta: 'field: email' },
    { ref: 'AUD-002142', event: 'admin.permission_granted', actor: 'System (account creation)', subject: 'Leena Joseph (USR-000004)', at: '2026-06-20 10:05', meta: 'key: admin.users.view, source: default' },
    { ref: 'AUD-002141', event: 'user.status_changed', actor: 'Imran Qureshi (Admin)', subject: 'Sneha Kulkarni (USR-000025)', at: '2026-11-02 09:44', meta: 'to: inactive' },
    { ref: 'AUD-002140', event: 'settings.updated', actor: 'Aarav Mehta (Super Admin)', subject: '—', at: '2026-10-28 18:30', meta: 'keys: reminder.lead_days' }
  ];
  const adminLogins = [
    { user: 'Rohan Sharma (USR-000014)', event: 'Signed in', at: '2026-12-09 09:12' },
    { user: 'Vikram Rao (USR-000022)', event: 'Account locked', at: '2026-12-07 07:59' },
    { user: 'Vikram Rao (USR-000022)', event: 'Wrong password', at: '2026-12-07 07:58' },
    { user: 'Priya Nair (USR-000021)', event: 'Signed out', at: '2026-12-08 22:11' },
    { user: 'Daniel D’Souza (USR-000031)', event: 'Signed in', at: '2026-12-09 08:02' }
  ];
  const helpCategories = [
    { icon: 'bi-rocket-takeoff', name: 'Getting started', count: 4, module: 'dashboard' },
    { icon: 'bi-arrow-left-right', name: 'Transactions', count: 6, module: 'transactions' },
    { icon: 'bi-bank', name: 'Accounts and cards', count: 5, module: 'accounts' },
    { icon: 'bi-pie-chart', name: 'Budgets and goals', count: 4, module: 'budgets' },
    { icon: 'bi-cash-coin', name: 'Loans and EMI', count: 5, module: 'emi' },
    { icon: 'bi-camera', name: 'Snapshots and reports', count: 4, module: 'snapshots' },
    { icon: 'bi-shield-lock', name: 'Security and sign-in', count: 3, module: 'search' },
    { icon: 'bi-trash3', name: 'Recycle Bin', count: 2, module: 'recycle_bin' }
  ];
  const helpArticles = [
    { id: 'record-transaction', title: 'Recording income, expenses and transfers', category: 'Transactions', module: 'transactions', updated: '2026-11-20', published: true, author: 'Aarav Mehta' },
    { id: 'split', title: 'Splitting one payment across categories', category: 'Transactions', module: 'transactions', updated: '2026-11-20', published: true, author: 'Aarav Mehta' },
    { id: 'live-vs-frozen', title: 'Live Data and frozen monthly snapshots', category: 'Snapshots and reports', module: 'snapshots', updated: '2026-12-09', published: true, author: 'Aarav Mehta' },
    { id: 'emi-schedule', title: 'Reading your EMI schedule', category: 'Loans and EMI', module: 'emi', updated: '2026-10-02', published: true, author: 'Aarav Mehta' },
    { id: 'recycle', title: 'Restoring items from the Recycle Bin', category: 'Recycle Bin', module: 'recycle_bin', updated: '2026-09-14', published: true, author: 'Aarav Mehta' },
    { id: 'reconcile', title: 'Reconciling an account with your statement', category: 'Accounts and cards', module: 'reconciliation', updated: '2026-08-30', published: false, author: 'Aarav Mehta' }
  ];
  const settings = {
    general: { appName: 'Personal Money Management', timezone: 'Asia/Kolkata', currency: 'INR (₹)', fyStart: 'April' },
    otp: { length: 6, validity: 10, attempts: 5, resends: 3, window: 15 },
    password: { minLength: 10, lockAfter: 5, lockMinutes: 15 },
    reminders: { leadDays: 3, overdueRepeat: 2 },
    uploads: { maxMb: 10, types: 'PDF, JPG, PNG' }
  };

  /* Monthly series for charts (Jan–Dec 2026, fictional) */
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const series = {
    income: [108000, 110500, 121200, 112500, 112500, 118400, 112500, 116300, 115200, 112500, 117950, 112500],
    expense: [64200, 58900, 71500, 60800, 66300, 59200, 62900, 68400, 58930, 74120, 61284, 63971],
    netWorth: [1612000, 1648300, 1689000, 1714200, 1742600, 1781000, 1799400, 1818900, 1832100, 1871655, 1934020, 1968700]
  };

  return { today, ownModules, actionLabels, adminKeys, defaultAdminGrants, personas, institutions, accounts, cards, contacts, categories, tags, paymentMethods,
    transactions, corrections, budgets, goals, loans, emis, subscriptions, recurring, reminders, notes, documents, notifications, recycle, snapshots,
    sessions, loginHistory, myActivity, users, admins, roles, adminActivity, auditLogs, adminLogins, helpCategories, helpArticles, settings, months, series };
})();
