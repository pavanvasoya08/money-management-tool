# Phase 9A — Sales Order Management

Phase 9A adds one central sales order system for every channel: manual ERP orders, marketplace orders (from the
Phase 8C imports), own-website, offline and other orders. Platforms, seller accounts, GST registrations,
warehouses, products and variants all come from the existing masters — nothing is duplicated.

**Out of scope (later phases):** GST invoices, shipping labels, courier APIs, picking / packing, dispatch posting
and stock deduction (Phase 9B), delivery tracking (9C), returns, refunds and settlements (Phase 10), accounting,
GST filing and compliance (Phases 12–13). None of these are simulated; the order page shows the Fulfillment and
Invoices tabs as "Phase 9B" without data or buttons.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 1 new migration (000037): 13 sales_* tables
php bin/console db:seed          # sales_orders permissions (rewritten), manager / accountant defaults (once),
                                 # 4 approval workflows (inactive), 7 settings, 1 template, 12 guides
php bin/console app:check
```

The Phase 8C cron worker (`integrations:run`) now also turns validated marketplace imports into sales orders.
No new environment variables.

## Database (migration `2026_12_04_000037`)

| Table | Purpose |
|---|---|
| `sales_customers` | Customers: code, type (individual, business, marketplace, guest, other), name, business name, e-mail, mobile, GSTIN, normalized match keys, notes, status (active, inactive, merged), merged-into link |
| `sales_customer_addresses` | Any number of billing / shipping addresses (state → `gst_states`, PIN, country, default) |
| `sales_orders` | Header: unique order number, source, platform, seller account, external order id (unique per platform + seller account), import reference, unique idempotency key, customer and address snapshots, place of supply, GST registration, business activity, warehouse, dates, currency, order / payment / fulfillment status, all totals, supply type, tax status, calculation details (JSON), approval stage and reasons, pending change, marketplace total, imported-at, manually-modified and marketplace-cancelled flags, cancel data, optimistic `version`, audit columns |
| `sales_order_items` | Lines with product / variant, SKU, name, description, HSN and unit **snapshots**, quantity, unit and list price, price-override flag, discount, order-discount share, taxable value, tax applicability / inclusion / rate / cess / amount, tax source (config, override, missing) and override reason, marketplace price and tax, warehouse, tracks-inventory flag, fulfilled quantity |
| `sales_order_item_taxes` | Per-line CGST / SGST / IGST / cess rows |
| `sales_order_warehouse_allocations` | Per line and warehouse: quantity, status (planned, reserved, not reserved, released, fulfilled) and the Phase 7 reservation + reservation line it is linked to |
| `sales_order_status_history` | Every order, payment and fulfillment status change with reason and user |
| `sales_order_activity_history` | Every other event (creation, edits, approvals, reservations, documents, notes, marketplace updates) |
| `sales_order_imports`, `sales_order_import_items` | Import history per marketplace revision (created, already imported, update recorded, exception) |
| `sales_order_import_errors` | Exception queue (unmapped SKU, missing defaults, invalid data …) with a unique open key, attempts and resolution |
| `sales_order_documents` | Secure order documents (customer PO, marketplace, supporting, internal) |
| `sales_order_notes` | Comments and internal notes |

All amounts are DECIMAL(15,2), rates DECIMAL(7,4), quantities DECIMAL(18,4) — no FLOAT or DOUBLE. Foreign keys are
RESTRICT for masters, so customers with orders and orders themselves cannot be deleted. `down()` drops all 13 tables.

Changed existing code: `ReservationService::reserve()` accepts `no_expiry`; `OrderImportService::ingestPending()` /
`ingestOne()` now handle one import at a time (a failure marks only that import *needs review*);
`OrderIngestion` gets the 9A service registered at boot; `GstLinkRegistry` protects GST registrations used by orders;
user-facing "Phase 9" placeholders in Phase 7–8C pages now point to the sales module.

## Services (`app/Services/Sales/`)

- **`OrderCalculator`** — pure, exact integer arithmetic in paise and 1/10 000 units (no floats): line gross,
  % or fixed line discount, % or fixed order discount allocated by net line value (remainder on the last line),
  inclusive or exclusive tax, cess, CGST/SGST split (intra-state) or IGST, untaxed shipping and other charges,
  optional rounding to the rupee, and a reconciliation check that the header equals the lines.
- **`CustomerService`** — customers and addresses, GSTIN checksum, configurable duplicate rule (mobile / e-mail /
  GSTIN), merge only with explicit confirmation, marketplace buyers.
- **`SalesOrderService`** — the central service: `prepare()` validates and prices an order on the server (browser
  totals are never read), `create()`, `updateDraft()` (optimistic version check), `confirm()` with the approval
  stages, `transition()` (allowed transitions only, conditional `UPDATE … WHERE status = ?`), hold / release,
  processing / ready, reopen, payment status, cancellation, change requests for confirmed orders, warehouse
  allocation, reservation and release, notes, status and activity history.
- **`SalesOrderImportService`** — implements the Phase 8C `OrderIngestionInterface`: idempotent ingestion,
  exception queue, retry / ignore, import history.
- **`SalesDocumentService`**, **`SalesDashboardService`**, `App\Support\SalesView` (badges, customer-data masking).

## Behaviour

- **Order sources:** manual, marketplace, own website, offline, other. *Marketplace* orders can only be created by
  the import service.
- **Items:** changing the lines of a draft or of a change request needs `manage_order_items`; without it the
  existing lines are kept and only the header changes.
- **Pricing:** list price = standard selling price on the order date (variant, then product). A different price needs
  `override_pricing`; discounts need `manage_discounts`. A line or order discount above the limit (setting), a price
  below the minimum selling price, or a price / tax override makes the order an **exception** that needs approval.
- **Tax:** Phase 6 `TaxConfigService::resolve()` for the product / variant, GST registration and order date.
  Supply type from the GST registration's state vs the place of supply (shipping, else billing state). Missing
  configuration, an unknown place of supply or a non-INR currency set *tax review required*, which blocks
  confirmation until fixed or overridden (permission + reason + exception approval). Rates are never hard-coded;
  this is an order estimate, not a GST compliance engine.
- **Statuses:** order — draft, pending confirmation, confirmed, on hold, processing, ready for fulfillment,
  partially fulfilled, fulfilled, cancelled, rejected; payment — unpaid, partially paid, paid, payment pending,
  failed (refund statuses reserved for Phase 10); fulfillment — not started, pending, partially fulfilled,
  fulfilled, cancelled. Fulfilled states are set by dispatch in 9B.
- **Approvals (Phase 2 engine, four workflows seeded inactive):** `sales_order_exception`,
  `sales_order_confirmation` (value thresholds), `sales_order_modification` (changes to confirmed orders, including
  marketplace corrections), `sales_order_cancellation`. Self-approval is blocked by the engine. Confirmation runs
  exception → value stage → finalize.
- **Inventory:** confirming reserves stock through the Phase 7 `ReservationService` — one reservation per
  warehouse referencing the order number, linked back to each allocation. Free stock is checked under the
  reservation service's lock, so concurrent confirmations cannot over-reserve. Already reserved allocations are
  skipped (never twice). If reservation fails after approval, the order returns to draft with the reason. Release on
  cancellation, change or manually. No stock movement, no second ledger.
- **Changes to confirmed orders:** validated and priced at request time, stored as a pending change, applied after
  the modification approval in one transaction (release, replace lines, re-reserve) and marked *manually modified*.
  The `not_allowed` setting disables this.
- **Cancellation:** drafts / rejected at once, pending by withdrawing the request, confirmed via approval; releases
  reservations, keeps external references and history, creates no refund, deletes nothing.
- **Marketplace imports:** one order per platform + seller account + external order id (unique) and per import
  idempotency key; GST registration and warehouse from the seller account defaults; buyer as a marketplace customer
  with only the data the marketplace shares; marketplace prices, discounts and total kept; payment status mapped;
  later revisions are recorded (never applied over the order); a marketplace cancellation is flagged for a person;
  unmapped SKUs and missing defaults go to the exception queue; retry re-validates the Phase 8C import first.
  Optional automatic confirmation for imports that pass every check.
- **Customer data:** names need `view_customer_details`; mobile, e-mail and address need
  `view_customer_sensitive_fields` **and** a field rule that shows the real value — otherwise masked on pages and
  in CSV, and mobile search is disabled. Contact data is never written to the activity log.

## UI

Sales dashboard (counts, value without calling it revenue, per channel / seller account, payment status, recent
orders, attention bar) · Sales orders (server-side paging, search by order no., external id, customer, mobile,
SKU, product, platform, seller account; all filters; CSV / Excel export) · New order / edit draft / request change
(reusable line editor, addresses loaded per customer) · Order page with 10 tabs · Customers (list, add / edit,
addresses, duplicates, merge) · Order imports (queue, exception queue with retry / ignore, history) · Sales settings.

## Permissions (`sales_orders`, Phase 2 engine)

`view_dashboard, view, view_all, view_own, view_assigned, create, edit_draft, edit_confirmed, confirm, manage_status,
hold, release_hold, cancel, approve_cancellation, approve_orders, manage_customers, view_customer_details,
view_customer_sensitive_fields, manage_order_items, manage_discounts, override_pricing, override_tax,
manage_warehouse_allocation, reserve_stock, release_reservation, import_marketplace_orders, retry_import,
view_import_errors, manage_documents, export, view_history`. Retired placeholder actions are pruned.
Record scope: own (`created_by`) or assigned seller accounts (`seller_account_id`). Fields: order amount, customer
name, phone, e-mail, address, GSTIN. Defaults (released once): **Manager** — create, edit drafts, confirm, status,
hold, cancel, customers, discounts, allocation, reservation, imports, documents, export (own + assigned scope, no
sensitive customer fields, no overrides, no approvals); **Accountant** — dashboard, view all, customer names, export,
history. Templates: *Sales manager* (updated) and *Sales operator* (new).

## Tests

- `tests/Integration/SalesOrderTest.php` — 14 tests: exact calculator and reconciliation, customers / addresses /
  duplicates / merge, manual orders with multiple items, variants, snapshots, intra / inter-state tax and
  validation, missing tax and override (permission, reason, approval, no self-approval), discount limit and price
  rules, confirmation with reservation (no duplicate, no stock deduction), high-value approval, failed reservation,
  withdrawn approval, rejection and reopen, lines kept without `manage_order_items`, multi-warehouse allocation and release, transitions / hold / payment / history / stale
  update, cancellation with approval and release, approved change with re-reservation, record scope and field
  masking, dashboard (order value ≠ revenue), marketplace import idempotency / revisions / cancellation flag /
  unmapped SKU exception / queue / ignore, concurrent confirmations cannot over-reserve.
- `tests/Feature/SalesSecurityTest.php` — 3 tests over real HTTP: every page and tab renders, server-side totals
  (posted totals ignored), CSRF, marketplace source refused, confirm over HTTP, viewer 403, accountant masking in
  pages and CSV, manager record scope (404), deny override on export.
- Full suite: **261 tests passed, 0 failed** (SQLite), Phases 1–8C included.
- Updated: Phase 8C ingestion contract test (9A service registered, restored after the test), Amazon order import
  now becomes a sales order, settings / workflow / template / category counts.

## Help & User Guide

New category **Phase 9A – Sales Order Management** with 12 guides and 20 real annotated screenshots from a demo
database (customers, manual orders in every state, approvals, a two-warehouse reservation, an Amazon import with an
unknown place of supply, and two import exceptions).

## Known limitations (honest list)

- Shipping and other charges are not taxed; GST on charges and invoice-level rules come with invoices / Phase 13.
- Order value is not revenue; there are no invoiced, paid or outstanding amounts until payments and invoices exist.
- Marketplace buyer data is limited to what Phase 8C stores (Shopify and Amazon share no buyer name or address in
  the Phase 8C imports), so many marketplace orders need a place-of-supply review before confirmation.
- No live marketplace was contacted; marketplace orders in tests and screenshots come from the labelled Phase 8C
  test fixtures.
- Concurrency of reservations relies on the Phase 7 reservation lock; the concurrency test is sequential
  (SQLite in-process), not two parallel database connections.
- Approval amounts are passed to the Phase 2 engine as a float (its existing API) for threshold comparison only;
  stored money is always DECIMAL.
