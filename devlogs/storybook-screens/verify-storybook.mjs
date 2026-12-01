// Verification_Harness for Story Book mode (spec hackathon-storybook-mode, task 1.4).
// Not part of the product. playwright-core is loaded from SB_VERIFY_DIR (outside the repo).
//
// Usage (PowerShell, from the repository root, PHP dev server already running on :8000):
//   $env:SB_VERIFY_DIR = "$env:TEMP\sb-verify"
//   node devlogs/storybook-screens/verify-storybook.mjs
// Optional env: SB_BASE_URL (default http://localhost:8000/), SB_PREFIX (default "before-"),
//   SB_OUT_DIR (default: this script's folder).
// Tolerates a missing audioStatus(), sb-build measure and Sound_Toggle (old build).

import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import fs from 'node:fs';

const dir = process.env.SB_VERIFY_DIR;
if (!dir) { console.error('Set SB_VERIFY_DIR to the folder where playwright-core is installed.'); process.exit(2); }
const require = createRequire(path.join(dir, 'noop.js'));
const { chromium } = require('playwright-core');

const here = path.dirname(fileURLToPath(import.meta.url));
const outDir = process.env.SB_OUT_DIR || here;
const prefix = process.env.SB_PREFIX ?? 'before-';
const base = process.env.SB_BASE_URL || 'http://localhost:8000/';
const sizes = [{ w: 1280, h: 720 }, { w: 390, h: 844 }];

async function launch() {
  const errs = [];
  for (const channel of ['msedge', 'chrome']) {
    try {
      const b = await chromium.launch({ channel, headless: true, args: ['--autoplay-policy=document-user-activation-required'] });
      return { browser: b, channel };
    } catch (e) { errs.push(channel + ': ' + String(e.message).split('\n')[0]); }
  }
  throw new Error('No browser could be launched. ' + errs.join(' | '));
}

// Records every AudioContext created by the page and its state over time.
const AUDIO_PROBE = () => {
  window.__sbAudio = { created: 0, states: [], starts: 0 };
  const Orig = window.AudioContext || window.webkitAudioContext;
  if (!Orig) return;
  const Wrapped = function (...a) {
    const ctx = new Orig(...a);
    window.__sbAudio.created++;
    window.__sbAudio.last = ctx;
    window.__sbAudio.states.push('created:' + ctx.state);
    ctx.addEventListener('statechange', () => window.__sbAudio.states.push(ctx.state));
    return ctx;
  };
  Wrapped.prototype = Orig.prototype;
  window.AudioContext = Wrapped;
  if (window.webkitAudioContext) window.webkitAudioContext = Wrapped;
  const origStart = AudioBufferSourceNode.prototype.start;
  AudioBufferSourceNode.prototype.start = function (...a) { window.__sbAudio.starts++; return origStart.apply(this, a); };
};

const shot = (page, name) => page.screenshot({ path: path.join(outDir, prefix + name + '.png') });
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

async function runSize(browser, size) {
  const tag = size.w + 'x' + size.h;
  const res = { size: tag, notes: [] };
  const ctx = await browser.newContext({ viewport: { width: size.w, height: size.h }, hasTouch: size.w < 500 });
  const page = await ctx.newPage();
  await page.addInitScript(AUDIO_PROBE);
  const audio = [], warnings = [], errors = [], failedApi = [];
  page.on('response', async (r) => {
    const u = r.url();
    if (u.includes('/audio/')) {
      let len = null;
      try { len = (await r.body()).length; } catch { /* ignore */ }
      audio.push({ url: u.replace(base, '/'), status: r.status(), contentType: r.headers()['content-type'] || null, bytes: len });
    } else if (r.status() >= 400) failedApi.push(r.status() + ' ' + u.replace(base, '/'));
  });
  page.on('console', (m) => { if (['warning', 'error'].includes(m.type())) warnings.push(m.type() + ': ' + m.text().slice(0, 200)); });
  page.on('pageerror', (e) => errors.push(String(e.message).slice(0, 300)));

  await page.goto(base, { waitUntil: 'load' });
  res.loaderHidden = await page.waitForFunction(() => {
    const l = document.getElementById('app-loader');
    return !l || l.hidden || getComputedStyle(l).display === 'none' || getComputedStyle(l).visibility === 'hidden' || +getComputedStyle(l).opacity === 0;
  }, null, { timeout: 15000 }).then(() => true).catch(() => false);
  await wait(500);

  const toggle = page.locator('#storybook-toggle');
  res.toggleVisible = await toggle.isVisible().catch(() => false);
  if (!res.toggleVisible) { res.notes.push('toggle not visible'); await shot(page, 'landing-no-toggle-' + tag); }
  else {
    await toggle.click();
    await wait(900);
    res.bookOpen = await page.evaluate(() => !!document.getElementById('sb-root'));
    res.audioStatus = await page.evaluate(() => (window.Storybook && typeof window.Storybook.audioStatus === 'function') ? window.Storybook.audioStatus() : null);
    res.audioProbeAfterToggle = await page.evaluate(() => ({ created: window.__sbAudio.created, states: window.__sbAudio.states.slice(), ctxState: window.__sbAudio.last ? window.__sbAudio.last.state : null }));
    await shot(page, 'cover-' + tag);

    // Next turn with the Next arrow (old build: .sb-next).
    const next = page.locator('.sb-next, .sb-arrow.sb-next').first();
    await next.click().catch((e) => res.notes.push('next click failed: ' + String(e.message).split('\n')[0]));
    await wait(1400);
    res.audioProbeAfterTurn = await page.evaluate(() => ({ created: window.__sbAudio.created, starts: window.__sbAudio.starts, states: window.__sbAudio.states.slice(), ctxState: window.__sbAudio.last ? window.__sbAudio.last.state : null }));
    res.audioStatusAfterTurn = await page.evaluate(() => (window.Storybook && typeof window.Storybook.audioStatus === 'function') ? window.Storybook.audioStatus() : null);
    res.counter = await page.locator('.sb-counter').first().textContent().catch(() => null);
    await shot(page, 'page-rest-' + tag);

    // Drag turn frames: hold at ~40% then ~70% of the page width.
    const box = await page.locator('.sb-book').first().boundingBox();
    if (box) {
      const y = box.y + box.height * 0.5;
      const x0 = box.x + box.width * 0.9;
      await page.mouse.move(x0, y);
      await page.mouse.down();
      const steps = (frac) => page.mouse.move(x0 - box.width * frac, y, { steps: 14 });
      await steps(0.4); await wait(250);
      await shot(page, 'mid-turn-40-' + tag);
      await steps(0.7); await wait(250);
      await shot(page, 'mid-turn-70-' + tag);
      await page.mouse.up();
      await wait(1400);
    } else res.notes.push('no .sb-book box for drag');

    // Sound toggle (old build: .sb-sound; new build shows "Sound on"/"Sound off").
    const snd = page.locator('.sb-sound').first();
    if (await snd.count()) {
      const before = (await snd.textContent())?.trim();
      await snd.click().catch(() => { });
      const after = (await snd.textContent())?.trim();
      res.soundToggle = { before, after, ariaPressed: await snd.getAttribute('aria-pressed'), ariaLabel: await snd.getAttribute('aria-label') };
    } else res.notes.push('no Sound_Toggle found');

    res.sbBuildMs = await page.evaluate(() => performance.getEntriesByName('sb-build').map((m) => Math.round(m.duration * 10) / 10));
  }

  res.audioRequests = audio;
  res.consoleWarnings = warnings;
  res.pageErrors = errors;
  res.failedRequests = failedApi;
  await ctx.close();
  return res;
}

const { browser, channel } = await launch();
const summary = { when: new Date().toISOString(), browser: channel, version: browser.version(), base, runs: [] };
try { for (const s of sizes) summary.runs.push(await runSize(browser, s)); }
finally { await browser.close(); }
fs.writeFileSync(path.join(outDir, prefix + 'summary.json'), JSON.stringify(summary, null, 2));
console.log(JSON.stringify(summary, null, 2));
