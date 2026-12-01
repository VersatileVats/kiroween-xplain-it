/* Full-page loading overlay. Markup lives in index.html (#app-loader).
   Usage: showLoader('Generating your explainer...'); ... hideLoader(); */
(function () {
  'use strict';

  var DEFAULT_MESSAGE = 'Loading...';

  /*
   * AppBusy: one shared "the AI / video pipeline is working" signal. Keys are independent
   * (the loader overlay, a Studio render or upload), so one ending never clears another.
   * Fires `app:busy` on document with detail { busy } whenever the overall state flips.
   */
  var busyKeys = {};
  var busyNow = false;
  function anyBusy() {
    for (var k in busyKeys) if (Object.prototype.hasOwnProperty.call(busyKeys, k) && busyKeys[k]) return true;
    return false;
  }
  function setBusyKey(key, on) {
    busyKeys[String(key)] = !!on;
    var next = anyBusy();
    if (next === busyNow) return;
    busyNow = next;
    document.documentElement.classList.toggle('app-busy', next);
    var ev;
    try { ev = new CustomEvent('app:busy', { detail: { busy: next } }); } catch (e) {
      ev = document.createEvent('CustomEvent');
      ev.initCustomEvent('app:busy', false, false, { busy: next });
    }
    document.dispatchEvent(ev);
  }
  window.AppBusy = {
    begin: function (key) { setBusyKey(key, true); },
    end: function (key) { setBusyKey(key, false); },
    isBusy: function () { return busyNow; }
  };

  function els() {
    return {
      root: document.getElementById('app-loader'),
      msg: document.getElementById('app-loader-msg')
    };
  }

  window.showLoader = function (message) {
    var e = els();
    if (!e.root) return;
    e.msg.textContent = (typeof message === 'string' && message.trim()) ? message.trim() : DEFAULT_MESSAGE;
    e.root.hidden = false;
    e.root.setAttribute('aria-hidden', 'false');
    document.body.classList.add('is-loading');
    setBusyKey('loader', true);
  };

  window.hideLoader = function () {
    var e = els();
    if (!e.root) return;
    e.root.hidden = true;
    e.root.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('is-loading');
    setBusyKey('loader', false);
  };
})();
