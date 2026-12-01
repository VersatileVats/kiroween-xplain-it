/* Accessible modal dialog helper.
 * Modal.open({ title, className, onClose, dismissOnBackdrop, dismissOnEscape }) -> { body, close }
 * dismissOnBackdrop (default true): only an explicit false stops a backdrop click from
 * closing the modal.
 * dismissOnEscape (default true): only an explicit false stops the Escape key from
 * closing the modal. The Tab focus trap still works either way.
 * The X button and close() always work.
 * Handles role=dialog, aria-modal, focus trap, Escape, backdrop click, scroll lock,
 * focus return to the opener, and stacking (only the topmost modal reacts to input).
 * All text is set with textContent. Styles (.modal-*) live in css/styles.css. */
(function () {
  'use strict';

  var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), ' +
    'select:not([disabled]), textarea:not([disabled]), video[controls], [tabindex]:not([tabindex="-1"])';
  var stack = [];
  var seq = 0;
  var prevOverflow = '';

  function focusables(root) {
    var list = root.querySelectorAll(FOCUSABLE);
    var out = [];
    for (var i = 0; i < list.length; i++) {
      var el = list[i];
      if (!el.hidden && !el.closest('[hidden]') && (el.offsetWidth || el.offsetHeight || el.getClientRects().length)) {
        out.push(el);
      }
    }
    return out;
  }

  // Pure helper: index to focus when Tab is pressed, or -1 to let the browser decide.
  function nextTrapIndex(count, current, shift) {
    if (count === 0) return 0;
    if (shift) return current <= 0 ? count - 1 : -1;
    return current === count - 1 ? 0 : -1;
  }

  function top() { return stack.length ? stack[stack.length - 1] : null; }

  function onKeydown(ev) {
    var m = top();
    if (!m) return;
    if (ev.key === 'Escape') {
      if (m.dismissOnEscape === false) return;
      ev.preventDefault();
      m.close();
      return;
    }
    if (ev.key !== 'Tab') return;
    var items = focusables(m.dialog);
    if (items.length === 0) {
      ev.preventDefault();
      m.dialog.focus();
      return;
    }
    var idx = items.indexOf(document.activeElement);
    var inside = m.dialog.contains(document.activeElement);
    var target = inside ? nextTrapIndex(items.length, idx, ev.shiftKey) : (ev.shiftKey ? items.length - 1 : 0);
    if (target !== -1) {
      ev.preventDefault();
      items[target].focus();
    }
  }

  function lockScroll() {
    if (stack.length === 1) {
      prevOverflow = document.body.style.overflow;
      document.body.style.overflow = 'hidden';
      document.addEventListener('keydown', onKeydown, true);
    }
  }

  function unlockScroll() {
    if (stack.length === 0) {
      document.body.style.overflow = prevOverflow;
      document.removeEventListener('keydown', onKeydown, true);
    }
  }

  function open(opts) {
    opts = opts || {};
    var opener = document.activeElement && document.activeElement !== document.body ? document.activeElement : null;
    var titleId = 'modal-title-' + (++seq);
    var root = document.getElementById('modal-root') || document.body;

    var backdrop = document.createElement('div');
    backdrop.className = 'modal-backdrop';

    var dialog = document.createElement('div');
    dialog.className = 'modal-dialog' + (opts.className ? ' ' + opts.className : '');
    dialog.setAttribute('role', 'dialog');
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', titleId);
    dialog.tabIndex = -1;

    var head = document.createElement('div');
    head.className = 'modal-head';
    var title = document.createElement('h2');
    title.className = 'modal-title';
    title.id = titleId;
    title.textContent = opts.title == null ? '' : String(opts.title);
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'modal-close';
    closeBtn.setAttribute('aria-label', 'Close');
    closeBtn.textContent = '\u00d7';
    head.appendChild(title);
    head.appendChild(closeBtn);

    var body = document.createElement('div');
    body.className = 'modal-body';

    dialog.appendChild(head);
    dialog.appendChild(body);
    backdrop.appendChild(dialog);

    var closed = false;
    // Only an explicit dismissOnEscape: false disables Escape-to-close; the default is to close.
    var entry = { dialog: dialog, backdrop: backdrop, close: close, dismissOnEscape: opts.dismissOnEscape !== false };

    function close() {
      if (closed) return;
      closed = true;
      var i = stack.indexOf(entry);
      if (i !== -1) stack.splice(i, 1);
      if (backdrop.parentNode) backdrop.parentNode.removeChild(backdrop);
      unlockScroll();
      // Reveal the modal underneath, if any.
      var below = top();
      if (below) below.backdrop.removeAttribute('aria-hidden');
      if (opener && opener.isConnected && typeof opener.focus === 'function') opener.focus();
      if (typeof opts.onClose === 'function') {
        try { opts.onClose(); } catch (e) { /* ignore handler errors */ }
      }
    }

    closeBtn.addEventListener('click', close);
    // Close only when the press and release both land on the backdrop itself.
    var downOnBackdrop = false;
    // Only an explicit dismissOnBackdrop: false disables this; the default is to close.
    var dismissOnBackdrop = opts.dismissOnBackdrop !== false;
    backdrop.addEventListener('mousedown', function (ev) { downOnBackdrop = ev.target === backdrop; });
    backdrop.addEventListener('click', function (ev) {
      if (!dismissOnBackdrop) { downOnBackdrop = false; return; }
      if (ev.target === backdrop && downOnBackdrop) close();
      downOnBackdrop = false;
    });

    var below = top();
    if (below) below.backdrop.setAttribute('aria-hidden', 'true');
    stack.push(entry);
    root.appendChild(backdrop);
    lockScroll();
    dialog.focus();

    return { body: body, close: close };
  }

  window.Modal = { open: open, _nextTrapIndex: nextTrapIndex };
})();
