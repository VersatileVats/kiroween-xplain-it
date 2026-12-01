/* Collaboration UI: the Request Collab form modal and the Collab Requests panel. Global Collab.
 * Depends on Api, Auth, Cards, Modal and (optionally) Player and the Loader.
 * All API text is set via textContent.
 *
 *   Collab.openRequestForm(explainer, onDone)   explainer: {id, title}; onDone(data) after a successful request
 *   Collab.renderPanel(container, options)      returns {reload, destroy}
 *     options.onAccept(data)    called with the accept response {draft, request, balance}
 *     options.onChanged()       called after a decline or an accept (balance changed)
 *     options.onBadge(count)    called with pending_incoming after each incoming load
 *     options.highlightId       request id to highlight (defaults to ?collab=<id> in the URL)
 */
(function () {
  'use strict';

  var FREEZE = 10;
  var MIN_TEXT = 20;
  var MAX_TEXT = 500;
  var PAGE_SIZE = 10;
  var SCAN_LIMIT = 50;
  var SCAN_MAX_PAGES = 10;
  var HIGHLIGHT_MS = 3000;
  var NEEDS_CREDITS = 'You need 10 credits to accept this request. Earn more credits before the 24 hours end, or decline the request.';
  var ACCEPT_CONFIRM = 'You pay 10 credits and the requester\'s 10 frozen credits pay the other half';
  var DECLINE_CONFIRM = 'Decline this request? The requester\'s 10 frozen credits are refunded in full.';
  var NOT_YOURS = 'That request is not in your space';

  var DIRECTIONS = [
    { key: 'incoming', label: 'Incoming' },
    { key: 'outgoing', label: 'Outgoing' }
  ];

  var tabSeq = 0;

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function clear(node) {
    while (node.firstChild) node.removeChild(node.firstChild);
  }

  function btn(label, className, onClick) {
    var b = el('button', className, label);
    b.type = 'button';
    b.addEventListener('click', onClick);
    return b;
  }

  function newRequestId() {
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    var s = '';
    for (var i = 0; i < bytes.length; i++) s += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16);
    return s;   // 32 hex chars
  }

  function refreshAuth() {
    if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
  }

  function currentBalance() {
    var u = window.Auth && window.Auth.current ? window.Auth.current() : null;
    return u ? Math.max(0, Number(u.balance) || 0) : 0;
  }

  /* ---------- Request form ---------- */

  function openRequestForm(explainer, onDone) {
    if (!explainer || !(Number(explainer.id) > 0)) return;
    var m = window.Modal.open({ title: 'Request collab', className: 'collab-modal' });
    var form = el('form', 'collab-form');
    form.noValidate = true;

    if (explainer.title) form.appendChild(el('p', 'collab-form-title', explainer.title));

    var label = el('label', 'collab-form-label', 'What should be expanded, clarified or corrected?');
    var areaId = 'collab-proposal-' + (++tabSeq);
    label.setAttribute('for', areaId);
    var area = el('textarea', 'collab-form-text');
    area.id = areaId;
    area.rows = 5;
    area.maxLength = MAX_TEXT;
    area.required = true;
    var countId = areaId + '-count';
    area.setAttribute('aria-describedby', countId);
    var count = el('p', 'collab-form-count');
    count.id = countId;
    form.appendChild(label);
    form.appendChild(area);
    form.appendChild(count);

    form.appendChild(el('p', 'collab-form-note',
      '10 credits are frozen until the creator answers, or refunded after 24 hours'));
    var balanceEl = el('p', 'collab-form-balance');
    form.appendChild(balanceEl);
    var shortfall = el('p', 'collab-form-shortfall');
    shortfall.setAttribute('role', 'alert');
    form.appendChild(shortfall);
    var err = el('p', 'collab-form-error');
    err.setAttribute('role', 'alert');
    form.appendChild(err);

    var actions = el('div', 'collab-actions');
    var cancel = btn('Cancel', 'btn', function () { m.close(); });
    var submit = el('button', 'btn btn-primary collab-submit', 'Submit request');
    submit.type = 'submit';
    actions.appendChild(cancel);
    actions.appendChild(submit);
    form.appendChild(actions);
    m.body.appendChild(form);

    var busy = false;
    var requestId = newRequestId();
    var lastText = null;

    function text() { return area.value.replace(/\s+/g, ' ').trim(); }

    function sync() {
      var len = text().length;
      count.textContent = len + ' / ' + MAX_TEXT + ' characters (at least ' + MIN_TEXT + ')';
      var balance = currentBalance();
      balanceEl.textContent = 'Your balance: ' + balance + ' credits';
      var short = Math.max(0, FREEZE - balance);
      shortfall.textContent = short > 0
        ? 'You need ' + FREEZE + ' credits to request a collaboration. You are ' + short + ' short.' : '';
      submit.disabled = busy || short > 0 || len < MIN_TEXT || len > MAX_TEXT;
    }

    area.addEventListener('input', sync);
    sync();

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      if (submit.disabled) return;
      var t = text();
      // A retry of the same text reuses the id so the server can replay instead of freezing twice.
      if (lastText !== null && lastText !== t) requestId = newRequestId();
      lastText = t;
      busy = true;
      cancel.disabled = true;
      err.textContent = '';
      sync();
      Api.post('collabs', { action: 'request' }, {
        id: Number(explainer.id),
        proposal_text: t,
        request_id: requestId
      }).then(function (data) {
        m.close();
        refreshAuth();
        if (typeof onDone === 'function') onDone(data);
      }).catch(function (e) {
        busy = false;
        cancel.disabled = false;
        err.textContent = (e && e.message) || 'Could not send the request. Please try again.';
        sync();
      });
    });

    area.focus();
  }

  /* ---------- Confirm dialog ---------- */

  function confirmDialog(title, message, confirmLabel, danger, run) {
    var m = window.Modal.open({ title: title, className: 'modal-confirm collab-modal' });
    m.body.appendChild(el('p', 'confirm-text', message));
    var err = el('p', 'confirm-error');
    err.setAttribute('role', 'alert');
    m.body.appendChild(err);
    var row = el('div', 'confirm-actions collab-actions');
    var cancel = btn('Cancel', 'btn', function () { m.close(); });
    var ok = btn(confirmLabel, danger ? 'btn btn-danger' : 'btn btn-primary', function () {
      m.close();
      run();
    });
    row.appendChild(cancel);
    row.appendChild(ok);
    m.body.appendChild(row);
    cancel.focus();
    void err;
  }

  /* ---------- Status wording ---------- */

  function statusText(item, incoming) {
    switch (item.status) {
      case 'pending': return incoming ? 'Waiting for your answer' : 'Waiting for the creator';
      case 'accepted': return incoming ? 'Accepted, your v2 draft is ready to finish' : 'Accepted and being built';
      case 'completed': return 'Completed';
      case 'declined': return incoming ? 'Declined' : 'Declined, 10 credits refunded';
      case 'expired': return incoming ? 'Expired' : 'Expired, 10 credits refunded';
      default: return String(item.status || '');
    }
  }

  function fmtCountdown(sec) {
    sec = Math.max(0, Math.floor(sec));
    var h = Math.floor(sec / 3600);
    var mi = Math.floor((sec % 3600) / 60);
    var s = sec % 60;
    function p(n) { return (n < 10 ? '0' : '') + n; }
    return p(h) + ':' + p(mi) + ':' + p(s);
  }

  /* ---------- Panel ---------- */

  function renderPanel(container, options) {
    options = options || {};
    var uid = ++tabSeq;
    var state = {
      direction: 'incoming',
      pages: { incoming: 1, outgoing: 1 },
      seq: 0,
      destroyed: false,
      timer: null,
      countdowns: [],
      highlightId: null,
      reloadedAtZero: false
    };

    var hid = options.highlightId;
    if (hid === undefined || hid === null) {
      var m = /[?&]collab=(\d+)/.exec(location.search || '');
      hid = m ? m[1] : null;
    }
    hid = Math.floor(Number(hid));
    state.highlightId = hid > 0 ? hid : null;

    clear(container);
    container.classList.add('collab-panel');

    var tabs = el('div', 'collab-tabs');
    tabs.setAttribute('role', 'tablist');
    tabs.setAttribute('aria-label', 'Collab requests');
    var tabEls = {};
    var panelEls = {};
    DIRECTIONS.forEach(function (d) {
      var tab = el('button', 'collab-tab', d.label);
      tab.type = 'button';
      tab.id = 'collab-tab-' + uid + '-' + d.key;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', 'collab-panel-' + uid + '-' + d.key);
      tab.addEventListener('click', function () { select(d.key, false); });
      tab.addEventListener('keydown', onTabKey);

      tabEls[d.key] = tab;
      tabs.appendChild(tab);
    });
    container.appendChild(tabs);

    var statusEl = el('p', 'collab-status');
    statusEl.setAttribute('role', 'status');
    statusEl.setAttribute('aria-live', 'polite');
    container.appendChild(statusEl);

    DIRECTIONS.forEach(function (d) {
      var panel = el('div', 'collab-list-wrap');
      panel.id = 'collab-panel-' + uid + '-' + d.key;
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', 'collab-tab-' + uid + '-' + d.key);
      panel.tabIndex = 0;
      var content = el('div', 'collab-content');
      var pager = el('div', 'collab-pager');
      pager.hidden = true;
      panel.appendChild(content);
      panel.appendChild(pager);
      panel._content = content;
      panel._pager = pager;
      panelEls[d.key] = panel;
      container.appendChild(panel);
    });

    function syncTabs() {
      DIRECTIONS.forEach(function (d) {
        var on = d.key === state.direction;
        tabEls[d.key].setAttribute('aria-selected', on ? 'true' : 'false');
        tabEls[d.key].tabIndex = on ? 0 : -1;
        tabEls[d.key].classList.toggle('is-active', on);
        panelEls[d.key].hidden = !on;
      });
    }

    function onTabKey(ev) {
      var idx = state.direction === 'incoming' ? 0 : 1;
      var next = -1;
      if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') next = (idx + 1) % 2;
      else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') next = (idx + 1) % 2;
      else if (ev.key === 'Home') next = 0;
      else if (ev.key === 'End') next = 1;
      if (next === -1) return;
      ev.preventDefault();
      select(DIRECTIONS[next].key, true);
    }

    function select(key, focus) {
      state.direction = key;
      state.highlightId = null;
      syncTabs();
      if (focus) tabEls[key].focus();
      load();
    }

    function setStatus(text) { statusEl.textContent = text || ''; }

    function setBadge(n) {
      n = Math.max(0, Math.floor(Number(n)) || 0);

      if (typeof options.onBadge === 'function') options.onBadge(n);
    }

    function showMessage(panel, text, isError, retry) {
      clear(panel._content);
      panel._pager.hidden = true;
      state.countdowns = [];
      var box = el('div', isError ? 'collab-error' : 'collab-empty');
      box.appendChild(el('p', null, text));
      if (retry) box.appendChild(btn('Try again', 'btn', retry));
      panel._content.appendChild(box);
    }

    /* ----- countdown ----- */

    function tick() {
      if (state.destroyed) return;
      if (!container.isConnected) { destroy(); return; }
      var expired = false;
      state.countdowns.forEach(function (c) {
        if (c.left > 0) c.left -= 1;
        c.node.textContent = 'Time left: ' + fmtCountdown(c.left);
        if (c.left <= 0) expired = true;
      });
      if (expired && !state.reloadedAtZero) {
        state.reloadedAtZero = true;
        load();
      }
    }

    function startTimer() {
      if (state.timer) return;
      state.timer = setInterval(tick, 1000);
    }

    /* ----- data ----- */

    function fetchPage(direction, limit, offset) {
      return Api.get('collabs', { action: 'list', direction: direction, limit: limit, offset: offset });
    }

    function load() {
      if (state.destroyed) return;
      var key = state.direction;
      var panel = panelEls[key];
      var seq = ++state.seq;
      state.reloadedAtZero = false;
      setStatus('');
      showMessage(panel, 'Loading\u2026', false);

      var target = state.highlightId;
      var p;
      if (target && key === 'incoming') {
        p = findTarget(target);
      } else {
        p = fetchPage(key, PAGE_SIZE, (state.pages[key] - 1) * PAGE_SIZE).then(function (data) {
          return { data: data, found: null };
        });
      }
      p.then(function (res) {
        if (seq !== state.seq || state.destroyed) return;
        var data = res.data;
        if (target && key === 'incoming') {
          if (res.found) {
            state.pages.incoming = res.page;
          } else {
            state.highlightId = null;
            target = null;
            setStatus(NOT_YOURS);
          }
        }
        render(key, panel, data, target);
      }).catch(function (e) {
        if (seq !== state.seq || state.destroyed) return;
        showMessage(panel, (e && e.message) || 'Could not load collab requests.', true, load);
      });
    }

    /** Page through the incoming list until the target request is found; returns its page. */
    function findTarget(id) {
      var first = null;
      function step(page) {
        return fetchPage('incoming', PAGE_SIZE, (page - 1) * PAGE_SIZE).then(function (data) {
          if (page === 1) first = data;
          var items = data && Array.isArray(data.items) ? data.items : [];
          for (var i = 0; i < items.length; i++) {
            if (items[i].id === id) return { data: data, found: true, page: page };
          }
          var total = Math.max(0, Number(data && data.total) || 0);
          if (page * PAGE_SIZE >= total || page >= SCAN_MAX_PAGES) {
            return { data: first, found: false, page: 1 };
          }
          return step(page + 1);
        });
      }
      return step(1);
    }

    function render(key, panel, data, target) {
      var incoming = key === 'incoming';
      var items = data && Array.isArray(data.items) ? data.items : [];
      var total = Math.max(0, Math.floor(Number(data && data.total)) || 0);
      var pageCount = Math.max(1, Math.ceil(total / PAGE_SIZE));
      if (incoming) setBadge(data && data.pending_incoming);

      if (!items.length && total > 0 && state.pages[key] > pageCount) {
        state.pages[key] = pageCount;
        load();
        return;
      }
      state.countdowns = [];
      if (!items.length) {
        showMessage(panel, incoming ? 'No one has asked to collaborate on your explainers yet.'
          : 'You have not requested any collaborations yet.', false);
        return;
      }

      clear(panel._content);
      var list = el('ul', 'collab-list');
      items.forEach(function (item) { list.appendChild(renderItem(item, incoming)); });
      panel._content.appendChild(list);
      startTimer();

      if (target) highlight(panel, target);

      Cards.renderPager(panel._pager, {
        page: state.pages[key],
        pages: pageCount,
        onPage: function (pg) {
          state.pages[key] = pg;
          state.highlightId = null;
          load();
          tabEls[key].focus();
        }
      });
    }

    function highlight(panel, id) {
      var node = panel._content.querySelector('[data-collab-id="' + String(Number(id)) + '"]');
      if (!node) return;
      var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      requestAnimationFrame(function () {
        node.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
        node.classList.add('collab-highlight');
        var first = node.querySelector('button');
        if (first) first.focus({ preventScroll: true });
        setTimeout(function () { node.classList.remove('collab-highlight'); }, HIGHLIGHT_MS);
      });
      state.highlightId = null;
    }

    /* ----- items ----- */

    function renderItem(item, incoming) {
      var li = el('li', 'collab-item collab-item-' + String(item.status).replace(/[^a-z]/g, ''));
      li.setAttribute('data-collab-id', String(item.id));

      var head = el('div', 'collab-item-head');
      head.appendChild(el('span', 'collab-item-title', item.explainer_title));
      head.appendChild(el('span', 'collab-status-label', statusText(item, incoming)));
      li.appendChild(head);

      li.appendChild(el('p', 'collab-item-who',
        (incoming ? 'Requested by @' : 'Creator: @') + item.username));
      li.appendChild(el('p', 'collab-item-text', item.proposal_text));

      var note = el('p', 'collab-item-note');
      note.setAttribute('role', 'status');

      if (item.status === 'pending') {
        var cd = el('p', 'collab-countdown', 'Time left: ' + fmtCountdown(item.seconds_left));
        li.appendChild(cd);
        state.countdowns.push({ node: cd, left: Math.max(0, Number(item.seconds_left) || 0) });
      }

      if (incoming && item.status === 'pending') {
        var canAfford = item.can_afford !== false;
        if (!canAfford) li.appendChild(el('p', 'collab-item-warning', NEEDS_CREDITS));
        var actions = el('div', 'collab-actions');
        var accept = btn('Accept (50:50)', 'btn btn-primary collab-accept', function () {
          confirmDialog('Accept collab', ACCEPT_CONFIRM, 'Accept (50:50)', false, function () {
            doAccept(item, accept, decline, note);
          });
        });
        var decline = btn('Decline', 'btn collab-decline', function () {
          confirmDialog('Decline collab', DECLINE_CONFIRM, 'Decline', true, function () {
            doDecline(item, accept, decline, note);
          });
        });
        accept.disabled = !canAfford;
        actions.appendChild(accept);
        actions.appendChild(decline);
        li.appendChild(actions);
      }

      if (item.status === 'completed' && window.Player && typeof window.Player.open === 'function') {
        var link = btn('View the new version', 'collab-link', function (ev) {
          window.Player.open(item.explainer_id, ev.currentTarget);
        });
        li.appendChild(link);
      }
      if (incoming && item.status === 'accepted' && item.draft_explainer_id) {
        li.appendChild(el('p', 'collab-item-note', 'Finish the v2 draft in the Drafts tab.'));
      }

      li.appendChild(note);
      return li;
    }

    function withLoader(message, run) {
      if (typeof window.showLoader === 'function') window.showLoader(message);
      return run().then(function (r) {
        if (typeof window.hideLoader === 'function') window.hideLoader();
        return r;
      }, function (e) {
        if (typeof window.hideLoader === 'function') window.hideLoader();
        throw e;
      });
    }

    function doAccept(item, acceptBtn, declineBtn, note) {
      acceptBtn.disabled = true;
      declineBtn.disabled = true;
      note.textContent = '';
      withLoader('Building the new version\u2026', function () {
        return Api.post('collabs', { action: 'accept' }, { id: item.id });
      }).then(function (data) {
        refreshAuth();
        if (typeof options.onChanged === 'function') options.onChanged();
        if (typeof options.onAccept === 'function') options.onAccept(data);
        if (!state.destroyed) load();
      }).catch(function (e) {
        if (state.destroyed) return;
        note.textContent = (e && e.message) || 'Could not accept this request.';
        // The state may have changed (expired, or credits spent): reload on a conflict, else allow a retry.
        if (e && e.status === 409) {
          load();
          return;
        }
        acceptBtn.disabled = item.can_afford === false;
        declineBtn.disabled = false;
      });
    }

    function doDecline(item, acceptBtn, declineBtn, note) {
      acceptBtn.disabled = true;
      declineBtn.disabled = true;
      note.textContent = '';
      Api.post('collabs', { action: 'decline' }, { id: item.id }).then(function () {
        refreshAuth();
        if (typeof options.onChanged === 'function') options.onChanged();
        if (state.destroyed) return;
        setStatus('Request declined. The requester was refunded.');
        load();
      }).catch(function (e) {
        if (state.destroyed) return;
        note.textContent = (e && e.message) || 'Could not decline this request.';
        if (e && e.status === 409) {
          load();
          return;
        }
        acceptBtn.disabled = item.can_afford === false;
        declineBtn.disabled = false;
      });
    }

    function destroy() {
      if (state.destroyed) return;
      state.destroyed = true;
      state.seq++;
      if (state.timer) clearInterval(state.timer);
      state.timer = null;
      state.countdowns = [];
      if (typeof window.hideLoader === 'function') window.hideLoader();
    }

    syncTabs();
    load();
    return { reload: load, destroy: destroy };
  }

  window.Collab = { openRequestForm: openRequestForm, renderPanel: renderPanel };
})();
