/* Search page and catalog grid. Uses window.Api; all API text is set via textContent. */
(function () {
  'use strict';

  var MAX_QUERY = 200;
  var LENS_LABELS = {
    visual_analogy: 'Analogy',
    eli12: 'Simple',
    technical_deep_dive: 'Deep Dive'
  };
  var LENS_ORDER = ['eli12', 'visual_analogy', 'technical_deep_dive'];
  var SOURCE_LABELS = {
    direct: 'Direct match',
    semantic: 'Semantic match'
  };

  var searchSection = document.getElementById('search-section');
  var resultsEl = document.getElementById('results');
  if (!searchSection || !resultsEl || !window.Api || !window.Cards) return;

  var searchSeq = 0;
  var pending = false;
  var activeLens = null;
  var currentQuery = null;
  // True after the user left the catalog view; the next return shows the default listing.
  // Any search or catalog load started after leaving clears it (e.g. a tag link from My Space).
  var stale = false;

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

  function sourceLabel(source) {
    return Object.prototype.hasOwnProperty.call(SOURCE_LABELS, source) ? SOURCE_LABELS[source] : String(source || '');
  }

  function errorText(e) {
    return e && e.message ? e.message : 'Something went wrong. Please try again.';
  }

  /* ---------- search form ---------- */

  var form = el('form', 'search-form');
  form.setAttribute('role', 'search');
  var input = el('input', 'search-input');
  input.type = 'search';
  input.name = 'q';
  input.id = 'search-input';
  input.maxLength = MAX_QUERY;
  input.placeholder = 'e.g. How do black holes work?';
  input.autocomplete = 'off';
  input.setAttribute('aria-label', 'Search explainers');
  var button = el('button', 'search-btn', 'Search');
  var STARTERS = ['Machine Learning', 'Black Holes', 'APIs', 'Photosynthesis'];
  button.type = 'submit';
  var loading = el('span', 'loading muted', 'Searching…');
  loading.hidden = true;
  loading.setAttribute('role', 'status');
  var formError = el('div', 'notice error', '');
  formError.hidden = true;
  form.appendChild(input);
  form.appendChild(button);
  form.appendChild(loading);
  searchSection.appendChild(form);
  searchSection.appendChild(formError);
  var chips = el('div', 'chips');
  chips.appendChild(el('span', 'chips-label', 'Try:'));
  STARTERS.forEach(function (s) {
    var c = el('button', 'chip', s);
    c.type = 'button';
    c.addEventListener('click', function () { quickSearch(s); });
    chips.appendChild(c);
  });
  var lensGroup = el('span', 'lens-filters');
  lensGroup.setAttribute('role', 'group');
  lensGroup.setAttribute('aria-label', 'Filter by style');
  var lensButtons = {};
  LENS_ORDER.forEach(function (key) {
    var b = el('button', 'chip lens-filter', LENS_LABELS[key]);
    b.type = 'button';
    b.setAttribute('aria-pressed', 'false');
    b.addEventListener('click', function () { setLens(activeLens === key ? null : key); });
    lensButtons[key] = b;
    lensGroup.appendChild(b);
  });
  chips.appendChild(lensGroup);
  searchSection.appendChild(chips);
  function setLens(key) {
    activeLens = key;
    LENS_ORDER.forEach(function (k) {
      lensButtons[k].setAttribute('aria-pressed', k === key ? 'true' : 'false');
    });
    showFormError('');
    if (currentQuery !== null) runSearch(currentQuery);
    else loadCatalog(1);
  }
  function clearFilterButton(label) {
    var b = el('button', 'show-all-btn clear-filter-btn', label);
    b.type = 'button';
    b.addEventListener('click', function () { setLens(null); });
    return b;
  }
  window.__quickSearch = quickSearch;
  function quickSearch(q) {
    if (pending) return;
    input.value = q;
    showFormError('');
    runSearch(q);
  }

  function setPending(on) {
    pending = on;
    button.disabled = on;
    loading.hidden = !on;
    form.setAttribute('aria-busy', on ? 'true' : 'false');
  }

  function showFormError(msg) {
    formError.textContent = msg || '';
    formError.hidden = !msg;
  }

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (pending) return;
    var q = input.value.trim().replace(/\s+/g, ' ');
    showFormError('');
    if (q === '') {
      loadCatalog(1);
      return;
    }
    if (q.length > MAX_QUERY) {
      showFormError('Search is limited to ' + MAX_QUERY + ' characters.');
      return;
    }
    runSearch(q);
  });

  // Clearing the field restores the full catalog. Non-empty typing returns at once, so no per-keystroke search.
  function onInputChanged() {
    if (input.value.trim() !== '') return;
    if (currentQuery === null) return;
    showFormError('');
    loadCatalog(1);
  }
  input.addEventListener('input', onInputChanged);
  input.addEventListener('search', onInputChanged);

  /* ---------- default catalog ---------- */

  var PAGE_SIZE = 6;
  var catalogPage = 1;
  var searchPage = 1;
  var lastSearch = null;

  function openItem(item, btn) {
    window.Player.open(item.id, btn);
  }

  function pageCount(total) {
    return Math.max(1, Math.ceil((Number(total) || 0) / PAGE_SIZE));
  }

  function loadingStatus(text) {
    var status = el('p', 'muted catalog-loading', text);
    status.setAttribute('role', 'status');
    return status;
  }

  async function loadCatalog(page) {
    var seq = ++searchSeq;
    stale = false;
    currentQuery = null;
    lastSearch = null;
    catalogPage = (typeof page === 'number' && page >= 1) ? Math.floor(page) : 1;
    if (catalogPage === 1) input.value = '';
    showFormError('');
    setPending(false);
    clear(resultsEl);
    resultsEl.appendChild(loadingStatus('Loading explainers\u2026'));
    try {
      var cparams = { limit: PAGE_SIZE, offset: (catalogPage - 1) * PAGE_SIZE };
      if (activeLens) cparams.lens = activeLens;
      var data = await window.Api.get('explainers', cparams);
      if (seq !== searchSeq) return;
      renderCatalog(data || {});
    } catch (e) {
      if (seq !== searchSeq) return;
      clear(resultsEl);
      var box = el('div', 'notice error');
      box.appendChild(el('span', null, errorText(e)));
      var retry = el('button', 'retry-btn', 'Try again');
      retry.type = 'button';
      retry.addEventListener('click', function () { loadCatalog(catalogPage); });
      box.appendChild(retry);
      resultsEl.appendChild(box);
    }
  }

  function renderCatalog(data) {
    clear(resultsEl);
    var items = Array.isArray(data.items) ? data.items : [];
    var total = Number(data.total) || 0;
    var pages = pageCount(total);
    if (items.length === 0 && catalogPage > 1 && total > 0) {
      loadCatalog(pages);
      return;
    }
    if (items.length === 0) {
      if (activeLens) {
        var cbox = el('div', 'empty-note');
        cbox.appendChild(el('p', null, 'No ' + lensLabel(activeLens) + ' explainer has been published yet.'));
        cbox.appendChild(clearFilterButton('Clear filter'));
        resultsEl.appendChild(cbox);
      } else {
        resultsEl.appendChild(el('p', 'empty-note', 'No explainers have been published yet.'));
      }
      return;
    }
    var gridEl = el('div', 'catalog-grid');
    var pagerEl = el('div', 'catalog-pager');
    resultsEl.appendChild(gridEl);
    resultsEl.appendChild(pagerEl);
    window.Cards.renderGrid(gridEl, items, { onOpen: openItem });
    window.Cards.renderPager(pagerEl, {
      page: catalogPage,
      pages: pages,
      onPage: function (p) { loadCatalog(p); }
    });
  }

  async function runSearch(q, page) {
    var seq = ++searchSeq;
    stale = false;
    currentQuery = q;
    searchPage = (typeof page === 'number' && page >= 1) ? Math.floor(page) : 1;
    lastSearch = null;
    setPending(true);
    clear(resultsEl);
    try {
      var sparams = { q: q };
      if (activeLens) sparams.lens = activeLens;
      var data = await window.Api.get('search', sparams);
      if (seq !== searchSeq) return;
      lastSearch = { data: data || {}, q: q };
      renderResults(lastSearch.data, q);
    } catch (e) {
      if (seq !== searchSeq) return;
      clear(resultsEl);
      resultsEl.appendChild(el('div', 'notice error', errorText(e)));
    } finally {
      if (seq === searchSeq) setPending(false);
    }
  }

  /* ---------- results ---------- */

  function sourceAction(item) {
    if (!item.source) return null;
    var row = el('div', 'card-actions');
    row.appendChild(el('span', 'badge source source-' + String(item.source).replace(/[^a-z]/g, ''), sourceLabel(item.source)));
    return row;
  }

  function renderResultsPage(gridEl, pagerEl, results) {
    var pages = pageCount(results.length);
    if (searchPage > pages) searchPage = pages;
    var start = (searchPage - 1) * PAGE_SIZE;
    window.Cards.renderGrid(gridEl, results.slice(start, start + PAGE_SIZE), {
      onOpen: openItem,
      renderActions: sourceAction
    });
    window.Cards.renderPager(pagerEl, {
      page: searchPage,
      pages: pages,
      onPage: function (p) {
        searchPage = p;
        renderResultsPage(gridEl, pagerEl, results);
      }
    });
  }

  function renderResults(data, q) {
    clear(resultsEl);
    var head = el('div', 'results-head');
    head.appendChild(el('h2', 'results-label', 'Results for \u201C' + q + '\u201D'));
    var showAll = el('button', 'show-all-btn', 'Show all explainers');
    showAll.type = 'button';
    showAll.addEventListener('click', function () { loadCatalog(1); });
    head.appendChild(showAll);
    resultsEl.appendChild(head);
    var results = Array.isArray(data.results) ? data.results : [];
    if (results.length === 0) {
      var total = Number(data.total_matches) || 0;
      if (activeLens && total > 0) {
        var ebox = el('div', 'empty-note');
        ebox.appendChild(el('p', null, 'No ' + lensLabel(activeLens) + ' explainer for this search. ' + total + ' in other styles.'));
        ebox.appendChild(clearFilterButton('Clear filter'));
        resultsEl.appendChild(ebox);
      } else {
        resultsEl.appendChild(el('p', 'empty-note', 'No existing explainer matched your search.'));
      }
    } else {
      var gridEl = el('div', 'catalog-grid');
      var pagerEl = el('div', 'catalog-pager');
      resultsEl.appendChild(gridEl);
      resultsEl.appendChild(pagerEl);
      renderResultsPage(gridEl, pagerEl, results);
    }
    if (data.has_existing_match === false) renderGeneratorOffer(q);
  }

  function renderGeneratorOffer(topic) {
    if (!window.Generator || typeof window.Generator.renderOffer !== 'function') return;
    var holder = el('div', 'generator-offer');
    resultsEl.appendChild(holder);
    try {
      window.Generator.renderOffer(holder, topic, activeLens);
    } catch (e) {
      resultsEl.removeChild(holder);
    }
  }

  // ?q=<text> in the URL (shared tag links) starts with that search.
  var startQuery = '';
  try {
    startQuery = (new URLSearchParams(window.location.search).get('q') || '').trim().slice(0, MAX_QUERY);
  } catch (e) { startQuery = ''; }
  if (startQuery) {
    input.value = startQuery;
    runSearch(startQuery);
  } else {
    loadCatalog(1);
  }

  /* ---------- default listing (Ghost Busters arena, returning to the catalog) ---------- */

  function generatorOpen() {
    var host = document.getElementById('generator');
    return !!(host && !host.hidden && host.firstChild);
  }

  /** True when the catalog shows its default listing: page 1, no query, no lens, no generator form. */
  function isDefault() {
    return currentQuery === null && !activeLens && catalogPage === 1 &&
      input.value.trim() === '' && !generatorOpen() &&
      !resultsEl.querySelector('.generator-offer');
  }

  /**
   * Drop the search keyword, lens filter, generator form and offer, and load page 1 of the
   * full catalog. Nothing is generated and no credits move. Returns the load promise.
   */
  function resetToDefault() {
    if (window.Generator && typeof window.Generator.close === 'function') window.Generator.close();
    input.value = '';
    activeLens = null;
    LENS_ORDER.forEach(function (k) { lensButtons[k].setAttribute('aria-pressed', 'false'); });
    showFormError('');
    // A shared ?q= link would bring the old search back on reload. The catalog is the view on
    // screen here, so the cleaned URL keeps #catalog (without it views.js would show the landing page).
    try {
      if (window.location.search && history.replaceState &&
          new URLSearchParams(window.location.search).has('q')) {
        history.replaceState(history.state, '', window.location.pathname + '#catalog');
      }
    } catch (e) { /* URL cleanup is best effort */ }
    return loadCatalog(1);
  }

  window.Search = {
    isDefault: isDefault,
    resetToDefault: resetToDefault,
    /** The catalog view was hidden (landing or My Space opened). */
    leave: function () { stale = true; },
    /** The catalog view is visible again: show the default listing if nothing replaced it meanwhile. */
    enter: function () {
      if (!stale) return;
      stale = false;
      resetToDefault();
    },
    /** Search the catalog for a tag and bring the results into view. */
    searchTag: function (tag) {
      var q = String(tag || '').trim().slice(0, MAX_QUERY);
      if (!q) return;
      input.value = q;
      showFormError('');
      runSearch(q);
      if (searchSection.scrollIntoView) searchSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
    },
    reload: function () {
      if (currentQuery !== null) return runSearch(currentQuery);
      return loadCatalog(1);
    },
    /** Re-run the current view state (page, lens, query) without resetting it. */
    refresh: function () {
      if (pending) return;
      if (currentQuery !== null) return runSearch(currentQuery, searchPage);
      return loadCatalog(catalogPage);
    },
    openDetail: function (id) {
      return window.Player.open(id, null);
    }
  };
})();