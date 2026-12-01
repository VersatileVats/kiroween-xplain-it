/* Full-page loading overlay. Markup lives in index.html (#app-loader).
   Usage: showLoader('Generating your explainer...'); ... hideLoader(); */
(function () {
  'use strict';

  var DEFAULT_MESSAGE = 'Loading...';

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
  };

  window.hideLoader = function () {
    var e = els();
    if (!e.root) return;
    e.root.hidden = true;
    e.root.setAttribute('aria-hidden', 'true');
    document.body.classList.remove('is-loading');
  };
})();
