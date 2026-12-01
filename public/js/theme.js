/* Theme (light / dark). Loaded in <head> without defer so the saved theme is applied
   before first paint (no light flash). Choice is kept in localStorage; with no saved
   choice the site follows the operating system setting. Button: #theme-toggle. */
(function () {
  'use strict';
  var KEY = 'xit-theme';
  var root = document.documentElement;
  var mq = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  function saved() {
    try {
      var v = window.localStorage.getItem(KEY);
      return v === 'dark' || v === 'light' ? v : null;
    } catch (e) { return null; }
  }
  function systemTheme() { return mq && mq.matches ? 'dark' : 'light'; }
  function current() { return root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light'; }

  function syncButton() {
    var btn = document.getElementById('theme-toggle');
    if (!btn) return;
    var dark = current() === 'dark';
    var label = dark ? 'Switch to light mode' : 'Switch to dark mode';
    btn.setAttribute('aria-pressed', dark ? 'true' : 'false');
    btn.setAttribute('aria-label', label);
    btn.title = label;
  }

  function apply(theme) {
    root.setAttribute('data-theme', theme);
    syncButton();
  }

  apply(saved() || systemTheme());

  // Follow OS changes until the user makes an explicit choice
  if (mq) {
    var onSystem = function () { if (!saved()) apply(systemTheme()); };
    if (mq.addEventListener) mq.addEventListener('change', onSystem);
    else if (mq.addListener) mq.addListener(onSystem);
  }

  var fadeTimer = null;
  function toggle() {
    var next = current() === 'dark' ? 'light' : 'dark';
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!reduce) {
      root.classList.add('theme-switching');
      clearTimeout(fadeTimer);
      fadeTimer = setTimeout(function () { root.classList.remove('theme-switching'); }, 320);
    }
    apply(next);
    try { window.localStorage.setItem(KEY, next); } catch (e) { /* storage may be blocked */ }
  }

  document.addEventListener('DOMContentLoaded', function () {
    var btn = document.getElementById('theme-toggle');
    if (!btn) return;
    btn.addEventListener('click', toggle);
    syncButton();
  });
})();
