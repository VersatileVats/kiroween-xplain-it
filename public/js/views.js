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
  var catalogShown = null; // was the catalog on screen at the last apply (null before the first)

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
    current = name;
    // My Space (#my-space) covers the catalog, so it counts as leaving it too.
    var shownNow = isCatalog && location.hash !== '#my-space';
    var before = catalogShown;
    catalogShown = shownNow;
    if (before === null || before === shownNow || !window.Search) return; // first sync is left to search.js
    if (!shownNow) {
      if (typeof window.Search.leave === 'function') window.Search.leave();
      return;
    }
    // Back on the catalog: always the default listing (page 1, no search, no lens, no generator),
    // unless a new search was started on the way (a tag link), which Search.enter() keeps.
    if (window.Generator && typeof window.Generator.close === 'function') window.Generator.close();
    if (typeof window.Search.enter === 'function') window.Search.enter();
    else if (typeof window.Search.refresh === 'function') window.Search.refresh();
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
      return;
    }
    var pp = ev.target.closest('[data-pp-launch]');
    if (pp && window.PuzzledPixels) {
      ev.preventDefault();
      if (pp.getAttribute('aria-disabled') === 'true' || pp.disabled) return;
      if (window.GhostBusters && window.GhostBusters.isActive()) return;
      if (window.PuzzledPixels.isRunning()) return;
      window.PuzzledPixels.launch();
    }
  });

  sync();

  window.Views = { show: show, sync: sync, current: function () { return current; } };
})();