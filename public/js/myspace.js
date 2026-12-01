/* My Space view (Created by Me, Collaborated, Drafts). Global MySpace.
 * Depends on Api, Auth, Cards, Modal, Player and Studio. All API text is set via textContent. */
(function () {
  'use strict';

  var PAGE_SIZE = 6;
  var HASH = '#my-space';
  var TABS = [
    { key: 'created', label: 'Created by Me' },
    { key: 'collaborated', label: 'Collaborated' },
    { key: 'drafts', label: 'Drafts' },
    { key: 'collab', label: 'Collab Requests' }
  ];
  var LENS_LABELS = { eli12: 'Simple', visual_analogy: 'Analogy', technical_deep_dive: 'Deep Dive' };
  var COLLAB_EMPTY = 'No collaborations yet. When a collab you requested or accepted is published, it appears here.';
  var COLLAB_MISSING = 'Collab requests are not available right now.';

  var DELETE_TEXT = 'Delete this draft? The 20 credits you spent will not be refunded.';

  var section = null;
  var tabEls = {};
  var panelEls = {};
  var statusEl = null;
  var shown = false;
  var activeTab = 'created';
  var pages = { created: 1, collaborated: 1, drafts: 1 };
  var loadSeq = 0;
  var collabHandle = null;   // {reload, destroy} of the mounted Collab panel
  var badgeEl = null;        // collab-badge inside the Collab Requests tab
  var deepLinkDone = false;  // ?collab=<id> opens the Collab Requests tab once
  var hidden = [];
  /* Explainer to scroll to and highlight after the next load: {id, tab, remaining: tabs still to try}. */
  var pendingFocus = null;
  var focusHome = null;   // tab the ledger link pointed at
  var pendingGone = false; // show the "no longer in My Space" note after the next load
  var FOCUS_MS = 2600;
  var FOCUS_GONE = 'That explainer is no longer in My Space. It may have been deleted.';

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

  function ensureSection() {
    if (section) return section;
    section = document.getElementById('my-space');
    if (!section) {
      section = document.createElement('section');
      section.id = 'my-space';
      section.className = 'my-space';
      var main = document.querySelector('main') || document.body;
      main.appendChild(section);
    }
    section.hidden = true;
    build();
    return section;
  }

  /* ---------- structure ---------- */

  function build() {
    clear(section);
    section.setAttribute('aria-labelledby', 'my-space-title');

    var head = el('div', 'my-space-head');
    var back = btn('\u2190 Back to catalog', 'btn my-space-back', function () { leave(); });
    head.appendChild(back);
    var title = el('h2', 'my-space-title', 'My Space');
    title.id = 'my-space-title';
    head.appendChild(title);
    section.appendChild(head);

    var list = el('div', 'my-space-tabs');
    list.setAttribute('role', 'tablist');
    list.setAttribute('aria-label', 'My Space');
    TABS.forEach(function (t) {
      var tab = el('button', 'my-space-tab', t.label);
      tab.type = 'button';
      tab.id = 'my-space-tab-' + t.key;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', 'my-space-panel-' + t.key);
      tab.addEventListener('click', function () { selectTab(t.key, false); });
      tab.addEventListener('keydown', onTabKey);
      if (t.key === 'collab') {
        badgeEl = el('span', 'collab-badge');
        badgeEl.hidden = true;
        tab.appendChild(document.createTextNode(' '));
        tab.appendChild(badgeEl);
      }
      tabEls[t.key] = tab;
      list.appendChild(tab);
    });
    section.appendChild(list);

    statusEl = el('p', 'my-space-status');
    statusEl.setAttribute('role', 'status');
    statusEl.setAttribute('aria-live', 'polite');
    section.appendChild(statusEl);

    TABS.forEach(function (t) {
      var panel = el('div', 'my-space-panel');
      panel.id = 'my-space-panel-' + t.key;
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', 'my-space-tab-' + t.key);
      panel.tabIndex = 0;
      var content = el('div', 'my-space-content');
      var pager = el('div', 'my-space-pager');
      pager.hidden = true;
      panel.appendChild(content);
      panel.appendChild(pager);
      panel._content = content;
      panel._pager = pager;
      panelEls[t.key] = panel;
      section.appendChild(panel);
    });
    syncTabs();
  }

  function syncTabs() {
    TABS.forEach(function (t) {
      var on = t.key === activeTab;
      tabEls[t.key].setAttribute('aria-selected', on ? 'true' : 'false');
      tabEls[t.key].tabIndex = on ? 0 : -1;
      tabEls[t.key].classList.toggle('is-active', on);
      panelEls[t.key].hidden = !on;
    });
  }

  function onTabKey(ev) {
    var idx = -1;
    TABS.forEach(function (t, i) { if (t.key === activeTab) idx = i; });
    var next = -1;
    if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') next = (idx + 1) % TABS.length;
    else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') next = (idx + TABS.length - 1) % TABS.length;
    else if (ev.key === 'Home') next = 0;
    else if (ev.key === 'End') next = TABS.length - 1;
    if (next === -1) return;
    ev.preventDefault();
    selectTab(TABS[next].key, true);
  }

  function selectTab(key, focus) {
    pendingFocus = null;
    focusHome = null;
    pendingGone = false;
    if (key !== 'collab') destroyCollab();
    activeTab = key;
    syncTabs();
    if (focus) tabEls[key].focus();
    load();
  }

  /* ---------- data ---------- */

  function setStatus(text) {
    if (statusEl) statusEl.textContent = text || '';
  }

  function showMessage(panel, text, isError, retry) {
    clear(panel._content);
    panel._pager.hidden = true;
    var box = el('div', isError ? 'my-space-error' : 'my-space-empty');
    box.appendChild(el('p', null, text));
    if (retry) box.appendChild(btn('Try again', 'btn', retry));
    panel._content.appendChild(box);
  }

  function load() {
    if (!shown) return;
    var key = activeTab;
    var panel = panelEls[key];
    var seq = ++loadSeq;
    setStatus('');

    if (key === 'collab') { loadCollab(panel); return; }


    showMessage(panel, 'Loading\u2026', false);
    var offset = (pages[key] - 1) * PAGE_SIZE;
    var params = { action: 'my_space', tab: key, limit: PAGE_SIZE, offset: offset };
    var target = pendingFocus && pendingFocus.tab === key ? pendingFocus : null;
    if (target) params.focus = target.id;
    Api.get('explainers', params).then(function (data) {
      if (seq !== loadSeq || !shown) return;
      var focusGone = false;
      if (target) {
        var found = data ? data.focus_found : undefined;
        if (found === true) {
          // The server moved the offset to the page that holds the target.
          pages[key] = Math.floor((Math.max(0, Number(data.offset) || 0)) / PAGE_SIZE) + 1;
        } else if (found === false && target.remaining.length) {
          // Not in this tab: try the next My Space tab (Drafts, Created by Me, Collaborated), each once.
          target.tab = target.remaining.shift();
          activeTab = target.tab;
          pages[activeTab] = 1;
          syncTabs();
          load();
          return;
        } else if (found === false) {
          // In neither tab: go back to the tab the ledger pointed at and say so.
          pendingFocus = null;
          target = null;
          focusGone = true;
          if (focusHome && focusHome !== key) {
            activeTab = focusHome;
            focusHome = null;
            syncTabs();
            pendingGone = true;
            load();
            return;
          }
        }
        // found === undefined (no focus support on the server): stay on the ledger's tab and
        // highlight the card if it is on this page.
      }
      if (pendingGone) {
        pendingGone = false;
        focusGone = true;
      }
      var items = data && Array.isArray(data.items) ? data.items : [];
      var total = Math.max(0, Math.floor(Number(data && data.total)) || 0);
      var pageCount = Math.max(1, Math.ceil(total / PAGE_SIZE));
      if (!items.length && total > 0 && pages[key] > pageCount) {
        pages[key] = pageCount;
        load();
        return;
      }
      if (!items.length) {
        showMessage(panel, key === 'collaborated' ? COLLAB_EMPTY : key === 'drafts' ? 'No drafts. Generated explainers you have not published appear here.'
          : 'You have not published any explainers yet.', false);
        if (focusGone) setStatus(FOCUS_GONE);
        return;
      }
      if (key === 'created') renderCreated(panel, items);
      else if (key === 'collaborated') renderCollaborated(panel, items);
      else renderDrafts(panel, items);
      if (focusGone) setStatus(FOCUS_GONE);
      if (target) {
        pendingFocus = null;
        highlight(panel, target.id);
      }
      Cards.renderPager(panel._pager, {
        page: pages[key],
        pages: pageCount,
        onPage: function (p) {
          pages[key] = p;
          load();
          tabEls[key].focus();
        }
      });
    }).catch(function (e) {
      if (seq !== loadSeq || !shown) return;
      pendingFocus = null;
      if (e && e.status === 401) {
        leaveForGuest();
        return;
      }
      showMessage(panel, (e && e.message) || 'Could not load this list.', true, load);
    });
  }

  /* ---------- Collab Requests ---------- */

  function destroyCollab() {
    if (collabHandle && typeof collabHandle.destroy === 'function') collabHandle.destroy();
    collabHandle = null;
  }

  var pendingCount = 0;      // incoming collab requests waiting for the member's answer
  var pendingTimer = null;

  /** Show or hide the dot on the header "My Space" link. */
  function applyDot() {
    var link = document.querySelector('.auth-myspace');
    if (!link) return;
    var dot = link.querySelector('.myspace-dot');
    if (pendingCount > 0) {
      if (!dot) {
        dot = el('span', 'myspace-dot');
        dot.setAttribute('aria-hidden', 'true');
        link.appendChild(dot);
      }
      link.setAttribute('aria-label', 'My Space, ' + pendingCount + ' pending collab request' + (pendingCount === 1 ? '' : 's'));
    } else {
      if (dot) dot.parentNode.removeChild(dot);
      link.removeAttribute('aria-label');
    }
  }

  function setPending(n) {
    pendingCount = Math.max(0, Math.floor(Number(n)) || 0);
    applyDot();
  }

  /** Fetch the pending count for the dot, even while My Space is closed. */
  function fetchPending() {
    Api.get('collabs', { action: 'list', direction: 'incoming', limit: 1, offset: 0 }).then(function (data) {
      if (data) setPending(data.pending_incoming);
      if (shown && data) setBadge(data.pending_incoming);
    }).catch(function () { /* the dot stays as it was */ });
  }

  function startPendingPoll() {
    if (pendingTimer) return;
    pendingTimer = setInterval(function () {
      if (!document.hidden) fetchPending();
    }, 60000);
  }

  function stopPendingPoll() {
    if (pendingTimer) { clearInterval(pendingTimer); pendingTimer = null; }
  }

  function setBadge(n) {
    setPending(n);
    if (!badgeEl) return;
    n = Math.max(0, Math.floor(Number(n)) || 0);
    badgeEl.textContent = n > 0 ? String(n) : '';
    badgeEl.hidden = n <= 0;
    if (n > 0) badgeEl.setAttribute('aria-label', n + ' pending');
    else badgeEl.removeAttribute('aria-label');
  }

  /** Hands the accept response to the accept flow in generator.js (window.CollabAccept). */
  function onCollabAccepted(data) {
    if (window.CollabAccept && typeof window.CollabAccept.handle === 'function') window.CollabAccept.handle(data);
  }

  function onCollabChanged() {
    if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
    if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
  }

  function loadCollab(panel) {
    destroyCollab();
    clear(panel._content);
    panel._pager.hidden = true;
    if (!window.Collab || typeof window.Collab.renderPanel !== 'function') {
      showMessage(panel, COLLAB_MISSING, true);
      return;
    }
    collabHandle = window.Collab.renderPanel(panel._content, {
      onAccept: onCollabAccepted,
      onChanged: onCollabChanged,
      onBadge: setBadge
    });
  }



  /** Fill the badge before the Collab Requests tab is opened. */
  function refreshBadge() {
    Api.get('collabs', { action: 'list', direction: 'incoming', limit: 1, offset: 0 }).then(function (data) {
      if (shown && data) setBadge(data.pending_incoming);
    }).catch(function () { /* the badge stays as it was */ });
  }

  /* ---------- Ledger focus ---------- */

  /** Scroll the explainer's card or draft row into view and highlight it for a few seconds. */
  function highlight(panel, id) {
    var holder = panel._content.querySelector('[data-explainer-id="' + String(Number(id)) + '"]');
    if (!holder) return;
    // Outline the card itself, not the badge row under it.
    var node = holder.querySelector('.card') || holder;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    // Wait one frame so the new list has its final layout before scrolling.
    requestAnimationFrame(function () {
      node.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
      node.classList.remove('is-focus-target');
      void node.offsetWidth; // restart the animation when the same node is targeted again
      node.classList.add('is-focus-target');
      var first = node.querySelector('button');
      if (first) first.focus({ preventScroll: true });
      clearTimeout(node._focusTimer);
      node._focusTimer = setTimeout(function () { node.classList.remove('is-focus-target'); }, FOCUS_MS);
    });
  }

  /** Open My Space on the tab and page holding explainer `id` and highlight it. Status picks the first tab to try. */
  function focus(id, status) {
    var n = Math.floor(Number(id));
    if (!(n > 0)) return;
    var user = window.Auth && window.Auth.current ? window.Auth.current() : null;
    if (!user) return;
    ensureSection();
    var first = status === 'draft' ? 'drafts' : status === 'collaborated' ? 'collaborated' : 'created';
    var rest = ['drafts', 'created', 'collaborated'].filter(function (k) { return k !== first; });
    pendingFocus = { id: n, tab: first, remaining: rest };
    focusHome = pendingFocus.tab;
    pendingGone = false;
    if (location.hash !== HASH) {
      if (history.pushState) {
        history.pushState(null, '', HASH);
        // pushState fires no hashchange: tell views.js the catalog is now covered.
        if (window.Views && typeof window.Views.sync === 'function') window.Views.sync();
      } else {
        location.hash = HASH; // hashchange runs enter()
        return;
      }
    }
    enter();
  }

  /* ---------- Studio ---------- */

  function onStudioDone() {
    if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
    if (shown) load();
    if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
  }

  function openStudio(id, trigger) {
    if (trigger) trigger.disabled = true;
    setStatus('Opening\u2026');
    Api.get('explainers', { action: 'draft', id: id }).then(function (data) {
      setStatus('');
      if (trigger) trigger.disabled = false;
      var user = window.Auth && window.Auth.current ? window.Auth.current() : null;
      if (!window.Studio || typeof window.Studio.open !== 'function') {
        setStatus('The studio is not available.');
        return;
      }
      window.Studio.open(data.draft, user ? user.balance : 0, {
        onPublished: onStudioDone,
        onChanged: onStudioDone
      });
    }).catch(function (e) {
      if (trigger) trigger.disabled = false;
      setStatus((e && e.message) || 'Could not open this explainer.');
    });
  }

  /* ---------- Collaborated ---------- */

  function renderCollaborated(panel, items) {
    clear(panel._content);
    var grid = Cards.renderGrid(panel._content, items, {
      onOpen: function (item, b) { window.Player.open(item.id, b); },
      renderActions: function (item) {
        var row = el('div', 'card-actions');
        var v = Math.floor(Number(item.collab_version)) || 0;
        var label = item.is_creator
          ? (v > 0 ? 'v' + v : 'New version') + ' \u00b7 with ' + String(item.collaborator_username || '')
          : (v > 0 ? 'Your v' + v : 'Your version') + ' \u00b7 by ' + String(item.creator_username || '');
        row.appendChild(el('span', 'badge collab-version-label', label));
        return row;
      }
    });
    Array.prototype.forEach.call(grid.children, function (wrap, i) {
      if (items[i]) wrap.setAttribute('data-explainer-id', String(items[i].id));
    });
  }

  /* ---------- Created ---------- */

  function renderCreated(panel, items) {
    clear(panel._content);
    var grid = Cards.renderGrid(panel._content, items, {
      onOpen: function (item, b) { window.Player.open(item.id, b); },
      renderActions: function (item) {
        if (item.has_video) return null;
        var row = el('div', 'card-actions');
        row.appendChild(btn('Add video', 'btn card-action', function (ev) { openStudio(item.id, ev.currentTarget); }));
        return row;
      }
    });
    // Cards are built in item order; tag each one so ledger links can find it.
    Array.prototype.forEach.call(grid.children, function (wrap, i) {
      if (items[i]) wrap.setAttribute('data-explainer-id', String(items[i].id));
    });
  }

  /* ---------- Drafts ---------- */

  function videoStatus(item) {
    if (item.has_video) return 'Video ready';
    if (item.has_scenes) return 'Video not rendered';
    return 'Text only';
  }

  function fmtDate(s) {
    if (!s) return '';
    var d = new Date(String(s).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(String(s)) ? '' : 'Z'));
    return isNaN(d.getTime()) ? String(s) : d.toLocaleDateString();
  }

  function renderDrafts(panel, items) {
    clear(panel._content);
    var list = el('ul', 'draft-list');
    items.forEach(function (item) { list.appendChild(draftRow(item)); });
    panel._content.appendChild(list);
  }

  function draftRow(item) {
    var li = el('li', 'draft-row');
    li.setAttribute('data-explainer-id', String(item.id));
    var info = el('div', 'draft-info');
    info.appendChild(el('span', 'draft-title', item.title));
    var meta = el('span', 'draft-meta');
    meta.appendChild(el('span', 'badge badge-lens',
      Object.prototype.hasOwnProperty.call(LENS_LABELS, item.lens) ? LENS_LABELS[item.lens] : String(item.lens || '')));
    if (item.draft_kind === 'v2_draft') {
      meta.appendChild(el('span', 'badge badge-v2-draft', 'v2 draft'));
      if (item.requester_username) meta.appendChild(el('span', 'draft-requester', 'with ' + String(item.requester_username)));
    }
    meta.appendChild(el('span', 'draft-date', fmtDate(item.created_at)));
    meta.appendChild(el('span', 'draft-video', videoStatus(item)));
    info.appendChild(meta);
    var note = el('p', 'draft-note');
    note.setAttribute('role', 'status');
    info.appendChild(note);
    li.appendChild(info);

    var actions = el('div', 'draft-actions');
    var openBtn = btn('Open', 'btn draft-open', function (ev) { openStudio(item.id, ev.currentTarget); });
    if (item.draft_kind === 'v2_draft') {
      // A v2 draft belongs to a published explainer: it opens in the Studio, which publishes or removes it.
      var only = el('div', 'draft-actions');
      only.appendChild(openBtn);
      li.appendChild(only);
      return li;
    }
    var pubBtn = btn('Publish', 'btn btn-primary draft-publish', function (ev) {
      if (!item.has_video && item.has_scenes) {
        note.textContent = 'This draft needs its video rendered first. Opening the studio.';
        openStudio(item.id, ev.currentTarget);
        return;
      }
      publish(item, pubBtn, note);
    });
    var delBtn = btn('Delete', 'btn draft-delete', function (ev) { confirmDelete(item, li, ev.currentTarget, note); });
    actions.appendChild(openBtn);
    actions.appendChild(pubBtn);
    actions.appendChild(delBtn);
    li.appendChild(actions);
    return li;
  }

  function publish(item, button, note) {
    button.disabled = true;
    note.textContent = 'Publishing\u2026';
    Api.post('explainers', { action: 'publish' }, { id: item.id }).then(function () {
      if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
      if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
      if (shown) load();
    }).catch(function (e) {
      button.disabled = false;
      note.textContent = (e && e.message) || 'Could not publish this draft.';
    });
  }

  function confirmDelete(item, row, trigger, note) {
    var m = window.Modal.open({ title: 'Delete draft', className: 'modal-confirm' });
    m.body.appendChild(el('p', 'confirm-text', DELETE_TEXT));
    var err = el('p', 'confirm-error');
    err.setAttribute('role', 'alert');
    m.body.appendChild(err);
    var actions = el('div', 'confirm-actions');
    var cancel = btn('Cancel', 'btn', function () { m.close(); });
    var ok = btn('Delete', 'btn btn-danger', function () {
      ok.disabled = true;
      cancel.disabled = true;
      err.textContent = '';
      Api.post('explainers', { action: 'delete_draft' }, { id: item.id }).then(function () {
        m.close();
        if (row.parentNode) row.parentNode.removeChild(row);
        setStatus('Draft deleted.');
        // Reloads the ledger so the deleted draft's link disappears.
        if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
        var list = panelEls.drafts._content.querySelector('.draft-list');
        if (list && !list.children.length) load();
      }).catch(function (e) {
        ok.disabled = false;
        cancel.disabled = false;
        err.textContent = (e && e.message) || 'Could not delete this draft.';
      });
    });
    actions.appendChild(cancel);
    actions.appendChild(ok);
    m.body.appendChild(actions);
    cancel.focus();
  }

  /* ---------- view switching ---------- */

  function hideOthers() {
    hidden = [];
    ['.landing', '#catalog-view', '.workspace'].forEach(function (sel) {
      Array.prototype.forEach.call(document.querySelectorAll(sel), function (n) {
        hidden.push({ node: n, display: n.style.display });
        n.style.display = 'none';
      });
    });
  }

  function restoreOthers() {
    hidden.forEach(function (h) { h.node.style.display = h.display; });
    hidden = [];
  }

  function enter() {
    var user = window.Auth && window.Auth.current ? window.Auth.current() : null;
    if (!user) {
      if (window.Auth && window.Auth.loaded === false) return;
      leaveForGuest();
      return;
    }
    ensureSection();
    if (!shown) {
      shown = true;
      hideOthers();
      section.hidden = false;
      activeTab = 'created';
      pages = { created: 1, collaborated: 1, drafts: 1 };
      if (!deepLinkDone && /[?&]collab=\d+/.test(location.search || '')) {
        deepLinkDone = true;
        activeTab = 'collab';
      }
      syncTabs();
      refreshBadge();
    }
    if (pendingFocus) {
      activeTab = pendingFocus.tab;
      pages[activeTab] = 1;
      syncTabs();
    }
    load();
    window.scrollTo(0, 0);
  }

  function exit() {
    if (!shown) return;
    shown = false;
    pendingFocus = null;
    focusHome = null;
    pendingGone = false;
    loadSeq++;
    destroyCollab();
    if (section) section.hidden = true;
    restoreOthers();
  }

  function clearHash() {
    if (location.hash === HASH) {
      // "Back to catalog": land on the catalog view of the one-page app.
      if (history.replaceState) history.replaceState(null, '', location.pathname + location.search + '#catalog');
      else location.hash = '#catalog';
    }
    if (window.Views && typeof window.Views.sync === 'function') window.Views.sync();
  }

  function leave() {
    clearHash();
    exit();
  }

  function leaveForGuest() {
    leave();
    if (window.Auth && typeof window.Auth.openDialog === 'function') window.Auth.openDialog('login');
  }

  function route() {
    if (location.hash === HASH) enter();
    else exit();
  }

  var authReady = false;

  document.addEventListener('auth:changed', function (ev) {
    var user = ev && ev.detail ? ev.detail.user : null;
    var first = !authReady;
    authReady = true;
    if (user) {
      applyDot();
      fetchPending();
      startPendingPoll();
    } else {
      stopPendingPoll();
      pendingCount = 0;
    }
    if (!user) {
      // Logout while in My Space returns to the catalog; a first guest load on #my-space prompts sign in.
      if (shown) leave();
      else if (first && location.hash === HASH) leaveForGuest();
      return;
    }
    if (first && location.hash !== HASH && /[?&]collab=\d+/.test(location.search || '')) {
      // Email deep link: open My Space on the Collab Requests tab.
      if (history.replaceState) history.replaceState(null, '', location.pathname + location.search + HASH);
      else location.hash = HASH;
    }
    if (first && location.hash === HASH) enter();
  });

  window.addEventListener('hashchange', function () {
    // Wait for the session before judging a deep link.
    if (!authReady) return;
    route();
  });

  document.addEventListener('click', function (ev) {
    var a = ev.target.closest ? ev.target.closest('a[href="#my-space"]') : null;
    if (a && location.hash === HASH && authReady) {
      ev.preventDefault();
      enter();
    }
  });

  window.MySpace = { reload: load, focus: focus, applyDot: applyDot };
})();
