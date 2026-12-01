/* Ghost Busters sound layer: synthesized Web Audio effects, ambience and
   SpeechSynthesis voice lines. No audio files, no network. Every call is
   wrapped so a missing API never throws. */
(function () {
  'use strict';

  var STORE_KEY = 'xit_gb_sound';
  var MASTER_GAIN = 0.25;
  var MAX_VOICES = 8;
  var BITE_THROTTLE_MS = 250;

  var ctx = null;
  var master = null;
  var noiseBuf = null;
  var muted = readPref();
  var active = [];
  var lastBite = 0;
  var amb = null;
  var pendingSpeech = [];
  var speaking = false;
  var speechToken = 0;
  var speechGuard = null;
  var HIT_DUCK = 0.8;

  function readPref() {
    try {
      return window.localStorage.getItem(STORE_KEY) === '0';
    } catch (e) {
      return false;
    }
  }

  function now() {
    return (window.performance && window.performance.now) ? window.performance.now() : new Date().getTime();
  }

  function safeDisconnect(node) {
    try { node.disconnect(); } catch (e) { /* ignore */ }
  }

  function safeStop(node) {
    try { node.stop(); } catch (e) { /* ignore */ }
  }

  function init() {
    try {
      muted = readPref();
      if (!ctx) {
        var AC = window.AudioContext || window.webkitAudioContext;
        if (!AC) { return; }
        ctx = new AC();
        master = ctx.createGain();
        master.gain.value = MASTER_GAIN;
        master.connect(ctx.destination);
        var len = Math.floor(ctx.sampleRate * 1);
        noiseBuf = ctx.createBuffer(1, len, ctx.sampleRate);
        var data = noiseBuf.getChannelData(0);
        for (var i = 0; i < len; i++) { data[i] = Math.random() * 2 - 1; }
      }
      if (ctx.state === 'suspended' && ctx.resume) {
        var p = ctx.resume();
        if (p && p.catch) { p.catch(function () {}); }
      }
    } catch (e) { /* Web Audio unavailable */ }
    unlockSpeech();
  }

  function setMuted(flag) {
    muted = !!flag;
    try {
      window.localStorage.setItem(STORE_KEY, muted ? '0' : '1');
    } catch (e) { /* ignore */ }
    if (muted) { stopAll(); }
  }

  function isMuted() {
    return muted;
  }

  /* Voice helpers */
  function ready() {
    return !muted && ctx && master && active.length < MAX_VOICES;
  }

  /* Build a voice: sources start now, all end by `dur` seconds. */
  function osc(type, f0, f1, t, dur) {
    var o = ctx.createOscillator();
    o.type = type;
    o.frequency.setValueAtTime(f0, t);
    if (f1 !== f0) { o.frequency.exponentialRampToValueAtTime(f1, t + dur); }
    return o;
  }

  function env(g, t, peak, dur, attack) {
    g.gain.setValueAtTime(0.0001, t);
    g.gain.exponentialRampToValueAtTime(peak, t + (attack || 0.008));
    g.gain.exponentialRampToValueAtTime(0.0001, t + dur);
  }

  function noise(t) {
    var n = ctx.createBufferSource();
    n.buffer = noiseBuf;
    n.loop = true;
    return n;
  }

  /* Run a recipe: it returns { sources: [...], nodes: [...] }. */
  function voice(build) {
    if (!ready()) { return; }
    try {
      var t = ctx.currentTime;
      var r = build(t);
      var sources = r.sources;
      var nodes = r.nodes.concat(sources);
      var v = { nodes: nodes, sources: sources };
      active.push(v);
      var pending = sources.length;
      var finished = false;
      v.cleanup = function () {
        if (finished) { return; }
        finished = true;
        var idx = active.indexOf(v);
        if (idx !== -1) { active.splice(idx, 1); }
        for (var i = 0; i < nodes.length; i++) { safeDisconnect(nodes[i]); }
      };
      for (var i = 0; i < sources.length; i++) {
        sources[i].onended = function () {
          pending--;
          if (pending <= 0) { v.cleanup(); }
        };
        sources[i].start(t);
        safeStopAt(sources[i], t + r.dur + 0.05);
      }
    } catch (e) { /* ignore */ }
  }

  function safeStopAt(node, when) {
    try { node.stop(when); } catch (e) { /* ignore */ }
  }

  var recipes = {
    hit: function (t) {
      var duck = speaking ? HIT_DUCK : 1;
      var o = osc('square', 500, 1200, t, 0.12);
      var g = ctx.createGain();
      env(g, t, 0.5 * duck, 0.14);
      o.connect(g); g.connect(master);
      var n = noise(t);
      var hp = ctx.createBiquadFilter();
      hp.type = 'highpass';
      hp.frequency.value = 2000;
      var ng = ctx.createGain();
      env(ng, t, 0.35 * duck, 0.03, 0.002);
      n.connect(hp); hp.connect(ng); ng.connect(master);
      return { sources: [o, n], nodes: [g, hp, ng], dur: 0.15 };
    },
    miss: function (t) {
      var o = osc('sawtooth', 220, 90, t, 0.25);
      var lp = ctx.createBiquadFilter();
      lp.type = 'lowpass';
      lp.frequency.value = 600;
      var g = ctx.createGain();
      env(g, t, 0.5, 0.28);
      o.connect(lp); lp.connect(g); g.connect(master);
      return { sources: [o], nodes: [lp, g], dur: 0.3 };
    },
    bite: function (t) {
      var n = noise(t);
      var bp = ctx.createBiquadFilter();
      bp.type = 'bandpass';
      bp.frequency.value = 1800;
      bp.Q.value = 3;
      var g = ctx.createGain();
      env(g, t, 0.3, 0.06, 0.004);
      n.connect(bp); bp.connect(g); g.connect(master);
      return { sources: [n], nodes: [bp, g], dur: 0.07 };
    },
    eaten: function (t) {
      var o = osc('sine', 120, 50, t, 0.35);
      var g = ctx.createGain();
      env(g, t, 0.7, 0.38);
      o.connect(g); g.connect(master);
      var n = noise(t);
      var lp = ctx.createBiquadFilter();
      lp.type = 'lowpass';
      lp.frequency.value = 300;
      var ng = ctx.createGain();
      env(ng, t, 0.4, 0.08, 0.004);
      n.connect(lp); lp.connect(ng); ng.connect(master);
      return { sources: [o, n], nodes: [g, lp, ng], dur: 0.4 };
    },
    wave: function (t) {
      var n = noise(t);
      var bp = ctx.createBiquadFilter();
      bp.type = 'bandpass';
      bp.Q.value = 4;
      bp.frequency.setValueAtTime(200, t);
      bp.frequency.exponentialRampToValueAtTime(1500, t + 0.9);
      var g = ctx.createGain();
      env(g, t, 0.4, 0.95, 0.15);
      n.connect(bp); bp.connect(g); g.connect(master);
      var o = osc('sine', 110, 330, t, 0.9);
      var og = ctx.createGain();
      env(og, t, 0.3, 0.95, 0.2);
      o.connect(og); og.connect(master);
      return { sources: [n, o], nodes: [bp, g, og], dur: 0.95 };
    },
    tick: function (t) {
      var o = osc('sine', 880, 880, t, 0.06);
      var g = ctx.createGain();
      env(g, t, 0.5, 0.06, 0.004);
      o.connect(g); g.connect(master);
      return { sources: [o], nodes: [g], dur: 0.07 };
    },
    go: function (t) {
      var o = osc('sine', 1320, 1320, t, 0.22);
      var g = ctx.createGain();
      env(g, t, 0.5, 0.22, 0.01);
      o.connect(g); g.connect(master);
      return { sources: [o], nodes: [g], dur: 0.23 };
    },
    overload: function (t) {
      var base = [220, 261.6, 329.6];
      var drop = Math.pow(2, -3 / 12);
      var sources = [];
      var nodes = [];
      for (var i = 0; i < base.length; i++) {
        var f0 = base[i] * Math.pow(2, -i / 12);
        var o = osc(i === 0 ? 'sine' : 'triangle', f0, f0 * drop, t, 1.6);
        var g = ctx.createGain();
        env(g, t, 0.3, 1.7, 0.05);
        o.connect(g); g.connect(master);
        sources.push(o);
        nodes.push(g);
      }
      return { sources: sources, nodes: nodes, dur: 1.7 };
    }
  };
  recipes.gameover = recipes.overload;

  function play(name) {
    try {
      if (!ready()) { return; }
      if (name === 'bite') {
        var t = now();
        if (t - lastBite < BITE_THROTTLE_MS) { return; }
        lastBite = t;
      }
      var fn = recipes.hasOwnProperty(name) ? recipes[name] : null;
      if (fn) { voice(fn); }
    } catch (e) { /* ignore */ }
  }

  /* Voice lines */
  function synth() {
    try {
      return (window.speechSynthesis && window.SpeechSynthesisUtterance) ? window.speechSynthesis : null;
    } catch (e) {
      return null;
    }
  }

  /* macOS ships ~200 voices, many of them novelty voices (Albert, Bad News,
     Bells...) or not downloaded, which speak silently. Prefer known good
     voices, then local en-US, then any English voice. */
  var PREFERRED_VOICES = ['Samantha', 'Alex', 'Daniel', 'Karen', 'Moira',
    'Google US English', 'Microsoft Aria', 'Microsoft Zira', 'Microsoft David'];
  var NOVELTY_VOICES = /^(Albert|Bad News|Bahh|Bells|Boing|Bubbles|Cellos|Good News|Jester|Organ|Superstar|Trinoids|Whisper|Wobble|Zarvox|Junior|Ralph|Fred|Kathy|Eddy|Flo|Grandma|Grandpa|Reed|Rocko|Sandy|Shelley)\b/i;
  var cachedVoice = null;
  var currentUtterance = null; /* strong ref: Chrome drops GC'd utterances */
  var speechUnlocked = false;

  function pickVoice(s) {
    if (cachedVoice) { return cachedVoice; }
    var voices = [];
    try { voices = s.getVoices ? s.getVoices() : []; } catch (e) { voices = []; }
    if (!voices.length) { return null; }
    var english = voices.filter(function (v) {
      return v.lang && /^en/i.test(v.lang) && !NOVELTY_VOICES.test(v.name || '');
    });
    var found = null;
    for (var p = 0; p < PREFERRED_VOICES.length && !found; p++) {
      for (var i = 0; i < english.length; i++) {
        if ((english[i].name || '').indexOf(PREFERRED_VOICES[p]) === 0) { found = english[i]; break; }
      }
    }
    if (!found) {
      found = english.filter(function (v) { return /^en[-_]US/i.test(v.lang) && v.localService; })[0] ||
        english.filter(function (v) { return /^en[-_]US/i.test(v.lang); })[0] ||
        english[0] || null;
    }
    cachedVoice = found;
    return found;
  }

  function primeVoices() {
    try {
      var s = synth();
      if (!s) { return; }
      pickVoice(s);
      if (s.addEventListener) {
        s.addEventListener('voiceschanged', function () { cachedVoice = null; pickVoice(s); });
      }
    } catch (e) { /* ignore */ }
  }
  primeVoices();

  /* Safari only allows speech after one speak() inside a user gesture.
     Called from init(), which runs on the player's click/key press. */
  function unlockSpeech() {
    try {
      var s = synth();
      if (!s || speechUnlocked) { return; }
      speechUnlocked = true;
      if (s.speaking || s.pending) { s.cancel(); } /* clear a stuck queue */
      if (s.resume) { s.resume(); }
      var u = new window.SpeechSynthesisUtterance(' ');
      u.volume = 0;
      s.speak(u);
    } catch (e) { /* ignore */ }
  }

  function num(v, def) {
    return (typeof v === 'number' && isFinite(v)) ? v : def;
  }

  function clearPendingSpeech() {
    try {
      for (var i = 0; i < pendingSpeech.length; i++) { window.clearTimeout(pendingSpeech[i]); }
    } catch (e) { /* ignore */ }
    pendingSpeech = [];
  }

  /* Clears the speaking flag and invalidates handlers of any older
     utterance, so a late onend from a cancelled line cannot affect a new one. */
  function resetSpeaking() {
    speaking = false;
    speechToken++;
    if (speechGuard) {
      try { window.clearTimeout(speechGuard); } catch (e) { /* ignore */ }
      speechGuard = null;
    }
  }

  /* Safety net for browsers that skip onend: clear the flag after a
     generous estimate of the line length. */
  function armSpeechGuard(token, text) {
    if (speechGuard) { window.clearTimeout(speechGuard); }
    var ms = 3000 + String(text).length * 120;
    speechGuard = window.setTimeout(function () {
      speechGuard = null;
      if (token === speechToken) { speaking = false; }
    }, ms);
  }

  function speakNow(text, o) {
    try {
      var s = synth();
      if (muted || !s || !text) { return; }
      if (s.speaking || s.pending) {
        /* If our own flag says nothing is playing, the browser queue is
           stuck (common on macOS); clear it instead of dropping the line. */
        if (!o.interrupt && speaking) { return; }
        resetSpeaking();
        s.cancel();
      }
      var u = new window.SpeechSynthesisUtterance(String(text));
      u.pitch = o.pitch;
      u.rate = o.rate;
      u.volume = o.volume;
      u.lang = 'en-US';
      var mine = ++speechToken;
      u.onstart = function () {
        if (mine !== speechToken) { return; }
        speaking = true;
        armSpeechGuard(mine, text);
      };
      u.onend = function () { if (mine === speechToken) { resetSpeaking(); } };
      u.onerror = function (ev) {
        if (window.console && ev && ev.error !== 'interrupted' && ev.error !== 'canceled') {
          window.console.warn('[ghostsound] speech error:', ev.error, u.voice ? u.voice.name : '(default)');
        }
        if (mine === speechToken) { resetSpeaking(); }
      };
      var voice = pickVoice(s);
      if (voice) { u.voice = voice; u.lang = voice.lang; }
      currentUtterance = u;
      if (s.resume) { s.resume(); } /* Chrome on macOS can sit paused */
      s.speak(u);
    } catch (e) { /* ignore */ }
  }

  /* say(text, opts): opts is { interrupt, pitch, rate, volume, delayMs };
     a boolean second argument means { interrupt: bool }. */
  function say(text, opts) {
    try {
      if (typeof opts === 'boolean') { opts = { interrupt: opts }; }
      if (!opts || typeof opts !== 'object') { opts = {}; }
      var o = {
        interrupt: !!opts.interrupt,
        pitch: num(opts.pitch, 0.7),
        rate: num(opts.rate, 0.9),
        volume: num(opts.volume, 0.8)
      };
      var delay = num(opts.delayMs, 0);
      if (muted || !synth() || !text) { return; }
      if (delay > 0) {
        var id = window.setTimeout(function () {
          var idx = pendingSpeech.indexOf(id);
          if (idx !== -1) { pendingSpeech.splice(idx, 1); }
          speakNow(text, o);
        }, delay);
        pendingSpeech.push(id);
        return;
      }
      speakNow(text, o);
    } catch (e) { /* ignore */ }
  }

  /* Ambience */
  function startAmbience() {
    try {
      if (muted || !ctx || !master || amb) { return; }
      var t = ctx.currentTime;
      var o1 = ctx.createOscillator();
      o1.type = 'sine';
      o1.frequency.value = 55;
      var o2 = ctx.createOscillator();
      o2.type = 'triangle';
      o2.frequency.value = 58;
      var lp = ctx.createBiquadFilter();
      lp.type = 'lowpass';
      lp.frequency.value = 220;
      var g = ctx.createGain();
      g.gain.setValueAtTime(0.0001, t);
      g.gain.linearRampToValueAtTime(0.05, t + 1.5);
      var lfo = ctx.createOscillator();
      lfo.type = 'sine';
      lfo.frequency.value = 0.15;
      var lfoGain = ctx.createGain();
      lfoGain.gain.value = 80;
      lfo.connect(lfoGain);
      lfoGain.connect(lp.frequency);
      o1.connect(lp); o2.connect(lp);
      lp.connect(g); g.connect(master);
      o1.start(t); o2.start(t); lfo.start(t);
      amb = { srcs: [o1, o2, lfo], nodes: [o1, o2, lfo, lfoGain, lp, g], gain: g };
    } catch (e) { amb = null; }
  }

  function teardownAmbience(a) {
    for (var i = 0; i < a.srcs.length; i++) { safeStop(a.srcs[i]); }
    for (var j = 0; j < a.nodes.length; j++) { safeDisconnect(a.nodes[j]); }
  }

  function stopAmbience(immediate) {
    try {
      if (!amb) { return; }
      var a = amb;
      amb = null;
      if (immediate || !ctx) {
        teardownAmbience(a);
        return;
      }
      var t = ctx.currentTime;
      try {
        a.gain.gain.cancelScheduledValues(t);
        a.gain.gain.setValueAtTime(a.gain.gain.value, t);
        a.gain.gain.linearRampToValueAtTime(0, t + 0.4);
      } catch (e) { /* ignore */ }
      window.setTimeout(function () { teardownAmbience(a); }, 450);
    } catch (e) { /* ignore */ }
  }

  function stopAll() {
    try {
      stopAmbience(true);
      clearPendingSpeech();
      resetSpeaking();
      var s = synth();
      if (s) { s.cancel(); }
      var list = active.slice();
      for (var i = 0; i < list.length; i++) {
        var srcs = list[i].sources || [];
        for (var j = 0; j < srcs.length; j++) {
          srcs[j].onended = null;
          safeStop(srcs[j]);
        }
        if (list[i].cleanup) { list[i].cleanup(); }
      }
      active = [];
    } catch (e) { /* ignore */ }
  }

  window.GhostSound = {
    init: init,
    setMuted: setMuted,
    isMuted: isMuted,
    play: play,
    say: say,
    startAmbience: startAmbience,
    stopAmbience: function () { stopAmbience(false); },
    stopAll: stopAll
  };
})();
