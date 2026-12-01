/*
 * Generator UI.
 *  - renderOffer(container, topic, lens): the Generation_Offer card shown by search.js only when a
 *    search completed with has_existing_match === false. Guest: enabled with a sign-in hint.
 *    Member below the cost: disabled with the shortfall text. Re-renders on `auth:changed`
 *    without a new search.
 *  - The generator panel collects topic and lens, calls explainers?action=generate, and on success
 *    hands the draft to Studio.open (preview, voiceover, recording, upload and publish live there).
 * All API-supplied text is rendered with textContent.
 */
(function () {
  'use strict';

  var GENERATION_COST = 20;

  var offers = [];   // live offers: { container, topic, lens, card }

  function el(tag, className, text) {
    var n = document.createElement(tag);
    if (className) n.className = className;
    if (text !== undefined) n.textContent = text;
    return n;
  }

  function currentUser() {
    return window.Auth && typeof window.Auth.current === 'function' ? window.Auth.current() : null;
  }

  /* ---------- Generation_Offer ---------- */

  function offerState(user) {
    if (!user) {
      return { disabled: false, hint: 'Sign in to generate' };
    }
    var bal = Number(user.balance);
    if (!(bal >= GENERATION_COST)) {
      return {
        disabled: true,
        hint: 'You need ' + GENERATION_COST + ' credits. You have ' + (isFinite(bal) ? bal : 0) + '.'
      };
    }
    return { disabled: false, hint: '' };
  }

  function paintOffer(o) {
    var st = offerState(currentUser());
    o.btn.disabled = st.disabled;
    o.hint.textContent = st.hint;
    o.hint.hidden = !st.hint;
    if (st.hint) o.btn.setAttribute('aria-describedby', o.hint.id);
    else o.btn.removeAttribute('aria-describedby');
  }

  var offerSeq = 0;

  function renderOffer(container, topic, lens) {
    if (!container) return;
    container.textContent = '';
    var o = { container: container, topic: String(topic || ''), lens: lens || null };
    offerSeq += 1;

    var card = el('section', 'offer-card');
    card.setAttribute('aria-label', 'Generate a new explainer');
    card.appendChild(el('p', 'offer-label', 'Nothing here yet for'));
    card.appendChild(el('p', 'offer-topic', o.topic));
    card.appendChild(el('p', 'offer-cost', 'Generate it for ' + GENERATION_COST + ' credits'));

    o.btn = el('button', 'offer-btn auth-btn auth-btn-primary', 'Generate it for ' + GENERATION_COST + ' credits');
    o.btn.type = 'button';
    o.btn.addEventListener('click', function () { onOfferClick(o); });
    card.appendChild(o.btn);

    o.hint = el('p', 'offer-hint muted');
    o.hint.id = 'offer-hint-' + offerSeq;
    o.hint.setAttribute('aria-live', 'polite');
    card.appendChild(o.hint);

    container.appendChild(card);
    o.card = card;

    // Drop offers whose container left the page (a new search re-rendered the results).
    offers = offers.filter(function (x) { return x.container.isConnected; });
    offers.push(o);
    paintOffer(o);
  }

  /* ---------- Guest gate and generator panel (task 9.2) ---------- */

  var TOPIC_MAX = 120;
  var DEFAULT_LENS = 'visual_analogy';
  var LENSES = [
    { key: 'eli12', label: 'Simple',
      hint: 'Explains your topic directly, as if to a curious 12-year-old: short sentences, everyday words, no jargon.' },
    { key: 'visual_analogy', label: 'Analogy',
      hint: 'Builds the explanation around one everyday comparison you can picture, then maps each part of it to the real concept.' },
    { key: 'technical_deep_dive', label: 'Deep Dive',
      hint: 'Goes into technical detail for a motivated learner, using the correct terms and defining each one the first time.' }
  ];

  var panel = null;   // the open panel state, or null

  function onOfferClick(o) {
    // Guests get the Sign In / Join dialog; after sign-in the callback opens the panel
    // in place (no reload, no new search).
    window.Auth.requireMember(function () { openPanel(o.topic, o.lens); });
  }

  function newRequestId() {
    var bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    var s = '';
    for (var i = 0; i < bytes.length; i++) s += (bytes[i] < 16 ? '0' : '') + bytes[i].toString(16);
    return s;   // 32 hex chars
  }

  function validLens(lens) {
    return LENSES.some(function (l) { return l.key === lens; });
  }

  function validateTopic(value) {
    var t = String(value).trim();
    if (t === '') return { ok: false, error: 'Enter a topic.' };
    if (t.length > TOPIC_MAX) return { ok: false, error: 'Keep the topic to ' + TOPIC_MAX + ' characters or fewer.' };
    return { ok: true, topic: t };
  }

  function balanceText(user) {
    var bal = user ? Number(user.balance) : 0;
    return 'Costs ' + GENERATION_COST + ' credits. Your balance: ' + (isFinite(bal) ? bal : 0) + '.';
  }

  /** Cost line, plus a blocked Generate button and the reason when the balance is under the cost. */
  function paintPanelBalance(p, user) {
    var bal = user ? Number(user.balance) : 0;
    if (!isFinite(bal)) bal = 0;
    p.lowCredits = bal < GENERATION_COST;
    p.cost.textContent = p.lowCredits
      ? 'Not enough credits: generating costs ' + GENERATION_COST + ' and you have ' + bal + '. Earn ' + (GENERATION_COST - bal) + ' more to generate.'
      : balanceText(user);
    p.cost.classList.toggle('is-short', p.lowCredits);
    p.submit.disabled = p.busy || p.lowCredits;
  }

  function closePanel() {
    if (!panel) return;
    var host = panel.host;
    panel = null;
    host.textContent = '';
    host.hidden = true;
  }

  function selectedLens(p) {
    for (var i = 0; i < p.radios.length; i++) if (p.radios[i].checked) return p.radios[i].value;
    return DEFAULT_LENS;
  }

  function openPanel(topic, lens) {
    var host = document.getElementById('generator');
    if (!host) return;
    if (panel) closePanel();

    var p = {
      host: host,
      requestId: newRequestId(),    // one id per panel open, kept for retries of the same submission
      lastSubmitted: null,          // { topic, lens } of the last generate attempt
      busy: false,
      radios: []
    };
    panel = p;

    host.textContent = '';
    host.hidden = false;

    var form = el('form', 'generator-form');
    form.noValidate = true;
    form.setAttribute('aria-label', 'Generate an explainer');
    form.appendChild(el('h2', 'generator-title', 'Generate an explainer'));

    var topicLabel = el('label', 'generator-label', 'Topic');
    topicLabel.setAttribute('for', 'generator-topic');
    form.appendChild(topicLabel);
    p.input = el('input', 'generator-topic');
    p.input.type = 'text';
    p.input.id = 'generator-topic';
    p.input.name = 'topic';
    p.input.maxLength = TOPIC_MAX;
    p.input.autocomplete = 'off';
    p.input.value = String(topic || '').slice(0, TOPIC_MAX);
    form.appendChild(p.input);

    p.error = el('p', 'generator-error');
    p.error.id = 'generator-error';
    p.error.setAttribute('role', 'alert');
    p.error.hidden = true;
    form.appendChild(p.error);

    var fs = el('fieldset', 'generator-lens');
    fs.appendChild(el('legend', null, 'Style'));
    var chosen = validLens(lens) ? lens : DEFAULT_LENS;
    LENSES.forEach(function (l) {
      var lab = el('label', 'generator-lens-option');
      var r = el('input');
      r.type = 'radio';
      r.name = 'generator-lens';
      r.value = l.key;
      r.checked = l.key === chosen;
      p.radios.push(r);
      lab.appendChild(r);
      lab.appendChild(el('span', null, l.label));
      fs.appendChild(lab);
    });
    form.appendChild(fs);

    // One line under the styles saying how the chosen style shapes the explainer.
    p.lensHint = el('p', 'generator-lens-hint');
    p.lensHint.id = 'generator-lens-hint';
    p.lensHint.setAttribute('aria-live', 'polite');
    fs.setAttribute('aria-describedby', p.lensHint.id);
    form.appendChild(p.lensHint);
    var paintLensHint = function () {
      var key = selectedLens(p);
      var info = LENSES.filter(function (l) { return l.key === key; })[0] || LENSES[0];
      p.lensHint.textContent = '';
      p.lensHint.appendChild(el('span', 'generator-lens-tag', info.label));
      p.lensHint.appendChild(el('span', 'generator-lens-text', info.hint));
    };
    p.radios.forEach(function (r) { r.addEventListener('change', paintLensHint); });
    paintLensHint();

    p.cost = el('p', 'generator-cost');
    p.cost.setAttribute('aria-live', 'polite');
    p.cost.textContent = balanceText(currentUser());
    form.appendChild(p.cost);

    var actions = el('div', 'generator-actions');
    p.submit = el('button', 'auth-btn auth-btn-primary', 'Generate');
    p.submit.type = 'submit';
    p.cancel = el('button', 'auth-btn', 'Cancel');
    p.cancel.type = 'button';
    actions.appendChild(p.submit);
    actions.appendChild(p.cancel);
    form.appendChild(actions);
    p.form = form;
    host.appendChild(form);

    p.input.addEventListener('input', function () { showError(p, ''); });
    p.cancel.addEventListener('click', function () {
      if (!p.busy) closePanel();   // no API call on cancel
    });
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      onSubmit(p);
    });

    paintPanelBalance(p, currentUser());
    p.input.focus();
    if (typeof host.scrollIntoView === 'function') host.scrollIntoView({ block: 'nearest' });
  }

  function showError(p, msg) {
    p.error.textContent = msg;
    p.error.hidden = !msg;
    if (msg) p.input.setAttribute('aria-describedby', p.error.id);
    else p.input.removeAttribute('aria-describedby');
    p.input.setAttribute('aria-invalid', msg ? 'true' : 'false');
  }

  function onSubmit(p) {
    if (p.busy || p.lowCredits) return;
    var v = validateTopic(p.input.value);
    if (!v.ok) { showError(p, v.error); p.input.focus(); return; }
    showError(p, '');
    var lens = selectedLens(p);

    // Renew the Request_Id only when the submission changed; a retry of the same
    // topic and lens reuses it so the server can replay instead of charging twice.
    var last = p.lastSubmitted;
    if (last && (last.topic !== v.topic || last.lens !== lens)) p.requestId = newRequestId();
    p.lastSubmitted = { topic: v.topic, lens: lens };

    submitGeneration(p, { topic: v.topic, lens: lens, request_id: p.requestId });
  }

  function setBusy(p, busy) {
    p.busy = busy;
    p.submit.disabled = busy || !!p.lowCredits;
    if (busy) p.submit.setAttribute('aria-busy', 'true');
    else p.submit.removeAttribute('aria-busy');
  }

  async function submitGeneration(p, payload) {
    if (p.busy) return;
    setBusy(p, true);
    window.showLoader('Generating your explainer...');
    var data = null;
    try {
      data = await window.Api.post('explainers', { action: 'generate' }, payload);
    } catch (e) {
      // Keep topic and lens as typed; the same request_id is reused on retry.
      showError(p, e && e.message ? e.message : 'Generation failed. Please try again.');
    } finally {
      window.hideLoader();
      if (panel === p) setBusy(p, false);
    }
    if (!data) return;

    if (window.Auth && typeof window.Auth.refresh === 'function') {
      try { await window.Auth.refresh(); } catch (e) { /* balance refresh is best effort */ }
    }
    if (panel !== p) return;   // panel closed (e.g. signed out) while pending

    // The draft is saved server-side, so the Studio takes over from here (no retry on failure).
    closePanel();

    var draft = data.draft;
    var needsImages = !!(draft && draft.scene_images_enabled && Array.isArray(draft.scenes) &&
      draft.scenes.some(function (s) { return s && !s.image_url; }));
    if (needsImages && window.Studio && typeof window.Studio.illustrate === 'function') {
      // Illustrations are best effort: a failure or a stop never blocks the Studio, and nothing retries.
      window.showLoader('Illustrating scene 1...');
      try {
        draft = await window.Studio.illustrate(draft, function (text) {
          window.showLoader(text);
        }) || draft;
      } catch (e) { /* open the Studio with whatever the draft has */ }
      finally { window.hideLoader(); }
    }

    if (window.Studio && typeof window.Studio.open === 'function') {
      window.Studio.open(draft, data.balance, {
        onPublished: function () {
          if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
        },
        onChanged: function () {
          if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
        }
      });
    }
  }

  /* ---------- Collab accept flow (task 12.6) ---------- */

  var acceptBusy = false;

  function refreshAfterCollab() {
    if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
    if (window.Search && typeof window.Search.reload === 'function') window.Search.reload();
    if (window.MySpace && typeof window.MySpace.reload === 'function') window.MySpace.reload();
  }

  /**
   * Called by myspace.js with the accept response {draft, request, balance}. The accept call is
   * already done (collab.js showed the Loader and the creator_needs_credits message). This
   * illustrates the v2 draft (max 2 concurrent, best effort) and opens the Studio, which offers
   * "Publish v<N>" only with a saved video.
   */
  async function handleCollabAccept(data) {
    var draft = data && data.draft;
    if (!draft || acceptBusy) return;
    acceptBusy = true;
    try {
      var needsImages = !!(draft.scene_images_enabled && Array.isArray(draft.scenes) &&
        draft.scenes.some(function (s) { return s && !s.image_url; }));
      if (needsImages && window.Studio && typeof window.Studio.illustrate === 'function') {
        window.showLoader('Illustrating scene 1...');
        try {
          draft = await window.Studio.illustrate(draft, function (text) { window.showLoader(text); }) || draft;
        } catch (e) { /* open the Studio with whatever the draft has */ }
        finally { window.hideLoader(); }
      }
      if (window.Studio && typeof window.Studio.open === 'function') {
        window.Studio.open(draft, data.balance, {
          onPublished: refreshAfterCollab,
          onChanged: function () {
            if (window.Auth && typeof window.Auth.refresh === 'function') window.Auth.refresh();
          }
        });
      }
    } finally {
      window.hideLoader();
      acceptBusy = false;
    }
  }

  window.CollabAccept = { handle: handleCollabAccept };

  document.addEventListener('auth:changed', function (ev) {
    offers = offers.filter(function (o) { return o.container.isConnected; });
    offers.forEach(function (o) {
      if (o.btn && o.btn.isConnected) paintOffer(o);
    });
    if (panel && panel.cost && panel.cost.isConnected) {
      var u = ev && ev.detail ? ev.detail.user : currentUser();
      if (!u) closePanel();
      else paintPanelBalance(panel, u);
    }
  });

  window.Generator = {
    renderOffer: renderOffer,
    /** Close the generator form unless a generation is in progress. */
    close: function () { if (panel && !panel.busy) closePanel(); }
  };
})();
