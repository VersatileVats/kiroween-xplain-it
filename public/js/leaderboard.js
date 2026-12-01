/* Leaderboard modal. Exposes window.Leaderboard.open(optionalTab).
 * Three tabs (contributors, ghosts, puzzles), each lazy-loaded once from
 * GET api/ghost-quest.php?action=leaderboard&board=... and rendered with textContent only.
 * Styles (.lb-*) live in css/styles.css. */
(function () {
  'use strict';

  var BOARDS = {
    contributors: {
      label: 'Top Contributors',
      empty: 'No contributors yet. Publish an explainer to get on the board.',
      cols: [
        ['Rank', 'rank'], ['Username', 'username'], ['Explainers', 'explainers'],
        ['Collabs', 'collabs'], ['Total Points', 'points']
      ]
    },
    ghosts: {
      label: 'Top Ghost Busters',
      empty: 'No ghost busting runs yet. Be the first to bust some ghosts.',
      cols: [
        ['Rank', 'rank'], ['Username', 'username'], ['Best Score', 'best_score'],
        ['Ghosts Busted', 'ghosts_busted'], ['When', 'date']
      ]
    },
    puzzles: {
      label: 'Top Puzzlers Today',
      empty: 'No puzzle wins today yet. Finish a Puzzled Pixels round to get on the board.',
      cols: [
        ['Rank', 'rank'], ['Username', 'username'], ['Best Score', 'best_score']
      ]
    }
  };
  var ORDER = ['contributors', 'ghosts', 'puzzles'];
  var current = null;

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  var shortFmt = null;
  var fullFmt = null;
  var compactFmt = null;
  var zoneName = '';
  try {
    compactFmt = new Intl.DateTimeFormat(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
  } catch (e) { compactFmt = null; }
  try {
    shortFmt = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
  } catch (e) { shortFmt = null; }
  try {
    fullFmt = new Intl.DateTimeFormat(undefined, { dateStyle: 'full', timeStyle: 'long' });
  } catch (e) {
    try {
      fullFmt = new Intl.DateTimeFormat(undefined, {
        weekday: 'long', year: 'numeric', month: 'long', day: 'numeric',
        hour: 'numeric', minute: '2-digit', second: '2-digit', timeZoneName: 'short'
      });
    } catch (e2) { fullFmt = null; }
  }
  try {
    var zf = fullFmt || shortFmt;
    zoneName = (zf && zf.resolvedOptions().timeZone) || '';
  } catch (e) { zoneName = ''; }

  // Returns { text, title } for a ghost row's When cell, or null to use the 'date' string.
  function whenParts(row) {
    var u = row.ended_at_unix;
    if (u === null || u === undefined || u === '' || !shortFmt) return null;
    var n = Number(u);
    if (!isFinite(n)) return null;
    var d = new Date(n * 1000);
    if (isNaN(d.getTime())) return null;
    var title = '';
    if (fullFmt) {
      try {
        title = fullFmt.format(d);
        if (zoneName) title += ' (' + zoneName + ')';
      } catch (e) { title = ''; }
    }
    var text = shortFmt.format(d);
    // Phones: drop the year so the When column stays on one short line (full date stays in the tooltip).
    if (compactFmt && window.matchMedia && window.matchMedia('(max-width: 560px)').matches) {
      try { text = compactFmt.format(d); } catch (e) { /* keep the medium format */ }
    }
    var res = { text: text };
    if (title) res.title = title;
    return res;
  }

  function buildRow(board, row, isMe) {
    var tr = el('tr', 'lb-row' + (isMe ? ' lb-row-me' : ''));
    if (isMe) tr.setAttribute('aria-current', 'true');
    BOARDS[board].cols.forEach(function (c) {
      var v = row[c[1]];
      var td = el('td', 'lb-cell lb-cell-' + c[1], v === null || v === undefined ? '' : String(v));
      if (board === 'ghosts' && c[1] === 'date') {
        var w = whenParts(row);
        if (w) {
          td.textContent = w.text;
          if (w.title) td.title = w.title;
        }
      }
      tr.appendChild(td);
    });
    return tr;
  }

  function renderTable(board, data) {
    var rows = Array.isArray(data && data.rows) ? data.rows : [];
    var wrap = el('div', 'lb-board');
    if (rows.length === 0) {
      wrap.appendChild(el('p', 'lb-empty', BOARDS[board].empty));
      return wrap;
    }
    var scroll = el('div', 'lb-table-wrap');
    var table = el('table', 'lb-table');
    var thead = el('thead');
    var hr = el('tr');
    BOARDS[board].cols.forEach(function (c) {
      var th = el('th', 'lb-th', c[0]);
      th.scope = 'col';
      hr.appendChild(th);
    });
    thead.appendChild(hr);
    table.appendChild(thead);
    var tbody = el('tbody');
    rows.forEach(function (r) { tbody.appendChild(buildRow(board, r, !!r.is_me)); });
    if (data.me && typeof data.me === 'object') {
      var sep = el('tr', 'lb-row-sep');
      var td = el('td', 'lb-cell lb-sep-cell', '\u2026');
      td.colSpan = BOARDS[board].cols.length;
      td.setAttribute('aria-hidden', 'true');
      sep.appendChild(td);
      tbody.appendChild(sep);
      tbody.appendChild(buildRow(board, data.me, true));
    }
    table.appendChild(tbody);
    scroll.appendChild(table);
    wrap.appendChild(scroll);
    return wrap;
  }

  function open(optionalTab) {
    if (window.GhostBusters && typeof window.GhostBusters.isActive === 'function' && window.GhostBusters.isActive()) return;
    if (current) {
      if (ORDER.indexOf(optionalTab) !== -1) current.select(optionalTab, true);
      return;
    }

    var modal = window.Modal.open({
      title: 'Leaderboard',
      className: 'lb-modal',
      onClose: function () { current = null; }
    });
    var body = modal.body;
    body.classList.add('lb-body');

    var tablist = el('div', 'lb-tabs');
    tablist.setAttribute('role', 'tablist');
    tablist.setAttribute('aria-label', 'Leaderboards');
    var tabs = {};
    var panels = {};
    var state = {}; // board -> 'loading' | 'done'
    var active = null;

    ORDER.forEach(function (b) {
      var tab = el('button', 'lb-tab', BOARDS[b].label);
      tab.type = 'button';
      tab.id = 'lb-tab-' + b;
      tab.setAttribute('role', 'tab');
      tab.setAttribute('aria-controls', 'lb-panel-' + b);
      tab.setAttribute('aria-selected', 'false');
      tab.tabIndex = -1;
      tab.addEventListener('click', function () { select(b, false); });
      tab.addEventListener('keydown', function (ev) {
        var i = ORDER.indexOf(b);
        var n = -1;
        if (ev.key === 'ArrowRight') n = (i + 1) % ORDER.length;
        else if (ev.key === 'ArrowLeft') n = (i + ORDER.length - 1) % ORDER.length;
        else if (ev.key === 'Home') n = 0;
        else if (ev.key === 'End') n = ORDER.length - 1;
        if (n === -1) return;
        ev.preventDefault();
        select(ORDER[n], true);
      });
      tabs[b] = tab;
      tablist.appendChild(tab);

      var panel = el('div', 'lb-panel');
      panel.id = 'lb-panel-' + b;
      panel.setAttribute('role', 'tabpanel');
      panel.setAttribute('aria-labelledby', tab.id);
      panel.hidden = true;
      panels[b] = panel;
    });

    body.appendChild(tablist);
    ORDER.forEach(function (b) { body.appendChild(panels[b]); });
    body.appendChild(el('p', 'lb-note',
      'Rankings are recognition only. They pay no credits.'));

    function load(b) {
      if (state[b] === 'loading' || state[b] === 'done') return;
      state[b] = 'loading';
      var panel = panels[b];
      panel.textContent = '';
      var loading = el('p', 'lb-loading', 'Loading\u2026');
      loading.setAttribute('role', 'status');
      panel.appendChild(loading);
      panel.setAttribute('aria-busy', 'true');
      window.Api.get('ghost-quest', { action: 'leaderboard', board: b }).then(function (data) {
        state[b] = 'done';
        panel.removeAttribute('aria-busy');
        panel.textContent = '';
        panel.appendChild(renderTable(b, data));
      }, function (err) {
        state[b] = null;
        panel.removeAttribute('aria-busy');
        panel.textContent = '';
        var box = el('div', 'lb-error');
        var msg = el('p', 'lb-error-text', err && err.message ? err.message : 'Could not load the leaderboard.');
        msg.setAttribute('role', 'alert');
        var retry = el('button', 'lb-retry', 'Retry');
        retry.type = 'button';
        retry.addEventListener('click', function () { load(b); });
        box.appendChild(msg);
        box.appendChild(retry);
        panel.appendChild(box);
      });
    }

    function select(b, focus) {
      active = b;
      ORDER.forEach(function (k) {
        var on = k === b;
        tabs[k].setAttribute('aria-selected', on ? 'true' : 'false');
        tabs[k].tabIndex = on ? 0 : -1;
        tabs[k].classList.toggle('is-active', on);
        panels[k].hidden = !on;
      });
      if (focus) tabs[b].focus();
      load(b);
    }

    current = { select: select };
    select(ORDER.indexOf(optionalTab) !== -1 ? optionalTab : 'contributors', false);
  }

  window.Leaderboard = { open: open };
})();
