/* Landing page scroll reveal. Marks sections, cards and table rows with .reveal and adds
 * .is-visible as they scroll into view (styles live in css/styles.css). Does nothing when
 * IntersectionObserver is missing or the visitor prefers reduced motion, so content stays visible. */
(function () {
  'use strict';

  var landing = document.getElementById('landing');
  if (!landing || !('IntersectionObserver' in window)) return;
  if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

  var TARGETS = [
    '.landing-section > h2',
    '.landing-steps > li',
    '.landing-cards > li',
    '.landing-panel',
    '.landing-note',
    '.landing-section > .landing-cta',
    '.credits-table',
    '.credits-table tbody tr',
    '.landing-why',
    '.landing-kiro',
    '.landing-closing > *'
  ];

  var nodes = [];
  TARGETS.forEach(function (sel) {
    landing.querySelectorAll(sel).forEach(function (n) {
      if (nodes.indexOf(n) !== -1) return;
      var siblings = Array.prototype.filter.call(n.parentNode.children, function (c) { return c.tagName === n.tagName; });
      n.style.setProperty('--reveal-i', String(Math.min(siblings.indexOf(n), 6)));
      n.classList.add('reveal');
      nodes.push(n);
    });
  });

  function show(n) {
    if (!n.classList.contains('reveal') || n.classList.contains('is-visible')) return;
    observer.unobserve(n);
    n.classList.add('is-visible');
    // Drop the reveal classes once the transition is done so hover and layout styles are untouched.
    window.setTimeout(function () {
      n.classList.remove('reveal', 'is-visible');
      n.style.removeProperty('--reveal-i');
    }, 1800);
  }

  // No bottom inset: the last section sits at the very end of the page and must still be able to reveal.
  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (entry.isIntersecting) show(entry.target);
    });
  }, { threshold: 0.05 });

  landing.classList.add('is-reveal');
  nodes.forEach(function (n) { observer.observe(n); });

  // Safety net: once the visitor reaches the bottom of the page, reveal whatever is still hidden
  // (short last sections, small screens, or a page that is too short to scroll further).
  var tick = null;
  function checkBottom() {
    tick = null;
    if (landing.offsetParent === null) return;
    var doc = document.documentElement;
    var atBottom = window.innerHeight + window.pageYOffset >= doc.scrollHeight - 4;
    if (!atBottom) return;
    nodes.forEach(function (n) {
      var r = n.getBoundingClientRect();
      if (r.bottom > 0 && r.top < window.innerHeight) show(n);
    });
  }
  function schedule() { if (tick === null) tick = window.setTimeout(checkBottom, 80); }
  window.addEventListener('scroll', schedule, { passive: true });
  window.addEventListener('resize', schedule);
})();
