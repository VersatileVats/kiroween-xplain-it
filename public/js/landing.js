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

  var observer = new IntersectionObserver(function (entries) {
    entries.forEach(function (entry) {
      if (!entry.isIntersecting) return;
      var n = entry.target;
      observer.unobserve(n);
      n.classList.add('is-visible');
      // Drop the reveal classes once the transition is done so hover and layout styles are untouched.
      window.setTimeout(function () {
        n.classList.remove('reveal', 'is-visible');
        n.style.removeProperty('--reveal-i');
      }, 1800);
    });
  }, { threshold: 0.12, rootMargin: '0px 0px -6% 0px' });

  landing.classList.add('is-reveal');
  nodes.forEach(function (n) { observer.observe(n); });
})();
