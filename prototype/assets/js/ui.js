/*
 * PMM UI component library (prototype).
 * Each function here mirrors a planned Laravel Blade component (see prototype/README.md),
 * e.g. PMM.ui.btn()  ->  <x-button>,  PMM.ui.dataTable() -> <x-data-table>.
 * Components only format and present data. They contain no financial business logic.
 */
window.PMM = window.PMM || {};

PMM.ui = (() => {
  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const attrs = (o = {}) => Object.entries(o).filter(([, v]) => v !== undefined && v !== null && v !== false)
    .map(([k, v]) => (v === true ? k : `${k}="${esc(v)}"`)).join(' ');
  let uid = 0;
  const id = (p = 'pmm') => `${p}-${++uid}`;

  /* ---------- Formatting (presentation only) ---------- */
  const inr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const inr0 = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR', maximumFractionDigits: 0 });
  const money = (n, opts = {}) => (opts.compact ? inr0 : inr).format(Number(n || 0));
  const num = (n) => new Intl.NumberFormat('en-IN').format(n);
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const date = (s) => { if (!s || s === '—') return '—'; const [d] = String(s).split(' '); const [y, m, dd] = d.split('-'); return `${dd} ${MONTHS[+m - 1]} ${y}`; };
  const dateTime = (s) => { if (!s || s === '—') return '—'; const [, t] = String(s).split(' '); return `${date(s)}${t ? `, ${t}` : ''}`; };
  const initials = (name) => String(name).split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]).join('').toUpperCase();

  /* ---------- Financial components ---------- */
  const TYPE = {
    income: { label: 'Income', cls: 'income', icon: 'bi-arrow-down-left', sign: '+' },
    expense: { label: 'Expense', cls: 'expense', icon: 'bi-arrow-up-right', sign: '−' },
    transfer: { label: 'Transfer', cls: 'transfer', icon: 'bi-arrow-left-right', sign: '' },
    refund: { label: 'Refund', cls: 'refund', icon: 'bi-arrow-counterclockwise', sign: '+' },
    obligation_out: { label: 'Loan/EMI paid', cls: 'obligation', icon: 'bi-box-arrow-up-right', sign: '−' },
    obligation_in: { label: 'Loan received', cls: 'obligation', icon: 'bi-box-arrow-in-down-left', sign: '+' }
  };
  // <x-currency> : amount with sign and semantic class; meaning never carried by colour alone
  const amount = (n, type = 'neutral', opts = {}) => {
    const t = TYPE[type];
    const sign = opts.noSign || !t ? '' : t.sign;
    const cls = t ? t.cls : type;
    return `<span class="pmm-amount is-${cls} ${opts.size === 'lg' ? 'pmm-amount-lg' : ''}">${sign ? `<span aria-hidden="true">${sign}</span><span class="visually-hidden">${t.label} </span>` : ''}${money(n)}</span>`;
  };
  // <x-transaction-type-badge>
  const typeBadge = (type) => { const t = TYPE[type] || { label: type, cls: 'neutral', icon: 'bi-dot' }; return `<span class="pmm-badge badge-${t.cls}"><i class="bi ${t.icon}" aria-hidden="true"></i>${t.label}</span>`; };
  // <x-status-badge>
  const STATUS = {
    completed: 'success', active: 'success', paid: 'success', published: 'success', achieved: 'success', 'on track': 'success', success: 'success', activated: 'success', reconciled: 'success',
    pending: 'warning', 'awaiting confirmation': 'warning', 'partially repaid': 'warning', upcoming: 'info', 'due today': 'warning', behind: 'warning', scheduled: 'info', draft: 'neutral', unpublished: 'neutral',
    failed: 'danger', overdue: 'danger', blocked: 'danger', locked: 'danger', inactive: 'neutral', cancelled: 'neutral', stopped: 'neutral', 'pending setup': 'info'
  };
  const statusBadge = (s) => `<span class="pmm-badge pmm-badge-dot badge-${STATUS[String(s).toLowerCase()] || 'neutral'}">${esc(s.charAt(0).toUpperCase() + s.slice(1))}</span>`;
  const badge = (text, tone = 'neutral', icon = '') => `<span class="pmm-badge badge-${tone}">${icon ? `<i class="bi ${icon}" aria-hidden="true"></i>` : ''}${esc(text)}</span>`;
  const tag = (t) => `<span class="pmm-tag"><i class="bi bi-hash" aria-hidden="true"></i>${esc(t)}</span>`;
  // <x-due-date-indicator>
  const dueIndicator = (due, today = PMM.data.today) => {
    if (!due || due === '—') return '<span class="text-muted">—</span>';
    const d = (new Date(due) - new Date(today)) / 86400000;
    if (d < 0) return `<span class="pmm-badge badge-danger"><i class="bi bi-exclamation-circle" aria-hidden="true"></i>Overdue ${Math.abs(d)}d</span> <span class="fs-xs text-muted">${date(due)}</span>`;
    if (d === 0) return `<span class="pmm-badge badge-warning"><i class="bi bi-alarm" aria-hidden="true"></i>Due today</span>`;
    if (d <= 7) return `<span class="pmm-badge badge-warning"><i class="bi bi-clock" aria-hidden="true"></i>In ${d}d</span> <span class="fs-xs text-muted">${date(due)}</span>`;
    return `<span class="fs-sm">${date(due)}</span>`;
  };
  // <x-progress> (budget & goal progress); label always states the percentage in text
  const progress = (pct, opts = {}) => {
    const p = Math.max(0, Math.round(pct));
    const tone = opts.tone || (opts.kind === 'budget' ? (p >= 100 ? 'over' : p >= (opts.threshold || 80) ? 'warn' : 'ok') : 'primary-token');
    return `<div class="d-flex align-items-center gap-2 ${opts.cls || ''}"><div class="progress flex-grow-1" role="progressbar" aria-label="${esc(opts.label || 'Progress')}" aria-valuenow="${p}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar bg-${tone}" style="width:${Math.min(p, 100)}%"></div></div><span class="fs-xs fw-semibold ${p >= 100 && opts.kind === 'budget' ? 'text-expense' : ''}" style="min-width:3.2em;text-align:right">${p}%</span></div>`;
  };
  // <x-data-mode-indicator> Live Data vs Frozen Snapshot (U-1, N-10)
  const dataMode = (mode, detail = '') => mode === 'live'
    ? `<span class="pmm-badge badge-live"><i class="bi bi-broadcast" aria-hidden="true"></i>Live Data — not yet frozen</span>${detail ? ` <span class="fs-xs text-muted">${esc(detail)}</span>` : ''}`
    : `<span class="pmm-badge badge-frozen"><i class="bi bi-snow2" aria-hidden="true"></i>Frozen snapshot</span>${detail ? ` <span class="fs-xs text-muted">${esc(detail)}</span>` : ''}`;
  // <x-kpi-card> / <x-financial-summary-card>
  const kpi = ({ label, value, icon, tone = 'primary', foot = '', valueHtml }) => `
    <div class="pmm-card pmm-kpi">
      <div class="pmm-kpi-top"><span class="pmm-kpi-label">${esc(label)}</span>${icon ? `<span class="pmm-kpi-icon tone-${tone}" aria-hidden="true"><i class="bi ${icon}"></i></span>` : ''}</div>
      <div class="pmm-kpi-value">${valueHtml || esc(value)}</div>
      ${foot ? `<div class="pmm-kpi-foot">${foot}</div>` : ''}
    </div>`;
  const avatar = (name, size = '') => `<span class="pmm-avatar ${size}" aria-hidden="true">${esc(initials(name))}</span>`;

  /* ---------- Layout components ---------- */
  // <x-page-header>
  const pageHeader = ({ title, subtitle = '', crumbs = [], actions = '' }) => `
    <div class="pmm-page-header">
      <div class="min-w-0">
        ${crumbs.length ? `<nav aria-label="Breadcrumb"><ol class="breadcrumb">${crumbs.map((c, i) => i === crumbs.length - 1 ? `<li class="breadcrumb-item active" aria-current="page">${esc(c.label)}</li>` : `<li class="breadcrumb-item"><a href="${c.href}">${esc(c.label)}</a></li>`).join('')}</ol></nav>` : ''}
        <h1 class="pmm-page-title">${esc(title)}</h1>
        ${subtitle ? `<p class="pmm-page-subtitle">${subtitle}</p>` : ''}
      </div>
      ${actions ? `<div class="pmm-page-actions">${actions}</div>` : ''}
    </div>`;
  // <x-card>
  const card = ({ title = '', subtitle = '', actions = '', body = '', footer = '', bodyClass = 'pmm-card-body', cls = '', headerCls = '', id: cid }) => `
    <section class="pmm-card ${cls}" ${cid ? `id="${cid}"` : ''} ${title ? `aria-label="${esc(title)}"` : ''}>
      ${title || actions ? `<div class="pmm-card-header ${headerCls}"><div class="min-w-0">${title ? `<h2 class="pmm-card-title">${esc(title)}</h2>` : ''}${subtitle ? `<p class="pmm-card-subtitle">${subtitle}</p>` : ''}</div>${actions ? `<div class="d-flex gap-2 align-items-center flex-wrap">${actions}</div>` : ''}</div>` : ''}
      <div class="${bodyClass}">${body}</div>
      ${footer ? `<div class="pmm-card-footer">${footer}</div>` : ''}
    </section>`;

  /* ---------- Buttons ---------- */
  // <x-button variant size icon loading disabled href>
  const btn = (label, { variant = 'primary', size = '', icon = '', href = '', attr = {}, iconOnly = false, loading = false, disabled = false } = {}) => {
    const cls = `btn btn-${variant} ${size ? `btn-${size}` : ''} ${iconOnly ? 'btn-icon' : ''} ${attr.class || ''}`;
    const inner = `${loading ? '<span class="spinner-border" role="status" aria-hidden="true"></span>' : icon ? `<i class="bi ${icon}" aria-hidden="true"></i>` : ''}${iconOnly ? `<span class="visually-hidden">${esc(label)}</span>` : `<span>${esc(label)}</span>`}`;
    const a = { ...attr, class: cls.trim(), title: iconOnly ? label : attr.title, 'aria-busy': loading ? 'true' : undefined };
    if (href && !disabled) return `<a href="${href}" ${attrs(a)}>${inner}</a>`;
    return `<button type="${attr.type || 'button'}" ${attrs({ ...a, disabled: disabled || loading })}>${inner}</button>`;
  };
  // <x-row-actions> : kebab dropdown for table rows
  const rowActions = (items) => `
    <div class="dropdown">
      <button class="btn btn-plain btn-sm btn-icon" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Actions"><i class="bi bi-three-dots" aria-hidden="true"></i><span class="visually-hidden">Actions</span></button>
      <ul class="dropdown-menu dropdown-menu-end">${items.filter(Boolean).map((it) => it === '-' ? '<li><hr class="dropdown-divider"></li>' : `<li><${it.href ? `a href="${it.href}"` : 'button type="button"'} class="dropdown-item ${it.danger ? 'text-danger' : ''}" ${it.action ? `data-action="${it.action}"` : ''} ${it.data ? attrs(it.data) : ''}><i class="bi ${it.icon}" aria-hidden="true"></i>${esc(it.label)}</${it.href ? 'a' : 'button'}></li>`).join('')}</ul>
    </div>`;

  /* ---------- Form components ---------- */
  // <x-form.field> wraps label, required marker, control, helper text and validation error
  const field = ({ label, name, required = false, help = '', error = '', control, col = '', idFor }) => `
    <div class="${col || 'mb-3'}">
      ${label ? `<label class="form-label" for="${idFor || name}">${esc(label)}${required ? '<span class="pmm-required" aria-hidden="true">*</span><span class="visually-hidden"> (required)</span>' : ''}</label>` : ''}
      ${control}
      ${error ? `<div class="invalid-feedback d-block" id="${idFor || name}-error"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>${esc(error)}</div>` : ''}
      ${help ? `<div class="form-text" id="${idFor || name}-help">${help}</div>` : ''}
    </div>`;
  const describedBy = (name, help, error) => [error ? `${name}-error` : '', help ? `${name}-help` : ''].filter(Boolean).join(' ') || undefined;
  // <x-form.input type=text|email|number|password|date|datetime-local|time>
  const input = ({ label, name, type = 'text', value = '', placeholder = '', required, help, error, col, attr = {}, size }) => field({ label, name, required, help, error, col,
    control: type === 'password'
      ? `<div class="input-group"><input ${attrs({ id: name, name, type, value, placeholder, required, class: `form-control ${error ? 'is-invalid' : ''}`, 'aria-describedby': describedBy(name, help, error), 'aria-invalid': error ? 'true' : undefined, ...attr })}><button class="btn btn-default" type="button" data-toggle-password="${name}" aria-label="Show password"><i class="bi bi-eye" aria-hidden="true"></i></button></div>`
      : `<input ${attrs({ id: name, name, type, value, placeholder, required, class: `form-control ${size ? `form-control-${size}` : ''} ${error ? 'is-invalid' : ''}`, 'aria-describedby': describedBy(name, help, error), 'aria-invalid': error ? 'true' : undefined, ...attr })}>` });
  // <x-form.currency> INR only, ₹ prefix, 2 decimals
  const currency = ({ label = 'Amount', name, value = '', required, help, error, col, attr = {} }) => field({ label, name, required, help, error, col,
    control: `<div class="input-group"><span class="input-group-text" aria-hidden="true">₹</span><input ${attrs({ id: name, name, type: 'text', inputmode: 'decimal', value, placeholder: '0.00', required, class: `form-control text-end ${error ? 'is-invalid' : ''}`, 'data-currency': true, 'aria-describedby': describedBy(name, help, error), 'aria-invalid': error ? 'true' : undefined, ...attr })}></div>` });
  // <x-form.select> (data-searchable adds a filter box inside long lists)
  const select = ({ label, name, options = [], value = '', required, help, error, col, placeholder = 'Select…', attr = {}, size }) => field({ label, name, required, help, error, col,
    control: `<select ${attrs({ id: name, name, required, class: `form-select ${size ? `form-select-${size}` : ''} ${error ? 'is-invalid' : ''}`, 'aria-describedby': describedBy(name, help, error), ...attr })}>${placeholder ? `<option value="">${esc(placeholder)}</option>` : ''}${options.map((o) => { const v = typeof o === 'string' ? o : o.value; const l = typeof o === 'string' ? o : o.label; return `<option value="${esc(v)}" ${String(v) === String(value) ? 'selected' : ''}>${esc(l)}</option>`; }).join('')}</select>` });
  const textarea = ({ label, name, value = '', rows = 3, required, help, error, col, placeholder = '' }) => field({ label, name, required, help, error, col,
    control: `<textarea ${attrs({ id: name, name, rows, placeholder, required, class: `form-control ${error ? 'is-invalid' : ''}`, 'aria-describedby': describedBy(name, help, error) })}>${esc(value)}</textarea>` });
  // <x-form.checkbox> / <x-form.radio> / <x-form.switch>
  const check = ({ label, name, checked = false, type = 'checkbox', value = '1', help = '', disabled = false, idx = '' }) => {
    const iid = `${name}${idx}`;
    return `<div class="form-check ${type === 'switch' ? 'form-switch' : ''} mb-2"><input class="form-check-input" type="${type === 'switch' ? 'checkbox' : type}" ${type === 'switch' ? 'role="switch"' : ''} id="${iid}" name="${name}" value="${esc(value)}" ${checked ? 'checked' : ''} ${disabled ? 'disabled' : ''}><label class="form-check-label" for="${iid}">${label}</label>${help ? `<div class="form-text mt-0">${help}</div>` : ''}</div>`;
  };
  // <x-form.file-upload>
  const upload = ({ label = 'Attachments', name = 'files', help = 'PDF, JPG or PNG, up to 10 MB each.' }) => field({ label, name, help,
    control: `<label class="pmm-dropzone d-block" for="${name}"><i class="bi bi-cloud-arrow-up fs-3 d-block mb-1" aria-hidden="true"></i><span class="fw-medium text-body">Drop files here, or <span class="text-primary">browse</span></span><input id="${name}" name="${name}" type="file" class="visually-hidden" multiple accept=".pdf,.jpg,.jpeg,.png"></label>` });
  // <x-form.actions> sticky footer bar
  const formActions = (right, left = '') => `<div class="pmm-form-actions">${left ? `<div class="me-auto">${left}</div>` : ''}${right}</div>`;
  // <x-segmented>
  const segmented = (name, options, active) => `<div class="pmm-segmented" role="group" aria-label="${esc(name)}">${options.map((o) => `<button type="button" class="btn ${o === active ? 'active' : ''}" aria-pressed="${o === active}" data-seg="${esc(name)}">${esc(o)}</button>`).join('')}</div>`;
  // <x-financial-period-selector> / <x-financial-year-selector>
  const periodSelector = (value = 'This month') => `<select class="form-select form-select-sm w-auto" aria-label="Period">${['This month', 'Last month', 'This quarter', 'This financial year', 'Last financial year', 'Custom range…'].map((p) => `<option ${p === value ? 'selected' : ''}>${p}</option>`).join('')}</select>`;
  const fySelector = (value = 'FY 2026-27') => `<select class="form-select form-select-sm w-auto" aria-label="Financial year">${['FY 2026-27', 'FY 2025-26', 'FY 2024-25'].map((p) => `<option ${p === value ? 'selected' : ''}>${p}</option>`).join('')}</select>`;

  /* ---------- Feedback components ---------- */
  const alert = (tone, html, icon) => `<div class="alert alert-${tone}" role="${tone === 'danger' ? 'alert' : 'status'}"><i class="bi ${icon || { info: 'bi-info-circle', warning: 'bi-exclamation-triangle', success: 'bi-check-circle', danger: 'bi-x-octagon', secondary: 'bi-info-circle' }[tone]} alert-icon" aria-hidden="true"></i><div>${html}</div></div>`;
  const state = ({ icon = 'bi-inbox', title, text = '', action = '', tone = '' }) => `<div class="pmm-state" role="status"><div class="pmm-state-icon ${tone ? `tone-${tone}` : ''}"><i class="bi ${icon}" aria-hidden="true"></i></div><div class="pmm-state-title">${esc(title)}</div><p class="mb-3 fs-sm">${text}</p>${action}</div>`;
  const skeleton = (rows = 5) => `<div class="p-3" aria-busy="true" aria-label="Loading">${Array.from({ length: rows }, (_, i) => `<div class="d-flex gap-3 align-items-center py-2"><span class="pmm-skeleton" style="width:36px;height:36px;border-radius:50%"></span><div class="flex-grow-1"><span class="pmm-skeleton mb-2" style="width:${40 + (i * 7) % 30}%"></span><span class="pmm-skeleton" style="width:${20 + (i * 11) % 25}%"></span></div><span class="pmm-skeleton" style="width:80px"></span></div>`).join('')}</div>`;

  const toastStack = () => document.getElementById('pmm-toasts');
  // <x-toast>
  const toast = (title, message = '', tone = 'success') => {
    const icon = { success: 'bi-check-circle-fill text-success', danger: 'bi-x-octagon-fill text-danger', warning: 'bi-exclamation-triangle-fill text-warning', info: 'bi-info-circle-fill text-info' }[tone];
    const el = document.createElement('div');
    el.className = 'toast'; el.setAttribute('role', tone === 'danger' ? 'alert' : 'status'); el.setAttribute('aria-live', tone === 'danger' ? 'assertive' : 'polite'); el.setAttribute('aria-atomic', 'true');
    el.innerHTML = `<div class="toast-body d-flex gap-2 align-items-start"><i class="bi ${icon} fs-5" aria-hidden="true"></i><div class="flex-grow-1"><div class="fw-semibold">${esc(title)}</div>${message ? `<div class="text-muted">${message}</div>` : ''}</div><button type="button" class="btn-close" data-bs-dismiss="toast" aria-label="Close"></button></div>`;
    toastStack().appendChild(el);
    const t = bootstrap.Toast.getOrCreateInstance(el, { delay: 4500 }); t.show();
    el.addEventListener('hidden.bs.toast', () => el.remove());
  };

  // <x-confirm-modal> / <x-delete-confirm> / <x-permanent-delete-confirm>
  const confirm = ({ title, message, confirmLabel = 'Confirm', tone = 'primary', icon = 'bi-question-circle', typeToConfirm = '', note = '' }) => new Promise((resolve) => {
    const mid = id('confirm');
    const wrap = document.createElement('div');
    wrap.innerHTML = `<div class="modal fade" id="${mid}" tabindex="-1" aria-labelledby="${mid}-t" aria-describedby="${mid}-d"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><div class="modal-body p-4">
      <div class="pmm-risk-icon tone-${tone === 'danger' ? 'expense' : tone === 'warning' ? 'warning' : 'primary'}"><i class="bi ${icon}" aria-hidden="true"></i></div>
      <h2 class="modal-title mb-1" id="${mid}-t">${esc(title)}</h2>
      <p class="text-muted mb-3" id="${mid}-d">${message}</p>
      ${note ? alert(tone === 'danger' ? 'danger' : 'warning', note) : ''}
      ${typeToConfirm ? `<label class="form-label" for="${mid}-type">Type <span class="mono fw-semibold">${esc(typeToConfirm)}</span> to confirm</label><input id="${mid}-type" class="form-control" autocomplete="off">` : ''}
      <div class="d-flex justify-content-end gap-2 mt-4"><button type="button" class="btn btn-default" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-${tone === 'danger' ? 'danger' : 'primary'}" data-ok ${typeToConfirm ? 'disabled' : ''}>${esc(confirmLabel)}</button></div>
    </div></div></div></div>`;
    document.body.appendChild(wrap);
    const el = wrap.firstElementChild; const m = new bootstrap.Modal(el); let ok = false;
    const okBtn = el.querySelector('[data-ok]');
    if (typeToConfirm) el.querySelector(`#${mid}-type`).addEventListener('input', (e) => { okBtn.disabled = e.target.value.trim() !== typeToConfirm; });
    okBtn.addEventListener('click', () => { ok = true; m.hide(); });
    el.addEventListener('hidden.bs.modal', () => { wrap.remove(); resolve(ok); });
    m.show();
  });

  /* ---------- Data table ---------- */
  // <x-data-table> : search, filters, sort, select-all, bulk actions, row actions, pagination, page size, empty/no-results/loading states
  const tables = {};
  const dataTable = (cfg) => {
    const t = { pageSize: 10, page: 1, q: '', sort: null, dir: 1, selected: new Set(), filters: {}, ...cfg };
    t.id = cfg.id || id('tbl');
    tables[t.id] = t;
    const filterUi = (t.filters_def || []).map((f) => `<select class="form-select form-select-sm w-auto" data-filter="${f.key}" aria-label="${esc(f.label)}"><option value="">${esc(f.label)}: All</option>${f.options.map((o) => `<option>${esc(o)}</option>`).join('')}</select>`).join('');
    return `<section class="pmm-card" id="${t.id}" aria-label="${esc(cfg.label || 'Records')}">
      ${cfg.title ? `<div class="pmm-card-header"><div><h2 class="pmm-card-title">${esc(cfg.title)}</h2>${cfg.subtitle ? `<p class="pmm-card-subtitle">${cfg.subtitle}</p>` : ''}</div><div class="d-flex gap-2">${cfg.headerActions || ''}</div></div>` : ''}
      <div class="pmm-table-toolbar">
        <div class="pmm-search"><i class="bi bi-search" aria-hidden="true"></i><input type="search" class="form-control" placeholder="${esc(cfg.searchPlaceholder || 'Search…')}" aria-label="${esc(cfg.searchPlaceholder || 'Search')}" data-search></div>
        ${filterUi}
        ${cfg.filterDrawer ? btn('Filters', { variant: 'default', icon: 'bi-funnel', attr: { 'data-bs-toggle': 'offcanvas', 'data-bs-target': '#pmm-filter-drawer', 'aria-controls': 'pmm-filter-drawer' } }) : ''}
        ${cfg.toolbarExtra || ''}
      </div>
      ${cfg.selectable ? `<div class="pmm-bulkbar" data-bulkbar><span><strong data-selcount>0</strong> selected</span>${(cfg.bulk || []).map((b) => `<button type="button" class="btn btn-sm ${b.danger ? 'btn-outline-danger' : 'btn-default'}" data-bulk="${b.action}"><i class="bi ${b.icon}" aria-hidden="true"></i>${esc(b.label)}</button>`).join('')}<button type="button" class="btn btn-sm btn-plain ms-auto" data-clearsel>Clear selection</button></div>` : ''}
      <div class="pmm-table-wrap" data-body></div>
      <div class="pmm-table-footer" data-footer></div>
    </section>`;
  };
  const filteredRows = (t) => {
    let rows = t.rows.slice();
    if (t.q) { const q = t.q.toLowerCase(); rows = rows.filter((r) => t.columns.some((c) => String(c.text ? c.text(r) : r[c.key] ?? '').toLowerCase().includes(q))); }
    Object.entries(t.filters).forEach(([k, v]) => { if (v) rows = rows.filter((r) => String(r[k]) === v || String(r[k]).toLowerCase() === v.toLowerCase()); });
    if (t.sort) { const c = t.columns.find((x) => x.key === t.sort); const val = (r) => (c.sortVal ? c.sortVal(r) : r[c.key]); rows.sort((a, b) => (val(a) > val(b) ? 1 : val(a) < val(b) ? -1 : 0) * t.dir); }
    return rows;
  };
  const renderTable = (tid) => {
    const t = tables[tid]; const root = document.getElementById(tid); if (!root) return;
    const body = root.querySelector('[data-body]'); const foot = root.querySelector('[data-footer]');
    if (t.loading) { body.innerHTML = skeleton(Math.min(t.pageSize, 6)); foot.innerHTML = ''; return; }
    const rows = filteredRows(t);
    const pages = Math.max(1, Math.ceil(rows.length / t.pageSize)); t.page = Math.min(t.page, pages);
    const pageRows = rows.slice((t.page - 1) * t.pageSize, t.page * t.pageSize);
    if (!t.rows.length) { body.innerHTML = t.empty || state({ icon: 'bi-inbox', title: 'Nothing here yet', text: 'Records you add will appear here.' }); foot.innerHTML = ''; return; }
    if (!rows.length) { body.innerHTML = state({ icon: 'bi-search', title: 'No results', text: 'No records match your search or filters.', action: btn('Clear search and filters', { variant: 'default', size: 'sm', attr: { 'data-reset': '' } }) }); foot.innerHTML = ''; return; }
    const allSel = pageRows.length && pageRows.every((r) => t.selected.has(r[t.rowKey || 'ref']));
    body.innerHTML = `<table class="pmm-table ${t.stack === false ? '' : 'pmm-table-stack'} ${t.compact ? 'compact' : ''}"><caption class="visually-hidden">${esc(t.label || t.title || 'Records')}</caption><thead><tr>
      ${t.selectable ? `<th class="col-check" scope="col"><input class="form-check-input" type="checkbox" data-selall aria-label="Select all on this page" ${allSel ? 'checked' : ''}></th>` : ''}
      ${t.columns.map((c) => `<th scope="col" class="${c.align === 'end' ? 'text-end' : ''}">${c.sortable ? `<button type="button" class="pmm-sort" data-sort="${c.key}" aria-sort="${t.sort === c.key ? (t.dir > 0 ? 'ascending' : 'descending') : 'none'}">${esc(c.label)}<i class="bi ${t.sort === c.key ? (t.dir > 0 ? 'bi-sort-up' : 'bi-sort-down') : 'bi-arrow-down-up'}" aria-hidden="true"></i></button>` : esc(c.label)}</th>`).join('')}
      ${t.actions ? '<th class="col-actions" scope="col"><span class="visually-hidden">Actions</span></th>' : ''}</tr></thead><tbody>
      ${pageRows.map((r) => { const k = r[t.rowKey || 'ref']; const sel = t.selected.has(k); return `<tr class="${sel ? 'is-selected' : ''}">
        ${t.selectable ? `<td class="col-check"><input class="form-check-input" type="checkbox" data-sel="${esc(k)}" aria-label="Select ${esc(k)}" ${sel ? 'checked' : ''}></td>` : ''}
        ${t.columns.map((c) => `<td data-label="${esc(c.label)}" class="${c.align === 'end' ? 'text-end' : ''}">${c.render ? c.render(r) : esc(r[c.key])}</td>`).join('')}
        ${t.actions ? `<td class="col-actions">${t.actions(r)}</td>` : ''}</tr>`; }).join('')}
      </tbody></table>`;
    const from = (t.page - 1) * t.pageSize + 1; const to = Math.min(t.page * t.pageSize, rows.length);
    const pg = []; for (let i = 1; i <= pages; i++) pg.push(`<li class="page-item ${i === t.page ? 'active' : ''}"><button type="button" class="page-link" data-page="${i}" ${i === t.page ? 'aria-current="page"' : ''}>${i}</button></li>`);
    foot.innerHTML = `<span>Showing <strong>${from}–${to}</strong> of <strong>${rows.length}</strong> records</span>
      <div class="d-flex align-items-center gap-2 flex-wrap"><nav aria-label="Pagination"><ul class="pagination"><li class="page-item ${t.page === 1 ? 'disabled' : ''}"><button type="button" class="page-link" data-page="${t.page - 1}" aria-label="Previous page"><i class="bi bi-chevron-left" aria-hidden="true"></i></button></li>${pg.join('')}<li class="page-item ${t.page === pages ? 'disabled' : ''}"><button type="button" class="page-link" data-page="${t.page + 1}" aria-label="Next page"><i class="bi bi-chevron-right" aria-hidden="true"></i></button></li></ul></nav>
      <select class="form-select form-select-sm w-auto" data-pagesize aria-label="Rows per page">${[5, 10, 25, 50].map((n) => `<option value="${n}" ${n === t.pageSize ? 'selected' : ''}>${n} / page</option>`).join('')}</select></div>`;
    const bar = root.querySelector('[data-bulkbar]');
    if (bar) { bar.classList.toggle('show', t.selected.size > 0); bar.querySelector('[data-selcount]').textContent = t.selected.size; }
  };
  const bindTable = (tid) => {
    const t = tables[tid]; const root = document.getElementById(tid); if (!root) return;
    root.addEventListener('input', (e) => { if (e.target.matches('[data-search]')) { t.q = e.target.value; t.page = 1; renderTable(tid); } });
    root.addEventListener('change', (e) => {
      if (e.target.matches('[data-filter]')) { t.filters[e.target.dataset.filter] = e.target.value; t.page = 1; renderTable(tid); }
      if (e.target.matches('[data-pagesize]')) { t.pageSize = +e.target.value; t.page = 1; renderTable(tid); }
      if (e.target.matches('[data-selall]')) { const rows = filteredRows(t).slice((t.page - 1) * t.pageSize, t.page * t.pageSize); rows.forEach((r) => (e.target.checked ? t.selected.add(r[t.rowKey || 'ref']) : t.selected.delete(r[t.rowKey || 'ref']))); renderTable(tid); }
      if (e.target.matches('[data-sel]')) { e.target.checked ? t.selected.add(e.target.dataset.sel) : t.selected.delete(e.target.dataset.sel); renderTable(tid); }
    });
    root.addEventListener('click', (e) => {
      const s = e.target.closest('[data-sort]'); if (s) { const k = s.dataset.sort; t.dir = t.sort === k ? -t.dir : 1; t.sort = k; renderTable(tid); return; }
      const p = e.target.closest('[data-page]'); if (p && !p.closest('.disabled')) { t.page = +p.dataset.page; renderTable(tid); return; }
      if (e.target.closest('[data-clearsel]')) { t.selected.clear(); renderTable(tid); return; }
      if (e.target.closest('[data-reset]')) { t.q = ''; t.filters = {}; root.querySelectorAll('[data-filter]').forEach((x) => (x.value = '')); const si = root.querySelector('[data-search]'); if (si) si.value = ''; renderTable(tid); return; }
      const b = e.target.closest('[data-bulk]'); if (b && t.onBulk) t.onBulk(b.dataset.bulk, [...t.selected], () => { t.selected.clear(); renderTable(tid); });
    });
    renderTable(tid);
  };

  /* ---------- Charts (Chart.js 4, colours read from tokens) ---------- */
  const tok = (name) => getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  const charts = [];
  const destroyCharts = () => { while (charts.length) charts.pop().destroy(); };
  const chart = (canvasId, type, data, options = {}) => {
    const el = document.getElementById(canvasId); if (!el || !window.Chart) return null;
    Chart.defaults.font.family = tok('--pmm-font-family'); Chart.defaults.font.size = 12; Chart.defaults.color = tok('--pmm-text-muted');
    const grid = { color: tok('--pmm-chart-grid') };
    const c = new Chart(el, { type, data, options: { responsive: true, maintainAspectRatio: false, animation: matchMedia('(prefers-reduced-motion: reduce)').matches ? false : { duration: 400 },
      plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, boxWidth: 8, padding: 16 } }, tooltip: { callbacks: { label: (ctx) => `${ctx.dataset.label || ctx.label}: ${money(ctx.parsed.y ?? ctx.parsed)}` } } },
      scales: type === 'doughnut' || type === 'pie' ? {} : { x: { grid: { display: false } }, y: { grid, ticks: { callback: (v) => money(v, { compact: true }) } } }, ...options } });
    charts.push(c); return c;
  };
  const palette = () => [1, 2, 3, 4, 5, 6, 7, 8].map((i) => tok(`--pmm-chart-${i}`));
  const chartBox = (cid, label, cls = '') => `<div class="pmm-chart ${cls}"><canvas id="${cid}" role="img" aria-label="${esc(label)}"></canvas></div>`;

  return { esc, attrs, id, money, num, date, dateTime, initials, amount, typeBadge, statusBadge, badge, tag, dueIndicator, progress, dataMode, kpi, avatar,
    pageHeader, card, btn, rowActions, field, input, currency, select, textarea, check, upload, formActions, segmented, periodSelector, fySelector,
    alert, state, skeleton, toast, confirm, dataTable, renderTable, bindTable, tables, chart, chartBox, palette, tok, destroyCharts, TYPE };
})();
