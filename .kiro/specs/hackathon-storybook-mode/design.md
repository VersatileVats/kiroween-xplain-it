# Design Document

## Overview

Hackathon Story Book Mode is a frontend-only presentation mode for the landing page. A fixed Storybook_Toggle at the bottom-left turns the long `#landing` scroll into a landscape, spiral-bound sketchbook sitting on a desk: one Cover page, then one page per existing Landing_Section. The Sketchbook has a metal Spiral_Binding down the left edge, a thick Board border, rounded paper pages with Punched_Holes, a Stack_Edge of page edges below and to the right, and a soft drop shadow. Pages turn by bending and rotating over the Spiral_Binding, using a Strip-based renderer, and each turn plays a recorded page-flip sound.

This is the third revision. Two earlier designs were rejected by the user as ugly:

1. A two-leaf spread with an empty left leaf and a noise-burst sound.
2. A full-stage page that rotated as one rigid card (`rotateY` of the real page node plus a gradient overlay), a full-width control bar, and a cover "lid".

The user then supplied a reference photo of a landscape spiral-bound sketchbook. This revision adopts that look and adds a page that really bends, round arrows with a small pill, a hardened audio path (the user heard no sound), and mandatory browser verification with screenshots.

### What the current implementation gives us (read before this revision)

`public/js/storybook.js` (about 1,330 lines, one IIFE exposing `window.Storybook = { open, close, isOpen }`), `public/css/storybook.css` (about 380 lines) and `public/audio/page-flip-{1,2,3}.mp3` plus `LICENSE.txt`. `public/index.html` links `css/storybook.css?v=1.2` and `js/storybook.js?v=1.8`.

#### Keep

| Area | Keep | Why |
| --- | --- | --- |
| Shell | IIFE, `window.Storybook` API, `state` object, `byId`, `el`, `makeButton`, `noop`, timers helpers | Works, no visual impact |
| Toggle | `#storybook-toggle` markup, `.sb-toggle` own rule (left 16 px, bottom 16 px, z-index 30), `syncToggle`, `watchToggle`, `landingActive`, `gameActive`, `isOpen` | The user asked to keep the toggle position. `GhostSignMarkupTest` depends on the markup. |
| Content | `collectSections`, `sectionTitle`, `restoreSections`, comment placeholders, `div.landing.sb-content` wrapper | Section move and restore is proven |
| Wordmark | `cloneWordmark()` (id prefix `sb-`, reference rewrite) and `textWordmark()` | The cover still shows the animated logo |
| TOC | `openToc`, `closeToc`, focus trap, `setTocBackground`, `selectTocEntry` (restyled as a dialog) | Behavior is correct, only the look changes |
| Input | `onKeydown` (capture, Escape rules, arrows), `dialogOpen`, `inHorizontalScroller`, `onRootClick`, `onDocClickCapture`, `exitForNavigation` | Behavior is correct |
| Lifecycle | `startAwayWatcher`, `checkAway`, `teardown` (single exit path), `AbortController` for listeners, `onVisibility` | Behavior is correct |
| Turn plumbing | `turnTo`, `clampIndex`, `makeBezier` easing, `animateTo` rAF driver, `cancelDriver`, `finishDriver`, `finishTurn`, `applyPageState`, `setFocusable`, `announce`, `focusHeading`, `reducedMotion` | The timed driver is renderer-agnostic and is reused |
| Drag | `onDragDown/Move/Up/Cancel/Blur`, thresholds (10 px, ratio 1.5, 0.3 commit, 0.4 px/ms, 0.15 edge limit), `dragReset`, `dragEnd` | Same gesture rules, retargeted at the new rig |
| Synth | `playSynth` swish, grains and thump | Kept as the fallback, retimed to the turn length |
| Assets | `public/audio/*.mp3` (CC0 Kenney clips), `LICENSE.txt`, `public/.htaccess` (no rule blocks `.mp3`) | The user asked to keep the clips |

#### Replace

| Area | Replace | Why it was rejected |
| --- | --- | --- |
| Layout | `.sb-root` full-stage page, `.sb-stack-edge` (a thin bar at the page's right edge), page with 2200 px perspective, `.sb-cover-lid` | Reads as a web panel, not as a book |
| Turn | `prepareRig`, `releaseRig`, `setProgress`, `playTurnAnimation`, `pageLayers`, `decoratePage`, `.sb-curl`, `.sb-curl-back`, `.sb-under-dim` | A rigid `rotateY` card with a sliding gradient does not bend. The user said it looks like a flat card. |
| Cover | `buildCover` text "My dearest, hackathon project, xplain it", `playCoverFlip`, `endCoverFlip`, `.sb-cover-lid` | New cover text; the cover is a normal turning page now |
| Controls | `.sb-bar` (full width), text buttons "Previous", "Next", "TOC", amber `aria-pressed` Sound button | The user asked for round arrows and a small pill. Amber meant muted and confused the user. |
| Sound state | `sessionStorage['sb-muted']`, `readMuted`, `writeMuted` | A stale `1` can silence the book across reloads in the same tab. State moves to page memory. |
| Audio path | `sound.init` / `sound.play` / `clipsReadyWithin` / `loadAll` | No state check, silent failures, relative URL, no diagnostics. See "Audio path". |

### Findings from the existing site (unchanged)

1. The bottom-left corner is free. Other fixed signs anchor to the right; overlays use z-index 40 and above (drawer 50, loader and modals 1000).
2. `#landing` has 13 direct child sections with ids and `aria-labelledby`. Headings are styled by `.landing h1`, `.landing h2`, which is why the `div.landing.sb-content` wrapper stays.
3. The loader logo is five stacked SVGs referenced through `<use>`, `url(#…)` and `clip-path`. Animation is pure CSS.
4. `views.js` toggles `landing.hidden`; `myspace.js` sets inline `display:none`. The away watcher observes the DOM.
5. Game state is readable through `GhostBusters.isActive()`, `PuzzledPixels.isRunning()` and the root classes `gb-running` and `pp-open`.
6. `modal.js`, `ghostbusters.js` and `puzzledpixels.js` close on Escape in the capture phase, so the book decides first in the capture phase.
7. There is no JavaScript test runner. PHPUnit tests read files as text. The local server is `php -S localhost:8000 -t public router.php` (see `README.md` and `router.php`). `router.php` returns `false` for existing static files, so the built-in server serves `.mp3` with its own MIME type. `index.html` has no `<base>` tag, so `document.baseURI` is the page URL.

### Design decisions

| Decision | Choice | Alternative | Rationale |
| --- | --- | --- | --- |
| Object look | A Sketchbook on a Desk: Board border, spiral column, Punched_Holes, Stack_Edge, drop shadow, margins | Full-stage page | Matches the reference photo. Margins keep the object off the screen edges. |
| Bending technique | Split the turning page into 12 vertical Strips (8 on narrow Page_Areas), nested so each Strip hinges on the right edge of the previous Strip. Each Strip shows its slice of a Snapshot. | (a) Rigid card plus gradient (rejected). (b) Canvas or WebGL curl from a bitmap. (c) SVG `foreignObject` to canvas rasterisation. | Nested hinges bend real geometry with only `transform` and `opacity` writes, keep sharp text, need no library and no image. (b) and (c) need a rasteriser that cannot reliably render live styled HTML (fonts, SVG `<use>`), and the project forbids new dependencies. |
| Turner face | `cloneNode(true)` Snapshot of the page, sanitised, used only during the turn | Duplicate live content with its ids and handlers | Live section content cannot be in two places. A Snapshot is inert and removed on completion. |
| Underneath page | The real destination page (live) | Snapshot of both | Only the turning page needs bending. The page beneath stays flat and live. |
| Cover | A normal page. The sketchbook opens showing the closed Cover and the Cover flips like any page. | A separate "lid" flip on open | The user asked that opening flips the cover over the spiral like other pages. One renderer covers every case. |
| Driver | One `setProgress(p)` writes the whole look. The timed driver and the drag driver both call it. | Separate paths | Identical look for drag and button turns, and a release continues from any `p`. |
| Controls | Two round arrows plus one pill (Contents, counter, Sound) | Full-width bar | Smaller, nothing covers the page, matches the user request. |
| Sound state | Module variable `soundOn`, default `true`, no storage | `sessionStorage` | The user asked for sound on by default on every fresh open unless turned off in this page session. Removes the stale-mute failure mode. |
| Audio | CC0 clips with synth fallback plus a hardened path and diagnostics | Synth only | Quality needs recorded audio. Silence needs to be diagnosable. |
| Verification | Playwright (`playwright-core`, installed in `%TEMP%`) driving installed Edge or Chrome, with screenshots in `devlogs/storybook-screens/` | Manual checking only | Two rejections show manual checks are not enough. |

## Architecture

```mermaid
flowchart LR
  subgraph Static["public/index.html"]
    T["#storybook-toggle"]
    L["#landing > sections"]
    LD["#app-loader .app-loader-logo"]
  end
  subgraph SB["public/js/storybook.js (IIFE, window.Storybook)"]
    ST[State machine]
    BLD["Book builder: desk, board, spiral, pages, controls"]
    SNP["Snapshot builder: cloneNode + sanitise"]
    RIG["Strip rig: build N nested Strips"]
    REN["setProgress(p): angles, bend, light, shadow"]
    TIM[Timed driver, rAF]
    DRG[Drag driver, pointer events]
    TOC[TOC dialog]
    SND["Audio: unlock, clips, synth, status"]
    NAV[Away detector]
  end
  AU["public/audio/*.mp3 (lazy)"] -.-> SND
  L -- "move sections, restore on exit" --> BLD
  LD -- "cloneNode + id rewrite" --> BLD
  T --> ST --> BLD
  ST --> SNP --> RIG --> REN
  TIM --> REN
  DRG --> REN
  ST --> TIM
  TIM --> SND
  DRG --> SND
  NAV --> ST
```

### State machine

```mermaid
stateDiagram-v2
  [*] --> Normal
  Normal --> Entering: toggle click (unlock audio)
  Entering --> Open: entrance done (300 ms or less)
  Open --> Dragging: pointer drag over 10 px
  Dragging --> Turning: release, committed
  Dragging --> Open: release, snap back
  Open --> Turning: arrow / key / TOC / link
  Turning --> Open: p reaches target, Turner removed
  Open --> Closing: toggle / Escape (fade, 250 ms or less)
  Closing --> Normal: sections restored
  Open --> Normal: leave for catalog or My Space
  Turning --> Normal: leave for catalog or My Space
```

Arrow, key and TOC input is ignored in `Entering`, `Dragging`, `Turning` and `Closing`. A new drag is refused while `Turning`.

### Enter and exit

Enter (inside the toggle click): guard (landing active, no game, not open), `sound.unlock()` (create and resume the audio context synchronously, start the lazy clip fetch without awaiting), move sections into pages, build and attach `#sb-root`, add `html.sb-active`, register listeners on one `AbortController`, play the entrance (book fades and rises 12 px over 280 ms), play one soft Page_Sound. On entrance end, focus the Cover heading and announce. The Cover shows within 300 ms because the clip fetch never blocks.

Exit: fade the book out over 200 ms (skipped for Reduced_Motion and navigation exits), play one soft Page_Sound, then `teardown()` in a `finally`: close the TOC, remove any Turner, restore sections, remove the root and `html.sb-active`, abort listeners, disconnect observers, cancel the rAF loop, close the audio context. Decoded buffers stay in module memory so a reopen needs no request (13.8). A toggle or Escape exit scrolls to the top and focuses the toggle.

## Components and Interfaces

### Sketchbook DOM

```
div#sb-root.sb-root                  fixed; top: var(--header-h, 72px); inset 0 elsewhere; z-index 25; the Desk
  div.sb-stage                       grid, centres the book; padding = margins + room for the pill
    div.sb-book                      the Board: border 5px ink, radius 16px, board colour, drop shadow
      div.sb-stack-edge[data-layers] 1 to 4 stepped paper layers, offset right and below, behind the pages
      div.sb-pages                   the Page_Area; position:absolute; top/bottom/right inset, left = Spine_Line
                                     perspective: 1800px; perspective-origin: 0% 50%
        div.sb-page ...              one per page; only .is-current is visible at rest
          div.sb-page-front          paper face: card colour, border, right radius 12px, ::before = Punched_Holes
            div.sb-page-scroll       overflow:auto; padding 24px clamp(20px,4vw,48px) 24px calc(40px + ...)
              div.landing.sb-content > section#...
        div.sb-turner[aria-hidden][inert]   empty at rest; Strips are built here for a turn
        div.sb-under-shadow          cast shadow layer (opacity + transform)
      svg.sb-spiral[aria-hidden]     coil overlay on the Spine_Line, above pages and Turner
  button.sb-arrow.sb-prev            round, 44 px
  button.sb-arrow.sb-next            round, 44 px
  div.sb-pill                        Contents | 3 / 14 | Sound on
  div.sb-live[aria-live=polite][aria-atomic]
  div.sb-toc[role=dialog][aria-modal=true][hidden]
```

There is no left leaf, no cover lid, no `.sb-bar`, `.sb-curl`, `.sb-curl-back` or `.sb-under-dim`.

### Layout and the physical look

Constants (CSS custom properties on `.sb-root`): `--sb-pitch: 26px` (coil and hole pitch), `--sb-board: 5px`, `--sb-pad-top: 14px` (distance from the board edge to the page top), `--sb-spine: 36px` (distance from the Board's left edge to the Spine_Line), `--sb-dock: 72px` (bottom space for the pill).

- **Desk.** `.sb-root` background is a flat warm desk color with one soft radial highlight (CSS only). It stays inside the header offset.
- **Sketchbook size.** `.sb-stage` has `padding: clamp(12px, 3vh, 32px) clamp(16px, 5vw, 72px) var(--sb-dock)`. `.sb-book` fills the remaining box up to `max-width: 1400px`, centred. At 1280 x 720 the book is about 1150 x 550 (ratio about 2.1, landscape). At 390 x 844 the book is about 358 x 690; a portrait phone cannot show a landscape book, so the book fills the area (assumption recorded in requirements).
- **Margins.** The stage padding gives at least 16 px at 320 px and about 64 px at 1280 px on the sides, 24 px on top. The book never touches the screen edges.
- **Board.** `border: 5px solid var(--ink)`, `border-radius: 16px`, a kraft-card board color (a flat tan), and the Neo-Brutalist offset shadow replaced by a soft drop shadow: `0 28px 40px -14px rgba(0,0,0,.45), 0 6px 0 rgba(0,0,0,.18)`. The shadow is static.
- **Pages.** `.sb-page-front`: paper color (the site's `--card` or a cream fallback `#fbf6e9`), `border: 2px solid var(--ink)`, radius `6px 14px 14px 6px` (left near the spiral stays tight), faint inner paper edge shading by a static inset `box-shadow`.
- **Punched_Holes.** `.sb-page-front::before` is a 36 px wide strip on the left edge with `background: radial-gradient(circle at 18px 13px, #2b2b2b 0 4.5px, rgba(0,0,0,.25) 5px, transparent 6px) 0 0 / 36px var(--sb-pitch) repeat-y`. The pseudo-element is part of the page face, so it travels with the turning page and appears on every Strip 0 slice.
- **Spiral_Binding.** `svg.sb-spiral` is 44 px wide and as tall as the book, centred on the Spine_Line, `pointer-events:none`. It contains one `<pattern>` tile 44 x 26 (`patternUnits="userSpaceOnUse"`, `patternTransform="translate(0 14)"` so coils line up with the holes) holding: a short dark shadow ellipse, a metal loop drawn as a rounded path with a silver `linearGradient` stroke 3 px wide, and a 1 px white highlight stroke. One `<rect fill="url(#sb-coil)">` fills the SVG. The pitch matches `--sb-pitch`, so coil count follows height automatically and needs no resize code. Because the SVG sits above `.sb-pages` and above the Turner, the page appears threaded by the coils while it turns.
- **Stack_Edge.** `.sb-stack-edge` has `data-layers` 1 to 4 (set in `finishTurn` and at open: `clamp(pagesRemaining, 1, 4)`). Each layer is a paper-colored rounded rectangle with an ink 2 px border, offset by `layer * 4px` to the right and bottom and drawn with static `box-shadow` steps. Because layers sit behind `.sb-pages` and stick out of the page right and bottom, the thickness reads clearly. The attribute changes only between turns, so no animation cost.
- **Page content.** `.sb-page-scroll` has `overflow:auto; overscroll-behavior:contain; scrollbar-width: thin; padding: 24px 32px 24px calc(var(--sb-spine-gap) + 12px)` where the left padding clears the holes. Content scrolls inside the page.

### Controls

| Control | Placement | Size and look |
| --- | --- | --- |
| Previous and Next `button.sb-arrow` | At 900 px and wider: vertically centred in the left and right margin of the Desk (`left: 12px`, `right: 12px`). Below 900 px: in the dock row (below the book) flanking the pill, Previous at `left: 68px` (clear of the 44 px toggle), Next at `right: 8px`. | Circle 44 px, ink border 3px, card background, an inline SVG chevron, offset shadow, `:focus-visible` ring. Disabled: 45 percent opacity, `aria-disabled`. |
| Control_Pill `div.sb-pill` | Bottom centre of the Desk at 640 px and wider; between the arrows below 640 px (so it clears the toggle) | Height 48 px (56 px max), radius 999px, ink border, card background, contains three items separated by 1 px rules: the **Contents** button (list icon plus text "Contents"; icon only below 480 px with `aria-label="Contents"` whose text still contains the visible word through a visually hidden span), the counter "3 / 14", and the **Sound_Toggle**. |
| Sound_Toggle `button.sb-sound` | Inside the pill | Visible text "Sound on" or "Sound off" plus an icon. On: speaker with waves, green dot, card background, ink text. Off: speaker with a diagonal strike, grey (`#d9d9d9`) background with readable ink text, and no amber. Name equals visible text (no separate `aria-label`), so the name changes with the state. No `aria-pressed`, so a screen reader hears only "Sound on, button" and never an inverted state. |

At 320 px the dock may wrap to two rows (arrows and counter on one row, Contents and Sound on the second), the dock grows to 108 px, and nothing overlaps the toggle.

### Turn rendering: Snapshot and Strips

All visual state derives from `p` in [0, 1], where 0 is flat at rest and 1 is fully turned over the spiral. A forward turn turns the current page (`p` from 0 to 1). A backward turn lands the destination page over the current one (`p` from 1 to 0). A multi-page TOC jump runs one turn: forward turns the current page over the target; backward lands the target over the current page.

#### Why Strips

A single `rotateY` rotates a flat rectangle, which can never bend. Approximating a curved surface needs several flat facets with progressive rotation. Twelve facets are enough for a smooth curve at page size, and each facet is one rectangle, so compositing cost is low. Text stays vector-sharp because each Strip draws real DOM, not a bitmap.

#### Snapshot

On turn start, `makeSnapshot(page)` produces the Turner's face:

1. `src = page.querySelector('.sb-page-front')`, `W = src.offsetWidth`, `H = src.offsetHeight`, `st = src.querySelector('.sb-page-scroll').scrollTop`.
2. `clone = src.cloneNode(true)`; then sanitise: remove every `id` except on `svg` and descendants of `svg` (so `<use href="#sb-…">` and `url(#sb-…)` references keep resolving to the permanent originals; the duplicates are inert and exist only for the length of the turn); remove every `data-*` attribute (so delegated hooks and game launcher selectors never match a clone); set `aria-hidden="true"` and `inert`; set `tabindex="-1"` on `a, button, input, select, textarea, summary, [tabindex]`; replace `iframe, video, audio, canvas, object, embed` with an empty `div` of the measured size; remove `script`.
3. Fix the size: `clone.style.width = W + 'px'; clone.style.height = H + 'px'`. Real `clientWidth` of the scroll area (including any scrollbar) is reproduced because the clone keeps the same classes and the same width.
4. After insertion, set `clone.querySelector('.sb-page-scroll').scrollTop = st` and `overflow: hidden` on the clone's scroll area, so the first frame equals the page at rest.

Cost control: the Snapshot is cloned once per Strip (`N` copies), because one DOM node cannot appear in two places. Layout runs once per copy at insertion; later frames only change `transform` and `opacity`. Mitigations: `contain: layout paint style` on each Strip clip, `content-visibility` is not used, and N drops to 8 below 700 px Page_Area width. The build is measured with `performance.mark('sb-build-start')`, `performance.mark('sb-build-end')` and `performance.measure('sb-build', ...)`; the budget is 100 ms at 1280 x 720 for the largest page (13.9). If the budget fails, the fallback is N = 8 on every viewport, then dropping `cloneNode` depth by clipping the clone to the visible region (`height: H`, `overflow: hidden`, already applied). Animated CSS (the cover Wordmark) restarts at frame 0 in the clone. If that jump is visible in the screenshots, copy `getAnimations()` `currentTime` values from the live subtree to the clone in tree order.

#### Strip rig

`buildTurner(snapshotFactory, N)` fills `.sb-turner` with a nested chain:

```
div.sb-turner                       absolute inset 0; transform-style: preserve-3d; z-index above pages, below spiral
  div.sb-seg[0]                     transform-origin: 0 50%; transform-style: preserve-3d; rotateY(-A deg)
    div.sb-seg-front                width segW + 1px, overflow hidden, backface-visibility hidden, contain
      div.sb-seg-content            width W; transform: translateX(-0)   <- Snapshot clone lives here
      div.sb-seg-light.sb-hi        white overlay, opacity written per frame
      div.sb-seg-light.sb-lo        black overlay, opacity written per frame
    div.sb-seg-back                 same box, transform rotateY(180deg), backface hidden: paper + ruled lines + grid
      div.sb-seg-light.sb-hi / .sb-lo
    div.sb-seg[1]                   positioned left: segW; transform-origin: 0 50%; rotateY(-bend deg)
      ...nested to N
```

- `segW = floor(W / N)`; the last Strip takes the remainder; each clip is 1 px wider than `segW` to hide hairline seams. `.sb-seg-content` for Strip `i` uses `translateX(-i * segW)`.
- `overflow: hidden` lives only on the clip leaves, never on a `preserve-3d` ancestor, because `overflow` on a 3D parent flattens the chain.
- `.sb-seg-back` uses `background: repeating-linear-gradient(...)` for faint ruled lines (every 26 px, matching `--sb-pitch`) over a paper tone, plus a very faint vertical grid. `background-position-x` is `+i * segW` (mirrored face), so lines read as continuous across Strips.
- The hole strip is part of Strip 0's content, so Punched_Holes turn with the page.

#### `setProgress(p)`

```
A      = MAX_ANGLE * shape(p)                    // hinge-side angle, MAX_ANGLE = 165, shape(p) = 0.85p + 0.15p^2
bend   = BEND_MAX * sin(pi * p)                  // per-Strip relative angle in degrees; BEND_MAX = 4 (tunable 3 to 6)
theta0 = A
theta_i = min(178, theta_(i-1) + bend)           // cumulative absolute angle of Strip i
```

Per frame, for each Strip `i`:

| Write | Value |
| --- | --- |
| `seg[i].style.transform` | `rotateY(-theta_0 deg)` for `i = 0`; `rotateY(-(theta_i - theta_(i-1)) deg)` for `i > 0` (the relative angle, so the nested chain accumulates) |
| lighting overlay opacity (only the visible face) | Front visible when `theta_i < 90`, back when `theta_i >= 90`. `lit = cos((theta_i - 35) * pi / 180)`; `.sb-lo.opacity = clamp(0.55 * (1 - lit), 0, 0.55)` (shade grows as the Strip turns away); `.sb-hi.opacity = clamp(0.5 * (1 - abs(theta_i - 40) / 25), 0, 0.5)` (a specular band where the Strip faces the light). Because `theta_i` rises along the page, the band travels across the page as `p` grows. |
| `.sb-turner.style.opacity` | `1` until `p = 0.88`, then falls to `0` at `p = 1` (the page leaves toward the left side of the spiral) |
| `.sb-under-shadow.style.opacity`, `.style.transform` | `0.35 * sin(pi * p^0.85)` and `scaleX(max(0.15, cos(A)))` with `transform-origin: left`; the shadow extent tracks the projected width of the turning page. It is a static gradient layer, not a filter. |
| Underneath page `.style.transform` | `scale(0.985 + 0.015 * p)` (subtle lift) |

Only `transform` and `opacity` are written (7.10). The Bend is 0 at `p = 0` and `p = 1`, so the first and last frames equal the flat page.

Perspective: `.sb-pages { perspective: 1800px; perspective-origin: 0% 50% }`, so the hinge is the vanishing side. At 90 degrees the page is edge-on and crisp; past 90 degrees the Back_Face swings over the spiral to the left, toward the camera, and leaves through the Desk margin. If the screenshot review shows the flipped page vanishing too abruptly, cap `MAX_ANGLE` at 150 and start the fade at `p = 0.8`. These are constants.

Reduced_Motion: no Turner. The current page `opacity` goes 1 to 0 over 150 ms with the destination already beneath.

#### Timed driver

Reuses `animateTo(target, fromP, ms)`. Full turns run 880 ms (inside 800 to 1000 ms) with `cubic-bezier(.45, .05, .2, 1)` (slow lift, accelerate, settle). A continuation after a drag runs `880 * |target - p|` clamped to 280 to 1000 ms. If `document.hidden` at start, `p` jumps to the target; `visibilitychange` does the same for a running turn.

#### Turn lifecycle

```mermaid
sequenceDiagram
  participant U as Visitor
  participant S as Storybook
  participant R as Strip rig
  U->>S: Next (click, key, or drag threshold)
  S->>S: sound.unlock(); phase = turning
  S->>R: makeSnapshot(page), buildTurner(N)
  S->>S: hide real page, show Turner (same frame), mark sb-build
  S->>S: sound.play('turn', ms)
  loop each rAF frame
    S->>R: setProgress(p)
  end
  S->>S: finishTurn(): remove Turner and Snapshot, show destination page
  S->>U: counter, live region, focus heading
```

### Drag driver (Drag_Turn)

Same gesture rules as before (pointer events on `.sb-stage`, `touch-action: pan-y`, 10 px start, ratio 1.5, commit at 0.3 or 0.4 px/ms with 50 px travel, edge limit 0.15, ignore interactive targets and horizontal scrollers, cancel and blur snap back). The only change: at the 10 px threshold `dragBegin()` calls `makeSnapshot` and `buildTurner` instead of `prepareRig`, then `setProgress` follows the pointer through rAF coalescing. The peel starts anywhere on the page, so a pull from the right edge works, with `p = (x0 - x) / (0.85 * pagesWidth)`. Because the Snapshot build happens at the threshold, the first drag frame can lag up to the 100 ms build budget; the page is hidden and the Turner shown in the same frame, so there is no flash.

### Navigation and input

`turnTo(index)` stays the single entry point. Arrow buttons call it. Keyboard arrows in the capture phase (ignored in text fields, with modifiers, or while a dialog or the TOC is open), delegated `#id` links (`turnTo`) and `#catalog` / `#my-space` exits, capture-phase exit on `[data-leaderboard-open]` and `.site-nav a[href="#catalog"]`, and the Escape rules are unchanged. Every handler that can start a sound first calls `sound.unlock()`.

### Table of contents

The existing dialog logic stays. Restyle `.sb-toc` as a card on a dimmed desk layer, centred over the book, with `role="dialog" aria-modal="true" aria-label="Table of contents"`, the `h2` "Contents", numbered buttons with `aria-current="page"`, and a Close button. While open, `.sb-stage`, `.sb-pill` and `.sb-arrow` get `inert`. Focus returns to the Contents button.

### Audio path

#### Diagnosis of the "no audio heard" report

The cause is not known; each suspect has a deterministic check in the Verification_Harness.

| # | Suspect | How the current code can fail | Check or fix in this revision |
| --- | --- | --- | --- |
| 1 | Stale mute | `sessionStorage['sb-muted']` can stay `1` for the tab, and the muted look was amber, which the user read as "on" | Drop storage. Clear the stale key on load. Default on. Text state "Sound on" / "Sound off". |
| 2 | Context not running when a sound is scheduled | `play()` calls `resume()` without waiting and schedules immediately; a suspended context may drop or delay the sound | `ensureRunning()` awaits `resume()`; schedule only when `state === 'running'`; otherwise `console.warn` once. Resume on every gesture. |
| 3 | Context closed while the clip fetch is decoding | `teardown()` closes the context; `decodeAudioData` on a closed context rejects, and `clipCache.failed` stays false so no sound and no retry | Decode with the live context; on a closed context mark the load as retryable and decode again on the next open. |
| 4 | Decode not ready, no fallback visible | `play()` falls to the synth only when `buffers` is empty, but `play('open')` waits on a promise and runs outside the gesture | Synth plays at once when clips are not ready; the open sound is not delayed. |
| 5 | URL not resolved | `fetch('audio/…')` is relative to the page URL, which breaks if the page is served from a nested path | `new URL('audio/page-flip-1.mp3', document.baseURI).href`. |
| 6 | Output too quiet | Gain is at most 0.5 times 0.8 to 1.0 on clips whose own level is unknown | Normalise each decoded buffer to peak 0.8 and cap the final gain at 0.9. The harness logs each buffer's raw peak. |
| 7 | Server does not return the clips | A host rule or MIME problem returns 403, 404 or HTML | The harness asserts HTTP 200 and an `audio/` content type for each clip. `public/.htaccess` has no rule that blocks `.mp3` (checked in the existing code). |
| 8 | Web Audio blocked | Autoplay policy, privacy mode | One `console.warn('[storybook] audio: <code>')` per cause. |

#### Algorithm

```text
unlock()                      // synchronous; called from the toggle click, Sound_Toggle click, arrow click,
                              // keydown arrows and pointerup after a drag
  if no ctx: ctx = new (AudioContext || webkitAudioContext)()   // inside the gesture; on failure warn('no-webaudio')
  if ctx.state !== 'running': ctx.resume().catch(warnOnce('resume-failed'))
  play a one-sample silent buffer once (iOS Safari unlock)
  ensureClips(ctx)            // fetch + decode once per page session; not awaited

play(kind, turnMs)
  if !soundOn: return
  if !ctx: warnOnce('no-context'); return
  run = () => { if ctx.state !== 'running': warnOnce('not-running'); return
                if clips.length: playClip(ctx, turnMs); lastPlay = 'clip'
                else: playSynth(ctx, turnMs); lastPlay = 'synth' }
  if ctx.state === 'running': run() else ctx.resume().then(run, warnOnce('resume-failed'))

ensureClips(ctx)
  urls = CLIP_FILES.map(f => new URL('audio/' + f, document.baseURI).href)
  fetch each -> arrayBuffer -> ctx.decodeAudioData -> normalise to peak 0.8 -> push
  none decoded: clipsState = 'failed'; warnOnce('clips-failed')   // the synth keeps playing
  ctx closed mid-load: clipsState = 'idle' (retry on the next open)
```

- `playClip`: random buffer, `rate = clamp(buf.duration / (turnMs / 1000), 0.92, 1.08) * rand(0.98, 1.02)`, gain `0.9 * rand(0.8, 1.0)`, start at `ctx.currentTime + 0.03` so the clip begins with the first frames of the turn (16.8).
- `playSynth(ctx, turnMs)`: the existing swish, grains and thump, with the swish length scaled to `0.65 * turnMs` and the thump scheduled at the end, master gain 0.9 or less, total 900 ms or less.
- `soundOn` is a module variable. `setSoundOn(v)` updates the button text, icon and `data-state`. Opening the book never resets `soundOn`, and a reload resets it to `true`.
- `audioStatus()` returns `{ ctxState, soundOn, clips, clipsState, lastPlay, plays }` and nothing else (no URLs with secrets exist). `console.warn` calls are one per code per page session.
- Fallback chain: decoded clip, then synth, then silent no-op with one warning. There is no `new Audio()`.

Files and license are unchanged: three Kenney CC0 MP3 clips under `public/audio/` with `LICENSE.txt`.

### Accessibility

Behavior from the earlier design stays: `inert` and `aria-hidden` on non-current pages, focus to the page heading after each turn, a polite live region ("Page 3 of 14: How it works"), TOC focus trap and `aria-current="page"`, `:focus-visible` outlines, 44 px touch targets. New: the spiral SVG, the stack edge, the Turner and every Snapshot carry `aria-hidden="true"`, and the Snapshot is `inert`. Control names equal their visible text.

### Hiding game launchers

Unchanged: `html.sb-active .ghost-sign, html.sb-active .pp-sign, html.sb-active [data-gb-launch], html.sb-active [data-pp-launch] { display:none }`, no `left:` declaration. The toggle is disabled while a game overlay is open.

### Resource handling

- Normal_Mode and page load: no request. Storybook_Mode: only the 3 audio fetches, once per page session.
- Listeners on `document` and `window` use one `AbortController`. Observers are disconnected, the rAF loop cancelled, the audio context closed on exit. One light `MutationObserver` stays in Normal_Mode.
- `will-change: transform` is set on the Strips when a turn starts and cleared with the Strips' removal.
- Cache-busting: `index.html` bumps `storybook.css` and `storybook.js` by 0.1 from their linked versions (currently 1.2 and 1.8). The audio files keep fixed names.

## Data Models

No server data. Client state:

```js
state = {
  phase: 'normal' | 'entering' | 'open' | 'dragging' | 'turning' | 'closing',
  pages: [ { id, title, el, section, placeholder } ],   // pages[0] is the Cover
  current: number,
  p: number,                       // 0..1 progress of the active rig
  rig: { turner, segs: Seg[], N, W, H, shadow, under, dir, from, to } | null,
  drag: { id, x0, y0, samples: [], edge: boolean, ... } | null,
  tocOpen: boolean,
  abort: AbortController | null
}
// module level (survive close and reopen in one page session)
soundOn: boolean   // default true, page memory only
audio:   { ctx, clips: AudioBuffer[], clipsState: 'idle'|'loading'|'ready'|'failed', lastPlay, plays, warned: {} }
```

The only storage touch is `sessionStorage.removeItem('sb-muted')` in a try/catch on load.

## Error Handling

| Situation | Behavior |
| --- | --- |
| A section is missing from `#landing` | Its page is omitted and numbering stays consistent. |
| Loader logo missing | The Cover shows a text wordmark "xplain it!" with `role="img"`. |
| Snapshot build throws | Catch, fall back to the crossfade for that turn, keep the book usable. |
| Snapshot build exceeds the budget | The turn still plays; `performance.measure` records the time for QA. |
| A Sound_File 404s, fails to fetch or decode | That clip is skipped. With no usable clip, the synth plays and one warning is logged. |
| A turn starts before decoding finishes | Synth for that turn. |
| Audio context suspended | `resume()` then schedule; if still not running, one warning and silence. |
| Web Audio unsupported or blocked | No sound, one warning, animations unaffected. |
| `requestAnimationFrame` stalls or the tab hides | `p` jumps to the target and `finishTurn()` runs. |
| Pointer cancel, lost capture or blur during a drag | Snap back and release capture. |
| Drag at the Cover (backward) or last page (forward) | Limited to 0.15, snaps back. |
| Navigation away during a turn, drag or entrance | Loop and drag cancelled, Turner removed, exit without animation. |
| Exception during enter | A `catch` restores every moved section and removes the root and classes. |
| Exit | Section restore runs in `finally`. |

## Testing Strategy

### Why property-based testing does not apply

The behavior is DOM, CSS, animation, audio and pointer handling in the browser. The few pure helpers (Strip angle mapping, lighting opacity, commit decision, id rewrite) are tiny, and the repository has no JavaScript test runner (`DEPLOY.md`). The workflow forbids hand-rolling a property framework, so the design has no Correctness Properties section. Verification uses a real browser, file-reading PHPUnit checks and a manual QA checklist.

### Browser verification (primary, mandatory)

Harness (nothing from it enters the repository except screenshots and a short note):

1. Server: `php -S localhost:8000 -t public router.php`, started as a background process and stopped afterwards. If a page needs the database, run `docker compose up -d` first; API errors from a missing database are expected and ignored for the book.
2. Playwright: in `%TEMP%\sb-verify` run `npm init -y` and `npm i playwright-core` (no browser download). Launch with `chromium.launch({ channel: 'msedge' })`, falling back to `channel: 'chrome'`. A fallback for Cover and rest shots only is `msedge --headless --screenshot=<file> --window-size=1280,720 http://localhost:8000/` after the harness script clicks, which cannot do a mid-turn frame, so Playwright is the standard.
3. The script `devlogs/storybook-screens/verify-storybook.mjs` (small, no secrets) loads `playwright-core` through `createRequire` from `SB_VERIFY_DIR`, so the repo gains no dependency. Per viewport (1280 x 720 and 390 x 844) it:
   - opens `http://localhost:8000/`, waits for the loader to hide, records `response` events for `/audio/`, `console` warnings and page errors;
   - clicks `#storybook-toggle` (a real gesture), reads `Storybook.audioStatus()`, saves `cover-<size>.png` after the entrance;
   - turns one page with the Next arrow, waits for the turn to end, saves `page-rest-<size>.png`;
   - starts a drag with `mouse.down()` and `mouse.move()` over about 40 percent of the page width and holds, saves `mid-turn-40-<size>.png`; moves to about 70 percent and saves `mid-turn-70-<size>.png`; releases;
   - clicks the Sound_Toggle, checks the text switches between "Sound on" and "Sound off", and that `ctxState` is `running`;
   - triggers a turn and reads `audioStatus().lastPlay` (expects `clip` once decoding finished) and `performance.getEntriesByName('sb-build')`;
   - prints one JSON summary: audio request statuses and content types, `ctxState` after each click, `lastPlay`, build time, warnings, errors.
4. Screenshot review: view each PNG, compare against the Reference_Description checklist (landscape book on a desk, coils with holes down the left edge, thick border, rounded paper, page-stack edges bottom and right, soft shadow, margins, round arrows and a small pill, cover text and logo, mid-turn curve with visible bend, light and shade, shadow below, back of paper with faint lines), list problems, fix, re-run. Only a clean review completes a task.

### Automated checks (`tests/StorybookMarkupTest.php`, optional)

- The toggle markup, asset tags, load order and `.sb-toggle` own rule remain (1.1 to 1.3).
- `storybook.css` has none of `.sb-leaf-left`, `.sb-leaf-right`, `.sb-bar`, `.sb-cover-lid`, and has `.sb-book`, `.sb-spiral`, `.sb-stack-edge`, `.sb-seg`, `.sb-arrow`, `.sb-pill`, `touch-action: pan-y` and a `prefers-reduced-motion` block.
- `storybook.js` contains `cloneNode(true)`, `pointerdown`, `pointercancel`, `setPointerCapture`, `AudioContext`, `decodeAudioData`, `document.baseURI`, `audioStatus`, `AbortController`, `inert`; has no `sessionStorage.setItem`, no `new Audio(`, no `XMLHttpRequest`; `fetch(` only for `audio/` URLs.
- The per-frame writer sets only `style.transform` and `style.opacity`.
- `public/audio/` holds 2 to 3 `.mp3` files of 60 KB or less plus `LICENSE.txt` mentioning `CC0`.
- No heading text from `index.html` appears as a string literal in `storybook.js`. No change under `api/`, `sql/`, `views.js`, `loader.js` or `styles.css`.

### Manual QA (`devlogs/hackathon-storybook-mode-manual-qa.md`)

Required by 14.5, run in a real browser at 320, 375, 768, 1280 and 1920 px: toggle, sketchbook look, bend realism (curve, light, shadow, back face, speed), drag, cover, navigation and TOC, sound (clip plays, on and off text, silent snap-back, fallback with a blocked file, no request before opening), Reduced_Motion, hidden game buttons, return to top, resources, Normal_Mode regression, and a check that the screenshots in `devlogs/storybook-screens/` match the build.
