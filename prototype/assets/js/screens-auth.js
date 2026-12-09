/* Authentication screens: one common sign-in page, email OTP, forgot/reset/set password, expired link.
 * No public registration and no social sign-in (A1-05, R-4). Prototype only: nothing is verified. */
(() => {
  const { input, btn, alert, esc } = PMM.ui;
  const S = PMM.session;

  // <x-layouts.auth>
  const authLayout = (inner) => `
    <a href="#pmm-auth-main" class="visually-hidden-focusable">Skip to form</a>
    <div class="pmm-auth">
      <main class="pmm-auth-panel" id="pmm-auth-main"><div class="pmm-auth-form">
        <div class="d-flex align-items-center gap-2 fw-bold fs-5"><span class="pmm-brand-mark" aria-hidden="true"><i class="bi bi-wallet2"></i></span>Money Manager</div>
        ${inner}
        <p class="fs-xs text-muted mt-5 mb-0">Prototype screen · fictional data · <a href="#/dashboard" data-demo-enter>Skip to the app</a></p>
      </div></main>
      <aside class="pmm-auth-aside" aria-hidden="true">
        <h2 class="fw-bold" style="max-width:420px">Your money, private by design.</h2>
        <p class="mb-0" style="max-width:420px;opacity:.9">Every account has its own private workspace. Administrators manage accounts and security — never your financial records.</p>
        <div class="pmm-aside-card"><div class="d-flex justify-content-between"><span>Net savings this month</span><i class="bi bi-graph-up-arrow"></i></div><div class="fs-3 fw-bold mt-1">₹48,529.00</div><div class="fs-xs" style="opacity:.8">Fictional example</div></div>
      </aside>
    </div>`;

  const enter = () => { S.signedIn = true; S.save(); };
  document.addEventListener('click', (e) => { if (e.target.closest('[data-demo-enter]')) enter(); });

  PMM.route('login', { area: 'auth', title: 'Sign in', render: () => authLayout(`
    <h1 class="pmm-auth-title">Welcome back</h1>
    <p class="text-muted">Sign in with the email address your administrator registered.</p>
    <div id="login-error"></div>
    <form id="login-form" novalidate class="mt-3">
      ${input({ label: 'Email', name: 'email', type: 'email', required: true, value: S.persona.email, attr: { autocomplete: 'username' } })}
      ${input({ label: 'Password', name: 'password', type: 'password', required: true, value: 'fictional-pass', attr: { autocomplete: 'current-password' } })}
      <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">${PMM.ui.check({ label: 'Keep me signed in on this device', name: 'remember' })}<a href="#/forgot-password" class="fs-sm fw-medium">Forgot password?</a></div>
      ${btn('Sign in', { attr: { type: 'submit', class: 'w-100' }, size: 'lg' })}
    </form>
    <div class="d-flex gap-2 mt-3 flex-wrap"><button type="button" class="btn btn-sm btn-default" data-demo-err>Show validation errors</button><button type="button" class="btn btn-sm btn-default" data-demo-locked>Show locked account</button></div>
    <p class="fs-sm text-muted mt-4 mb-0"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Accounts are created by the Super Admin. There is no public sign-up.</p>`),
    after: () => {
      const f = document.getElementById('login-form');
      f.addEventListener('submit', (e) => { e.preventDefault(); const b = f.querySelector('[type=submit]'); b.disabled = true; b.innerHTML = '<span class="spinner-border" aria-hidden="true"></span><span>Signing in…</span>'; setTimeout(() => { location.hash = '#/verify-code'; }, 600); });
      document.querySelector('[data-demo-err]').addEventListener('click', () => {
        document.getElementById('login-error').innerHTML = alert('danger', 'The email or password is incorrect. After 5 wrong attempts the account is locked for 15 minutes.');
        ['email', 'password'].forEach((n) => { const i = document.getElementById(n); i.classList.add('is-invalid'); i.setAttribute('aria-invalid', 'true'); });
      });
      document.querySelector('[data-demo-locked]').addEventListener('click', () => { document.getElementById('login-error').innerHTML = alert('warning', '<strong>Account temporarily locked.</strong> Too many wrong passwords. Try again after 15 minutes or use “Forgot password”.'); });
    } });

  PMM.route('verify-code', { area: 'auth', title: 'Verify sign-in code', render: () => authLayout(`
    <h1 class="pmm-auth-title">Check your email</h1>
    <p class="text-muted">We sent a 6-digit code to <strong>${esc(S.persona.email.replace(/^(.).+(@.*)$/, '$1•••$2'))}</strong>. It is valid for 10 minutes.</p>
    <div id="otp-msg"></div>
    <form id="otp-form" novalidate>
      <fieldset><legend class="form-label">Sign-in code</legend>
      <div class="pmm-otp mb-2" data-otp>${Array.from({ length: 6 }, (_, i) => `<input class="form-control" inputmode="numeric" maxlength="1" pattern="[0-9]" aria-label="Digit ${i + 1} of 6" autocomplete="${i === 0 ? 'one-time-code' : 'off'}">`).join('')}</div></fieldset>
      <p class="fs-xs text-muted mb-3">Wrong attempts left for this code: <strong data-attempts>5</strong></p>
      ${btn('Verify and continue', { attr: { type: 'submit', class: 'w-100' }, size: 'lg' })}
    </form>
    <div class="d-flex justify-content-between align-items-center mt-3 fs-sm flex-wrap gap-2"><span class="text-muted">Didn't get it? <button type="button" class="btn btn-link p-0 fs-sm fw-semibold" data-resend>Send a new code</button></span><span class="text-muted" data-resends>3 resends left in 15 min</span></div>
    <div class="d-flex gap-2 mt-3 flex-wrap"><button type="button" class="btn btn-sm btn-default" data-demo-wrong>Simulate wrong code</button><a href="#/login" class="btn btn-sm btn-plain">Back to sign in</a></div>`),
    after: () => {
      let attempts = 5; let resends = 3;
      const boxes = [...document.querySelectorAll('[data-otp] input')];
      boxes.forEach((b, i) => { b.addEventListener('input', () => { b.value = b.value.replace(/\D/g, '').slice(0, 1); if (b.value && boxes[i + 1]) boxes[i + 1].focus(); });
        b.addEventListener('keydown', (e) => { if (e.key === 'Backspace' && !b.value && boxes[i - 1]) boxes[i - 1].focus(); }); });
      const msg = document.getElementById('otp-msg');
      document.getElementById('otp-form').addEventListener('submit', (e) => { e.preventDefault(); if (boxes.some((b) => !b.value)) { msg.innerHTML = alert('danger', 'Enter all 6 digits of the code.'); boxes.forEach((b) => !b.value && b.classList.add('is-invalid')); return; } enter(); location.hash = PMM.isAdminCapable() ? '#/admin' : '#/dashboard'; });
      document.querySelector('[data-demo-wrong]').addEventListener('click', () => {
        attempts = Math.max(0, attempts - 1); document.querySelector('[data-attempts]').textContent = attempts;
        msg.innerHTML = attempts ? alert('danger', 'That code is not correct.') : alert('warning', '<strong>This code can no longer be used.</strong> Five wrong attempts were made. Your account is not locked — request a new code below.');
        if (!attempts) boxes.forEach((b) => { b.disabled = true; b.value = ''; });
      });
      document.querySelector('[data-resend]').addEventListener('click', (e) => {
        if (!resends) return;
        resends -= 1; attempts = 5; document.querySelector('[data-attempts]').textContent = attempts; boxes.forEach((b) => { b.disabled = false; b.value = ''; b.classList.remove('is-invalid'); });
        document.querySelector('[data-resends]').textContent = resends ? `${resends} resend${resends > 1 ? 's' : ''} left in 15 min` : 'Resend limit reached';
        msg.innerHTML = resends ? alert('success', 'A new code was sent. The previous code no longer works.') : alert('warning', 'You have reached the limit of 3 resends in 15 minutes. You can request a new code again at <strong>09:27</strong>.');
        if (!resends) e.target.disabled = true;
      });
    } });

  PMM.route('forgot-password', { area: 'auth', title: 'Forgot password', render: () => authLayout(`
    <h1 class="pmm-auth-title">Forgot password?</h1>
    <p class="text-muted">Enter your registered email. If it matches an account, we will send a reset link valid for 60 minutes.</p>
    <div id="fp-msg"></div>
    <form id="fp-form" novalidate>${input({ label: 'Email', name: 'email', type: 'email', required: true, placeholder: 'you@example.com', attr: { autocomplete: 'email' } })}${btn('Send reset link', { attr: { type: 'submit', class: 'w-100' }, size: 'lg' })}</form>
    <p class="text-center fs-sm mt-3"><a href="#/login"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to sign in</a></p>`),
    after: () => document.getElementById('fp-form').addEventListener('submit', (e) => { e.preventDefault(); const em = document.getElementById('email');
      if (!em.value) { em.classList.add('is-invalid'); document.getElementById('fp-msg').innerHTML = alert('danger', 'Enter your email address.'); return; }
      document.getElementById('fp-msg').innerHTML = alert('success', 'If an account exists for that email, a reset link is on its way. Check your inbox.'); e.target.reset(); }) });

  const passwordForm = (title, text, cta) => authLayout(`
    <h1 class="pmm-auth-title">${title}</h1><p class="text-muted">${text}</p><div id="pw-msg"></div>
    <form id="pw-form" novalidate>
      ${input({ label: 'New password', name: 'password', type: 'password', required: true, help: 'At least 10 characters, with letters and numbers.', attr: { autocomplete: 'new-password' } })}
      ${input({ label: 'Confirm new password', name: 'password_confirmation', type: 'password', required: true, attr: { autocomplete: 'new-password' } })}
      ${btn(cta, { attr: { type: 'submit', class: 'w-100' }, size: 'lg' })}
    </form><p class="text-center fs-sm mt-3"><a href="#/login"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to sign in</a></p>`);
  const pwAfter = () => document.getElementById('pw-form').addEventListener('submit', (e) => { e.preventDefault(); const a = document.getElementById('password'); const b = document.getElementById('password_confirmation');
    if (a.value.length < 10 || a.value !== b.value) { document.getElementById('pw-msg').innerHTML = alert('danger', a.value.length < 10 ? 'Password must be at least 10 characters.' : 'The two passwords do not match.'); [a, b].forEach((x) => x.classList.add('is-invalid')); return; }
    document.getElementById('pw-msg').innerHTML = alert('success', 'Password saved. You can now sign in.'); setTimeout(() => (location.hash = '#/login'), 900); });
  PMM.route('reset-password', { area: 'auth', title: 'Reset password', render: () => passwordForm('Set a new password', 'Choose a password you have not used before for this account.', 'Save new password'), after: pwAfter });
  PMM.route('set-password', { area: 'auth', title: 'Set your password', render: () => passwordForm('Welcome! Set your password', 'Your administrator created your account. Set a password to finish setting it up. This link came in your welcome email.', 'Set password and continue'), after: pwAfter });
  PMM.route('link-expired', { area: 'auth', title: 'Link expired', render: () => authLayout(`
    <div class="pmm-state-icon tone-warning mt-4" style="margin:1.5rem 0 1rem"><i class="bi bi-hourglass-bottom" aria-hidden="true"></i></div>
    <h1 class="pmm-auth-title mt-0">This link has expired</h1>
    <p class="text-muted">Password links work once and only for a limited time. Request a new link to continue.</p>
    ${btn('Request a new link', { href: '#/forgot-password', attr: { class: 'w-100' }, size: 'lg' })}
    <p class="text-center fs-sm mt-3"><a href="#/login">Back to sign in</a></p>`) });
})();
