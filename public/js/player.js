/* Explainer player modal. Exposes window.Player.open(id, opener).
 * Depends on window.Api and window.Modal. All API strings are set with textContent. */
(function () {
  'use strict';

  var LENS_LABELS = { eli12: 'Simple', visual_analogy: 'Analogy', technical_deep_dive: 'Deep Dive' };

  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined && text !== null) n.textContent = String(text);
    return n;
  }

  function mediaUrl(path) {
    if (window.Api && typeof window.Api.mediaUrl === 'function') return window.Api.mediaUrl(path);
    return String(path);
  }

  function stopVideo(video) {
    if (!video) return;
    try { video.pause(); } catch (e) { /* ignore */ }
    video.removeAttribute('src');
    try { video.load(); } catch (e) { /* ignore */ }
  }

  function open(id, opener) {
    var video = null;
    var seq = 0;
    var currentVersion = null;
    var reactionsHandle = null;
    var reactionsState = null;
    var modal = window.Modal.open({
      title: 'Loading\u2026',
      className: 'player-modal',
      onClose: function () {
        seq++;
        stopVideo(video);
        video = null;
        if (reactionsHandle) { reactionsHandle.destroy(); reactionsHandle = null; }
        if (opener && opener.isConnected && typeof opener.focus === 'function') opener.focus();
      }
    });
    var body = modal.body;

    function showLoading() {
      stopVideo(video);
      video = null;
      body.textContent = '';
      var p = el('p', 'player-loading', 'Loading explainer\u2026');
      p.setAttribute('role', 'status');
      body.appendChild(p);
    }

    function showError(message, version) {
      body.textContent = '';
      var box = el('div', 'player-error');
      var p = el('p', null, message || 'Could not load this explainer.');
      p.setAttribute('role', 'alert');
      var btn = el('button', 'btn player-retry', 'Try again');
      btn.type = 'button';
      btn.addEventListener('click', function () { load(version); });
      box.appendChild(p);
      box.appendChild(btn);
      body.appendChild(box);
    }

    /** Close the player, switch to the catalog view and search for the tag. */
    function searchTag(tag) {
      modal.close();
      var space = document.getElementById('my-space');
      if (space && !space.hidden) {
        location.hash = '#catalog'; // myspace.js leaves My Space on hashchange
      } else if (window.Views && typeof window.Views.show === 'function') {
        window.Views.show('catalog');
      }
      if (window.Search && typeof window.Search.searchTag === 'function') {
        window.Search.searchTag(tag);
      } else {
        window.location.href = './?q=' + encodeURIComponent(tag) + '#catalog';
      }
    }

    function section(label, text) {
      var s = el('section', 'player-section');
      s.appendChild(el('h3', 'player-section-title', label));
      s.appendChild(el('p', 'player-text', text));
      return s;
    }

    // ---- Version carousel: the header and arrows stay put, only the slide below changes. ----
    var cache = {};        // version number -> detail payload
    var versions = [];     // published version numbers, ascending
    var shell = null;      // { meta, label, prev, next, slide }
    var dir = 0;           // -1 slid back, 1 slid forward (drives the animation class)

    function setTitle(d) {
      var titleEl = modal.body.parentNode && modal.body.parentNode.querySelector('.modal-title');
      if (titleEl) titleEl.textContent = d.title || '';
    }

    function buildShell(d) {
      stopVideo(video);
      video = null;
      body.textContent = '';
      // One row under the title: creator(s) on the left, version switcher on the right.
      // The lens tag sits on the video corner instead (renderSlide).
      var meta = el('div', 'player-meta');
      var byline = el('p', 'player-byline');
      meta.appendChild(byline);
      var label = null, prev = null, next = null;
      if (versions.length > 1) {
        var nav = el('div', 'player-carousel-nav');
        nav.setAttribute('role', 'group');
        nav.setAttribute('aria-label', 'Versions');
        prev = el('button', 'player-arrow', '\u2039');
        prev.type = 'button';
        prev.setAttribute('aria-label', 'Previous version');
        next = el('button', 'player-arrow', '\u203A');
        next.type = 'button';
        next.setAttribute('aria-label', 'Next version');
        label = el('span', 'player-version-label');
        label.setAttribute('aria-live', 'polite');
        prev.addEventListener('click', function () { step(-1); });
        next.addEventListener('click', function () { step(1); });
        nav.appendChild(prev);
        nav.appendChild(label);
        nav.appendChild(next);
        nav.addEventListener('keydown', function (ev) {
          if (ev.key === 'ArrowLeft') { ev.preventDefault(); step(-1); }
          else if (ev.key === 'ArrowRight') { ev.preventDefault(); step(1); }
        });
        meta.appendChild(nav);
      }
      body.appendChild(meta);
      var slide = el('div', 'player-slide');
      body.appendChild(slide);
      shell = { meta: meta, byline: byline, label: label, prev: prev, next: next, slide: slide };
    }

    function syncNav(version) {
      if (!shell || !shell.label) return;
      var idx = versions.indexOf(version);
      shell.label.textContent = 'v' + version + ' of v' + versions[versions.length - 1];
      shell.prev.disabled = idx <= 0;
      shell.next.disabled = idx < 0 || idx >= versions.length - 1;
    }

    function step(delta) {
      var idx = versions.indexOf(currentVersion);
      var target = versions[idx + delta];
      if (target === undefined) return;
      dir = delta;
      showVersion(target);
    }

    function fetchVersion(version) {
      if (cache[version]) return Promise.resolve(cache[version]);
      return window.Api.get('explainers', { id: id, version: version }).then(function (d) {
        cache[version] = d;
        return d;
      });
    }

    function prefetchOthers() {
      versions.forEach(function (n) {
        if (!cache[n]) fetchVersion(n).catch(function () { /* fetched on demand later */ });
      });
    }

    function showVersion(version) {
      var mine = ++seq;
      currentVersion = version;
      syncNav(version);
      var cached = cache[version];
      if (cached) { renderSlide(cached); return; }
      stopVideo(video);
      video = null;
      shell.slide.textContent = '';
      var p = el('p', 'player-loading', 'Loading v' + version + '\u2026');
      p.setAttribute('role', 'status');
      shell.slide.appendChild(p);
      fetchVersion(version).then(function (d) {
        if (mine !== seq) return;
        renderSlide(d);
      }).catch(function (e) {
        if (mine !== seq) return;
        shell.slide.textContent = '';
        var box = el('div', 'player-error');
        var msg = el('p', null, (e && e.message) || 'Could not load this version.');
        msg.setAttribute('role', 'alert');
        var retry = el('button', 'btn player-retry', 'Try again');
        retry.type = 'button';
        retry.addEventListener('click', function () { showVersion(version); });
        box.appendChild(msg);
        box.appendChild(retry);
        shell.slide.appendChild(box);
      });
    }

    // Reactions belong to the explainer, not a version, so the latest state is shared across slides.
    function destroyReactions() {
      if (reactionsHandle && typeof reactionsHandle.destroy === 'function') reactionsHandle.destroy();
      reactionsHandle = null;
    }

    function mountReactions(slide, d) {
      destroyReactions();
      if (!window.Reactions || typeof window.Reactions.render !== 'function') return;
      if (!reactionsState && d.reactions) reactionsState = d.reactions;
      var host = el('div', 'player-reactions');
      slide.appendChild(host);
      reactionsHandle = window.Reactions.render(host, {
        explainerId: id,
        reactions: reactionsState || d.reactions,
        onChange: function (summary) {
          reactionsState = summary;
          window.dispatchEvent(new CustomEvent('xit:reactions-changed', {
            detail: { explainerId: id, reactions: summary }
          }));
        }
      });
    }

    function renderSlide(d) {
      stopVideo(video);
      video = null;
      destroyReactions();
      var slide = shell.slide;
      slide.textContent = '';
      slide.classList.remove('slide-forward', 'slide-back');
      if (dir !== 0) {
        void slide.offsetWidth; // restart the animation
        slide.classList.add(dir > 0 ? 'slide-forward' : 'slide-back');
      }
      setTitle(d);

      var coAuthors = Array.isArray(d.co_authors) ? d.co_authors.filter(function (n) { return typeof n === 'string' && n; }) : [];
      if (shell.byline) shell.byline.textContent = coAuthors.length ? 'By ' + coAuthors.join(' & ') : '';

      var latest = versions.length ? Math.max.apply(null, versions) : d.version;
      var viewer = d.viewer || {};
      var actions = null; // Request Collab: placed under the video, next to the reactions
      if (d.version === latest && !viewer.is_creator) {
        var openReq = viewer.open_request || null;
        if (openReq === 'pending') {
          actions = el('div', 'player-actions');
          var pend = el('button', 'btn player-collab', 'Collab request pending');
          pend.type = 'button';
          pend.disabled = true;
          actions.appendChild(pend);
        } else if (!openReq) {
          actions = el('div', 'player-actions');
          var rb = el('button', 'btn player-collab', 'Request Collab (10 Credits)');
          rb.type = 'button';
          rb.addEventListener('click', function () {
            var u = window.Auth && typeof window.Auth.current === 'function' ? window.Auth.current() : null;
            if (!u) {
              if (window.Auth && typeof window.Auth.openDialog === 'function') window.Auth.openDialog('login');
              return;
            }
            if (!window.Collab || typeof window.Collab.openRequestForm !== 'function') return;
            window.Collab.openRequestForm({ id: id, title: d.title || '' }, function () {
              delete cache[currentVersion]; // refresh so the pending state shows
              dir = 0;
              showVersion(currentVersion);
            });
          });
          actions.appendChild(rb);
        }
      }

      var media = el('div', 'player-media');
      if (d.media_path) {
        video = document.createElement('video');
        video.controls = true;
        video.preload = 'metadata';
        video.setAttribute('playsinline', '');
        // Deterrents only: hide the download button, PiP and cast, and block the right-click menu.
        video.setAttribute('controlsList', 'nodownload noremoteplayback');
        video.disablePictureInPicture = true;
        video.disableRemotePlayback = true;
        video.addEventListener('contextmenu', function (ev) { ev.preventDefault(); });
        video.setAttribute('aria-label', 'Video: ' + (d.title || 'explainer') + ' v' + d.version);
        if (d.thumbnail_url) video.poster = mediaUrl(d.thumbnail_url);
        video.src = mediaUrl(d.media_path);
        media.appendChild(video);
      } else {
        media.classList.add('player-media-empty');
        if (d.thumbnail_url) {
          var thumb = document.createElement('img');
          thumb.className = 'player-thumb';
          thumb.alt = '';
          thumb.src = mediaUrl(d.thumbnail_url);
          thumb.addEventListener('error', function () {
            if (thumb.parentNode) thumb.parentNode.removeChild(thumb);
          });
          media.appendChild(thumb);
          // Text stays in the DOM for screen readers and as the fallback if the image fails.
          media.appendChild(el('span', 'player-placeholder player-placeholder-caption', 'No video yet'));
        } else {
          media.appendChild(el('span', 'player-placeholder', 'No video yet'));
        }
      }
      var lensText = LENS_LABELS[d.lens] || d.lens || '';
      if (lensText) {
        var sticker = el('span', 'badge lens-badge player-lens-sticker', lensText);
        sticker.setAttribute('aria-label', 'Style: ' + lensText);
        media.appendChild(sticker);
      }
      slide.appendChild(media);
      // Under the video: reactions on the left, Request Collab on the right.
      var engage = el('div', 'player-engage');
      slide.appendChild(engage);
      mountReactions(engage, d);
      if (actions) engage.appendChild(actions);

      if (d.summary) slide.appendChild(section('Summary', d.summary));
      if (d.body) slide.appendChild(section('Explanation', d.body));
      if (d.video_script) slide.appendChild(section('Transcript', d.video_script));
      if (Array.isArray(d.tags) && d.tags.length) {
        var tl = el('ul', 'player-tags');
        tl.setAttribute('aria-label', 'Tags');
        d.tags.forEach(function (t) {
          var li = el('li');
          var tb = el('button', 'tag player-tag', t);
          tb.type = 'button';
          tb.title = 'Find explainers tagged ' + t;
          tb.setAttribute('aria-label', 'Search for ' + t);
          tb.addEventListener('click', function () { searchTag(t); });
          li.appendChild(tb);
          tl.appendChild(li);
        });
        slide.appendChild(tl);
      }
    }

    async function load(version) {
      var mine = ++seq;
      showLoading();
      var params = { id: id };
      if (version) params.version = version;
      try {
        var d = await window.Api.get('explainers', params);
        if (mine !== seq) return;
        cache = {};
        cache[d.version] = d;
        versions = (Array.isArray(d.versions) ? d.versions.slice() : [d.version]).sort(function (a, b) { return a - b; });
        buildShell(d);
        dir = 0;
        currentVersion = d.version;
        syncNav(d.version);
        renderSlide(d);
        prefetchOthers();
      } catch (e) {
        if (mine !== seq) return;
        showError(e && e.message, version);
      }
    }
    load(null);
    return modal;
  }

  window.Player = { open: open };
})();
