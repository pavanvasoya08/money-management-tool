# Phase 10A — Sales Returns Management

Phase 10A adds customer returns against existing sales orders — manual orders and imported marketplace orders. It
reuses the Phase 9A orders and order lines, the Phase 9B invoices, dispatches and shipping providers, the Phase 7
inventory services, the Phase 8 platforms and seller accounts, the Phase 6 products and the Phase 2 permission,
record-scope, field-rule and approval engines. No customer, product, warehouse, order, invoice or stock table is
duplicated.

**Not in this phase:** refunds and payment-gateway refunds, credit / debit notes (Phase 10B), marketplace settlement
and fee reconciliation, bank payout matching, accounting entries (Phase 12), GST returns (Phase 13). An accepted or
completed return is never treated as proof of a refund. Pickups are recorded manually — there is no live courier
integration.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 2 migrations: 000042 (11 sales_return_* tables), 000043 (source link on inventory_adjustments)
php bin/console db:seed          # module sales_returns and its 24 permissions, accountant / manager defaults (once),
                                 # 9 return reasons, 2 settings, restock workflow (inactive), 1 permission template,
                                 # 13 guides; re-points the existing "Sales return approval" workflow to the new module
php bin/console app:check
```

No new environment variables, packages or cron jobs. Return documents are stored under
`storage/uploads/sales-returns` (outside the web root, served only through the application) — include it in backups.

After updating:

1. **Sales → Sales Settings** — return number prefix (`RET`) and return window (days after dispatch, 0 = no limit).
2. **Sales Returns → Return Reasons** — review the nine starter reasons.
3. **Control Center → Approval workflows** — optionally activate *Sales return approval* (amount steps = approval
   limits on the estimated return value) and *Returned stock restocking approval*.
4. **Inventory → Warehouses** — create locations for returned goods (e.g. a returns quarantine area, a damaged area and
   a defective area) in warehouses that keep stock by location.
5. Give warehouse staff the *Returns Receiving & Inspection* template and assign their warehouses.

## Database

| Table | Purpose |
|---|---|
| `sales_return_reasons` | Reason master: code, name, description, responsibility, comment required, sort order, active / inactive |
| `sales_returns` | Return request: number, order, posted invoice, customer, source, platform, seller account, GSTIN, receiving warehouse, reason, marketplace return ID, comments, request / expected dates, pickup method, full / partial, status, value estimates, approval, rejection, cancellation, completion, idempotency key |
| `sales_return_items` | Lines: order line, invoice line, original dispatch line, product / variant snapshot, ordered, dispatched and previously returned quantity at request, requested / received / accepted / rejected / damaged / restocked quantity, unit price, discount, taxable, tax, value, line reason |
| `sales_return_status_history` | Every status change with from, to, note, user, time |
| `sales_return_pickups` | Method, provider or carrier, tracking number, pickup and expected dates, picked-up time, status; one active pickup per return (unique `active_key`) |
| `sales_return_receipts` / `_items` | Receipts per warehouse and date with package condition, quantities, batch and serial numbers |
| `sales_return_inspections` / `_items` | One active inspection per receipt (unique `active_key`); locations; stock document; restock status, adjustment and approval; reversal. Items: outcome, quantity, serials, stock state, location, stock-document line, restocked quantity |
| `sales_return_documents` | Customer and inspection images, courier and return receipts, supporting files (private storage, checksum) |
| `sales_return_notes` | Notes |

`inventory_adjustments` gains `source_document_type` / `source_document_id` with a unique index (migration 000043).
Approvals use the shared `approval_requests` — there is no separate returns approval table. Money is DECIMAL(15,2),
quantities DECIMAL(18,4).

## Workflow and server-side transitions

`draft → requested → (pending_approval) → approved | rejected → pickup_scheduled → in_transit → received →
under_inspection → accepted | partially_accepted | rejected_after_inspection → completed`, plus `cancelled` before
anything is received. `SalesReturnService::TRANSITIONS` lists every allowed change; each change is a conditional
`UPDATE … WHERE status = <expected>` (so concurrent changes fail cleanly) and is written to the status history.

- **Eligibility:** returnable = dispatched quantity of the line (posted dispatches) − quantities of other returns
  (requested quantity of open returns, accepted quantity of inspected returns). Rejected / cancelled requests,
  rejected-after-inspection quantities and goods never received free the line again. Checked on create, edit and
  submit, and re-checked inside the transaction after locking the order row. Optional return window.
- **Approval:** on submit the *Sales return approval* workflow is consulted with the estimated value. When it is
  active and a step applies → **Pending approval**, decided step by step in the engine. Otherwise → **Requested**, and a
  user with `approve` / `reject` decides directly (not the requester while self-approval is blocked; rejection needs a
  reason).
- **Values (estimates):** per line from the posted invoice line (or the order line) in proportion to the quantity —
  taxable, tax, discount. Shipping is shown from the order but is not part of the return value. Accepted value =
  accepted quantity share.

## Inventory integration

| Inspection outcome | Phase 7 return condition | Stock state | Location |
|---|---|---|---|
| Sellable | restock_pending | quarantine | quarantine location |
| Needs repair, requires further inspection | inspection | quarantine | quarantine location |
| Damaged, missing parts, non-resellable | damaged | damaged | damaged location |
| Defective | damaged | damaged | separate defective location |
| Rejected | rejected | — not taken into stock | (recorded on the document only) |

- Receiving posts **no** stock.
- Completing an inspection posts one inward **customer return** document through `EntryService::postFromSource`
  (extended for inward documents) inside the inspection's transaction: same validation, location, batch and serial
  rules and ledger posting as any document; returned serials are re-registered as in stock; lines carry the unit cost
  of the original dispatch line. The document is linked to the inspection (`source_document_type = customer_return`,
  unique) and each inspection item to its document line.
- **Restock** = a condition-change adjustment quarantine → sellable through the new `AdjustmentService::postFromSource`,
  linked to the inspection (`sales_return_restock`, unique). Through the *Returned stock restocking approval*
  workflow when active.
- **Duplicates:** inspection completion is a conditional update; stock documents and restock adjustments are unique
  per inspection in the database and checked inside the transaction; the request form carries an idempotency key.
- **Reversal:** a completed inspection (not restocked, return not completed) is reversed with `EntryService::reverse` —
  opposite movements, nothing deleted — and the receipt can be inspected again.
- Traceability: order → invoice → original dispatch line → return → receipt → inspection → stock document and
  movements → restock adjustment, per warehouse.

## Permissions (module `sales_returns`)

view_dashboard, view, view_all, view_own, view_assigned, create, edit_draft, approve, reject, cancel, manage_pickup,
receive, inspect, restock, reverse_inspection, complete, manage_reasons, manage_documents, add_notes, view_values,
view_reports, export_csv, export_excel, view_history. Fields: `customer_name` (sensitive), `return_value`.

Record scope: all / own / **assigned** (returns of assigned seller accounts **or** received at assigned warehouses —
`DataAccess` gained an `also_assigned` mapping for this) / selected platforms / selected GST registrations / selected
partners (through the partners' GST registrations). Defaults (released once): Accountant — view all, dashboard,
values, reports, CSV and Excel, history. Manager — own and assigned, create, edit drafts, cancel, pickups, receiving,
documents, notes, values, reports, CSV, history. Templates: *Sales Manager* (adds approve / reject / complete) and the
new *Returns Receiving & Inspection*. The placeholder module `returns_refunds` is renamed *Refunds & Credit Notes*
(Phase 10B).

## Screens

Returns Dashboard, Return Requests, New Return Request (order search → lines), return detail (progress steps,
decision, pickup, receipts and inspections, restock, reversal, completion, values, documents, notes, history),
Receive, Inspect, Pickups & Receiving queue, Inspection Queue, Return Reports (8), Return Reasons, and a **Returns**
tab on every sales order.

## Reports

Return register, product-wise, platform-wise, customer-wise, reasons analysis, damaged and defective products,
warehouse-wise returned stock, accepted vs rejected — with request date, status, order source, platform, seller
account, customer, product, warehouse, partner and GSTIN filters. CSV and Excel exports need their own permission,
apply value and field rules, never contain contact details, neutralise formula cells and are logged.

## Security and audit

CSRF on every form; escaped output; parameterised SQL; route permission plus service checks; 404 outside the record
scope; private document storage with content and size checks and authorised downloads; completed returns cannot be
changed; activity log entries (with old and new values where values change) for create, edit, submit, approve,
reject, cancel, pickup, transit, receipt, inspection save / complete / reversal, restock, completion, notes,
documents, reasons and exports.

## Fixes made in this phase

- The customer filter on the returns screens shows customer names only as the user's field rule allows (found by the
  masking test).

## Tests

`tests/Integration/SalesReturnTest.php` (9 tests) and `tests/Feature/SalesReturnHttpTest.php` (2 tests) on a real
invoiced, dispatched and delivered marketplace order: full return through restock and completion; partial and
multiple returns and the eligibility limit; rejected, cancelled, unreceived and rejected-at-inspection quantities
freeing the line; direct approval, workflow approval with an amount step, self-approval block and rejection;
server-side transitions; pickup and transit; receiving limits; draft and completed inspections, over-classification,
partial acceptance; sellable / damaged / defective / needs-repair / rejected stock by state and location; restock
through the adjustment service; restock approval and rejection; duplicate stock-document, restock and form
submissions; inspection reversal; scope by seller account, warehouse and partner; reasons master; dashboard and all
eight report figures; value permissions; masked customer names in screens, filters and exports; CSV formula guard;
Excel export; 403 / 404 / CSRF; audit entries.

Full suite (SQLite): **304 passed, 0 failed, 7,718 assertions** — Phases 1 – 9C unchanged and passing.

## Help guides

New category **Phase 10A – Sales Returns Management** with 13 guides, 16 real screenshots of the application and two
workflow diagrams (status flow and stock treatment), readable by every signed-in user and editable only by
documentation administrators.

## Known limitations

- Returns need dispatched quantities recorded in the ERP; orders fulfilled entirely outside it cannot be returned.
- Restocking moves the whole remaining sellable quantity of an inspection at once.
- Inventory has three stock conditions (sellable, quarantine, damaged); defective and non-resellable goods are kept
  as damaged stock, distinguished by outcome and location.
- No refunds, credit notes, settlement or accounting effects (Phases 10B and 12).
