# Phase 9C — Sales Analytics, Reports & Integration

Phase 9C adds analytics, reports, exports, scheduled reports and data-consistency checks on top of the Phase 9A
orders and the Phase 9B invoices, fulfillment and dispatches. It creates **no** new order, invoice, customer or
product tables and never changes a sales record: every figure is an aggregate query over the stored records, run on
the server for the signed-in user, with that user's record scope and field rules. Nothing is hardcoded, sampled or
cached between users.

**Out of scope (later phases):** returns and refunds, marketplace settlement reconciliation and commission
accounting (Phase 10), purchases (Phase 11), journal entries, profit and loss and financial statements (Phase 12),
GST returns, filing and portal reconciliation (Phase 13), bank reconciliation of receipts.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 2 new migrations: 000040 (5 tables), 000041 (indexes on existing sales tables)
php bin/console db:seed          # module sales_analytics and its 23 permissions, accountant / manager defaults (once),
                                 # 4 settings, 2 permission templates, 13 guides
php bin/console app:check
```

Add the report scheduler to cron (next to `integrations:run`):

```
*/15 * * * * php /path/to/bin/console reports:run >> /path/to/storage/logs/reports.log 2>&1
```

No new environment variables and no Composer packages. Scheduled report files are stored under
`storage/uploads/sales-reports` (same protection as other uploads; downloads go through the application). E-mail is
only sent when `MAIL_DRIVER=mail` is configured, and then only as a notice with a link — never the report data.

After updating:

1. **Settings → Sales analytics** — set the customer segment rules (high-value amount, frequent-order count, dormant
   days) and the slow-mover quantity.
2. **Users** — give analysts the *Sales analyst* template, or product teams the *Product sales viewer* template.

## Database

| Table | Purpose |
|---|---|
| `sales_report_saved_filters` | Per-user named filter sets per screen; optional default (unique per user, screen and name) |
| `sales_report_schedules` | Report, reporting period, frequency, day, hour, format, filters, notice flag, status, next / last run |
| `sales_report_schedule_recipients` | Internal users receiving a schedule |
| `sales_report_execution_logs` | Every scheduled run per recipient, every interactive export and print: period, filters, rows, result, file, checksum |
| `sales_data_reconciliation_logs` | Saved reconciliation runs with results |

Migration `000041` adds indexes for the aggregate queries: `sales_orders (platform_id, order_date)`,
`(gst_registration_id, order_date)`, `(warehouse_id, order_date)`, `sales_invoices (gst_registration_id, invoice_date)`,
`sales_dispatches (status, dispatch_date)`, `sales_dispatch_items (entry_item_id)` and
`inventory_stock_movements (source_type, source_line_id)`.

Money stays in integer paise (DECIMAL in the database); quantities use the 4-decimal scale. No FLOAT / DOUBLE.

## Periods and filters

- Orders are counted by **order date**, invoices by **invoice date**, dispatches by **dispatch date**, deliveries by
  **delivered date**, in the business time zone (`Settings → timezone`).
- Financial year: **1 April – 31 March** (`FY 2026-27`). 31 March belongs to the previous FY, 1 April to the new one.
  Quarters follow the FY (Q1 = April – June). Weeks run Monday – Sunday.
- Period precedence: financial year → preset (today, yesterday, last 7 / 30 days, this / last month, quarter, FY) →
  explicit dates → default *this FY to date*. Ranges are limited to 10 years.
- Filters (all server-side, validated): source, platform, seller account, customer, product, variant, category
  (matches the category, its subcategories and products filed under a subcategory), brand, GSTIN, business activity,
  warehouse, order status, payment status, fulfillment stage, invoice status, group, granularity, comparison range.
  Product / variant / category / brand filters keep only the matching **lines** for values and quantities.
- Saved filters are personal, re-validated and re-scoped on every use; moving periods are stored as presets unless
  *Keep these exact dates* is ticked.

## Metric definitions

"Committed" orders are **confirmed, on hold, processing, ready for fulfillment, partially fulfilled, fulfilled**.
Drafts, pending confirmation, cancelled and rejected orders never contribute values or quantities.

### Orders

| Metric | Definition |
|---|---|
| Total orders | All orders dated in the period, any status (dashboard). Period and channel reports count orders except drafts |
| New | Draft or pending confirmation |
| Confirmed / Processing | Status confirmed / processing or ready for fulfillment |
| Fulfilled / Partially fulfilled | Status fulfilled / partially fulfilled |
| Cancelled | Cancelled or rejected |
| Pending fulfillment | Committed orders with nothing dispatched yet |

### Sales (committed orders)

| Metric | Definition |
|---|---|
| Gross order value | Σ line quantity × unit price, before discounts |
| Discounts | Item discounts + order-level discounts |
| Taxable sales value | Σ line taxable value (after all discounts) |
| Tax amount | Σ CGST + SGST + IGST + cess stored on the order lines — tax is not income |
| Shipping & other charges | Order shipping and other charges as entered |
| Order value | Order grand total (taxable + tax + charges + round-off). **Not revenue** |
| Invoiced value | Σ grand total of **posted** invoices by invoice date; drafts, pending, cancelled and reversed are excluded |
| Invoiced quantity | Σ quantity on posted invoice lines |
| Average order value | Order value ÷ committed orders (integer paise) |

### Payments (as recorded)

There is no receipts module yet, so payment figures use the `payment_status` recorded on each order: paid, unpaid,
partially paid, pending. They are labelled *as recorded* and are **not** cash or bank figures; marketplace order
value is never treated as money received. **Outstanding invoice value** = posted invoices whose order is not marked
paid.

### Fulfillment

| Metric | Definition |
|---|---|
| Fully / partially dispatched, pending | Committed orders by fulfillment stage |
| Dispatches, delivered, failures | Posted dispatches; delivered; delivery failed / RTO / lost |
| Avg fulfillment time | Confirmation (`confirmed_at`) → last posted dispatch, fulfilled orders only |
| Avg delivery time | Dispatch date → delivered date, delivered dispatches |
| On time | Delivered on or before the expected delivery date ÷ delivered with an expected date |

### Rates and top lists

- Cancellation rate = cancelled or rejected ÷ (committed + cancelled or rejected).
- Fulfillment rate = fully dispatched ÷ committed orders. Invoicing rate = fully invoiced ÷ committed orders.
- Top products (quantity and value), categories, platforms, seller accounts, customers — same filters.

## Reports (26)

Period: daily, weekly, monthly, quarterly, financial year. Registers (paginated in SQL): orders, invoices.
Products & customers: product, variant, category, brand, customer. Channels: platform, seller account, GST
registration, warehouse. Operations: order status, cancellations, fulfillment, dispatch, shipment delivery.
Tax & discounts: discounts (by product, platform, seller account, category, customer), tax summary (by GSTIN, by
rate, or committed orders), HSN summary. Plus outstanding invoices and estimated profitability. Every report takes
the date and business filters, shows a totals row where it makes sense and a notice explaining its basis.

## Platform analytics

Per platform (and per source for orders without one): orders, committed, cancelled, fulfilled, quantity, gross,
discount, taxable, tax, shipping, order value, invoiced value, AOV, cancellation rate and **contribution** (share of
order value). Drill-down: platform → seller account → order register → order → invoices → dispatches. Marketplace
commissions, fees and settlements are **not** shown or deducted — no verified records exist (Phase 10).

## Product and customer analytics

Products: ordered / invoiced / dispatched / cancelled quantities, values from the order-line snapshots (products are
never modified), best sellers, slow sellers (≤ the *slow-mover quantity* setting), frequent cancellations, trend of a
selected product. Categories roll subcategories up to their parent.

Customers: total, new (first committed order ever falls in the period), returning, orders per customer, customers
with cancellations, and segments from settings — high value (≥ amount), frequent (≥ orders), one-time, new, dormant
(no committed order for N days). Names follow the `sales_analytics.customer_name` field rule (hidden / masked);
contact details are never part of analytics or exports.

## Discount and tax analytics

Discounts separate item from order discounts, with rate and discounted-line count, by product, platform, seller
account, category or customer. Tax uses the **stored** tax rows of posted invoices (`sales_invoice_item_taxes`) or of
the orders — never recalculated with current settings — giving CGST, SGST, IGST and cess per GSTIN and rate, and an
HSN summary. These are review reports, not GST returns.

## Profitability methodology (estimate)

For each **posted dispatch line**:

- *Sales value* = dispatched quantity × (order-line taxable value ÷ order-line quantity) — excluding tax.
- *Cost of goods* = −Σ `total_cost` of the Phase 7 outward stock movements of that dispatch line
  (`source_type = 'outward'`, `source_line_id = dispatch entry line`), i.e. the cost the inventory ledger posted
  (FIFO / weighted average as configured).
- Lines whose movement has no cost are counted as *quantity without cost* and **excluded** from margin — they are
  never treated as zero cost, and the selling price is never used as cost.
- Estimated gross profit = sales value of costed lines − cost; margin = profit ÷ sales value of costed lines.
- Grouped by product, category, brand, platform or seller account.

Not deducted: marketplace commissions and fees, courier costs (dispatch shipping charges are entered and unverified),
returns and overheads. Order value is not revenue, tax is not profit, partner contributions and settlements are not
sales. Every screen and export says **ESTIMATE**; final profit and loss is Phase 12. The cost column needs
`view_cost_data`, profit and margin need `view_estimated_margins`.

## Exports, print and scheduling

- CSV, Excel (.xlsx) and PDF through the shared `TableExport`, plus a print layout. Each format has its own
  permission. Exports contain the active filters and period, who generated them and when, only the columns the user
  may see (hidden columns dropped, masked values masked) and a formula-injection guard (`=`, `+`, `-`, `@` prefixed).
  Registers are exported up to 50,000 rows with a note.
- Every export and print is written to the execution log and the activity log (report, format, filters, columns,
  row count).
- Schedules: report, period (previous day / week / month / quarter / FY, last 7 / 30 days, month to date),
  frequency (daily, weekly, monthly, quarterly), day and hour in business time, format, filters, recipients, status.
  `reports:run` claims due schedules atomically, builds the report **per recipient with the recipient's own
  permissions**, stores the file, and logs success / skipped (with reason) / failed. Recipients must be internal
  users who may open the report and export the format — checked on save and again on every run. Only the recipient can
  download a file.

### Fix included in this phase

`Response`'s constructor merged its HTML default *before* the caller's headers, so files built with
`new Response(..., ['Content-Type' => …])` (all `TableExport` downloads since earlier phases) were sent as
`text/html` with an attachment disposition. The caller's `Content-Type` now wins; CSV, Excel and PDF downloads carry
their real type.

## Reconciliation checks

Read-only, per filtered orders: order header vs items; invoice header vs items and tax rows; over-invoiced lines
(active invoices above the ordered quantity); duplicate invoice numbers per GSTIN; dispatched but not invoiced;
over-dispatched (posted dispatches above ordered, or not matching the line's fulfilled quantity); delivered above
dispatched; reservation inconsistencies; incomplete or inconsistent fulfillment; dispatches without a stock document
or linked to a cancelled invoice. Results can be saved to `sales_data_reconciliation_logs`. No settlement
reconciliation (Phase 10).

## Cross-phase interfaces (prepared, not implemented)

`app/Services/Sales/Analytics/Integration/`:

- `MarketplaceChargesSource` (Phase 10) — verified commissions / fees per group. The only implementation,
  `NoVerifiedMarketplaceCharges`, returns `null`, meaning "not deducted".
- `SalesSummarySource` (Phase 12) — read-only period figures (committed order values, posted invoice values,
  dispatched sales value and cost estimate). It creates no journal entries.
- `OutputTaxSource` (Phase 13) — stored output tax per GSTIN / rate and HSN summary.
- `SalesAnalyticsIntegration` implements the Phase 12 / 13 contracts by delegating to the analytics services with the
  caller's permissions.

## Permissions (Phase 2 engine)

Module `sales_analytics`: view, view_all, view_own, view_assigned, view_dashboard, view_reports, view_sales_values,
view_tax_values, view_customer_analytics, view_product_analytics, view_platform_analytics, view_seller_analytics,
view_profitability, view_cost_data, view_estimated_margins, export_csv, export_excel, export_pdf, print,
schedule_reports, manage_saved_reports, view_reconciliation, view_history. Field: `customer_name` (sensitive).
Record scope follows the sales-order mapping (owner `created_by`, resource `seller_account`).

Defaults (released once): **Accountant** — all values, tax, product / platform / seller analytics, profitability,
cost, margins, all exports, print, saved reports, reconciliation, history. **Manager** — dashboard, reports, sales
values, customer / product / platform / seller analytics, CSV, print, saved reports, schedules, history (assigned and
own records). Templates: *Sales analyst*, *Product sales viewer*.

## Screens (Sales Analytics menu)

Dashboard, Overview, Trends, Platform Performance, Seller Accounts, Product Performance, Category Performance,
Customer Analytics, Invoice Analytics, Discount Analytics, Tax Summary, Fulfillment Analytics, Dispatch Analytics,
Profitability, All Sales Reports (+ each report), Reconciliation, Saved Reports, Scheduled Reports, Execution History.
Charts use Chart.js when it loads, with a built-in SVG fallback.

## Security

CSRF on every POST; output escaped; all SQL parameterised (filter values validated as integers / enums / dates);
route permission plus service-level checks on every action; record scope through `DataAccess::constrain`; field
rules through `ReportFields`; column-level value / tax / cost / margin / customer permissions; no cross-user caching;
schedule files only downloadable by their recipient; audit entries for exports, prints, downloads, schedules and
reconciliation runs.

## Tests

`tests/Integration/SalesAnalyticsTest.php` (14 tests) checks every figure against a hand-calculated fixture —
dashboard, daily / weekly / monthly / quarterly / FY reports and the 31 March / 1 April boundary, platform, seller,
GSTIN, product, category, brand, customer segments, invoice register, tax by GSTIN / rate / HSN (unchanged after a
tax-rate change), discounts, outstanding invoices, estimated profitability with cost / margin permissions,
fulfillment / delivery / status / cancellation reports, trends and comparison, record scope, column permissions,
customer masking in CSV, formula injection, reconciliation with tampered records, saved filters, schedules (validation,
due runs, skipped recipients, recipient-only download, next-run and period calculation), the integration hooks, and
3,000 extra orders aggregated within time and memory bounds. `tests/Feature/SalesAnalyticsHttpTest.php` (4 tests)
renders every screen and report over HTTP, exports CSV / Excel / PDF with real content types, prints, saves filters
and schedules through the forms (CSRF), and checks 403s and masking.

Full suite (SQLite): **293 passed, 0 failed, 7,206 assertions** — Phases 1 – 9B unchanged and passing. The analytics
SQL is written for both drivers (`CONCAT` on MySQL); the automated run uses SQLite.

## Help guides

New category **Phase 9C – Sales Analytics, Reports & Integration** with 13 guides and real screenshots: dashboard,
trend analysis, platform performance, seller account reports, product sales reports, customer analytics, invoice
reports, tax reports, profitability analysis, report filters, exporting reports, scheduled reports and sales data
reconciliation.

## Known limitations

- Payment figures are the recorded order status only (no receipts module yet).
- Profitability is a gross estimate; dispatches posted without stock cost are excluded from the margin.
- Courier shipping charges on dispatches are shown as entered, unverified.
- E-mail delivery of scheduled reports depends on a configured mail service and only sends a notice.
