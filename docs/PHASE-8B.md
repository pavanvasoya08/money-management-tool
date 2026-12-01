# Phase 8B — Seller Account Management

Phase 8B adds **seller accounts**: the stores and seller registrations the business has on each Phase 8A platform — Amazon Seller Account 1 and 2, Flipkart Seller Account 1, the own web store, and so on. A platform can have any number of them; every account belongs to exactly one existing platform.

It includes:
- a seller account dashboard built from the account master only (no orders or sales);
- add, edit and view, search, filters and CSV / Excel / PDF export;
- dated GST registration, business activity, partner and warehouse mappings, a default GST registration, default inventory warehouse and default business currency;
- account configuration and preferences;
- a manual / derived connection status;
- activation through an optional approval workflow, plus deactivation, archiving and restoring;
- **encrypted marketplace credentials** with masking, rotation and revocation;
- per-account **user assignments** with access levels;
- private documents, an insert-only history, a settings page and 11 help guides with screenshots.

It extends Phase 8A and replaces nothing. Permissions, record scope, field rules, resource assignments, approval workflows and the audit log are the existing Phase 2 systems; no second permission engine was added. Platforms (8A), GST registrations and business activities (4), partners (3), warehouses (7) and users (1–2) are reused, never duplicated.

**Scope boundary.** Phase 8B does **not** include:
- marketplace API calls, authentication or token refresh;
- product, inventory or order synchronisation;
- webhooks;
- sales, returns or settlements.

Credentials are stored for Phase 8C but nothing is sent to, or checked against, a marketplace. Phase 8C is not started.

## Updating from Phase 8A

```bash
git pull
composer install                              # refreshes the autoloader (new classes)
php bin/console key:generate --credentials    # once: writes CREDENTIALS_KEY to .env (encrypts seller credentials)
php bin/console migrate                       # 1 new migration: 000035 (10 seller account tables)
php bin/console db:seed                       # permissions, 1 workflow, 2 settings, role defaults, 11 help guides
php bin/console app:check                     # now also reports "CREDENTIALS_KEY set"
```

**XAMPP:** run the same commands in the XAMPP Shell from the project folder. `php bin/console migrate --pretend` prints the MySQL SQL first. The migration has:
- 10 tables;
- 41 foreign keys, all `RESTRICT` or `SET NULL` except the user-assignment link, which follows the user (`CASCADE`, like the Phase 2 resource assignments);
- identifiers of at most 64 characters;
- rollback support.

The schema builder now shortens generated index and foreign-key names longer than 64 characters to a 55-character prefix plus an 8-character hash. Every existing name was 64 characters or fewer and is unchanged.

**Back up `CREDENTIALS_KEY` separately from the database.** It is not in the database. Without it, stored credentials cannot be read; they would have to be entered again. If the key is missing or malformed, the Credentials tab and `app:check` say so, and nothing can be saved. The application never falls back to storing values unencrypted.

**What the seeder does on an existing install**
- **Module.** A new module, `ecommerce_seller_accounts`, with 25 actions:
  - the 18 from the specification: `view, create, edit, activate, deactivate, archive, manage_settings, manage_gst_mappings, manage_business_mappings, manage_warehouse_mappings, manage_credentials, rotate_credentials, delete_credentials, view_masked_credentials, manage_documents, manage_users, export, view_history`;
  - `view_dashboard`, `view_all`, `view_own`, `view_assigned` (record scope), `approve` (activation workflow), `download_documents` and `print`.
- **Field rules.**
  - `external_seller_id` (sensitive) and `store_url`;
  - `internal_description` (covers notes) and `partner_mappings` (both sensitive, hidden by default).
- **Resource type.** The Phase 2 placeholder `seller_account` now points to `ecommerce_seller_accounts`, so "assigned seller accounts" scopes and Control Center assignments work.
- **Workflow.** **Seller account activation approval** is added inactive; approvers need `ecommerce_seller_accounts.approve`.
- **Settings.** Two settings in the new `ecommerce` group:
  - credential expiry warning: 30 days;
  - require an expiry date on every credential: off.
- **Default grants**, applied once (`seller_accounts_defaults_released`); later changes by a Super Admin are kept.
  - **Accountant:** dashboard, view all accounts, download documents, history, export, print. No credentials, not even masked.
  - **Manager:** add and edit accounts, configuration, warehouse mappings, documents, history, export. Cannot activate, deactivate, archive, map GST / business / partners, touch credentials or assign users.
  - **Super Admin** has everything; **Viewer** and **Partner** get nothing.
- **Data.** Creates **no** seller accounts or credentials.

## Seller accounts

| Field | Notes |
|---|---|
| ID / UUID | Auto-increment id plus a UUID for integrations, orders, returns and settlements |
| Seller account name | Required, unique per platform (case-insensitive) |
| Account code | Optional; numbered from the platform code (`AMAZON-01`, `AMAZON-02` …). Unique across all accounts |
| Platform | An existing, non-archived Phase 8A platform. Can change only while the account is under setup |
| External seller ID | Unique per platform (case-insensitive) unless **Shared ID** is ticked for platforms that really reuse one ID |
| Store name, store URL | URL must be `http(s)://` |
| Country, region, currency, time zone | Empty country, currency and time zone take the platform's values |
| Account opening date | Not in the future |
| Internal description, notes | Sensitive field |
| Account status | `under_setup` → `pending_approval` → `active` ↔ `inactive`; any → `archived`; archived → restore as `inactive` |
| Connection status | See below |
| Display name, default GST registration, default warehouse, business currency, order / invoice prefixes | Configuration tab |

**Activation** needs:
- an active platform;
- at least one linked GST registration;
- a default GST registration;
- a default warehouse.

It goes through the **Seller account activation approval** workflow:
- **Inactive workflow** (the default): the request is approved automatically and recorded.
- **Active workflow:** the account waits as *Pending approval*. Approval makes it active; rejection returns it to its previous status with the reason.

**Deactivation** needs a reason and deletes nothing.

**Archiving** needs a reason:
- **Blocked** while an activation request is pending. Orders, invoices, dispatches, returns and settlements from Phase 9+ will be added as hard blockers.
- **Confirmation required** when mappings, credentials or assigned users are listed.
- **On archive:** all credentials are revoked and erased, the connection becomes *Disabled* and the account is read-only.
- **Restore** brings it back as *Inactive* with connection *Configuration required*.

Accounts are **never deleted**.

A Phase 8A platform can no longer be archived while it has seller accounts that are not archived. This uses the hard-blocker hook that 8A reserved.

## Mappings, defaults and settings

| Tab | Target (existing records) | Permission (+ access level when seen through an assignment) |
|---|---|---|
| GST | Phase 4 GST registrations you can see | `manage_gst_mappings` (+ configuration) |
| Business mapping | Business activities; partners (sensitive field); default business currency | `manage_business_mappings` (+ configuration) |
| Warehouses | Phase 7 warehouses you can see | `manage_warehouse_mappings` (+ configuration) |
| Configuration | Display name, default GST / warehouse (must be one of the account's active links), currency, time zone, unique order and invoice prefixes, preferences, connection status | `manage_settings` (+ configuration) |

Mappings reuse the existing dated-mapping service:
- links have from / to dates and are ended with a reason;
- ended links are kept as history, and every change is logged;
- an account can use several GST registrations and warehouses, and one partner can run several accounts;
- an account default cannot be ended while it is the default;
- links are **scopes, never ownership**: no profit-sharing percentage or partner right is derived from them.

**Preferences** are saved per account:
- inventory synchronisation;
- product mapping;
- order import;
- notifications.

The page labels the integration preferences "Not active yet". Nothing synchronises in 8B, and there is no alert system yet: the notification preference is stored for later.

## Connection status

| Status | Set by |
|---|---|
| Not configured, Configuration required, Disconnected, Suspended, Disabled | Hand (Disconnected, Suspended and Disabled need a reason) |
| Ready for integration | Hand, only with at least one valid (not expired) credential; drops back to *Configuration required* when the last valid credential is revoked |
| Credentials expired | Automatically, when an active credential passes its expiry date; it returns to *Configuration required* when no expired credential remains |
| Connected, Authentication failed | Only a verified marketplace connection (Phase 8C). Refused by hand |

## Credential security

- **Types:**
  - API key and API secret;
  - access token and refresh token;
  - client ID and client secret;
  - merchant ID;
  - marketplace-specific identifier.

  Each has a label and an optional expiry date. The setting *Require an expiry date on every credential* makes the date mandatory.
- **Encryption:** AES-256-GCM (authenticated) with a random 96-bit nonce and a 128-bit tag.
  - **Key:** `CREDENTIALS_KEY` from the environment, separate from `APP_KEY`, never stored in the database and never logged. Only a 16-character key fingerprint (`key_id`) is stored with each value.
  - **Row binding:** each ciphertext is bound to its row's UUID through additional authenticated data, so a ciphertext copied to another row, or tampered with, fails to decrypt.
- **Never shown again:**
  - After saving, pages and queries select metadata only: type, label, masked hint, length, version, expiry and status. The list never reads the `secret_ciphertext` or `fingerprint` columns.
  - The masked hint keeps the last four characters of values of 16+ characters, and none of shorter values.
  - The value field is a password input with autocomplete off.
  - A failed save never re-fills the value. Inputs named like `*secret*` are excluded from the flashed "old input".
- **Access, stricter than viewing:**
  - masked list: `view_masked_credentials`;
  - add / update: `manage_credentials`; rotate: `rotate_credentials`; revoke: `delete_credentials`;
  - **plus**, for everyone except Super Admins, an assignment on that account with **credential access**. Seeing all seller accounts is not enough.
- **Audit:** creation, detail changes, rotation, revocation, archiving and re-keying are written to the account history and the activity log with type, label, masked hint, version and expiry, never a value. Tests search every history and log row for the secret.
- **Never exported:** exports carry a "Credentials are never exported" line and no credential columns.
- **Refused:** labels that look like marketplace login passwords, PINs, OTPs, UPI or net-banking logins are rejected with a message to use API / OAuth credentials. Duplicate values on one account are detected by a keyed HMAC fingerprint, without decrypting.
- **Rotation:** the new value is stored as the next version, linked to the previous one. The previous ciphertext and fingerprint are erased (status *rotated*). A reason is required, and the same value is refused.
- **Revocation (delete):** the ciphertext and fingerprint are erased; the metadata row stays for the audit trail.
- **Encryption-key rotation:**
  1. Set `CREDENTIALS_KEY_PREVIOUS` to the old key.
  2. Run `key:generate --credentials --force`.
  3. Run `credentials:rekey`, which re-encrypts every active value with the new key and logs it.
  4. Remove the previous key.

  Values stay readable throughout.
- **Integration access:** `CredentialVault::reveal()` is for the Phase 8C integration layer only. No route, page, export or log calls it.
- **Missing or invalid key:** saving and rotating refuse with a clear message, and the dashboard, Credentials tab and settings page show the problem.

## User assignments

The **Users & permissions** tab, which needs `manage_users` (Super Admins by default), assigns users to one account with access levels:
- view, always;
- edit, configuration, credentials, documents and export.

Each assignment is kept in sync with the Phase 2 `user_resource_assignments` row (type `seller_account`), so the existing "assigned records" scope decides visibility. The access levels then narrow what the user may do on that account. An assignment never grants a permission: the user still needs the matching permission from their role.

Effective rule:
- The **permission** is always required.
- Super Admins, users who see all accounts, and an account's creator act with their permissions, **except for credentials**.
- Users who see an account only through an assignment act within its access levels. A Control Center assignment without levels gives view access only.

Export includes only accounts with export access for assigned users. Outside the record scope, an account and all its sub-resources (tabs, credentials, rotation page, documents, edits) return **404**.

## Pages

| Page | Route |
|---|---|
| Seller account dashboard | `/ecommerce/seller-accounts/dashboard` |
| All seller accounts (filters, CSV / Excel / PDF export) | `/ecommerce/seller-accounts` |
| Add / edit seller account | `/ecommerce/seller-accounts/create`, `/ecommerce/seller-accounts/{id}/edit` |
| Seller account details: 9 tabs (Overview, Configuration, GST, Business mapping, Warehouses, Credentials, Documents, Users & permissions, History) | `/ecommerce/seller-accounts/{id}?tab=…` |
| Credential rotation | `/ecommerce/seller-accounts/{id}/credentials/{cred}/rotate` |
| Account history (all accounts) | `/ecommerce/seller-accounts/history` |
| Seller account settings (rules, encryption status and key-rotation steps, activation workflow) | `/ecommerce/seller-accounts/settings` |

The E-commerce sidebar section gained Seller Account Dashboard, Seller Accounts, Seller Account History and Seller Account Settings. The platform page's **Seller accounts** tab (an 8A placeholder) now lists the platform's accounts. The approvals page explains seller account activation requests. The version is `1.8.1-phase8b`.

## Help & User Guide

New category **Phase 8B – Seller Account Management** with 11 guides, each with real annotated screenshots from demo data:
- Seller account dashboard;
- Finding and exporting seller accounts;
- Adding a seller account;
- Seller account configuration;
- GST mappings, business mappings and warehouse mappings;
- Managing marketplace credentials;
- Rotating credentials;
- Assigning users to seller accounts;
- Activating, deactivating and archiving seller accounts (with documents, history and settings).

They are readable by every signed-in user. This was checked with a viewer account that has no e-commerce access, and which still gets 403 on the module itself. The 8A guides that mentioned "Phase 8B" were updated, and all 8A screenshots were recaptured with the new navigation.

## Integration readiness

- **Phase 8C:**
  - `CredentialVault::reveal()` and the credential rows (type, version, expiry, `key_id`) are ready for authentication and token refresh.
  - `connection_status` / `connection_changed_at` take *Connected* / *Authentication failed* from a verified connection.
  - The preferences hold the sync choices.
- **Phase 9:** orders, invoices and dispatches reference `ecommerce_seller_accounts.id`. The order / invoice prefixes, default GST registration and default warehouse are in place, and the Phase 2 `sales_orders` module already scopes by `seller_account_id`.
- **Phase 10:** returns and settlements per seller account; `archiveCheck()` has a `blockers` list ready for them.

## Testing

`php tests/run.php` → **228 passed, 0 failed, 4,651 assertions** (SQLite, PHP 8.3 sandbox).

New tests:
- **`tests/Integration/SellerAccountTest.php`** (9 tests, 154 assertions). It covers:
  - multiple accounts per platform, code numbering and uniqueness (name per platform, code, external ID per platform, shared IDs), validation, platform change only under setup;
  - GST, warehouse, business-activity and partner mappings, defaults that must be linked, prefixes, preferences, no profit sharing;
  - activation with the workflow inactive and with an approval step (reject, then approve), deactivation, connection-status rules;
  - **credential encryption** (ciphertext only, decryptable by the vault, AAD row binding, tamper detection), **masking**, lists without ciphertext, forbidden password / PIN / OTP labels, duplicates, and **no secret in history or activity logs**;
  - **rotation** (new version, old value erased, reason, same value refused), detail edits, expiry derivation and recovery, revocation, missing and malformed key (fail closed);
  - **encryption-key rotation** with `rekeyAll()`;
  - archive revoking credentials, the platform archive blocker, restore;
  - **assignments** in sync with the Phase 2 table, the assigned scope, access levels, credentials needing an assignment even with view_all, change and removal;
  - **secure document storage**.
- **`tests/Feature/SellerAccountSecurityTest.php`** (3 HTTP tests, 396 assertions). It covers:
  - every page and every tab renders without PHP notices or inline styles, and **no page contains the secret or any ciphertext**;
  - export without credentials;
  - add, add credential, failed save without echo, and rotate through the forms;
  - the platform archive is blocked;
  - viewer gets 403 everywhere;
  - accountant is read-only and sees no credentials;
  - manager cannot activate, add credentials or assign users;
  - CSRF;
  - an assigned user sees only their account in list, dashboard and history, gets 404 on the other account and its sub-resources, can manage credentials only through the assignment, and cannot revoke without the permission;
  - cross-account document ids are refused, and files are never public.
- **Phase 8A and Phase 1–7 regression.** All earlier tests pass unchanged, except count updates:
  - modules 28;
  - settings 36 (+2) and internal flags (+1);
  - inactive workflows 40 (+1);
  - help categories 9 and guides ≥ 125;
  - new migration tables.

A crawl of all seller-account pages on demo data found no server errors and no PHP notices:
- admin opened 115 pages, the accountant 86 and the manager 96;
- the viewer and the partner login got 403 on every seller-account page;
- an extra scan of every tab, export and history page found **no** demo secret or ciphertext.

## Known limits (honest list)

- **MySQL:** tests run on SQLite here. The MySQL DDL was generated and checked (`migrate --pretend`: 10 tables, 41 foreign keys, identifiers ≤ 64 characters) but not executed against a MySQL server in this sandbox.
- **No integrations:** nothing connects to a marketplace. Credentials are not validated, *Connected* never appears, and the sync preferences are stored only.
- **No alerts:** there is no e-mail or in-app notification system yet. Expiring credentials and accounts needing attention are shown on the dashboard and list.
- **Key management:** the encryption key lives in the server's `.env`, not in an external key-management service. Rotation is supported through `CREDENTIALS_KEY_PREVIOUS` + `credentials:rekey`.
- **Control Center assignments:** an assignment of type *Seller accounts* made in the Control Center gives view-only access. Access levels are set on the account's Users & permissions tab.
- **Charts:** the dashboard uses tiles and tables, no Chart.js charts.
