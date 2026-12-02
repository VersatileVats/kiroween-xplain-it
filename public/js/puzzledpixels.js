'use strict';
/*
 * Puzzled Pixels: jigsaw mini-game. Exposes window.PuzzledPixels = { launch(), isRunning() }.
 *
 * - The server (api/ghost-quest.php?action=puzzle) only picks an image and a Tear_Map. Everything
 *   else (cutting, shuffling, rotating, snapping) runs in the browser. No result is sent back.
 * - All text is set with textContent, never innerHTML. The image is loaded once per Round and
 *   the 12 Pieces are cut from that one loaded image with canvas clipping.
 * - Sections: constants, state, DOM helpers, overlay (modal), round flow, board, pieces, layout.
 *   Later tasks extend: drag/snap/rotate (pieces section), preview/progress/win (round section).
 */
(function () {
  var GRID_COLS = 4;
  var GRID_ROWS = 3;
  var PIECE_COUNT = GRID_COLS * GRID_ROWS;
  var TRAY_SIZE = PIECE_COUNT / 2;
  // Mirrors the constants in api/lib/puzzle_round_service.php (text only; the server decides).
  var RULES = { base: 1000, floor: 100, perSecond: 2, perTurn: 10, perWrongDrop: 15, mid: 600, high: 850, cap: 10 };
  var DRAG_THRESHOLD = 6;     // px of pointer movement before a press becomes a drag
  var MIN_PIECE_SHORT = 56;   // px, smallest short side of a loose piece before the panel scrolls
  var BOTTOM_RESERVE = 44;    // px, overlay + panel padding left below the pieces panel
  var SVG_NS = 'http://www.w3.org/2000/svg';
  var FOCUSABLE = 'a[href], button, input, select, textarea, [tabindex]';

  /* ---------- State (one object) ---------- */

  var state = null; // null while closed

  function newState(launchEl) {
    return {
      seq: 0,              // Round request counter; stale responses are ignored
      launchEl: launchEl,  // control that gets focus back on close
      overlay: null,
      panel: null,
      content: null,       // area replaced by messages / the game
      progressEl: null,
      timerEl: null,
      headerEl: null,
      stepsEl: null,
      timerId: null,
      liveEl: null,
      savedOverflow: null,
      keyHandler: null,
      resizeObs: null,
      onResize: null,
      round: null          // current Round: { data, img, boardEl, trayLeft, trayRight, pieces[], placed }
    };
  }

  /* ---------- Small DOM helpers ---------- */

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = text;
    return n;
  }

  function svgEl(tag, attrs) {
    var n = document.createElementNS(SVG_NS, tag);
    Object.keys(attrs || {}).forEach(function (k) { n.setAttribute(k, attrs[k]); });
    return n;
  }

  function button(label, cls, onClick) {
    var b = el('button', 'pp-btn' + (cls ? ' ' + cls : ''), label);
    b.type = 'button';
    b.addEventListener('click', onClick);
    return b;
  }

  /** Fisher-Yates shuffle, in place. */
  function shuffle(arr) {
    for (var i = arr.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1));
      var t = arr[i]; arr[i] = arr[j]; arr[j] = t;
    }
    return arr;
  }

  function ghostBustersActive() {
    return !!(window.GhostBusters && typeof window.GhostBusters.isActive === 'function' && window.GhostBusters.isActive());
  }

  /* ---------- Overlay (full-view modal) ---------- */

  function openOverlay(s) {
    var overlay = el('div', 'pp-overlay');
    var panel = el('div', 'pp-panel');
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-modal', 'true');
    panel.setAttribute('aria-label', 'Puzzled Pixels jigsaw. A reference image of the finished picture is shown during play.');
    panel.tabIndex = -1;

    var header = el('div', 'pp-header');
    s.headerEl = header;
    header.appendChild(el('h2', 'pp-title', 'Puzzled Pixels'));
    // Status line: placed, time and turns side by side on one row.
    var stats = el('div', 'pp-stats');
    s.progressEl = el('p', 'pp-progress', '');
    setStatsVisible(s, false);
    stats.appendChild(s.progressEl);
    s.timerEl = el('p', 'pp-progress', '');
    s.timerEl.hidden = true;
    stats.appendChild(s.timerEl);
    s.stepsEl = el('p', 'pp-progress', '');
    s.stepsEl.hidden = true;
    stats.appendChild(s.stepsEl);
    header.appendChild(stats);
    var controls = el('div', 'pp-controls');
    // During a round, Close asks the same question as the old Give up button.
    controls.appendChild(button('Close', 'pp-btn-close', function () {
      var cur = state;
      if (cur && cur.round && !cur.round.won) giveUp(cur); else closeGame();
    }));
    header.appendChild(controls);
    panel.appendChild(header);

    s.liveEl = el('p', 'pp-live');
    s.liveEl.setAttribute('aria-live', 'polite');
    s.liveEl.setAttribute('aria-atomic', 'true');
    s.liveEl.style.cssText = 'position:absolute;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0;';
    panel.appendChild(s.liveEl);

    s.content = el('div', 'pp-content');
    panel.appendChild(s.content);

    overlay.appendChild(panel);
    document.body.appendChild(overlay);
    s.overlay = overlay;
    s.panel = panel;

    // Lock page scroll.
    s.savedOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.documentElement.classList.add('pp-open');

    s.keyHandler = function (ev) {
      if (s.confirmEl) {
        // The Give up dialog owns the keyboard while it is open.
        if (ev.key === 'Escape') { ev.preventDefault(); ev.stopPropagation(); dismissGiveUp(s); }
        else if (ev.key === 'Tab') {
          var btns = s.confirmEl.querySelectorAll('button');
          var firstB = btns[0];
          var lastB = btns[btns.length - 1];
          var act = document.activeElement;
          if (!s.confirmEl.contains(act)) { ev.preventDefault(); firstB.focus(); }
          else if (ev.shiftKey && act === firstB) { ev.preventDefault(); lastB.focus(); }
          else if (!ev.shiftKey && act === lastB) { ev.preventDefault(); firstB.focus(); }
        }
        return;
      }
      if (ev.key === 'Escape') {
        ev.preventDefault();
        if (s.round && s.round.previewOpen) { setPreviewOpen(s.round, false); return; }
        if (s.round && !s.round.won) { giveUp(s); return; }
        closeGame();
        return;
      }
      if (ev.key === 'Tab') trapTab(ev, s);
    };
    document.addEventListener('keydown', s.keyHandler, true);

    panel.focus();
  }

  /** Keep Tab / Shift+Tab inside the dialog. */
  function trapTab(ev, s) {
    var nodes = Array.prototype.filter.call(s.panel.querySelectorAll(FOCUSABLE), function (n) {
      return !n.disabled && n.tabIndex >= 0 && !n.hidden && n.getClientRects().length > 0;
    });
    if (!nodes.length) {
      ev.preventDefault();
      s.panel.focus();
      return;
    }
    var first = nodes[0];
    var last = nodes[nodes.length - 1];
    var active = document.activeElement;
    if (!s.panel.contains(active) || active === s.panel) {
      ev.preventDefault();
      (ev.shiftKey ? last : first).focus();
    } else if (ev.shiftKey && active === first) {
      ev.preventDefault();
      last.focus();
    } else if (!ev.shiftKey && active === last) {
      ev.preventDefault();
      first.focus();
    }
  }

  function closeGame() {
    var s = state;
    if (!s) return;
    state = null;
    s.seq++; // drop any in-flight response
    stopResizeWatch(s);
    stopTimer(s);
    if (s.hintTimer) { clearTimeout(s.hintTimer); s.hintTimer = null; }
    document.removeEventListener('keydown', s.keyHandler, true);
    if (s.overlay && s.overlay.parentNode) s.overlay.parentNode.removeChild(s.overlay);
    document.body.style.overflow = s.savedOverflow || '';
    document.documentElement.classList.remove('pp-open');
    var target = s.launchEl;
    if (target && target.isConnected && typeof target.focus === 'function') target.focus();
  }

  /** Rules, loading and message screens size to their content; the board screen uses the full width. */
  function setCompact(s, on) {
    if (s.panel) s.panel.classList.toggle('pp-panel--compact', on);
  }

  /** Screens with their own Close button hide the header Close, so only one is shown. */
  function setOwnClose(s, on) {
    if (s.panel) s.panel.classList.toggle('pp-panel--own-close', on);
  }

  /** Replace the content area with a message and buttons: [{label, onClick}]. */
  function showMessage(s, text, actions) {
    setCompact(s, true);
    setOwnClose(s, true);
    clearRound(s);
    setStatsVisible(s, false);
    s.content.textContent = '';
    var box = el('div', 'pp-message');
    box.setAttribute('role', 'status');
    box.appendChild(el('p', 'pp-message-text', text));
    var row = el('div', 'pp-message-actions');
    var firstBtn = null;
    (actions || []).forEach(function (a) {
      var b = button(a.label, a.cls || '', a.onClick);
      if (!firstBtn) firstBtn = b;
      row.appendChild(b);
    });
    box.appendChild(row);
    s.content.appendChild(box);
    if (firstBtn) firstBtn.focus();
  }

  /* ---------- Round flow ---------- */

  function requestRound(s, exclude) {
    var seq = ++s.seq;
    setCompact(s, true);
    setOwnClose(s, false);
    clearRound(s);
    setStatsVisible(s, false);
    s.content.textContent = '';
    s.content.appendChild(el('p', 'pp-loading', 'Finding a picture\u2026'));

    window.Api.post('ghost-quest', { action: 'puzzle_start' }, exclude ? { exclude: exclude } : {}).then(function (data) {
      if (state !== s || s.seq !== seq) return;
      if (!data || data.available !== true) {
        showMessage(s, 'No puzzle picture is ready yet. Illustrated explainers are needed before this game can start.', [
          { label: 'Close', onClick: closeGame }
        ]);
        return;
      }
      if (!validRound(data)) {
        showServerError(s, exclude);
        return;
      }
      loadImage(s, seq, data);
    }, function () {
      if (state !== s || s.seq !== seq) return;
      showServerError(s, exclude);
    });
  }

  function showServerError(s, exclude) {
    showMessage(s, 'The puzzle could not be loaded. Please try again.', [
      { label: 'Try again', onClick: function () { requestRound(s, exclude); } },
      { label: 'Close', onClick: closeGame }
    ]);
  }

  function validRound(d) {
    return d && typeof d.image_url === 'string'
      && typeof d.round_id === 'string' && d.round_id !== ''
      && Array.isArray(d.start_rotations) && d.start_rotations.length === PIECE_COUNT
      && d.start_rotations.every(function (r) { return r === 90 || r === 180 || r === 270; })
      && d.width > 0 && d.height > 0
      && d.grid_cols === GRID_COLS && d.grid_rows === GRID_ROWS
      && d.tear_map && Array.isArray(d.tear_map.regions) && d.tear_map.regions.length === PIECE_COUNT;
  }

  /** Load the Scene_Image once; it is the only image request of the Round. */
  function loadImage(s, seq, data) {
    var url = window.Api.mediaUrl ? window.Api.mediaUrl(data.image_url) : '';
    var failed = function () {
      if (state !== s || s.seq !== seq) return;
      showMessage(s, 'The picture could not be loaded.', [
        { label: 'Get a new picture', onClick: function () { requestRound(s, data.image_url); } },
        { label: 'Close', onClick: closeGame }
      ]);
    };
    if (!url) { failed(); return; }
    var img = new Image();
    img.draggable = false;
    img.decoding = 'async';
    img.onload = function () {
      if (state !== s || s.seq !== seq) return;
      startRound(s, data, img);
    };
    img.onerror = failed;
    img.src = url;
  }

  function clearRound(s) {
    stopResizeWatch(s);
    stopTimer(s);
    setStatsVisible(s, false);
    if (s.hintTimer) { clearTimeout(s.hintTimer); s.hintTimer = null; }
    s.round = null;
  }

  function startRound(s, data, img) {
    setCompact(s, false);
    setOwnClose(s, false);
    s.content.textContent = '';
    var round = {
      id: data.round_id,
      data: data,
      img: img,
      boardEl: null,
      trayLeft: null,
      trayRight: null,
      pieces: [],
      placed: 0,
      scale: 1,
      stageEl: null,
      selected: null,
      drag: null,
      z: 10,
      started: false,
      rotationSteps: 0,
      wrongDrops: 0,
      rotateBtn: null,
      rotateBackBtn: null,
      hintEl: null,
      previewEl: null,
      previewOpen: false,
      startTime: 0,
      won: false,
      barEl: null
    };
    s.round = round;

    var stage = el('div', 'pp-stage');
    stage.style.position = 'relative';
    round.stageEl = stage;
    round.trayLeft = el('div', 'pp-tray pp-tray-left');
    round.trayLeft.setAttribute('role', 'group');
    round.trayLeft.setAttribute('aria-label', 'Pieces, left tray');
    round.trayRight = el('div', 'pp-tray pp-tray-right');
    round.trayRight.setAttribute('role', 'group');
    round.trayRight.setAttribute('aria-label', 'Pieces, right tray');

    // Layout: left half = rotate controls + pieces grid; right half = reference (top) + board (bottom).
    var side = el('div', 'pp-side');
    var main = el('div', 'pp-main');

    var trays = el('div', 'pp-trays');
    trays.setAttribute('role', 'group');
    trays.setAttribute('aria-label', 'Loose pieces');
    round.traysEl = trays;
    trays.appendChild(round.trayLeft);
    trays.appendChild(round.trayRight);

    buildPreview(round, main);
    var boardWrap = el('div', 'pp-board-wrap');
    buildBoard(round, boardWrap);
    main.appendChild(boardWrap);

    var bar = el('div', 'pp-controls pp-piece-controls');
    round.rotateBackBtn = button('\u21BA Turn back', '', function () {
      if (round.selected) rotatePiece(s, round.selected, -1);
    });
    round.rotateBackBtn.setAttribute('aria-label', 'Rotate selected piece counter-clockwise (Shift+R)');
    round.rotateBtn = button('Turn \u21BB', '', function () {
      if (round.selected) rotatePiece(s, round.selected, 1);
    });
    round.rotateBtn.setAttribute('aria-label', 'Rotate selected piece clockwise (R)');
    round.hintEl = el('p', 'pp-hint', '');
    round.hintEl.setAttribute('role', 'status');
    bar.appendChild(round.rotateBackBtn);
    bar.appendChild(round.rotateBtn);
    bar.appendChild(button('Shuffle again', '', function () { shuffleAgain(s); }));
    bar.appendChild(round.hintEl);
    round.barEl = bar;
    side.appendChild(bar);
    side.appendChild(trays);
    stage.appendChild(side);
    stage.appendChild(main);
    s.content.appendChild(stage);
    updateRotateButtons(round);

    buildPieces(round);
    dealPieces(round);

    setStatsVisible(s, true);
    updateProgress(s);
    updateStats(s);

    layoutRound(s);
    watchResize(s);
    s.panel.focus();
  }

  function updateProgress(s) {
    if (!s.round) return;
    s.progressEl.textContent = s.round.placed + ' / ' + PIECE_COUNT + ' placed';
  }

  /* ---------- Board (outline only, never any picture content) ---------- */

  function polygonPath(points) {
    var d = '';
    for (var i = 0; i < points.length; i++) {
      d += (i === 0 ? 'M' : 'L') + points[i][0] + ' ' + points[i][1] + ' ';
    }
    return d + 'Z';
  }

  function buildBoard(round, parent) {
    var d = round.data;
    var board = el('div', 'pp-board');
    board.style.aspectRatio = d.width + ' / ' + d.height;
    board.setAttribute('data-pp-board', '');
    board.setAttribute('role', 'group');
    board.setAttribute('aria-label', 'Puzzle board with 12 empty regions');

    var svg = svgEl('svg', {
      'class': 'pp-board-svg',
      viewBox: '0 0 ' + d.width + ' ' + d.height,
      preserveAspectRatio: 'none',
      focusable: 'false'
    });
    svg.setAttribute('aria-hidden', 'true');
    d.tear_map.regions.forEach(function (region) {
      svg.appendChild(svgEl('path', {
        'class': 'pp-region',
        'data-region': String(region.index),
        d: polygonPath(region.points),
        fill: 'none'
      }));
    });
    board.appendChild(svg);
    parent.appendChild(board);
    round.boardEl = board;
  }

  /* ---------- Pieces (cut from the one loaded image) ---------- */

  function buildPieces(round) {
    var d = round.data;
    round.pieces = d.tear_map.regions.map(function (region) {
      var minX = Infinity, minY = Infinity, maxX = -Infinity, maxY = -Infinity;
      region.points.forEach(function (p) {
        if (p[0] < minX) minX = p[0];
        if (p[1] < minY) minY = p[1];
        if (p[0] > maxX) maxX = p[0];
        if (p[1] > maxY) maxY = p[1];
      });
      minX = Math.floor(minX); minY = Math.floor(minY);
      maxX = Math.ceil(maxX); maxY = Math.ceil(maxY);
      var w = Math.max(1, maxX - minX);
      var h = Math.max(1, maxY - minY);

      var canvas = document.createElement('canvas');
      canvas.width = w;
      canvas.height = h;
      canvas.className = 'pp-piece-canvas';
      canvas.draggable = false;
      var ctx = canvas.getContext('2d');
      ctx.save();
      ctx.beginPath();
      region.points.forEach(function (p, i) {
        if (i === 0) ctx.moveTo(p[0] - minX, p[1] - minY);
        else ctx.lineTo(p[0] - minX, p[1] - minY);
      });
      ctx.closePath();
      ctx.clip();
      ctx.drawImage(round.img, -minX, -minY, d.width, d.height);
      ctx.restore();

      canvas.style.cssText = 'display:block;width:100%;height:100%;pointer-events:none;';

      var piece = el('div', 'pp-piece');
      piece.setAttribute('data-piece', String(region.index));
      piece.setAttribute('role', 'button');
      piece.setAttribute('aria-label', pieceLabel(region.index, 0, false));
      piece.tabIndex = 0;
      piece.draggable = false;
      piece.style.boxSizing = 'border-box';
      piece.style.touchAction = 'none';
      piece.appendChild(canvas);

      var slot = el('div', 'pp-slot');
      slot.appendChild(piece);

      var p = {
        index: region.index,
        rotation: 0,       // logical rotation, always 0..359
        visual: 0,         // cumulative angle for the CSS transform (avoids spinning back)
        snapped: false,
        free: false,       // true while the piece lives in the stage instead of a Tray
        lifted: false,
        bbox: { x: minX, y: minY, w: w, h: h },
        el: piece,
        slot: slot,
        tray: null
      };
      attachPieceHandlers(round, p);
      return p;
    });
  }

  function pieceLabel(index, rotation, snapped) {
    if (snapped) return 'Puzzle piece ' + (index + 1) + ', placed';
    return 'Puzzle piece ' + (index + 1) + ', turned ' + rotation + ' degrees';
  }

  function applyRotation(p) {
    p.el.style.transform = 'rotate(' + p.visual + 'deg)' + (p.lifted ? ' scale(1.03)' : '');
    p.el.setAttribute('data-rotation', String(p.rotation));
    p.el.setAttribute('aria-label', pieceLabel(p.index, p.rotation, p.snapped));
  }

  /** Shuffle the pieces (Fisher-Yates), give each a 90/180/270 start, 6 per Tray. */
  function dealPieces(round) {
    var order = shuffle(round.pieces.slice());
    order.forEach(function (p, i) {
      p.rotation = round.data.start_rotations[p.index];
      p.visual = p.rotation;
      applyRotation(p);
      p.tray = i < TRAY_SIZE ? 'left' : 'right';
      (p.tray === 'left' ? round.trayLeft : round.trayRight).appendChild(p.slot);
    });
  }

  /* ---------- Rotate, snap decision (pure, mirror api/lib/puzzle_service.php) ---------- */

  var ROTATION_STEP = 90;
  var SNAP_TOLERANCE_RATIO = 0.08;
  var KEY_NUDGE_PX = 10;

  /** Mirror of puzzle_rotate(): clockwise quarter turns, negative = counter-clockwise, result 0..359. */
  function rotateDegrees(degrees, steps) {
    var r = (degrees + steps * ROTATION_STEP) % 360;
    return r < 0 ? r + 360 : r;
  }

  /** Mirror of puzzle_snap_decision(): own Region, within tolerance, upright. */
  function snapDecision(pieceIndex, regionIndex, distance, rotation, tolerance) {
    return pieceIndex === regionIndex && distance <= tolerance && rotation === 0;
  }

  /** Mirror of puzzle_snap_tolerance(): 8 percent of the Board width. */
  function snapTolerance(boardWidth) {
    return boardWidth * SNAP_TOLERANCE_RATIO;
  }

  /**
   * Hooks for later tasks (5.3). Assign a function to react:
   *   allPlaced(s)         all 12 pieces are placed (Win_State)
   *   firstInteraction(s)  first press, rotate or key on a piece (timer start)
   *   rotated(s)           after each rotation step
   */
  var hooks = { allPlaced: null, firstInteraction: null, rotated: null };

  function callHook(name, s) {
    if (typeof hooks[name] === 'function') hooks[name](s);
  }

  function reducedMotion() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
  }

  function announce(s, text) {
    if (s && s.liveEl) s.liveEl.textContent = text;
  }

  function showHint(s, text) {
    var round = s.round;
    if (!round || !round.hintEl) return;
    round.hintEl.textContent = text;
    announce(s, text);
    if (s.hintTimer) clearTimeout(s.hintTimer);
    s.hintTimer = setTimeout(function () {
      s.hintTimer = null;
      if (s.round && s.round.hintEl) s.round.hintEl.textContent = '';
    }, 2600);
  }

  /* ---------- Geometry helpers ---------- */

  function stageOf(round) {
    return round.stageEl;
  }

  /** Visual center of a piece in client coordinates (rotation keeps the center fixed). */
  function pieceCenter(p) {
    var r = p.el.getBoundingClientRect();
    return { x: r.left + r.width / 2, y: r.top + r.height / 2 };
  }

  /** Put a free piece's center at client point (cx, cy). */
  function setPieceCenter(round, p, cx, cy) {
    var st = stageOf(round);
    var sr = st.getBoundingClientRect();
    var w = p.el.offsetWidth;
    var h = p.el.offsetHeight;
    p.el.style.left = Math.round(cx - sr.left - st.clientLeft - w / 2) + 'px';
    p.el.style.top = Math.round(cy - sr.top - st.clientTop - h / 2) + 'px';
  }

  /** Client-space center of a piece's own Region. */
  function regionCenter(round, p) {
    var b = round.boardEl;
    var br = b.getBoundingClientRect();
    var sc = round.scale;
    return {
      x: br.left + b.clientLeft + (p.bbox.x + p.bbox.w / 2) * sc,
      y: br.top + b.clientTop + (p.bbox.y + p.bbox.h / 2) * sc
    };
  }

  function bringToFront(round, p) {
    round.z = (round.z || 10) + 1;
    p.el.style.zIndex = String(round.z);
  }

  /** Move a piece out of its Tray into the stage, keeping its screen position. */
  function liftToStage(round, p) {
    if (p.free) return;
    var c = pieceCenter(p);
    if (p.slot.parentNode) p.slot.parentNode.removeChild(p.slot);
    stageOf(round).appendChild(p.el);
    p.free = true;
    p.el.style.position = 'absolute';
    // A lifted piece has the Board's own size so it matches its Region when dropped.
    p.el.style.width = p.bbox.w * round.scale + 'px';
    p.el.style.height = p.bbox.h * round.scale + 'px';
    bringToFront(round, p);
    setPieceCenter(round, p, c.x, c.y);
  }

  function returnToTray(round, p) {
    p.el.style.position = '';
    p.el.style.left = '';
    p.el.style.top = '';
    p.el.style.zIndex = '';
    p.free = false;
    p.slot.appendChild(p.el);
    (p.tray === 'left' ? round.trayLeft : round.trayRight).appendChild(p.slot);
  }

  /* ---------- Selection ---------- */

  function selectPiece(round, p) {
    if (round.selected && round.selected !== p) round.selected.el.classList.remove('pp-piece-selected');
    round.selected = p;
    if (p) p.el.classList.add('pp-piece-selected');
    updateRotateButtons(round);
  }

  function updateRotateButtons(round) {
    var off = !round.selected || round.selected.snapped;
    if (round.rotateBtn) round.rotateBtn.disabled = off;
    if (round.rotateBackBtn) round.rotateBackBtn.disabled = off;
  }

  function touchFirst(s) {
    var round = s.round;
    if (round && !round.started) {
      round.started = true;
      callHook('firstInteraction', s);
    }
  }

  /* ---------- Rotate ---------- */

  function rotatePiece(s, p, steps) {
    var round = s.round;
    if (!round || p.snapped) return;
    touchFirst(s);
    p.rotation = rotateDegrees(p.rotation, steps);
    p.visual += steps * ROTATION_STEP;
    round.rotationSteps = (round.rotationSteps || 0) + 1;
    if (reducedMotion()) {
      var prev = p.el.style.transition;
      p.el.style.transition = 'none';
      applyRotation(p);
      void p.el.offsetWidth; // flush so the change is not animated
      p.el.style.transition = prev;
    } else {
      p.el.style.transition = '';
      applyRotation(p);
    }
    callHook('rotated', s);
  }

  /* ---------- Snap ---------- */

  /** Try to snap a piece at its current position. Returns 'snapped', 'turn' or 'none'. */
  function trySnap(s, p) {
    var round = s.round;
    if (!round || p.snapped) return 'none';
    var c = pieceCenter(p);
    var rc = regionCenter(round, p);
    var dist = Math.sqrt(Math.pow(c.x - rc.x, 2) + Math.pow(c.y - rc.y, 2));
    var tol = snapTolerance(round.boardEl.clientWidth);
    if (snapDecision(p.index, p.index, dist, p.rotation, tol)) {
      snapPiece(s, p);
      return 'snapped';
    }
    if (dist <= tol && p.rotation !== 0) {
      showHint(s, 'Almost! This piece needs turning.');
      return 'turn';
    }
    return 'none';
  }

  /** True when the piece's center is over the Board (not a Tray or outside it). */
  function overBoard(round, p) {
    if (!round || !round.boardEl) return false;
    var c = pieceCenter(p);
    var r = round.boardEl.getBoundingClientRect();
    return c.x >= r.left && c.x <= r.right && c.y >= r.top && c.y <= r.bottom;
  }

  function placePiece(round, p) {
    p.el.style.left = Math.round(p.bbox.x * round.scale) + 'px';
    p.el.style.top = Math.round(p.bbox.y * round.scale) + 'px';
    p.el.style.width = p.bbox.w * round.scale + 'px';
    p.el.style.height = p.bbox.h * round.scale + 'px';
  }

  function snapPiece(s, p) {
    var round = s.round;
    if (p.free && p.el.parentNode) p.el.parentNode.removeChild(p.el);
    if (p.slot.parentNode) p.slot.parentNode.removeChild(p.slot);
    p.free = false;
    p.snapped = true;
    p.lifted = false;
    p.rotation = 0;
    p.visual = Math.round(p.visual / 360) * 360;
    p.el.classList.remove('pp-piece-dragging', 'pp-piece-selected');
    p.el.classList.add('pp-piece-snapped');
    p.el.tabIndex = -1;
    p.el.setAttribute('aria-disabled', 'true');
    p.el.style.cssText += ';position:absolute;border:0;box-shadow:none;cursor:default;z-index:1;transition:none;';
    placePiece(round, p);
    round.boardEl.appendChild(p.el);
    applyRotation(p);
    if (round.selected === p) round.selected = null;
    updateRotateButtons(round);
    s.panel.focus();

    if (!reducedMotion() && typeof p.el.animate === 'function') {
      p.el.animate([
        { transform: 'rotate(' + p.visual + 'deg) scale(1.08)' },
        { transform: 'rotate(' + p.visual + 'deg) scale(1)' }
      ], { duration: 180, easing: 'ease-out' });
    }

    round.placed++;
    layoutRound(s); // fewer loose pieces: the rest can grow
    updateProgress(s);
    announce(s, 'Piece placed. ' + round.placed + ' of ' + PIECE_COUNT + ' placed.');
    if (round.placed === PIECE_COUNT) callHook('allPlaced', s);
  }

  /* ---------- Pointer drag ---------- */

  function attachPieceHandlers(round, p) {
    var el0 = p.el;
    el0.addEventListener('dragstart', function (ev) { ev.preventDefault(); });
    el0.addEventListener('selectstart', function (ev) { ev.preventDefault(); });
    el0.addEventListener('contextmenu', function (ev) { ev.preventDefault(); });
    el0.addEventListener('pointerdown', function (ev) { onPiecePointerDown(ev, p); });
    el0.addEventListener('keydown', function (ev) { onPieceKeyDown(ev, p); });
    el0.addEventListener('focus', function () {
      if (!p.snapped && state && state.round) selectPiece(state.round, p);
    });
  }

  function onPiecePointerDown(ev, p) {
    var s = state;
    if (!s || !s.round || p.snapped) return;
    if (ev.pointerType === 'mouse' && ev.button !== 0) return;
    var round = s.round;
    if (round.drag) return;
    ev.preventDefault();
    touchFirst(s);

    var c = pieceCenter(p);
    var dx = ev.clientX - c.x;
    var dy = ev.clientY - c.y;
    // A press only selects the piece. It is lifted once the pointer moves past DRAG_THRESHOLD.
    selectPiece(round, p);
    try { p.el.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    try { p.el.setPointerCapture(ev.pointerId); } catch (e2) { /* ignore */ }

    var drag = { id: ev.pointerId, dx: dx, dy: dy, x: ev.clientX, y: ev.clientY, sx: ev.clientX, sy: ev.clientY, moving: false };
    round.drag = drag;

    var onMove = function (e) {
      if (e.pointerId !== drag.id) return;
      e.preventDefault();
      drag.x = e.clientX;
      drag.y = e.clientY;
      if (!drag.moving) {
        if (Math.sqrt(Math.pow(e.clientX - drag.sx, 2) + Math.pow(e.clientY - drag.sy, 2)) < DRAG_THRESHOLD) return;
        drag.moving = true;
        liftToStage(round, p); // reparenting drops pointer capture, so capture again
        bringToFront(round, p);
        p.lifted = true;
        p.el.classList.add('pp-piece-dragging');
        applyRotation(p);
        try { p.el.setPointerCapture(e.pointerId); } catch (e4) { /* ignore */ }
      }
      setPieceCenter(round, p, e.clientX - drag.dx, e.clientY - drag.dy);
    };
    var finish = function (e, cancelled) {
      if (e.pointerId !== drag.id) return;
      p.el.removeEventListener('pointermove', onMove);
      p.el.removeEventListener('pointerup', onUp);
      p.el.removeEventListener('pointercancel', onCancel);
      try { p.el.releasePointerCapture(e.pointerId); } catch (e3) { /* ignore */ }
      if (s.round !== round) return;
      round.drag = null;
      if (!drag.moving) return; // plain click: selected only, nothing moved or counted
      p.lifted = false;
      p.el.classList.remove('pp-piece-dragging');
      applyRotation(p);
      if (cancelled) return;
      onDrop(s, p, e.clientX, e.clientY);
    };
    var onUp = function (e) { finish(e, false); };
    var onCancel = function (e) { finish(e, true); };
    p.el.addEventListener('pointermove', onMove);
    p.el.addEventListener('pointerup', onUp);
    p.el.addEventListener('pointercancel', onCancel);
  }

  function insideGameView(s, x, y) {
    var r = s.panel.getBoundingClientRect();
    return x >= r.left && x <= r.right && y >= r.top && y <= r.bottom;
  }

  function onDrop(s, p, px, py) {
    var round = s.round;
    if (!round || p.snapped) return;
    var onBoard = overBoard(round, p);
    var res = insideGameView(s, px, py) ? trySnap(s, p) : 'none';
    if (res === 'snapped') return;
    if (onBoard && (res === 'none' || res === 'turn')) round.wrongDrops = (round.wrongDrops || 0) + 1;
    // Any drop that does not snap sends the piece back to its slot in the pieces panel.
    returnToTray(round, p);
    layoutRound(s);
    try { p.el.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    selectPiece(round, p);
    if (res !== 'turn') announce(s, 'Piece returned to the pieces panel.');
  }

  /* ---------- Keyboard ---------- */

  function onPieceKeyDown(ev, p) {
    var s = state;
    if (!s || !s.round || p.snapped) return;
    if (ev.ctrlKey || ev.metaKey || ev.altKey) return;
    var round = s.round;
    var key = ev.key;
    var dx = 0, dy = 0;

    if (key === 'r' || key === 'R') {
      ev.preventDefault();
      rotatePiece(s, p, ev.shiftKey ? -1 : 1);
      return;
    }
    if (key === 'Enter') {
      ev.preventDefault();
      touchFirst(s);
      var onBoard = overBoard(round, p);
      var res = trySnap(s, p);
      if (onBoard && (res === 'none' || res === 'turn')) round.wrongDrops = (round.wrongDrops || 0) + 1;
      if (res === 'none') showHint(s, 'Not close enough to its place yet.');
      return;
    }
    if (key === 'ArrowLeft') dx = -KEY_NUDGE_PX;
    else if (key === 'ArrowRight') dx = KEY_NUDGE_PX;
    else if (key === 'ArrowUp') dy = -KEY_NUDGE_PX;
    else if (key === 'ArrowDown') dy = KEY_NUDGE_PX;
    else return;

    ev.preventDefault();
    touchFirst(s);
    liftToStage(round, p);
    var c = pieceCenter(p);
    var pr = s.panel.getBoundingClientRect();
    var nx = Math.min(pr.right, Math.max(pr.left, c.x + dx));
    var ny = Math.min(pr.bottom, Math.max(pr.top, c.y + dy));
    setPieceCenter(round, p, nx, ny);
    if (document.activeElement !== p.el) {
      try { p.el.focus({ preventScroll: true }); } catch (e) { /* ignore */ }
    }
  }

  /* ---------- Peek_Preview, stats, win, shuffle, give up (task 5.3) ---------- */

  function buildPreview(round, parent) {
    var old = parent.querySelector('.pp-preview');
    if (old && old.parentNode) old.parentNode.removeChild(old);
    var box = el('div', 'pp-preview');
    box.setAttribute('role', 'button');
    box.tabIndex = 0;
    box.setAttribute('aria-expanded', 'false');
    box.setAttribute('aria-label', 'Reference image of the finished picture. Press to enlarge or close.');
    var img = el('img');
    img.alt = '';
    img.setAttribute('aria-hidden', 'true');
    img.draggable = false;
    img.src = round.img.src;
    var label = el('span', 'pp-preview-label', 'Reference');
    label.setAttribute('aria-hidden', 'true');
    label.style.cssText = 'position:absolute;left:0;top:0;padding:2px 8px;font-weight:700;background:var(--amber);color:var(--ink);border-right:3px solid var(--ink);border-bottom:3px solid var(--ink);z-index:1;';
    box.appendChild(img);
    box.appendChild(label);
    box.addEventListener('click', function () { setPreviewOpen(round, !round.previewOpen); });
    box.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ' ') {
        ev.preventDefault();
        setPreviewOpen(round, !round.previewOpen);
      }
    });
    parent.appendChild(box);
    round.previewEl = box;
  }

  function setPreviewOpen(round, open) {
    round.previewOpen = open;
    if (!round.previewEl) return;
    round.previewEl.classList.toggle('pp-preview-enlarged', open);
    round.previewEl.setAttribute('aria-expanded', open ? 'true' : 'false');
  }

  function setStatsVisible(s, on) {
    if (s.progressEl) s.progressEl.hidden = !on;
    if (s.timerEl) s.timerEl.hidden = !on;
    if (s.stepsEl) s.stepsEl.hidden = !on;
  }

  function formatTime(ms) {
    var total = Math.max(0, Math.floor(ms / 1000));
    var m = Math.floor(total / 60);
    var sec = total % 60;
    return m + ':' + (sec < 10 ? '0' : '') + sec;
  }

  function elapsedMs(round) {
    if (round.elapsedFinal !== undefined) return round.elapsedFinal;
    return round.started && round.startTime ? Date.now() - round.startTime : 0;
  }

  function updateStats(s) {
    var round = s.round;
    if (!round) return;
    s.timerEl.textContent = 'Time ' + formatTime(elapsedMs(round));
    s.stepsEl.textContent = 'Turns ' + (round.rotationSteps || 0);
  }

  function stopTimer(s) {
    if (s.timerId) { clearInterval(s.timerId); s.timerId = null; }
  }

  hooks.firstInteraction = function (s) {
    var round = s.round;
    if (!round) return;
    round.startTime = Date.now();
    stopTimer(s);
    s.timerId = setInterval(function () { updateStats(s); }, 500);
    updateStats(s);
  };

  hooks.rotated = function (s) { updateStats(s); };

  /** Mirror of puzzle_is_win(): every one of the 12 pieces is placed. */
  function isWin(placed) {
    return placed === PIECE_COUNT;
  }

  hooks.allPlaced = function (s) {
    var round = s.round;
    if (!round || round.won || !isWin(round.placed)) return;
    round.won = true;
    round.elapsedFinal = elapsedMs(round);
    stopTimer(s);
    updateStats(s);
    setPreviewOpen(round, false);
    if (round.barEl) round.barEl.hidden = true;

    // Finished picture on the Board.
    var pic = el('img');
    pic.alt = '';
    pic.setAttribute('aria-hidden', 'true');
    pic.draggable = false;
    pic.src = round.img.src;
    pic.style.cssText = 'position:absolute;left:0;top:0;width:100%;height:100%;z-index:0;pointer-events:none;';
    round.boardEl.insertBefore(pic, round.boardEl.firstChild);

    // Win highlight: static under reduced motion, a short pulse otherwise.
    round.boardEl.style.outline = '4px solid var(--lime)';
    round.boardEl.style.outlineOffset = '2px';
    if (!reducedMotion() && typeof round.boardEl.animate === 'function') {
      round.boardEl.animate([{ transform: 'scale(1.015)' }, { transform: 'scale(1)' }], { duration: 400, easing: 'ease-out' });
    }

    // Only server values are shown. No local time or turn text.
    var win = el('div', 'pp-win');
    var card = el('div', 'pp-win-card');
    card.setAttribute('role', 'group');
    card.setAttribute('aria-label', 'Puzzle result');
    card.appendChild(el('h3', 'pp-win-title', 'Puzzle complete!'));
    var result = el('div', 'pp-result');
    card.appendChild(result);
    win.appendChild(card);
    var row = el('div', 'pp-controls pp-win-actions');
    var again = button('Play again', 'pp-btn-primary', function () { requestRound(s, round.data.image_url); });
    row.appendChild(again);
    row.appendChild(button('Close', 'pp-btn-close', function () { closeGame(); }));
    card.appendChild(row);
    s.content.appendChild(win);
    round.resultEl = result;
    round.resultRow = row;
    again.focus();
    sendFinish(s, round);
  };

  /**
   * Fill the result card. lines are the plain messages (also announced).
   * opts.stats: server data for the score and tiles; opts.kind: 'ok' | 'info' | 'error' styles the note;
   * opts.badge: credits badge text.
   */
  function setResult(s, round, lines, retry, opts) {
    var box = round.resultEl;
    if (!box) return;
    opts = opts || {};
    box.textContent = '';
    if (opts.stats) {
      var d = opts.stats;
      var scoreBox = el('div', 'pp-win-score');
      scoreBox.appendChild(el('span', 'pp-win-label', 'Score'));
      scoreBox.appendChild(el('span', 'pp-win-score-value', String(d.score)));
      box.appendChild(scoreBox);
      var tiles = el('div', 'pp-win-stats');
      [
        ['Time', formatTime((Number(d.elapsed_seconds) || 0) * 1000), 'pp-win-tile-cyan'],
        ['Turns', String(d.turns), 'pp-win-tile-amber'],
        ['Wrong drops', String(d.wrong_drops), 'pp-win-tile-coral']
      ].forEach(function (t) {
        var tile = el('div', 'pp-win-tile ' + t[2]);
        tile.appendChild(el('span', 'pp-win-label', t[0]));
        tile.appendChild(el('span', 'pp-win-tile-value', t[1]));
        tiles.appendChild(tile);
      });
      box.appendChild(tiles);
    }
    if (opts.badge) box.appendChild(el('p', 'pp-win-badge', opts.badge));
    var noteLines = opts.notes || (opts.stats ? [] : lines);
    noteLines.forEach(function (t) {
      box.appendChild(el('p', 'pp-win-note' + (opts.kind ? ' is-' + opts.kind : ''), t));
    });
    if (round.retryBtn && round.retryBtn.parentNode) round.retryBtn.parentNode.removeChild(round.retryBtn);
    round.retryBtn = null;
    if (retry) {
      round.retryBtn = button('Try again', '', function () { sendFinish(s, round); });
      round.resultRow.insertBefore(round.retryBtn, round.resultRow.firstChild);
    }
    announce(s, lines.join(' '));
  }

  function plural(n, one, many) { return n + ' ' + (n === 1 ? one : many); }

  function statLines(d) {
    return [
      'Score: ' + d.score,
      'Time: ' + formatTime((Number(d.elapsed_seconds) || 0) * 1000),
      'Turns: ' + d.turns,
      'Wrong drops: ' + d.wrong_drops
    ];
  }

  function renderFinish(s, round, d) {
    var reason = d && d.reason;
    var lines;
    if (reason === 'rewarded') {
      var c = Number(d.credits) || 0;
      lines = statLines(d);
      lines.push('Credits earned: ' + c);
      var notes = [];
      if (typeof d.balance === 'number') {
        notes.push('New balance: ' + plural(d.balance, 'credit', 'credits'));
        lines.push(notes[0]);
      }
      setResult(s, round, lines, false, { stats: d, badge: '+' + plural(c, 'credit', 'credits') + ' earned', notes: notes, kind: 'ok' });
      if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
    } else if (reason === 'guest') {
      lines = statLines(d);
      lines.push('Log in to earn credits for puzzles.');
      setResult(s, round, lines, false, { stats: d, notes: ['Log in to earn credits for puzzles.'], kind: 'info' });
    } else if (reason === 'daily_cap') {
      lines = statLines(d);
      lines.push('You reached the daily limit of 10 puzzle credits. No credits this time.');
      setResult(s, round, lines, false, { stats: d, notes: ['You reached the daily limit of 10 puzzle credits. No credits this time.'], kind: 'info' });
    } else {
      // too_fast, too_few_turns, expired, or anything unknown
      setResult(s, round, ['This result was not counted, so no credits were given.'], false, { kind: 'info' });
    }
  }

  function sendFinish(s, round) {
    var seq = s.seq;
    if (round.retryBtn && round.retryBtn.parentNode) {
      round.retryBtn.parentNode.removeChild(round.retryBtn);
      round.retryBtn = null;
    }
    setResult(s, round, ['Saving your result\u2026'], false);
    window.Api.post('ghost-quest', { action: 'puzzle_finish' }, {
      round_id: round.id,
      turns: round.rotationSteps || 0,
      wrong_drops: round.wrongDrops || 0
    }).then(function (data) {
      if (state !== s || s.seq !== seq || s.round !== round) return;
      renderFinish(s, round, data);
    }, function (err) {
      if (state !== s || s.seq !== seq || s.round !== round) return;
      var st = err && err.status;
      if (st === 404 || st === 409) {
        setResult(s, round, ['This result was not counted, so no credits were given.'], false, { kind: 'info' });
      } else {
        setResult(s, round, ['The result could not be saved.'], true, { kind: 'error' });
      }
    });
  }

  /** Re-shuffle the unplaced pieces between Trays. Rotations stay as they are. No server request. */
  function shuffleAgain(s) {
    var round = s.round;
    if (!round || round.won) return;
    touchFirst(s);
    if (round.drag) return;
    var loose = round.pieces.filter(function (p) { return !p.snapped; });
    loose.forEach(function (p) {
      if (p.free) {
        if (p.el.parentNode) p.el.parentNode.removeChild(p.el);
        p.el.style.position = '';
        p.el.style.left = '';
        p.el.style.top = '';
        p.el.style.zIndex = '';
        p.free = false;
        p.slot.appendChild(p.el);
      }
      if (p.slot.parentNode) p.slot.parentNode.removeChild(p.slot);
    });
    shuffle(loose).forEach(function (p, i) {
      p.lifted = false;
      applyRotation(p);
      p.el.classList.remove('pp-piece-selected');
      p.tray = i < Math.ceil(loose.length / 2) ? 'left' : 'right';
      (p.tray === 'left' ? round.trayLeft : round.trayRight).appendChild(p.slot);
    });
    round.selected = null;
    updateRotateButtons(round);
    layoutRound(s);
    announce(s, 'Unplaced pieces shuffled.');
  }

  /** Remove the Give up dialog and give focus back to the game. */
  function dismissGiveUp(s) {
    if (!s.confirmEl) return;
    if (s.confirmEl.parentNode) s.confirmEl.parentNode.removeChild(s.confirmEl);
    s.confirmEl = null;
    var back = s.confirmReturn;
    s.confirmReturn = null;
    if (back && back.focus && document.contains(back)) back.focus();
    else if (s.panel) s.panel.focus();
  }

  /** Ask in-site whether to give up. Nothing is sent until the player confirms. */
  function giveUp(s) {
    if (!s.round || s.round.won || s.confirmEl) return;
    s.confirmReturn = document.activeElement;
    var win = el('div', 'pp-win pp-confirm');
    var card = el('div', 'pp-win-card pp-confirm-card');
    card.setAttribute('role', 'alertdialog');
    card.setAttribute('aria-modal', 'true');
    card.setAttribute('aria-labelledby', 'pp-confirm-title');
    card.setAttribute('aria-describedby', 'pp-confirm-text');
    var title = el('h3', 'pp-win-title', 'Leave this puzzle?');
    title.id = 'pp-confirm-title';
    var text = el('p', 'pp-win-note', 'The round ends with no score and no credits.');
    text.id = 'pp-confirm-text';
    var row = el('div', 'pp-controls pp-win-actions');
    var keep = button('Keep playing', 'pp-btn-primary', function () { dismissGiveUp(s); });
    row.appendChild(keep);
    row.appendChild(button('Leave', 'pp-btn-close', function () { confirmGiveUp(s); }));
    card.appendChild(title);
    card.appendChild(text);
    card.appendChild(row);
    win.appendChild(card);
    s.content.appendChild(win);
    s.confirmEl = win;
    keep.focus();
  }

  /** Close the Round, telling the server first (errors ignored). */
  function confirmGiveUp(s) {
    if (!s.round || s.round.won) { dismissGiveUp(s); return; }
    try {
      var p = window.Api.post('ghost-quest', { action: 'puzzle_abandon' }, { round_id: s.round.id });
      if (p && typeof p.then === 'function') p.then(function () {}, function () {});
    } catch (e) { /* ignored */ }
    closeGame();
  }

  /** Keep every free piece's center inside the game view after a resize. */
  function keepFreePiecesInside(s) {
    var round = s.round;
    if (!round || !s.panel) return;
    var pr = s.panel.getBoundingClientRect();
    round.pieces.forEach(function (p) {
      if (!p.free || p.snapped) return;
      var c = pieceCenter(p);
      var nx = Math.min(pr.right, Math.max(pr.left, c.x));
      var ny = Math.min(pr.bottom, Math.max(pr.top, c.y));
      if (nx !== c.x || ny !== c.y) setPieceCenter(round, p, nx, ny);
    });
  }

  /* ---------- Layout / resize ---------- */

  /** Size every piece for the current Board width. A square slot leaves room for turning. */
  function layoutRound(s) {
    var round = s.round;
    if (!round || !round.boardEl) return;
    var boardW = round.boardEl.clientWidth;
    if (boardW <= 0) return;
    var scale = boardW / round.data.width;
    round.scale = scale;
    var trayScale = looseScale(s, scale);
    round.trayScale = trayScale;
    round.pieces.forEach(function (p) {
      if (p.snapped || p.free) {
        // On the Board or being dragged: always the Board's own scale.
        p.el.style.width = p.bbox.w * scale + 'px';
        p.el.style.height = p.bbox.h * scale + 'px';
        if (p.snapped) placePiece(round, p);
        return;
      }
      var w = p.bbox.w * scale * trayScale;
      var h = p.bbox.h * scale * trayScale;
      var side = Math.max(w, h);
      p.el.style.width = w + 'px';
      p.el.style.height = h + 'px';
      p.slot.style.width = side + 'px';
      p.slot.style.height = side + 'px';
    });
    keepFreePiecesInside(s);
  }

  /**
   * Display factor (0..1) for loose pieces so every unplaced piece fits the pieces panel
   * without scrolling. Picks the column count that gives the largest square slot inside the
   * panel's width and the height budget (viewport height below the panel's top edge). The
   * factor never drops below what keeps the smallest piece's short side at MIN_PIECE_SHORT px;
   * past that the panel scrolls instead.
   */
  function looseScale(s, scale) {
    var round = s.round;
    var trays = round.traysEl;
    if (!trays || !s.panel) return 1;
    var loose = round.pieces.filter(function (p) { return !p.snapped; });
    if (!loose.length) return 1;

    var cs = window.getComputedStyle(trays);
    var padX = (parseFloat(cs.paddingLeft) || 0) + (parseFloat(cs.paddingRight) || 0);
    var padY = (parseFloat(cs.paddingTop) || 0) + (parseFloat(cs.paddingBottom) || 0);
    var gap = parseFloat(cs.columnGap) || parseFloat(cs.gap) || 10;
    var rowGap = parseFloat(cs.rowGap) || gap;
    var frameX = trays.offsetWidth - trays.clientWidth;
    var frameY = trays.offsetHeight - trays.clientHeight;

    // Height budget: viewport minus the panel's top part above the pieces, minus the
    // overlay and panel margins at the bottom.
    var offsetInPanel = trays.getBoundingClientRect().top - s.panel.getBoundingClientRect().top;
    var viewH = window.innerHeight || document.documentElement.clientHeight || 0;
    var outerH = viewH - BOTTOM_RESERVE - offsetInPanel;
    var availW = trays.offsetWidth - padX - frameX;
    var availH = outerH - padY - frameY;
    trays.style.maxHeight = Math.max(outerH, 0) + 'px';
    if (availW <= 0 || availH <= 0) return 1;

    var n = loose.length;
    var maxSide = 0;
    var minShort = Infinity;
    loose.forEach(function (p) {
      var w = p.bbox.w * scale;
      var h = p.bbox.h * scale;
      if (Math.max(w, h) > maxSide) maxSide = Math.max(w, h);
      if (Math.min(w, h) < minShort) minShort = Math.min(w, h);
    });
    if (maxSide <= 0) return 1;

    var best = 0;
    for (var cols = 1; cols <= n; cols++) {
      var rows = Math.ceil(n / cols);
      var cell = Math.min(
        (availW - gap * (cols - 1)) / cols,
        (availH - rowGap * (rows - 1)) / rows
      );
      if (cell > best) best = cell;
    }
    var f = best / maxSide;
    var floor = minShort > 0 ? MIN_PIECE_SHORT / minShort : 1;
    f = Math.max(f, Math.min(floor, 1));
    return Math.max(0.05, Math.min(1, f));
  }

  function watchResize(s) {
    s.onResize = function () { layoutRound(s); };
    if (typeof ResizeObserver === 'function' && s.round && s.round.boardEl) {
      s.resizeObs = new ResizeObserver(s.onResize);
      s.resizeObs.observe(s.round.boardEl);
    }
    window.addEventListener('resize', s.onResize);
  }

  function stopResizeWatch(s) {
    if (s.resizeObs) { s.resizeObs.disconnect(); s.resizeObs = null; }
    if (s.onResize) { window.removeEventListener('resize', s.onResize); s.onResize = null; }
  }

  /* ---------- Public API ---------- */

  function launch() {
    if (state) return;
    if (ghostBustersActive()) return;
    if (!window.Api || typeof window.Api.get !== 'function') return;
    var active = document.activeElement;
    var launchEl = (active && active.closest && active.closest('[data-pp-launch]')) || document.querySelector('[data-pp-launch]');
    state = newState(launchEl);
    openOverlay(state);
    showRules(state);
  }

  /** Rules screen shown before the first round. No server call, no image. */
  function showRules(s) {
    setCompact(s, true);
    setOwnClose(s, true);
    clearRound(s);
    setStatsVisible(s, false);
    s.content.textContent = '';
    var box = el('div', 'pp-rules');
    box.appendChild(el('h3', 'pp-rules-title', 'How to play'));

    function card(cls, heading, items) {
      var c = el('section', 'pp-rules-card ' + cls);
      c.appendChild(el('h4', 'pp-rules-heading', heading));
      var ul = el('ul', 'pp-rules-list');
      items.forEach(function (t) { ul.appendChild(el('li', null, t)); });
      c.appendChild(ul);
      return c;
    }

    var grid = el('div', 'pp-rules-grid');
    grid.appendChild(card('pp-rules-play', 'The puzzle', [
      PIECE_COUNT + ' pieces, shuffled and rotated.',
      'Drag pieces onto the board.',
      'Turn buttons rotate a selected piece 90 degrees.',
      'The reference image is always visible.',
      'Shuffle again only reorders the pieces.',
      'Close ends the round with no score.'
    ]));
    grid.appendChild(card('pp-rules-score', 'Score', [
      'Starts at ' + RULES.base + '.',
      'Minus ' + RULES.perSecond + ' per second.',
      'Minus ' + RULES.perTurn + ' per extra turn beyond the minimum.',
      'Minus ' + RULES.perWrongDrop + ' per wrong drop on the board.',
      'Never below ' + RULES.floor + '.',
      'The server computes the result.'
    ]));
    grid.appendChild(card('pp-rules-credits', 'Credits', [
      'Score under ' + RULES.mid + ': 1 credit.',
      RULES.mid + ' to ' + (RULES.high - 1) + ': 2 credits.',
      RULES.high + ' or more: 3 credits.',
      'Limit of ' + RULES.cap + ' credits per day.',
      'Members need a logged-in account with a confirmed email to earn credits.',
      'Guests can play but earn nothing.'
    ]));
    box.appendChild(grid);

    var row = el('div', 'pp-rules-actions');
    var start = button('Start puzzle', 'pp-btn-primary', function () { requestRound(s, null); });
    row.appendChild(start);
    row.appendChild(button('Close', 'pp-btn-close', function () { closeGame(); }));
    box.appendChild(row);
    s.content.appendChild(box);
    start.focus();
  }

  function isRunning() {
    return state !== null;
  }

  window.PuzzledPixels = { launch: launch, isRunning: isRunning };
})();
