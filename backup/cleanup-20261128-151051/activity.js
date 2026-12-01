/*
 * My Space Activity tab. Lists the session user's activity events (newest first)
 * from collabs.php?action=activity, one plain sentence per event, with pagination.
 * An event linked to a visible explainer opens it in My Space, like ledger.js.
 * All API text is rendered via textContent. Exposes window.Activity.render(container).
 */
(function () {
  'use strict';

  var LIMIT = 20;

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function plural(n) {
    return Math.abs(n) === 1 ? ' credit' : ' credits';
  }

  /** Sentence builders keyed by event_type. `who` is the other member or "another member". */
  var SENTENCES = {
    explainer_generated: function (t) { return 'You generated a video explainer' + t.of + '.'; },
    explainer_published: function (t) { return 'You published ' + (t.title || 'an explainer') + '.'; },
    collab_requested: function (t) { return 'You asked ' + t.who + ' to collaborate on ' + t.name + '.'; },
    collab_received: function (t) { return t.who + ' asked to collaborate on ' + t.name + '.'; },
    collab_accepted: function (t) { return 'The collaboration on ' + t.name + ' with ' + t.who + ' was accepted.'; },
    collab_declined: function (t) { return 'The collaboration request on ' + t.name + ' with ' + t.who + ' was declined.'; },
    collab_expired: function (t) { return 'The collaboration request on ' + t.name + ' with ' + t.who + ' expired.'; },
    collab_completed: function (t) { return 'The collaboration on ' + t.name + ' with ' + t.who + ' was completed.'; },
    credits_frozen: function (t) { return t.amt + ' held for your collaboration request on ' + t.name + '.'; },
    credits_refunded: function (t) { return t.amt + ' returned to you for the collaboration request on ' + t.name + '.'; },
    credits_settled: function (t) { return t.amt + ' used for the collaboration on ' + t.name + '.'; }
  };

  function sentence(ev) {
    var title = ev.explainer_title ? String(ev.explainer_title) : '';
    var n = ev.amount === null || ev.amount === undefined ? null : Number(ev.amount);
    var parts = {
      title: title,
      name: title ? '\u201c' + title + '\u201d' : 'an explainer',
      of: title ? ': \u201c' + title + '\u201d' : '',
      who: ev.counterpart_username ? String(ev.counterpart_username) : 'another member',
      amt: n === null ? 'Credits' : Math.abs(n) + plural(n)
    };
    var type = String(ev.event_type || '');
    if (Object.prototype.hasOwnProperty.call(SENTENCES, type)) return SENTENCES[type](parts);
    // Generic fallback for event types this script does not know yet.
    var words = type.replace(/_/g, ' ');
    return 'Activity: ' + (words || 'event') + (title ? ' (' + title + ')' : '') + '.';
  }

  /** "28 Nov, 03:12" in the viewer's locale; the raw value when it cannot be parsed. */
  function formatWhen(s) {
    var raw = String(s || '');
    var d = new Date(raw.replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(raw) ? '' : 'Z'));
    if (isNaN(d.getTime())) return { short: raw, full: raw };
    return {
      short: d.toLocaleDateString(undefined, { day: 'numeric', month: 'short' }) + ', ' +
        d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }),
      full: d.toLocaleString()
    };
  }

  function openInMySpace(id) {
    if (window.LedgerDrawer) window.LedgerDrawer.close();
    if (window.MySpace && typeof window.MySpace.focus === 'function') window.MySpace.focus(id);
  }

  function item(ev) {
    var li = el('li', 'activity-item');
    var id = ev.explainer_id ? Number(ev.explainer_id) : 0;
    var text = sentence(ev);
    var body = el(id ? 'button' : 'div', 'activity-text' + (id ? ' is-link' : ''), text);
    if (id) {
      body.type = 'button';
      body.title = 'Show in My Space';
      body.addEventListener('click', function () { openInMySpace(id); });
    }
    li.appendChild(body);

    var meta = el('span', 'activity-meta');
    if (ev.amount !== null && ev.amount !== undefined && !isNaN(Number(ev.amount))) {
      meta.appendChild(el('span', 'activity-amount', (Number(ev.amount) > 0 ? '+' : '') + Number(ev.amount) + ' credits'));
    }
    var when = formatWhen(ev.created_at);
    var time = el('time', 'activity-when', when.short);
    time.dateTime = String(ev.created_at || '');
    time.title = when.full;
    meta.appendChild(time);
    li.appendChild(meta);
    return li;
  }

  function render(container) {
    if (!container) return;
    var seq = 0;
    var page = 1;

    container.textContent = '';
    var panel = el('div', 'activity-panel');
    var body = el('div', 'activity-body');
    var pager = el('div', 'activity-pager');
    panel.appendChild(body);
    panel.appendChild(pager);
    container.appendChild(panel);

    function message(text, cls) {
      body.textContent = '';
      body.appendChild(el('p', cls || 'activity-empty muted', text));
      pager.hidden = true;
    }

    async function load(p) {
      var mine = ++seq;
      page = p;
      message('Loading activity\u2026', 'muted');
      try {
        var data = await Api.get('collabs', { action: 'activity', limit: LIMIT, offset: (p - 1) * LIMIT });
        if (mine !== seq) return;
        var items = (data && data.items) || [];
        var total = Number(data && data.total) || 0;
        var pages = Math.max(1, Math.ceil(total / LIMIT));
        if (!items.length && p > 1 && total > 0) { load(pages); return; }
        if (!items.length) { message('No activity yet.'); return; }
        body.textContent = '';
        var list = el('ul', 'activity-list');
        items.forEach(function (ev) { list.appendChild(item(ev)); });
        body.appendChild(list);
        Cards.renderPager(pager, { page: page, pages: pages, onPage: load });
      } catch (e) {
        if (mine !== seq) return;
        message(e.message, 'notice error');
      }
    }

    load(1);
  }

  window.Activity = { render: render };
})();
