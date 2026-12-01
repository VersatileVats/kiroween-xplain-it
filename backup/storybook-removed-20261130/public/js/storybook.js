/* Story Book mode: pages the landing into a book. Frontend only.
 * Skeleton (task 1.3): state, toggle sync, click handler. Open/close are stubs
 * that later tasks fill in. */
(function () {
  'use strict';

  var LABEL_OPEN = 'Open story book mode';
  var LABEL_CLOSE = 'Close story book mode';

  var state = {
    phase: 'normal', // 'normal' | 'opening' | 'open' | 'turning' | 'closing'
    pages: [],       // { id, title, el, section, placeholder }; pages[0] is the Cover
    current: 0,
    tocOpen: false,
    animation: null,
    p: 0,            // turn progress of the active rig, 0..1
    rig: null,       // elements the renderer is driving
    driver: null,    // running rAF driver, if any
    abort: null,
    audio: { ctx: null, muted: false },
    toggleEl: null,
    rootEl: null
  };

  var syncObserver = null;

  function byId(id) { return document.getElementById(id); }

  /* ---------- environment checks (looked up on use) ---------- */

  function landingActive() {
    var landing = byId('landing');
    if (!landing || landing.hidden) return false;
    if (landing.style && landing.style.display === 'none') return false;
    var space = byId('my-space');
    if (space && !space.hidden) return false;
    return true;
  }

  function gameActive() {
    var root = document.documentElement;
    if (root.classList.contains('gb-running') || root.classList.contains('pp-open')) return true;
    try {
      if (window.GhostBusters && typeof window.GhostBusters.isActive === 'function' &&
          window.GhostBusters.isActive()) return true;
    } catch (e) { /* ignore */ }
    try {
      if (window.PuzzledPixels && typeof window.PuzzledPixels.isRunning === 'function' &&
          window.PuzzledPixels.isRunning()) return true;
    } catch (e2) { /* ignore */ }
    return false;
  }

  function isOpen() { return state.phase !== 'normal'; }

  /* ---------- toggle sync ---------- */

  function syncToggle() {
    var t = state.toggleEl;
    if (!t) return;
    var visible = landingActive();
    t.hidden = !visible;

    var busy = gameActive();
    var disabled = busy && !isOpen();
    t.disabled = disabled;
    if (disabled) t.setAttribute('aria-disabled', 'true');
    else t.removeAttribute('aria-disabled');

    var on = isOpen();
    t.setAttribute('aria-pressed', on ? 'true' : 'false');
    t.setAttribute('aria-label', on ? LABEL_CLOSE : LABEL_OPEN);
  }

  function watchToggle() {
    if (typeof MutationObserver !== 'function') return;
    syncObserver = new MutationObserver(syncToggle);
    var landing = byId('landing');
    var space = byId('my-space');
    if (landing) syncObserver.observe(landing, { attributes: true, attributeFilter: ['hidden', 'style'] });
    if (space) syncObserver.observe(space, { attributes: true, attributeFilter: ['hidden', 'style'] });
    syncObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['class'] });
  }

  /* ---------- section collection and book builder ---------- */

  function textOf(el) {
    return el ? (el.textContent || '').replace(/\s+/g, ' ').trim() : '';
  }

  function sectionTitle(section) {
    var t = textOf(section.querySelector('h1'));
    if (t) return t;
    t = textOf(section.querySelector('h2'));
    if (t) return t;
    var ref = section.getAttribute('aria-labelledby');
    if (ref) {
      var ids = ref.split(/\s+/);
      for (var i = 0; i < ids.length; i++) {
        if (!ids[i]) continue;
        t = textOf(byId(ids[i]));
        if (t) return t;
      }
    }
    return section.id || '';
  }

  /* Lists #landing > section in DOM order. A missing landing yields []. */
  function collectSections() {
    var landing = byId('landing');
    var out = [];
    if (!landing) return out;
    var kids = landing.children;
    for (var i = 0; i < kids.length; i++) {
      var el = kids[i];
      if (el && el.tagName === 'SECTION') {
        out.push({ id: el.id || null, title: sectionTitle(el), section: el });
      }
    }
    return out;
  }

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    return n;
  }

  function makeButton(cls, label, text) {
    var b = el('button', cls, text);
    b.type = 'button';
    b.setAttribute('data-sb', label);
    return b;
  }

  /* Clones the loader wordmark, giving every id an "sb-" prefix so the clone
   * never duplicates an id, and rewriting each reference to a mapped id.
   * Returns null when the loader or logo is missing. */
  var REF_ATTRS = ['fill', 'stroke', 'clip-path', 'mask', 'filter'];
  var XLINK_NS = 'http://www.w3.org/1999/xlink';

  function cloneWordmark() {
    var src = document.querySelector('#app-loader .app-loader-logo');
    if (!src) return null;
    var clone = src.cloneNode(true);
    var all = [clone].concat(Array.prototype.slice.call(clone.querySelectorAll('*')));
    var map = {};
    var i, j, n;

    for (i = 0; i < all.length; i++) {
      var id = all[i].getAttribute('id');
      if (id) map[id] = 'sb-' + id;
    }

    function rewriteUrls(value) {
      return value.replace(/url\(\s*(['"]?)#([^)'"\s]+)\1\s*\)/g, function (m, q, ref) {
        return Object.prototype.hasOwnProperty.call(map, ref) ? 'url(' + q + '#' + map[ref] + q + ')' : m;
      });
    }

    for (i = 0; i < all.length; i++) {
      n = all[i];
      var own = n.getAttribute('id');
      if (own) n.setAttribute('id', map[own]);

      var href = n.getAttribute('href');
      if (href && href.charAt(0) === '#' && Object.prototype.hasOwnProperty.call(map, href.slice(1))) {
        n.setAttribute('href', '#' + map[href.slice(1)]);
      }
      var xl = n.getAttributeNS(XLINK_NS, 'href') || n.getAttribute('xlink:href');
      if (xl && xl.charAt(0) === '#' && Object.prototype.hasOwnProperty.call(map, xl.slice(1))) {
        n.setAttributeNS(XLINK_NS, 'xlink:href', '#' + map[xl.slice(1)]);
      }
      for (j = 0; j < REF_ATTRS.length; j++) {
        var v = n.getAttribute(REF_ATTRS[j]);
        if (v && v.indexOf('url(') !== -1) n.setAttribute(REF_ATTRS[j], rewriteUrls(v));
      }
    }

    clone.setAttribute('role', 'img');
    clone.setAttribute('aria-label', 'xplain it!');
    return clone;
  }

  function textWordmark() {
    var w = el('div', 'sb-wordmark-text', 'xplain it!');
    w.setAttribute('role', 'img');
    w.setAttribute('aria-label', 'xplain it!');
    return w;
  }

  /* The Cover is pages[0]: a normal sketchbook page like every other. */
  function buildCover() {
    var page = el('div', 'sb-page sb-cover');
    var front = el('div', 'sb-page-front');
    var scroll = el('div', 'sb-page-scroll');
    var h1 = el('h1', 'sb-cover-title', 'My hackathon project,');
    h1.setAttribute('tabindex', '-1');
    var mark = cloneWordmark() || textWordmark();
    var sticker = el('p', 'sb-kiro-sticker', 'Made with Kiro');
    scroll.appendChild(h1);
    scroll.appendChild(mark);
    scroll.appendChild(sticker);
    front.appendChild(scroll);
    page.appendChild(front);
    return page;
  }
  /* ---------- inline SVG helpers (createElementNS only) ---------- */

  var SVG_NS = 'http://www.w3.org/2000/svg';

  function svgEl(tag, attrs) {
    var n = document.createElementNS(SVG_NS, tag);
    if (attrs) {
      for (var k in attrs) {
        if (Object.prototype.hasOwnProperty.call(attrs, k)) n.setAttribute(k, attrs[k]);
      }
    }
    return n;
  }

  /* A 24 x 24 stroked icon made of the given path strings. Decorative. */
  function iconSvg(paths) {
    var s = svgEl('svg', {
      viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', 'stroke-width': '2.4',
      'stroke-linecap': 'round', 'stroke-linejoin': 'round', 'aria-hidden': 'true', focusable: 'false'
    });
    for (var i = 0; i < paths.length; i++) s.appendChild(svgEl('path', { d: paths[i] }));
    return s;
  }

  /* The metal coil column. One 44 x 26 tile repeats down the full height, so the
   * coil count follows the book height. patternTransform lines the coils up with
   * the punched holes (hole centre is 14 px below the page top). */
  function buildSpiral() {
    var svg = svgEl('svg', {
      'class': 'sb-spiral', width: '44', height: '100%', 'aria-hidden': 'true', focusable: 'false'
    });
    var defs = svgEl('defs');
    var grad = svgEl('linearGradient', { id: 'sb-spiral-metal', x1: '0', y1: '0', x2: '0', y2: '1' });
    grad.appendChild(svgEl('stop', { offset: '0', 'stop-color': '#f4f4f4' }));
    grad.appendChild(svgEl('stop', { offset: '0.5', 'stop-color': '#a9adb3' }));
    grad.appendChild(svgEl('stop', { offset: '1', 'stop-color': '#6f747b' }));
    defs.appendChild(grad);

    var pat = svgEl('pattern', {
      id: 'sb-spiral-tile', width: '44', height: '26', patternUnits: 'userSpaceOnUse',
      patternTransform: 'translate(0 0)'
    });
    // Soft shadow under the loop, then the silver loop, then a 1 px highlight.
    pat.appendChild(svgEl('ellipse', { cx: '24', cy: '17', rx: '15', ry: '3', fill: 'rgba(0,0,0,0.28)' }));
    pat.appendChild(svgEl('path', {
      d: 'M6 13 a5 5 0 0 1 5 -5 H34 a5 5 0 0 1 0 10 H11 a5 5 0 0 1 -5 -5 Z',
      fill: 'none', stroke: 'url(#sb-spiral-metal)', 'stroke-width': '3'
    }));
    pat.appendChild(svgEl('path', {
      d: 'M11 7 H33', fill: 'none', stroke: '#ffffff', 'stroke-width': '1', 'stroke-linecap': 'round'
    }));
    defs.appendChild(pat);
    svg.appendChild(defs);
    svg.appendChild(svgEl('rect', { x: '0', y: '0', width: '44', height: '100%', fill: 'url(#sb-spiral-tile)' }));
    return svg;
  }

  /* Stack_Edge layer count: remaining pages after the current one, 1 to 4. */
  function stackLayers(index, total) {
    var n = total - 1 - index;
    return n < 1 ? 1 : (n > 4 ? 4 : n);
  }

  /* Creates #sb-root: the Cover at index 0, then every real section moved into
   * its own page. Page text is never copied. Returns the root (not yet attached).
   * Layout: root > stage > book > (stack-edge, pages > (page..., turner,
   * under-shadow), spiral); arrows, pill, live region and TOC sit on the root. */
  function buildBook() {
    var items = collectSections();
    var total = items.length + 1; // the Cover counts as page 1

    var root = el('div', 'sb-root');
    root.id = 'sb-root';
    var stage = el('div', 'sb-stage');
    var book = el('div', 'sb-book');
    var edge = el('div', 'sb-stack-edge');
    edge.setAttribute('aria-hidden', 'true');
    edge.setAttribute('data-layers', String(stackLayers(0, total)));
    book.appendChild(edge);

    var pagesEl = el('div', 'sb-pages');
    state.pages = [];
    var cover = buildCover();
    pagesEl.appendChild(cover);
    state.pages.push({ id: null, title: 'Cover', el: cover, section: null, placeholder: null });

    for (var i = 0; i < items.length; i++) {
      var it = items[i];
      var page = el('div', 'sb-page');
      var front = el('div', 'sb-page-front');
      var scroll = el('div', 'sb-page-scroll');
      var wrap = el('div', 'landing sb-content');
      var placeholder = document.createComment('sb-placeholder:' + (it.id || i));

      // Placeholder first, so restore can put the section back in place.
      it.section.parentNode.insertBefore(placeholder, it.section);
      wrap.appendChild(it.section);
      scroll.appendChild(wrap);
      front.appendChild(scroll);
      page.appendChild(front);
      pagesEl.appendChild(page);

      state.pages.push({
        id: it.id, title: it.title, el: page,
        section: it.section, placeholder: placeholder
      });
    }
    state.current = 0;
    state.pages[0].el.classList.add('is-current');

    // Empty at rest; the Strip rig fills it for a turn.
    var turner = el('div', 'sb-turner');
    turner.setAttribute('aria-hidden', 'true');
    turner.setAttribute('inert', '');
    pagesEl.appendChild(turner);
    var underShadow = el('div', 'sb-under-shadow');
    underShadow.setAttribute('aria-hidden', 'true');
    pagesEl.appendChild(underShadow);
    book.appendChild(pagesEl);
    book.appendChild(buildSpiral());
    stage.appendChild(book);

    var prev = makeButton('sb-arrow sb-prev', 'prev');
    prev.appendChild(iconSvg(['M15 5 L8 12 L15 19']));
    prev.appendChild(el('span', 'sb-sr-only', 'Previous page'));
    var next = makeButton('sb-arrow sb-next', 'next');
    next.appendChild(iconSvg(['M9 5 L16 12 L9 19']));
    next.appendChild(el('span', 'sb-sr-only', 'Next page'));
    prev.disabled = true;
    if (total <= 1) next.disabled = true;

    var pill = el('div', 'sb-pill');
    pill.setAttribute('role', 'group');
    pill.setAttribute('aria-label', 'Story book controls');
    var tocBtn = makeButton('sb-toc-btn', 'toc');
    tocBtn.setAttribute('aria-haspopup', 'dialog');
    tocBtn.appendChild(iconSvg(['M8 6 H20', 'M8 12 H20', 'M8 18 H20', 'M4 6 H4.01', 'M4 12 H4.01', 'M4 18 H4.01']));
    tocBtn.appendChild(el('span', 'sb-contents-text', 'Contents'));
    var counter = el('span', 'sb-counter', '1 / ' + total);
    counter.setAttribute('aria-hidden', 'true');
    // syncSoundBtn() rewrites icon, text and data-state from state.audio.muted.
    var snd = makeButton('sb-sound', 'sound');
    snd.setAttribute('data-state', 'on');
    snd.appendChild(iconSvg(['M4 9 H8 L13 5 V19 L8 15 H4 Z', 'M16.5 8.5 a5 5 0 0 1 0 7', 'M19 6 a8.5 8.5 0 0 1 0 12']));
    snd.appendChild(el('span', 'sb-sound-text', 'Sound on'));
    pill.appendChild(tocBtn);
    pill.appendChild(counter);
    pill.appendChild(snd);

    var live = el('div', 'sb-live');
    live.setAttribute('aria-live', 'polite');
    live.setAttribute('aria-atomic', 'true');

    var toc = el('div', 'sb-toc');
    toc.hidden = true;
    toc.setAttribute('role', 'dialog');
    toc.setAttribute('aria-modal', 'true');
    toc.setAttribute('aria-label', 'Table of contents');
    var panel = el('div', 'sb-toc-panel');
    toc.appendChild(panel);

    root.appendChild(stage);
    root.appendChild(prev);
    root.appendChild(next);
    root.appendChild(pill);
    root.appendChild(live);
    root.appendChild(toc);

    state.rootEl = root;
    state.counterEl = counter;
    state.liveEl = live;
    state.tocEl = toc;
    state.tocPanelEl = panel;
    state.prevBtn = prev;
    state.nextBtn = next;
    state.tocBtn = tocBtn;
    state.soundBtn = snd;
    return root;
  }

  /* Returns every moved section to its placeholder and removes the placeholder.
   * Safe to call more than once. */
  function restoreSections() {
    for (var i = 0; i < state.pages.length; i++) {
      var p = state.pages[i];
      if (!p || !p.section || !p.placeholder) continue;
      var ph = p.placeholder;
      if (ph.parentNode) {
        ph.parentNode.insertBefore(p.section, ph);
        ph.parentNode.removeChild(ph);
      }
      p.placeholder = null;
    }
  }

  /* ---------- helpers for open / close ---------- */

  var REDUCED_MS = 150;
  var awayObserver = null;
  var timers = [];

  function reducedMotion() {
    try {
      return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    } catch (e) { return false; }
  }

  function addTimer(fn, ms) {
    var id = setTimeout(fn, ms);
    timers.push(id);
    return id;
  }

  function clearTimers() {
    for (var i = 0; i < timers.length; i++) clearTimeout(timers[i]);
    timers = [];
  }

  /* Marks the current page and makes every other page inert and hidden from
   * assistive tech. Falls back to aria-hidden when inert is unsupported. */
  function applyPageState() {
    var hasInert = 'inert' in HTMLElement.prototype;
    for (var i = 0; i < state.pages.length; i++) {
      var pg = state.pages[i].el;
      var cur = i === state.current;
      pg.classList.toggle('is-current', cur);
      if (cur) {
        pg.removeAttribute('aria-hidden');
        if (hasInert) pg.inert = false;
        else setFocusable(pg, true);
      } else {
        pg.setAttribute('aria-hidden', 'true');
        if (hasInert) pg.inert = true;
        else setFocusable(pg, false);
      }
    }
  }

  /* Fallback when inert is unsupported: take focusables out of the tab order. */
  function setFocusable(page, on) {
    var list = page.querySelectorAll('a[href], button, input, select, textarea, summary, [tabindex]');
    for (var i = 0; i < list.length; i++) {
      var n = list[i];
      if (on) {
        if (n.hasAttribute('data-sb-tab')) {
          var saved = n.getAttribute('data-sb-tab');
          if (saved === '') n.removeAttribute('tabindex');
          else n.setAttribute('tabindex', saved);
          n.removeAttribute('data-sb-tab');
        }
      } else if (!n.hasAttribute('data-sb-tab')) {
        n.setAttribute('data-sb-tab', n.hasAttribute('tabindex') ? n.getAttribute('tabindex') : '');
        n.setAttribute('tabindex', '-1');
      }
    }
  }

  function announce(text) {
    if (state.liveEl) state.liveEl.textContent = text;
  }

  function noop() {}

  /* Stops the timed driver and clears every inline style the renderer wrote. */
  function cancelAnimations() {
    dragReset();
    cancelDriver();
    releaseRig();
    state.animation = null;
  }

  /* Clears turn leftovers on every page (used when a turn or flip is cut short). */
  function resetPageStyles() {
    for (var i = 0; i < state.pages.length; i++) {
      var pe = state.pages[i].el;
      pe.classList.remove('is-under', 'is-turning');
      pe.style.zIndex = '';
      pe.style.visibility = '';
      pe.style.willChange = '';
      pe.style.transform = '';
      pe.style.opacity = '';
    }
  }

  function dialogOpen() {
    if (byId('modal-root') && byId('modal-root').children.length) return true;
    if (document.querySelector('.drawer.open, dialog[open]')) return true;
    var loader = byId('app-loader');
    if (loader && !loader.hidden) return true;
    return gameActive();
  }

  /* ---------- table of contents ---------- */

  var TOC_INERT = ['.sb-stage', '.sb-pill', '.sb-arrow'];

  function setTocBackground(on) {
    if (!state.rootEl) return;
    for (var i = 0; i < TOC_INERT.length; i++) {
      var nodes = state.rootEl.querySelectorAll(TOC_INERT[i]);
      for (var j = 0; j < nodes.length; j++) {
        var n = nodes[j];
        if ('inert' in n) n.inert = on;
        if (on) n.setAttribute('aria-hidden', 'true');
        else n.removeAttribute('aria-hidden');
      }
    }
  }

  function tocFocusables() {
    if (!state.tocPanelEl) return [];
    var list = state.tocPanelEl.querySelectorAll('button:not([disabled])');
    return Array.prototype.slice.call(list);
  }

  /* Keeps Tab and Shift+Tab inside the open TOC. */
  function onTocKeydown(e) {
    if (e.key !== 'Tab' || !state.tocOpen) return;
    var f = tocFocusables();
    if (!f.length) { e.preventDefault(); return; }
    var first = f[0];
    var last = f[f.length - 1];
    var active = document.activeElement;
    var inside = state.tocPanelEl && state.tocPanelEl.contains(active);
    if (e.shiftKey && (active === first || !inside)) {
      e.preventDefault();
      last.focus();
    } else if (!e.shiftKey && (active === last || !inside)) {
      e.preventDefault();
      first.focus();
    }
  }

  function onTocBackdropClick(e) {
    if (e.target === state.tocEl) {
      closeToc(true);
    }
  }

  function selectTocEntry(index) {
    closeToc(true);
    turnTo(index); // a single call: one animation, sound and announcement
  }

  function openToc() {
    if (state.phase !== 'open' || state.tocOpen || !state.tocEl || !state.tocPanelEl) return;
    var panel = state.tocPanelEl;
    while (panel.firstChild) panel.removeChild(panel.firstChild);

    panel.appendChild(el('h2', null, 'Contents'));
    var list = document.createElement('ol');
    var currentBtn = null;
    for (var i = 0; i < state.pages.length; i++) {
      (function (idx) {
        var li = document.createElement('li');
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = (idx + 1) + '. ' + state.pages[idx].title;
        if (idx === state.current) {
          b.setAttribute('aria-current', 'page');
          currentBtn = b;
        }
        b.addEventListener('click', function () { selectTocEntry(idx); });
        li.appendChild(b);
        list.appendChild(li);
      })(i);
    }
    panel.appendChild(list);
    var closeBtn = document.createElement('button');
    closeBtn.type = 'button';
    closeBtn.className = 'sb-toc-close';
    closeBtn.textContent = 'Close';
    closeBtn.addEventListener('click', function () { closeToc(true); });
    panel.appendChild(closeBtn);

    state.tocOpen = true;
    state.tocEl.hidden = false;
    state.tocEl.addEventListener('keydown', onTocKeydown);
    state.tocEl.addEventListener('click', onTocBackdropClick);
    setTocBackground(true);
    var target = currentBtn || closeBtn;
    try { target.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
  }

  /* restoreFocus: return focus to the TOC button (not on teardown). */
  function closeToc(restoreFocus) {
    var wasOpen = state.tocOpen;
    state.tocOpen = false;
    if (state.tocEl) {
      state.tocEl.hidden = true;
      state.tocEl.removeEventListener('keydown', onTocKeydown);
      state.tocEl.removeEventListener('click', onTocBackdropClick);
    }
    if (wasOpen) setTocBackground(false);
    if (wasOpen && restoreFocus === true && state.tocBtn) {
      try { state.tocBtn.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
  }

  /* ---------- sound (recorded clips, synthesized fallback) ---------- */

  var CLIP_FILES = ['page-flip-1.mp3', 'page-flip-2.mp3', 'page-flip-3.mp3'];
  var CLIP_PEAK = 0.8;     // every decoded clip is normalised to this peak
  var GAIN_MAX = 0.9;      // hard cap on the output gain
  var START_DELAY = 0.03;  // seconds between the call and the first sample

  /* Module-level cache: decoded buffers survive close and reopen within the page session. */
  var clipCache = { buffers: [], loading: false, failed: false, ready: null };
  var audioInfo = { clipsState: 'idle', lastPlay: null, plays: 0 };
  var warned = {};

  /* Sound is on by default and lives in memory only. Remove any stale stored value. */
  state.audio.muted = false;
  try { window.sessionStorage.removeItem('sb-muted'); } catch (eStore) { /* ignore */ }

  function warnOnce(code) {
    if (warned[code]) return;
    warned[code] = true;
    try { if (window.console && console.warn) console.warn('[storybook] audio: ' + code); } catch (e) { /* ignore */ }
  }

  function rand(a, b) { return a + Math.random() * (b - a); }

  function decodeBuffer(ctx, data) {
    return new Promise(function (resolve, reject) {
      try {
        var r = ctx.decodeAudioData(data, resolve, reject); // callback form for old Safari
        if (r && typeof r.then === 'function') r.then(resolve, reject);
      } catch (e) { reject(e); }
    });
  }

  function normalise(buf) {
    var peak = 0, c, i, d;
    for (c = 0; c < buf.numberOfChannels; c++) {
      d = buf.getChannelData(c);
      for (i = 0; i < d.length; i++) { var a = d[i] < 0 ? -d[i] : d[i]; if (a > peak) peak = a; }
    }
    if (peak > 0.0001) {
      var k = CLIP_PEAK / peak;
      for (c = 0; c < buf.numberOfChannels; c++) {
        d = buf.getChannelData(c);
        for (i = 0; i < d.length; i++) d[i] *= k;
      }
    }
    return buf;
  }

  /* Not awaited by turns. No request when cached or already loading. */
  function ensureClips(ctx) {
    if (!ctx || clipCache.loading || clipCache.failed || clipCache.buffers.length) return;
    if (typeof window.fetch !== 'function') { clipCache.failed = true; audioInfo.clipsState = 'failed'; warnOnce('clips-failed'); return; }
    clipCache.loading = true;
    audioInfo.clipsState = 'loading';
    var ok = [];
    var jobs = CLIP_FILES.map(function (file) {
      var url;
      try { url = new URL('audio/' + file, document.baseURI).href; } catch (e) { url = 'audio/' + file; }
      return window.fetch(url)
        .then(function (res) {
          if (!res.ok) throw new Error('http');
          return res.arrayBuffer();
        })
        .then(function (ab) { return decodeBuffer(ctx, ab); })
        .then(function (buf) { if (buf) ok.push(normalise(buf)); })
        .catch(noop);
    });
    clipCache.ready = Promise.all(jobs).then(function () {
      clipCache.loading = false;
      if (ok.length) { clipCache.buffers = ok; audioInfo.clipsState = 'ready'; }
      else if (ctx.state === 'closed' || state.audio.ctx !== ctx) { audioInfo.clipsState = 'idle'; } // closed mid-decode: retry on reopen
      else { clipCache.failed = true; audioInfo.clipsState = 'failed'; warnOnce('clips-failed'); }
    }, function () { clipCache.loading = false; audioInfo.clipsState = 'idle'; });
  }

  function playClip(ctx, when, turnMs) {
    var bufs = clipCache.buffers;
    var buf = bufs[Math.floor(Math.random() * bufs.length)];
    var src = ctx.createBufferSource();
    src.buffer = buf;
    var rate = buf.duration / (turnMs / 1000);
    src.playbackRate.value = Math.max(0.92, Math.min(1.08, rate));
    var g = ctx.createGain();
    g.gain.value = Math.min(GAIN_MAX, GAIN_MAX * rand(0.9, 1.0));
    src.connect(g);
    g.connect(ctx.destination);
    src.start(when);
  }

  /* Paper rustle: swish sweep + crinkle grains + soft thump. Swish lasts 0.65 * turnMs. */
  function playSynth(ctx, when, turnMs) {
    var now = when;
    var rate = ctx.sampleRate;
    var swishDur = 0.65 * turnMs / 1000;
    var nLen = Math.floor(rate * (swishDur + 0.4));
    var nbuf = ctx.createBuffer(1, nLen, rate);
    var nd = nbuf.getChannelData(0);
    for (var i = 0; i < nLen; i++) nd[i] = Math.random() * 2 - 1;

    var master = ctx.createGain();
    master.gain.value = Math.min(GAIN_MAX, 0.8);
    var lp = ctx.createBiquadFilter();
    lp.type = 'lowpass';
    lp.frequency.value = 9000;
    master.connect(lp);
    lp.connect(ctx.destination);

    var j = function () { return rand(0.85, 1.15); };

    var sw = ctx.createBufferSource();
    sw.buffer = nbuf;
    var bp = ctx.createBiquadFilter();
    bp.type = 'bandpass';
    bp.Q.value = 0.8;
    bp.frequency.setValueAtTime(900 * j(), now);
    bp.frequency.exponentialRampToValueAtTime(4200 * j(), now + swishDur * 0.45);
    bp.frequency.exponentialRampToValueAtTime(1800 * j(), now + swishDur);
    var sg = ctx.createGain();
    sg.gain.setValueAtTime(0.0001, now);
    sg.gain.linearRampToValueAtTime(0.3, now + 0.008);
    sg.gain.exponentialRampToValueAtTime(0.001, now + swishDur);
    sw.connect(bp); bp.connect(sg); sg.connect(master);
    sw.start(now);
    sw.stop(now + swishDur + 0.02);

    var grains = 6 + Math.floor(Math.random() * 5);
    for (var k = 0; k < grains; k++) {
      var t = now + rand(0.02, swishDur * 0.9);
      var gd = rand(0.004, 0.012);
      var gs = ctx.createBufferSource();
      gs.buffer = nbuf;
      var hp = ctx.createBiquadFilter();
      hp.type = 'highpass';
      hp.frequency.value = 3000;
      var gg = ctx.createGain();
      var peak = rand(0.06, 0.16);
      gg.gain.setValueAtTime(0.0001, t);
      gg.gain.linearRampToValueAtTime(peak, t + gd * 0.25);
      gg.gain.linearRampToValueAtTime(0, t + gd);
      gs.connect(hp); hp.connect(gg); gg.connect(master);
      gs.start(t, Math.random() * 0.3);
      gs.stop(t + gd + 0.005);
    }

    var tt = now + swishDur - 0.05;
    var osc = ctx.createOscillator();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(70, tt);
    osc.frequency.linearRampToValueAtTime(55, tt + 0.09);
    var tg = ctx.createGain();
    tg.gain.setValueAtTime(0.0001, tt);
    tg.gain.linearRampToValueAtTime(0.18, tt + 0.01);
    tg.gain.linearRampToValueAtTime(0, tt + 0.09);
    osc.connect(tg); tg.connect(master);
    osc.start(tt);
    osc.stop(tt + 0.1);
  }

  function schedule(ctx, turnMs) {
    var when = ctx.currentTime + START_DELAY;
    try {
      if (clipCache.buffers.length) { playClip(ctx, when, turnMs); audioInfo.lastPlay = 'clip'; }
      else { playSynth(ctx, when, turnMs); audioInfo.lastPlay = 'synth'; }
      audioInfo.plays++;
    } catch (e) { warnOnce('not-running'); }
  }

  var sound = {
    /* Call synchronously from a user gesture. Creates and resumes the context. Never throws. */
    unlock: function () {
      var ctx = state.audio.ctx;
      if (!ctx || ctx.state === 'closed') {
        ctx = null;
        state.audio.ctx = null;
        try {
          var Ctor = window.AudioContext || window.webkitAudioContext;
          if (!Ctor) { warnOnce('no-webaudio'); return; }
          ctx = state.audio.ctx = new Ctor();
        } catch (e) {
          state.audio.ctx = null;
          warnOnce('no-webaudio');
          return;
        }
      }
      sound.ensureRunning();
      try { ensureClips(ctx); } catch (e1) { /* ignore */ }
    },

    ensureRunning: function () {
      var ctx = state.audio.ctx;
      if (!ctx) return null;
      if (ctx.state === 'suspended' && typeof ctx.resume === 'function') {
        try {
          var p = ctx.resume();
          if (p && p.catch) p.catch(function () { warnOnce('resume-failed'); });
          return p || null;
        } catch (e) { warnOnce('resume-failed'); }
      }
      return null;
    },

    /* Kept for the existing call sites. */
    init: function () { sound.unlock(); },

    /* kind: 'turn' | 'open' | 'close'. Silent no-op when off or unsupported. */
    play: function (kind, turnMs) {
      if (state.audio.muted) return;
      var ctx = state.audio.ctx;
      if (!ctx) { warnOnce('no-context'); return; }
      var ms = turnMs > 0 ? turnMs : TURN_MS;
      try {
        if (ctx.state === 'running') { schedule(ctx, ms); return; }
        var p = sound.ensureRunning();
        if (p && p.then) {
          p.then(function () {
            if (ctx.state === 'running') schedule(ctx, ms); else warnOnce('not-running');
          }, noop);
        } else {
          warnOnce('not-running');
        }
      } catch (e) { warnOnce('not-running'); }
    },

    setMuted: function (m) {
      state.audio.muted = !!m;
      syncSoundBtn();
    },

    /* Closes the audio context on exit. Decoded buffers stay cached. */
    dispose: function () {
      var ctx = state.audio && state.audio.ctx;
      state.audio.ctx = null;
      if (ctx && typeof ctx.close === 'function') {
        try { var p = ctx.close(); if (p && p.catch) p.catch(noop); } catch (e) { /* ignore */ }
      }
    }
  };

  function audioStatus() {
    var ctx = state.audio.ctx;
    return {
      ctxState: ctx ? ctx.state : 'none',
      soundOn: !state.audio.muted,
      clips: clipCache.buffers.length,
      clipsState: audioInfo.clipsState,
      lastPlay: audioInfo.lastPlay,
      plays: audioInfo.plays
    };
  }

  /* The visible text is the accessible name. No aria-pressed, no aria-label. */
  var ICON_SOUND_ON = ['M4 9 H8 L13 5 V19 L8 15 H4 Z', 'M16.5 8.5 a5 5 0 0 1 0 7', 'M19 6 a8.5 8.5 0 0 1 0 12'];
  var ICON_SOUND_OFF = ['M4 9 H8 L13 5 V19 L8 15 H4 Z', 'M17 9 L22 15', 'M22 9 L17 15'];
  function syncSoundBtn() {
    var b = state.soundBtn;
    if (!b) return;
    var on = !state.audio.muted;
    var text = on ? 'Sound on' : 'Sound off';
    b.setAttribute('data-state', on ? 'on' : 'off');
    b.removeAttribute('aria-pressed');
    b.removeAttribute('aria-label');
    while (b.firstChild) b.removeChild(b.firstChild);
    b.appendChild(iconSvg(on ? ICON_SOUND_ON : ICON_SOUND_OFF));
    b.appendChild(el('span', 'sb-sound-text', text));
  }

  function unlockSound() {
    try { sound.unlock(); } catch (e) { /* ignore */ }
  }

  function setArrowState(btn, off) {
    if (!btn) return;
    btn.disabled = off;
    if (off) btn.setAttribute('aria-disabled', 'true');
    else btn.removeAttribute('aria-disabled');
  }

  function onSoundClick() {
    sound.unlock();
    sound.setMuted(!state.audio.muted);
  }

  var EDITABLE = 'input, textarea, select, [contenteditable]:not([contenteditable="false"])';

  function onKeydown(e) {
    if (e.key === 'Escape') {
      if (state.phase !== 'open' && state.phase !== 'turning') return;
      if (state.tocOpen) {
        e.preventDefault();
        e.stopPropagation(); // closes only the TOC, never the book or another handler
        closeToc(true);
        return;
      }
      if (dialogOpen()) return;
      e.preventDefault();
      close();
      return;
    }
    var dir = e.key === 'ArrowRight' ? 1 : (e.key === 'ArrowLeft' ? -1 : 0);
    if (!dir) return;
    if (e.ctrlKey || e.metaKey || e.altKey || e.shiftKey) return;
    var t = e.target;
    if (t && t.closest && t.closest(EDITABLE)) return;
    if (state.phase !== 'open' || state.tocOpen || dialogOpen()) return;
    e.preventDefault();
    unlockSound();
    turnTo(state.current + dir);
  }

  /* ---------- horizontal scroller check (used by the drag driver, task 4.2) ---------- */

  /* True when the node or an ancestor below the stage scrolls horizontally. */
  function inHorizontalScroller(node, stop) {
    while (node && node !== stop && node.nodeType === 1) {
      if (node.scrollWidth > node.clientWidth) {
        var ox = '';
        try { ox = window.getComputedStyle(node).overflowX; } catch (e) { /* ignore */ }
        if (ox === 'auto' || ox === 'scroll') return true;
      }
      node = node.parentNode;
    }
    return false;
  }

  /* ---------- link and header clicks ---------- */

  function exitForNavigation() {
    close({ animate: false, scroll: false, focus: false });
  }

  /* Delegated on #sb-root. */
  function onRootClick(e) {
    if (e.defaultPrevented || e.button > 0) return;
    if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
    if (!a || !state.rootEl || !state.rootEl.contains(a)) return;
    var href = a.getAttribute('href') || '';
    if (href.charAt(0) !== '#' || href.length < 2) return;
    var id = href.slice(1);
    try { id = decodeURIComponent(id); } catch (err) { /* keep raw */ }
    if (id === 'catalog' || id === 'my-space') {
      exitForNavigation();
      return; // default navigation proceeds
    }
    for (var i = 0; i < state.pages.length; i++) {
      if (state.pages[i].id === id) {
        e.preventDefault();
        turnTo(i);
        return;
      }
    }
  }

  /* Capture on document: exit first, then views.js / leaderboard.js run. */
  function onDocClickCapture(e) {
    var t = e.target;
    if (!t || !t.closest) return;
    if (t.closest('[data-leaderboard-open]') || t.closest('.site-nav a[href="#catalog"]')) {
      exitForNavigation();
    }
  }

  function onVisibility() {
    if (document.hidden) finishDriver(); // jump a running turn or flip to its target
  }

  /* Leaves the mode without animation when the landing is no longer active. */
  function checkAway() {
    if (!isOpen() || landingActive()) return;
    close({ animate: false, scroll: false, focus: false });
  }

  function startAwayWatcher(signal) {
    if (typeof MutationObserver === 'function') {
      awayObserver = new MutationObserver(checkAway);
      var landing = byId('landing');
      var space = byId('my-space');
      var opts = { attributes: true, attributeFilter: ['hidden', 'style'] };
      if (landing) awayObserver.observe(landing, opts);
      if (space) awayObserver.observe(space, opts);
    }
    window.addEventListener('hashchange', checkAway, { signal: signal });
    window.addEventListener('popstate', checkAway, { signal: signal });
  }

  /* ---------- open / close ---------- */

  /* Single teardown path. Safe to call more than once. */
  function teardown(scroll, focus) {
    if (state.phase === 'normal' && !state.rootEl) return;
    try { closeToc(); } catch (e1) { /* ignore */ }
    try { cancelAnimations(); } catch (e2) { /* ignore */ }
    try { restoreSections(); } catch (e3) { /* ignore */ }
    try {
      if (state.rootEl && state.rootEl.parentNode) state.rootEl.parentNode.removeChild(state.rootEl);
    } catch (e4) { /* ignore */ }
    document.documentElement.classList.remove('sb-active');
    if (state.abort) { try { state.abort.abort(); } catch (e5) { /* ignore */ } }
    if (awayObserver) { try { awayObserver.disconnect(); } catch (e6) { /* ignore */ } }
    awayObserver = null;
    clearTimers();
    if (state.flipTimer) { clearTimeout(state.flipTimer); state.flipTimer = null; }
    try { sound.dispose(); } catch (e7) { /* ignore */ }

    state.abort = null;
    state.rootEl = null;
    state.pages = [];
    state.current = 0;
    state.liveEl = null;
    state.tocEl = null;
    state.phase = 'normal';
    syncToggle();

    if (scroll) { try { window.scrollTo(0, 0); } catch (e8) { /* ignore */ } }
    if (focus && state.toggleEl && !state.toggleEl.hidden) {
      try { state.toggleEl.focus(); } catch (e9) { /* ignore */ }
    }
  }

  function open() {
    if (isOpen() || !landingActive() || gameActive()) return;
    state.phase = 'opening';
    try {
      var root = buildBook();
      state.current = 0;
      applyPageState();
      document.body.appendChild(root);
      document.documentElement.classList.add('sb-active');

      state.abort = typeof AbortController === 'function' ? new AbortController() : { signal: undefined, abort: noop };
      var signal = state.abort.signal;
      document.addEventListener('keydown', onKeydown, { capture: true, signal: signal });
      document.addEventListener('click', onDocClickCapture, { capture: true, signal: signal });
      document.addEventListener('visibilitychange', onVisibility, { signal: signal });
      root.addEventListener('click', onRootClick, { signal: signal });
      var dragStage = root.querySelector('.sb-stage');
      if (dragStage) {
        dragStage.addEventListener('pointerdown', onDragDown, { signal: signal });
        dragStage.addEventListener('pointermove', onDragMove, { signal: signal });
        dragStage.addEventListener('pointerup', onDragUp, { signal: signal });
        dragStage.addEventListener('pointercancel', onDragCancel, { signal: signal });
        dragStage.addEventListener('lostpointercapture', onDragCancel, { signal: signal });
      }
      window.addEventListener('blur', onDragBlur, { signal: signal });
      startAwayWatcher(signal);
      state.prevBtn.addEventListener('click', function () { unlockSound(); turnTo(state.current - 1); }, { signal: signal });
      state.nextBtn.addEventListener('click', function () { unlockSound(); turnTo(state.current + 1); }, { signal: signal });
      state.tocBtn.addEventListener('click', openToc, { signal: signal });
      state.soundBtn.addEventListener('click', onSoundClick, { signal: signal });
      syncSoundBtn();
      syncToggle();

      // Plays at once: a recorded clip when decoded, the synth otherwise.
      sound.play('open');

      function entered() {
        if (state.phase !== 'opening' || state.rootEl !== root) return; // closed meanwhile
        root.classList.remove('is-entering');
        state.phase = 'open';
        state.current = 0;
        applyPageState();
        var h = state.pages[0] && state.pages[0].el.querySelector('h1');
        if (h) { try { h.focus({ preventScroll: true }); } catch (e) { /* ignore */ } }
        announce('Page 1 of ' + state.pages.length + ': Cover');
        syncToggle();
      }

      if (reducedMotion()) {
        entered();
      } else {
        // Fade and rise: start hidden and 12 px low, then let the CSS transition run.
        root.classList.add('is-entering');
        void root.offsetWidth; // commit the hidden state, then drop the class so it transitions
        root.classList.remove('is-entering');
        addTimer(entered, ENTER_MS + 20);
      }
    } catch (err) {
      teardown(false, false);
    }
  }

  /* opts: { animate, scroll, focus }, each defaults to true. Navigation exits
   * pass false for all three. */
  function close(opts) {
    if (state.phase === 'normal') return;
    opts = opts || {};
    var scroll = opts.scroll !== false;
    var focus = opts.focus !== false;
    var animate = opts.animate !== false && !reducedMotion();

    if (state.phase === 'closing' && animate) return; // keep the running close flip

    // Cut any running turn, drag or entrance short and close the TOC.
    try { closeToc(); } catch (e0) { /* ignore */ }
    clearTimers();
    cancelAnimations();
    resetPageStyles();
    if (!animate || !state.rootEl) { teardown(scroll, focus); return; }

    state.phase = 'closing';
    // Show whichever page was current (a cut-short turn lands on its target).
    applyPageState();
    syncToggle();
    var root = state.rootEl;
    function done() {
      if (state.phase === 'closing' && state.rootEl === root) teardown(scroll, focus);
    }
    try {
      sound.play('close');
      root.classList.remove('is-entering');
      root.classList.add('is-leaving');
      addTimer(done, LEAVE_MS + 20);
    } catch (e) {
      done();
    }
  }
  /* ---------- page turning ---------- */

  function clampIndex(i) {
    var max = state.pages.length - 1;
    if (typeof i !== 'number' || i !== i) return state.current;
    i = Math.round(i);
    return i < 0 ? 0 : (i > max ? max : i);
  }

  /* Single entry point for every page change. Ignored unless the book is open. */
  function turnTo(index, opts) {
    if (state.phase !== 'open' || !state.pages.length) return;
    var target = clampIndex(index);
    if (target === state.current) return;
    var from = state.current;
    state.phase = 'turning';
    state.turnFrom = from;
    state.turnOpts = opts || {};
    state.current = target;
    sound.play('turn');
    var p;
    try { p = playTurnAnimation(from, target); } catch (e) { p = Promise.resolve(); }
    p.then(noop, noop).then(function () { finishTurn(from, target); });
  }

  /* ---------- turn renderer ----------
   * One renderer serves every turn. A "rig" names the elements involved:
   *   { turner, under, shadow, reduced, layers }
   * turner: the element that rotates about the left spine (a page, or the cover lid)
   * under:  the element revealed beneath it (optional; lid flips may omit it)
   * shadow: the cast-shadow element on the page beneath (optional)
   * p runs 0 (flat) to 1 (fully turned). A backward turn drives p from 1 down to 0
   * on the previous page, so the same mapping works in both directions.
   * The drag driver (task 4.2) calls prepareRig() then setProgress() from the
   * pointer, then animateTo() from the current p. The cover flip (task 2.4) calls
   * prepareRig() with the lid as turner. Only style.transform and style.opacity
   * are written per frame. */

  var TURN_MS = 880;           // full turn, inside the 800 to 1000 ms range
  var TURN_MIN_MS = 280;       // shortest continuation after a drag
  var TURN_MAX_MS = 1000;
  var ENTER_MS = 280;
  var LEAVE_MS = 200;

  /* Cubic-bezier easing (slow start, accelerate, settle). */
  function makeBezier(x1, y1, x2, y2) {
    function coord(t, a, b) {
      var s = 1 - t;
      return 3 * s * s * t * a + 3 * s * t * t * b + t * t * t;
    }
    return function (x) {
      if (x <= 0) return 0;
      if (x >= 1) return 1;
      var lo = 0, hi = 1, t = x;
      for (var i = 0; i < 24; i++) {
        t = (lo + hi) / 2;
        if (coord(t, x1, x2) < x) lo = t; else hi = t;
      }
      return coord(t, y1, y2);
    };
  }
  var turnEase = makeBezier(0.45, 0.05, 0.2, 1);

  function childByClass(parent, cls) {
    if (!parent) return null;
    var kids = parent.children;
    for (var i = 0; i < kids.length; i++) {
      if (kids[i].classList && kids[i].classList.contains(cls)) return kids[i];
    }
    return null;
  }

  /* ---------- snapshot (the Turner's inert face) ---------- */

  var SNAP_MEDIA = 'iframe, video, audio, canvas, object, embed';
  var SNAP_FOCUSABLE = 'a, button, input, select, textarea, summary, [tabindex]';

  function inSvg(node) {
    for (var n = node; n && n.nodeType === 1; n = n.parentNode) {
      if (n.namespaceURI === SVG_NS && n.localName === 'svg') return true;
    }
    return false;
  }

  /* Builds an inert copy of the page face for the Strip rig. Returns the clone
   * (not attached) or null on any failure, so the caller can crossfade instead.
   * The clone carries _sbScroll, the live scroll offset; call
   * applySnapshotScroll(clone) once it is in the document, because scrollTop
   * only sticks after layout.
   * Ids stay only inside svg: the duplicate wordmark ids are inert and live for
   * one turn, and their <use href="#..."> and url(#...) references keep resolving
   * to the permanent originals. */
  function makeSnapshot(page) {
    var started = false;
    try {
      var src = page && page.querySelector ? page.querySelector('.sb-page-front') : null;
      if (!src) return null;
      var perf = window.performance;
      if (perf && perf.mark) { perf.mark('sb-build-start'); started = true; }

      var W = src.offsetWidth, H = src.offsetHeight;
      var srcScroll = src.querySelector('.sb-page-scroll');
      var st = srcScroll ? srcScroll.scrollTop : 0;
      var hasBar = !!(srcScroll && srcScroll.offsetWidth - srcScroll.clientWidth > 0);

      // Measure media before cloning (same document order as in the clone).
      var srcMedia = src.querySelectorAll(SNAP_MEDIA);
      var sizes = [];
      var i;
      for (i = 0; i < srcMedia.length; i++) {
        sizes.push({ w: srcMedia[i].offsetWidth, h: srcMedia[i].offsetHeight });
      }

      var clone = src.cloneNode(true);

      var media = clone.querySelectorAll(SNAP_MEDIA);
      for (i = 0; i < media.length; i++) {
        var m = media[i];
        var ph = document.createElement('div');
        ph.className = 'sb-snap-media';
        var sz = sizes[i] || { w: 0, h: 0 };
        ph.style.width = sz.w + 'px';
        ph.style.height = sz.h + 'px';
        if (m.parentNode) m.parentNode.replaceChild(ph, m);
      }

      var scripts = clone.querySelectorAll('script');
      for (i = 0; i < scripts.length; i++) {
        if (scripts[i].parentNode) scripts[i].parentNode.removeChild(scripts[i]);
      }

      var all = [clone].concat(Array.prototype.slice.call(clone.querySelectorAll('*')));
      for (i = 0; i < all.length; i++) {
        var n = all[i];
        if (n.hasAttribute('id') && !inSvg(n)) n.removeAttribute('id');
        var attrs = n.attributes;
        for (var a = attrs.length - 1; a >= 0; a--) {
          var name = attrs[a].name;
          if (name.indexOf('data-') === 0 || name.indexOf('on') === 0 ||
              name === 'autoplay' || name === 'aria-labelledby' ||
              name === 'aria-describedby' || name === 'aria-controls') {
            n.removeAttribute(name);
          }
        }
      }

      clone.setAttribute('aria-hidden', 'true');
      clone.setAttribute('inert', '');
      var focusables = clone.querySelectorAll(SNAP_FOCUSABLE);
      for (i = 0; i < focusables.length; i++) focusables[i].setAttribute('tabindex', '-1');

      clone.style.width = W + 'px';
      clone.style.height = H + 'px';

      // A scrollbar on the live page takes width; keep one so text wraps the same.
      var cs = clone.querySelector('.sb-page-scroll');
      if (cs) cs.style.overflow = hasBar ? 'hidden scroll' : 'hidden';
      clone._sbScroll = st;

      if (started) {
        perf.mark('sb-build-end');
        if (perf.measure) perf.measure('sb-build', 'sb-build-start', 'sb-build-end');
      }
      return clone;
    } catch (e) {
      return null;
    }
  }

  /* Reproduces the live scroll offset on an attached snapshot. */
  function applySnapshotScroll(clone) {
    if (!clone || !clone.querySelector) return;
    var cs = clone.querySelector('.sb-page-scroll');
    if (cs) cs.scrollTop = clone._sbScroll || 0;
  }

  function bookEl() {
    return state.rootEl ? state.rootEl.querySelector('.sb-book') : null;
  }

  /* ---------- Strip rig ----------
   * The turning page is a chain of N vertical Strips. Strip i hangs on the right
   * edge of Strip i-1 and carries its own slice of a Snapshot. Strip 0 rotates
   * about the spine by the hinge angle A; every later Strip adds a small relative
   * angle (the Bend), so the page curves instead of swinging as one card.
   * Opacity is written on the clip leaves, never on the preserve-3d chain,
   * because opacity on a 3D ancestor would flatten the whole rig. */

  var MAX_ANGLE = 165;      // hinge angle at p = 1
  var BEND_MAX = 7;         // per-Strip relative angle at p = 0.5, degrees
  var SHADE_FRONT = 0.42;   // shade as a Strip turns away from the light
  var SHADE_BACK = 0.3;
  var HI_FRONT = 0.32;      // highlight band near 40 degrees
  var HI_BACK = 0.22;
  var FADE_START = 0.88;    // the turner fades out over the last 12 percent
  var STRIPS_WIDE = 12;
  var STRIPS_NARROW = 8;
  var NARROW_PX = 700;
  var ANGLE_CAP = 178;
  var SHADOW_PEAK = 0.35;
  var DEG = Math.PI / 180;

  function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

  /* Builds the nested Strips inside .sb-turner from the page's Snapshot.
   * Returns { strips, turnerEl } or null when no Snapshot can be made. */
  function buildTurner(page) {
    var turnerEl = state.rootEl ? state.rootEl.querySelector('.sb-turner') : null;
    if (!turnerEl) return null;
    var snap = makeSnapshot(page);
    if (!snap) return null;
    var W = parseFloat(snap.style.width) || turnerEl.offsetWidth;
    var N = W < NARROW_PX ? STRIPS_NARROW : STRIPS_WIDE;
    var segW = Math.floor(W / N);
    var strips = [];
    var parent = turnerEl;
    var perf = window.performance;
    if (perf && perf.mark) perf.mark('sb-build-start');

    for (var i = 0; i < N; i++) {
      var w = i === N - 1 ? W - segW * (N - 1) : segW;
      var clipW = Math.min(W - i * segW, w + 1); // 1 px overlap hides hairline seams
      var seg = el('div', 'sb-seg');
      seg.style.left = i === 0 ? '0px' : (segW + 'px');
      seg.style.willChange = 'transform';

      var front = el('div', 'sb-seg-front');
      front.style.width = clipW + 'px';
      var content = el('div', 'sb-seg-content');
      content.style.width = W + 'px';
      content.style.transform = 'translateX(' + (-i * segW) + 'px)';
      var face;
      if (i === 0) face = snap;
      else {
        face = snap.cloneNode(true);
      }
      face._sbScroll = snap._sbScroll;
      content.appendChild(face);
      front.appendChild(content);
      var fL = addLights(front, false);

      var back = el('div', 'sb-seg-back');
      back.style.width = clipW + 'px';
      back.style.backgroundPositionX = '0px, ' + (((clipW + i * segW) % 26 + 26) % 26) + 'px';
      var bL = addLights(back, true);

      seg.appendChild(front);
      seg.appendChild(back);
      parent.appendChild(seg);
      parent = seg;
      strips.push({ seg: seg, front: front, back: back, fL: fL, bL: bL, face: face });
    }
    // Scroll offsets only stick once the clones are attached and laid out.
    for (var s = 0; s < strips.length; s++) applySnapshotScroll(strips[s].face);

    if (perf && perf.mark) {
      perf.mark('sb-build-end');
      if (perf.measure) perf.measure('sb-build', 'sb-build-start', 'sb-build-end');
    }
    return { strips: strips, turnerEl: turnerEl };
  }

  function clearTurner(turnerEl) {
    if (!turnerEl) return;
    while (turnerEl.firstChild) turnerEl.removeChild(turnerEl.firstChild);
  }

  /* Gets the elements ready for a turn and makes them the active rig.
   * `turner` is the page that bends; `under` is the page revealed beneath it.
   * Reduced_Motion (or a failed Snapshot) falls back to a plain crossfade. */
  function prepareRig(turner, under, opts) {
    releaseRig();
    var book = bookEl();
    var reduced = !!(opts && opts.reduced != null ? opts.reduced : reducedMotion());
    var rig = {
      turner: turner,
      under: under || null,
      shadow: null,
      reduced: reduced,
      strips: null,
      turnerEl: null,
      hidden: false,
      lastFade: -1,
      p: 0
    };
    if (!reduced) {
      var built = buildTurner(turner);
      if (built) {
        rig.strips = built.strips;
        rig.turnerEl = built.turnerEl;
      } else {
        rig.reduced = true; // no Snapshot: crossfade instead
      }
    }
    if (under) {
      under.classList.add('is-under');
      under.style.zIndex = '1';
    }
    turner.classList.add('is-turning');
    if (rig.strips) {
      // Same frame: the live page goes away and the Turner takes its place.
      // With nothing beneath (edge drag) the live page stays, identical below.
      if (under) { turner.style.visibility = 'hidden'; rig.hidden = true; }
      if (book && !(opts && opts.noShadow)) rig.shadow = childByClass(childByClass(book, 'sb-pages'), 'sb-under-shadow');
    } else {
      turner.style.zIndex = '3';
    }
    state.rig = rig;
    return rig;
  }

  /* Clears every inline style, class and Strip the renderer wrote. */
  function releaseRig() {
    var rig = state.rig;
    state.rig = null;
    if (!rig) return;
    clearTurner(rig.turnerEl);
    var els = [rig.turner, rig.under];
    for (var i = 0; i < els.length; i++) {
      var n = els[i];
      if (!n) continue;
      n.classList.remove('is-turning', 'is-under');
      n.style.transform = '';
      n.style.opacity = '';
      n.style.zIndex = '';
      n.style.visibility = '';
      n.style.willChange = '';
    }
    if (rig.shadow) {
      rig.shadow.style.transform = '';
      rig.shadow.style.opacity = '';
    }
  }

  /* Six overlays per face: a flat shade and highlight, plus a gradient of each
   * toward either edge. Opacities are written so every seam meets its neighbour
   * at the same value, which removes the stepped banding of flat facets.
   * mirror: the back face is rotated 180deg, so its local left is the Strip's right. */
  function addLights(face, mirror) {
    function mk(cls) { var d = el('div', 'sb-seg-light ' + cls); face.appendChild(d); return d; }
    var toR = mirror ? 'sb-gl' : 'sb-gr';
    var toL = mirror ? 'sb-gr' : 'sb-gl';
    return {
      lo: mk('sb-lo'), loR: mk('sb-lo ' + toR), loL: mk('sb-lo ' + toL),
      hi: mk('sb-hi'), hiR: mk('sb-hi ' + toR), hiL: mk('sb-hi ' + toL)
    };
  }

  /* Shade (black) and highlight (white) for an absolute angle in degrees, on the
   * face that is visible at that angle. Both are 0 at theta = 0. */
  function shadeAt(theta) {
    var c = Math.cos(theta * DEG);
    return theta < 90 ? SHADE_FRONT * (1 - c) : SHADE_BACK * (1 + c);
  }
  function highlightAt(theta) {
    return theta < 90
      ? HI_FRONT * Math.max(0, 1 - Math.abs(theta - 40) / 22)
      : HI_BACK * Math.max(0, 1 - Math.abs(theta - 140) / 22);
  }

  /* Writes a left-to-right ramp a -> b as flat base + one edge gradient. */
  function writeRamp(flat, toR, toL, a, b) {
    var base = Math.min(a, b);
    var d = Math.abs(b - a) / Math.max(0.05, 1 - base);
    flat.style.opacity = base.toFixed(3);
    toR.style.opacity = (b > a ? d : 0).toFixed(3);
    toL.style.opacity = (a > b ? d : 0).toFixed(3);
  }

  function zeroLights(L) {
    L.lo.style.opacity = '0'; L.loR.style.opacity = '0'; L.loL.style.opacity = '0';
    L.hi.style.opacity = '0'; L.hiR.style.opacity = '0'; L.hiL.style.opacity = '0';
  }

  /* Absolute angle of each Strip for progress p. The bend is centred on the
   * page: Strips near the spine trail and Strips near the free edge lead, so
   * the sheet rolls over like paper lifted by its edge. */
  function stripAngles(p, n, out) {
    var A = MAX_ANGLE * (0.85 * p + 0.15 * p * p);
    var bend = BEND_MAX * Math.sin(Math.PI * p);
    var mid = (n - 1) / 2;
    for (var i = 0; i < n; i++) out[i] = clamp(A + (i - mid) * bend, 0, ANGLE_CAP);
    return A;
  }

  var anglesBuf = [];

  /* Writes the whole visual state for progress p. Only transform and opacity. */
  function setProgress(p, rig) {
    rig = rig || state.rig;
    if (!rig || !rig.turner) return;
    p = p < 0 ? 0 : (p > 1 ? 1 : (p === p ? p : 0));
    rig.p = p;
    state.p = p;

    if (!rig.strips) { // Reduced_Motion or Snapshot failure: crossfade
      rig.turner.style.opacity = String(1 - p);
      return;
    }

    var strips = rig.strips;
    var n = strips.length;
    var th = anglesBuf;
    var A = stripAngles(p, n, th);
    var fade = p > FADE_START ? Math.max(0, (1 - p) / (1 - FADE_START)) : 1;
    var fadeStr = fade >= 1 ? '' : fade.toFixed(3);
    var writeFade = fadeStr !== rig.lastFade;
    rig.lastFade = fadeStr;

    var prev = 0;
    for (var i = 0; i < n; i++) {
      var s = strips[i];
      var t = th[i];
      s.seg.style.transform = 'rotateY(' + (-(t - prev)).toFixed(2) + 'deg)';
      prev = t;

      // Seam values: the average with the neighbour on each side, so adjacent
      // Strips meet at the same light level.
      var tl = i === 0 ? t : (th[i - 1] + t) / 2;
      var tr = i === n - 1 ? t : (th[i + 1] + t) / 2;
      // Both faces get the same light. The perspective origin is at the spine, so
      // a Strip far from it still shows its front face a little past 90 degrees;
      // lighting only one face left that Strip unshaded (a white band).
      var sh0 = shadeAt(tl), sh1 = shadeAt(tr), hi0 = highlightAt(tl), hi1 = highlightAt(tr);
      writeRamp(s.fL.lo, s.fL.loR, s.fL.loL, sh0, sh1);
      writeRamp(s.fL.hi, s.fL.hiR, s.fL.hiL, hi0, hi1);
      writeRamp(s.bL.lo, s.bL.loR, s.bL.loL, sh0, sh1);
      writeRamp(s.bL.hi, s.bL.hiR, s.bL.hiL, hi0, hi1);

      if (writeFade) {
        s.front.style.opacity = fadeStr;
        s.back.style.opacity = fadeStr;
      }
    }

    if (rig.shadow) {
      var sh = Math.sin(Math.PI * Math.pow(p, 0.85));
      rig.shadow.style.opacity = (SHADOW_PEAK * Math.max(0, sh) * fade).toFixed(3);
      // The shadow covers the part of the page beneath that the sheet still hangs over.
      var reach = Math.max(0.15, Math.cos(Math.min(90, th[n - 1]) * DEG) * 0.6 + 0.4 * Math.cos(Math.min(90, A) * DEG));
      rig.shadow.style.transform = 'scaleX(' + reach.toFixed(3) + ')';
    }
    if (rig.under) rig.under.style.transform = 'scale(' + (0.985 + 0.015 * p).toFixed(4) + ')';
  }

  /* ---------- timed driver ---------- */

  function hasRaf() { return typeof window.requestAnimationFrame === 'function'; }

  /* Stops the running loop without moving p. Its promise resolves (false). */
  function cancelDriver() {
    var d = state.driver;
    state.driver = null;
    if (!d) return;
    if (d.raf != null && typeof window.cancelAnimationFrame === 'function') {
      try { window.cancelAnimationFrame(d.raf); } catch (e) { /* ignore */ }
    }
    d.raf = null;
    d.resolve(false);
  }

  /* Jumps a running turn to its target and settles it. */
  function finishDriver() {
    var d = state.driver;
    if (d) d.finish();
  }

  /* Eases p from fromP to target on the active rig. Resolves true when the
   * target is reached, false when cancelled. ms is optional: full turns pass
   * TURN_MS, and a continuation after a drag derives it from the distance. */
  function animateTo(target, fromP, ms) {
    cancelDriver();
    var rig = state.rig;
    if (fromP == null) fromP = rig ? rig.p : 0;
    if (ms == null) {
      ms = Math.round(TURN_MS * Math.abs(target - fromP));
      ms = Math.max(TURN_MIN_MS, Math.min(TURN_MAX_MS, ms));
    }
    if (rig && rig.reduced) ms = REDUCED_MS;

    return new Promise(function (resolve) {
      var d = { raf: null, resolve: resolve };
      function finish() {
        if (state.driver !== d) return;
        state.driver = null;
        if (d.raf != null && typeof window.cancelAnimationFrame === 'function') {
          try { window.cancelAnimationFrame(d.raf); } catch (e) { /* ignore */ }
        }
        d.raf = null;
        setProgress(target, rig);
        resolve(true);
      }
      d.finish = finish;
      state.driver = d;

      if (!rig || document.hidden || !hasRaf() || !(ms > 0)) { finish(); return; }

      setProgress(fromP, rig);
      var t0 = null;
      function frame(ts) {
        if (state.driver !== d) return;
        if (t0 === null) t0 = ts;
        var t = (ts - t0) / ms;
        if (t >= 1) { finish(); return; }
        setProgress(fromP + (target - fromP) * turnEase(t), rig);
        d.raf = window.requestAnimationFrame(frame);
      }
      d.raf = window.requestAnimationFrame(frame);
    });
  }

  /* Runs the one turn between two pages through the renderer. A forward turn
   * rotates the current page (p 0 to 1). A backward turn rotates the previous
   * page back down (p 1 to 0). Under Reduced_Motion the current page crossfades
   * out over the target in both directions. */
  function playTurnAnimation(fromIdx, toIdx) {
    var fromEl = state.pages[fromIdx].el;
    var toEl = state.pages[toIdx].el;
    var forward = toIdx > fromIdx;
    var reduced = reducedMotion();
    var rig, start, end;

    if (reduced) {
      rig = prepareRig(fromEl, toEl, { reduced: true });
      start = 0; end = 1;
    } else if (forward) {
      rig = prepareRig(fromEl, toEl);
      start = 0; end = 1;
    } else {
      rig = prepareRig(toEl, fromEl);
      start = 1; end = 0;
    }
    setProgress(start, rig);
    return animateTo(end, start, reduced ? REDUCED_MS : TURN_MS);
  }

  function pageHeading(page) {
    return page.querySelector('h1') || page.querySelector('h2');
  }

  function focusHeading(page) {
    var h = pageHeading(page);
    if (!h) return;
    var temp = !h.hasAttribute('tabindex');
    if (temp) {
      h.setAttribute('tabindex', '-1');
      h.addEventListener('blur', function () { h.removeAttribute('tabindex'); }, { once: true });
    }
    try { h.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
  }

  /* Settles the book after a turn: clears turn styles, updates inert state,
   * page counter, buttons, live region and focus. */
  function finishTurn(fromIdx, toIdx) {
    if (state.phase !== 'turning' || !state.rootEl) return;
    cancelAnimations(); // stop the driver and any leftover animation first
    releaseRig();       // clears transform, opacity, z-index and will-change

    for (var i = 0; i < state.pages.length; i++) {
      var pe = state.pages[i].el;
      pe.classList.remove('is-under', 'is-turning');
      pe.style.zIndex = '';
      pe.style.visibility = '';
      pe.style.willChange = '';
      pe.style.transform = '';
      pe.style.opacity = '';
    }

    state.current = toIdx;
    applyPageState();

    var total = state.pages.length;
    var page = state.pages[toIdx];
    var edge = state.rootEl.querySelector('.sb-stack-edge');
    if (edge) edge.setAttribute('data-layers', String(stackLayers(toIdx, total)));
    if (state.counterEl) state.counterEl.textContent = (toIdx + 1) + ' / ' + total;
    setArrowState(state.prevBtn, toIdx <= 0);
    setArrowState(state.nextBtn, toIdx >= total - 1);

    announce('Page ' + (toIdx + 1) + ' of ' + total + ': ' + page.title);
    state.phase = 'open';
    focusHeading(page.el);
  }

  /* ---------- drag-to-peel driver ----------
   * Pointer events on .sb-stage. The drag reuses prepareRig/setProgress for the
   * live follow, then animateTo for the continuation or snap back, and a
   * committed drag ends in finishTurn like every other turn. */

  var DRAG_START_PX = 10;
  var DRAG_RATIO = 1.5;
  var DRAG_SPAN = 0.85;        // share of the stage width that is a full peel
  var DRAG_COMMIT = 0.3;
  var DRAG_EDGE_MAX = 0.15;
  var FLICK_SPEED = 0.4;       // px per ms
  var FLICK_MIN_PX = 50;
  var FLICK_WINDOW_MS = 80;
  var DRAG_IGNORE = 'a, button, input, select, textarea, summary, [contenteditable]:not([contenteditable="false"])';

  function dragNow() {
    return (window.performance && performance.now) ? performance.now() : Date.now();
  }

  /* Drops any drag state and pending frame. Never touches the rig. */
  function dragReset() {
    var d = state.drag;
    state.drag = null;
    if (!d) return;
    if (d.raf != null && typeof window.cancelAnimationFrame === 'function') {
      try { window.cancelAnimationFrame(d.raf); } catch (e) { /* ignore */ }
    }
    d.raf = null;
    if (d.captured && d.stage) {
      try { d.stage.releasePointerCapture(d.id); } catch (e2) { /* ignore */ }
    }
  }

  function onDragDown(e) {
    if (state.drag || state.phase !== 'open' || state.tocOpen) return;
    if (reducedMotion() || dialogOpen()) return;
    if (e.pointerType === 'mouse' && e.button !== 0) return;
    if (e.isPrimary === false) return;
    var stage = e.currentTarget;
    var t = e.target;
    if (t && t.closest && t.closest(DRAG_IGNORE)) return;
    if (inHorizontalScroller(t, stage)) return;
    state.drag = {
      id: e.pointerId, stage: stage, x0: e.clientX, y0: e.clientY,
      started: false, captured: false, forward: true, edge: false,
      from: state.current, target: state.current, progress: 0,
      samples: [{ t: dragNow(), x: e.clientX }], raf: null
    };
  }

  function dragBegin(d, dx) {
    d.forward = dx < 0;
    var target = d.from + (d.forward ? 1 : -1);
    d.edge = target < 0 || target >= state.pages.length;
    d.target = d.edge ? d.from : target;
    var cur = state.pages[d.from].el;
    var rig;
    if (d.edge) rig = prepareRig(cur, null);
    else if (d.forward) rig = prepareRig(cur, state.pages[d.target].el);
    else rig = prepareRig(state.pages[d.target].el, cur);
    d.rig = rig;
    d.started = true;
    state.phase = 'turning';
    try { d.stage.setPointerCapture(d.id); d.captured = true; } catch (e) { /* ignore */ }
    try {
      var sel = window.getSelection && window.getSelection();
      if (sel && sel.removeAllRanges) sel.removeAllRanges();
    } catch (e2) { /* ignore */ }
  }

  /* Rig p for a given peel progress: backward turns run p from 1 down. */
  function dragP(d, progress) {
    return (d.forward || d.edge) ? progress : 1 - progress;
  }

  function dragApply(d) {
    d.raf = null;
    if (state.drag !== d || !d.rig || state.rig !== d.rig) return;
    setProgress(dragP(d, d.progress), d.rig);
  }

  function onDragMove(e) {
    var d = state.drag;
    if (!d || e.pointerId !== d.id) return;
    var dx = e.clientX - d.x0;
    var dy = e.clientY - d.y0;
    var ax = Math.abs(dx);
    var ay = Math.abs(dy);
    if (!d.started) {
      if (ay >= DRAG_START_PX && ax <= DRAG_RATIO * ay) { state.drag = null; return; } // vertical: leave it
      if (ax < DRAG_START_PX || ax <= DRAG_RATIO * ay) return;
      if (state.phase !== 'open') { state.drag = null; return; }
      dragBegin(d, dx);
    }
    var now = dragNow();
    d.samples.push({ t: now, x: e.clientX });
    while (d.samples.length > 2 && now - d.samples[0].t > FLICK_WINDOW_MS * 2) d.samples.shift();

    var pagesEl = childByClass(bookEl(), 'sb-pages');
    var w = ((pagesEl && pagesEl.clientWidth) || d.stage.clientWidth || window.innerWidth || 1) * DRAG_SPAN;
    var along = d.forward ? -dx : dx; // movement in the drag direction
    var progress = Math.max(0, Math.min(1, along / w));
    if (d.edge && progress > DRAG_EDGE_MAX) progress = DRAG_EDGE_MAX;
    d.progress = progress;
    if (d.raf == null && hasRaf()) d.raf = window.requestAnimationFrame(function () { dragApply(d); });
    else if (!hasRaf()) dragApply(d);
    if (e.cancelable) e.preventDefault();
  }

  /* Speed in the drag direction over the last FLICK_WINDOW_MS, in px/ms. */
  function dragSpeed(d, endX) {
    var now = dragNow();
    var first = null;
    for (var i = 0; i < d.samples.length; i++) {
      if (now - d.samples[i].t <= FLICK_WINDOW_MS) { first = d.samples[i]; break; }
    }
    if (!first) return 0;
    var dt = now - first.t;
    if (dt < 1) return 0;
    var v = (endX - first.x) / dt;
    return d.forward ? -v : v;
  }

  /* Ends the drag. commitAllowed is false for cancel, lost capture and blur. */
  function dragEnd(e, commitAllowed) {
    var d = state.drag;
    if (!d) return;
    if (e && e.pointerId != null && e.pointerId !== d.id) return;
    state.drag = null;
    if (d.raf != null && typeof window.cancelAnimationFrame === 'function') {
      try { window.cancelAnimationFrame(d.raf); } catch (e0) { /* ignore */ }
    }
    d.raf = null;
    if (d.captured) { try { d.stage.releasePointerCapture(d.id); } catch (e1) { /* ignore */ } }
    if (!d.started) return;
    if (state.phase !== 'turning' || state.rig !== d.rig) return;

    var progress = d.progress;
    var commit = false;
    if (commitAllowed && !d.edge) {
      var endX = e && e.clientX != null ? e.clientX : d.x0;
      var travel = d.forward ? d.x0 - endX : endX - d.x0;
      commit = progress >= DRAG_COMMIT ||
        (dragSpeed(d, endX) >= FLICK_SPEED && travel >= FLICK_MIN_PX);
    }
    var p = dragP(d, progress);
    setProgress(p, d.rig);

    if (commit) {
      var from = d.from;
      var target = d.target;
      state.turnFrom = from;
      state.turnOpts = { drag: true };
      state.current = target;
      sound.play('turn');
      var end = d.forward ? 1 : 0;
      animateTo(end, p, Math.max(TURN_MIN_MS, Math.min(TURN_MAX_MS, Math.round(TURN_MS * Math.abs(end - p)))))
        .then(noop, noop)
        .then(function () { finishTurn(from, target); });
      return;
    }

    var back = (d.forward || d.edge) ? 0 : 1; // snap back silently
    animateTo(back, p, Math.max(TURN_MIN_MS, Math.min(TURN_MAX_MS, Math.round(TURN_MS * Math.abs(back - p)))))
      .then(function (done) {
        if (!done || state.phase !== 'turning' || state.rig !== d.rig) return;
        releaseRig();
        resetPageStyles();
        state.phase = 'open';
      }, noop);
  }

  function onDragUp(e) { unlockSound(); dragEnd(e, true); }
  function onDragCancel(e) { dragEnd(e, false); }
  function onDragBlur() { dragEnd(null, false); }

  /* ---------- wiring ---------- */

  function onToggleClick() {
    if (state.toggleEl.disabled) return;
    if (state.phase === 'normal') { sound.unlock(); open(); }
    else if (state.phase === 'open') close();
    syncToggle();
  }

  function init() {
    state.toggleEl = byId('storybook-toggle');
    if (!state.toggleEl) return;
    state.toggleEl.addEventListener('click', onToggleClick);
    watchToggle();
    syncToggle();
  }

  window.Storybook = { open: open, close: close, isOpen: isOpen, audioStatus: audioStatus };

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
