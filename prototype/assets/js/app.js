/*
 * PMM prototype shell: hash router, layout (sidebar, header), workspace switcher,
 * permission-aware navigation and the prototype-only persona switcher.
 * UI permission checks here are for demonstration; production authorization is server-side.
 */
window.PMM = window.PMM || {};
(() => {
  const { esc, btn, state: emptyState } = PMM.ui;
  const D = PMM.data;
  const routes = {};
  PMM.route = (path, def) => { routes[path] = def; };

  /* ---------- Session (in memory; light per-browser convenience only) ---------- */
  const store = { get: (k, d) => { try { const v = localStorage.getItem(`pmm-proto-${k}`); return v === null ? d : JSON.parse(v); } catch { return d; } }, set: (k, v) => { try { localStorage.setItem(`pmm-proto-${k}`, JSON.stringify(v)); } catch { /* storage unavailable */ } } };
  const S = PMM.session = {
    signedIn: store.get('signedIn', true),
    personaId: store.get('persona', 'regular'),
    workspace: store.get('workspace', 'personal'),
    collapsed: store.get('collapsed', false),
    get persona() { return D.personas[this.personaId]; },
    save() { store.set('signedIn', this.signedIn); store.set('persona', this.personaId); store.set('workspace', this.workspace); store.set('collapsed', this.collapsed); }
  };

  /* ---------- Permissions (mirrors the catalogue; server-side checks come later) ---------- */
  PMM.can = (key) => {
    const p = S.persona; if (!key) return true;
    if (key.startsWith('admin.')) {
      if (p.type === 'super_admin') return true;
      if (p.type !== 'admin') return false;
      return p.admin.some((g) => g === key || (g.endsWith('.*') && key.startsWith(g.slice(0, -1))) || (key.endsWith('.*') && g.startsWith(key.slice(0, -1))));
    }
    return p.own.includes(key);
  };
  PMM.isAdminCapable = () => ['super_admin', 'admin'].includes(S.persona.type);

  /* ---------- Navigation configuration ---------- */
  const personalNav = [
    { section: 'Overview', items: [
      { href: '#/dashboard', icon: 'bi-grid-1x2', label: 'Dashboard', perm: 'dashboard.view' },
      { href: '#/calendar', icon: 'bi-calendar3', label: 'Financial calendar', perm: 'calendar.view' } ] },
    { section: 'Money', items: [
      { href: '#/transactions', icon: 'bi-arrow-left-right', label: 'Transactions', perm: 'transactions.view' },
      { href: '#/accounts', icon: 'bi-bank', label: 'Accounts', perm: 'accounts.view' },
      { href: '#/cards', icon: 'bi-credit-card', label: 'Cards', perm: 'cards.view' },
      { href: '#/contacts', icon: 'bi-person-lines-fill', label: 'Payees and payers', perm: 'contacts.view' },
      { href: '#/categories', icon: 'bi-tags', label: 'Categories and tags', perm: 'categories.view' },
      { href: '#/recurring', icon: 'bi-arrow-repeat', label: 'Recurring', perm: 'recurring.view' } ] },
    { section: 'Planning', items: [
      { href: '#/budgets', icon: 'bi-pie-chart', label: 'Budgets', perm: 'budgets.view' },
      { href: '#/goals', icon: 'bi-trophy', label: 'Financial goals', perm: 'goals.view' },
      { href: '#/net-worth', icon: 'bi-graph-up-arrow', label: 'Net worth', perm: 'net_worth.view' } ] },
    { section: 'Obligations', items: [
      { href: '#/loans', icon: 'bi-people', label: 'Lending and borrowing', perm: 'loans.view' },
      { href: '#/emi', icon: 'bi-cash-stack', label: 'EMI', perm: 'emi.view' },
      { href: '#/subscriptions', icon: 'bi-collection-play', label: 'Subscriptions', perm: 'subscriptions.view' },
      { href: '#/reminders', icon: 'bi-bell', label: 'Payment reminders', perm: 'reminders.view', badge: 1 } ] },
    { section: 'Insights', items: [
      { href: '#/snapshots', icon: 'bi-camera', label: 'Financial snapshots', perm: 'snapshots.view' },
      { href: '#/reports', icon: 'bi-file-earmark-bar-graph', label: 'Smart reports', perm: 'reports.view' },
      { href: '#/analytics', icon: 'bi-bar-chart-line', label: 'Expense analytics', perm: 'analytics.view' },
      { href: '#/comparison', icon: 'bi-layout-split', label: 'Month-to-month', perm: 'month_comparison.view' },
      { href: '#/annual-review', icon: 'bi-calendar2-range', label: 'Annual review', perm: 'annual_review.view' },
      { href: '#/simulator', icon: 'bi-sliders', label: 'What If simulator', perm: 'simulator.view' } ] },
    { section: 'Records', items: [
      { href: '#/reconciliation', icon: 'bi-check2-square', label: 'Reconciliation', perm: 'reconciliation.view' },
      { href: '#/notes', icon: 'bi-journal-text', label: 'Notes', perm: 'notes.view' },
      { href: '#/documents', icon: 'bi-paperclip', label: 'Documents', perm: 'documents.view' },
      { href: '#/exports', icon: 'bi-download', label: 'Exports' },
      { href: '#/recycle-bin', icon: 'bi-trash3', label: 'Recycle Bin', perm: 'recycle_bin.view' } ] },
    { section: 'Support', items: [
      { href: '#/help', icon: 'bi-question-circle', label: 'Help & Guides' } ] }
  ];
  const adminNav = [
    { section: 'Administration', items: [
      { href: '#/admin', icon: 'bi-speedometer2', label: 'Admin dashboard' } ] },
    { section: 'People', items: [
      { href: '#/admin/users', icon: 'bi-people', label: 'Regular Users', perm: 'admin.users.view' },
      { href: '#/admin/admins', icon: 'bi-person-badge', label: 'Admin accounts', perm: 'admin.admins.*', superOnly: true },
      { href: '#/admin/roles', icon: 'bi-shield-lock', label: 'Roles and permissions', perm: 'admin.roles.*' } ] },
    { section: 'System', items: [
      { href: '#/admin/settings', icon: 'bi-gear', label: 'Application settings', perm: 'admin.settings.*' },
      { href: '#/admin/payment-methods', icon: 'bi-wallet2', label: 'Payment methods', perm: 'admin.payment_methods.manage' } ] },
    { section: 'Logs', items: [
      { href: '#/admin/login-history', icon: 'bi-box-arrow-in-right', label: 'Login history', perm: 'admin.login_history.view' },
      { href: '#/admin/activity', icon: 'bi-activity', label: 'Activity logs', perm: 'admin.activity.view' },
      { href: '#/admin/audit', icon: 'bi-journal-check', label: 'Audit logs', perm: 'admin.audit.view' } ] },
    { section: 'Content', items: [
      { href: '#/admin/help', icon: 'bi-book', label: 'Help articles', perm: 'admin.help.*', superOnly: true } ] }
  ];
  const visible = (it) => (it.superOnly ? S.persona.type === 'super_admin' : PMM.can(it.perm));

  const navHtml = (cur) => {
    const nav = S.workspace === 'admin' && PMM.isAdminCapable() ? adminNav : personalNav;
    return nav.map((g) => { const items = g.items.filter(visible); if (!items.length) return '';
      return `<div class="pmm-nav-section">${esc(g.section)}</div>${items.map((it) => { const active = cur === it.href || (it.href !== '#/admin' && cur.startsWith(`${it.href}/`));
        return `<a class="pmm-nav-link ${active ? 'active' : ''}" href="${it.href}" ${active ? 'aria-current="page"' : ''} title="${esc(it.label)}"><i class="bi ${it.icon}" aria-hidden="true"></i><span class="pmm-nav-label">${esc(it.label)}</span>${it.badge ? `<span class="pmm-nav-badge pmm-badge badge-danger">${it.badge}</span>` : ''}</a>`; }).join('')}`; }).join('');
  };

  const workspaceSwitch = () => PMM.isAdminCapable() ? `
    <div class="pmm-workspace-switch">
      <label class="visually-hidden" for="pmm-ws">Workspace</label>
      <div class="dropdown">
        <button id="pmm-ws" class="btn btn-default w-100 justify-content-between" type="button" data-bs-toggle="dropdown" aria-expanded="false" title="Switch workspace">
          <span class="d-flex align-items-center gap-2 min-w-0"><i class="bi ${S.workspace === 'admin' ? 'bi-shield-lock' : 'bi-wallet2'}" aria-hidden="true"></i><span class="pmm-ws-text text-truncate">${S.workspace === 'admin' ? 'Administration' : 'My finances'}</span></span><i class="bi bi-chevron-expand pmm-ws-text" aria-hidden="true"></i>
        </button>
        <ul class="dropdown-menu w-100">
          <li><h6 class="dropdown-header">Switch workspace</h6></li>
          <li><button type="button" class="dropdown-item ${S.workspace === 'admin' ? 'active' : ''}" data-ws="admin"><i class="bi bi-shield-lock" aria-hidden="true"></i>Administration<span class="ms-auto fs-xs text-muted">no financial data</span></button></li>
          <li><button type="button" class="dropdown-item ${S.workspace === 'personal' ? 'active' : ''}" data-ws="personal"><i class="bi bi-wallet2" aria-hidden="true"></i>My finances<span class="ms-auto fs-xs text-muted">private</span></button></li>
        </ul>
      </div>
    </div>` : '';

  const notificationsDropdown = () => {
    const n = D.notifications; const unread = n.filter((x) => x.unread).length;
    return `<div class="dropdown">
      <button class="btn btn-plain btn-icon position-relative" type="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="Notifications, ${unread} unread"><i class="bi bi-bell fs-5" aria-hidden="true"></i>${unread ? `<span class="position-absolute top-0 end-0 translate-middle-x mt-1 pmm-badge badge-danger" style="padding:0 .35rem;font-size:10px" aria-hidden="true">${unread}</span>` : ''}</button>
      <div class="dropdown-menu dropdown-menu-end p-0" style="width:min(380px,92vw)">
        <div class="d-flex align-items-center justify-content-between px-3 py-2 border-bottom"><strong>Notifications</strong><button type="button" class="btn btn-plain btn-sm" data-markall><i class="bi bi-check2-all" aria-hidden="true"></i>Mark all read</button></div>
        <div style="max-height:360px;overflow:auto">${n.slice(0, 5).map((x) => `<a href="#/notifications" class="dropdown-item align-items-start py-2 px-3 rounded-0 border-bottom" style="white-space:normal"><span class="pmm-kpi-icon tone-${x.tone}" style="width:34px;height:34px" aria-hidden="true"><i class="bi ${x.icon}"></i></span><span class="flex-grow-1 min-w-0"><span class="d-block fw-semibold text-body">${esc(x.title)}</span><span class="d-block fs-xs text-muted">${esc(x.text)}</span><span class="d-block fs-xs text-muted">${esc(x.time)}</span></span>${x.unread ? '<span class="mt-1 rounded-circle bg-primary" style="width:8px;height:8px;flex-shrink:0" title="Unread"></span>' : ''}</a>`).join('')}</div>
        <div class="p-2"><a href="#/notifications" class="btn btn-primary w-100">View all notifications</a></div>
      </div></div>`;
  };

  const userMenu = () => { const p = S.persona; return `<div class="dropdown">
      <button class="btn btn-plain d-flex align-items-center gap-2 px-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Account menu for ${esc(p.name)}">${PMM.ui.avatar(p.name)}<span class="d-none d-xl-block text-start lh-sm"><span class="d-block fw-semibold fs-sm text-body">${esc(p.name)}</span><span class="d-block fs-xs text-muted">${esc(p.typeLabel)}</span></span></button>
      <ul class="dropdown-menu dropdown-menu-end" style="min-width:240px">
        <li class="px-3 py-2"><div class="fw-semibold">${esc(p.name)}</div><div class="fs-xs text-muted">${esc(p.email)}</div></li><li><hr class="dropdown-divider"></li>
        <li><a class="dropdown-item" href="#/profile"><i class="bi bi-person" aria-hidden="true"></i>My profile</a></li>
        <li><a class="dropdown-item" href="#/preferences"><i class="bi bi-sliders2" aria-hidden="true"></i>Preferences</a></li>
        <li><a class="dropdown-item" href="#/security"><i class="bi bi-shield-lock" aria-hidden="true"></i>Password and security</a></li>
        <li><a class="dropdown-item" href="#/my-activity"><i class="bi bi-activity" aria-hidden="true"></i>My activity log</a></li>
        <li><a class="dropdown-item" href="#/help"><i class="bi bi-question-circle" aria-hidden="true"></i>Help & Guides</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><button type="button" class="dropdown-item text-danger" data-signout><i class="bi bi-box-arrow-right" aria-hidden="true"></i>Sign out</button></li>
      </ul></div>`; };

  const demoBar = () => `<div class="pmm-demo-bar" role="region" aria-label="Prototype controls">
      <span><strong>PROTOTYPE</strong> · fictional data · no backend</span>
      <label for="pmm-persona" class="ms-auto">View as</label>
      <select id="pmm-persona" class="form-select">${Object.values(D.personas).map((p) => `<option value="${p.id}" ${p.id === S.personaId ? 'selected' : ''}>${esc(p.typeLabel)} — ${esc(p.name)}${p.id === 'basic' ? ' (custom role)' : p.id === 'admin' ? ' (5 default permissions)' : ''}</option>`).join('')}</select>
      <a href="#/login" class="link-light" data-signout>Auth screens</a>
    </div>`;

  const shell = (cur, content) => `
    <a href="#pmm-main" class="visually-hidden-focusable">Skip to main content</a>
    ${demoBar()}
    <div class="pmm-app ${S.collapsed ? 'sidebar-collapsed' : ''}" id="pmm-app">
      <aside class="pmm-sidebar" id="pmm-sidebar" aria-label="Main navigation">
        <a href="${S.workspace === 'admin' && PMM.isAdminCapable() ? '#/admin' : '#/dashboard'}" class="pmm-brand"><span class="pmm-brand-mark" aria-hidden="true"><i class="bi bi-wallet2"></i></span><span class="pmm-brand-text">Money Manager</span></a>
        ${workspaceSwitch()}
        <nav class="pmm-nav" aria-label="${S.workspace === 'admin' ? 'Administration' : 'My finances'}">${navHtml(cur)}</nav>
      </aside>
      <div class="pmm-sidebar-scrim" data-close-sidebar></div>
      <div class="pmm-main">
        <header class="pmm-header">
          <button class="btn btn-plain btn-icon" type="button" data-toggle-sidebar aria-controls="pmm-sidebar" aria-label="Toggle navigation"><i class="bi bi-list fs-4" aria-hidden="true"></i></button>
          ${S.workspace === 'personal' && PMM.can('search.view') ? `<form class="pmm-search-trigger d-none d-md-block position-relative" role="search" data-global-search><i class="bi bi-search position-absolute top-50 translate-middle-y text-muted" style="left:.8rem" aria-hidden="true"></i><input type="search" class="form-control" style="padding-left:2.3rem" placeholder="Search transactions, accounts, notes…" aria-label="Global search"></form>` : '<div class="flex-grow-1"></div>'}
          <div class="ms-auto d-flex align-items-center gap-1">
            ${S.workspace === 'personal' && PMM.can('search.view') ? '<a href="#/search" class="btn btn-plain btn-icon d-md-none" aria-label="Search"><i class="bi bi-search fs-5" aria-hidden="true"></i></a>' : ''}
            ${S.workspace === 'personal' && PMM.can('transactions.create') ? btn('Add transaction', { href: '#/transactions/new', icon: 'bi-plus-lg', size: 'sm', attr: { class: 'd-none d-sm-inline-flex me-1' } }) : ''}
            ${notificationsDropdown()}
            <a href="#/help" class="btn btn-plain btn-icon d-none d-sm-inline-flex" aria-label="Help"><i class="bi bi-question-circle fs-5" aria-hidden="true"></i></a>
            ${userMenu()}
          </div>
        </header>
        <main class="pmm-content" id="pmm-main" tabindex="-1">${content}</main>
        <footer class="pmm-footer"><span>© 2026 Personal Money Management · Prototype build for Phase 2 review</span><span>All amounts in INR (₹)</span></footer>
      </div>
    </div>
    <div class="offcanvas offcanvas-end" tabindex="-1" id="pmm-filter-drawer" aria-labelledby="pmm-filter-title"><div class="offcanvas-header border-bottom"><h2 class="offcanvas-title" id="pmm-filter-title">Filters</h2><button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button></div><div class="offcanvas-body" id="pmm-filter-body"></div><div class="p-3 border-top d-flex gap-2 justify-content-end"><button type="button" class="btn btn-default" data-filter-reset>Reset</button><button type="button" class="btn btn-primary" data-bs-dismiss="offcanvas" data-filter-apply>Apply filters</button></div></div>`;

  const accessDenied = (why = '') => `<div class="pmm-card mt-2">${emptyState({ icon: 'bi-sign-stop', tone: 'expense', title: 'Access denied', text: `You do not have permission to open this page.${why ? ` ${esc(why)}` : ''}`, action: btn('Go to my dashboard', { href: S.workspace === 'admin' && PMM.isAdminCapable() ? '#/admin' : '#/dashboard', variant: 'default' }) })}</div>`;
  PMM.accessDenied = accessDenied;

  /* ---------- Router ---------- */
  const app = document.getElementById('app');
  const parse = () => { const h = location.hash || '#/dashboard'; const parts = h.slice(2).split('/'); return { hash: h, parts }; };
  const match = (parts) => {
    for (const [path, def] of Object.entries(routes)) {
      const segs = path.split('/'); if (segs.length !== parts.length) continue;
      const params = {}; let ok = true;
      segs.forEach((s, i) => { if (s.startsWith(':')) params[s.slice(1)] = decodeURIComponent(parts[i]); else if (s !== parts[i]) ok = false; });
      if (ok) return { def, params };
    }
    return null;
  };
  const render = () => {
    PMM.ui.destroyCharts();
    document.querySelectorAll('.modal-backdrop, .offcanvas-backdrop').forEach((b) => b.remove()); document.body.classList.remove('modal-open'); document.body.style.removeProperty('overflow');
    const { hash, parts } = parse();
    const m = match(parts);
    if (!m) { app.innerHTML = shell(hash, PMM.ui.pageHeader({ title: 'Page not found' }) + `<div class="pmm-card">${emptyState({ icon: 'bi-signpost-split', title: 'This page does not exist', text: 'Check the address or use the navigation.', action: btn('Go to dashboard', { href: '#/dashboard', variant: 'default' }) })}</div>`); bindShell(); return; }
    const { def, params } = m;
    if (def.area === 'auth') { app.innerHTML = def.render(params); def.after && def.after(params); document.title = `${def.title} · PMM`; return; }
    if (!S.signedIn) { location.hash = '#/login'; return; }
    // Workspace follows the route area for Super Admin and Admin
    if (def.area === 'admin' && PMM.isAdminCapable()) S.workspace = 'admin';
    if (def.area === 'personal') S.workspace = 'personal';
    S.save();
    let content;
    if (def.area === 'admin' && !PMM.isAdminCapable()) content = accessDenied('Administration is not available to Regular Users.');
    else if (def.superOnly && S.persona.type !== 'super_admin') content = accessDenied('This action is reserved to the Super Admin.');
    else if (def.perm && !PMM.can(def.perm)) content = accessDenied(def.area === 'admin' ? 'The Super Admin has not granted you this administrative permission.' : 'Your role does not include this module.');
    else content = def.render(params);
    app.innerHTML = shell(def.nav || hash.split('?')[0].split('/').slice(0, def.navDepth || (def.area === 'admin' ? 3 : 2)).join('/'), content);
    document.title = `${typeof def.title === 'function' ? def.title(params) : def.title} · PMM`;
    bindShell();
    if (def.after && !app.querySelector('.pmm-state-icon.tone-expense')) def.after(params);
    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => new bootstrap.Tooltip(el));
    const main = document.getElementById('pmm-main'); if (main && PMM._navigated) main.focus({ preventScroll: true });
    PMM._navigated = true; window.scrollTo(0, 0);
  };
  PMM.render = render;

  /* ---------- Shell behaviours ---------- */
  const bindShell = () => {
    const root = document.getElementById('pmm-app');
    document.getElementById('pmm-persona')?.addEventListener('change', (e) => {
      S.personaId = e.target.value; S.signedIn = true;
      S.workspace = PMM.isAdminCapable() ? 'admin' : 'personal'; S.save();
      PMM.ui.toast('Viewing as ' + S.persona.typeLabel, esc(S.persona.name), 'info');
      location.hash = S.workspace === 'admin' ? '#/admin' : '#/dashboard'; render();
    });
    root?.addEventListener('click', (e) => {
      if (e.target.closest('[data-toggle-sidebar]')) {
        if (matchMedia('(max-width: 991.98px)').matches) root.classList.toggle('sidebar-open');
        else { S.collapsed = !S.collapsed; root.classList.toggle('sidebar-collapsed', S.collapsed); S.save(); }
      }
      if (e.target.closest('[data-close-sidebar]') || (e.target.closest('.pmm-nav-link') && matchMedia('(max-width: 991.98px)').matches)) root.classList.remove('sidebar-open');
      const ws = e.target.closest('[data-ws]'); if (ws) { S.workspace = ws.dataset.ws; S.save(); location.hash = S.workspace === 'admin' ? '#/admin' : '#/dashboard'; }
      if (e.target.closest('[data-markall]')) { D.notifications.forEach((n) => (n.unread = false)); PMM.ui.toast('All notifications marked as read'); render(); }
      if (e.target.closest('[data-signout]')) { e.preventDefault(); S.signedIn = false; S.save(); location.hash = '#/login'; }
      const tp = e.target.closest('[data-toggle-password]'); if (tp) { const i = document.getElementById(tp.dataset.togglePassword); const show = i.type === 'password'; i.type = show ? 'text' : 'password'; tp.setAttribute('aria-label', show ? 'Hide password' : 'Show password'); tp.innerHTML = `<i class="bi ${show ? 'bi-eye-slash' : 'bi-eye'}" aria-hidden="true"></i>`; }
      const seg = e.target.closest('[data-seg]'); if (seg) { seg.parentElement.querySelectorAll('.btn').forEach((b) => { b.classList.toggle('active', b === seg); b.setAttribute('aria-pressed', b === seg); }); }
    });
    document.querySelector('[data-global-search]')?.addEventListener('submit', (e) => { e.preventDefault(); location.hash = `#/search/${encodeURIComponent(e.target.querySelector('input').value || '')}`; });
    document.addEventListener('keydown', escClose);
  };
  const escClose = (e) => { if (e.key === 'Escape') document.getElementById('pmm-app')?.classList.remove('sidebar-open'); };

  // Currency inputs: keep two decimals and Indian grouping on blur (presentation only)
  document.addEventListener('focusout', (e) => { if (e.target.matches('[data-currency]')) { const v = parseFloat(String(e.target.value).replace(/[^0-9.]/g, '')); if (!isNaN(v)) e.target.value = new Intl.NumberFormat('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(v); } });

  window.addEventListener('hashchange', render);
  PMM.start = () => { if (!location.hash) location.hash = S.signedIn ? (PMM.isAdminCapable() && S.workspace === 'admin' ? '#/admin' : '#/dashboard') : '#/login'; else render(); };
})();
