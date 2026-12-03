# Phase 9B — Invoicing, Dispatch & Fulfillment

Phase 9B extends the Phase 9A sales orders with GST invoices, warehouse picking and packing, dispatch with stock
deduction, manual shipment tracking and delivery confirmation. Orders, customers, products, warehouses,
reservations and the stock ledger are **not** recreated — everything links to the existing records.

**Out of scope (later phases):** returns, refunds, credit / debit note documents (only a reference is recorded on
reversal — Phase 10), settlements, commissions, payment reconciliation, accounting (Phase 12), GST returns,
e-invoicing / IRN, e-way bills and ITC (Phase 13), and live courier integrations. Courier booking, courier labels
and live tracking are **not** simulated: providers use a manual adapter and every tracking update is entered by a
person.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 2 new migrations: 000038 (21 sales_* tables), 000039 (sales_orders.fulfillment_stage)
php bin/console db:seed          # 3 modules (sales_invoices, sales_fulfillment, sales_dispatch) and their permissions,
                                 # accountant / manager defaults (once), 10 approval workflows (inactive),
                                 # 3 settings, 2 permission templates, 10 guides
php bin/console app:check
```

No new environment variables and no new Composer packages. Invoice PDFs and fulfillment documents are stored under
`storage/uploads/sales-invoices` and `storage/uploads/sales-fulfillment` (same protection as other uploads).

After updating:

1. **Invoicing → Invoice Series** — create one series per GSTIN (e.g. prefix `MHS/{FY2}/`, 4 digits, restart every
   financial year). Invoices cannot be posted without one.
2. **Invoicing → Invoice Templates** — optional title, terms, signature and bank details for the PDF.
3. **Fulfillment & Dispatch → Shipping Providers** — add your couriers (optional tracking-page link with `{awb}`).
4. **Sales → Sales Settings** — *Allow partial invoicing*, *Default invoice terms*, *Require a posted invoice before
   dispatch*.
5. **Control Center → Approval workflows** — activate the Phase 9B workflows you need (all are seeded inactive, which
   means "approved automatically").
6. Give warehouse staff the *Warehouse operator* template and assign their warehouses (record scope "assigned").

## Database (migrations `2026_12_05_000038` and `000039`)

| Table | Purpose |
|---|---|
| `sales_invoice_series` | Series per GST registration and document type (tax invoice / bill of supply): prefix, suffix, digits, reset policy, start number, default flag, status, pending numbering change and its approval |
| `sales_invoice_series_counters` | Last number per series and period (financial year or `ALL`) — unique (series, period) |
| `sales_invoice_series_history` | Every series creation and change with old / new values |
| `sales_invoice_templates` | PDF title, accent colour, header / footer notes, terms, signature, bank account |
| `sales_invoices` | Header: number (unique per GSTIN), sequence (unique per series + FY), FY, date, order, customer, seller account, platform, GSTIN, supplier / customer / billing / shipping snapshots, encrypted bank snapshot, place of supply, supply type, currency, all totals (DECIMAL), tax status, calculation JSON, terms, notes, status, approval stage, approved / posted / cancelled / reversed by and at, credit note reference, PDF file + SHA-256, optimistic `version`, audit columns |
| `sales_invoice_items` | Line snapshots (SKU, name, HSN, unit, qty, price, discount, taxable, tax applicability / rate / cess / amount, tax source: config, order override, override, missing) linked to the order item |
| `sales_invoice_item_taxes` | CGST / SGST / IGST / cess per line |
| `sales_invoice_documents` | Reserved for invoice attachments |
| `sales_invoice_history` | Every invoice event (created, edited, submitted, approved, posted, PDF viewed / downloaded, cancelled, reversed) |
| `sales_picking_tasks` | Picking lists per order and warehouse: number, picker, status, date, discrepancy flag, approval stage, verified by / at |
| `sales_picking_items` | Per allocation: location, batch, required / reserved / picked quantity, serials, discrepancy reason, expired-batch exception, suggestion |
| `sales_packing_records` | Packages: unique reference, package number per order, type, weight, dimensions (DECIMAL), status, packed by / at |
| `sales_packing_items` | Package contents per picking line with serials |
| `sales_shipping_providers` | Couriers / transporters: code, type, adapter (`manual`), tracking URL template, contacts, status |
| `sales_dispatches` | Dispatch: unique number, order, invoice, warehouse, provider, mode, AWB, tracking number, dates, shipping charges, status, approval stage, unique `posting_key`, unique `inventory_entry_id`, receiver and delivery notes |
| `sales_dispatch_packages` | Packages on a dispatch — unique `active_key` keeps a package on one active dispatch only |
| `sales_dispatch_items` | Dispatched quantities with location, batch, serials, reservation line and stock-document line |
| `sales_shipments` | One per dispatch: tracking status (11 values), URL, expected / actual dates, last event |
| `sales_shipment_tracking_history` | Every tracking event (manual or system) with time (UTC), location, notes, user |
| `sales_fulfillment_history` | Picking, packing and dispatch events per order |
| `sales_fulfillment_documents` | Package images, proof of delivery, courier receipts (secure store, SHA-256) |

`sales_orders.fulfillment_stage` holds the detailed stage (pending, picking, partially picked, picked, packing,
packed, ready for dispatch, partially dispatched, dispatched, delivered, failed, cancelled). The 9A
`fulfillment_status` (not started / pending / partially fulfilled / fulfilled / cancelled) is unchanged.

## Invoices

- Created only from orders that are confirmed / processing / ready / partially fulfilled / fulfilled with no tax
  review open. Everything is recalculated on the server with `OrderCalculator`; browser totals are ignored.
- Tax rates come from the Phase 6 tax configuration **on the invoice date** (an approved order override is kept).
  Missing configuration marks the draft *tax review required* — it cannot be submitted until an authorised
  per-line override (rate + reason) is entered, which then needs the *Invoice tax override* approval.
- CGST + SGST or IGST from the GSTIN state and the place of supply; unknown place of supply is a review item.
- Partial invoicing only when *Allow partial invoicing* is on; drafts, pending, approved and posted invoices all
  count, so a quantity can never be invoiced twice (checked again under the order lock at posting).
- Discounts are split proportionally (the last invoice takes the remainder); shipping and other charges go on the
  first invoice.
- Statuses: Draft → Pending approval → Approved → **Posted**; Cancelled; Reversed. Posted invoices are immutable
  (status-guarded updates), never deleted; cancellation and reversal need approvals; reversal records
  `CN-PENDING/<number>` for Phase 10. A posted invoice with dispatched goods cannot be cancelled.

## Numbering

- Series per GSTIN (no global sequence), configurable prefix / suffix with `{FY}` / `{FY2}`, padding, start number,
  reset every financial year (1 April) or never. Numbers are validated to GST's 16 characters of `A-Z 0-9 / -`.
- The number is taken at **posting**, inside the posting transaction: an atomic
  `UPDATE … SET last_number = last_number + 1` on the counter row (row lock on MySQL), plus the unique indexes on
  (GSTIN, number) and (series, FY, sequence) as a last guard. A posted number is never reused.
- Changing the numbering of a series that already posted invoices needs the *Invoice numbering change* approval;
  all changes are kept in the series history. Only `manage_numbering` users see series.

## PDF

- Built with the project's dependency-free PDF writer (`InvoicePdf` on top of the existing `SimplePdf`). No Composer
  PDF library was added: the environment has no network access to install one, and the existing writer already
  produces valid PDFs with the standard Helvetica fonts.
- A4 layout: supplier and GSTIN, title, invoice details, bill-to / ship-to, item table with SKU, HSN, qty, rate,
  discount, taxable value and CGST/SGST or IGST columns (wrapping, page breaks), totals, amount in words (Indian
  system), optional bank details, terms, signature, page numbers. Drafts are watermarked DRAFT.
- Generated **once at posting** from the stored snapshots and saved with a SHA-256; downloads return the same file
  (checksum verified). Viewing and downloading are logged.

## Fulfillment

**Picking** — lists per order and warehouse from the *reserved* allocations; lines follow the inventory removal
policy (FEFO for batches, otherwise FIFO) as suggestions. The picker confirms quantity, location, batch, serials
(exact count, in stock, not on another open list) and can verify the SKU / barcode. Expired and on-hold batches are
refused unless an *Expired batch dispatch override* is approved. Short picks need a reason and the *Fulfillment
discrepancy* approval before verification. Lists assigned to a picker are picked by that person.

**Packing** — one or more packages per order from verified picks, partial packing allowed, type, weight,
dimensions, notes, images; confirm to make them dispatchable; unpack with a reason before dispatch.

**Dispatch** — from packed packages of one warehouse; provider, mode, AWB, tracking number, dates, shipping
charges, invoice. Confirming runs the stages that apply (*Stock dispatch exception*, *Manual dispatch approval*,
*Shipping charge approval*) and then posts.

### Stock deduction and reservation release

Posting a dispatch:

1. claims the unique `posting_key` `dsp:<id>` with a conditional update (a second confirm, or two users at the same
   moment, cannot post twice);
2. locks the order and re-validates packages, quantities and reservations;
3. calls `EntryService::postFromSource()` — a normal Phase 7 outward document (`entry_type sales_dispatch`) linked
   to the dispatch (`source_document_type = 'sales_dispatch'`, unique), with the dispatched location, batch and
   serials per line and `reservation_item_id`, so `ReservationService::fulfil` takes **exactly the dispatched
   quantity** off the reservation and the rest stays reserved;
4. updates `fulfilled_quantity`, packages, allocations, the shipment and the order status in the same transaction.

Any failure rolls the whole transaction back — nothing is half-posted. No balance is written directly and there is
no second ledger. Cancelling a dispatched shipment (only while label created / ready for pickup / picked up)
reverses the stock document and restores the reservation.

The order is **partially fulfilled** while anything is pending and **fulfilled** only when every quantity is
dispatched. The order page shows per item Ordered, Reserved, Picked, Packed, Dispatched, Delivered and Pending
(ordered − dispatched).

## Tracking and delivery

- 11 tracking statuses; updates are entered by hand (time in business time, stored in UTC, never in the future),
  with location, notes and an optional new expected date. Failed attempts, RTO and loss mark the dispatch failed.
- `ShippingAdapterInterface` / `ShippingAdapters` registry with a `ManualShippingAdapter` (`isLive() = false`). A
  future courier adapter can book and track through the same interface; none is installed and none is claimed.
- **Delivery** is never set automatically: a user with `confirm_delivery` enters the date, receiver, notes and an
  optional proof-of-delivery file. When every shipment of an order is delivered, its stage becomes *Delivered*.

## Permissions (Phase 2 engine)

| Module | Actions |
|---|---|
| `sales_invoices` | view_dashboard, view, view_all, view_own, view_assigned, create, edit_draft, approve, post, cancel, reverse, manage_numbering, manage_templates, download_pdf, export, view_history — fields: invoice_amount, customer_gstin (sensitive), bank_details (sensitive, masked) — record scope by GST registration |
| `sales_fulfillment` | view, view_all, view_own, view_assigned, create_picking, assign_picking, confirm_picking, manage_packing, confirm_packing, approve_exceptions, view_reports, view_history — record scope by warehouse |
| `sales_dispatch` | view, view_all, view_own, view_assigned, create_dispatch, approve_dispatch, post_dispatch, update_tracking, confirm_delivery, cancel_dispatch, manage_providers, export, view_history — fields: shipping_charges, receiver_details — record scope by warehouse |

Defaults (once): **Accountant** — view and export invoices and dispatches, download PDFs, history. **Manager** —
own / assigned invoices (create, edit drafts, PDF, export), picking, packing, reports in assigned warehouses, create
and post dispatches, tracking, delivery. New templates: **Warehouse operator** and **Billing clerk**. Warehouse
operators see only their assigned warehouses (404 elsewhere, filtered lists); amount fields are masked where the
field rule says so (screens and exports). No one approves their own request.

## Approval workflows (seeded inactive)

`sales_invoice_approval`, `sales_invoice_tax_override`, `sales_invoice_cancellation`, `sales_invoice_correction`,
`sales_invoice_numbering`, `sales_dispatch_approval`, `sales_shipping_adjustment`, `sales_dispatch_exception`,
`sales_expired_dispatch_override`, `sales_fulfillment_discrepancy`. Approval listeners are registered once per
process and each decision is checked against the workflow it belongs to.

## Screens

Invoice Dashboard, All Invoices (filters, CSV export), Create / Edit Invoice, Invoice Details (approval, posting,
cancel, reverse, history), Invoice Series, Invoice Templates, PDF preview / print / download, Fulfillment
Dashboard, Picking Lists, Picking Details (+ printable list), Packing, Package form and details (images), Dispatch
Dashboard, Create Dispatch, Shipment Details (edit, confirm, cancel, labels, documents), Shipment Tracking, Shipping
Providers, Delivery Confirmation, Fulfillment Reports (CSV). The order page has new tabs: Invoices, Picking,
Packing, Dispatch and Shipment tracking, plus the quantity breakdown on Overview.

## Security

CSRF on every POST (419 without a token), output escaping, parameterised SQL, server-side validation,
authorisation on every route (`can:` middleware) and record (GST / warehouse scope), field masking on screens and
exports, secure file store (random names, MIME checks, `nosniff`, sandboxed CSP), encrypted bank snapshot on
invoices, idempotent dispatch posting, duplicate-invoice prevention under the order lock, atomic numbering, audit
log for exports, downloads, uploads and every state change.

## Tests

- `tests/Integration/InvoicingFulfillmentTest.php` — 11 tests: snapshots and reconciliation; numbering per GSTIN and
  FY, no reuse, duplicate refusal, 16-character rule, numbering-change approval; duplicate and partial invoicing;
  missing tax and override approval; approval, posting, immutability, cancellation, reversal; PDF; full fulfillment
  with exactly-once stock deduction; partial pick / pack / dispatch with the rest still reserved; FEFO, expired
  batch override, serials; tracking (UTC times, no future), delivery, cancellation of a posted dispatch; warehouse
  scope and picker assignment.
- `tests/Feature/InvoicingSecurityTest.php` — 3 HTTP tests: every Phase 9B page and order tab renders; the whole flow
  through the forms with CSRF, wrong-SKU refusal, duplicate-invoice refusal, single stock deduction on repeated
  confirm, tracking, delivery with proof upload and download; viewer / accountant / warehouse-operator permissions,
  warehouse scope (404), field masking of shipping charges and invoice amounts.
- Count tests updated (modules 32, settings 48, workflows 54 inactive, templates 10, guides ≥ 158 in 12 categories).
- **Full suite: 275 passed, 0 failed (6,552 assertions)** — Phases 1–9A regression included.

**Honest limits:** numbering concurrency is enforced by the atomic counter update, row locks (MySQL) and unique
indexes; the automated tests run on SQLite one request at a time, so true parallel posting was not load-tested.
The PDF uses the built-in standard fonts (no custom font embedding or logo image yet).

## Help guides

New category **Phase 9B – Invoicing, Dispatch & Fulfillment** with 10 guides and real annotated screenshots:
Generating invoices, Invoice numbering, Invoice PDF and templates, Cancelling and reversing invoices, Warehouse
picking, Packing, Dispatching orders, Shipment tracking, Partial fulfillment, Delivery confirmation. Phase 9A guides
that mentioned "Phase 9B" were updated.
