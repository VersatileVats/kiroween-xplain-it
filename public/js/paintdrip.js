/* Paint drip gate: adds html.pd-run only while both game signs are eligible.
   Writes only pd-run, pd-paused, pd-block-N, --pd-color and --pd-turn on <html>, and the bubble text spans' textContent. No network calls. */
(function () {
  'use strict';
  var root = document.documentElement;
  var pp = document.getElementById('pp-sign');
  var gs = document.getElementById('ghost-sign');
  var coat = document.querySelector('.pd-coat');
  if (!pp || !gs) return;
  var COLORS = ['#ff6b6b', '#b57bff', '#7ee081', '#5bc8f5'];
  var idx = 0;
  var SCHEDULE = [0, 1, 0, 2, 0, 3];
  var schedulePos = 0;
  var running = false;
  var HAPPY = ['Click me to play Ghost Busters!', 'I love my ghostly white color!',
    'Stop gazing, go read the explainers!', "Search first. It's free!", 'Aiming at that $30k grand prize'];
  var PAINTED = ['I hate colors!', 'Someone fix the palette, please!',
    'Watch an explainer while I dry.', 'Bust me out of this paint!',
    'Pixels did this. Not cool.'];
  var bags = [[], []];
  var lastLine = ['', ''];
  var happyText = document.querySelector('.pd-bubble-happy .pd-bubble-text');
  var paintedText = document.querySelector('.pd-bubble-painted .pd-bubble-text');

  function next(lines, k) {
    var bag = bags[k];
    if (!bag.length) {
      bag = bags[k] = lines.slice();
      for (var i = bag.length - 1; i > 0; i--) {
        var j = Math.floor(Math.random() * (i + 1));
        var t = bag[i];
        bag[i] = bag[j];
        bag[j] = t;
      }
      var n = bag.length - 1;
      if (bag[n] === lastLine[k]) {
        var s = bag[0];
        bag[0] = bag[n];
        bag[n] = s;
      }
    }
    return (lastLine[k] = bag.pop());
  }
  function say(b) {
    var k = b ? 1 : 0;
    var line = next(k ? PAINTED : HAPPY, k);
    var el = k ? paintedText : happyText;
    if (el) el.textContent = line;
  }
  function paint() {
    root.style.setProperty('--pd-color', COLORS[idx]);
  }
  var turns = 0;
  function turn() {
    root.style.setProperty('--pd-turn', turns * 90 + 'deg');
  }
  function block() {
    var b = SCHEDULE[schedulePos];
    schedulePos = (schedulePos + 1) % SCHEDULE.length;
    root.classList.remove('pd-block-1', 'pd-block-2', 'pd-block-3');
    if (b) root.classList.add('pd-block-' + b);
    return b;
  }
  function ok(el) {
    return !el.hidden && !el.disabled && el.getAttribute('aria-disabled') !== 'true';
  }
  function eligible() {
    return ok(pp) && ok(gs) &&
      !root.classList.contains('gb-running') && !root.classList.contains('pp-open');
  }
  function sync() {
    var on = eligible();
    if (on === running) return;
    running = on;
    root.classList.remove('pd-run');
    idx = 0;
    paint();
    turns = Math.ceil(turns / 4) * 4;
    turn();
    schedulePos = 0;
    say(block());
    if (on) {
      void root.offsetWidth;
      root.classList.add('pd-run');
    }
  }
  function vis() {
    root.classList.toggle('pd-paused', document.hidden);
  }

  try {
    if (coat) {
      coat.addEventListener('animationiteration', function (e) {
        if (e.target !== coat) return;
        idx = (idx + 1) % COLORS.length;
        paint();
        turns++;
        turn();
        say(block());
      });
    }
    var mo = new MutationObserver(sync);
    mo.observe(root, { attributes: true, attributeFilter: ['class'] });
    var opts = { attributes: true, attributeFilter: ['hidden', 'disabled', 'aria-disabled'] };
    mo.observe(pp, opts);
    mo.observe(gs, opts);
    document.addEventListener('visibilitychange', vis);
    vis();
    sync();
  } catch (e) {
    root.classList.remove('pd-run');
  }
})();
