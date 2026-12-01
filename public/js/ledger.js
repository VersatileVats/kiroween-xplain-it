/*
 * Credits & activity widget. Shows one timeline (newest first) of the active user's ledger
 * entries from credits.php?action=ledger, merged with the collab and publish events that do not
 * change a balance (from collabs.php?action=activity). Reloads on `auth:changed`.
 * An entry linked to one of the user's explainers is a button that opens it in My Space.
 * All API text is rendered via textContent.
 */
(function () {
  'use strict';

  var LIMIT = 20;
  var panel = document.getElementById('ledger-panel');
  if (!panel) return;

  var requestSeq = 0;

  var TYPE_LABELS = {
    explainer_generation: 'Video generated',
    welcome_grant: 'Welcome credits',
    seed_grant: 'Starter credits',
    adjustment: 'Adjustment',
    collab_freeze: 'Credits held for a collab request',
    collab_refund: 'Held credits returned',
    collab_share: 'Collab cost share paid',
    quest_reward: 'Ghost Busters reward',
    puzzle_reward: 'Puzzled Pixels reward'
  };

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function showMessage(text, className) {
    panel.textContent = '';
    panel.appendChild(el('h2', 'ledger-title', 'Credits & activity'));
    panel.appendChild(el('p', className || 'muted', text));
  }

  function formatAmount(n) {
    var v = Number(n);
    return (v > 0 ? '+' : '') + String(v);
  }

  function typeLabel(type) {
    var t = String(type || '');
    if (Object.prototype.hasOwnProperty.call(TYPE_LABELS, t)) return TYPE_LABELS[t];
    var words = t.replace(/_/g, ' ');
    return words.charAt(0).toUpperCase() + words.slice(1);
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

  function openInMySpace(ex) {
    if (window.LedgerDrawer) window.LedgerDrawer.close();
    if (window.MySpace && typeof window.MySpace.focus === 'function') window.MySpace.focus(ex.id, ex.status);
  }

  function entryItem(e) {
    var li = el('li', 'ledger-item');
    var ex = e.explainer && e.explainer.id ? e.explainer : null;
    var box = el(ex ? 'button' : 'div', 'ledger-entry' + (ex ? ' is-link' : ''));
    if (ex) box.type = 'button';

    var amt = Number(e.amount);
    box.appendChild(el('span', 'ledger-amt ' + (amt < 0 ? 'neg' : 'pos'), formatAmount(amt)));

    var main = el('span', 'ledger-main');
    var when = formatWhen(e.created_at);
    var top = el('span', 'ledger-top');
    top.appendChild(el('span', 'ledger-label', typeLabel(e.entry_type)));
    var time = el('time', 'ledger-when', when.short);
    time.dateTime = String(e.created_at || '');
    time.title = when.full;
    top.appendChild(time);
    main.appendChild(top);

    if (ex) {
      var isDraft = ex.status === 'draft';
      var status = (isDraft ? 'Draft' : 'Published') + (ex.version ? ' v' + ex.version : '');
      var sub = el('span', 'ledger-sub');
      sub.appendChild(el('span', 'ledger-ex-title', ex.title));
      sub.appendChild(el('span', 'ledger-tag ' + (isDraft ? 'is-draft' : 'is-published'), status));
      main.appendChild(sub);
      box.title = 'Show in My Space';
      box.setAttribute('aria-label', formatAmount(amt) + ' credits, ' + typeLabel(e.entry_type) + ': ' +
        ex.title + ' (' + status + '). Show in My Space');
      box.addEventListener('click', function () { openInMySpace(ex); });
    }
    box.appendChild(main);
    if (ex) box.appendChild(el('span', 'ledger-go', '\u2192'));

    li.appendChild(box);
    return li;
  }

  /*
   * Activity events merged into the timeline. Credit events (generation, freeze, refund, settle)
   * are left out because the ledger rows above already show them with their amounts.
   * The quest_reward event is one of these: its ledger row is labelled "Ghost Busters reward"
   * through TYPE_LABELS, so listing the event too would show the same reward twice.
   * The puzzle_reward event is left out for the same reason ("Puzzled Pixels reward").
   */
  var EVENT_TEXT = {
    explainer_published: { label: 'Explainer published', who: null },
    collab_received: { label: 'Collab request received', who: 'from' },
    collab_accepted: { label: 'Collab accepted', who: 'with' },
    collab_declined: { label: 'Collab request declined', who: 'with' },
    collab_expired: { label: 'Collab request expired', who: 'with' },
    collab_completed: { label: 'Collab completed', who: 'with' }
  };
  var EVENT_ICONS = {
    explainer_published: '\u2714',
    collab_received: '\u2709',
    collab_accepted: '\u2714',
    collab_declined: '\u2716',
    collab_expired: '\u231B',
    collab_completed: '\u2605'
  };

  function eventItem(ev) {
    var info = EVENT_TEXT[ev.event_type];
    var li = el('li', 'ledger-item ledger-event');
    var id = ev.explainer_id ? Number(ev.explainer_id) : 0;
    var box = el(id ? 'button' : 'div', 'ledger-entry' + (id ? ' is-link' : ''));
    if (id) box.type = 'button';

    box.appendChild(el('span', 'ledger-amt ledger-evt-icon ledger-evt-' + ev.event_type, EVENT_ICONS[ev.event_type] || '\u2022'));

    var main = el('span', 'ledger-main');
    var when = formatWhen(ev.created_at);
    var top = el('span', 'ledger-top');
    var label = info.label;
    if (info.who && ev.counterpart_username) label += ' ' + info.who + ' @' + ev.counterpart_username;
    top.appendChild(el('span', 'ledger-label', label));
    var time = el('time', 'ledger-when', when.short);
    time.dateTime = String(ev.created_at || '');
    time.title = when.full;
    top.appendChild(time);
    main.appendChild(top);

    if (ev.explainer_title) {
      var sub = el('span', 'ledger-sub');
      sub.appendChild(el('span', 'ledger-ex-title', String(ev.explainer_title)));
      main.appendChild(sub);
    }
    box.appendChild(main);
    if (id) {
      box.title = 'Show in My Space';
      box.setAttribute('aria-label', label + (ev.explainer_title ? ': ' + ev.explainer_title : '') + '. Show in My Space');
      // Someone else's explainer can only be in the Collaborated tab, so open that one directly.
      var hint = ev.is_owner === false ? 'collaborated' : null;
      box.addEventListener('click', function () { openInMySpace({ id: id, status: hint }); });
      box.appendChild(el('span', 'ledger-go', '\u2192'));
    }
    li.appendChild(box);
    return li;
  }

  function stamp(s) {
    var raw = String(s || '');
    var t = Date.parse(raw.replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(raw) ? '' : 'Z'));
    return isNaN(t) ? 0 : t;
  }

  function render(entries, events) {
    panel.textContent = '';
    panel.appendChild(el('h2', 'ledger-title', 'Credits & activity'));

    var rows = [];
    entries.forEach(function (e) { rows.push({ at: stamp(e.created_at), node: function () { return entryItem(e); } }); });
    events.forEach(function (ev) {
      if (!Object.prototype.hasOwnProperty.call(EVENT_TEXT, ev.event_type)) return;
      rows.push({ at: stamp(ev.created_at), node: function () { return eventItem(ev); } });
    });

    if (!rows.length) {
      panel.appendChild(el('p', 'muted', 'No credit activity yet.'));
      return;
    }
    // Newest first; the sort is stable, so same-second rows keep their API order.
    rows.sort(function (a, b) { return b.at - a.at; });

    var list = el('ul', 'ledger-list');
    rows.slice(0, LIMIT).forEach(function (r) { list.appendChild(r.node()); });
    panel.appendChild(list);
  }

  async function load(user) {
    var seq = ++requestSeq;
    if (!user) {
      showMessage('Sign in to see your credits and activity.');
      return;
    }
    showMessage('Loading ledger\u2026');
    try {
      // Activity is optional: if it fails, the ledger still shows.
      var results = await Promise.all([
        Api.get('credits', { action: 'ledger', limit: LIMIT, offset: 0 }),
        Api.get('collabs', { action: 'activity', limit: LIMIT, offset: 0 }).catch(function () { return null; })
      ]);
      if (seq !== requestSeq) return; // a newer session change superseded this request
      var data = results[0];
      var activity = results[1];
      render((data && data.entries) || [], (activity && activity.items) || []);
    } catch (e) {
      if (seq !== requestSeq) return;
      showMessage(e.message, 'notice error');
    }
  }

  document.addEventListener('auth:changed', function (ev) {
    load(ev.detail ? ev.detail.user : null);
  });

  // The session may have resolved before this script ran.
  var current = window.Auth && typeof window.Auth.current === 'function' ? window.Auth.current() : null;
  if (current) {
    load(current);
  } else {
    showMessage('Sign in to see your credits and activity.');
  }
})();
