# Phase 10B — Refunds & Credit / Debit Notes

Phase 10B adds customer refunds and credit / debit notes. It builds on the Phase 10A returns, the Phase 9A orders and
the Phase 9B invoices (snapshots, line values, stored tax rows), the Phase 5 bank accounts and bank ledger, the Phase 4
GST registrations, the Phase 8 platforms and seller accounts and the Phase 2 permission, record-scope, field-rule and
approval engines. No customer, order, invoice, bank or approval table is duplicated.

**Not in this phase:** marketplace settlement and commission / fee reconciliation (10C), accounting ledgers and
statements (12), GST returns or any filing (13), live payment-gateway refund APIs. Nothing here claims that money was
transferred: a refund is **Refunded** only after a payment was confirmed by an authorised second person — and, for
bank-paid refunds, after its bank withdrawal was posted in the bank ledger.

## Updating an existing installation

```bash
git pull
php bin/console migrate          # 1 migration: 000044 (12 tables: refunds, refund items, payments, status history,
                                 # documents, refund methods; notes, note items, note taxes, note history, note series, counters)
php bin/console db:seed          # modules sales_refunds (23 permissions) and sales_adjustment_notes (13 permissions),
                                 # 6 refund methods, 1 setting, 3 workflows (inactive), 1 permission template,
                                 # 13 guides; switches off the old "returns_refunds" placeholder module
php bin/console app:check
```

No new environment variables, packages or cron jobs. Refund documents are stored under `storage/uploads/sales-refunds`
and note PDFs under `storage/uploads/sales-notes` (outside the web root, served only through the application) —
include them in backups.

After updating:

1. **Sales → Refunds & Notes → Note Numbering** — create a credit note series and a debit note series for each GSTIN
   (e.g. `CN/{FY2}/`, `DN/{FY2}/`; at most 16 characters). Notes cannot be posted without one.
2. **Refund Methods** — review the six starter methods (original method, bank transfer, UPI, payment gateway,
   marketplace-managed, cash).
3. **Sales → Sales Settings** — refund number prefix (`RFD`).
4. **Control Center → Approval workflows** — optionally activate *Refund request approval* (amount steps = refund
   limits and levels, steps can be scoped by partner / bank account / platform / seller account / GSTIN),
   *Credit note approval* and *Debit note approval*.
5. Give finance users the new **Refund Officer** template and access to the bank accounts refunds are paid from.

The placeholder module `returns_refunds` from Phase 1 is switched off (never deleted, so old grants and history keep
their references) and replaced by the two new modules; the *Sales Manager* template gets the new permissions instead.

## Database (migration 000044)

| Table | Purpose |
|---|---|
| `sales_refund_methods` | Configurable methods: code, name, kind (original / bank_transfer / upi / payment_gateway / marketplace / cash / other), needs bank account, reference required, status |
| `sales_refunds` | Request: number, order, invoice, return, credit note it pays out, customer, source, platform, seller account, GSTIN, type (return / cancellation / adjustment), full / partial, reason, dates, original and requested method, goods / taxable / tax / shipping / total amounts, **confirmed amount**, status, approval, rejection, cancellation, idempotency key |
| `sales_refund_items` | Lines: kind (returned goods / cancelled goods / price adjustment / shipping), order line, invoice line, return line, product, quantity, taxable, tax, amount |
| `sales_refund_transactions` | Payments: number, method and kind, amount, date, provider, reference (UTR / RRN), gateway reference, external refund id (**unique per method**), bank account, **bank transaction (unique)**, status recorded / confirmed / failed / reversed, confirmation by / at / note, failure and reversal reasons |
| `sales_refund_status_history` | Every status change and payment event with user and time |
| `sales_refund_documents` | Payment proof, gateway / marketplace reports, customer requests (private storage, checksum) |
| `sales_adjustment_notes` | Credit and debit notes: type, series, GSTIN, invoice, order, return, refund, number (unique per GSTIN + type), sequence (unique per series + FY), reason, adjustment reference (**one active debit note per invoice + reference**), original invoice number / date, supplier / customer / billing snapshots, place of supply, supply type, taxable / CGST / SGST / IGST / cess / charges / total, status, approval, posting, cancellation, PDF |
| `sales_adjustment_note_items` / `_taxes` | Lines (quantity / value / charge) with the invoice line, return line, HSN, rate, taxable, tax; tax rows per type copied from the invoice line |
| `sales_adjustment_note_history` | Events of each note |
| `sales_adjustment_note_series` / `_counters` | Numbering per GSTIN and note type; one counter row per series and financial year |

Money is DECIMAL(15,2), quantities DECIMAL(18,4), rates DECIMAL(7,4) — never FLOAT or DOUBLE. Approvals use the shared
`approval_requests`; bank movements use the existing `bank_transactions` (`source_module = 'sales_refund'`).

## Eligibility and the refundable balance

Every amount is computed on the server (`RefundBalanceService`); totals sent by the browser are ignored.

- **Basis:** the posted (or reversed) invoice the refund is made against, or the order itself when it was never
  invoiced (a paid order cancelled before invoicing).
- **Returned goods:** only quantities **accepted** in a completed inspection of a 10A return, minus quantities already
  refunded for that return line, and never more than the invoice line. A return request alone is never refundable.
- **Cancellation:** cancelled orders whose payment status is paid / partially paid; up to the undispatched quantity.
- **Price / discount / other adjustment:** separate permission; an amount (incl. tax) per line, up to the line value
  not yet refunded; the tax share is the line's own.
- **Shipping and other charges:** up to the charges on the basis not yet refunded.
- **Values:** taxable and tax split from the basis line in proportion to the quantity with cumulative rounding — the
  parts of a line always add up to exactly the line value.
- **Refundable balance** = basis total + posted debit notes − refunds counted (requested to reversed; drafts, rejected
  and cancelled requests do not count) − posted credit notes that no refund pays out (they were settled otherwise).
  A refund linked to a credit note is limited to that note's unrefunded amount.
- The balance and line limits are re-checked on submit, on approval (direct or through the workflow) and before a
  payment, each time inside a transaction holding the order's row lock, so concurrent requests can never exceed it.

## Refund workflow

`draft → requested → (pending_approval) → approved | rejected`; then the payment statuses `processing`,
`partially_refunded`, `refunded`, `failed`, `reversed` are **derived from the payments** (`syncPaymentStatus`) and
cannot be set by hand; `cancelled` is possible while no payment is recorded or confirmed. Every allowed change is in
`SalesRefundService::TRANSITIONS`, applied with a conditional update and written to the history. The order's payment
status follows the confirmed refunds (`partially_refunded` / `refunded`, back to `paid` when all are reversed).

Approval: submitting consults the *Refund request approval* workflow with the refund total. When it is active and a
step applies → **Pending approval**, decided in the engine step by step (multi-level and amount limits). Otherwise →
**Requested**, decided directly by a user with `approve` / `reject` — never by the requester while self-approval is
blocked. Rejections need a reason.

## Payments, verification and the bank

| Method kind | Recording needs | Bank effect | Confirmation |
|---|---|---|---|
| Bank transfer, UPI | bank account (active, in the user's bank scope), UTR, bank withdrawal permission | a Phase 5 **withdrawal** created and submitted through `BankTransactionService` (approval workflow, balance check, ledger lock, duplicate check), one per payment (unique link) | only after the bank entry is **posted** |
| Payment gateway | gateway refund id (unique) | none — the gateway refunds from its payout | against the gateway report |
| Marketplace-managed | marketplace refund id (unique) | **none** — deducted from the marketplace settlement, so no duplicate bank payment | against the settlement / seller-hub record |
| Cash | `refund_cash` permission | none | against the cash record |

- A payment is **recorded**, then **confirmed** by a different user with `confirm_payment` and a note of the evidence.
  Recording alone never makes a refund successful.
- **Failed:** marked with a reason (a draft bank entry is cancelled with it); a rejected or cancelled bank entry marks
  the payment failed automatically. Failed payments stay visible; retrying = recording a new payment.
- **Reversed:** non-bank payments with `reverse_payment`; bank-paid payments by reversing the bank entry in Bank
  Accounts, which notifies the refund (`BankTransactionService::onSourceEvent`) — the ledger and the refund stay in step.
- Bank balances are never written directly; reconciliation status of each bank entry is shown on the refund and in the
  bank-linked refunds report.
- No banking passwords, PINs, OTPs or card data are asked for or stored. References are masked in the audit trail and
  follow the `payment_reference` field rule on screens and exports; bank accounts appear only by name and last four
  digits.

## Credit and debit notes

- Against **posted** (or reversed) invoices only. A note copies the invoice's supplier / customer / billing snapshots,
  place of supply, supply type, original number and date.
- **Tax** comes from the invoice line's stored tax rows (`sales_invoice_item_taxes`): quantity lines split each row
  proportionally (crediting a whole line returns exactly its tax), value lines apply the stored rate. No rate is typed
  in, hardcoded or taken from today's product configuration.
- **Credit notes:** returned goods (accepted quantities only), quantity, price, discount or tax corrections, charges,
  invoice cancellation / reversal; never more than is left on the invoice (per line quantity and value, charges and
  total, after other credit notes and posted debit notes). A full credit note on a reversed invoice replaces its
  `CN-PENDING/…` reference.
- **Debit notes:** additional charge or price correction only, with a required adjustment reference, unique per invoice
  while the note is active (database unique key) — the same adjustment cannot be billed twice.
- **Workflow:** draft → submit (*Credit / Debit note approval*) → approved → **post**: re-check, next number, PDF, all
  in one transaction. Posted notes are never edited or deleted; cancellation keeps the number. A credit note that a
  refund pays out cannot be cancelled while that refund is open.
- **Numbering:** per GSTIN, note type and financial year (or never restarting); ≤ 16 characters; `{FY}` / `{FY2}`;
  drawn inside the posting transaction by `UPDATE … SET last_number = last_number + 1` on the counter row (serialises
  concurrent posts); checked against invoices and notes of the GSTIN; database-unique; series with numbered notes are
  locked.
- **PDF:** the invoice layout with *Credit Note* / *Debit Note* titles and labels, the original invoice reference and
  the adjustment reference; stored with a checksum when posted.

## Permissions

`sales_refunds`: view_dashboard, view, view_all, view_own, view_assigned, create, edit_draft, adjust_other, approve,
reject, cancel, record_payment, refund_cash, confirm_payment, mark_failed, reverse_payment, manage_methods,
manage_documents, view_bank_details, view_reports, export_csv, export_excel, view_history. Fields: `customer_name`,
`payment_reference` (masked to the last four characters).

`sales_adjustment_notes`: view, view_all, view_own, view_assigned, create_credit, create_debit, edit_draft, approve,
reject, cancel, manage_series, download_pdf, view_history. Field: `customer_name`.

Record scope: all / own / assigned seller accounts / selected platforms / selected GST registrations / selected
partners (through their GST registrations) / selected bank accounts (refunds paid from them). Role defaults: Accountant
— all refunds and notes, record / confirm / fail payments, bank details, reports and exports, credit and debit notes
(no approval). Manager — own and assigned refunds, create, drafts, cancel, documents, reports, CSV; notes read-only.
Templates: *Sales Manager* (adds approve / reject, credit notes) and the new *Refund Officer* (record and confirm
payments, bank withdrawals, reports).

## Screens

Refunds Dashboard, Refund Requests, New Refund Request (order search → type → lines), refund detail (progress, decision,
amounts, lines, payments with record / confirm / fail / reverse, bank entries, documents, linked notes, history),
Refund Payments (awaiting confirmation / confirmed / failed / reversed), Refund Reports (11), Refund Methods, Credit &
Debit Notes (list, form, detail, PDF), Note Numbering; a **Refunds** tab on every order, a **Credit & debit notes** card
on posted invoices and **Request refund** on inspected returns.

## Reports

Refund register, customer-wise, order-wise, return-wise, platform-wise, payment-method-wise, failed refunds, credit note
register, debit note register, bank-linked refunds and tax adjustment — with date, status, customer, platform, seller
account, bank account, method, partner and GSTIN filters. CSV and Excel each need their own permission, apply field
rules, neutralise formula cells and are logged. "Refunded" always means confirmed payments.

## Security and audit

CSRF on every form; escaped output; parameterised SQL; route permission plus service checks (adjustments, cash,
note creation, bank withdrawals); 404 outside the record scope; maker-checker on payment confirmation; no
self-approval; idempotency keys on request and note forms; private document storage with authorised downloads;
activity log entries with old and new values for create, edit, submit, approve, reject, cancel, payment recorded /
confirmed / failed / reversed, documents, methods, note create / edit / submit / post / cancel, series and exports.

## Changes to earlier phases

- `BankTransactionService`: modules listed in `SOURCE_MODULES` may create withdrawals with their own `source_module`
  and are notified when such an entry is posted, rejected, cancelled or reversed. Nothing else changes.
- `InvoicePdf`: optional labels and extra reference rows (used by notes); invoices render exactly as before.
- Invoice page: the reversal texts now point to credit notes; a credit / debit note card on posted invoices.
- Return page: *Request refund* on inspected returns.
- **Fix (10A):** whole-rupee amounts read from SQLite arrive as integers and were shown as paise (e.g. ₹23.60 for
  ₹2,360) in the return list and return line values. Values are now converted explicitly; MySQL installs were not
  affected (DECIMAL arrives as a string). A regression test covers it.

## Tests

`tests/Integration/SalesRefundTest.php` (11 tests) and `tests/Feature/SalesRefundHttpTest.php` (2 tests) on the 10A
fixture order (Lamp ×3 at ₹1,000 + 18 %, Gift box ×4 at ₹500 + 5 %, invoice ₹5,640, intra-state):

1. Full refund of an accepted return (₹5,640 = ₹5,000 + ₹640), NEFT through a posted bank withdrawal, maker-checker
   confirmation, order payment status.
2. Partial refunds (₹1,180 per lamp) and 3. multiple refunds per order and per return line.
4. Exceeding the balance: accepted quantity, line value, invoice balance, two drafts submitted against one balance,
   cancellation releasing the amount, invalid amounts.
5. Approval: direct, workflow with an amount step, rejection reason, self-approval block, status guards.
6. Successful, failed (bank entry rejected), retried and reversed payments.
7. Bank integration: withdrawal created, posted, balance reduced, unique link, reversal flowing back to the refund.
8. Marketplace refund without any bank entry; duplicate marketplace refund id refused.
9. Credit note generation with tax rows equal to the invoice's, PDF, cancellation keeping the number.
10. Debit note with tax at the invoice rate, unique reference, raised refundable balance, reference freed on cancel.
11. Numbering: inside a transaction only, sequential draws, FY restart, database-unique numbers, locked series.
12. Tax snapshot: a later product tax change does not change posted notes.
13. Permissions, view_own scope, adjustment / cash / bank / note permissions, masked names in reports and CSV, export
   permissions, CSRF, 404 outside scope, audit entries with masked references.
14. Regression: the full suite below; count tests updated for the new modules, template, workflows, setting, tables
   and help category.

Full suite (SQLite): **317 passed, 0 failed, 8,359 assertions** (304 before, +13 Phase 10B tests) — Phases 1 – 10A unchanged and passing.

## Help guides

New category **Phase 10B – Refunds & Credit/Debit Notes** with 13 guides (overview, eligibility with full / partial /
adjustment examples, creating requests, approval, recording and confirming payments, bank integration, credit notes,
debit notes, numbering, GST adjustment concepts, dashboard and reports, refund methods), 25 real screenshots of the
application and two diagrams, readable by every signed-in user and editable only by documentation administrators.

## Known limitations

- No payment-gateway or marketplace refund APIs are called; gateway and marketplace refunds are recorded and confirmed
  manually against their reports.
- A partially paid order's paid amount is not tracked, so cancellation refunds are limited by the order value.
- When all refunds of an order are reversed, its payment status returns to *paid*.
- Tax inside refunds is informational; the credit note is the tax document. Notes round each tax type separately, so a
  credit note and the refund paying it can differ by a paisa.
- No accounting entries, settlement matching or GST return preparation (Phases 10C, 12, 13).
