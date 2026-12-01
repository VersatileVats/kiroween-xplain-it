/* Card grid and pager. Global Cards; all API text is set via textContent. */
(function () {
  'use strict';

  var LENS_LABELS = {
    eli12: 'Simple',
    visual_analogy: 'Analogy',
    technical_deep_dive: 'Deep Dive'
  };

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function clear(node) {
    while (node.firstChild) node.removeChild(node.firstChild);
  }

  function lensLabel(lens) {
    return Object.prototype.hasOwnProperty.call(LENS_LABELS, lens) ? LENS_LABELS[lens] : String(lens || '');
  }

  var REACTION_KINDS = [
    { key: 'love', label: 'Love', emoji: '\u2764\uFE0F' },
    { key: 'applaud', label: 'Applaud', emoji: '\uD83D\uDC4F' }
  ];

  function countOf(reactions, key) {
    var c = reactions && reactions.counts ? Math.floor(Number(reactions.counts[key])) : 0;
    return c > 0 ? c : 0;
  }

  function setReactionCounts(box, reactions) {
    REACTION_KINDS.forEach(function (k) {
      var n = countOf(reactions, k.key);
      var span = box.querySelector('.xit-reaction-count--' + k.key);
      if (!span) return;
      span.textContent = '';
      var glyph = el('span', 'xit-reaction-emoji', k.emoji);
      glyph.setAttribute('aria-hidden', 'true');
      span.appendChild(glyph);
      span.appendChild(document.createTextNode(String(n)));
      span.classList.toggle('is-zero', n === 0);
      span.classList.toggle('has-count', n > 0);
      span.setAttribute('aria-label', n + ' ' + k.label);
      span.title = k.label;
    });
  }

  /* Read-only spans (no buttons), so a card click still opens the modal. */
  function buildReactionCounts(reactions) {
    var box = el('span', 'xit-reaction-counts');
    REACTION_KINDS.forEach(function (k) {
      box.appendChild(el('span', 'xit-reaction-count xit-reaction-count--' + k.key));
    });
    setReactionCounts(box, reactions);
    return box;
  }

  window.addEventListener('xit:reactions-changed', function (e) {
    var d = e && e.detail;
    if (!d || d.explainerId === undefined || d.explainerId === null) return;
    var id = String(d.explainerId);
    var wraps = document.querySelectorAll('.card-wrap[data-explainer-id]');
    Array.prototype.forEach.call(wraps, function (w) {
      if (w.getAttribute('data-explainer-id') !== id) return;
      var box = w.querySelector('.xit-reaction-counts');
      if (box) setReactionCounts(box, d.reactions);
    });
  });

  function buildCard(item, opts) {
    var wrap = el('div', 'card-wrap');
    var btn = el('button', 'card');
    btn.type = 'button';

    var frame = el('span', 'card-thumb-frame');
    var lensTag = el('span', 'badge badge-lens card-lens', lensLabel(item.lens));
    function showPlaceholder() {
      clear(frame);
      frame.appendChild(el('span', 'card-thumb card-thumb--empty'));
      frame.appendChild(lensTag);
    }
    var thumbUrl = typeof item.thumbnail_url === 'string' ? item.thumbnail_url : '';
    if (thumbUrl) {
      var img = el('img', 'card-thumb');
      img.alt = '';
      img.loading = 'lazy';
      img.decoding = 'async';
      img.addEventListener('error', showPlaceholder);
      img.src = Api.mediaUrl(thumbUrl);
      frame.appendChild(img);
      frame.appendChild(lensTag);
    } else {
      showPlaceholder();
    }
    btn.appendChild(frame);

    var body = el('span', 'card-body');
    body.appendChild(el('span', 'card-title', item.title));
    body.appendChild(el('span', 'card-summary', item.summary));
    var footer = el('span', 'card-footer');

    var tags = Array.isArray(item.tags) ? item.tags : [];
    var MAX_TAGS = 3;
    var list = el('span', 'card-tags');
    tags.slice(0, MAX_TAGS).forEach(function (t) { list.appendChild(el('span', 'tag', t)); });
    if (tags.length > MAX_TAGS) {
      var hidden = tags.slice(MAX_TAGS).map(function (t) { return '#' + t; }).join(', ');
      var more = el('span', 'tag tag-more', '+' + (tags.length - MAX_TAGS));
      more.title = hidden;
      more.setAttribute('aria-label', hidden);
      list.appendChild(more);
    }
    footer.appendChild(list);
    body.appendChild(footer);
    body.appendChild(buildReactionCounts(item.reactions));
    btn.appendChild(body);
    if (item.id !== undefined && item.id !== null) wrap.setAttribute('data-explainer-id', String(item.id));

    if (typeof opts.onOpen === 'function') {
      btn.addEventListener('click', function () { opts.onOpen(item, btn); });
    }
    wrap.appendChild(btn);

    if (typeof opts.renderActions === 'function') {
      var actions = opts.renderActions(item);
      if (actions) wrap.appendChild(actions);
    }
    return wrap;
  }

  function renderGrid(container, items, opts) {
    opts = opts || {};
    clear(container);
    var grid = el('div', 'card-grid');
    (Array.isArray(items) ? items : []).forEach(function (item) {
      grid.appendChild(buildCard(item || {}, opts));
    });
    container.appendChild(grid);
    return grid;
  }

  function renderPager(container, opts) {
    opts = opts || {};
    clear(container);
    var pages = Math.floor(Number(opts.pages)) || 0;
    var page = Math.floor(Number(opts.page)) || 1;
    if (pages <= 1) {
      container.hidden = true;
      return;
    }
    container.hidden = false;
    if (page < 1) page = 1;
    if (page > pages) page = pages;

    var nav = el('nav', 'pager');
    nav.setAttribute('aria-label', 'Pagination');

    var prev = el('button', 'btn pager-prev', 'Previous');
    prev.type = 'button';
    prev.disabled = page <= 1;
    var status = el('span', 'pager-status', 'Page ' + page + ' of ' + pages);
    status.setAttribute('aria-live', 'polite');
    var next = el('button', 'btn pager-next', 'Next');
    next.type = 'button';
    next.disabled = page >= pages;

    function go(p) {
      if (typeof opts.onPage === 'function') opts.onPage(p);
    }
    prev.addEventListener('click', function () { if (page > 1) go(page - 1); });
    next.addEventListener('click', function () { if (page < pages) go(page + 1); });

    nav.appendChild(prev);
    nav.appendChild(status);
    nav.appendChild(next);
    container.appendChild(nav);
  }

  window.Cards = { renderGrid: renderGrid, renderPager: renderPager };
})();
