# Implementation Plan: Hackathon Story Book Mode

## Overview

This plan implements the third revision of Story Book mode: a landscape, spiral-bound sketchbook on a desk, with a page turn that really bends (nested Strips built from a Snapshot), round arrows plus a small pill, a hardened audio path, and mandatory verification in a real browser. The previous implementation was rejected twice as ugly, so every implementation task ends with a browser check and the final tasks review screenshots against the Reference_Description.

What stays: the toggle markup and position, the `#storybook-toggle` and asset tags, section move and restore, the loader wordmark clone, the TOC logic, keyboard handling, game exclusion, the away watcher, Reduced_Motion, the timed driver, the drag thresholds, the synth sound and the three CC0 clips. What is replaced: the full-stage layout, the rigid `rotateY` renderer and cover lid, the full-width control bar, `sessionStorage` mute state, and the audio start-up path. The design lists each item under "Keep" and "Replace".

Files touched: `public/js/storybook.js`, `public/css/storybook.css`, `public/index.html` (cache-bust bumps only), `devlogs/hackathon-storybook-mode-manual-qa.md`, `devlogs/storybook-screens/`, optionally `tests/StorybookMarkupTest.php`. No change in `api/`, `sql/`, `public/js/views.js`, `public/js/loader.js` or `public/css/styles.css`, and no secret. The design has no Correctness Properties section (no JavaScript test runner), so there are no property tests.

Browser check procedure used by every implementation task (Requirement 17):
1. Check `list_processes`. If no PHP server runs, start `php -S localhost:8000 -t public router.php` from the repository root with `control_pwsh_process` (never with `execute_pwsh`, because the server does not exit).
2. Run `node devlogs/storybook-screens/verify-storybook.mjs` with `SB_VERIFY_DIR` pointing to the temp install, through `execute_pwsh` with a timeout.
3. Open the new PNG files with `read_file` and compare them with the Reference_Description. Fix every visible problem, then re-run. A task is not done while a screenshot still looks wrong.
4. Stop the server at the end of task 8.3 and again in task 10 if it still runs.

## Tasks

- [x] 1. Verification harness, markup, styles and audio assets
  - [x] 1.1 Keep the toggle button and asset tags in `public/index.html`
    - The `#storybook-toggle` button, the `storybook.css` link and the `storybook.js` script tag already exist and stay as they are. Their `?v=` values are bumped in task 9.3.
    - _Requirements: 1.1, 1.2, 1.3, 14.1_

  - [x] 1.2 Keep the `public/js/storybook.js` skeleton and toggle sync
    - The IIFE with `window.Storybook`, the `state` object, toggle visibility and disabled sync, and the click handler already exist and stay.
    - _Requirements: 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 8.4, 14.1, 14.4_

  - [x] 1.3 Keep the bundled page-flip clips and license note under `public/audio/`
    - `page-flip-1.mp3`, `page-flip-2.mp3`, `page-flip-3.mp3` (Kenney, CC0) and `LICENSE.txt` already exist and stay. Task 6.1 checks their loudness and HTTP status in the browser.
    - _Requirements: 6.1, 14.6_

  - [x] 1.4 Set up the Verification_Harness and capture a baseline of the current build
    - Create a temp folder outside the repo (for example `$env:TEMP\sb-verify`), run `npm init -y` and `npm i playwright-core` there (no browser download). Do not add `package.json` or `node_modules` to the repo.
    - Write `devlogs/storybook-screens/verify-storybook.mjs`: it loads `playwright-core` through `createRequire` from the `SB_VERIFY_DIR` environment variable, launches `chromium.launch({ channel: 'msedge' })` and falls back to `channel: 'chrome'`, and runs the steps listed in the design under "Browser verification" for 1280 x 720 and 390 x 844: open `http://localhost:8000/`, wait for the loader to hide, record `/audio/` responses (status, content type, byte length), console warnings and page errors, click `#storybook-toggle`, read `window.Storybook.audioStatus()` when it exists, and save `cover-<size>.png`, `page-rest-<size>.png`, `mid-turn-40-<size>.png` and `mid-turn-70-<size>.png` (the mid-turn frames come from `mouse.down()`, a held `mouse.move()` over 40 and 70 percent of the page width, and release after the shot). Print one JSON summary. Tolerate a missing `audioStatus`, a missing `sb-build` measure and a missing Sound_Toggle, so the script also runs on the old build.
    - Start the PHP server (see the procedure above), run the script against the current build, and save the output as `devlogs/storybook-screens/before-*.png` plus a `before-summary.json`. Note which audio requests return 200 and whether the old build reports a running audio context.
    - Add a short `devlogs/storybook-screens/README.md` with the install command, the server command, the run command and the file list.
    - _Requirements: 17.1, 17.2, 17.3, 17.4, 17.5, 14.7_

  - [x] 1.5 Rewrite `public/css/storybook.css` for the sketchbook object and the Strip rig
    - Remove `.sb-leaf-*`, `.sb-bar`, `.sb-curl`, `.sb-curl-back`, `.sb-under-dim`, `.sb-cover-lid`, the old `.sb-stack-edge` bar, the amber `aria-pressed` Sound style and the 2200 px perspective on the stage.
    - Define the custom properties on `.sb-root`: `--sb-pitch: 26px`, `--sb-board: 5px`, `--sb-pad-top: 14px`, `--sb-spine: 36px`, `--sb-dock: 72px`. Build the Desk (`.sb-root`, below `var(--header-h, 72px)`, z-index 25), `.sb-stage` (grid centring, margins `clamp(12px, 3vh, 32px) clamp(16px, 5vw, 72px) var(--sb-dock)`), `.sb-book` (the Board: 5 px ink border, 16 px radius, board color, `max-width: 1400px`, static soft drop shadow), `.sb-stack-edge[data-layers]` (1 to 4 stepped paper layers offset right and below, behind the pages), `.sb-pages` (the Page_Area with `perspective: 1800px; perspective-origin: 0% 50%`), `.sb-page`, `.sb-page-front` (paper color, ink border, radius `6px 14px 14px 6px`, `::before` Punched_Holes strip with `radial-gradient` on a 26 px pitch), `.sb-page-scroll` (overflow auto, thin scrollbar, padding of at least 20 px with the left side clearing the holes), `.sb-spiral` (44 px wide, on the Spine_Line, above pages and the Turner, `pointer-events: none`).
    - Strip rig styles: `.sb-turner` (`transform-style: preserve-3d`, `pointer-events: none`), `.sb-seg` (`transform-origin: 0 50%`, `preserve-3d`), `.sb-seg-front` and `.sb-seg-back` (overflow hidden clip leaves with `backface-visibility: hidden` and `contain`), `.sb-seg-content`, `.sb-seg-light.sb-hi` and `.sb-lo` overlays, the Back_Face paper with faint ruled lines on the 26 px pitch and a faint grid, and `.sb-under-shadow`.
    - Controls: `.sb-arrow` (44 px circle, ink border, card background; side margins at 900 px and wider, dock row below 900 px with Previous at `left: 68px`), `.sb-pill` (rounded, 56 px or less, bottom centre at 640 px and wider, between the arrows below 640 px), `.sb-counter`, `.sb-pill button`, `.sb-sound[data-state="on"]` (speaker with waves, green dot) and `.sb-sound[data-state="off"]` (struck-through speaker, grey background, no amber), a wrap rule at 380 px and below, and `:focus-visible` outlines.
    - Cover styles: `.sb-cover` content centred, the "My hackathon project," title, the Wordmark width, and `.sb-kiro-sticker` (small, tilted -6 degrees, shown only with `@media (min-height: 560px)`).
    - Keep the `.sb-toggle` rules, the launcher-hiding rule, `html.sb-active { overflow: hidden }`, `.sb-content` overrides, `.sb-live`, the TOC styles restyled as a card dialog over a dimmed desk, 44 px touch targets at 768 px and below, and an entrance and exit class (`.is-entering`, `.is-leaving`: opacity and a 12 px rise, 280 ms in and 200 ms out). Add a `prefers-reduced-motion: reduce` block with no motion.
    - Browser check: with the old JavaScript the markup is still the old markup, so check the file with `node devlogs/storybook-screens/verify-storybook.mjs` only for CSS parse errors (no console errors) and finish the visual check in task 2.1.
    - _Requirements: 1.1, 1.9, 2.6, 2.7, 4.1, 6.10, 6.11, 7.5, 7.6, 7.14, 8.1, 8.5, 9.2, 9.5, 11.4, 11.5, 11.6, 11.8, 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.8, 12.9, 12.10, 12.11, 12.13, 14.1_

- [x] 2. Rework the book builder and the cover
  - [x] 2.1 Rework `collectSections()` and `buildBook()` for the sketchbook
    - Keep section collection, titles, placeholders, `restoreSections()` and the moved `div.landing.sb-content` wrapper.
    - Build `#sb-root > .sb-stage > .sb-book` with `.sb-stack-edge` (set `data-layers` to `clamp(pagesRemaining, 1, 4)`), `.sb-pages` holding one `.sb-page` per page (a `.sb-page-front` with a `.sb-page-scroll` only, no back face, no curl layer), an empty `.sb-turner` (`aria-hidden`, `inert`), `.sb-under-shadow`, and the inline `svg.sb-spiral` (`aria-hidden`) with a `<pattern>` tile of 44 x 26, a silver gradient loop, a shadow and a highlight stroke, and `patternTransform="translate(0 14)"` so coils line up with the holes. Add the two `.sb-arrow` buttons (inline SVG chevrons), the `.sb-pill` (Contents button, counter "1 / N", Sound button as a placeholder that task 6.2 finishes), `.sb-live` and the TOC container. Remove `.sb-bar`, the left leaf, the page footer and every left-side filler.
    - Use only `createElement`, `createElementNS` and `textContent`. Do not copy section text into JavaScript.
    - Browser check: the book shows on a desk with the board, spiral, holes, stack edge, shadow and margins at both viewports; page content is readable and scrolls inside the page.
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.8, 5.8, 11.8, 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.8, 12.9, 12.10, 14.3_

  - [x] 2.2 Rebuild the Cover as a normal sketchbook page
    - Replace `buildCover()`: an `h1.sb-cover-title` "My hackathon project," (`tabindex="-1"`), the `cloneWordmark()` clone (keep the `sb-` id prefixing and attribute rewriting, `role="img"`, `aria-label="xplain it!"`, text fallback when the loader is missing), and a small `p.sb-kiro-sticker` "Made with Kiro". Its TOC title stays "Cover".
    - Delete `.sb-cover-lid`, `playCoverFlip()` and `endCoverFlip()`. The Cover is page 0 with the same Board, holes and spiral as every page and turns like any page.
    - Browser check: the cover shows the text, the animated logo and the sticker at 1280 x 720, and the sticker is hidden when the viewport height is under 560 px (check 390 x 844 and a 1280 x 500 run).
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 5.8_

- [x] 3. Build the bending page-turn renderer
  - [x] 3.1 Implement `makeSnapshot(page)`
    - `cloneNode(true)` of the page's `.sb-page-front`, then sanitise: remove every `id` except on `svg` and its descendants, remove every `data-*` attribute, set `aria-hidden="true"` and `inert`, set `tabindex="-1"` on focusable elements, replace `iframe, video, audio, canvas, object, embed` with empty blocks of the measured size, remove `script`. Fix the clone to the measured width and height, and reproduce the scroll offset (set the clone's scroll area to `overflow: hidden` and apply `scrollTop` after insertion).
    - Wrap the build in `performance.mark` and `performance.measure('sb-build', ...)`. Catch exceptions and return `null` so the caller falls back to the crossfade.
    - Browser check: build a snapshot for a long page (scrolled down) and for the Cover; the clone looks identical to the live page and contains no duplicated non-SVG ids (assert in the harness with `page.evaluate`).
    - _Requirements: 7.7, 7.8, 11.8, 13.9_

  - [x] 3.2 Implement the Strip rig and `setProgress(p)`
    - `buildTurner(N)`: N = 12, or 8 when the Page_Area is narrower than 700 px. Create the nested `.sb-seg` chain described in the design, with `segW = floor(W / N)`, clip leaves 1 px wider than `segW`, `.sb-seg-content` offset by `-i * segW`, a Back_Face per Strip with `background-position-x` set to `+i * segW`, and the two lighting overlays. `overflow: hidden` only on the clip leaves.
    - `setProgress(p)`: hinge angle `A = 165 * (0.85p + 0.15p^2)`, per-Strip Bend `4 * sin(pi * p)` degrees accumulated and clamped to 178, the relative `rotateY` on each Strip, lighting overlay opacities from each Strip's absolute angle (shade from `cos(theta - 35deg)`, highlight band near 40 degrees), the `.sb-turner` opacity fade from `p = 0.88`, the cast shadow `opacity` and `scaleX`, and the underlying page `scale(0.985 + 0.015p)`. Write only `style.transform` and `style.opacity`. Set `will-change: transform` on the Strips when they are built.
    - Forward turn: Turner from the current page, `p` 0 to 1. Backward turn: Turner from the destination page, `p` 1 to 0. Same-frame swap: hide the real page and show the Turner together. Reduced_Motion builds no Strips and fades the current page over 150 ms.
    - Browser check: with a held drag at 40 percent and 70 percent, the screenshots show a visibly curved page made of Strips with no seams or gaps, moving light and shade, a back face with faint lines past 90 degrees, and a shadow on the page beneath. Compare the `p = 0` frame with the rest screenshot (the page must look the same).
    - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.8, 7.10, 7.14, 13.6_

  - [x] 3.3 Rewire the timed driver, `finishTurn`, enter and exit to the new rig
    - Replace `prepareRig`, `releaseRig` and `playTurnAnimation` with the Strip rig, keep `animateTo` (full turns 880 ms, easing `cubic-bezier(.45, .05, .2, 1)`, continuations 280 to 1000 ms), `cancelDriver`, `finishDriver`, and the `visibilitychange` jump.
    - `finishTurn()`: remove the Turner and Snapshot, show the destination page, clear `will-change`, update `inert` and `aria-hidden`, counter, arrow disabled states, `data-layers`, the live region and focus the page heading. Confirm the node count under `#sb-root` equals the count before the turn.
    - `open()`: guard, unlock sound, build, attach, listeners on one `AbortController`, entrance fade and rise (280 ms), one soft Page_Sound, focus the Cover heading, announce. `close()`: fade 200 ms (skip for Reduced_Motion and navigation), one soft Page_Sound, then `teardown()` (restore sections, remove root, abort listeners, close audio, keep decoded clips). No cover lid code remains. Scroll to top and focus the toggle on a toggle or Escape exit.
    - Browser check: open, turn forward and back with the Next and Previous arrows, close, reopen; the harness reports the `sb-build` time, node counts before and after a turn, and no console errors.
    - _Requirements: 1.4, 1.5, 1.8, 2.1, 2.8, 7.2, 7.9, 7.11, 7.12, 7.13, 7.14, 7.15, 8.2, 9.4, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 10.7, 11.1, 11.2, 11.3, 13.3, 13.4, 13.5, 13.7, 13.8, 13.10_

- [x] 4. Checkpoint - Verify the sketchbook look and the bending turn
  - Run `node --check public/js/storybook.js`, run the harness at both viewports, and view the cover, rest and mid-turn screenshots. Ensure all checks pass, ask the user if questions arise.

- [x] 5. Rework controls, drag and table of contents
  - [x] 5.1 Wire the Round_Arrows, the pill and navigation input
    - Previous and Next arrows call `turnTo(current -/+ 1)` and call `sound.unlock()` first. Update `disabled` and `aria-disabled` in `finishTurn()` (Previous off on the Cover, Next off on the last page). The counter "N / M" lives in the pill and the Contents button opens the TOC.
    - Keep `turnTo`, the capture-phase arrow keys (ignored in text fields, with modifiers, or while a dialog or the TOC is open), delegated `#id` link handling and `#catalog` / `#my-space` exits, the capture-phase exit on `[data-leaderboard-open]` and `.site-nav a[href="#catalog"]`, and the Escape rules. Ignore input while the phase is not `open`. Remove every reference to `.sb-bar`.
    - Browser check at both viewports: arrows sit near the left and right of the book (side margins at 1280, dock row at 390), nothing overlaps the toggle or the book, the pill is small, and keyboard and arrow turns work. At 390 x 844 and at 320 x 640 all controls are visible and reachable.
    - _Requirements: 3.5, 3.6, 3.7, 4.1, 4.2, 4.3, 4.4, 4.5, 4.7, 4.8, 4.9, 4.10, 9.1, 9.2, 9.3, 9.4, 11.7, 12.10, 12.11_

  - [x] 5.2 Retarget the drag-to-peel driver at the Strip rig
    - Keep the pointer handlers and thresholds. At the 10 px threshold, `dragBegin()` builds the Snapshot and Turner, then `setProgress` follows the pointer through rAF coalescing with `p = (x0 - x) / (0.85 * pagesWidth)` (backward turns run `p` from 1 down). Edge limit 0.15 at the Cover (backward) and last page (forward). Commit at 0.3 or 0.4 px/ms with 50 px travel, continue with `animateTo` and play one Page_Sound; otherwise snap back silently. Call `sound.unlock()` on `pointerup`. Cancel, lost capture and blur snap back and release capture. Ignore drags under Reduced_Motion.
    - Browser check: a held drag shows the page following the pointer; release at 20 percent snaps back with `audioStatus().plays` unchanged; release at 50 percent completes the turn and increments `plays` by one.
    - _Requirements: 4.6, 7.2, 7.10, 11.7, 15.1, 15.2, 15.3, 15.4, 15.5, 15.6, 15.7, 15.8, 15.9, 16.2_

  - [x] 5.3 Restyle the table of contents as a dialog
    - Keep `openToc()`, `closeToc()`, the focus trap and `selectTocEntry()` (one `turnTo` call for any distance). Set `inert` on `.sb-stage`, `.sb-pill` and `.sb-arrow` while open. Show the dialog as a card over a dimmed desk, with the "Contents" heading, numbered entries, `aria-current="page"` and a Close button. Return focus to the Contents button.
    - Browser check: open the dialog from the Cover and from a middle page, jump four pages with one turn and one sound, close with Escape, and take a screenshot of the open dialog for the review.
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.7, 5.8_

- [x] 6. Harden the audio path and the sound control
  - [x] 6.1 Implement the robust audio path and diagnostics
    - Replace `sound.init/play`, `loadAll` and `clipsReadyWithin` with `unlock()`, `ensureRunning()`, `ensureClips()` and `play(kind, turnMs)` as in the design. Create and `resume()` the context synchronously in the click handlers of the Storybook_Toggle and the Sound_Toggle, call `unlock()` from arrow clicks, navigation keys and drag `pointerup`. Build clip URLs with `new URL('audio/<file>', document.baseURI)`. Check `ctx.state === 'running'` before scheduling, and resume then schedule when suspended. Play the synth when decoding is not ready. Normalise each decoded buffer to peak 0.8, cap the output gain at 0.9, set the clip rate from `buffer.duration / turnMs` within 0.92 to 1.08, start 30 ms after the call, and scale the synth swish to `0.65 * turnMs`. Treat a context closed during decoding as retryable. Keep decoded buffers across close and reopen.
    - Add one `console.warn('[storybook] audio: <code>')` per cause (`no-webaudio`, `resume-failed`, `not-running`, `no-context`, `clips-failed`), with no secret. Expose `window.Storybook.audioStatus()` returning `{ ctxState, soundOn, clips, clipsState, lastPlay, plays }`. Remove the stale `sb-muted` key from `sessionStorage` on load, in a try/catch, and write nothing to storage.
    - Browser check: the harness reports each `/audio/` request with status 200 and an audio content type, `ctxState: "running"` after the toggle click, `clips: 3` and `lastPlay: "clip"` after a turn once decoding finishes, `lastPlay: "synth"` for a turn made before decoding (force it by delaying the response in Playwright with `page.route`), and one warning when `audio/` is blocked with `page.route(...abort())`. Log each clip's raw peak amplitude (decode in the page) and record whether any clip is quieter than 0.1; the normalisation must cover that case.
    - _Requirements: 6.2, 6.3, 6.4, 6.5, 6.6, 6.7, 6.8, 6.9, 6.14, 13.1, 13.2, 13.5, 13.8, 15.3, 15.4, 16.1, 16.2, 16.3, 16.4, 16.5, 16.6, 16.7, 16.8, 16.9_

  - [x] 6.2 Finish the Sound_Toggle state, icon and text
    - Module variable `soundOn = true`, never written to storage. `setSoundOn(v)` sets the button's visible text to "Sound on" or "Sound off", the `data-state` attribute, and the icon (speaker with waves, or speaker with a strike). The accessible name equals the visible text, with no `aria-pressed` and no amber style. `soundOn` survives close and reopen in the same page session and resets on reload. The click handler calls `unlock()` first.
    - Browser check: after open, the pill shows "Sound on"; click it, the text becomes "Sound off", the icon changes, a following turn leaves `plays` unchanged; click again to restore; close and reopen keeps the chosen state; reload shows "Sound on". Screenshot both states for the review.
    - _Requirements: 6.10, 6.11, 6.12, 6.13, 11.4, 16.1_

- [x] 7. Checkpoint - Verify controls, drag and audio
  - Run `node --check public/js/storybook.js`, run the harness at both viewports, confirm every audio request is 200, `ctxState` is `running` and `lastPlay` is `clip`, and view the screenshots. Ensure all checks pass, ask the user if questions arise.

- [x] 8. Full browser verification and visual review
  - [x] 8.1 Capture the full screenshot set and the audio report
    - Ensure the PHP server runs (start it with `control_pwsh_process` if needed). Run the harness for 1280 x 720 and 390 x 844 and save `cover-<size>.png`, `page-rest-<size>.png`, `mid-turn-40-<size>.png`, `mid-turn-70-<size>.png`, `toc-<size>.png`, `sound-off-<size>.png` and `summary.json` in `devlogs/storybook-screens/`.
    - Record in `summary.json`: HTTP status of each `/audio/` file, `ctxState` after the Storybook_Toggle click and after the Sound_Toggle click, `lastPlay`, `sb-build` milliseconds, node counts before and after a turn, console warnings and page errors.
    - _Requirements: 13.9, 13.10, 14.7, 17.1, 17.3, 17.4, 17.5_

  - [x] 8.2 Review every screenshot against the Reference_Description and fix problems
    - View each PNG with `read_file`. Check the list: landscape book on a desk with margins; spiral coils down the left edge aligned with punched holes; thick border; paper with rounded corners; stack edges visible below and right; soft drop shadow; cover shows "My hackathon project," then the animated logo and a small sticker; round arrows near the book and a small pill with Contents, counter and "Sound on" / "Sound off"; mid-turn frames show a curved bending page, moving light and shade, a back face with faint lines, a shadow on the page beneath; no seams, clipped content or overlap with the toggle; the 390 x 844 layout fits.
    - Write the list of problems found in `devlogs/storybook-screens/review-notes.md`, fix each in `storybook.css` or `storybook.js` (tune `BEND_MAX`, `MAX_ANGLE`, fade start, shading, spacing as needed), and repeat task 8.1. If the build time exceeds 100 ms, apply the design fallback (N = 8, then clipping). Do not finish while any problem remains. If a decision needs the user (for example the look of the flipped page leaving the screen), ask the user with the screenshot paths.
    - _Requirements: 7.3, 7.4, 7.5, 7.6, 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.8, 17.6, 17.7_

  - [x] 8.3 Capture the final clean set, write the results note and stop the server
    - Re-run the harness on the final files, replace the screenshots, and write `devlogs/storybook-screens/README.md` results: date, viewport list, audio statuses, `ctxState` values, build time, "no remaining visual problems" or the open items. Remove superseded `before-*` files only if the README no longer references them.
    - Stop the PHP server process with `control_pwsh_process` (`action: stop`).
    - _Requirements: 14.7, 17.6, 17.7, 17.8_

- [x] 9. Tests, QA checklist and cache-busting
  - [ ]* 9.1 Update the PHPUnit file-reading tests in `tests/StorybookMarkupTest.php`
    - Keep the toggle, asset tag, load order and `.sb-toggle` rule checks.
    - `storybook.css` has none of `.sb-leaf-left`, `.sb-leaf-right`, `.sb-bar`, `.sb-cover-lid`, and has `.sb-book`, `.sb-spiral`, `.sb-stack-edge`, `.sb-seg`, `.sb-arrow`, `.sb-pill`, `touch-action: pan-y` and a `prefers-reduced-motion` block.
    - `storybook.js` contains `cloneNode(true)`, `pointerdown`, `pointercancel`, `setPointerCapture`, `AudioContext`, `decodeAudioData`, `document.baseURI`, `audioStatus`, `AbortController` and `inert`; has no `sessionStorage.setItem`, `new Audio(` or `XMLHttpRequest`; has `fetch(` only for `audio/` URLs; the per-frame writer sets only `style.transform` and `style.opacity`. No landing section heading text appears as a string literal.
    - `public/audio/` has 2 to 3 `.mp3` files of 60 KB or less and a `LICENSE.txt` mentioning `CC0`.
    - _Requirements: 1.1, 1.2, 1.3, 6.1, 6.13, 7.10, 12.1, 13.1, 13.2, 14.1, 14.6, 16.3_

  - [x] 9.2 Rewrite the manual QA checklist `devlogs/hackathon-storybook-mode-manual-qa.md`
    - Update the existing checklist to the revised design. Sections: toggle, sketchbook look (desk, board, spiral and holes, stack edge, shadow, margins), flip realism (bend, light and shade, back face, cast shadow, 800 to 1000 ms), drag (follow, commit at 30 percent or flick, silent snap-back, edge resistance, vertical scroll, links and buttons, pointer cancel), cover, navigation (round arrows, keys), TOC dialog, sound (clip variants, "Sound on" / "Sound off" text, silent snap-back, default on after reload, missing-file fallback, no audio request before opening or after reopening), Reduced_Motion, hidden game buttons, return to top, resources, Normal_Mode regression, and a link to `devlogs/storybook-screens/`.
    - Use checkbox items that reference requirement numbers, at 320, 375, 768, 1280 and 1920 px.
    - _Requirements: 14.5_

  - [x] 9.3 Bump the cache-busting versions in `public/index.html`
    - Read the current `?v=` values of `css/storybook.css` (1.2 at the start of this revision) and `js/storybook.js` (1.8), and bump each by 0.1 per changed file (for example `1.2` becomes `1.3`, `1.8` becomes `1.9`). Bump only the files that changed in this revision and no other asset. The harness runs in fresh browser contexts, so no bump is needed during the fix loop.
    - Run the harness once more after the bump to confirm the page loads the new versions.
    - _Requirements: 14.2_

- [x] 10. Final checkpoint - Ensure all tests pass
  - Confirm the PHP server process is stopped, `devlogs/storybook-screens/` holds the final screenshots and README, the Reference_Description review is clean, and no change exists under `api/`, `sql/`, `views.js`, `loader.js` or `styles.css`. Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP.
- Tasks 1.1, 1.2 and 1.3 stay complete because the toggle, tags, skeleton and audio clips still apply. Every other task is reset to not started because the layout, the renderer, the controls, the audio path and the verification rules changed.
- Definition of done for every implementation task: `node --check public/js/storybook.js` passes, the browser check of the task has run through the Verification_Harness, the new screenshots were viewed, and no visible problem remains.
- Long-running processes (the PHP server) start only through `control_pwsh_process`. The Playwright script is short-lived and runs through `execute_pwsh`.
- The design has no Correctness Properties section, so there are no property tests. Verification is the browser harness, optional file-reading PHPUnit tests and the manual QA checklist.
- Only `storybook.css` and `storybook.js` change among existing assets, so only those two `?v=` values are bumped. The audio files keep fixed names.
- No change is allowed in `api/`, `sql/`, `views.js`, `loader.js` or `styles.css`, and no secret is added.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.4"] },
    { "id": 1, "tasks": ["1.5"] },
    { "id": 2, "tasks": ["2.1"] },
    { "id": 3, "tasks": ["2.2"] },
    { "id": 4, "tasks": ["3.1"] },
    { "id": 5, "tasks": ["3.2"] },
    { "id": 6, "tasks": ["3.3"] },
    { "id": 7, "tasks": ["4"] },
    { "id": 8, "tasks": ["5.1"] },
    { "id": 9, "tasks": ["5.2"] },
    { "id": 10, "tasks": ["5.3"] },
    { "id": 11, "tasks": ["6.1"] },
    { "id": 12, "tasks": ["6.2"] },
    { "id": 13, "tasks": ["7"] },
    { "id": 14, "tasks": ["8.1"] },
    { "id": 15, "tasks": ["8.2"] },
    { "id": 16, "tasks": ["8.3"] },
    { "id": 17, "tasks": ["9.1", "9.2"] },
    { "id": 18, "tasks": ["9.3"] },
    { "id": 19, "tasks": ["10"] }
  ]
}
```
