/* Love and Applaud reaction buttons for one explainer. Global Reactions.
 * Depends on Api and (optionally) Auth and Search. All API text is set via textContent.
 *
 *   Reactions.render(container, options)   returns {update(summary), destroy()}
 *     options.explainerId   explainer id
 *     options.reactions     summary {counts:{love, applaud}, mine:{love, applaud}} (defaults to zeros)
 *     options.onChange(summary)   called after every optimistic, confirmed or rolled-back change
 *
 * Reactions are free and never touch credits. Guests who click open the login drawer and
 * nothing is sent. The button for a kind is disabled while its own request is in flight.
 */
(function () {
  'use strict';

  var KINDS = [
    { key: 'love', label: 'Love', emoji: '\u2764\uFE0F' },
    { key: 'applaud', label: 'Applaud', emoji: '\uD83D\uDC4F' }
  ];

  var MSG_FAILED = 'Could not save your reaction. Please try again.';
  var MSG_GONE = 'This explainer is no longer available.';
  var MSG_SLOW = 'Slow down a little, then try again.';

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function currentUser() {
    return window.Auth && typeof window.Auth.current === 'function' ? window.Auth.current() : null;
  }

  function openLogin() {
    if (window.Auth && typeof window.Auth.openDialog === 'function') window.Auth.openDialog('login');
  }

  function toCount(v) {
    var n = Math.floor(Number(v));
    return n > 0 ? n : 0;
  }

  /** A clean summary with a number and a boolean for every kind. */
  function normalize(summary) {
    var s = summary || {};
    var out = { counts: {}, mine: {} };
    KINDS.forEach(function (k) {
      out.counts[k.key] = toCount(s.counts && s.counts[k.key]);
      out.mine[k.key] = !!(s.mine && s.mine[k.key]);
    });
    return out;
  }

  function copy(summary) {
    return normalize(summary);
  }

  function render(container, options) {
    var o = options || {};
    var explainerId = Math.floor(Number(o.explainerId));
    var state = normalize(o.reactions);
    var busy = {};
    var destroyed = false;

    var root = el('div', 'reactions');
    root.setAttribute('role', 'group');
    root.setAttribute('aria-label', 'Reactions');
    var buttons = {};
    var counts = {};

    var status = el('p', 'reactions-status muted');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    status.hidden = true;

    KINDS.forEach(function (k) {
      var b = el('button', 'btn reaction-btn reaction-' + k.key);
      b.type = 'button';
      b.title = k.label;
      var glyph = el('span', 'reaction-emoji', k.emoji);
      glyph.setAttribute('aria-hidden', 'true');
      b.appendChild(glyph);
      var c = el('span', 'reaction-count', '0');
      b.appendChild(c);
      b.addEventListener('click', function () { onClick(k.key); });
      buttons[k.key] = b;
      counts[k.key] = c;
      root.appendChild(b);
    });
    root.appendChild(status);
    container.appendChild(root);
    paint();

    function say(text) {
      status.textContent = text || '';
      status.hidden = !text;
    }

    function paint() {
      KINDS.forEach(function (k) {
        var on = state.mine[k.key];
        var n = state.counts[k.key];
        counts[k.key].textContent = String(n);
        buttons[k.key].setAttribute('aria-pressed', on ? 'true' : 'false');
        buttons[k.key].classList.toggle('is-active', on);
        buttons[k.key].classList.toggle('is-zero', n === 0);
        buttons[k.key].classList.toggle('has-count', n > 0);
        buttons[k.key].disabled = !!busy[k.key];
        buttons[k.key].setAttribute('aria-label', k.label + ', ' + n + (n === 1 ? ' reaction' : ' reactions'));
      });
    }

    function notify() {
      if (typeof o.onChange === 'function') o.onChange(copy(state));
    }

    function onClick(kind) {
      if (destroyed || busy[kind]) return;
      if (!currentUser()) {   // guests: sign in first, send nothing
        openLogin();
        return;
      }
      if (!(explainerId > 0)) return;

      var before = copy(state);
      var want = !state.mine[kind];

      // Optimistic update.
      state.mine[kind] = want;
      state.counts[kind] = Math.max(0, state.counts[kind] + (want ? 1 : -1));
      busy[kind] = true;
      say('');
      paint();
      notify();

      Api.post('explainers', { action: 'react' }, {
        explainer_id: explainerId,
        reaction: kind,
        active: want
      }).then(function (data) {
        if (destroyed) return;
        // Keep the other kind's in-flight optimistic state; take the server's word for this one.
        var server = normalize(data && data.reactions ? data.reactions : data);
        state.counts[kind] = server.counts[kind];
        state.mine[kind] = server.mine[kind];
        KINDS.forEach(function (k) {
          if (k.key !== kind && !busy[k.key]) {
            state.counts[k.key] = server.counts[k.key];
            state.mine[k.key] = server.mine[k.key];
          }
        });
      }).catch(function (e) {
        if (destroyed) return;
        // Roll back only this kind.
        state.mine[kind] = before.mine[kind];
        state.counts[kind] = before.counts[kind];
        var code = e && e.status;
        if (code === 401) {
          say('Sign in to react.');
          openLogin();
        } else if (code === 404) {
          say(MSG_GONE);
          if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
        } else if (code === 429) {
          say(MSG_SLOW);
        } else {
          say(e && e.message ? e.message : MSG_FAILED);
        }
      }).then(function () {
        busy[kind] = false;
        if (destroyed) return;
        paint();
        notify();
      });
    }

    return {
      /** Replace the shown state (for example after the detail data arrives). */
      update: function (summary) {
        state = normalize(summary);
        paint();
      },
      destroy: function () {
        destroyed = true;
        if (root.parentNode) root.parentNode.removeChild(root);
      }
    };
  }

  window.Reactions = { render: render, kinds: KINDS.map(function (k) { return k.key; }) };
})();
