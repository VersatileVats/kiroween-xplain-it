/*
 * Studio: renders a draft's timed scenes to a canvas and records a video.
 * This file currently holds only the pure helpers (no DOM access):
 *   Studio.pickMimeType(isSupported)
 *   Studio.sceneAt(scenes, t)
 *   Studio.scaleTimeline(scenes, audioSeconds)
 */
var Studio = (function () {
  'use strict';

  var MIME_CANDIDATES = [
    'video/mp4;codecs=avc1.42E01E,mp4a.40.2',
    'video/mp4;codecs=avc1,mp4a.40.2',
    'video/mp4',
    'video/webm;codecs=vp9,opus',
    'video/webm;codecs=vp8,opus',
    'video/webm'
  ];

  var MIN_SCALE = 0.6;
  var MAX_SCALE = 1.6;

  /** First candidate type the predicate accepts, else null. */
  function pickMimeType(isSupported) {
    if (typeof isSupported !== 'function') return null;
    for (var i = 0; i < MIME_CANDIDATES.length; i++) {
      var ok = false;
      try { ok = !!isSupported(MIME_CANDIDATES[i]); } catch (e) { ok = false; }
      if (ok) return MIME_CANDIDATES[i];
    }
    return null;
  }

  /** Scene active at time t (clamped to first/last scene). */
  function sceneAt(scenes, t) {
    if (!Array.isArray(scenes) || scenes.length === 0) return null;
    var time = Number(t);
    if (!isFinite(time)) time = 0;

    var index = scenes.length - 1;
    if (time < Number(scenes[0].start)) {
      index = 0;
    } else {
      for (var i = 0; i < scenes.length; i++) {
        var s = Number(scenes[i].start);
        var end = s + Number(scenes[i].duration);
        if (time >= s && time < end) { index = i; break; }
      }
    }

    var scene = scenes[index];
    var dur = Number(scene.duration);
    var localT = time - Number(scene.start);
    if (localT < 0) localT = 0;
    if (dur > 0 && localT > dur) localT = dur;
    var progress = dur > 0 ? localT / dur : 1;
    if (progress < 0) progress = 0;
    if (progress > 1) progress = 1;
    return { index: index, scene: scene, localT: localT, progress: progress };
  }

  /**
   * New scenes whose durations are scaled so the last scene ends at
   * audioSeconds (scale clamped to 0.6..1.6), starts recomputed contiguously
   * from 0. Input is not mutated.
   */
  function scaleTimeline(scenes, audioSeconds) {
    if (!Array.isArray(scenes)) return [];
    var total = 0;
    for (var i = 0; i < scenes.length; i++) total += Number(scenes[i].duration) || 0;

    var target = Number(audioSeconds);
    var factor = 1;
    if (total > 0 && isFinite(target) && target > 0) {
      factor = target / total;
      if (factor < MIN_SCALE) factor = MIN_SCALE;
      if (factor > MAX_SCALE) factor = MAX_SCALE;
    }

    var out = [];
    var cursor = 0;
    for (var j = 0; j < scenes.length; j++) {
      var copy = {};
      for (var k in scenes[j]) {
        if (Object.prototype.hasOwnProperty.call(scenes[j], k)) copy[k] = scenes[j][k];
      }
      var d = (Number(scenes[j].duration) || 0) * factor;
      copy.start = cursor;
      copy.duration = d;
      cursor += d;
      out.push(copy);
    }
    return out;
  }

  /* ------------------------------------------------------------------ */
  /* Canvas drawing (all text through fillText, never HTML)              */
  /* ------------------------------------------------------------------ */

  var CANVAS_W = 960;
  var CANVAS_H = 540;
  var INK = '#141414';
  var THEMES = { amber: '#FFBE0B', lime: '#7AE582', coral: '#FF6B6B', cyan: '#4CC9F0' };
  var FONT_HEAD = '"Bricolage Grotesque", "Space Grotesk", system-ui, sans-serif';
  var FONT_BODY = '"Space Grotesk", system-ui, sans-serif';
  var MAX_ITEMS = 4;

  /** Greedy word wrap using measureText. Returns at most maxLines lines. */
  function wrapLines(ctx, text, maxWidth, maxLines) {
    var words = String(text == null ? '' : text).split(/\s+/).filter(Boolean);
    var lines = [];
    var line = '';
    for (var i = 0; i < words.length; i++) {
      var trial = line ? line + ' ' + words[i] : words[i];
      if (line && ctx.measureText(trial).width > maxWidth) {
        lines.push(line);
        line = words[i];
      } else {
        line = trial;
      }
    }
    if (line) lines.push(line);
    if (maxLines && lines.length > maxLines) {
      lines = lines.slice(0, maxLines);
      lines[maxLines - 1] = lines[maxLines - 1].replace(/\s*\S{0,3}$/, '') + '\u2026';
    }
    return lines;
  }

  /**
   * Draw one scene frame.
   * localT: seconds into the scene; progress: 0..1 within the scene;
   * totalProgress: 0..1 across the whole video (drives the progress strip).
   */
  function drawProgressStrip(ctx, totalProgress, color) {
    var tp = Math.min(1, Math.max(0, Number(totalProgress) || 0));
    ctx.save();
    ctx.globalAlpha = 1;
    ctx.fillStyle = INK;
    ctx.fillRect(0, CANVAS_H - 10, CANVAS_W, 10);
    ctx.fillStyle = color || THEMES.amber;
    ctx.fillRect(0, CANVAS_H - 8, CANVAS_W * tp, 6);
    ctx.restore();
  }

  /**
   * alpha (optional, default 1) multiplies everything drawn. The progress
   * strip is drawn only when totalProgress is a number (drawFrame passes null
   * and draws the strip itself, last).
   */
  function drawScene(ctx, scene, localT, progress, totalProgress, alpha) {
    var s = scene || {};
    var bg = THEMES[s.theme] || THEMES.amber;
    var pad = 56;
    var maxW = CANVAS_W - pad * 2;
    var a = (alpha == null || !isFinite(Number(alpha))) ? 1 : Math.min(1, Math.max(0, Number(alpha)));

    ctx.save();
    ctx.globalAlpha = a;
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, CANVAS_W, CANVAS_H);

    // Framed panel with a hard shadow.
    ctx.fillStyle = INK;
    ctx.fillRect(pad / 2 + 8, pad / 2 + 8, CANVAS_W - pad, CANVAS_H - pad - 6);
    ctx.fillStyle = '#FAF6EE';
    ctx.fillRect(pad / 2, pad / 2, CANVAS_W - pad, CANVAS_H - pad - 6);
    ctx.strokeStyle = INK;
    ctx.lineWidth = 4;
    ctx.strokeRect(pad / 2, pad / 2, CANVAS_W - pad, CANVAS_H - pad - 6);

    // Heading, with a small slide-in during the first 0.4 s of the scene.
    var enter = Math.min(1, Math.max(0, Number(localT) / 0.4));
    if (!isFinite(enter)) enter = 1;
    var textX = pad + 8;
    var y = pad + 52;
    ctx.textBaseline = 'alphabetic';
    ctx.textAlign = 'left';
    ctx.globalAlpha = enter * a;
    ctx.fillStyle = INK;
    ctx.font = '800 48px ' + FONT_HEAD;
    var headLines = wrapLines(ctx, s.heading, maxW - 16, 2);
    for (var h = 0; h < headLines.length; h++) {
      ctx.fillText(headLines[h], textX, y + (1 - enter) * 16);
      y += 56;
    }
    // Accent underline in the theme colour.
    ctx.fillStyle = bg;
    ctx.fillRect(textX, y - 36, 120, 8);
    ctx.strokeStyle = INK;
    ctx.lineWidth = 2;
    ctx.strokeRect(textX, y - 36, 120, 8);

    // Body text.
    y += 18;
    ctx.fillStyle = INK;
    ctx.font = '500 28px ' + FONT_BODY;
    var textLines = wrapLines(ctx, s.text, maxW - 16, 4);
    for (var t = 0; t < textLines.length; t++) {
      ctx.fillText(textLines[t], textX, y);
      y += 38;
    }

    // Bullet items, revealed one after another through the scene.
    var items = Array.isArray(s.items) ? s.items.slice(0, MAX_ITEMS) : [];
    ctx.font = '600 24px ' + FONT_BODY;
    y += 6;
    for (var b = 0; b < items.length; b++) {
      var reveal = items.length ? (b + 1) / (items.length + 1) : 0;
      if (progress < reveal * 0.6 && progress < 1) continue;
      ctx.fillStyle = bg;
      ctx.fillRect(textX, y - 18, 18, 18);
      ctx.strokeStyle = INK;
      ctx.lineWidth = 2;
      ctx.strokeRect(textX, y - 18, 18, 18);
      ctx.fillStyle = INK;
      var itemLine = wrapLines(ctx, items[b], maxW - 60, 1)[0] || '';
      ctx.fillText(itemLine, textX + 34, y);
      y += 34;
    }
    ctx.globalAlpha = 1;
    ctx.restore();

    // Thin progress strip along the bottom edge.
    if (typeof totalProgress === 'number') drawProgressStrip(ctx, totalProgress, bg);
  }

  /** Caption bar: paper fill, ink border, hard shadow, heading + up to 2 text lines. */
  function drawCaptionBar(ctx, scene, alpha) {
    var s = scene || {};
    var accent = THEMES[s.theme] || THEMES.amber;
    var x = 32;
    var w = CANVAS_W - 64 - 8;
    var innerW = w - 32;
    var headH = 30;
    var lineH = 28;

    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.textBaseline = 'alphabetic';
    ctx.textAlign = 'left';
    ctx.font = '500 22px ' + FONT_BODY;
    var lines = wrapLines(ctx, s.text, innerW, 2);
    var h = 16 + headH + lines.length * lineH + 10;
    var y = CANVAS_H - 24 - 8 - h;

    ctx.fillStyle = INK;
    ctx.fillRect(x + 8, y + 8, w, h);
    ctx.fillStyle = '#FAF6EE';
    ctx.fillRect(x, y, w, h);
    ctx.fillStyle = accent;
    ctx.fillRect(x, y, 10, h);
    ctx.strokeStyle = INK;
    ctx.lineWidth = 4;
    ctx.strokeRect(x, y, w, h);

    var tx = x + 26;
    var ty = y + 16 + 22;
    ctx.fillStyle = INK;
    ctx.font = '800 26px ' + FONT_HEAD;
    var head = wrapLines(ctx, s.heading, innerW - 10, 1)[0] || '';
    ctx.fillText(head, tx, ty);
    ctx.font = '500 22px ' + FONT_BODY;
    for (var i = 0; i < lines.length; i++) {
      ctx.fillText(lines[i], tx, ty + 12 + (i + 1) * lineH - 6);
    }
    ctx.restore();
  }

  /** Full-bleed illustration with Ken Burns motion plus caption bar. */
  function drawImageScene(ctx, scene, img, index, progress, alpha) {
    var iw = img.naturalWidth || img.width;
    var ih = img.naturalHeight || img.height;
    var tr = kenBurnsTransform(index, progress);
    var r = coverRect(iw, ih, CANVAS_W, CANVAS_H, tr.zoom, tr.panX, tr.panY);
    ctx.save();
    ctx.globalAlpha = alpha;
    ctx.drawImage(img, r.sx, r.sy, r.sw, r.sh, 0, 0, CANVAS_W, CANVAS_H);
    ctx.restore();
    drawCaptionBar(ctx, scene, alpha);
  }

  function drawOneScene(ctx, scene, img, index, localT, progress, alpha) {
    if (img) drawImageScene(ctx, scene, img, index, progress, alpha);
    else drawScene(ctx, scene, localT, progress, null, alpha);
  }

  /**
   * One frame at time t. images[i] is a loaded Image or null (card fallback).
   * During the first fadeSeconds of a scene the previous scene (at progress 1)
   * is drawn underneath and the current one fades in over it.
   */
  function drawFrame(ctx, scenes, images, t, total) {
    var hit = sceneAt(scenes, t);
    if (!hit) return;
    var imgs = Array.isArray(images) ? images : [];
    var i = hit.index;
    var alpha = 1;
    if (i > 0) {
      alpha = crossfadeAlpha(hit.localT, fadeSeconds(hit.scene.duration));
      if (alpha < 1) drawOneScene(ctx, scenes[i - 1], imgs[i - 1] || null, i - 1, scenes[i - 1].duration, 1, 1);
    }
    drawOneScene(ctx, hit.scene, imgs[i] || null, i, hit.localT, hit.progress, alpha);
    var tp = total > 0 ? Math.min(1, Math.max(0, t / total)) : 0;
    drawProgressStrip(ctx, tp, THEMES[hit.scene.theme] || THEMES.amber);
  }

  /** Draw the frame for time t using the scene list (static preview helper). */
  function drawAt(ctx, scenes, images, t, totalSeconds) {
    drawFrame(ctx, scenes, images, t, totalSeconds);
  }

  var IMAGE_TIMEOUT_MS = 8000;

  function loadOneImage(url) {
    return new Promise(function (resolve) {
      if (!url || typeof Image === 'undefined') { resolve(null); return; }
      var done = false;
      var img = new Image();
      var timer = setTimeout(function () { finish(null); }, IMAGE_TIMEOUT_MS);
      function finish(v) {
        if (done) return;
        done = true;
        clearTimeout(timer);
        img.onload = null;
        img.onerror = null;
        resolve(v);
      }
      img.onload = function () {
        if (typeof img.decode === 'function') {
          img.decode().then(function () { finish(img); }, function () { finish(img); });
        } else {
          finish(img);
        }
      };
      img.onerror = function () { finish(null); };
      img.src = url; // same-origin only: never set crossOrigin
    });
  }

  /** Same-origin Images for each scene's image_url; null on error or timeout. */
  function loadSceneImages(scenes) {
    var list = Array.isArray(scenes) ? scenes : [];
    return Promise.all(list.map(function (s) {
      var url = '';
      if (s && typeof s.image_url === 'string' && s.image_url && typeof Api !== 'undefined' && Api && typeof Api.mediaUrl === 'function') {
        url = Api.mediaUrl(s.image_url);
      }
      return loadOneImage(url);
    }));
  }

  /* ------------------------------------------------------------------ */
  /* Capability check                                                    */
  /* ------------------------------------------------------------------ */

  /** Returns null when recording is possible, else a message naming the problem. */
  function capabilityProblem() {
    var advice = ' Please use a current version of Chrome, Edge, Firefox or Safari.';
    if (typeof window === 'undefined' || !window.MediaRecorder) {
      return 'This browser does not support MediaRecorder, so the video cannot be recorded.' + advice;
    }
    if (typeof HTMLCanvasElement === 'undefined' || !HTMLCanvasElement.prototype.captureStream) {
      return 'This browser cannot capture canvas output (captureStream is missing), so the video cannot be recorded.' + advice;
    }
    return null;
  }

  /* ------------------------------------------------------------------ */
  /* Studio modal                                                        */
  /* ------------------------------------------------------------------ */

  // Session states (design.md "Studio state machine").
  var STATES = {
    READY: 'ready',
    RENDERING: 'rendering',
    UPLOADING: 'uploading',
    UPLOAD_FAILED: 'uploadFailed',
    SAVED: 'saved'
  };

  function el(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = String(text);
    return node;
  }

  /** options: { onPublished(draft), onChanged(draft, kind) } (both optional). */
  function open(draft, balance, options) {
    draft = draft || {};
    var scenes = Array.isArray(draft.scenes) ? draft.scenes : [];
    var hasScenes = draft.has_scenes != null ? !!draft.has_scenes : scenes.length > 0;

    var session = {
      draft: draft,
      balance: balance,
      options: options || {},
      scenes: scenes,
      hasScenes: hasScenes,
      state: STATES.READY,
      problem: capabilityProblem(),
      images: [],          // loaded scene Images (null = card fallback)
      imagesPromise: null,
      blob: null,          // recorded video, kept for "Retry upload" (16.3/16.4)
      mimeType: null,      // chosen by 16.3 via pickMimeType
      savedPath: draft.has_video ? (draft.media_path || true) : null,
      hoverIndex: null,    // scene previewed full size while hovered/focused
      ui: {},
      modal: null
    };

    var modal = Modal.open({
      title: draft.title || 'Your explainer',
      className: 'studio-modal',
      onClose: function () { onStudioClose(session); }
    });
    session.modal = modal;

    var body = modal.body;
    var ui = session.ui;

    ui.canvas = el('canvas', 'studio-canvas');
    ui.canvas.width = CANVAS_W;
    ui.canvas.height = CANVAS_H;
    ui.canvas.setAttribute('role', 'img');
    ui.canvas.setAttribute('aria-label', 'Video preview of the first scene');
    body.appendChild(ui.canvas);

    ui.status = el('p', 'studio-status');
    ui.status.setAttribute('role', 'status');
    ui.status.setAttribute('aria-live', 'polite');
    body.appendChild(ui.status);

    ui.thumbs = el('div', 'studio-thumbs');
    ui.thumbs.hidden = true;
    ui.thumbsTitle = el('p', 'studio-thumbs-title', 'Choose thumbnail');
    ui.thumbsTitle.id = 'studio-thumbs-title-' + (draft.id || '0');
    ui.thumbsList = el('div', 'studio-thumbs-list');
    ui.thumbsList.setAttribute('role', 'group');
    ui.thumbsList.setAttribute('aria-labelledby', ui.thumbsTitle.id);
    ui.thumbsTitle.appendChild(el('span', 'studio-thumbs-hint muted', ' Hover to see a scene full size above, click to use it.'));
    ui.thumbsMsg = el('p', 'studio-thumbs-msg muted');
    ui.thumbsMsg.setAttribute('role', 'status');
    ui.thumbsMsg.hidden = true;
    ui.thumbs.appendChild(ui.thumbsTitle);
    ui.thumbs.appendChild(ui.thumbsList);
    ui.thumbs.appendChild(ui.thumbsMsg);
    // Hover/focus preview ends when the pointer or focus leaves the tiles.
    ui.thumbsList.addEventListener('mouseleave', function () { setHoverPreview(session, null); });
    ui.thumbsList.addEventListener('focusout', function (ev) {
      if (!ev.relatedTarget || !ui.thumbsList.contains(ev.relatedTarget)) setHoverPreview(session, null);
    });
    body.appendChild(ui.thumbs);

    ui.summary = el('p', 'studio-summary', draft.summary || '');
    ui.bodyText = el('div', 'studio-body');
    var paras = String(draft.body || '').split(/\n{2,}/);
    for (var i = 0; i < paras.length; i++) {
      if (paras[i].trim()) ui.bodyText.appendChild(el('p', null, paras[i].trim()));
    }
    body.appendChild(ui.summary);
    body.appendChild(ui.bodyText);

    ui.note = el('p', 'studio-note muted', 'Rendering and uploading the video cost no credits.' +
      (draft.scene_images_enabled ? ' Illustrations cost no extra credits.' : ''));
    body.appendChild(ui.note);

    ui.publishReason = el('p', 'studio-publish-reason muted');
    ui.publishReason.id = 'studio-publish-reason-' + (draft.id || '0');
    body.appendChild(ui.publishReason);

    var actions = el('div', 'studio-actions');
    ui.render = el('button', 'auth-btn studio-render', 'Render video');
    ui.render.type = 'button';
    ui.illustrate = el('button', 'auth-btn studio-illustrate', 'Illustrate missing scenes');
    ui.illustrate.type = 'button';
    ui.illustrate.hidden = true;
    ui.retry = el('button', 'auth-btn studio-retry', 'Retry upload');
    ui.retry.type = 'button';
    ui.retry.hidden = true;
    ui.narrate = el('button', 'auth-btn studio-narrate', 'Retry narration');
    ui.narrate.type = 'button';
    var draftVersion = Math.floor(Number(draft.version)) || 0;
    ui.publish = el('button', 'auth-btn primary studio-publish',
      draftVersion > 1 ? 'Publish v' + draftVersion : 'Publish to catalog');
    ui.publish.type = 'button';
    ui.publish.setAttribute('aria-describedby', ui.publishReason.id);
    ui.keep = el('button', 'auth-btn studio-keep', 'Close, keep as draft');
    ui.keep.type = 'button';
    actions.appendChild(ui.illustrate);
    actions.appendChild(ui.render);
    actions.appendChild(ui.retry);
    actions.appendChild(ui.narrate);
    actions.appendChild(ui.publish);
    actions.appendChild(ui.keep);
    body.appendChild(actions);

    ui.keep.addEventListener('click', function () { modal.close(); });
    ui.render.addEventListener('click', function () { onRenderClick(session); });
    ui.illustrate.addEventListener('click', function () { onIllustrateClick(session); });
    ui.retry.addEventListener('click', function () { onRetryUploadClick(session); });
    ui.publish.addEventListener('click', function () { onPublishClick(session); });
    ui.narrate.addEventListener('click', function () { onNarrateClick(session); });

    // Draft already has a saved video: show it, with "Render again" to replace it.
    if (draft.media_path && Api.mediaUrl(draft.media_path)) {
      session.savedPath = draft.media_path;
      showSavedVideo(session);
      session.state = STATES.SAVED;
    }

    // Static preview of the first scene.
    if (hasScenes) {
      var ctx = ui.canvas.getContext('2d');
      var total = 0;
      for (var s = 0; s < scenes.length; s++) total += Number(scenes[s].duration) || 0;
      var draw = function () { drawAt(ctx, scenes, session.images, 0, total); };
      draw();
      // Illustrations load in the background; redraw the preview when ready.
      session.imagesPromise = loadSceneImages(scenes).then(function (imgs) {
        session.images = imgs;
        if (!session.closed && session.state === STATES.READY) drawStage(session);
        return imgs;
      });
      // Redraw once web fonts are ready so the heading uses the display font.
      if (document.fonts && document.fonts.ready) document.fonts.ready.then(function () {
        if (session.state === STATES.READY) drawStage(session);
      });
    } else {
      ui.canvas.setAttribute('aria-label', 'No video scenes for this draft');
    }

    refreshControls(session);
    return session;
  }

  /** Index shown as the current thumbnail: the saved choice, else scene 0 when it has an image. */
  function currentThumbIndex(session) {
    var scenes = session.scenes;
    var chosen = session.draft.thumbnail_scene_index;
    if (typeof chosen === 'number' && scenes[chosen] && scenes[chosen].image_url) return chosen;
    return scenes[0] && scenes[0].image_url ? 0 : -1;
  }

  /** "Choose thumbnail" strip: one button per scene that has an image. */
  function renderThumbs(session) {
    var ui = session.ui;
    if (!ui.thumbs) return;
    var scenes = Array.isArray(session.scenes) ? session.scenes : [];
    // Not disabled while a thumbnail saves (onThumbClick ignores clicks then), so tiles do not dim.
    var disabled = session.state === STATES.RENDERING || session.state === STATES.UPLOADING ||
      !!session.publishing;
    var selected = currentThumbIndex(session);

    var sig = [];
    for (var i = 0; i < scenes.length; i++) sig.push(scenes[i] && scenes[i].image_url ? scenes[i].image_url : '');
    var key = sig.join('|') + '#' + selected + '#' + (disabled ? 1 : 0);
    if (ui.thumbsKey === key) return;
    ui.thumbsKey = key;

    while (ui.thumbsList.firstChild) ui.thumbsList.removeChild(ui.thumbsList.firstChild);
    var shown = 0;
    scenes.forEach(function (scene, index) {
      if (!scene || !scene.image_url) return;
      var src = Api.mediaUrl(scene.image_url);
      if (!src) return;
      shown += 1;
      var btn = el('button', 'studio-thumb');
      btn.type = 'button';
      btn.disabled = disabled;
      btn.setAttribute('aria-pressed', index === selected ? 'true' : 'false');
      btn.setAttribute('aria-label', index === selected
        ? 'Scene ' + (index + 1) + ', current thumbnail'
        : 'Use scene ' + (index + 1) + ' as thumbnail');
      btn.setAttribute('data-scene', String(index));
      var img = el('img');
      img.src = src;
      img.alt = '';
      img.loading = 'lazy';
      btn.appendChild(img);
      btn.appendChild(el('span', 'studio-thumb-num', String(index + 1)));
      btn.addEventListener('mouseenter', function () { setHoverPreview(session, index); });
      btn.addEventListener('focus', function () { setHoverPreview(session, index); });
      btn.addEventListener('click', function () { onThumbClick(session, index); });
      ui.thumbsList.appendChild(btn);
    });
    ui.thumbs.hidden = shown === 0;
    syncThumbPreview(session);
  }

  /* ---- Full-size thumbnail preview on the stage ---- */

  /** True while the stage may show a preview (not recording or uploading). */
  function canPreview(session) {
    return !session.closed && session.state !== STATES.RENDERING && session.state !== STATES.UPLOADING;
  }

  /** Scene being hovered or focused in the strip, or null. */
  function previewIndex(session) {
    return session.hoverIndex;
  }

  function setHoverPreview(session, index) {
    if (index != null && !canPreview(session)) return;
    if (session.hoverIndex === index) return;
    session.hoverIndex = index;
    syncThumbPreview(session);
  }

  /** Mark the hovered tile (unless it is already the current thumbnail) and redraw the stage. */
  function syncThumbPreview(session) {
    var ui = session.ui;
    if (!ui.thumbsList) return;
    var shown = previewIndex(session);
    var btns = ui.thumbsList.querySelectorAll('.studio-thumb');
    for (var i = 0; i < btns.length; i++) {
      var idx = Number(btns[i].getAttribute('data-scene'));
      btns[i].classList.toggle('is-previewing', idx === shown);
    }
    drawStage(session);
  }

  /**
   * Draw the stage. A hovered scene is shown full size (the saved video is swapped out for the
   * canvas meanwhile). Otherwise: the saved video if there is one, else the current thumbnail
   * scene (scene 1 by default).
   */
  function drawStage(session) {
    var ui = session.ui;
    if (session.closed || !ui.canvas) return;
    var index = canPreview(session) ? previewIndex(session) : null;
    var videoMode = !!(ui.video && (ui.video.parentNode || session.previewSwappedVideo));
    if (index == null && !videoMode && (session.state === STATES.READY || session.state === STATES.SAVED)) {
      var current = currentThumbIndex(session);
      if (current > 0) index = current;
    }
    var scene = index != null ? session.scenes[index] : null;
    if (scene) {
      if (ui.video && ui.video.parentNode) {
        try { ui.video.pause(); } catch (e) { /* ignore */ }
        ui.video.parentNode.replaceChild(ui.canvas, ui.video);
        session.previewSwappedVideo = true;
      }
      ui.canvas.setAttribute('aria-label', 'Full-size preview of scene ' + (index + 1));
      try {
        var img = session.images[index] || null;
        drawOneScene(ui.canvas.getContext('2d'), scene, img, index, 0, 0, 1);
        // Images load in the background; draw again once this one is ready.
        if (!img && session.imagesPromise) {
          session.imagesPromise.then(function () {
            if (!session.closed && session.images[index]) drawStage(session);
          });
        }
      } catch (e2) { /* ignore */ }
      return;
    }
    ui.canvas.setAttribute('aria-label', 'Video preview of the first scene');
    if (session.previewSwappedVideo) {
      session.previewSwappedVideo = false;
      if (ui.video && ui.canvas.parentNode && session.state === STATES.SAVED) {
        ui.canvas.parentNode.replaceChild(ui.video, ui.canvas);
        return;
      }
    }
    if (session.state !== STATES.READY && session.state !== STATES.SAVED) return;
    try {
      drawAt(ui.canvas.getContext('2d'), session.scenes, session.images, 0, sumDurations(session.scenes));
    } catch (e3) { /* ignore */ }
  }

  function onThumbClick(session, index) {
    if (session.closed || session.savingThumb) return;
    if (session.state === STATES.RENDERING || session.state === STATES.UPLOADING) return;
    var previous = session.draft.thumbnail_scene_index;
    if (index === currentThumbIndex(session)) return;
    // Select at once; roll back if the save fails.
    session.draft.thumbnail_scene_index = index;
    session.savingThumb = true;
    session.ui.thumbsMsg.hidden = true;
    renderThumbs(session);
    Api.post('explainers', { action: 'set_thumbnail' }, {
      id: session.draft.id,
      version_number: session.draft.version,
      scene_index: index
    }).then(function (data) {
      session.savingThumb = false;
      if (session.closed) return;
      session.draft.thumbnail_scene_index = data && typeof data.scene_index === 'number' ? data.scene_index : index;
      session.ui.thumbsMsg.textContent = 'Thumbnail set to scene ' + (session.draft.thumbnail_scene_index + 1) + '.';
      session.ui.thumbsMsg.hidden = false;
      renderThumbs(session);
      syncThumbPreview(session);
      // Told once on close, so the page behind does not reload on every pick.
      session.thumbChanged = true;
    }, function (err) {
      session.savingThumb = false;
      if (session.closed) return;
      session.draft.thumbnail_scene_index = previous;
      session.ui.thumbsMsg.textContent = errorText(err, 'The thumbnail could not be saved.');
      session.ui.thumbsMsg.hidden = false;
      renderThumbs(session);
      syncThumbPreview(session);
    });
  }

  /** Single place that sets button enabled/disabled state and messages. */
  function refreshControls(session) {
    var ui = session.ui;
    var busy = session.state === STATES.RENDERING || session.state === STATES.UPLOADING;
    if (busy) {
      // Recording owns the canvas: drop any full-size preview.
      session.hoverIndex = null;
    }
    renderThumbs(session);
    var saved = !!session.savedPath;

    var renderBlocked = !!session.problem || !session.hasScenes;
    var illustrating = !!session.illustrating;
    ui.render.disabled = renderBlocked || busy || illustrating;
    var canIllustrate = !!session.draft.scene_images_enabled && session.hasScenes &&
      missingSceneIndexes(session.scenes).length > 0 &&
      (session.state === STATES.READY || session.state === STATES.SAVED);
    ui.illustrate.hidden = !(canIllustrate || illustrating);
    ui.illustrate.disabled = illustrating;
    if (illustrating) ui.illustrate.setAttribute('aria-busy', 'true');
    else ui.illustrate.removeAttribute('aria-busy');
    ui.render.textContent = (saved || session.state === STATES.UPLOAD_FAILED) ? 'Render again' : 'Render video';
    ui.retry.hidden = session.state !== STATES.UPLOAD_FAILED;
    ui.retry.disabled = false;
    ui.narrate.hidden = !(session.hasScenes && !session.draft.narration_path);
    ui.narrate.disabled = busy || !!session.narrating || !!session.publishing || illustrating;

    var reason = '';
    if (session.problem) {
      reason = session.problem;
    } else if (!session.hasScenes) {
      reason = 'This draft has no video scenes, so there is nothing to render.';
    }

    // Publishing needs a saved video when the draft has scenes.
    var needsVideo = session.hasScenes && !saved;
    ui.publish.disabled = busy || needsVideo || !!session.publishing || illustrating;
    var publishReason = '';
    if (needsVideo) publishReason = 'Render and save the video before publishing.';
    ui.publishReason.textContent = publishReason;
    ui.publishReason.hidden = !publishReason;

    ui.status.textContent = reason || session.statusText || '';
    ui.status.classList.toggle('error', !!session.problem);
  }

  /** Set the state and refresh the UI. 16.3 / 16.4 call this. */
  function setState(session, state, statusText) {
    session.state = state;
    session.statusText = statusText || '';
    // Rendering and uploading count as the video pipeline being busy (Ghost Busters waits for it).
    if (window.AppBusy) {
      var working = !session.closed && (state === STATES.RENDERING || state === STATES.UPLOADING);
      if (working) window.AppBusy.begin('studio'); else window.AppBusy.end('studio');
    }
    refreshControls(session);
  }

  /* ---- Hooks for later tasks (intentionally minimal here) ---- */

  /* ---- Task 16.3: recording ---- */

  var VIDEO_BPS = 1500000;
  var TAIL_SECONDS = 0.3;

  function sumDurations(scenes) {
    var total = 0;
    for (var i = 0; i < scenes.length; i++) total += Number(scenes[i].duration) || 0;
    return total;
  }

  /** Fetch and decode the narration. Returns {buffer, ctx}; throws on failure. */
  function loadNarration(path) {
    var Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) return Promise.reject(new Error('This browser cannot play audio.'));
    var url = (typeof Api !== 'undefined' && Api && typeof Api.mediaUrl === 'function')
      ? Api.mediaUrl(path) : path;
    var ctx = new Ctor();
    return fetch(url, { credentials: 'same-origin' })
      .then(function (res) {
        if (!res.ok) throw new Error('HTTP ' + res.status);
        return res.arrayBuffer();
      })
      .then(function (data) {
        return new Promise(function (resolve, reject) {
          var p = ctx.decodeAudioData(data, resolve, reject);
          if (p && typeof p.then === 'function') p.then(resolve, reject);
        });
      })
      .then(function (buffer) { return { buffer: buffer, ctx: ctx }; })
      .catch(function (err) {
        try { ctx.close(); } catch (e) { /* ignore */ }
        throw err;
      });
  }

  /** Release every resource of the active recording. Safe to call repeatedly. */
  function cleanupRecording(session) {
    var r = session.rec;
    if (!r) return;
    session.rec = null;
    r.finished = true;
    if (r.raf) cancelAnimationFrame(r.raf);
    if (r.onVis) document.removeEventListener('visibilitychange', r.onVis);
    if (r.recorder) {
      r.recorder.ondataavailable = null;
      r.recorder.onstop = null;
      r.recorder.onerror = null;
      try { if (r.recorder.state !== 'inactive') r.recorder.stop(); } catch (e) { /* ignore */ }
    }
    if (r.source) {
      try { r.source.onended = null; r.source.stop(); } catch (e) { /* ignore */ }
      try { r.source.disconnect(); } catch (e2) { /* ignore */ }
    }
    if (r.stream) {
      var tracks = r.stream.getTracks();
      for (var i = 0; i < tracks.length; i++) { try { tracks[i].stop(); } catch (e3) { /* ignore */ } }
    }
    if (r.audioCtx) { try { r.audioCtx.close(); } catch (e4) { /* ignore */ } }
    if (r.controls && r.controls.parentNode) r.controls.parentNode.removeChild(r.controls);
    if (r.offer && r.offer.parentNode) r.offer.parentNode.removeChild(r.offer);
    session.ui.progress = null;
  }

  /** Stop without keeping data; back to ready with a message. */
  function abortRecording(session, message) {
    cleanupRecording(session);
    if (session.closed) return;
    setState(session, STATES.READY, message);
  }

  function removeSilentOffer(session) {
    if (session.ui.offer && session.ui.offer.parentNode) {
      session.ui.offer.parentNode.removeChild(session.ui.offer);
    }
    session.ui.offer = null;
  }

  function onRenderClick(session) {
    if (session.problem || !session.hasScenes || session.closed) return;
    if (session.state === STATES.RENDERING || session.state === STATES.UPLOADING) return;
    removeSilentOffer(session);
    showCanvas(session);

    var mime = pickMimeType(window.MediaRecorder ? MediaRecorder.isTypeSupported.bind(MediaRecorder) : null);
    if (!mime) {
      setState(session, STATES.READY, 'This browser supports no usable video recording format. Please use a current Chrome, Edge, Firefox or Safari.');
      return;
    }
    session.mimeType = mime;

    // Wait for the illustrations (each load has its own timeout) before recording.
    setState(session, STATES.RENDERING, 'Loading illustrations\u2026');
    session.loadingAudio = true;
    loadSceneImages(session.scenes).then(function (imgs) {
      session.loadingAudio = false;
      if (session.closed) return;
      session.images = imgs;
      continueRender(session, mime);
    });
  }

  function continueRender(session, mime) {
    var path = session.draft.narration_path;
    if (!path) { startRender(session, mime, null); return; }

    setState(session, STATES.RENDERING, 'Loading the voiceover\u2026');
    session.loadingAudio = true;
    loadNarration(path).then(function (audio) {
      session.loadingAudio = false;
      if (session.closed) { try { audio.ctx.close(); } catch (e) { /* ignore */ } return; }
      startRender(session, mime, audio);
    }, function () {
      session.loadingAudio = false;
      if (session.closed) return;
      setState(session, STATES.READY, 'The voiceover could not be loaded or decoded.');
      var offer = el('button', 'auth-btn studio-silent', 'Render silent video');
      offer.type = 'button';
      offer.addEventListener('click', function () {
        removeSilentOffer(session);
        startRender(session, mime, null);
      });
      session.ui.render.parentNode.appendChild(offer);
      session.ui.offer = offer;
    });
  }

  /** Bring the canvas into view so the user sees the video that is playing. */
  function scrollToStage(session) {
    var target = session.ui && session.ui.canvas;
    if (!target) return;
    var scroller = target.closest ? target.closest('.modal-body, .studio, [role="dialog"]') : null;
    try {
      if (scroller && scroller.scrollTo) scroller.scrollTo({ top: 0, behavior: 'smooth' });
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    } catch (e) { /* ignore */ }
  }

  function startRender(session, mime, audio) {
    if (session.closed) { if (audio) { try { audio.ctx.close(); } catch (e) { /* ignore */ } } return; }
    var ui = session.ui;
    var r = { audioCtx: audio ? audio.ctx : null, finished: false, chunks: [] };
    session.rec = r;
    setState(session, STATES.RENDERING, 'Rendering\u2026');
    scrollToStage(session);

    var scenes = audio ? scaleTimeline(session.scenes, audio.buffer.duration) : session.scenes;
    var seconds = audio ? audio.buffer.duration : sumDurations(scenes);
    var stopAt = seconds + TAIL_SECONDS;

    // Progress bar and cancel button (built here so no markup/CSS change is needed).
    var controls = el('div', 'studio-render-controls');
    var bar = el('progress', 'studio-progress');
    bar.max = 100;
    bar.value = 0;
    bar.setAttribute('aria-label', 'Render progress');
    var cancel = el('button', 'auth-btn studio-cancel', 'Cancel render');
    cancel.type = 'button';
    controls.appendChild(bar);
    controls.appendChild(cancel);
    ui.render.parentNode.parentNode.insertBefore(controls, ui.render.parentNode);
    r.controls = controls;
    ui.progress = bar;
    cancel.addEventListener('click', function () {
      abortRecording(session, 'Render cancelled. Nothing was uploaded.');
    });

    var canPause = typeof MediaRecorder !== 'undefined' && typeof MediaRecorder.prototype.pause === 'function' && typeof MediaRecorder.prototype.resume === 'function';
    var HIDDEN_MSG = 'Keep this tab visible while rendering. Nothing was uploaded; select Render video to try again.';
    r.started = false;
    r.paused = false;
    r.onVis = function () {
      if (r.finished || session.rec !== r) return;
      if (document.hidden) {
        if (!r.started || r.paused) return; // not recording yet: start is deferred until visible
        if (!canPause) { abortRecording(session, HIDDEN_MSG); return; }
        r.paused = true;
        r.pausedAt = performance.now();
        if (r.raf) { cancelAnimationFrame(r.raf); r.raf = 0; }
        try { if (r.recorder && r.recorder.state === 'recording') r.recorder.pause(); } catch (e) { abortRecording(session, HIDDEN_MSG); return; }
        try { if (r.audioCtx) r.audioCtx.suspend(); } catch (e) { /* ignore */ }
        setState(session, STATES.RENDERING, 'Paused: bring this tab back to continue.');
      } else {
        if (!r.started) { if (r.begin) r.begin(); return; }
        if (!r.paused) return;
        r.paused = false;
        r.t0 += performance.now() - r.pausedAt;
        try { if (r.audioCtx) r.audioCtx.resume(); } catch (e) { /* ignore */ }
        try { if (r.recorder && r.recorder.state === 'paused') r.recorder.resume(); } catch (e) { abortRecording(session, HIDDEN_MSG); return; }
        setState(session, STATES.RENDERING, 'Rendering\u2026');
        r.raf = requestAnimationFrame(r.tick);
      }
    };
    document.addEventListener('visibilitychange', r.onVis);
    try {
      var ctx2d = ui.canvas.getContext('2d');
      var stream = ui.canvas.captureStream(30);
      r.stream = stream;

      if (audio) {
        var dest = audio.ctx.createMediaStreamDestination();
        var source = audio.ctx.createBufferSource();
        source.buffer = audio.buffer;
        source.connect(dest);
        source.connect(audio.ctx.destination);
        var aTracks = dest.stream.getAudioTracks();
        if (aTracks.length) stream.addTrack(aTracks[0]);
        r.source = source;
        r.destStream = dest.stream;
      }

      var recorder = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: VIDEO_BPS });
      r.recorder = recorder;
      recorder.ondataavailable = function (ev) {
        if (ev.data && ev.data.size > 0) r.chunks.push(ev.data);
      };
      recorder.onerror = function () {
        abortRecording(session, 'Recording failed in this browser. Nothing was uploaded.');
      };
      recorder.onstop = function () {
        var chunks = r.chunks;
        var type = recorder.mimeType || mime;
        var done = !r.finished;
        cleanupRecording(session);
        if (!done || session.closed) return;
        var blob = new Blob(chunks, { type: type });
        if (!blob.size) {
          setState(session, STATES.READY, 'The recording came out empty. Please try rendering again.');
          return;
        }
        session.blob = blob;
        session.mimeType = type;
        onRecorded(session, blob);
      };

      var wait = (document.fonts && document.fonts.ready) ? document.fonts.ready : Promise.resolve();
      r.tick = function () {
        if (r.finished || session.rec !== r || r.paused) return;
        var t = (performance.now() - r.t0) / 1000;
        var drawT = Math.min(t, seconds);
        drawFrame(ctx2d, scenes, session.images, drawT, seconds);
        var pct = stopAt > 0 ? Math.min(100, (t / stopAt) * 100) : 100;
        if (ui.progress) ui.progress.value = pct;
        if (t >= stopAt) {
          try { recorder.stop(); } catch (e) { abortRecording(session, 'Recording failed in this browser. Nothing was uploaded.'); }
          return;
        }
        r.raf = requestAnimationFrame(r.tick);
      };
      r.begin = function () {
        if (r.finished || session.rec !== r || r.started) return;
        if (document.hidden) return; // onVis starts it once visible
        r.started = true;
        r.begin = null;
        try {
          recorder.start(250);
          if (r.source) r.source.start();
        } catch (e) {
          abortRecording(session, 'Could not start recording in this browser. Nothing was uploaded.');
          return;
        }
        r.t0 = performance.now();
        r.raf = requestAnimationFrame(r.tick);
      };
      wait.then(function () {
        if (r.finished || session.rec !== r) return;
        if (document.hidden) setState(session, STATES.RENDERING, 'Paused: bring this tab back to continue.');
        r.begin();
      });    } catch (err) {
      abortRecording(session, 'Could not start recording in this browser. Nothing was uploaded.');
    }
  }

  /* ---- Task 16.4: upload, saved video, narration retry, publish ---- */

  function notifyChanged(session, kind) {
    var o = session.options || {};
    var fn = kind === 'published' ? o.onPublished : null;
    try { if (typeof fn === 'function') fn(session.draft); } catch (e) { /* ignore */ }
    try { if (typeof o.onChanged === 'function') o.onChanged(session.draft, kind); } catch (e2) { /* ignore */ }
  }

  function errorText(err, fallback) {
    return err && err.message ? err.message : fallback;
  }

  /** Replace the canvas with the saved 16:9 video player. */
  function showSavedVideo(session) {
    var ui = session.ui;
    var url = (typeof Api !== 'undefined' && Api && typeof Api.mediaUrl === 'function')
      ? Api.mediaUrl(session.draft.media_path) : '';
    if (!url) return;
    if (!ui.video) {
      ui.video = el('video', 'studio-video');
      ui.video.controls = true;
      ui.video.setAttribute('playsinline', '');
      ui.video.setAttribute('preload', 'metadata');
      ui.video.style.aspectRatio = '16 / 9';
      ui.video.style.width = '100%';
    }
    ui.video.src = url;
    if (ui.canvas.parentNode) ui.canvas.parentNode.replaceChild(ui.video, ui.canvas);
  }

  /** Put the canvas back (used by "Render again"). */
  function showCanvas(session) {
    var ui = session.ui;
    if (ui.video && ui.video.parentNode) {
      try { ui.video.pause(); } catch (e) { /* ignore */ }
      ui.video.parentNode.replaceChild(ui.canvas, ui.video);
    }
  }

  function uploadBlob(session, blob) {
    setState(session, STATES.UPLOADING, 'Saving video');
    return Api.upload('explainers', { action: 'upload_video', id: session.draft.id }, blob, blob.type)
      .then(function (data) {
        if (session.closed) return;
        var d = data && data.draft;
        if (d && typeof d === 'object') {
          for (var k in d) {
            if (Object.prototype.hasOwnProperty.call(d, k)) session.draft[k] = d[k];
          }
        }
        session.blob = null;
        session.savedPath = session.draft.media_path || true;
        showSavedVideo(session);
        setState(session, STATES.SAVED, 'Video saved. You can publish it now.');
        notifyChanged(session, 'saved');
      }, function (err) {
        if (session.closed) return;
        setState(session, STATES.UPLOAD_FAILED,
          errorText(err, 'The video could not be saved.') + ' Your recording is kept; select Retry upload.');
      });
  }

  function onRecorded(session, blob) {
    uploadBlob(session, blob);
  }

  /** Re-send the kept Blob without rendering again. */
  function onRetryUploadClick(session) {
    if (!session.blob || session.state === STATES.UPLOADING) return;
    uploadBlob(session, session.blob);
  }

  /** One narrate call per click; never automatic. */
  function onNarrateClick(session) {
    if (session.narrating || session.closed) return;
    session.narrating = true;
    session.ui.narrate.disabled = true;
    session.ui.narrate.setAttribute('aria-busy', 'true');
    session.statusText = 'Generating the voiceover\u2026';
    refreshControls(session);
    Api.post('explainers', { action: 'narrate' }, { id: session.draft.id }).then(function (data) {
      session.narrating = false;
      if (session.closed) return;
      var d = data && data.draft;
      if (d && d.narration_path) session.draft.narration_path = d.narration_path;
      session.statusText = session.draft.narration_path
        ? 'Voiceover ready. Render the video to include it.' : 'No voiceover was returned.';
      session.ui.narrate.removeAttribute('aria-busy');
      refreshControls(session);
    }, function (err) {
      session.narrating = false;
      if (session.closed) return;
      session.statusText = errorText(err, 'The voiceover could not be generated.');
      session.ui.narrate.removeAttribute('aria-busy');
      refreshControls(session);
    });
  }

  /** Publish, then close and refresh the catalog. Errors show inline. */
  function onPublishClick(session) {
    if (session.publishing || session.closed) return;
    if (session.state === STATES.RENDERING || session.state === STATES.UPLOADING) return;
    session.publishing = true;
    session.ui.publish.disabled = true;
    session.ui.publish.setAttribute('aria-busy', 'true');
    session.statusText = 'Publishing\u2026';
    refreshControls(session);
    Api.post('explainers', { action: 'publish' }, { id: session.draft.id }).then(function () {
      session.publishing = false;
      var id = session.draft.id;
      session.thumbChanged = false; // the 'published' notice below refreshes everything anyway
      if (!session.closed) session.modal.close();
      notifyChanged(session, 'published');
      if (window.Search) {
        if (typeof window.Search.reload === 'function') window.Search.reload();
        if (typeof window.Search.openDetail === 'function') window.Search.openDetail(id);
      }
    }, function (err) {
      session.publishing = false;
      if (session.closed) return;
      session.ui.publish.removeAttribute('aria-busy');
      session.statusText = errorText(err, 'Publishing failed. Please try again.');
      refreshControls(session);
    });
  }

  /** Task 16.3: stop any recorder/audio and discard partial data. */
  function onStudioClose(session) {
    session.closed = true;
    if (session.ui.video) { try { session.ui.video.pause(); } catch (e) { /* ignore */ } }
    if (window.AppBusy) window.AppBusy.end('studio');
    cleanupRecording(session);
    if (session.thumbChanged) {
      session.thumbChanged = false;
      notifyChanged(session, 'thumbnail');
    }
  }

  // ---- Pure helpers for illustrated scenes (no DOM) ----

  var KB_MAX_ZOOM = 1.12;
  var KB_MODES = ['zoom_in', 'zoom_out', 'pan'];

  function clamp01(p) {
    p = Number(p);
    if (!(p > 0)) return 0; // also maps NaN to 0
    return p > 1 ? 1 : p;
  }

  /** Smooth ease: 0 at 0, 1 at 1, monotone, zero slope at both ends. */
  function easeInOut(p) {
    return 0.5 - 0.5 * Math.cos(Math.PI * clamp01(p));
  }

  function kenBurnsMode(index) {
    var i = Math.floor(Number(index)) || 0;
    return KB_MODES[((i % 3) + 3) % 3];
  }

  function kenBurnsTransform(index, progress) {
    var i = Math.floor(Number(index)) || 0;
    var e = easeInOut(progress);
    var mode = kenBurnsMode(i);
    if (mode === 'zoom_in') return { zoom: 1 + (KB_MAX_ZOOM - 1) * e, panX: 0, panY: 0 };
    if (mode === 'zoom_out') return { zoom: KB_MAX_ZOOM - (KB_MAX_ZOOM - 1) * e, panX: 0, panY: 0 };
    var dir = Math.floor(i / 3) % 2 === 0 ? 1 : -1;
    return { zoom: 1.1, panX: dir * (2 * e - 1), panY: 0 };
  }

  /** Source rectangle that covers the whole destination, centred, then panned. */
  function coverRect(imgW, imgH, dstW, dstH, zoom, panX, panY) {
    var z = zoom >= 1 ? zoom : 1;
    var px = Math.max(-1, Math.min(1, Number(panX) || 0));
    var py = Math.max(-1, Math.min(1, Number(panY) || 0));
    var s = Math.max(dstW / imgW, dstH / imgH);
    var sw = dstW / (s * z);
    var sh = dstH / (s * z);
    return {
      sx: (imgW - sw) / 2 + px * (imgW - sw) / 2,
      sy: (imgH - sh) / 2 + py * (imgH - sh) / 2,
      sw: sw,
      sh: sh
    };
  }

  function fadeSeconds(duration) {
    var d = Number(duration);
    if (!(d > 0)) return 0.01;
    return Math.min(0.45, 0.25 * d);
  }

  function crossfadeAlpha(localT, fade) {
    if (!(fade > 0)) return 1;
    var a = Number(localT) / fade;
    if (!(a > 0)) return 0;
    return a > 1 ? 1 : a;
  }

  function missingSceneIndexes(scenes) {
    var out = [];
    if (!Array.isArray(scenes)) return out;
    for (var i = 0; i < scenes.length; i++) {
      var s = scenes[i];
      if (s && s.image_prompt && !s.image_url) out.push(i);
    }
    return out;
  }

  function progressText(n, m) {
    return 'Illustrating scene ' + n + ' of ' + m + '...';
  }

  /**
   * Run worker(item, index) over items with at most `limit` in flight.
   * Resolves to a results array in item order. A worker returning 'stop'
   * (or its promise resolving to 'stop') prevents new items from starting;
   * unstarted slots stay undefined. A rejected worker yields undefined.
   */
  function runPool(items, limit, worker) {
    var list = Array.isArray(items) ? items : [];
    var results = new Array(list.length);
    var max = Math.max(1, Math.floor(Number(limit)) || 1);
    var next = 0;
    var stopped = false;

    function lane() {
      if (stopped || next >= list.length) return Promise.resolve();
      var i = next++;
      var p;
      try { p = Promise.resolve(worker(list[i], i)); } catch (e) { p = Promise.reject(e); }
      return p.then(function (r) {
        results[i] = r;
        if (r === 'stop') stopped = true;
      }, function () {
        results[i] = undefined;
      }).then(lane);
    }

    var lanes = [];
    for (var k = 0; k < Math.min(max, list.length); k++) lanes.push(lane());
    return Promise.all(lanes).then(function () { return results; });
  }

  /* ---- Task 8.2: illustrate missing scenes ---- */

  var ILLUSTRATE_LANES = 2;
  var LOG = '[xplain-it illustrate]';

  /**
   * Request one illustration per scene that has an image_prompt and no image_url.
   * Writes image_url into draft.scenes[i] on ok/existing. Never retries.
   * options: { onProgress(text), onScene(index, result) }
   * Resolves { done, failed, stopped: 'disabled'|'limit_reached'|null }.
   */
  function illustrateScenes(draft, options) {
    var opts = options || {};
    var scenes = draft && Array.isArray(draft.scenes) ? draft.scenes : [];
    var indexes = missingSceneIndexes(scenes);
    var total = indexes.length;
    var summary = { done: 0, failed: 0, stopped: null, reasons: [] };
    if (!total) return Promise.resolve(summary);

    var rows = [];
    var hasConsole = typeof console !== 'undefined';
    function log(level, a, b) {
      if (!hasConsole || typeof console[level] !== 'function') return;
      try { console[level](LOG, a, b); } catch (e) { /* ignore */ }
    }
    function now() { return (typeof Date.now === 'function') ? Date.now() : 0; }
    if (hasConsole && typeof console.groupCollapsed === 'function') {
      try {
        console.groupCollapsed(LOG + ' run: ' + total + ' scenes (draft ' + (draft && draft.id) + ' v' + (draft && draft.version) + ')');
      } catch (e) { /* ignore */ }
    }

    var started = 0;
    function worker(index) {
      started += 1;
      if (typeof opts.onProgress === 'function') {
        try { opts.onProgress(progressText(started, total)); } catch (e) { /* ignore */ }
      }
      var t0 = now();
      log('info', 'request', { scene: index, start: scenes[index] && scenes[index].start });
      return Api.post('explainers', { action: 'scene_image' }, {
        id: draft.id,
        version_number: draft.version,
        scene_index: index
      }).then(function (res) {
        var status = res && res.status;
        var reason = res && res.reason ? String(res.reason) : null;
        var imageUrl = res && res.image_url ? res.image_url : null;
        var ms = now() - t0;
        rows.push({ scene: index, status: status || 'unknown', reason: reason, image_url: imageUrl, ms: ms });
        log('info', 'response', { scene: index, status: status, reason: reason, image_url: imageUrl, ms: ms });
        if ((status === 'ok' || status === 'existing' || status === 'recovered') && imageUrl) {
          scenes[index].image_url = imageUrl;
          summary.done += 1;
          if (typeof opts.onScene === 'function') {
            try { opts.onScene(index, res); } catch (e) { /* ignore */ }
          }
          return 'ok';
        }
        log('warn', 'scene not illustrated', { scene: index, status: status, reason: reason });
        if (status === 'disabled' || status === 'limit_reached') {
          if (!summary.stopped) summary.stopped = status;
          return 'stop';
        }
        summary.failed += 1;
        if (reason) summary.reasons.push('scene ' + (index + 1) + ': ' + reason);
        return 'failed';
      }, function (err) {
        var ms = now() - t0;
        var httpStatus = err && err.status ? err.status : null;
        var message = err && err.message ? String(err.message) : 'request failed';
        rows.push({ scene: index, status: 'rejected', reason: (httpStatus ? 'http ' + httpStatus + ': ' : '') + message, image_url: null, ms: ms });
        log('warn', 'request rejected', { scene: index, http_status: httpStatus, error: message, ms: ms });
        if (httpStatus === 429) {
          if (!summary.stopped) summary.stopped = 'limit_reached';
          return 'stop';
        }
        summary.failed += 1;
        summary.reasons.push('scene ' + (index + 1) + ': ' + message);
        return 'failed';
      });
    }

    function finish() {
      if (!hasConsole) return;
      try {
        if (typeof console.table === 'function') console.table(rows);
      } catch (e) { /* ignore */ }
      try {
        if (typeof console.groupEnd === 'function') console.groupEnd();
      } catch (e) { /* ignore */ }
    }

    return runPool(indexes, ILLUSTRATE_LANES, worker).then(function () {
      // Scenes never started because the pool stopped are not "failed".
      finish();
      return summary;
    }, function (e) {
      finish();
      throw e;
    });
  }
  /**
   * Reusable helper for generator.js: illustrate the draft's missing scenes and
   * resolve the updated draft. draft.illustration holds {done, failed, stopped}.
   */
  function illustrate(draft, onProgress) {
    return illustrateScenes(draft, { onProgress: onProgress }).then(function (summary) {
      draft.illustration = summary;
      return draft;
    });
  }

  function illustrateMessage(summary) {
    var parts = [];
    if (summary.stopped === 'limit_reached') {
      parts.push('The illustration limit for this explainer was reached, so the remaining scenes will use the card layout.');
    } else if (summary.stopped === 'disabled') {
      parts.push('Illustrations are switched off, so the remaining scenes will use the card layout.');
    }
    if (summary.failed > 0) {
      parts.push(summary.failed + (summary.failed === 1 ? ' scene' : ' scenes') +
        ' could not be illustrated. They will use the card layout.' +
        (summary.reasons && summary.reasons.length ? ' (' + summary.reasons.slice(0, 3).join('; ') + ')' : ''));
    }
    if (!parts.length) {
      parts.push(summary.done > 0 ? 'Illustrations ready.' : 'No scenes needed illustrating.');
    }
    return parts.join(' ');
  }

  function redrawPreview(session) {
    if (session.closed || !session.ui.canvas) return;
    if (session.state !== STATES.READY && session.state !== STATES.SAVED) return;
    // drawStage keeps a full-size thumbnail preview on screen if one is active.
    drawStage(session);
  }

  function onIllustrateClick(session) {
    if (session.illustrating || session.closed) return;
    if (session.state !== STATES.READY && session.state !== STATES.SAVED) return;
    if (!session.draft.scene_images_enabled) return;
    session.illustrating = true;
    session.statusText = '';
    refreshControls(session);

    illustrateScenes(session.draft, {
      onProgress: function (text) {
        if (session.closed) return;
        session.statusText = text;
        refreshControls(session);
      },
      onScene: function (index) {
        if (session.closed) return;
        renderThumbs(session);
        var url = Api.mediaUrl(session.scenes[index].image_url);
        Promise.resolve(session.imagesPromise).then(function () { return loadOneImage(url); }).then(function (img) {
          if (session.closed) return;
          session.images[index] = img;
          redrawPreview(session);
        });
      }
    }).then(function (summary) {
      session.illustrating = false;
      if (session.closed) return;
      session.statusText = illustrateMessage(summary);
      refreshControls(session);
      notifyChanged(session, 'illustrated');
    }, function () {
      session.illustrating = false;
      if (session.closed) return;
      session.statusText = 'Illustrating stopped unexpectedly.';
      refreshControls(session);
    });
  }

  var api = {
    illustrateScenes: illustrateScenes,
    illustrate: illustrate,
    KB_MAX_ZOOM: KB_MAX_ZOOM,
    easeInOut: easeInOut,
    kenBurnsMode: kenBurnsMode,
    kenBurnsTransform: kenBurnsTransform,
    coverRect: coverRect,
    fadeSeconds: fadeSeconds,
    crossfadeAlpha: crossfadeAlpha,
    missingSceneIndexes: missingSceneIndexes,
    progressText: progressText,
    runPool: runPool,
    pickMimeType: pickMimeType,
    sceneAt: sceneAt,
    scaleTimeline: scaleTimeline,
    wrapLines: wrapLines,
    drawScene: drawScene,
    drawFrame: drawFrame,
    loadSceneImages: loadSceneImages,
    capabilityProblem: capabilityProblem,
    STATES: STATES,
    open: open,
    // Extension points for tasks 16.3 / 16.4.
    _setState: setState,
    _refreshControls: refreshControls
  };

  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  return api;
})();
