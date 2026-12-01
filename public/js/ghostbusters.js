/*
 * Ghost Busters game engine. Plays on top of the catalog's card grid (the Arena).
 * Exposes window.GhostBusters = { launch(), isRunning() }.
 *
 * - The whole Run is simulated in the browser. The server is only told about it twice:
 *   ghost-quest.php?action=start (before ghosts spawn) and ?action=finish (when the Run ends).
 * - Ghosts are inline SVG moved with CSS transforms from one requestAnimationFrame loop.
 * - The Session_Token lives only in a closure variable. All API text is set with textContent.
 * - No Gemini call and no paid request is made here.
 * Styles (gb-* classes) live in css/styles.css; the engine sets only the inline styles it needs to work.
 */
(function () {
  'use strict';

  var MAX_GHOSTS = 25;
  var GHOST_W = 44;
  var GHOST_H = 52;
  var HIT_POINTS = 10;
  var MISS_POINTS = 5;
  var REWARD_SCORE = 100;
  var WAVE_MS = 10000;
  var SPEED_MIN = 60;
  var SPEED_MAX = 140;
  var POINTER_SCARE_PX = 60; // Pointer_Scare_Radius
  var MISS_SCARE_PX = 150; // Miss_Scare_Radius
  var LAND_GRACE_MS = 1000; // a freshly landed ghost ignores the pointer
  var BITES_PER_CARD = 4;
  var BITE_MIN_MS = 1000;
  var BITE_MAX_MS = 2000;
  var FLEE_MIN_MS = 1500;
  var FLEE_MAX_MS = 2500;
  var JUMP_MIN_MS = 1200; // reduced motion: how often a gliding ghost jumps
  var JUMP_MAX_MS = 2000;
  var MAX_DT = 100;
  var FADE_OPACITY = 0.12; // mirrored by .gb-ghost-faded in styles.css
  var FADE_MS = [800, 1200]; // Travel_Fade duration (Game_Time)
  var FADE_GAP_MS = [3000, 5000]; // travel time between fades per ghost
  var APPROACH_RADIUS_PX = 120; // pointer distance that triggers a Dash
  var DASH_SPEED_MULT = [2, 2.5];
  var DASH_MS = [600, 900];
  var DASH_COOLDOWN_MS = 1200;
  var DASH_JUMP_PX = 160; // reduced motion: one short jump away from the pointer
  var FOCUSABLE = 'a[href], button, input, select, textarea, summary, [tabindex]';
  var LOCAL_BEST_KEY = 'xit_gb_local_best';
  var SVG_NS = 'http://www.w3.org/2000/svg';

  var run = null; // the active Run, or null
  var runSeq = 0;
  var launchBtn = null;
  var over = null; // the GAME OVER overlay state, or null
  var HIT_LINE_GAP_MS = 6000;
  var HIT_LINES = ['Gotcha!', 'Busted!', 'Begone, spirit!', 'Back to the grave!'];
  var HIT_VOICE = { interrupt: false, pitch: 0.9, rate: 1.0, volume: 1, delayMs: 180 };
  var GAMEOVER_MS = 1600;
  var GAMEOVER_FADE_MS = 250;
  var GAMEOVER_GUARD_MS = 600;
  var END_GUARD_MS = 500;

  /* ---------- sound (every call is guarded: a missing GhostSound module is harmless) ---------- */

  function snd(method, arg, arg2) {
    var S = window.GhostSound;
    if (!S || typeof S[method] !== 'function') return;
    try { S[method](arg, arg2); } catch (e) { /* sound is never required */ }
  }

  function soundMuted() {
    var S = window.GhostSound;
    try { return !S || typeof S.isMuted !== 'function' || !!S.isMuted(); } catch (e) { return true; }
  }

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function rand(min, max) { return min + Math.random() * (max - min); }

  function reducedMotion() {
    try { return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches); } catch (e) { return false; }
  }

  function currentUser() {
    return window.Auth && typeof window.Auth.current === 'function' ? window.Auth.current() : null;
  }

  /* ---------- local best (Guests and offline runs) ---------- */

  function readLocalBest() {
    try {
      var v = Math.floor(Number(window.localStorage.getItem(LOCAL_BEST_KEY)));
      return v > 0 ? v : 0;
    } catch (e) { return 0; }
  }

  function writeLocalBest(score) {
    try { window.localStorage.setItem(LOCAL_BEST_KEY, String(score)); } catch (e) { /* storage may be blocked */ }
  }

  /* ---------- SVG ghost ---------- */

  function svgEl(name, attrs) {
    var n = document.createElementNS(SVG_NS, name);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    return n;
  }

  function buildGhostSvg() {
    var svg = svgEl('svg', { viewBox: '0 0 44 52', width: String(GHOST_W), height: String(GHOST_H), 'class': 'gb-ghost-svg', focusable: 'false' });
    svg.setAttribute('aria-hidden', 'true');
    svg.appendChild(svgEl('path', {
      d: 'M4 24C4 11 12 3 22 3s18 8 18 21v24l-6-5-6 5-6-5-6 5-6-5-6 5z',
      fill: '#ffffff', stroke: '#111111', 'stroke-width': '3', 'stroke-linejoin': 'round'
    }));
    svg.appendChild(svgEl('circle', { cx: '15', cy: '22', r: '3.5', fill: '#111111' }));
    svg.appendChild(svgEl('circle', { cx: '29', cy: '22', r: '3.5', fill: '#111111' }));
    svg.appendChild(svgEl('ellipse', { cx: '22', cy: '33', rx: '4', ry: '3.2', fill: '#111111' }));
    return svg;
  }

  function buildGhostEl() {
    var g = el('div', 'gb-ghost');
    g.style.position = 'absolute';
    g.style.left = '0';
    g.style.top = '0';
    g.style.width = GHOST_W + 'px';
    g.style.height = GHOST_H + 'px';
    g.style.zIndex = '5';
    g.style.cursor = 'crosshair';
    g.style.willChange = 'transform';
    g.style.touchAction = 'none';
    g.setAttribute('aria-hidden', 'true');
    g.appendChild(buildGhostSvg());
    return g;
  }

  /* ---------- Run ---------- */

  /* ---------- Launch_Sequence: navigate, scroll, Countdown, then the Run ---------- */

  var COUNT_FROM = 3;
  var COUNT_STEP_MS = 1000;
  var GRID_WAIT_MS = 3000;
  var RESET_WAIT_MS = 8000; // after restoring the default listing the grid comes from a fresh network load
  var pre = null; // the pending launch (waiting for the grid, or counting down), or null

  // The "skip the How to play box" flag is gone: clear any value left by older versions.
  try { window.sessionStorage.removeItem('xit_gb_skip_info'); } catch (e) { /* storage may be blocked */ }

  /** The AI / video pipeline is generating, illustrating, rendering or uploading. */
  function pipelineBusy() {
    return !!(window.AppBusy && typeof window.AppBusy.isBusy === 'function' && window.AppBusy.isBusy());
  }

  /** A Puzzled Pixels Round is open (the script may be missing or load later). */
  function puzzleRunning() {
    return !!(window.PuzzledPixels && typeof window.PuzzledPixels.isRunning === 'function' &&
      window.PuzzledPixels.isRunning());
  }

  /**
   * The sign is unclickable while the pipeline is busy or a Puzzled Pixels Round is open (CSS hides a
   * disabled sign). The Puzzled Pixels launch buttons are disabled while a Ghost Busters Run is active.
   */
  function syncLaunchBtn() {
    var btn = document.getElementById('ghost-sign');
    if (btn) {
      var busy = pipelineBusy() || puzzleRunning();
      btn.disabled = busy;
      if (busy) btn.setAttribute('aria-disabled', 'true');
      else btn.removeAttribute('aria-disabled');
    }
    var active = run !== null || pre !== null || over !== null;
    var ppBtns = document.querySelectorAll('[data-pp-launch]');
    for (var i = 0; i < ppBtns.length; i++) {
      ppBtns[i].disabled = active;
      if (active) {
        ppBtns[i].setAttribute('aria-disabled', 'true');
        ppBtns[i].title = 'Finish your Ghost Busters game first.';
      } else {
        ppBtns[i].removeAttribute('aria-disabled');
        ppBtns[i].removeAttribute('title');
      }
    }
  }
  document.addEventListener('app:busy', syncLaunchBtn);
  // Run/pre-game state changes toggle html.gb-running; re-sync whenever it (or the Puzzled Pixels
  // overlay, via a click) changes.
  if (window.MutationObserver) {
    new MutationObserver(syncLaunchBtn).observe(document.documentElement,
      { attributes: true, attributeFilter: ['class'] });
  }
  document.addEventListener('click', function () { setTimeout(syncLaunchBtn, 0); });
  syncLaunchBtn();

  function launch() {
    if (run || pre || over) return;
    if (puzzleRunning()) return; // a Puzzled Pixels Round is open
    if (pipelineBusy()) return; // a generation or video render/upload is underway
    if (document.querySelector('.modal-backdrop')) return; // a dialog (End_Screen, Leaderboard, ...) is open
    launchBtn = document.getElementById('ghost-sign') || launchBtn;

    var results = document.getElementById('results');
    if (!results) return;

    var p = {
      results: results,
      arena: null,
      phase: 'waiting', // waiting -> info -> counting
      info: null,
      timers: [],
      listeners: [],
      observer: null,
      overlay: null,
      num: null,
      live: null,
      step: COUNT_FROM,
      due: 0,
      remaining: COUNT_STEP_MS,
      stepTimer: 0,
      saved: {}
    };
    pre = p;
    p.phase = 'intro';

    // The Info_Box opens on the current view: no navigation, scroll or lock until Start.
    showInfoBox(p);
  }

  /** Start path: navigate to the catalog, wait for the grid, scroll it into view, lock and count down. */
  function beginLaunch(p) {
    if (pre !== p) return;
    p.phase = 'waiting';
    snd('init'); // runs inside the Start click (a user gesture)

    // Hide the sign for the whole sequence (CSS hides it under html.gb-running).
    document.documentElement.classList.add('gb-running');
    if (launchBtn && document.activeElement === launchBtn && launchBtn.blur) launchBtn.blur();

    // Navigate to the catalog through views.js (also closes My Space).
    var V = window.Views;
    if (V && typeof V.show === 'function' && (typeof V.current !== 'function' || V.current() !== 'catalog' || location.hash === '#my-space')) {
      V.show('catalog');
    }
    if (pre !== p) return;

    // The arena is always the default listing: first 6 explainers, no search keyword, lens
    // filter, "no results" note, generator offer or generator form. Nothing is generated.
    p.gridWait = GRID_WAIT_MS;
    var S = window.Search;
    if (S && typeof S.resetToDefault === 'function' && (typeof S.isDefault !== 'function' || !S.isDefault())) {
      S.resetToDefault();
      p.gridWait = RESET_WAIT_MS;
    }

    // Listeners start after the navigation so its own hashchange does not cancel the launch.
    // hashchange and popstate fire asynchronously, so they are attached on a later task.
    preOn(p, document, 'keydown', function (ev) {
      if (ev.key === 'Escape' || ev.key === 'Esc') { ev.preventDefault(); cancelPre(p); }
    }, true);
    preLater(p, function () {
      preOn(p, window, 'hashchange', function () { cancelPre(p); }, false);
      preOn(p, window, 'popstate', function () { cancelPre(p); }, false);
    }, 0);
    preOn(p, document, 'click', function (ev) { lockClick(p, ev); }, true);
    preOn(p, document, 'visibilitychange', function () { onPreVisibility(p); }, false);

    // Live region first, so it is registered before the first number is announced.
    p.live = el('div', 'gb-announcer gb-countdown-live');
    p.live.setAttribute('aria-live', 'polite');
    p.live.setAttribute('aria-atomic', 'true');
    p.live.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;';
    document.body.appendChild(p.live);

    waitForGrid(p);
  }

  function findGrid(results) {
    var grid = results.querySelector('.card-grid');
    return grid && grid.querySelector('.card') ? grid : null;
  }

  function waitForGrid(p) {
    var done = false;
    function finish(grid) {
      if (done || pre !== p) return;
      done = true;
      if (p.observer) { p.observer.disconnect(); p.observer = null; }
      if (grid) { beginCountdown(p, grid); return; }
      cancelPre(p, true);
      showSimpleDialog('Ghost Busters', 'The catalog needs at least one card to haunt, and no explainers could be loaded right now. Please try again in a moment.');
    }
    var grid = findGrid(p.results);
    if (grid) { finish(grid); return; }
    if (typeof MutationObserver === 'function') {
      p.observer = new MutationObserver(function () {
        var g = findGrid(p.results);
        if (g) finish(g);
      });
      p.observer.observe(p.results, { childList: true, subtree: true });
    }
    preLater(p, function () { finish(findGrid(p.results)); }, p.gridWait || GRID_WAIT_MS);
  }

  function headerOffset() {
    var header = document.querySelector('.site-header');
    return header ? header.getBoundingClientRect().height : 0;
  }

  // Scrolls so the grid's top edge sits 12 px below the sticky header.
  function scrollArenaIntoView(grid, instant) {
    var target = Math.max(0, window.scrollY + grid.getBoundingClientRect().top - headerOffset() - 12);
    try {
      window.scrollTo({ top: target, behavior: (instant || reducedMotion()) ? 'auto' : 'smooth' });
    } catch (e) { window.scrollTo(0, target); }
  }

  function beginCountdown(p, grid) {
    p.arena = grid;
    p.phase = 'locked';

    // Native image drag and text selection must not start inside the Arena.
    preOn(p, document, 'dragstart', function (ev) {
      if (p.arena && ev.target instanceof Node && p.arena.contains(ev.target)) ev.preventDefault();
    }, true);
    preOn(p, document, 'selectstart', function (ev) {
      if (p.arena && ev.target instanceof Node && p.arena.contains(ev.target)) ev.preventDefault();
    }, true);

    // Locks from the first step: filters and search are inert, cards and pager are click-blocked.
    var searchSection = document.getElementById('search-section');
    if (searchSection) {
      p.saved.inert = searchSection.inert;
      p.saved.inertNode = searchSection;
      if (searchSection.contains(document.activeElement) && document.activeElement.blur) document.activeElement.blur();
      searchSection.inert = true;
      searchSection.setAttribute('data-gb-inert', '');
    }

    // An Arena re-render (new search, pagination) cancels the launch.
    if (typeof MutationObserver === 'function') {
      p.observer = new MutationObserver(function () {
        if (!p.arena.isConnected || !p.results.contains(p.arena)) cancelPre(p);
      });
      p.observer.observe(p.results, { childList: true, subtree: true });
    }

    scrollArenaIntoView(grid, false);

    startCount(p);
  }

  /** Local "medium date, short time" text for a Unix seconds value, or '' when it is not usable. */
  function formatLocalTime(unix) {
    var n = Number(unix);
    if (!isFinite(n) || n <= 0) return '';
    try {
      return new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(n * 1000));
    } catch (e) { return ''; }
  }

  /** Adds the reward status line to the open Info_Box. Silent on failure; ignores answers after close. */
  function loadRewardStatus(p, modal, anchor) {
    if (!window.Api || typeof window.Api.get !== 'function') return;
    var req;
    try { req = window.Api.get('ghost-quest', { action: 'status' }); } catch (e) { return; }
    if (!req || typeof req.then !== 'function') return;
    req.then(function (data) {
      if (p.info !== modal || !anchor.parentNode || !data || data.guest) return;
      var line = el('p', 'gb-info-status gb-info-callout', '');
      if (data.reward_eligible === true) {
        line.textContent = 'The 10-credit prize is available now: reach 100 points.';
      } else if (data.reward_eligible === false) {
        var from = formatLocalTime(data.next_eligible_at_unix);
        if (!from) return;
        var strong = document.createElement('strong');
        strong.textContent = from;
        line.appendChild(document.createTextNode("You already won today's prize. You can win 10 credits again from "));
        line.appendChild(strong);
        line.appendChild(document.createTextNode('.'));
      } else {
        return;
      }
      anchor.parentNode.insertBefore(line, anchor.nextSibling);
    }, function () { /* no status line */ });
  }

  function showInfoBox(p) {
    if (pre !== p || p.phase !== 'intro') return;
    if (!window.Modal) { beginLaunch(p); return; } // no Modal helper: continue without the box
    var started = false;
    var modal = window.Modal.open({
      title: 'Ghost Busters: How to play',
      className: 'gb-info-modal',
      onClose: function () {
        if (p.info === modal) p.info = null;
        if (!started && !p.closing && pre === p) cancelPre(p); // Cancel, Escape or the close button
      }
    });
    p.info = modal;
    var body = modal.body;
    body.classList.add('gb-info');

    var list = el('ul', 'gb-info-list');
    // Fixed array, pre-sorted by ascending character length (25, 37, 38, 39, 48, 83, 90, 98, 106).
    [
      'Stop & Save ends the run.',
      'Click a ghost to bust it: +10 points.',
      'Use the speaker button to mute sound.',
      'Every ghost you bust restores one bite.',
      'Click anything else and it is a miss: -5 points.',
      'Reach 100 points to earn 10 credits, once every 24 hours. You need to be logged in.',
      'Ghosts sometimes fade out while flying and dodge your mouse, but you can still click them.',
      'A miss-click near a feeding ghost, or moving the pointer close to it, scares it away for a moment.',
      'Ghosts come in waves, fly to the explainer cards and eat them bite by bite. Four bites and a card is gone.'
    ].forEach(function (t) { list.appendChild(el('li', '', t)); });
    body.appendChild(list);

    if (!currentUser()) {
      body.appendChild(el('p', 'gb-info-note gb-info-callout', 'Guests can play. Log in to win credits.'));
    } else {
      loadRewardStatus(p, modal, list);
    }

    var actions = el('div', 'gb-info-actions');
    var cancel = el('button', 'btn gb-btn gb-info-cancel', 'Cancel');
    cancel.type = 'button';
    var start = el('button', 'btn gb-btn gb-info-start', 'Start');
    start.type = 'button';
    actions.appendChild(cancel);
    actions.appendChild(start);
    body.appendChild(actions);

    cancel.addEventListener('click', function () { modal.close(); });
    start.addEventListener('click', function () {
      if (started) return;
      started = true;
      modal.close();
      if (pre === p && p.phase === 'intro') beginLaunch(p);
    });
    start.focus();
  }

  function startCount(p) {
    p.phase = 'counting';
    var overlay = el('div', 'gb-countdown');
    overlay.setAttribute('role', 'presentation');
    var num = el('span', 'gb-countdown-num', '');
    num.setAttribute('aria-hidden', 'true');
    overlay.appendChild(num);
    document.body.appendChild(overlay);
    p.overlay = overlay;
    p.num = num;

    showStep(p, COUNT_FROM);
    if (document.hidden) { p.remaining = COUNT_STEP_MS; return; }
    armStep(p, COUNT_STEP_MS);
  }

  function showStep(p, n) {
    p.step = n;
    p.num.textContent = String(n);
    // Restart the CSS pulse for each number.
    p.num.style.animation = 'none';
    void p.num.offsetWidth;
    p.num.style.animation = '';
    if (p.live) p.live.textContent = String(n);
    snd('play', 'tick');
  }

  function armStep(p, ms) {
    p.due = Date.now() + ms;
    p.stepTimer = setTimeout(function () { p.stepTimer = 0; nextStep(p); }, ms);
  }

  function nextStep(p) {
    if (pre !== p) return;
    if (p.step > 1) {
      showStep(p, p.step - 1);
      p.remaining = COUNT_STEP_MS;
      armStep(p, COUNT_STEP_MS);
      return;
    }
    // Countdown finished: hand over to the Run, which sends `start` before anything spawns.
    var arena = p.arena;
    var results = p.results;
    teardownPre(p);
    pre = null;
    snd('play', 'go');
    startRun(arena, results);
  }

  function onPreVisibility(p) {
    if (pre !== p || p.phase !== 'counting') return;
    if (document.hidden) {
      if (p.stepTimer) {
        clearTimeout(p.stepTimer);
        p.stepTimer = 0;
        p.remaining = Math.max(0, p.due - Date.now());
      }
    } else if (!p.stepTimer) {
      armStep(p, p.remaining);
    }
  }

  function lockClick(p, ev) {
    if (p.phase !== 'counting' && p.phase !== 'locked') return;
    var t = ev.target;
    if (!t || !t.closest) return;
    var inArena = p.arena && p.arena.contains(t);
    var inPager = !!t.closest('.pager, .catalog-pager') && p.results.contains(t);
    if (!inArena && !inPager) return;
    ev.preventDefault();
    ev.stopPropagation();
    if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();
  }

  function preOn(p, target, type, fn, opts) {
    target.addEventListener(type, fn, opts);
    p.listeners.push({ target: target, type: type, fn: fn, opts: opts });
  }

  function preLater(p, fn, ms) {
    var t = setTimeout(function () {
      var i = p.timers.indexOf(t);
      if (i !== -1) p.timers.splice(i, 1);
      fn();
    }, ms);
    p.timers.push(t);
    return t;
  }

  function teardownPre(p) {
    p.closing = true;
    if (p.info) { var m = p.info; p.info = null; m.close(); }
    p.listeners.forEach(function (l) { l.target.removeEventListener(l.type, l.fn, l.opts); });
    p.listeners = [];
    p.timers.forEach(function (t) { clearTimeout(t); });
    p.timers = [];
    if (p.stepTimer) { clearTimeout(p.stepTimer); p.stepTimer = 0; }
    if (p.observer) { p.observer.disconnect(); p.observer = null; }
    if (p.overlay && p.overlay.parentNode) p.overlay.parentNode.removeChild(p.overlay);
    if (p.live && p.live.parentNode) p.live.parentNode.removeChild(p.live);
    if (p.saved.inertNode) {
      p.saved.inertNode.inert = !!p.saved.inert;
      p.saved.inertNode.removeAttribute('data-gb-inert');
    }
    document.documentElement.classList.remove('gb-running');
  }

  /** Abort the launch: no `start` request, no session. quiet skips the focus return (a dialog follows). */
  function cancelPre(p, quiet) {
    if (pre !== p) return;
    teardownPre(p);
    pre = null;
    snd('stopAll');
    if (!quiet) focusLaunch();
  }

  function showSimpleDialog(title, text) {
    if (!window.Modal) return;
    var m = window.Modal.open({ title: title, className: 'gb-end-modal', onClose: focusLaunch });
    m.body.appendChild(el('p', 'gb-end-message', text));
    var ok = el('button', 'btn gb-btn', 'OK');
    ok.type = 'button';
    ok.addEventListener('click', function () { m.close(); });
    m.body.appendChild(ok);
    ok.focus();
  }

  function focusLaunch() {
    launchBtn = document.getElementById('ghost-sign') || launchBtn;
    if (launchBtn && launchBtn.isConnected && !launchBtn.hidden && typeof launchBtn.focus === 'function') launchBtn.focus();
  }

  function startRun(arena, results) {
    var user = currentUser();
    var r = {
      id: ++runSeq,
      arena: arena,
      results: results,
      userId: user ? user.id : null,
      phase: 'starting', // starting -> playing -> ended
      token: null,
      eligible: false,
      cooldown: 0,
      personalBest: null,
      local: !user,
      score: 0,
      busted: 0,
      misses: 0,
      maxWave: 0,
      nextWave: 1,
      nextWaveAt: 0,
      gt: 0,
      lastTs: null,
      raf: 0,
      paused: false,
      ghosts: [],
      biteLog: [], // cards of consumed Bites, newest last
      rects: [], // card rectangles in Arena coordinates, refreshed each tick
      disturbs: [], // queued Disturbances, applied at the next tick
      approaches: [], // queued Approach events, applied at the next tick
      pointer: null, // last pointer position in Arena coordinates (mouse and pen only)
      byEl: new Map(),
      timers: [],
      width: 0,
      height: 0,
      reduced: reducedMotion(),
      lastPointerDown: 0,
      lastHitLine: 0,
      lastHitLineText: '',
      missStreak: 0,
      saved: {},
      hud: null,
      listeners: [],
      observer: null,
      resizeObs: null
    };
    run = r;

    // Arena set-up: a positioned stacking context for the absolutely placed ghosts.
    r.saved.position = arena.style.position;
    r.saved.isolation = arena.style.isolation;
    if (window.getComputedStyle(arena).position === 'static') arena.style.position = 'relative';
    arena.style.isolation = 'isolate';
    arena.classList.add('gb-arena');
    document.documentElement.classList.add('gb-running');

    // Make search and lens controls inert.
    var searchSection = document.getElementById('search-section');
    if (searchSection) {
      r.saved.inert = searchSection.inert;
      r.saved.inertNode = searchSection;
      if (searchSection.contains(document.activeElement) && document.activeElement.blur) document.activeElement.blur();
      searchSection.inert = true;
      searchSection.setAttribute('data-gb-inert', '');
    }

    mountHud(r);
    measure(r);
    allCards(r).forEach(function (c) { setBites(c, 0); });

    on(r, document, 'pointerdown', onPointerDown, true);
    on(r, document, 'pointermove', onPointerMove, { passive: true });
    on(r, document, 'click', onClickCapture, true);
    // Native image drag and text selection must not start inside the Arena.
    on(r, document, 'dragstart', function (ev) {
      if (r.arena && ev.target instanceof Node && r.arena.contains(ev.target)) ev.preventDefault();
    }, true);
    on(r, document, 'selectstart', function (ev) {
      if (r.arena && ev.target instanceof Node && r.arena.contains(ev.target)) ev.preventDefault();
    }, true);
    on(r, document, 'visibilitychange', onVisibility, false);
    on(r, window, 'hashchange', onViewChange, false);
    on(r, window, 'popstate', onViewChange, false);
    on(r, window, 'resize', function () { measure(r); }, false);
    on(r, document, 'auth:changed', onAuthChanged, false);

    if (typeof MutationObserver === 'function') {
      r.observer = new MutationObserver(function () {
        if (!r.arena.isConnected || !r.results.contains(r.arena)) endRun(r, 'stop');
      });
      r.observer.observe(results, { childList: true, subtree: true });
    }
    if (typeof ResizeObserver === 'function') {
      r.resizeObs = new ResizeObserver(function () { measure(r); });
      r.resizeObs.observe(arena);
    }

    announce(r, 'Ghost Busters is starting.');
    updateHud(r);

    if (user) {
      Api.post('ghost-quest', { action: 'start' }, {}).then(function (data) {
        if (run !== r || r.phase !== 'starting') return;
        if (data && typeof data.session_token === 'string' && data.session_token && !data.guest) {
          r.token = data.session_token;
          r.eligible = !!data.reward_eligible;
          r.cooldown = Math.max(0, Math.floor(Number(data.cooldown_remaining_seconds)) || 0);
          r.personalBest = data.personal_best === null || data.personal_best === undefined ? null : Number(data.personal_best);
        } else {
          r.local = true;
        }
        beginPlay(r);
      }, function () {
        if (run !== r || r.phase !== 'starting') return;
        r.local = true;
        setNotice(r, 'Could not reach the server. This run will not be saved.');
        beginPlay(r);
      });
    } else {
      beginPlay(r);
    }
  }

  function on(r, target, type, fn, opts) {
    target.addEventListener(type, fn, opts);
    r.listeners.push({ target: target, type: type, fn: fn, opts: opts });
  }

  function later(r, fn, ms) {
    var t = setTimeout(function () {
      var i = r.timers.indexOf(t);
      if (i !== -1) r.timers.splice(i, 1);
      fn();
    }, ms);
    r.timers.push(t);
    return t;
  }

  function measure(r) {
    r.width = r.arena.clientWidth;
    r.height = r.arena.clientHeight;
  }

  /* Live_Score_Tracker: fixed, aria-hidden, mounted on document.body so it sits outside any aria-live region. */
  function mountScoreTracker(r) {
    if (r.scoreTracker && r.scoreTracker.isConnected) { updateScoreTracker(r); return; }
    var old = document.querySelectorAll('.gb-corner, .gb-score-tracker');
    Array.prototype.forEach.call(old, function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
    // Corner_Stack: Sound_Toggle first (above), Live_Score_Tracker second.
    var corner = el('div', 'gb-corner');
    if (r.soundToggle) corner.appendChild(r.soundToggle);
    r.corner = corner;
    var box = el('div', 'gb-score-tracker');
    box.setAttribute('aria-hidden', 'true');
    var val = el('span', 'gb-score-tracker-value', '');
    box.appendChild(val);
    r.scoreTracker = box;
    r.scoreTrackerVal = val;
    corner.appendChild(box);
    document.body.appendChild(corner);
    updateScoreTracker(r);
  }

  function updateScoreTracker(r) {
    if (!r.scoreTrackerVal) return;
    r.scoreTrackerVal.textContent = String(r.score);
  }

  function unmountScoreTracker(r) {
    if (r.corner && r.corner.parentNode) r.corner.parentNode.removeChild(r.corner);
    if (r.scoreTracker && r.scoreTracker.parentNode) r.scoreTracker.parentNode.removeChild(r.scoreTracker);
    r.corner = null;
    r.scoreTracker = null;
    r.scoreTrackerVal = null;
  }

  function beginPlay(r) {
    r.phase = 'playing';
    // Re-check the grid position once, in case layout shifted during the countdown.
    if (Math.abs(r.arena.getBoundingClientRect().top - (headerOffset() + 12)) > 4) {
      scrollArenaIntoView(r.arena, true);
    }
    mountScoreTracker(r);
    r.stopBtn.disabled = false;
    measure(r);
    announce(r, 'Ghost Busters started. Click the ghosts.');
    updateHud(r);
    if (document.hidden) { r.paused = true; return; }
    snd('startAmbience');
    snd('say', 'Let the haunting begin...');
    r.raf = requestAnimationFrame(function (ts) { tick(r, ts); });
  }

  /* ---------- HUD ---------- */

  function hudStat(cls, label) {
    var box = el('span', 'gb-stat ' + cls);
    box.appendChild(el('span', 'gb-stat-label', label));
    var val = el('span', 'gb-stat-value', '');
    box.appendChild(val);
    return { box: box, val: val };
  }

  function mountHud(r) {
    var hud = el('div', 'gb-hud');
    hud.setAttribute('role', 'group');
    hud.setAttribute('aria-label', 'Ghost Busters status');

    var score = hudStat('gb-stat--score', 'Score');
    var count = hudStat('gb-stat--ghosts', 'Ghosts');
    var wave = hudStat('gb-stat--wave', 'Wave');
    r.scoreVal = score.val;
    r.countVal = count.val;
    r.waveVal = wave.val;
    hud.appendChild(score.box);
    hud.appendChild(count.box);
    hud.appendChild(wave.box);

    var meter = el('div', 'gb-meter');
    r.meterText = el('span', 'gb-meter-text', '');
    var track = el('span', 'gb-meter-track');
    track.setAttribute('aria-hidden', 'true');
    r.meterFill = el('span', 'gb-meter-fill');
    r.meterFill.style.display = 'block';
    r.meterFill.style.height = '100%';
    r.meterFill.style.width = '0%';
    track.appendChild(r.meterFill);
    meter.appendChild(r.meterText);
    meter.appendChild(track);
    hud.appendChild(meter);

    var stop = el('button', 'btn gb-stop', 'Stop & Save');
    stop.type = 'button';
    stop.disabled = true;
    stop.addEventListener('click', function () { endRun(r, 'stop', true); });
    r.stopBtn = stop;
    hud.appendChild(stop);

    if (window.GhostSound && typeof window.GhostSound.isMuted === 'function') {
      var toggle = el('button', 'btn gb-sound-toggle', '');
      toggle.type = 'button';
      var syncToggle = function () {
        var on = !soundMuted();
        toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
        toggle.setAttribute('aria-label', on ? 'Sound on' : 'Sound off');
        while (toggle.firstChild) toggle.removeChild(toggle.firstChild);
        toggle.appendChild(buildSpeakerSvg(on));
      };
      toggle.addEventListener('click', function () {
        var nowOn = soundMuted(); // muted until now, so this click turns sound on
        if (nowOn) snd('init');
        snd('setMuted', !nowOn);
        if (nowOn && r.phase === 'playing' && !r.paused) snd('startAmbience');
        syncToggle();
      });
      syncToggle();
      r.soundToggle = toggle; // mounted in the Corner_Stack by beginPlay, not in the HUD
    }

    // Notice and announcer are body-level siblings of the HUD, not children of it.
    r.notice = el('p', 'gb-notice', '');
    r.notice.hidden = true;
    r.notice.setAttribute('role', 'status');

    var ann = el('div', 'gb-announcer');
    ann.setAttribute('aria-live', 'polite');
    ann.setAttribute('aria-atomic', 'true');
    // Visually hidden even before the stylesheet adds its own rule.
    ann.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;';
    r.announcer = ann;

    r.hud = hud;
    document.body.appendChild(hud);
    document.body.appendChild(r.notice);
    document.body.appendChild(ann);
  }

  function buildSpeakerSvg(on) {
    var svg = svgEl('svg', { viewBox: '0 0 24 24', width: '18', height: '18', 'class': 'gb-sound-icon', focusable: 'false' });
    svg.setAttribute('aria-hidden', 'true');
    svg.appendChild(svgEl('path', { d: 'M3 9v6h4l5 4V5L7 9z', fill: 'currentColor' }));
    if (on) {
      svg.appendChild(svgEl('path', { d: 'M15.5 8.5a5 5 0 0 1 0 7M18 6a8.5 8.5 0 0 1 0 12', fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round' }));
    } else {
      svg.appendChild(svgEl('path', { d: 'M16 9l6 6M22 9l-6 6', fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round' }));
    }
    return svg;
  }

  function setNotice(r, text) {
    r.notice.textContent = text;
    r.notice.hidden = !text;
  }

  function announce(r, text) {
    if (r.announcer) r.announcer.textContent = text;
  }

  function meterLabel(r) {
    if (r.userId === null) return 'Log in to earn';
    if (!r.token) return r.phase === 'starting' ? 'Starting\u2026' : 'Offline run: no credits';
    if (!r.eligible) return 'Daily Reward Claimed';
    return Math.min(r.score, REWARD_SCORE) + ' / ' + REWARD_SCORE + ' pts = +10 Credits';
  }

  function updateHud(r) {
    r.scoreVal.textContent = String(r.score);
    r.countVal.textContent = Math.min(r.ghosts.length, MAX_GHOSTS) + ' / ' + MAX_GHOSTS;
    r.waveVal.textContent = String(Math.max(1, r.maxWave));
    var label = meterLabel(r);
    if (r.meterText.textContent !== label) r.meterText.textContent = label;
    var pct = r.eligible ? Math.min(100, Math.round((r.score / REWARD_SCORE) * 100)) : 0;
    r.meterFill.style.width = pct + '%';
    r.meterFill.parentNode.classList.toggle('is-full', r.eligible && r.score >= REWARD_SCORE);
  }

  /* ---------- spawning ---------- */

  function spawnGhost(r) {
    var g = {
      el: buildGhostEl(),
      x: 0, y: 0, vx: 0, vy: 0,
      speed: rand(SPEED_MIN, SPEED_MAX), // Glide and Seek speed
      state: 'glide', // glide | seek | eat | flee | dash
      target: null, // Target_Card node (seek, eat)
      fledFrom: null, // card the ghost is fleeing from
      lastFled: null, // card the ghost just fled from, skipped once when retargeting
      biteTimer: 0,
      fleeTimer: 0,
      jumpAt: 0,
      graceUntil: 0,
      inside: false, // last known pointer-inside state, for the enter-only check
      near: false, // last known Approach_Radius state, enter-only
      faded: false,
      fadeGap: rand(FADE_GAP_MS[0], FADE_GAP_MS[1]),
      fadeLeft: 0,
      dashLeft: 0,
      dashCooldown: 0,
      dashFrom: null, // state to return to after a Dash (seek | glide)
      slotX: rand(-0.2, 0.2), // where on the card the ghost sits, as a share of the card size
      slotY: rand(-0.15, 0.15)
    };
    measure(r);
    g.x = rand(0, Math.max(0, r.width - GHOST_W));
    g.y = rand(0, Math.max(0, r.height - GHOST_H));
    r.ghosts.push(g);
    r.byEl.set(g.el, g);
    r.arena.appendChild(g.el);
    retarget(r, g);
    place(g);
    if (r.reduced) fadeIn(g.el);
  }

  function setVelocity(g, angle, speed) {
    g.vx = Math.cos(angle) * speed;
    g.vy = Math.sin(angle) * speed;
  }

  function fadeIn(node) {
    if (node.animate) node.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 150 });
  }

  function place(g) {
    g.el.style.transform = 'translate3d(' + g.x.toFixed(1) + 'px,' + g.y.toFixed(1) + 'px,0)';
  }

  function spawnWave(r, early) {
    var k = r.nextWave;
    var n = k + 1;
    for (var i = 0; i < n; i++) spawnGhost(r);
    r.maxWave = k;
    r.nextWave = k + 1;
    r.nextWaveAt = r.gt + WAVE_MS; // Requirement 21.5 and 21.7: both spawn paths schedule from the spawn Game_Time
    snd('play', 'wave');
    if (k === 1) {
      snd('say', 'Wave 1... they are hungry.');
    } else {
      snd('say', 'Wave ' + k + '.');
    }
    announce(r, 'Wave ' + k + '. ' + Math.min(r.ghosts.length, MAX_GHOSTS) + ' of ' + MAX_GHOSTS + ' ghosts.');
  }

  function clamp(v, lo, hi) { return v < lo ? lo : (v > hi ? hi : v); }

  /* ---------- card bites (setBites is the only writer of the bite attributes) ---------- */

  function allCards(r) {
    return Array.prototype.slice.call(r.arena.querySelectorAll('.card'));
  }

  function getBites(card) {
    var n = Math.floor(Number(card.getAttribute('data-bites')));
    return n > 0 ? Math.min(BITES_PER_CARD, n) : 0;
  }

  /** Eaten cards leave the tab order; the original tabindex is kept in data-gb-tab and put back on restore. */
  function setCardFocusable(card, focusable) {
    var nodes = Array.prototype.slice.call(card.querySelectorAll(FOCUSABLE));
    if (card.matches && card.matches(FOCUSABLE)) nodes.unshift(card);
    nodes.forEach(function (n) {
      if (!focusable) {
        if (!n.hasAttribute('data-gb-tab')) n.setAttribute('data-gb-tab', n.hasAttribute('tabindex') ? n.getAttribute('tabindex') : 'none');
        n.setAttribute('tabindex', '-1');
      } else if (n.hasAttribute('data-gb-tab')) {
        var v = n.getAttribute('data-gb-tab');
        if (v === 'none') n.removeAttribute('tabindex'); else n.setAttribute('tabindex', v);
        n.removeAttribute('data-gb-tab');
      }
    });
  }

  function setBites(card, n) {
    var bites = clamp(Math.floor(Number(n)) || 0, 0, BITES_PER_CARD);
    var prevBites = getBites(card);
    card.setAttribute('data-bites', String(bites));
    if (bites > prevBites && run && run.phase === 'playing') {
      snd('play', 'bite');
      if (bites === BITES_PER_CARD) snd('play', 'eaten');
    }
    card.classList.remove('gb-bite-1', 'gb-bite-2', 'gb-bite-3', 'gb-bite-4', 'gb-eaten');
    if (bites > 0) card.classList.add('gb-bite-' + bites);
    if (bites === BITES_PER_CARD) {
      card.classList.add('gb-eaten');
      card.setAttribute('aria-hidden', 'true');
      if (card.contains(document.activeElement) && document.activeElement.blur) document.activeElement.blur();
      setCardFocusable(card, false);
    } else {
      card.removeAttribute('aria-hidden');
      setCardFocusable(card, true);
    }
  }

  /** Remove everything the engine added to the cards. Runs before the End_Screen opens. */
  function cleanupCards(r) {
    r.biteLog = [];
    r.disturbs = [];
    r.approaches = [];
    r.ghosts.forEach(function (g) {
      g.el.classList.remove('gb-ghost-faded', 'gb-ghost-dashing');
      g.faded = false;
      g.fadeGap = 0;
      g.fadeLeft = 0;
      g.dashLeft = 0;
      g.dashCooldown = 0;
      g.dashFrom = null;
    });
    Array.prototype.forEach.call(r.arena.querySelectorAll('.gb-ghost-faded, .gb-ghost-dashing'), function (n) {
      n.classList.remove('gb-ghost-faded', 'gb-ghost-dashing');
    });
    r.timers.forEach(function (t) { clearTimeout(t); });
    r.timers = [];
    allCards(r).forEach(function (c) {
      c.removeAttribute('data-bites');
      c.classList.remove('gb-bite-1', 'gb-bite-2', 'gb-bite-3', 'gb-bite-4', 'gb-eaten', 'gb-restoring');
      c.removeAttribute('aria-hidden');
      setCardFocusable(c, true);
    });
  }

  function refreshRects(r) {
    var base = r.arena.getBoundingClientRect();
    r.rects = allCards(r).map(function (c) {
      var b = c.getBoundingClientRect();
      return { node: c, x: b.left - base.left, y: b.top - base.top, w: b.width, h: b.height, bites: getBites(c) };
    });
  }

  function rectOf(r, card) {
    for (var i = 0; i < r.rects.length; i++) if (r.rects[i].node === card) return r.rects[i];
    return null;
  }

  /** Where a ghost sits on a card (top-left of the ghost box, kept inside the Arena). */
  function seatOf(r, g, rect) {
    return {
      x: clamp(rect.x + rect.w / 2 + g.slotX * rect.w - GHOST_W / 2, 0, Math.max(0, r.width - GHOST_W)),
      y: clamp(rect.y + rect.h / 2 + g.slotY * rect.h - GHOST_H / 2, 0, Math.max(0, r.height - GHOST_H))
    };
  }

  /* ---------- ghost state machine ---------- */

  function setState(g, state) {
    g.state = state;
    g.el.classList.toggle('gb-ghost-eating', state === 'eat');
    g.el.classList.toggle('gb-ghost-fleeing', state === 'flee');
    g.el.classList.toggle('gb-ghost-dashing', state === 'dash');
    if (state !== 'seek' && state !== 'glide') clearFade(g); // Eat, Dash and Flee end the Travel_Fade
    if (state !== 'dash') { g.dashLeft = 0; g.dashFrom = null; }
  }

  function clearFade(g) {
    if (g.faded) g.el.classList.remove('gb-ghost-faded');
    g.faded = false;
    g.fadeLeft = 0;
    g.fadeGap = rand(FADE_GAP_MS[0], FADE_GAP_MS[1]);
  }

  /** Travel_Fade: counted on Game_Time while the ghost is in Seek or Glide. */
  function tickFade(g, dt) {
    if (g.faded) {
      g.fadeLeft -= dt;
      if (g.fadeLeft <= 0) clearFade(g);
    } else {
      g.fadeGap -= dt;
      if (g.fadeGap <= 0) {
        g.faded = true;
        g.fadeLeft = rand(FADE_MS[0], FADE_MS[1]);
        g.fadeGap = rand(FADE_GAP_MS[0], FADE_GAP_MS[1]); // starts counting after the fade ends
        g.el.classList.add('gb-ghost-faded');
      }
    }
  }

  function assignedCount(r, card, self) {
    var n = 0;
    r.ghosts.forEach(function (o) {
      if (o !== self && o.target === card && (o.state === 'seek' || o.state === 'eat' || (o.state === 'dash' && o.dashFrom === 'seek'))) n++;
    });
    return n;
  }

  /** Target_Card: fewest ghosts, then nearest; skips the card just fled from when another exists. */
  function chooseTarget(r, g) {
    var open = r.rects.filter(function (c) { return c.bites < BITES_PER_CARD; });
    if (!open.length) return null;
    var pool = open;
    if (g.lastFled && open.length > 1) {
      var others = open.filter(function (c) { return c.node !== g.lastFled; });
      if (others.length) pool = others;
    }
    var min = Infinity;
    var counts = pool.map(function (c) {
      var n = assignedCount(r, c.node, g);
      if (n < min) min = n;
      return n;
    });
    var cx = g.x + GHOST_W / 2;
    var cy = g.y + GHOST_H / 2;
    var best = null;
    var bestD = Infinity;
    pool.forEach(function (c, i) {
      if (counts[i] !== min) return;
      var dx = c.x + c.w / 2 - cx;
      var dy = c.y + c.h / 2 - cy;
      var d = dx * dx + dy * dy;
      if (d < bestD) { bestD = d; best = c; }
    });
    return best;
  }

  /** Pick a new Target_Card: Seek when one exists, Glide when every card is eaten. */
  function retarget(r, g) {
    var c = chooseTarget(r, g);
    g.fledFrom = null;
    if (c) {
      g.lastFled = null;
      g.target = c.node;
      setState(g, 'seek');
      if (r.reduced) land(r, g, c);
    } else {
      g.target = null;
      setState(g, 'glide');
      setVelocity(g, rand(0, Math.PI * 2), g.speed);
      g.jumpAt = r.gt + rand(JUMP_MIN_MS, JUMP_MAX_MS);
    }
  }

  function pointerInside(r, g) {
    if (!r.pointer) return false;
    var dx = g.x + GHOST_W / 2 - r.pointer.x;
    var dy = g.y + GHOST_H / 2 - r.pointer.y;
    return dx * dx + dy * dy <= POINTER_SCARE_PX * POINTER_SCARE_PX;
  }

  /** Seek -> Eat: sit on the card, draw the first Bite_Duration, start the landing grace. */
  function land(r, g, rect) {
    var s = seatOf(r, g, rect);
    g.x = s.x;
    g.y = s.y;
    setState(g, 'eat');
    g.biteTimer = rand(BITE_MIN_MS, BITE_MAX_MS);
    g.graceUntil = r.gt + LAND_GRACE_MS;
    g.inside = pointerInside(r, g); // enter-only: a pointer already inside does not scare
    place(g);
  }

  /** Disturbance: Eat -> Flee (or, with reduced motion, a jump to a new Target_Card). */
  function scare(r, g, px, py) {
    var from = g.target;
    g.lastFled = from;
    if (r.reduced) {
      retarget(r, g); // jumps straight to the new card and lands there
      return;
    }
    g.fledFrom = from;
    g.target = null;
    setState(g, 'flee');
    g.fleeTimer = rand(FLEE_MIN_MS, FLEE_MAX_MS);
    var angle = Math.atan2(g.y + GHOST_H / 2 - py, g.x + GHOST_W / 2 - px);
    if (!isFinite(angle) || (g.x + GHOST_W / 2 === px && g.y + GHOST_H / 2 === py)) angle = rand(0, Math.PI * 2);
    setVelocity(g, angle, g.speed * rand(1.5, 2));
  }

  function applyDisturbances(r) {
    var list = r.disturbs;
    r.disturbs = [];
    if (!list.length) return;
    r.ghosts.slice().forEach(function (g) {
      if (g.state !== 'eat') return; // only feeding ghosts are disturbed; a fleeing ghost is not disturbed again
      var cx = g.x + GHOST_W / 2;
      var cy = g.y + GHOST_H / 2;
      for (var i = 0; i < list.length; i++) {
        var d = list[i];
        var hitIt;
        if (d.g) {
          hitIt = d.g === g;
        } else {
          var dx = cx - d.x;
          var dy = cy - d.y;
          hitIt = dx * dx + dy * dy <= d.r * d.r;
        }
        if (hitIt) { scare(r, g, d.x, d.y); return; }
      }
    });
  }

  function nearPointer(r, g) {
    if (!r.pointer) return false;
    var dx = g.x + GHOST_W / 2 - r.pointer.x;
    var dy = g.y + GHOST_H / 2 - r.pointer.y;
    return dx * dx + dy * dy <= APPROACH_RADIUS_PX * APPROACH_RADIUS_PX;
  }

  function awayAngle(g, px, py) {
    var cx = g.x + GHOST_W / 2;
    var cy = g.y + GHOST_H / 2;
    var a = Math.atan2(cy - py, cx - px);
    return (!isFinite(a) || (cx === px && cy === py)) ? rand(0, Math.PI * 2) : a;
  }

  /** Approach_Dash: Seek or Glide -> Dash, directly away from the pointer (one short jump with reduced motion). */
  function startDash(r, g, px, py) {
    var from = g.state;
    var angle = awayAngle(g, px, py);
    if (r.reduced) {
      clearFade(g);
      g.x = clamp(g.x + Math.cos(angle) * DASH_JUMP_PX, 0, Math.max(0, r.width - GHOST_W));
      g.y = clamp(g.y + Math.sin(angle) * DASH_JUMP_PX, 0, Math.max(0, r.height - GHOST_H));
      g.dashCooldown = DASH_COOLDOWN_MS;
      place(g);
      return;
    }
    setState(g, 'dash'); // clears the fade
    g.dashFrom = from;
    g.dashLeft = rand(DASH_MS[0], DASH_MS[1]);
    setVelocity(g, angle, g.speed * rand(DASH_SPEED_MULT[0], DASH_SPEED_MULT[1]));
  }

  function endDash(r, g) {
    var from = g.dashFrom === 'seek' ? 'seek' : 'glide';
    g.dashCooldown = DASH_COOLDOWN_MS;
    setState(g, from);
    if (from === 'seek') {
      // The path to the Target_Card is recomputed every frame; retarget if that card is gone.
      var rect = g.target ? rectOf(r, g.target) : null;
      if (!rect || rect.bites >= BITES_PER_CARD) retarget(r, g);
    } else {
      setVelocity(g, rand(0, Math.PI * 2), g.speed);
      g.jumpAt = r.gt + rand(JUMP_MIN_MS, JUMP_MAX_MS);
    }
  }

  function applyApproaches(r) {
    var list = r.approaches;
    r.approaches = [];
    list.forEach(function (a) {
      var g = a.g;
      if (r.ghosts.indexOf(g) === -1) return;
      if ((g.state !== 'seek' && g.state !== 'glide') || g.dashCooldown > 0) return;
      startDash(r, g, a.x, a.y);
    });
  }

  function bounce(g, maxX, maxY) {
    if (g.x < 0) { g.x = 0; g.vx = Math.abs(g.vx); } else if (g.x > maxX) { g.x = maxX; g.vx = -Math.abs(g.vx); }
    if (g.y < 0) { g.y = 0; g.vy = Math.abs(g.vy); } else if (g.y > maxY) { g.y = maxY; g.vy = -Math.abs(g.vy); }
  }

  function updateGhost(r, g, dt, maxX, maxY) {
    var sec = dt / 1000;
    var rect;
    if (g.dashCooldown > 0) g.dashCooldown = Math.max(0, g.dashCooldown - dt);
    if (g.state === 'seek' || g.state === 'glide') tickFade(g, dt);
    if (g.state === 'glide') {
      if (r.reduced) {
        if (r.gt >= g.jumpAt) {
          g.x = rand(0, maxX);
          g.y = rand(0, maxY);
          g.jumpAt = r.gt + rand(JUMP_MIN_MS, JUMP_MAX_MS);
        }
      } else {
        g.x += g.vx * sec;
        g.y += g.vy * sec;
        bounce(g, maxX, maxY);
      }
    } else if (g.state === 'seek') {
      rect = g.target ? rectOf(r, g.target) : null;
      if (!rect || rect.bites >= BITES_PER_CARD) { retarget(r, g); return; }
      var s = seatOf(r, g, rect);
      var dx = s.x - g.x;
      var dy = s.y - g.y;
      var dist = Math.sqrt(dx * dx + dy * dy);
      var step = g.speed * sec;
      if (r.reduced || dist <= step) { land(r, g, rect); return; }
      g.x += dx / dist * step;
      g.y += dy / dist * step;
    } else if (g.state === 'eat') {
      rect = g.target ? rectOf(r, g.target) : null;
      if (!rect || rect.bites >= BITES_PER_CARD) { retarget(r, g); return; }
      var seat = seatOf(r, g, rect);
      g.x = seat.x;
      g.y = seat.y;
      g.biteTimer -= dt;
    } else if (g.state === 'dash') {
      g.x += g.vx * sec;
      g.y += g.vy * sec;
      bounce(g, maxX, maxY);
      g.dashLeft -= dt;
      if (g.dashLeft <= 0) endDash(r, g);
    } else if (g.state === 'flee') {
      g.x += g.vx * sec;
      g.y += g.vy * sec;
      bounce(g, maxX, maxY);
      g.fleeTimer -= dt;
      if (g.fleeTimer <= 0) {
        g.lastFled = g.fledFrom;
        retarget(r, g);
      }
    }
  }

  /** Feeding: every ghost whose Bite_Duration ran out consumes one Bite and draws a new one. */
  function applyBites(r) {
    r.ghosts.slice().forEach(function (g) {
      if (g.state !== 'eat' || g.biteTimer > 0 || !g.target) return;
      var card = g.target;
      var bites = getBites(card);
      if (bites >= BITES_PER_CARD) { retarget(r, g); return; }
      setBites(card, bites + 1);
      r.biteLog.push(card);
      var rect = rectOf(r, card);
      if (rect) rect.bites = bites + 1;
      g.biteTimer = rand(BITE_MIN_MS, BITE_MAX_MS);
      if (bites + 1 >= BITES_PER_CARD) {
        // The card is gone: everyone feeding on it picks a new Target_Card.
        r.ghosts.slice().forEach(function (o) {
          if (o.target === card && (o.state === 'eat' || o.state === 'seek')) retarget(r, o);
        });
      }
    });
  }

  /* ---------- loop ---------- */

  function tick(r, ts) {
    if (run !== r || r.phase !== 'playing' || r.paused) return;
    if (r.lastTs === null) r.lastTs = ts;
    var dt = Math.min(MAX_DT, Math.max(0, ts - r.lastTs));
    r.lastTs = ts;
    r.gt += dt; // 1. Game_Time, then Wave spawns
    measure(r);
    refreshRects(r);

    if (r.maxWave > 0 && r.ghosts.length === 0) spawnWave(r, true); // instant next Wave
    else if (r.gt >= r.nextWaveAt) spawnWave(r, false);

    applyDisturbances(r); // 2.
    applyApproaches(r); // 2b. Approach events start a Dash

    var maxX = Math.max(0, r.width - GHOST_W);
    var maxY = Math.max(0, r.height - GHOST_H);
    r.ghosts.slice().forEach(function (g) { updateGhost(r, g, dt, maxX, maxY); }); // 3.

    applyBites(r); // 4.

    r.ghosts.forEach(function (g) { // 5. Glide -> Seek once a non-eaten card exists
      if (g.state === 'glide') {
        var c = chooseTarget(r, g);
        if (c) retarget(r, g);
      }
    });

    for (var i = 0; i < r.ghosts.length; i++) place(r.ghosts[i]); // 6.
    updateHud(r);

    if (r.ghosts.length >= MAX_GHOSTS) {
      endRun(r, 'overload');
      return;
    }
    r.raf = requestAnimationFrame(function (t) { tick(r, t); });
  }

  /* ---------- input ---------- */

  function pointerInArena(r, ev) {
    var b = r.arena.getBoundingClientRect();
    return { x: ev.clientX - b.left, y: ev.clientY - b.top };
  }

  function onPointerDown(ev) {
    var r = run;
    if (!r || r.phase !== 'playing' || r.paused) return;
    if (ev.isPrimary === false || (ev.pointerType === 'mouse' && ev.button !== 0)) return;
    var t = ev.target;
    if (!t || !t.closest || !r.arena.contains(t)) return; // HUD or outside the Arena: no Hit, no Miss
    r.lastPointerDown = Date.now();
    var ghostEl = t.closest('.gb-ghost');
    var g = ghostEl ? r.byEl.get(ghostEl) : null;
    var p = pointerInArena(r, ev);
    if (g) {
      ev.preventDefault();
      ev.stopPropagation();
      hit(r, g, p);
    } else {
      miss(r, p, t.closest('.card'));
    }
  }

  function onPointerMove(ev) {
    var r = run;
    if (!r || r.phase !== 'playing' || r.paused) return;
    if (ev.pointerType === 'touch') { r.pointer = null; return; } // no hover on touch: only Misses scare
    var p = pointerInArena(r, ev);
    if (p.x < 0 || p.y < 0 || p.x > r.width || p.y > r.height) {
      r.pointer = null;
      r.ghosts.forEach(function (g) { g.inside = false; g.near = false; });
      return;
    }
    r.pointer = p;
    // Enter-only: a ghost is disturbed on the move from outside to inside the radius, never while the pointer rests.
    r.ghosts.forEach(function (g) {
      var inside = pointerInside(r, g);
      if (inside && !g.inside && g.state === 'eat' && r.gt >= g.graceUntil) {
        r.disturbs.push({ g: g, x: p.x, y: p.y });
      }
      g.inside = inside;
      // Approach: enter-only within 120 px; mouse and pen hover only (touch returned above).
      var near = nearPointer(r, g);
      if (near && !g.near && (g.state === 'seek' || g.state === 'glide') && g.dashCooldown <= 0) {
        r.approaches.push({ g: g, x: p.x, y: p.y });
      }
      g.near = near;
    });
  }

  function onClickCapture(ev) {
    var r = run;
    if (!r) return;
    var t = ev.target;
    if (!t || !t.closest) return;
    var inArena = r.arena.contains(t);
    var inPager = !!t.closest('.pager, .catalog-pager') && r.results.contains(t);
    if (!inArena && !inPager) return;
    ev.preventDefault();
    ev.stopPropagation();
    if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();
    // Keyboard activation of a card has no pointerdown, so count its Miss here.
    if (inArena && r.phase === 'playing' && !r.paused && ev.detail === 0 && Date.now() - r.lastPointerDown > 400) {
      var card = t.closest('.card');
      if (card) {
        var b = r.arena.getBoundingClientRect();
        var c = card.getBoundingClientRect();
        miss(r, { x: c.left - b.left + c.width / 2, y: c.top - b.top + c.height / 2 }, card);
      }
    }
  }

  /* ---------- restore (Hit) ---------- */

  /** Restore one Bite of the card in the newest Bite_Log entry, with the +restore cue. */
  function restoreLast(r) {
    var card = null;
    while (r.biteLog.length) {
      var c = r.biteLog.pop();
      if (c && getBites(c) > 0) { card = c; break; }
    }
    if (!card) return;
    var base = r.arena.getBoundingClientRect();
    var b = card.getBoundingClientRect();
    setBites(card, getBites(card) - 1);
    if (!r.reduced) {
      card.classList.add('gb-restoring');
      var done = function () { card.classList.remove('gb-restoring'); };
      card.addEventListener('animationend', done, { once: true });
      later(r, done, 500);
    }
    var fx = el('span', 'gb-restore-fx', '+restore');
    fx.setAttribute('aria-hidden', 'true');
    fx.style.left = Math.round(b.left - base.left + b.width / 2 - 30) + 'px';
    fx.style.top = Math.round(b.top - base.top + b.height / 2 - 10) + 'px';
    r.arena.appendChild(fx);
    later(r, function () { if (fx.parentNode) fx.parentNode.removeChild(fx); }, r.reduced ? 400 : 900);
  }
  /* ---------- scoring ---------- */

  function hit(r, g, p) {
    var before = r.score;
    r.score += HIT_POINTS;
    r.busted += 1;
    r.missStreak = 0;
    snd('play', 'hit');
    var nowMs = Date.now();
    if (nowMs - r.lastHitLine >= HIT_LINE_GAP_MS) {
      r.lastHitLine = nowMs;
      var pool = HIT_LINES.filter(function (l) { return l !== r.lastHitLineText; });
      var line = pool[Math.floor(Math.random() * pool.length)];
      r.lastHitLineText = line;
      snd('say', line, HIT_VOICE);
    }
    var idx = r.ghosts.indexOf(g);
    if (idx !== -1) r.ghosts.splice(idx, 1);
    r.byEl.delete(g.el);
    g.el.style.pointerEvents = 'none';
    g.el.classList.add('gb-ghost--pop');
    var node = g.el;
    if (node.animate && !r.reduced) {
      var a = node.animate([
        { transform: node.style.transform + ' scale(1)', opacity: 1 },
        { transform: node.style.transform + ' scale(1.5)', opacity: 0 }
      ], { duration: 220, easing: 'ease-out' });
      a.onfinish = function () { if (node.parentNode) node.parentNode.removeChild(node); };
      later(r, function () { if (node.parentNode) node.parentNode.removeChild(node); }, 400);
    } else {
      if (node.animate) node.animate([{ opacity: 1 }, { opacity: 0 }], { duration: 120 });
      later(r, function () { if (node.parentNode) node.parentNode.removeChild(node); }, 130);
    }
    floatText(r, p, '+' + HIT_POINTS, 'gb-float--hit', '#0a7d33');
    restoreLast(r);
    updateHud(r);
    updateScoreTracker(r);
    announceScore(r, before);
  }

  function miss(r, p, card) {
    var before = r.score;
    r.score = Math.max(0, r.score - MISS_POINTS);
    r.misses += 1;
    r.missStreak += 1;
    snd('play', 'miss');
    if (r.missStreak === 3) snd('say', 'You missed... they are laughing.');
    floatText(r, p, '-' + MISS_POINTS, 'gb-float--miss', '#c0152f');
    if (card) shake(r, card);
    r.disturbs.push({ x: p.x, y: p.y, r: MISS_SCARE_PX });
    updateHud(r);
    updateScoreTracker(r);
    announceScore(r, before);
  }

  function announceScore(r, before) {
    // Only at every 50-point step, so a fast player does not flood the live region.
    if (Math.floor(r.score / 50) !== Math.floor(before / 50) && r.score > 0) {
      announce(r, 'Score ' + r.score + '.');
    }
  }

  function floatText(r, p, text, cls, color) {
    var f = el('span', 'gb-float ' + cls, text);
    f.setAttribute('aria-hidden', 'true');
    f.style.cssText = 'position:absolute;pointer-events:none;z-index:10;font-weight:800;font-size:1.25rem;color:' + color +
      ';left:' + Math.round(p.x) + 'px;top:' + Math.round(p.y) + 'px;';
    r.arena.appendChild(f);
    var remove = function () { if (f.parentNode) f.parentNode.removeChild(f); };
    if (f.animate) {
      var rise = r.reduced ? 0 : -32;
      var a = f.animate([
        { transform: 'translate(-50%,0)', opacity: 1 },
        { transform: 'translate(-50%,' + rise + 'px)', opacity: 0 }
      ], { duration: r.reduced ? 400 : 700, easing: 'ease-out' });
      a.onfinish = remove;
    }
    later(r, remove, 900);
  }

  function shake(r, card) {
    if (!card.animate) return;
    card.classList.add('gb-shake');
    var a = r.reduced
      ? card.animate([{ opacity: 1 }, { opacity: 0.6 }, { opacity: 1 }], { duration: 160 })
      : card.animate([
        { transform: 'translateX(0)' }, { transform: 'translateX(-6px)' }, { transform: 'translateX(6px)' },
        { transform: 'translateX(-4px)' }, { transform: 'translateX(0)' }
      ], { duration: 240 });
    a.onfinish = function () { card.classList.remove('gb-shake'); };
    a.oncancel = a.onfinish;
  }

  /* ---------- pause, view change, auth change ---------- */

  function onVisibility() {
    var r = run;
    if (!r || r.phase !== 'playing') return;
    if (document.hidden) {
      r.paused = true;
      if (r.raf) cancelAnimationFrame(r.raf);
      r.raf = 0;
      snd('stopAll'); // ambience, voices and speech stop while the tab is hidden
    } else if (r.paused) {
      r.paused = false;
      snd('startAmbience');
      r.lastTs = null; // Game_Time resumes where it stopped
      r.raf = requestAnimationFrame(function (t) { tick(r, t); });
    }
  }

  function onViewChange() {
    if (run) endRun(run, 'stop');
  }

  function onAuthChanged(ev) {
    var r = run;
    if (!r) return;
    var u = ev && ev.detail ? ev.detail.user : null;
    var id = u ? u.id : null;
    if (id !== r.userId) endRun(r, 'stop');
  }

  /* ---------- end of run ---------- */

  function endRun(r, reason, byButton) {
    if (run !== r || r.phase === 'ended') return;
    var wasPlaying = r.phase === 'playing';
    r.phase = 'ended';
    if (r.raf) cancelAnimationFrame(r.raf);
    r.raf = 0;
    var result = {
      reason: reason,
      score: r.score,
      busted: r.busted,
      misses: r.misses,
      maxWave: Math.max(1, r.maxWave),
      token: r.token,
      local: r.local || !r.token,
      member: r.userId !== null,
      personalBest: r.personalBest
    };
    var overload = wasPlaying && reason === 'overload';
    if (overload) snd('stopAmbience'); else snd('stopAll'); // the overload sting is left to finish
    cleanup(r);
    run = null; // cards and pagination work again before the End_Screen opens
    if (!wasPlaying) { focusLaunch(); return; }
    if (overload) {
      snd('play', 'overload');
      snd('say', 'The haunting has won.', true);
    } else if (byButton === true) {
      snd('say', 'You escaped... for now.', true);
    }
    // The finish request starts now, before the GAME OVER overlay; the End_Screen reads its answer.
    if (!result.local) {
      result.pending = sendFinish(result);
      result.pending.then(null, function () { /* shown on the End_Screen */ });
    }
    showGameOver(reason, result.score, function () { showEndScreen(result); });
  }

  function cleanup(r) {
    r.listeners.forEach(function (l) { l.target.removeEventListener(l.type, l.fn, l.opts); });
    r.listeners = [];
    r.timers.forEach(function (t) { clearTimeout(t); });
    r.timers = [];
    if (r.observer) r.observer.disconnect();
    if (r.resizeObs) r.resizeObs.disconnect();
    r.ghosts.forEach(function (g) { if (g.el.parentNode) g.el.parentNode.removeChild(g.el); });
    r.ghosts = [];
    r.byEl.clear();
    cleanupCards(r);
    Array.prototype.forEach.call(r.arena.querySelectorAll('.gb-ghost, .gb-float, .gb-restore-fx'), function (n) {
      if (n.parentNode) n.parentNode.removeChild(n);
    });
    Array.prototype.forEach.call(r.arena.querySelectorAll('.gb-shake'), function (n) { n.classList.remove('gb-shake'); });
    unmountScoreTracker(r);
    if (r.hud && r.hud.parentNode) r.hud.parentNode.removeChild(r.hud);
    if (r.notice && r.notice.parentNode) r.notice.parentNode.removeChild(r.notice);
    if (r.announcer && r.announcer.parentNode) r.announcer.parentNode.removeChild(r.announcer);
    r.arena.classList.remove('gb-arena');
    r.arena.style.position = r.saved.position;
    r.arena.style.isolation = r.saved.isolation;
    document.documentElement.classList.remove('gb-running');
    if (r.saved.inertNode) {
      r.saved.inertNode.inert = !!r.saved.inert;
      r.saved.inertNode.removeAttribute('data-gb-inert');
    }
  }

  /* ---------- GAME OVER overlay ---------- */

  function gameOverReason(reason) {
    if (reason === 'overload') return 'Haunt Overload! ' + MAX_GHOSTS + ' ghosts took over.';
    if (reason === 'stop') return 'You stopped the run.';
    return 'Run ended.';
  }

  function removeGameOver(o) {
    if (o.timer) { clearTimeout(o.timer); o.timer = 0; }
    if (o.fadeTimer) { clearTimeout(o.fadeTimer); o.fadeTimer = 0; }
    if (o.liveTimer) { clearTimeout(o.liveTimer); o.liveTimer = 0; }
    o.listeners.forEach(function (l) { l.target.removeEventListener(l.type, l.fn, l.opts); });
    o.listeners = [];
    if (o.node && o.node.parentNode) o.node.parentNode.removeChild(o.node);
    if (over === o) over = null;
  }

  /** GAME OVER overlay for about 1.6 s, then done() runs exactly once (also on Escape or a click after the guard). */
  function showGameOver(reason, score, done) {
    if (over) removeGameOver(over);
    var o = { node: null, listeners: [], timer: 0, fadeTimer: 0, liveTimer: 0, finished: false, shownAt: performance.now() };
    over = o;

    function finish() {
      if (o.finished) return;
      o.finished = true;
      removeGameOver(o);
      setTimeout(done, 0); // the End_Screen opens after the current event, never inside the Escape keydown
    }
    function abort() { // view change: no End_Screen over the new view
      if (o.finished) return;
      o.finished = true;
      removeGameOver(o);
      snd('stopAll');
      focusLaunch();
    }
    function on(target, type, fn, opts) {
      target.addEventListener(type, fn, opts);
      o.listeners.push({ target: target, type: type, fn: fn, opts: opts });
    }

    var reasonText = gameOverReason(reason);
    var node = el('div', 'gb-gameover');
    node.tabIndex = -1;
    node.appendChild(el('div', 'gb-gameover-title', 'GAME OVER'));
    node.appendChild(el('p', 'gb-gameover-reason', reasonText));
    node.appendChild(el('p', 'gb-gameover-score', 'Score: ' + score));
    var live = el('div', 'gb-announcer');
    live.setAttribute('aria-live', 'assertive');
    live.setAttribute('aria-atomic', 'true');
    live.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;';
    node.appendChild(live);
    o.node = node;

    function swallow(ev) {
      ev.preventDefault();
      ev.stopPropagation();
    }
    ['mousedown', 'pointerdown', 'touchstart', 'mouseup', 'pointerup'].forEach(function (t) {
      on(node, t, swallow, { passive: false });
    });
    on(node, 'click', function (ev) {
      swallow(ev);
      if (performance.now() - o.shownAt >= GAMEOVER_GUARD_MS) finish();
    }, false);
    on(document, 'keydown', function (ev) {
      if (ev.key !== 'Escape' && ev.key !== 'Esc') return;
      ev.preventDefault();
      ev.stopImmediatePropagation(); // this keydown must not also reach the End_Screen
      finish(); // removes this listener, then opens the End_Screen after the event
    }, true);
    on(window, 'hashchange', abort, false);
    on(window, 'popstate', abort, false);

    document.body.appendChild(node);
    if (document.activeElement && document.activeElement.blur) document.activeElement.blur();
    try { node.focus({ preventScroll: true }); } catch (e) { /* focus is a courtesy */ }
    o.liveTimer = setTimeout(function () {
      o.liveTimer = 0;
      live.textContent = 'Game over. ' + reasonText + ' Score ' + score + '.';
    }, 50);

    o.timer = setTimeout(function () {
      o.timer = 0;
      if (reducedMotion()) { finish(); return; }
      node.classList.add('gb-gameover-out');
      o.fadeTimer = setTimeout(function () { o.fadeTimer = 0; finish(); }, GAMEOVER_FADE_MS);
    }, GAMEOVER_MS);
  }

  /** Sends the finish request for a ended Run. Resolves with the server data; refreshes the credit pill on an award. */
  function sendFinish(res) {
    var payload = { session_token: res.token, score: res.score, ghosts_busted: res.busted, misses: res.misses, max_wave: res.maxWave };
    return Api.post('ghost-quest', { action: 'finish' }, payload).then(function (data) {
      res.token = null; // the token is spent; keep nothing in memory
      if (data && data.reward && data.reward.status === 'awarded' && window.Auth && typeof window.Auth.refresh === 'function') {
        window.Auth.refresh(); // reloads the credit pill and ledger
      }
      return data;
    });
  }

  /* ---------- End_Screen ---------- */

  function formatWait(seconds) {
    var s = Math.max(0, Math.floor(Number(seconds)) || 0);
    var h = Math.floor(s / 3600);
    var m = Math.ceil((s % 3600) / 60);
    if (m === 60) { h += 1; m = 0; }
    if (h > 0) return h + ' h ' + m + ' min';
    return Math.max(1, m) + ' min';
  }

  function showEndScreen(res) {
    if (!window.Modal) return;
    var openedAt = performance.now();
    function guarded() { return performance.now() - openedAt < END_GUARD_MS; } // Input_Guard
    var modal = window.Modal.open({
      title: res.reason === 'overload' ? 'Game over: Haunt Overload!' : 'Game over: Run saved',
      className: 'gb-end-modal',
      dismissOnBackdrop: false,
      dismissOnEscape: false,
      onClose: focusLaunch
    });
    var body = modal.body;
    body.classList.add('gb-end');

    var live = el('p', 'gb-end-message', res.reason === 'overload' ? 'The ghosts took over the catalog.' : 'You stopped the run.');
    body.appendChild(live);

    var stats = el('dl', 'gb-end-stats');
    function stat(label, value, cls) {
      var row = el('div', 'gb-end-stat ' + (cls || ''));
      row.appendChild(el('dt', 'gb-end-stat-label', label));
      var dd = el('dd', 'gb-end-stat-value', value);
      row.appendChild(dd);
      stats.appendChild(row);
      return dd;
    }
    stat('Final Score', res.score, 'gb-end-stat--score');
    stat('Ghosts Busted', res.busted);
    stat('Misses', res.misses);
    var bestLabel = res.local ? 'Local Best' : 'Personal Best';
    var bestVal = stat(bestLabel, '-', 'gb-end-stat--best');
    body.appendChild(stats);

    var status = el('p', 'gb-end-reward', '');
    status.setAttribute('role', 'status');
    body.appendChild(status);

    var actions = el('div', 'gb-end-actions');
    var again = el('button', 'btn gb-btn gb-again', 'Play Again');
    again.type = 'button';
    var board = el('button', 'btn gb-btn gb-leaderboard', 'View Leaderboard');
    board.type = 'button';
    var retry = el('button', 'btn gb-btn gb-retry', 'Retry');
    retry.type = 'button';
    retry.hidden = true;
    actions.appendChild(again);
    actions.appendChild(board);
    actions.appendChild(retry);
    body.appendChild(actions);

    again.addEventListener('click', function () {
      if (guarded()) return;
      modal.close();
      launch();
    });
    board.addEventListener('click', function () {
      if (guarded()) return;
      modal.close();
      if (window.Leaderboard && typeof window.Leaderboard.open === 'function') window.Leaderboard.open('ghosts');
    });

    function setBusy(busy) {
      again.disabled = busy;
      board.disabled = busy;
      retry.disabled = busy;
    }

    function showLocal() {
      var prev = readLocalBest();
      var isBest = res.score > prev;
      if (isBest) writeLocalBest(res.score);
      bestVal.textContent = String(Math.max(prev, res.score));
      if (!res.member) {
        status.textContent = 'Log in to earn +10 credits for reaching ' + REWARD_SCORE + ' points.' + (isBest && res.score > 0 ? ' New local best!' : '');
        var login = el('button', 'btn gb-btn gb-login', 'Sign In / Join');
        login.type = 'button';
        login.addEventListener('click', function () {
          if (guarded()) return;
          if (window.Auth && typeof window.Auth.openDialog === 'function') window.Auth.openDialog('login', login);
        });
        actions.appendChild(login);
      } else {
        status.textContent = 'This run was not saved, so it earns no credits.' + (isBest && res.score > 0 ? ' New local best!' : '');
      }
      setBusy(false);
      again.focus();
    }

    if (res.local) {
      showLocal();
      return;
    }

    var firstTry = true;

    function submit() {
      setBusy(true);
      retry.hidden = true;
      status.textContent = 'Saving your run\u2026';
      status.classList.remove('is-error');
      // The first answer comes from the request that started when the Run ended.
      var req = firstTry && res.pending ? res.pending : sendFinish(res);
      firstTry = false;
      req.then(function (data) {
        var reward = data && data.reward ? data.reward : {};
        var pb = data && data.personal_best !== undefined && data.personal_best !== null ? Number(data.personal_best) : res.score;
        bestVal.textContent = String(pb);
        var text;
        if (reward.status === 'awarded') {
          text = '+' + (Number(reward.credits) || 10) + ' credits earned';
        } else if (reward.status === 'cooldown') {
          var fromTxt = formatLocalTime(reward.next_eligible_at_unix);
          text = fromTxt
            ? 'Daily reward already claimed. You can win 10 credits again from ' + fromTxt + '.'
            : 'Daily reward already claimed. Next reward in ' + formatWait(reward.cooldown_remaining_seconds) + '.';
        } else if (reward.status === 'too_short') {
          text = 'Runs under 5 seconds earn no credits.';
        } else {
          text = (Math.max(0, REWARD_SCORE - res.score)) + ' points short of ' + REWARD_SCORE + ' for the +10 credit reward.';
        }
        if (data && data.is_personal_best && res.score > 0) text += ' New personal best!';
        status.textContent = text;
        setBusy(false);
        again.focus();
      }, function (e) {
        status.textContent = (e && e.message ? e.message : 'Could not save your run.') + ' ';
        status.classList.add('is-error');
        retry.hidden = false;
        setBusy(false);
        again.disabled = false;
        board.disabled = false;
        retry.focus();
      });
    }

    retry.addEventListener('click', function () {
      if (guarded()) return;
      submit();
    });
    submit();
  }

  window.GhostBusters = {
    launch: launch,
    isRunning: function () { return run !== null; },
    isActive: function () { return run !== null || pre !== null || over !== null; }
  };
})();
