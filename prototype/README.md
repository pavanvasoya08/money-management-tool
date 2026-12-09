# PMM — Phase 2 UI prototype

A standalone, clickable prototype of the Personal Money Management interface. It sets the visual and component baseline for the Laravel build in later phases.

> **Prototype only.** Sign-in, permissions, calculations and saving are simulated in the browser. Nothing here is production authentication, authorization, financial logic or data persistence. Every name, email, amount and reference is fictional.

## How to open

1. Open `prototype/index.html` in a current browser (Chrome, Edge, Firefox or Safari). Double-clicking the file works; no server or build step is needed.
2. An internet connection is needed: Bootstrap, Bootstrap Icons, Chart.js and Inter load from the jsDelivr CDN at pinned versions.
3. Use the dark **View as** bar at the top to switch between the four demo accounts:
   - **Super Admin** — Aarav Mehta
   - **Admin** — Neha Kapoor, with only the five default grants
   - **Regular User** — Rohan Sharma
   - **Basic tracker** — Priya Nair, a custom role with some modules removed

   **Auth screens** opens the sign-in flow. The choice is remembered in the browser's local storage.

Useful starting points:
- `#/login` — sign-in, OTP, forgot, reset and set-password, expired link
- `#/dashboard` — personal workspace
- `#/admin` — administration (Super Admin or Admin)
- `#/admin/roles` — permission matrix
- `#/transactions/new` — transaction form; use the "Prototype states" card to show the duplicate warning and validation errors
- `#/recycle-bin` — restore, permanent delete and empty bin

## Structure

```
prototype/
  index.html                 Shell: CDN links, toast stack, script order
  assets/css/tokens.css      Design tokens (single source of every colour, size, radius, shadow, z-index)
  assets/css/app.css         Component and layout styles; maps tokens onto Bootstrap 5.3 variables
  assets/js/data.js          Fictional demo data, permission catalogue keys, personas
  assets/js/ui.js            Reusable UI component functions (future Blade components)
  assets/js/app.js           Hash router, session/persona switch, permission checks, layout shell
  assets/js/screens-*.js     Screens: auth, finance, insights, account/support, admin
```

**Stack:** HTML5, CSS3, Vanilla JavaScript (ES6+), Bootstrap 5.3.8, Bootstrap Icons 1.13.1, Chart.js 4.5.1 and Inter (Fontsource 5.2.8). No other framework or package is used, and there is no dark mode.

## Component → Blade mapping

Each `PMM.ui` function is written as the props of the Blade component it will become.

| Prototype function | Future Blade component |
|---|---|
| `shell()` in app.js, `authLayout()` | `<x-layouts.app>`, `<x-layouts.auth>` (admin uses the app layout with the admin nav) |
| sidebar / header / footer parts of `shell()` | `<x-layout.sidebar>`, `<x-layout.header>`, `<x-layout.footer>`, `<x-layout.workspace-switcher>` |
| `pageHeader({title, subtitle, crumbs, actions})` | `<x-page-header>` with `<x-breadcrumbs>` and an `actions` slot |
| `card({title, subtitle, actions, body, footer})` | `<x-card>` with header/actions/footer slots |
| `input`, `currency`, `select`, `textarea`, `check`, `upload` | `<x-form.input>` (text/number/email/password/date/time), `<x-form.currency>`, `<x-form.select>`, `<x-form.textarea>`, `<x-form.check>` (checkbox/radio/switch), `<x-form.upload>` |
| `field` (label, required marker, help, error) | `<x-form.field>` wrapper used by all form components |
| `formActions(right, left)` | `<x-form.actions>` (sticky bottom bar) |
| `btn(label, {variant, size, icon, loading, disabled, iconOnly})`, `rowActions` | `<x-button>`, `<x-icon-button>`, `<x-dropdown-actions>` |
| `dataTable(cfg)` + `bindTable` | `<x-data-table>`: toolbar, search, filters, sort, select all, bulk bar, row menu, pagination, page size, empty, loading and no-results states |
| `alert`, `toast`, `confirm({typeToConfirm})`, `state`, `skeleton` | `<x-alert>`, `<x-toast>`, `<x-confirm-modal>` (delete and permanent-delete variants), `<x-empty-state>`, `<x-skeleton>` |
| `amount`, `typeBadge`, `statusBadge`, `dueIndicator`, `progress`, `kpi` | `<x-money>`, `<x-txn-type-badge>`, `<x-status-badge>`, `<x-due-indicator>`, `<x-progress>` (budget/goal), `<x-stat-card>` |
| `chart` / `chartBox` | `<x-chart>` (reads chart colours from tokens; INR tooltips) |
| `periodSelector`, `fySelector`, `dataMode` | `<x-period-select>`, `<x-fy-select>`, `<x-data-mode>` (Live Data / Frozen snapshot) |

The production rules stay the same:
- Components take properties and slots and hold no financial business logic.
- Every colour comes from `tokens.css`.
- Showing or hiding something in the UI never replaces server-side authorization.

## Reference screenshots

All 80 reference screenshots supplied for Phase 2 were inspected. They are one admin template, and these patterns were adapted from it:
- white sidebar with section labels
- grey canvas with white rounded cards
- filled inputs
- status pills
- listing toolbar (search, filters, Download + Add, page-size selector)
- two-column create forms with a sticky action bar
- profile-card + tabs detail pages
- settings with a vertical menu
- 6-box OTP
- role cards + table
- notification and user-menu dropdowns
- toasts

Patterns for modules PMM does not have were not used, for example chat, mail, kanban, pricing, social sign-in, sign-up and dark mode.

## Known prototype limits

- **Simulated behaviour:** data resets on reload, and filters inside the filter drawer, uploads and exports are illustrative.
- **Charts:** chart figures are placeholders that follow the approved metrics; they are not computed by the approved calculation rules.
- **Fonts and libraries:** these come from a CDN here; production will self-host them.
