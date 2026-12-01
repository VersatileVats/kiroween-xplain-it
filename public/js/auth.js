/*
 * Auth header control + Sign In / Join dialog (email + username + password to join; email or username + password to sign in).
 * Joining (or signing in to an unconfirmed account) continues on a "Check your email" screen that takes the
 * 6-digit code; the 100 starter credits arrive when it is confirmed. "Forgot password?" emails a reset code,
 * then the reset screen takes the code and a new password.
 * Renders into #auth-bar: a Guest sees one "Sign In / Join" button and no credit pill;
 * a Member sees the credit pill (opens the ledger drawer), "@username" and "Log Out".
 * Loads the session from credits.php?action=me and dispatches `auth:changed` on document
 * (detail: { user: {id, username, balance} | null }).
 * Exposes window.Auth.{current(), requireMember(fn), refresh(), openDialog(mode)}.
 * Passwords are only sent in POST JSON bodies; nothing is stored in URLs or web storage.
 * All API text is rendered via textContent.
 */
(function () {
  'use strict';

  var STARTER_TEXT = 'New accounts get 100 starter credits once the email is confirmed.';

  var bar = document.getElementById('auth-bar');
  var user = null;
  var loaded = false;
  var errorText = '';
  var pendingFn = null;
  // False while the server has paused onboarding (SIGNUPS_ENABLED=false): Join shows the form disabled, with a notice.
  var signupsOpen = true;
  var PAUSED_TEXT = 'Onboarding is built and working, but new sign-ups are paused during the hackathon judging period ' +
    'to limit AI usage. Judges can sign in with the demo credentials from the submission.';

  /** True on the Join screen while the server has paused onboarding. */
  function isPaused() { return mode === 'signup' && !signupsOpen; }

  var dlg = null;
  // Modes: login, signup, verify (email code after sign-up), forgot (ask for a reset code), reset (code + new password).
  var mode = 'signup';
  var inFlight = false;
  var formError = '';
  var formInfo = '';
  var opener = null;
  var values = { email: '', username: '', identifier: '', code: '' };
  var verifyEmail = '';   // address shown on the verify screen
  var resetEmail = '';    // address the reset code was requested for
  var resendAt = 0;       // time (ms) when "Resend code" becomes available
  var resendTimer = null;
  var touched = {};   // errors may show (after blur-following-typing or a submit attempt)
  var dirty = {};     // the user has typed in the field
  var rendering = false;
  // Very common passwords that satisfy the letter + digit rule. Mirrors AUTH_COMMON_PASSWORDS in api/lib/auth_service.php.
  var COMMON_PASSWORDS = [
    'password1', 'password12', 'password123', 'password1234', 'password01',
    'passw0rd', 'p@ssw0rd1', 'qwerty123', 'qwerty1234', 'qwerty12345',
    'qwertyuiop1', 'abc12345', 'abcd1234', 'abcde12345', '12345678a',
    'a12345678', 'a1234567', 'iloveyou1', 'iloveyou123', 'welcome1',
    'welcome123', 'letmein123', 'admin123', 'admin1234', 'monkey123',
    'dragon123', 'football1', 'baseball1', 'sunshine1', 'princess1',
    'changeme1', 'test1234'
  ];
  var LETTER_RE = /\p{L}/u;
  var DIGIT_RE = /\p{Nd}/u;
  var enc = typeof TextEncoder === 'function' ? new TextEncoder() : null;
  var PW_MIN = 8;
  var PW_MAX = 72;
  var USER_RE = /^[A-Za-z0-9_]{3,30}$/;
  var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  /* ---------- header control ---------- */

  function renderBar() {
    if (!bar) return;
    bar.textContent = '';
    if (!loaded) {
      bar.appendChild(el('span', 'muted', errorText || 'Loading\u2026'));
      return;
    }
    if (user) {
      var space = el('a', 'auth-btn auth-myspace', 'My Space');
      space.href = '#my-space';
      bar.appendChild(space);
      if (window.MySpace && typeof window.MySpace.applyDot === 'function') window.MySpace.applyDot();

      var pill = el('button', 'auth-pill credit-pill');
      pill.type = 'button';
      pill.setAttribute('data-open-ledger', '');
      pill.title = '@' + user.username + ' - open credits and activity';
      var frozen = Number(user.frozen) || 0;
      pill.setAttribute('aria-label', user.balance + ' credits' +
        (frozen > 0 ? ', ' + frozen + ' frozen' : '') + '. Open credits and activity');
      pill.appendChild(el('span', 'coin', '\u2726'));
      pill.appendChild(el('span', 'credit-count', String(user.balance)));
      pill.appendChild(el('span', 'credit-unit', 'CR'));
      if (frozen > 0) pill.appendChild(el('span', 'balance-frozen', '(' + frozen + ' frozen)'));
      bar.appendChild(pill);

      bar.appendChild(el('span', 'auth-username', '@' + user.username));

      var out = el('button', 'auth-btn auth-logout', 'Log Out');
      out.type = 'button';
      out.addEventListener('click', logout);
      bar.appendChild(out);
      if (errorText) bar.appendChild(el('span', 'muted auth-note', errorText));
    } else {
      var join = el('button', 'auth-btn auth-btn-primary auth-join', 'Sign In / Join');
      join.type = 'button';
      join.addEventListener('click', function () { openDialog('login', join); });
      bar.appendChild(join);
      if (errorText) bar.appendChild(el('span', 'muted auth-note', errorText));
    }
  }

  function announce() {
    document.dispatchEvent(new CustomEvent('auth:changed', { detail: { user: user } }));
  }

  function setUser(u) {
    user = u || null;
    errorText = '';
    renderBar();
    announce();
  }

  async function refresh() {
    errorText = '';
    try {
      var data = await Api.get('credits', { action: 'me' });
      user = data && data.user ? data.user : null;
      signupsOpen = !data || data.signups_open !== false;
    } catch (e) {
      user = null;
      errorText = e.message;
    }
    loaded = true;
    renderBar();
    announce();
    return user;
  }

  async function logout() {
    try {
      await Api.post('credits', { action: 'logout' }, {});
      setUser(null);
    } catch (e) {
      errorText = e.message;
      renderBar();
    }
  }

  // A Guest activating the credit ledger control gets the dialog instead.
  document.addEventListener('click', function (ev) {
    var t = ev.target.closest ? ev.target.closest('[data-open-ledger]') : null;
    if (t && loaded && !user) {
      ev.stopImmediatePropagation();
      ev.preventDefault();
      openDialog('login', t);
    }
  }, true);

  /* ---------- dialog ---------- */

  function field(id, label, type, name, autocomplete, extra) {
    var wrap = el('div', 'auth-field');
    var lab = el('label', 'auth-label', label);
    lab.htmlFor = id;
    var inp = el('input', 'auth-input');
    inp.id = id;
    inp.type = type;
    inp.name = name;
    inp.autocomplete = autocomplete;
    inp.required = true;
    inp.disabled = inFlight;
    Object.keys(extra || {}).forEach(function (k) { inp.setAttribute(k, extra[k]); });
    if (name in values) inp.value = values[name];
    inp.setAttribute('aria-describedby', id + '-msg');
    inp.addEventListener('input', function () {
      if (name === 'code') {
        var digits = inp.value.replace(/\D/g, '').slice(0, 6);
        if (digits !== inp.value) inp.value = digits;
      }
      dirty[name] = true;
      if (name in values) values[name] = inp.value;
      if (touched[name]) updateField(name, inp, true);
      if (mode === 'signup' || mode === 'reset') updatePwRules();
    });
    inp.addEventListener('blur', function () {
      // Only a field the user typed in gets an error on blur; never on re-render or untouched fields.
      if (inFlight || rendering || !dirty[name]) return;
      touched[name] = true;
      updateField(name, inp, true);
    });
    wrap.appendChild(lab);
    wrap.appendChild(inp);
    var msg = el('p', 'auth-error auth-field-error');
    msg.id = id + '-msg';
    msg.setAttribute('aria-live', 'polite');
    wrap.appendChild(msg);
    return wrap;
  }

  /* ---------- client-side validation (mirrors server rules) ---------- */

  function byteLen(s) {
    return enc ? enc.encode(s).length : unescape(encodeURIComponent(s)).length;
  }

  function validate(name, raw) {
    // Sign-up and reset choose a new password, so the full strength rules apply.
    var join = mode === 'signup' || mode === 'reset';
    if (name === 'code') {
      if (!/^\d{6}$/.test(raw.replace(/[\s-]/g, ''))) return 'Enter the 6-digit code from the email.';
    } else if (name === 'identifier') {
      if (!raw.trim()) return 'Enter your email or username.';
    } else if (name === 'email') {
      var em = raw.trim();
      if (!em) return 'Enter your email.';
      if (em.length > 254 || !EMAIL_RE.test(em)) return 'Enter a valid email address.';
    } else if (name === 'username') {
      var u = raw.trim();
      if (!u) return 'Enter your username.';
      if (join && !USER_RE.test(u)) {
        return 'Username must be 3-30 characters: letters, digits or underscore.';
      }
    } else if (name === 'password') {
      if (!raw) return 'Enter your password.';
      if (join) {
        var b = byteLen(raw);
        if (b < PW_MIN) return 'Password needs at least ' + PW_MIN + ' characters.';
        if (b > PW_MAX) return 'Password is too long. The limit is ' + PW_MAX + ' bytes.';
        if (!LETTER_RE.test(raw)) return 'Add at least one letter.';
        if (!DIGIT_RE.test(raw)) return 'Add at least one number.';
        var prob = pwProblem(raw, formValue('auth-username'), mode === 'reset' ? resetEmail : formValue('auth-email'));
        if (prob === 'name') return 'Password must not match your username or email name.';
        if (prob === 'common') return 'That password is too common. Try something less guessable.';
      }
    }
    return '';
  }

  function updateField(name, inp, show) {
    var msg = document.getElementById(inp.id + '-msg');
    var text = show ? validate(name, inp.value) : '';
    if (msg) msg.textContent = text;
    if (text) inp.setAttribute('aria-invalid', 'true');
    else inp.removeAttribute('aria-invalid');
    return text;
  }

  function pwProblem(pw, name, emailVal) {
    var lower = pw.toLowerCase();
    var em = (emailVal || '').trim().toLowerCase();
    var at = em.lastIndexOf('@');
    var local = at === -1 ? em : em.slice(0, at);
    var uname = (name || '').trim().toLowerCase();
    if ((uname && lower === uname) || (local && lower === local)) return 'name';
    if (COMMON_PASSWORDS.indexOf(lower) !== -1) return 'common';
    return '';
  }

  function formValue(id) {
    var n = document.getElementById(id);
    return n ? n.value : '';
  }

  function updatePwRules() {
    var line = document.getElementById('auth-pw-rules');
    var inp = document.getElementById('auth-password');
    if (!line || !inp) return;
    var pw = inp.value;
    var b = byteLen(pw);
    var met = {
      len: b >= PW_MIN && b <= PW_MAX,
      letter: LETTER_RE.test(pw),
      digit: DIGIT_RE.test(pw),
      common: pw.length > 0 && !pwProblem(pw, formValue('auth-username'),
        mode === 'reset' ? resetEmail : formValue('auth-email'))
    };
    Array.prototype.forEach.call(line.querySelectorAll('[data-rule]'), function (n) {
      var ok = !!met[n.getAttribute('data-rule')];
      n.classList.toggle('is-ok', ok);
      n.querySelector('.auth-pw-icon').textContent = ok ? '\u2713' : '\u00b7';
      n.querySelector('.auth-pw-state').textContent = ok ? ' (done)' : '';
    });
  }

  function pwRulesLine() {
    var line = el('p', 'auth-pw-line');
    line.id = 'auth-pw-rules';
    line.setAttribute('aria-live', 'polite');
    [['len', PW_MIN + '+ characters'], ['letter', 'a letter'], ['digit', 'a number'],
      ['common', 'not a common password']].forEach(function (r) {
      var item = el('span', 'auth-pw-req');
      item.setAttribute('data-rule', r[0]);
      item.appendChild(el('span', 'auth-pw-icon', '\u00b7'));
      item.appendChild(el('span', 'auth-pw-text', r[1]));
      item.appendChild(el('span', 'auth-sr auth-pw-state', ''));
      line.appendChild(item);
    });
    return line;
  }
  function fieldNames() {
    switch (mode) {
      case 'signup': return ['email', 'username', 'password'];
      case 'verify': return ['code'];
      case 'forgot': return ['email'];
      case 'reset': return ['code', 'password'];
      default: return ['identifier', 'password'];
    }
  }

  /* Server action and button label per mode. */
  var MODE_ACTION = { login: 'login', signup: 'signup', verify: 'verify_email', forgot: 'forgot_password', reset: 'reset_password' };
  var MODE_SUBMIT = { login: 'Sign In', signup: 'Join', verify: 'Confirm email', forgot: 'Send code', reset: 'Save password' };

  /** Switch screens, keeping typed emails but clearing errors and the code. */
  function setMode(next, focusId) {
    mode = next;
    formError = '';
    formInfo = '';
    touched = {};
    dirty = {};
    values.code = '';
    renderDialog();
    var first = document.getElementById(focusId || firstFieldId());
    if (first) first.focus();
  }

  function firstFieldId() {
    return { signup: 'auth-email', login: 'auth-identifier', verify: 'auth-code', forgot: 'auth-email', reset: 'auth-code' }[mode];
  }

  function linkBtn(text, className, onClick) {
    var b = el('button', 'auth-link ' + className, text);
    b.type = 'button';
    b.disabled = inFlight;
    // Keep input focus on press so the pointer never triggers a blur validation.
    b.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
    b.addEventListener('click', onClick);
    return b;
  }

  /* ---------- resend countdown ---------- */

  function startCooldown(seconds) {
    var s = Math.max(0, Math.floor(Number(seconds)) || 0);
    resendAt = Date.now() + s * 1000;
    if (resendTimer) clearInterval(resendTimer);
    resendTimer = setInterval(updateResend, 1000);
    updateResend();
  }

  function secondsLeft() {
    return Math.max(0, Math.ceil((resendAt - Date.now()) / 1000));
  }

  /** Update only the resend button, so typing in the code field is never interrupted. */
  function updateResend() {
    var b = document.getElementById('auth-resend');
    var left = secondsLeft();
    if (left === 0 && resendTimer) {
      clearInterval(resendTimer);
      resendTimer = null;
    }
    if (!b) return;
    b.textContent = left > 0 ? 'Resend code in ' + left + 's' : 'Resend code';
    b.disabled = inFlight || left > 0;
  }

  async function onResend() {
    if (inFlight || secondsLeft() > 0) return;
    inFlight = true;
    formError = '';
    formInfo = '';
    renderDialog();
    try {
      var data = mode === 'reset'
        ? await Api.post('credits', { action: 'forgot_password' }, { email: resetEmail })
        : await Api.post('credits', { action: 'resend_code' }, {});
      inFlight = false;
      formInfo = 'A new code is on its way. Codes from earlier emails no longer work.';
      startCooldown(data && data.resend_in);
    } catch (e) {
      inFlight = false;
      formError = e.message || 'Could not send a new code. Please try again.';
    }
    renderDialog();
    var c = document.getElementById('auth-code');
    if (c) c.focus();
  }

  /* ---------- dialog ---------- */

  function intro(form) {
    var p;
    switch (mode) {
      case 'signup':
        form.appendChild(el('p', 'auth-starter', STARTER_TEXT));
        return;
      case 'login':
        form.appendChild(el('p', 'auth-starter', 'Welcome back. Sign in to use your credits.'));
        return;
      case 'verify':
        p = el('p', 'auth-starter', 'We sent a 6-digit code to ');
        p.appendChild(el('strong', 'auth-email-shown', verifyEmail));
        p.appendChild(document.createTextNode('. Enter it to confirm your email and get your 100 starter credits.'));
        form.appendChild(p);
        form.appendChild(el('p', 'auth-hint', 'Cannot find it? Check spam or promotions. The code expires in 10 minutes.'));
        return;
      case 'forgot':
        form.appendChild(el('p', 'auth-starter', 'Enter the email you joined with. We will email you a 6-digit code to set a new password.'));
        return;
      case 'reset':
        p = el('p', 'auth-starter', 'If an account uses ');
        p.appendChild(el('strong', 'auth-email-shown', resetEmail));
        p.appendChild(document.createTextNode(', we just emailed it a 6-digit code. Enter it with your new password.'));
        form.appendChild(p);
        return;
    }
  }

  function codeField() {
    return field('auth-code', 'Code from the email', 'text', 'code', 'one-time-code', {
      inputmode: 'numeric', maxlength: '6', pattern: '[0-9]{6}', autocapitalize: 'none', spellcheck: 'false',
      'class': 'auth-input auth-code-input'
    });
  }

  function renderDialog() {
    if (!dlg) return;
    var newPassword = mode === 'signup' || mode === 'reset';
    rendering = true;
    dlg.textContent = '';

    var form = el('form', 'auth-form');
    form.noValidate = true;
    form.setAttribute('novalidate', '');
    form.setAttribute('autocomplete', 'on');

    var titles = { signup: 'Join xplain it!', login: 'Sign In', verify: 'Check your email',
      forgot: 'Reset password', reset: 'Set a new password' };
    var paused = isPaused();
    var title = el('h2', 'auth-title', titles[mode]);
    title.id = 'auth-dialog-title';
    dlg.setAttribute('aria-labelledby', 'auth-dialog-title');
    form.appendChild(title);
    if (paused) {
      var notice = el('p', 'auth-paused', PAUSED_TEXT);
      notice.setAttribute('role', 'status');
      form.appendChild(notice);
    }
    intro(form);

    if (mode === 'signup') {
      form.appendChild(field('auth-email', 'Email', 'email', 'email', 'email',
        { maxlength: '254', autocapitalize: 'none', spellcheck: 'false' }));
      form.appendChild(field('auth-username', 'Username', 'text', 'username', 'username',
        { maxlength: '30', autocapitalize: 'none', spellcheck: 'false' }));
    } else if (mode === 'login') {
      form.appendChild(field('auth-identifier', 'Email or username', 'text', 'identifier', 'username',
        { maxlength: '254', autocapitalize: 'none', spellcheck: 'false' }));
    } else if (mode === 'forgot') {
      form.appendChild(field('auth-email', 'Email', 'email', 'email', 'email',
        { maxlength: '254', autocapitalize: 'none', spellcheck: 'false' }));
    } else {
      form.appendChild(codeField());
    }
    if (mode === 'signup' || mode === 'login' || mode === 'reset') {
      form.appendChild(field('auth-password', mode === 'reset' ? 'New password' : 'Password', 'password', 'password',
        newPassword ? 'new-password' : 'current-password', {}));
    }
    if (newPassword) {
      var pwInp = form.querySelector('#auth-password');
      pwInp.parentNode.appendChild(pwRulesLine());
      pwInp.setAttribute('aria-describedby', 'auth-password-msg auth-pw-rules');
    }
    if (mode === 'login') {
      form.appendChild(linkBtn('Forgot password?', 'auth-forgot', function () {
        var typed = formValue('auth-identifier').trim();
        if (typed.indexOf('@') !== -1) values.email = typed;
        setMode('forgot');
      }));
    }

    var info = el('p', 'auth-info', formInfo);
    info.setAttribute('role', 'status');
    info.hidden = !formInfo;
    form.appendChild(info);

    var err = el('p', 'auth-error', formError);
    err.id = 'auth-error';
    err.setAttribute('role', 'alert');
    err.hidden = !formError;
    form.appendChild(err);

    var actions = el('div', 'auth-actions');
    var submit = el('button', 'auth-btn auth-btn-primary auth-submit', inFlight ? 'Please wait\u2026' : MODE_SUBMIT[mode]);
    submit.type = 'submit';
    submit.disabled = inFlight;
    var cancel = el('button', 'auth-btn auth-cancel', 'Cancel');
    cancel.type = 'button';
    cancel.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
    cancel.addEventListener('click', function () { dlg.close(); });
    actions.appendChild(submit);
    actions.appendChild(cancel);
    form.appendChild(actions);

    if (mode === 'verify' || mode === 'reset') {
      var resend = linkBtn('Resend code', 'auth-resend', onResend);
      resend.id = 'auth-resend';
      form.appendChild(resend);
    }

    if (mode === 'signup' || mode === 'login') {
      var isJoin = mode === 'signup';
      form.appendChild(linkBtn(isJoin ? 'Already have an account? Sign In' : 'New here? Join', 'auth-toggle',
        function () { setMode(isJoin ? 'login' : 'signup'); }));
    } else {
      form.appendChild(linkBtn('Back to Sign In', 'auth-back', function () { setMode('login'); }));
    }

    if (paused) {
      // Show the form but make it inert: no typing, no submit. The server refuses sign-ups too.
      form.classList.add('is-paused');
      form.setAttribute('aria-disabled', 'true');
      Array.prototype.forEach.call(form.querySelectorAll('input'), function (n) { n.disabled = true; });
      submit.disabled = true;
      // Swallow presses on the fields and Join so nothing is focused or highlighted.
      form.addEventListener('mousedown', function (ev) {
        if (ev.target.closest && ev.target.closest('.auth-field, .auth-submit')) ev.preventDefault();
      });
      form.addEventListener('click', function (ev) {
        if (ev.target.closest && ev.target.closest('.auth-field, .auth-submit')) ev.preventDefault();
      });
    }
    form.addEventListener('submit', onSubmit);
    dlg.appendChild(form);
    fieldNames().forEach(function (n) {
      var inp = form.elements[n];
      if (!inp) return;
      if (touched[n]) updateField(n, inp, true);
    });
    if (newPassword) updatePwRules();
    updateResend();
    rendering = false;
  }

  /** Request body for the current mode (password added separately so it is never kept in `values`). */
  function payloadFor(form) {
    var payload = {};
    fieldNames().forEach(function (n) {
      if (n === 'password') return;
      var v = form.elements[n].value.trim();
      if (n === 'code') v = v.replace(/[\s-]/g, '');
      payload[n] = v;
      values[n] = v;
    });
    if (mode === 'reset') payload.email = resetEmail;
    return payload;
  }

  /** Finish with a signed-in user: close the dialog and run any action that was waiting for sign-in. */
  function finishSignedIn(u) {
    values = { email: '', username: '', identifier: '', code: '' };
    verifyEmail = '';
    resetEmail = '';
    var fn = pendingFn;
    pendingFn = null;
    if (dlg.open) dlg.close();
    setUser(u);
    if (typeof fn === 'function') fn();
  }

  async function onSubmit(ev) {
    ev.preventDefault();
    if (inFlight || isPaused()) return;
    var form = ev.target;
    var hasPassword = !!form.elements.password;
    var password = hasPassword ? form.elements.password.value : '';
    var payload = payloadFor(form);
    var firstBad = null;
    fieldNames().forEach(function (n) {
      var inp = form.elements[n];
      touched[n] = true;
      if (updateField(n, inp, true) && !firstBad) firstBad = inp;
    });
    if (firstBad) {
      firstBad.focus();
      return;
    }
    var from = mode;
    var typedEmail = payload.email || '';
    inFlight = true;
    formError = '';
    formInfo = '';
    touched.password = false;
    renderDialog();
    try {
      if (hasPassword) payload.password = password;
      var data = await Api.post('credits', { action: MODE_ACTION[from] }, payload);
      password = '';
      payload.password = '';
      inFlight = false;
      if (data && data.verify) {
        // Sign-up, or sign-in to an account whose email is not confirmed yet.
        verifyEmail = from === 'signup' && typedEmail ? typedEmail : String(data.verify.email || 'your email');
        startCooldown(data.verify.resend_in);
        setMode('verify');
      } else if (from === 'forgot') {
        resetEmail = typedEmail;
        startCooldown(data && data.resend_in);
        setMode('reset');
      } else {
        finishSignedIn(data && data.user ? data.user : null);
      }
    } catch (e) {
      password = '';
      payload.password = '';
      inFlight = false;
      touched.password = false;
      formError = e.message || 'Something went wrong. Please try again.';
      renderDialog();
      var target = document.getElementById(mode === 'verify' || mode === 'reset' ? 'auth-code' : 'auth-password')
        || document.getElementById(firstFieldId());
      if (target) target.focus();
    }
  }

  function trapTab(ev) {
    if (ev.key !== 'Tab' || !dlg) return;
    var items = Array.prototype.filter.call(
      dlg.querySelectorAll('input, button, a[href], select, textarea, [tabindex]:not([tabindex="-1"])'),
      function (n) { return !n.disabled && !n.hidden; });
    if (!items.length) { ev.preventDefault(); return; }
    var first = items[0];
    var last = items[items.length - 1];
    var cur = document.activeElement;
    if (ev.shiftKey && (cur === first || !dlg.contains(cur))) {
      ev.preventDefault();
      last.focus();
    } else if (!ev.shiftKey && (cur === last || !dlg.contains(cur))) {
      ev.preventDefault();
      first.focus();
    }
  }

  function ensureDialog() {
    if (dlg) return dlg;
    dlg = document.createElement('dialog');
    dlg.className = 'auth-dialog';
    dlg.addEventListener('keydown', trapTab);
    // Escape closes via the native dialog behavior; the close handler restores focus.
    dlg.addEventListener('close', function () {
      pendingFn = null;
      inFlight = false;
      formError = '';
      formInfo = '';
      values.code = '';
      var back = opener;
      opener = null;
      if (back && back.isConnected) {
        back.focus();
      } else {
        var fallback = bar && bar.querySelector('button');
        if (fallback) fallback.focus();
      }
    });
    document.body.appendChild(dlg);
    return dlg;
  }

  function openDialog(which, openerEl) {
    ensureDialog();
    if (dlg.open) return;
    mode = which === 'signup' ? 'signup' : (which === 'forgot' ? 'forgot' : 'login');
    formError = '';
    formInfo = '';
    touched = {};
    dirty = {};
    inFlight = false;
    opener = openerEl || document.activeElement;
    renderDialog();
    if (typeof dlg.showModal === 'function') dlg.showModal();
    else dlg.setAttribute('open', '');
    var first = document.getElementById(firstFieldId());
    if (first) first.focus();
  }

  function requireMember(fn) {
    if (user) {
      if (typeof fn === 'function') fn();
      return true;
    }
    pendingFn = typeof fn === 'function' ? fn : null;
    openDialog('login', document.activeElement);
    return false;
  }

  window.Auth = {
    current: function () { return user; },
    requireMember: requireMember,
    refresh: refresh,
    openDialog: openDialog
  };

  renderBar();
  refresh();
})();
