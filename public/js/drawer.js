/* Ledger slide-over drawer. Opens from any [data-open-ledger] element (the credit pill). */
(function () {
  'use strict';
  var drawer = document.getElementById('ledger-drawer');
  var backdrop = document.getElementById('ledger-backdrop');
  var closeBtn = document.getElementById('ledger-close');
  if (!drawer || !backdrop) return;
  var opener = null;
  var root = document.documentElement;
  // Lock page scroll while open. A class on <html> avoids clashing with modal.js (body overflow).
  function lockPage() {
    if (root.classList.contains('drawer-open')) return;
    var sbw = Math.max(0, window.innerWidth - root.clientWidth);
    root.style.setProperty('--drawer-sbw', sbw + 'px');
    root.classList.add('drawer-open');
  }
  function unlockPage() {
    root.classList.remove('drawer-open');
    root.style.removeProperty('--drawer-sbw');
  }
  function open(from) {
    opener = from || null;
    lockPage();
    drawer.classList.add('open');
    drawer.setAttribute('aria-hidden', 'false');
    backdrop.hidden = false;
    closeBtn.focus();
  }
  function close() {
    unlockPage();
    drawer.classList.remove('open');
    drawer.setAttribute('aria-hidden', 'true');
    backdrop.hidden = true;
    if (opener && opener.isConnected) opener.focus();
  }
  document.addEventListener('click', function (ev) {
    var t = ev.target.closest ? ev.target.closest('[data-open-ledger]') : null;
    if (!t) return;
    // Guests are normally intercepted by auth.js (capture phase) and never reach here.
    // If the session has not loaded yet, requireMember shows the single onboarding dialog.
    if (window.Auth && typeof window.Auth.requireMember === 'function') {
      window.Auth.requireMember(function () { open(t); });
    } else {
      open(t);
    }
  });
  // Close the drawer when the session ends.
  document.addEventListener('auth:changed', function (ev) {
    if (!(ev.detail && ev.detail.user) && drawer.classList.contains('open')) close();
  });
  // Let other scripts (ledger links) close the drawer without returning focus to the pill.
  window.LedgerDrawer = {
    close: function () {
      opener = null;
      if (drawer.classList.contains('open')) close();
    }
  };
  closeBtn.addEventListener('click', close);
  backdrop.addEventListener('click', close);
  document.addEventListener('keydown', function (ev) {
    if (ev.key === 'Escape' && drawer.classList.contains('open')) close();
  });
})();
