/*
 * One-page views for index.html. The landing page shows by default; the catalog (search,
 * generator and results) shows only when the URL hash is #catalog or a ?q= search is in the URL.
 * My Space (#my-space) is handled by myspace.js on top of either view.
 * Exposes window.Views.show(name) and window.Views.sync().
 */
(function () {
  'use strict';

  /** Publish the measured sticky header height as --header-h (used by the hero fold and scroll-margin rules). */
  function trackHeaderHeight() {
    var header = document.querySelector('.site-header');
    if (!header) return;
    var last = -1;
    function update() {
      var h = Math.round(header.getBoundingClientRect().height);
      if (h > 0 && h !== last) {
        last = h;
        document.documentElement.style.setProperty('--header-h', h + 'px');
      }
    }
    update();
    if (typeof ResizeObserver === 'function') new ResizeObserver(update).observe(header);
    else window.addEventListener('resize', update);
    window.addEventListener('load', update);
  }
  trackHeaderHeight();

  var CATALOG_HASH = '#catalog';
  var landing = document.getElementById('landing');
  var catalogParts = [document.getElementById('catalog-view'), document.querySelector('.workspace')].filter(Boolean);
  var navLink = document.querySelector('.site-nav a[href="#catalog"]');
  var current = null;

  function hasQuery() {
    try { return !!(new URLSearchParams(window.location.search).get('q') || '').trim(); } catch (e) { return false; }
  }

  function wanted() {
    if (location.hash === CATALOG_HASH) return 'catalog';
    if (location.hash === '#my-space') return current || (hasQuery() ? 'catalog' : 'landing');
    return hasQuery() && !location.hash ? 'catalog' : 'landing';
  }

  function apply(name) {
    var isCatalog = name === 'catalog';
    if (landing) landing.hidden = isCatalog;
    catalogParts.forEach(function (n) { n.hidden = !isCatalog; });
    if (navLink) {
      if (isCatalog) navLink.setAttribute('aria-current', 'page');
      else navLink.removeAttribute('aria-current');
    }
    document.title = isCatalog ? 'Catalog - xplain it!' : 'xplain it!';
    if (current !== name) window.scrollTo(0, 0);
    var previous = current;
    current = name;
    // Re-entering the catalog from another view reloads it (the first sync is left to search.js).
    if (isCatalog && previous !== null && previous !== 'catalog') {
      // Coming back to the catalog starts clean: no leftover generator form.
      if (window.Generator && typeof window.Generator.close === 'function') window.Generator.close();
      if (window.Search && typeof window.Search.refresh === 'function') window.Search.refresh();
    }
  }

  /** Show a view and put its hash in the URL (without adding a history entry when replace is true). */
  function show(name, replace) {
    var hash = name === 'catalog' ? CATALOG_HASH : '';
    var url = location.pathname + location.search + hash;
    if (location.hash !== hash) {
      if (replace && history.replaceState) history.replaceState(null, '', url);
      else if (history.pushState) history.pushState(null, '', url);
      else { location.hash = hash; return; }
      // pushState fires no hashchange; send one so My Space (myspace.js) closes if it is open.
      notifyHashChange();
      return;
    }
    apply(name);
  }

  function notifyHashChange() {
    var ev;
    try { ev = new HashChangeEvent('hashchange'); } catch (e) {
      ev = document.createEvent('Event');
      ev.initEvent('hashchange', false, false);
    }
    window.dispatchEvent(ev);
  }

  function sync() { apply(wanted()); }

  window.addEventListener('hashchange', sync);
  window.addEventListener('popstate', sync);

  // The brand/home link ("./") would reload the page; switch to the landing view in place instead.
  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return;
    var a = ev.target.closest ? ev.target.closest('a.brand, a[data-view="landing"]') : null;
    if (!a) return;
    ev.preventDefault();
    show('landing');
  });

  // Leaderboard (navbar, every view) and Ghost Busters. The floating #ghost-sign ([data-gb-launch])
  // sits outside the view containers, so view switches never hide it; GhostBusters.launch() itself
  // navigates to the catalog, and CSS hides the sign under html.gb-running. The scripts load later,
  // so look them up on click.
  document.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || !ev.target.closest) return;
    var lb = ev.target.closest('[data-leaderboard-open]');
    if (lb && window.Leaderboard) { ev.preventDefault(); window.Leaderboard.open(); return; }
    var gb = ev.target.closest('[data-gb-launch]');
    if (gb && window.GhostBusters) {
      ev.preventDefault();
      if (gb.getAttribute('aria-disabled') === 'true' || gb.disabled) return;
      window.GhostBusters.launch();
    }
  });

  sync();

  window.Views = { show: show, sync: sync, current: function () { return current; } };
})();