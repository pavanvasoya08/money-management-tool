# Business Finance & E-commerce ERP

A secure, modular ERP for multi-partner e-commerce businesses, built on a lightweight custom PHP MVC framework (no Laravel/WordPress).

**Current status: Phase 10B of 15 — refunds and credit / debit notes.**

| | |
|---|---|
| Language | PHP **8.5+** (strict types everywhere) |
| Database | MySQL **8.0+** via PDO (prepared statements only) |
| Frontend | HTML5, CSS3, vanilla JavaScript, Bootstrap 5.3, Lucide icons, Chart.js 4 |
| Tooling | Composer (autoloading + platform checks). **No third-party runtime packages.** |

- 📘 [Installation guide](docs/INSTALLATION.md) — requirements, MySQL, `.env`, migrations, Super Admin, local dev, production
- ✅ [Phase 1 report](docs/PHASE-1.md) — completed features, test results, PHP 8.5 verification
- ✅ [Phase 2 report](docs/PHASE-2.md) — Control Center features, security test results
- ✅ [Phase 3 report](docs/PHASE-3.md) — partners, capital ledger, profit sharing, reports, test results
- ✅ [Phase 4 report](docs/PHASE-4.md) — update steps, GST registrations, GSTIN validation, mappings, documents, approvals, reports, test results
- ✅ [Phase 5 report](docs/PHASE-5.md) — **update steps (incl. `key:generate`)**, bank accounts, ledger, transfers, statements, CSV import, reconciliation, reports, test results
- ✅ [Phase 7 report](docs/PHASE-7.md) — **update steps**, warehouses, locations, stock ledger, opening stock, inward/outward, transfers, adjustments, batches, serials, reservations, FIFO / weighted average, reports, test results
- ✅ [Phase 9A report](docs/PHASE-9A.md) — **update steps**, customers, manual and marketplace orders, server-side pricing and GST, statuses, approvals, stock reservation, cancellation, imports and exceptions, test results
- ✅ [Phase 9B report](docs/PHASE-9B.md) — **update steps**, GST invoices with numbering per GSTIN, PDFs and approvals, picking, packing, dispatch with stock deduction through the inventory ledger, manual tracking, partial fulfillment, delivery confirmation, test results
- ✅ [Phase 9C report](docs/PHASE-9C.md) — **update steps (cron `reports:run`)**, sales dashboard and metric definitions, 26 reports, platform / product / customer / tax / discount analytics, estimated profitability methodology, exports, scheduled reports, reconciliation checks, test results
- ✅ [Phase 10B report](docs/PHASE-10B.md) — **update steps**, refund eligibility and requests, approvals, payment recording and maker-checker confirmation, bank-linked, marketplace and gateway refunds, credit and debit notes with numbering per GSTIN, dashboard, 11 reports, test results
- ✅ [Phase 10A report](docs/PHASE-10A.md) — **update steps**, return requests against orders, eligibility, approvals, manual pickup, receiving, inspection, stock through the inventory module (quarantine, damaged, defective, restock), dashboard, reports, test results
- ✅ [Phase 8C report](docs/PHASE-8C.md) — **update steps (cron worker, HTTPS, APP_URL)**, Shopify / WooCommerce / Amazon SP-API adapters, authorization, mapping, inventory and order sync, webhooks, jobs and retries, test results
- ✅ [Phase 8B report](docs/PHASE-8B.md) — **update steps (incl. `key:generate --credentials`)**, seller accounts, mappings and defaults, encrypted credentials and rotation, user assignments, activation approval, test results
- ✅ [Phase 8A report](docs/PHASE-8A.md) — **update steps**, platform master, categories, configuration and capabilities, GST / business / warehouse mappings, documents, notes, history, test results
- ✅ [Phase 6 report](docs/PHASE-6.md) — **update steps**, products, variants, SKUs, pricing history, GST/HSN, suppliers, supplier bank details, product-supplier mapping, reports, test results
- 🏛️ [Architecture](docs/ARCHITECTURE.md) — folder layout, request lifecycle, authorization model, how to add a module

## Quick start (local)

```bash
composer install
cp .env.example .env            # set DB_* and APP_ENV=local, APP_DEBUG=true, SESSION_SECURE_COOKIE=false
php bin/console key:generate    # writes APP_KEY (encrypts bank account numbers; back it up, never change it)
php bin/console key:generate --credentials   # writes CREDENTIALS_KEY (encrypts seller-account API credentials)
php bin/console app:check       # verifies PHP version, extensions, permissions, DB, APP_KEY
php bin/console migrate
php bin/console db:seed
php bin/console admin:create    # creates the first Super Admin (password typed hidden)
php -S 127.0.0.1:8000 -t public server.php
```

Open http://127.0.0.1:8000 and sign in.

## What Phase 1 delivers

- **Authentication** — login, logout, forgot/reset password (single-use, expiring, hashed tokens), change password, secure remember-me (rotating split tokens), idle & absolute session timeouts, failed-login tracking, temporary account lockout, per-IP throttling, password strength policy.
- **Users & roles** — create, edit, activate/deactivate, assign multiple roles, admin password reset (forces change at next sign-in), login history. Five initial roles (Super Admin, Partner, Accountant, Manager, Viewer); the schema supports unlimited custom roles.
- **Centralized authorization** — one `Gate` decides every permission (`module.action`), with role grants, per-user allow/deny overrides (optionally expiring), record-level data scopes and GST/bank/platform/partner constraints ready for Phase 2. Controllers never check role names.
- **Audit trail** — append-only activity log of sign-ins, failures, lockouts, user/role/status/password changes, settings changes and denied access, with IP and user agent.
- **Admin dashboard** — responsive ERP shell with sidebar, breadcrumbs, notifications, profile menu, and real system data only (users, sign-ins, activity). Future modules appear as disabled “Soon” items.
- **Settings** — app name, company, timezone, date format, page size, lockout, password length, idle timeout, remember-me and reset-link durations.
- **Security** — CSRF on every state-changing request, output escaping, strict CSP, secure cookies, session fixation protection, production-safe errors with reference IDs, secrets redacted from logs.

## What Phase 2 adds

- **Super Admin Control Center** (`/admin`, never delegable): 14 sections covering users, roles, module and action permissions, data and field visibility, resource assignments, approval workflows, templates, access preview, sessions, audit and security settings.
- **Users**: suspend, expiry date, IP and sign-in-hour restrictions, force logout, soft delete and restore, and an 8-tab profile.
- **Roles**: unlimited custom roles; duplicate, copy, and delete safely with user reassignment.
- **Permissions**: 21 modules × module-specific actions in a searchable matrix, plus explicit per-user Allow / Deny / Inherit with expiry.
- **Data access**: 9 record-level scopes applied in SQL; unauthorized IDs return 404.
- **Field access**: hidden / masked / visible / read-only / editable, enforced in pages, CSV export and the JSON API.
- **Approval engine**: multi-level, amount-based, sequential, with self-approval blocked and history kept.
- **Structured audit**: old and new values, affected user and role, IP and device; filterable.

## What Phase 3 adds

- **Partners:** unlimited partners with unique IDs, profiles (11 tabs), PAN validation, suspend/archive, private documents and 1:1 login linking.
- **Capital register:** contributions, withdrawals and adjustments as separate entries, going draft → approval (Phase 2 engine) → posting. Posted entries are corrected only by reversal.
- **Capital ledger:** debit/credit lines with running, opening and closing balances from posted entries only, in exact `DECIMAL` / integer-paise maths. Withdrawals are limited to eligible capital.
- **Profit sharing:** effective-dated, 100%-validated, non-overlapping and history-preserving, and independent of capital.
- **Reports:** 8 partner reports with CSV, Excel and PDF export, plus dashboard widgets. All respect record and field permissions.
- **Accounting foundation:** an idempotent posting queue ready for Phase 12.

## What Phase 4 adds

- **GST registrations:** an unlimited register with server-side GSTIN validation (state code, PAN/TAN segment, entity number, check character), duplicate protection and an official state master.
- **Profile (8 tabs):** details, partner associations (many-to-many with dates and history), business activities, principal and additional places of business, secure documents, per-registration settings and history.
- **Lifecycle:** pending verification, active, inactive, suspended, cancelled; archive instead of delete. Approval workflows for new registrations, key-detail changes and cancellations.
- **Dashboard and 7 reports** with CSV, Excel and PDF export, all limited by record scope and field rules.
- No tax calculation, filing or GST portal connection; a valid format is never presented as an official verification.

## What Phase 5 adds

- **Bank accounts:** unlimited accounts with encrypted, masked account numbers (full number only with its own permission, every reveal logged), duplicate detection per IFSC, statuses from draft to closed, and partner, GST and business-activity mappings with dates and history.
- **Central joint funding account:** one designated account, changed through a controlled process, showing partner contributions received (linked to Phase 3 capital), transfers out and the available balance.
- **Ledger:** deposits, withdrawals, bank charges, interest and adjustments in exact decimals. Balances are calculated from posted entries only, posting is locked and never duplicated, negative balances are refused unless an overdraft is configured, and posted entries are corrected only by reversal.
- **Internal transfers:** both sides posted together under one reference, with approval and two-sided reversal; never counted as income or expense.
- **Statements and reconciliation:** statement upload, CSV import with column mapping, preview and duplicate detection (no entries are created), and reconciliation with suggestions, manual matching, history and approved reopening.
- **Dashboard and 11 reports** with CSV, Excel and PDF export, all limited by record scope and field rules.
- No bank API and no automatic bank synchronisation. Banking passwords, PINs, OTPs and card credentials are never stored.

## What Phase 6 adds

- **Product catalogue:** unlimited products of any type with nested categories, brands, variant attributes and variants. Each product and variant has its own SKU (generated from configurable patterns, unique and never reused), a GS1-checked barcode, images and documents. There is no delete: products are archived and can be restored.
- **Pricing with history:** standard, minimum, maximum, wholesale, marketplace, purchase and supplier prices with effective dates. New prices never overwrite old ones, and any date's price can be looked up.
- **GST / HSN:** dated HSN/SAC, rate, tax category and applicability per product, variant or GST registration. Rate, category and HSN/SAC masters are editable, including the retired 12 % and 28 % slabs kept for history. Codes are checked for format only; there is no tax filing.
- **Suppliers:** GSTIN/PAN format checks with duplicate rules, contacts, addresses, payment terms, documents and statuses. Supplier bank details are encrypted, masked, approved before use and kept separate from company bank accounts.
- **Product–supplier mapping:** many-to-many, optionally per variant, with supplier codes, order quantities, lead times, purchase prices and an explicitly chosen preferred supplier.
- **Payment references:** a supplier can be linked to existing posted bank withdrawals. Nothing is posted.
- **GST-registration and business-activity mappings** for products and suppliers.
- **Two dashboards and 18 reports** with CSV, Excel and PDF export. Everything is limited by record scope and field rules, and 11 optional approval workflows cover sensitive changes.

## What Phase 7 adds

- **Warehouses and storage locations:** unlimited warehouses of editable types with GST-registration and business-activity mappings, assigned users, and safe deactivate, archive and delete rules. Locations nest up to six levels, and circular nesting is refused.
- **Immutable stock ledger:** every quantity and value comes from posted movements.
  - Posting is transactional and row-locked, and duplicates are refused through unique posting keys.
  - Corrections are reversals or adjustments.
  - Balance summaries can be reconciled with the ledger.
- **Stock documents:** opening stock, inward (purchase receipts, customer returns with condition) and outward (dispatches, supplier returns, write-offs, consumption). All go through optional approval and support unit conversion.
- **Transfers:** in-transit stock, partial receipts and loss write-offs, plus location moves.
- **Adjustments:** physical counts with recount protection and condition changes.
- **Batches, expiry and serials:** batches with expiry and FEFO picking, unique serial numbers with full history.
- **Reservations:** stock held for orders or requirements, kept out of available stock.
- **Valuation:** FIFO cost layers or weighted average cost in exact decimals, with revaluation through approval. No journal entries.
- **Monitoring and reports:** low-stock monitoring with suggested reorder quantities and preferred suppliers, a dashboard and 20 reports with export.
- **Access control:** warehouse record scope, cost and contact field rules, and 10 optional approval workflows.

## What Phase 8A adds

- **Platform master:** unlimited sales channels (marketplaces, online stores, social commerce, B2B, own website, offline) with code, logo, editable category, website, country, currencies and languages. Nothing is hard-coded.
- **Configuration:** supported currencies, languages, time zone, date and number formats, a reference prefix, platform-specific settings (credentials refused) and a capability register that can only mark a capability *operational* once the ERP implements it.
- **Mappings:** dated links to existing GST registrations, business activities, partners and warehouses, plus a default business currency. These are scopes, never ownership or profit sharing.
- **Lifecycle:** under configuration → active ↔ inactive, controlled archiving with warnings and confirmation, restore; platforms are never deleted. Every change is in an insert-only history.
- **Documents and notes:** private, content-checked documents with logged downloads; notes visible to everyone, note managers or only the author.
- **Dashboard, export and access:** an e-commerce dashboard without fake sales figures, CSV / Excel / PDF export, platform record scope and field rules. Seller accounts and credentials arrive in Phase 8B, integrations in Phase 8C.

## What Phase 8B adds

- **Seller accounts:** any number of stores / seller registrations under each Phase 8A platform (Amazon account 1 and 2, Flipkart, own web store …) with code, external seller ID, store, region, currency, time zone and opening date. Codes and platform seller IDs are unique; accounts are never deleted.
- **Mappings and defaults:** dated links to several GST registrations, business activities, partners and warehouses, a default GST registration, default inventory warehouse and business currency — scopes only, never ownership or profit sharing.
- **Configuration:** display name, order and invoice prefixes, integration preferences (saved, clearly marked as not active yet) and a connection status that is never "connected" without a verified integration; "credentials expired" follows the expiry dates.
- **Encrypted credentials:** API keys, secrets, tokens, client and merchant IDs encrypted with AES-256-GCM under `CREDENTIALS_KEY` (outside the database), never shown again, masked, rotated as new versions, revoked by erasure, never logged or exported. Login passwords, PINs and OTPs are refused.
- **Access:** per-account user assignments with access levels (edit, configuration, credentials, documents, export) on top of the Phase 2 permissions and record scope; credentials need an explicit credential assignment.
- **Lifecycle:** under setup → (optional approval) → active ↔ inactive, controlled archive that erases credentials, restore; documents, insert-only history, dashboard, settings and export.

## What Phase 8C adds

- **Real adapters** behind one adapter interface: Shopify Admin API (GraphQL 2026-10, OAuth with expiring tokens), WooCommerce REST API v3 (consumer key / secret over HTTPS) and Amazon Selling Partner API (Login with Amazon; Listings Items 2021-08-01, Orders v2026-01-01). Flipkart, Meesho and other platforms without a public seller API are listed as not supported — never simulated.
- **Authentication:** OAuth state (hashed, single-use, user-bound, 10 minutes), Shopify callback HMAC, token refresh before expiry, failure tracking, reauthorization and removal; tokens encrypted with the Phase 8B vault and never shown or logged.
- **HTTP layer:** HTTPS only, timeouts, retries with exponential backoff, Retry-After / throttle handling, error normalization, masked request logs and API health.
- **Product mapping:** imported listings, exact-SKU suggestions (no name matching), approval, duplicate prevention, history and an unmapped report. ERP master data is never overwritten.
- **Inventory sync:** available-to-sell from the Phase 7 ledger (sellable − expired − on hold − reserved, mapped warehouses only) minus safety stock, capped, never negative; compare-and-set where supported; a conflict queue instead of silent overwrites; no stock movements.
- **Order sync:** idempotent, validated imports with encrypted buyer data and raw payloads, waiting in a pending-import queue for the Phase 9 ingestion interface.
- **Webhooks, jobs and errors:** signed, deduplicated webhooks; background jobs via cron with locks, cancel, retry and recovery; a failed-sync queue, retry management, logs with filters and export.

## What Phase 9A adds

- **One sales order system** for manual, marketplace, website, offline and other orders, using the existing platforms, seller accounts, GST registrations, warehouses, products and variants.
- **Customers:** individuals, businesses, marketplace buyers and guests with several billing / shipping addresses, GSTIN checks, a configurable duplicate check and merge only after confirmation; contact data masked by permission.
- **Orders:** item snapshots (name, SKU, HSN, unit, price, tax), line and order discounts, shipping and other charges, rounding — all recalculated on the server with exact decimal arithmetic; browser totals are ignored.
- **Tax:** rates from the Phase 6 tax configuration, CGST + SGST or IGST by place of supply; missing configuration blocks confirmation until fixed or overridden with approval. Not a GST compliance engine.
- **Statuses and approvals:** separate order, payment and fulfillment statuses with controlled transitions and full history; exception, high-value, modification and cancellation approvals with no self-approval.
- **Stock:** confirming reserves stock through the Phase 7 reservations (multi-warehouse, never twice, released on cancellation) — no stock deduction and no second ledger.
- **Marketplace imports:** validated Phase 8C imports become orders idempotently; unmapped SKUs and missing defaults go to an exception queue with retry; marketplace updates never overwrite ERP corrections.
- **Dashboard and list:** counts and order value (never called revenue), channel and seller-account summaries, search, filters and masked CSV / Excel export.

## What Phase 9B adds

- **GST invoices from orders:** snapshots of the order, tax from the Phase 6 configuration on the invoice date, CGST + SGST or IGST, partial invoicing when enabled, no quantity invoiced twice; Draft → Pending approval → Approved → Posted, immutable once posted, cancellation and reversal by approval.
- **Numbering:** series per GSTIN and financial year with prefix, suffix and reset policy; the number is taken at posting with an atomic counter, never reused; numbering changes need approval.
- **PDF:** professional A4 invoice (HSN, tax split, amount in words, bank details, terms, signature) generated once at posting and stored with a checksum; configurable templates.
- **Fulfillment:** picking lists by location with FEFO suggestions, SKU verification, batches, serials, short-pick and expired-batch approvals; packing into several packages; partial fulfillment at every step.
- **Dispatch:** stock is deducted exactly once through a Phase 7 outward document and only the dispatched part of the reservation is fulfilled; cancellation before pickup reverses it.
- **Tracking and delivery:** manual tracking with 11 statuses and history, provider tracking links, delivery confirmed only by a user with proof of delivery. No live courier integration is claimed.
- **Permissions:** `sales_invoices`, `sales_fulfillment`, `sales_dispatch` with warehouse scope for operators and masked amounts.

## What Phase 9C adds

- **Sales dashboard:** order counts by status, committed sales values (order value is never called revenue), posted invoice values, payment status *as recorded*, dispatch and delivery figures, rates and top lists — each with a written definition.
- **26 reports** with date, financial-year and business filters: daily to FY, order and invoice registers, product, variant, category, brand, customer, platform, seller account, GSTIN, warehouse, status, cancellations, fulfillment, dispatch, delivery, discounts, tax, HSN, outstanding invoices, profitability.
- **Analytics:** platform contribution with drill-down, best and slow sellers, new vs returning customers and configurable segments, trends by day / week / month / quarter / FY with period comparison, stored-tax CGST / SGST / IGST and HSN summaries.
- **Estimated profitability** from the inventory cost of dispatched goods — clearly marked as an estimate; fees, settlements and net profit are later phases.
- **Exports and schedules:** CSV, Excel, PDF and print with field rules, masking, formula guard and audit; scheduled reports built per recipient with their own permissions (no e-mail without a configured service).
- **Reconciliation:** ten read-only consistency checks across orders, invoices, dispatches, deliveries and reservations.

## What Phase 10A adds

- **Return requests** against dispatched order lines — full, partial and several returns per order, never more than was dispatched minus earlier returns; reasons from an editable master.
- **Workflow** with server-checked statuses and history: requested → approved (directly or through the amount-based approval workflow) → pickup (recorded manually) → received → inspected → completed.
- **Inspection** per receipt: sellable, damaged, defective, missing parts, needs repair, further inspection, non-resellable or rejected — with partial acceptance.
- **Inventory:** completing an inspection posts one customer-return stock document through the Phase 7 service; sellable goods wait in quarantine until an authorised restock; damaged and defective goods never become available; rejected goods are not taken into stock; duplicates are blocked and reversals never delete movements.
- **Dashboard, 8 reports, CSV / Excel exports** with value and customer-data rules, documents, notes and audit. Refunds and credit notes arrive in Phase 10B.

## What Phase 10B adds

- **Refund requests** for accepted return quantities, paid cancelled orders and approved price adjustments — full, partial and several per order; every amount computed on the server from the invoice (or order) lines and never above the refundable balance (invoice + debit notes − refunds − credit notes settled otherwise).
- **Approvals** directly or through the amount-based *Refund request approval* workflow; no self-approval; the balance is re-checked on approval.
- **Payments:** recorded per channel (bank transfer, UPI, gateway, marketplace, cash) and **confirmed by a second person**; bank-paid refunds become Phase 5 bank withdrawals (approval, balance check, ledger, reconciliation) and are confirmed only once posted; marketplace and gateway refunds never create a bank entry; failed payments stay visible and are retried; bank reversals reverse the refund payment.
- **Credit and debit notes** against posted invoices with the invoice's snapshots and tax rows, approval, numbering per GSTIN / note type / financial year (atomic counter, never reused), PDF, controlled cancellation; debit notes unique per adjustment reference.
- **Dashboard and 11 reports** with CSV / Excel exports, masking and audit. No GST returns or accounting entries (Phases 12–13).

## Help & User Guide

An in-app manual for Phases 1–10B (197 guides, annotated screenshots, search, FAQs) is available to every signed-in user under **Help & User Guide**. Managing it uses the `documentation.*` permissions. See [docs/HELP-GUIDE.md](docs/HELP-GUIDE.md).

## Commands

```bash
php bin/console help
php bin/console migrate [--pretend]     # --pretend prints the MySQL DDL without running it
php bin/console migrate:status
php bin/console migrate:rollback [--step=N]
php bin/console db:seed
php bin/console admin:create [--name="…" --email=… --generate-password]
php bin/console app:check
php tests/run.php [filter]              # automated tests (needs pdo_sqlite + curl, no MySQL)
```

## Roadmap

1. Project setup & authentication ✅
2. Super Admin complete control system ✅
3. Partner management & capital ✅
4. GST registrations ✅ · 5. Bank accounts ✅ · 6. Products & suppliers ✅ · 7. Inventory ✅ · 8. E-commerce platforms (8A platform master ✅, 8B seller accounts ✅, 8C integrations ✅) · 9. **Sales & orders** (9A sales order management ✅, 9B invoicing, dispatch & fulfillment ✅, 9C sales analytics & reports ✅) · 10. Returns, refunds & settlements (10A sales returns ✅, 10B refunds & credit/debit notes ✅ ← current, 10C settlements) · 11. Expenses & purchases · 12. Accounting · 13. GST & tax · 14. Dashboard & financial reports · 15. Automation, audit & deployment
