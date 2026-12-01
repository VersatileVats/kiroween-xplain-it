# Design Document: game-icon-paint-drip

## Overview

The Puzzled Pixels palette (`#pp-sign`) drips four drops of one color, one after another. Each drop lands on the Ghost Busters ghost (`#ghost-sign`), which starts white and receives a coat covering 25%, 50%, 75% and 100% of its body, top-down. The ghost holds the full color for 3.0 s, shakes for 1.0 s while the paint fades to white, and the next cycle starts at once with the next color: red, purple, green, blue, then red again.

The ghost face shows a mood that follows the paint on the ghost. It is happiest on the white ghost, then a small smile at 25%, a flat unsure mouth at 50%, a mild frown with flat-ish worried eyebrows at 75%, and a sad face with strongly slanted worried eyebrows and a deeper frown at 100%. All faces use the same round dot eyes. The Level 4 face has no tear and no droopy-eye shape; it stays a plain, still face. The faces crossfade by opacity while each coat is painted, and the face turns happy again during the shake. See "Mood_Face design" below.

On a fixed, repeating rhythm, the ghost pulls out a classic striped umbrella just before drop 1, 2 or 3 lands. The umbrella has a four-panel orange and cream dome, rib lines, a finial, a scalloped edge, and a long shaft with a J-hook handle held by a small white hand nub. The drop splashes off the canopy and adds no paint, the ghost laughs for 1.5 s, the umbrella folds away, and the next drop paints both steps. The cycle stays 16.5 s and the ghost still reaches 100% before the shake. The umbrella artwork, the coat and drop variant mechanics, and the mood face mechanics below this point are already built and unchanged by this update. What changes is how the Block_Class is chosen: a fixed Umbrella_Schedule replaces the old random 1-in-3 choice. See "Umbrella_Schedule design" below.

The ghost also keeps a small Thought_Bubble next to it, made of two bubble elements. Once per cycle one of them pops in with one line of text, holds for about 3.5 s, and pops back out. Cycles without a block show a happy line early in the cycle. Cycles with a block show a painted line late in the cycle. See "Thought_Bubble design" below.

The earlier updates built the fixed Umbrella_Schedule, removed the tear and added the Thought_Bubble. This update redraws the Level 3 and Level 4 faces, makes the ghost icon larger (56 px, 50 px on compact viewports), moves every face feature up so the mouth clears the wavy bottom edge, moves the palette up to keep the 12 px gap, recomputes the drop travel, removes the bubble dots, narrows the bubbles, adds more project-promoting lines and replaces the pick-not-last choice with a shuffle-bag. It touches all three feature files:

- `public/index.html`: replaces the face and laugh defs (`pd-face-0` to `pd-face-4`, `pd-face-lf`), removes the three `pd-bubble-dot` spans from both bubbles, bumps both `?v=` query strings.
- `public/css/styles.css`: sets the ghost icon to 56 px and 50 px, moves `.pp-sign` up, recomputes `--pd-travel` and the blocked-drop stop offset, removes `.pd-bubble-dot` rules, repositions and narrows the bubbles.
- `public/js/paintdrip.js`: replaces the two-line pick-not-last choice with the eleven new lines and two shuffle-bags.

The latest update adds two changes that extend the same theme, and it touches the same three files:

- **Tri_Ghost** (`public/index.html`, `public/css/styles.css`): the landing section `#ghost-busters` swaps its single 120 px lavender ghost for one ghost of the same size and place, painted in three horizontal bands of red, purple and blue, with a gentle CSS bob. The button is not touched. See "Tri_Ghost design".
- **Palette_Turn** (`public/index.html`, `public/css/styles.css`, `public/js/paintdrip.js`): the palette art in `#pp-sign` turns 90 degrees clockwise at every color change. The art sits in a `<g class="pd-pal">` wrapper, the drops stay outside it, and the script writes a cumulative `--pd-turn`. The first drop of a Cycle waits 0.66 s so it never leaves a moving palette. See "Palette_Turn design".

### Key design decisions

| Decision | Choice | Reason |
|---|---|---|
| Animation engine | CSS keyframes on one shared 16.5 s timeline | No per-frame JS. Only `transform`, `opacity` and `fill` change (R6.1). |
| One color per cycle | Drop and coat use `fill: var(--pd-color)`, set on `<html>` | One coat rect, one drop keyframe and one shake keyframe cover all four colors. |
| Role of JS | Gate (`pd-run`, `pd-paused`) plus color rotation on `animationiteration` | CSS cannot pick the next color. The event fires exactly at the loop point. |
| Failure mode | Animations run only under `html.pd-run`, which only the script sets | If the script fails, the ghost stays static white (R6.5). |
| Coat shape | One `rect` clipped to the ghost body, animated with `transform: scaleY()` from the top edge | Clipping keeps paint inside the outline (R2.6). `scaleY` is compositor-friendly. |
| Fade | Opacity fade of the coat during the shake | Plain fade, no flecks. Needs no extra element. |
| Shake target | The ghost `svg` element (`.gb-sign-icon`), not the button | The button keeps its hover scale and focus outline (R4.8). The transform origin is the bottom center, so the feet stay put. |
| Drop location | Drawn inside the palette SVG, translated downward, with `overflow: visible` | Scales with the 48 px or 44 px palette icon (R7.1, R7.4). The ghost icon is 56 px or 50 px, so travel is computed for both sizes (R12). |
| Reduced motion | `@media (prefers-reduced-motion: reduce)` removes every `pd-*` animation | The browser applies preference changes live (R5.3). |
| Block variants | Separate elements per variant, all with always-running animations of the same name and the same 16.5 s clock. The Block_Class only picks which variant is visible. | Switching `animation-name` restarts an animation. A restart-free design keeps every element locked to one clock (R9.14). |
| Variant selection | `opacity: 0 !important` on the variants that are not active | An important author declaration beats a running animation in the cascade, so the animation never has to stop or restart. |
| Mood faces | Five face groups crossfaded by opacity, one keyframe set per level, plus three variant-only faces | Paths cannot morph (only `transform`, `opacity` and `fill` animate). Crossfading whole faces needs no path interpolation. Most levels have the same timeline in every variant and share one element. |
| Laugh over mood | The mood keyframes of the active variant dip to 0 during the laugh window | This replaces the old nested `pd-nf` wrappers, so the normal face wrappers are removed. |
| Shared artwork | The umbrella, the five faces and the laugh face are drawn once in the ghost `<defs>` and placed with `<use>` | One copy of each drawing instead of three or four. |
| Umbrella schedule | `paintdrip.js` keeps a `schedulePos` counter and reads a fixed 6-entry array, once per cycle | A deterministic, repeating rhythm replaces `Math.random`, so testers see a predictable pattern (R9.1 to R9.5). |
| Tear removal | The `.pd-tear` element, its CSS rules and its keyframe are deleted outright | The Level 4 face stays a still, deep frown with no drip motion. |
| Thought_Bubble engine | Two bubble elements, `.pd-bubble-happy` and `.pd-bubble-painted`, each with its own fixed keyframes on the shared 16.5 s clock, started with `pd-run` and never renamed | Same restart-free pattern as the umbrella. No `animation-name` swap, so no restart and no drift (R11.9). `pd-paused` pauses both (R11.16). |
| Bubble variant selection | `opacity: 0 !important` on the inactive bubble, keyed on the existing `pd-block-N` classes | Happy lines belong to non-block cycles and painted lines to block cycles, which is the existing alternation of the Umbrella_Schedule. No extra class is needed (R11.10). |
| Bubble windows | Both inside one cycle: Happy_Window 1% to 22%, Painted_Window 72% to 93% | Neither crosses the loop point, so the text write at 0% happens while both bubbles are hidden (R11.6, R11.12). |
| Bubble text source | Eleven literal strings in `paintdrip.js`, split into a happy array (6) and a painted array (5), written with `textContent` into the text span of the active bubble | The script takes one string per cycle from a shuffle-bag of its group (R11.5). |
| Line choice | One shuffle-bag per group. The bag holds the group's lines in random order and is refilled and reshuffled only when empty. A refilled bag never starts with the last line taken. | With six and five lines, pick-not-last would repeat lines too soon. The bag shows every line once before any repeats, and the swap rule keeps the no-immediate-repeat guarantee across refills (R11.5, R11.21). |
| Ghost size | Ghost icon 56 px (50 px compact), palette 48 px (44 px compact), ghost offsets unchanged, palette moved up 8 px (6 px compact) | The ghost face gets room. Moving only the palette keeps the ghost where users already know it (R12). |
| Face position | All face features move up 1.5 units, and the two open mouths are 0.5 units shallower | The lowest mouth point, stroke included, is at most y = 21.5, which leaves 1.5 units above the wave tops at y = 24 (R10.17). |
| Bubble shape | A plain rounded box, with no dots | Fewer elements, less CSS, and no trailing circles that crowd the icons (R11.18). |
| Tri_Ghost drawing | One body path with its own ids (`lg-ghost-body`, `lg-ghost-clip`), filled by a `clipPath` with three band `rect` elements, at the original 120 px size | Keeps the exact size and place of the ghost it replaces, no clash with `pd-*` ids (R13.1, R13.2, R13.6). |
| Tri_Ghost motion | Pure CSS bob on an inner `<g class="lg-bob">` wrapper with no `transform` attribute, 3 s ease-in-out, only under `prefers-reduced-motion: no-preference` | No script. Static by default, so reduced motion needs no extra rule (R13.9, R13.10). |
| Palette rotation driver | A cumulative `--pd-turn` written by the script, read by a CSS `transition` on `.pd-pal` | The value only grows, so the transition always goes clockwise. The transition exists only under `html.pd-run`, so resets are instant (R14.3, R14.5, R14.9, R14.10). |
| Turn scope | Only the `.pd-pal` group (body and dots). The four drop paths stay outside it | The drop keeps falling from the same point in a straight line (R14.7). |
| First drop timing | The first drop stays hidden until 4% of the Cycle (0.66 s) and falls for the remaining 0.54 s | The turn takes 0.6 s from the loop point. The drop appears after the turn, with a 0.06 s margin for event latency (R14.6). |

### Corrections to the previous design

- The previous four-color, 26.6 s design is replaced. Its `pd-coat-1` to `pd-coat-4`, `pd-wash` and per-drop fills are removed.
- The old requirement that kept `ghost-float` is replaced by requirement 4.4 (fixed position, no bobbing).
- The old random-chance Umbrella_Block selection (R9.1 and R9.2 of the earlier requirements) is replaced by the fixed Umbrella_Schedule (current R9.1 to R9.5).
- The Tear element, its glossary entry and its acceptance criteria are removed.

## Architecture

```mermaid
flowchart LR
  subgraph Page[public/index.html]
    PP[#pp-sign palette svg + .pd-drop]
    GS[#ghost-sign ghost svg + .pd-coats + .pd-coat]
  end
  CSS[styles.css: pd-* keyframes, 16.5 s, --pd-color]
  JS[paintdrip.js: gate and color rotation]
  GB[ghostbusters.js / puzzledpixels.js]
  GB -- toggles html.gb-running, html.pp-open, disabled, hidden --> Page
  JS -- observes --> Page
  JS -- writes pd-run, pd-paused, --pd-color on html --> CSS
  GS -- animationiteration on .pd-coat --> JS
  CSS -- animates --> PP
  CSS -- animates --> GS
```

The existing game scripts are untouched. `paintdrip.js` only reads state they already set.

### Timeline

One cycle is 16.5 s. The drop, the coat and the shake use this same `animation-duration` and start in the same frame, so their keyframe percentages line up.

| Phase | Start (s) | End (s) | Start % | End % |
|---|---|---|---|---|
| Drop 1 | 0.0 | 1.2 | 0 | 7.273 |
| Coat 1, 25% | 1.2 | 2.0 | 7.273 | 12.121 |
| Pause | 2.0 | 3.5 | 12.121 | 21.212 |
| Drop 2 | 3.5 | 4.7 | 21.212 | 28.485 |
| Coat 2, 50% | 4.7 | 5.5 | 28.485 | 33.333 |
| Pause | 5.5 | 7.0 | 33.333 | 42.424 |
| Drop 3 | 7.0 | 8.2 | 42.424 | 49.697 |
| Coat 3, 75% | 8.2 | 9.0 | 49.697 | 54.545 |
| Pause | 9.0 | 10.5 | 54.545 | 63.636 |
| Drop 4 | 10.5 | 11.7 | 63.636 | 70.909 |
| Coat 4, 100% | 11.7 | 12.5 | 70.909 | 75.758 |
| Full hold | 12.5 | 15.5 | 75.758 | 93.939 |
| Shake and fade | 15.5 | 16.5 | 93.939 | 100 |

Check: 4 x 1.2 + 4 x 0.8 + 3 x 1.5 + 3.0 + 1.0 = 16.5 s.

Update: the Drop 1 row now reads "turn 0.0 to 0.6 s, drop hidden until 0.66 s, fall 0.66 to 1.2 s (4% to 7.273%)". Every other row, and every landing time, stays as in the table. See "Palette_Turn design".

At 100% the keyframe loops to 0%. The coat has `opacity: 0` at 100% and `scaleY(0)` at 0%, and the drop is hidden at both points. The loop point therefore shows a white ghost and no drop, and the color change in JS is never visible.

### Drop travel (computed)

The two icons no longer move, so the gap between them is fixed. Values come from `public/css/styles.css`:

The ghost icon grows, the ghost keeps its offsets, and the palette moves up by the same amount so the gap stays 12 px.

| Viewport | Ghost icon | Palette icon | Ghost sign bottom (unchanged) | Palette sign bottom, before | Palette sign bottom, after | Icon gap |
|---|---|---|---|---|---|---|
| Wider than 600 px | 48 to **56 px** | 48 px | `16px` | `76px` | **`84px`** | 84 - (16 + 56) = 12 px |
| 600 px or narrower | 44 to **50 px** | 44 px | `max(8px, safe-area)` | `max(8px, safe-area) + 56px` | **`max(8px, safe-area) + 62px`** | 62 - 50 = 12 px |

The safe-area term is the same on both signs, so the gap stays 12 px. Both buttons have `padding: 0` and a single SVG child, so each button is as tall as its icon. The `right` offsets stay `16px` and `max(8px, safe-area)`. The palette is 8 px narrower than the ghost (6 px on compact), so it stays right-aligned with it and its drop falls a little right of the ghost center. The head top is nearly flat there, so the drop still lands on the head (see "Horizontal landing point").

The palette `bottom` appears in three rules in `styles.css`: the base `.pp-sign` rule (`76px`), the compact rule in the same block (`+ 56px`) and the compact override under "Floating game signs" (`+ 56px`). All three change, so no later rule restores the old value.

Both SVGs use `viewBox="0 0 32 32"`. The drop path spans y = 24 to 30.8 in palette units (tip at 24, lowest point at 28.4 + 2.4 = 30.8). The ghost head top is at y = 3 in ghost units. The drop must end with its lowest point at the head top.

The drop's units are palette units, but the head top is measured in ghost units, and the two icons now have different sizes. So the head top is converted to pixels first.

- Wide: palette unit = 48 / 32 = 1.5 px. Ghost unit = 56 / 32 = 1.75 px. The head top is 12 px (gap) + 3 x 1.75 = 17.25 px below the palette icon bottom. In palette units that is 17.25 / 1.5 = 11.5, so palette y = 43.5. Travel = 43.5 - 30.8 = **12.7 units (19.05 px)**. The earlier value was 12.2.
- Compact: palette unit = 44 / 32 = 1.375 px. Ghost unit = 50 / 32 = 1.5625 px. The head top is 12 + 3 x 1.5625 = 16.6875 px below the palette icon bottom. In palette units that is 16.6875 / 1.375 = 12.136, so palette y = 44.136. Travel = 44.136 - 30.8 = **13.3 units (18.3 px)**. The earlier value was 12.9.

Inside an SVG element, CSS `px` equals one user unit. The CSS therefore sets `--pd-travel: 12.7px` and overrides it with `13.3px` under `@media (max-width: 600px)`. The drop keyframes use `translateY(var(--pd-travel))`.

### Horizontal landing point

The drop is drawn at x = 17 in palette units (path `M17 24 ...`, arc center x = 17). Both icons are right-aligned, so the drop is 15 palette units from the right edge: 22.5 px on wide, 20.625 px on compact. In ghost units, measured from the ghost's left edge:

- Wide: (56 - 22.5) / 1.75 = **19.14**.
- Compact: (50 - 20.625) / 1.5625 = **18.8**.

Before this update both were 17. The ghost head center is at x = 16 and the top of the head is almost flat near it (the body path is `C9.9 3 5 7.9 5 14` and `C27 7.9 22.1 3 16 3` at the top), so at x = 19.1 the head top is at y of about 3.1. The 0.1 unit difference is below one pixel, so `--pd-travel` is not corrected for it.

The drop ends overlapping the head and is hidden at once. The palette is stacked above the ghost, so the drop draws over the head. The drop's lowest point is within the palette-top to ghost-bottom span (R7.2).

## Umbrella_Block design

The variant mechanics below (restart-free elements, the per-variant coat and drop keyframes, the umbrella and laugh keyframes, and the umbrella artwork geometry) are already built and unchanged by this update. The only change is **how `paintdrip.js` picks the Block_Class for each cycle**, covered in "Umbrella_Schedule design" below.

### Umbrella_Schedule design

The old logic chose a Block_Class with `Math.random`: a 1-in-3 chance per cycle, never twice in a row, never on the first cycle. This update replaces it with a fixed, repeating schedule, so the rhythm is predictable and testable.

The schedule is a plain array of six entries, read by a counter `schedulePos` that starts at 0 on every start or restart and advances by one (wrapping at 6) at the start of every cycle after the first:

```js
var SCHEDULE = [0, 1, 0, 2, 0, 3]; // 0 = no block, 1/2/3 = blocked drop number
```

`schedulePos` starts at 0, which reads `SCHEDULE[0] = 0` (no block) for the first cycle (R9.1). The second cycle advances `schedulePos` to 1, reading `SCHEDULE[1] = 1` (block drop 1). The third cycle reads `SCHEDULE[2] = 0` (no block). The fourth reads `SCHEDULE[3] = 2` (block drop 2). The fifth reads `SCHEDULE[4] = 0` (no block). The sixth reads `SCHEDULE[5] = 3` (block drop 3). The seventh cycle wraps `schedulePos` back to 0, repeating the pattern for as long as the page stays open (R9.5).

| Cycle (since start/restart) | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 |
|---|---|---|---|---|---|---|---|---|---|---|
| `schedulePos` | 0 | 1 | 2 | 3 | 4 | 5 | 0 | 1 | 2 | 3 |
| Block_Class | none | `pd-block-1` | none | `pd-block-2` | none | `pd-block-3` | none | `pd-block-1` | none | `pd-block-2` |

A Block_Class is set on exactly every alternate cycle (cycles 2, 4, 6, 8, 10, ...), satisfying R9.4. The blocked drop rotates 1, 2, 3, 1, 2, 3, ... across those cycles, satisfying R9.5. Drop 4 is never in `SCHEDULE`, satisfying R9.3. The schedule needs no `Math.random` call, and the earlier "never twice in a row" and "never on cycle 1" rules fall out of the fixed pattern itself rather than needing separate checks.

```js
function block() {
  var b = SCHEDULE[schedulePos];
  schedulePos = (schedulePos + 1) % SCHEDULE.length;
  root.classList.remove('pd-block-1', 'pd-block-2', 'pd-block-3');
  if (b) root.classList.add('pd-block-' + b);
  return b;
}
```

On a restart (`sync()` turning the animation on again, or the first start), `schedulePos` resets to 0 before `block()` runs for the first cycle, so the first cycle after any restart always has no Block_Class (R9.1). The `animationiteration` handler calls `block()` once per loop, exactly as the old `block(false)` did, so the call site and timing are unchanged; only the body of the function changes.

### Choosing a mechanism that does not jump

The block class changes at the loop point, when the next cycle begins. There are two ways to turn that class into different keyframes.

| Option | How | Problem |
|---|---|---|
| A. Switch `animation-name` by class (`pd-coat` to `pd-coat-b1`) | One element per part, new name per variant | A name change restarts that animation. The restart happens when the `animationiteration` event runs, a few milliseconds after the true loop point. Elements that do not change name (the shake, a coat that is switched back) keep the old clock. Over many cycles the parts drift apart by those few milliseconds each time. |
| B. Keep every animation running, one element per variant, and show only the active variant | Each variant has its own element, name and keyframes, started together with `pd-run` | No name changes, so no restarts. All elements share the clock set when `pd-run` was added, and `animation-play-state: paused` pauses them together. |

Choice: **B**. It costs a few more SVG elements (about 0.6 KB of markup) but keeps every part exactly in sync, so the cycle never drifts and the pause on a hidden tab keeps the umbrella aligned with the drops (R9.17).

Selection uses the cascade. An important author declaration wins over a running animation, so a variant that is not active is forced to its resting opacity without stopping its animation:

```css
/* inactive variants, for N = 1, 2, 3 */
html:not(.pd-block-N) .pd-coat-bN,
html:not(.pd-block-N) .pd-drop-bN,
html:not(.pd-block-N) .pd-umb-N,
html:not(.pd-block-N) .pd-laugh-N { opacity: 0 !important; }
/* normal coat and drop while any drop is blocked */
html:is(.pd-block-1, .pd-block-2, .pd-block-3) .pd-coat-n,
html:is(.pd-block-1, .pd-block-2, .pd-block-3) .pd-drop-n { opacity: 0 !important; }
```

The mood face elements follow the same pattern. The three variant-only faces are listed in "Mood_Face design" below.

At the loop point the ghost is white (every coat variant is at `scaleY(0)`), no drop is visible, the umbrella is at `opacity: 0` and the Level 0 Mood_Face shows. Every variant looks identical at that moment, so changing the class one frame late, or early, shows nothing (R9.14). The first visible difference is the umbrella opening at 4.848% of the cycle.

The drop-to-drop spacing is a constant 3.5 s, so the umbrella and laugh keyframes are written once for drop 1 and reused for drops 2 and 3 with `animation-delay: 3.5s` and `7s`. A positive delay leaves the base style in force before the first iteration starts, and the window repeats every 16.5 s after that. The coat and the drop differ in shape (not only in time), so they get their own keyframes per variant.

### Timeline per variant

Cycle percentages use 16.5 s = 100%. Drop 1, 2 and 3 land at 7.273%, 28.485% and 49.697%.

| Event | Drop 1 blocked (b1) | Drop 2 blocked (b2) | Drop 3 blocked (b3) |
|---|---|---|---|
| Umbrella starts to open (0.4 s before landing) | 4.848% | 26.061% | 47.273% |
| Umbrella fully open, drop hits it, laugh starts | 7.273% | 28.485% | 49.697% |
| Laugh ends, Mood_Face returns | 16.364% | 37.576% | 58.788% |
| Umbrella fully folded (0.3 s later) | 18.182% | 39.394% | 60.606% |
| Next drop starts | 21.212% | 42.424% | 63.636% |
| Gap between folded umbrella and next drop | 3.030% (0.5 s) | 3.030% (0.5 s) | 3.030% (0.5 s) |
| Catch-up Coat step (0.8 s) | 28.485% to 33.333% | 49.697% to 54.545% | 70.909% to 75.758% |

The catch-up Coat starts when the next drop lands. For b1 that is drop 2 at 28.485%, for b2 it is drop 3 at 49.697%, and for b3 it is drop 4 at 70.909%. The Coat then ends 0.8 s (4.848%) later.

Coat height (`scaleY`) per variant. Each height is held across the listed range, and the coat rises between ranges in the 0.8 s steps of the timeline table.

| Time (%) | Normal | b1 | b2 | b3 |
|---|---|---|---|---|
| 0 to 7.273 | 0 | 0 | 0 | 0 |
| 12.121 to 28.485 | 0.25 | 0 | 0.25 | 0.25 |
| 33.333 to 49.697 | 0.5 | 0.5 | 0.25 | 0.5 |
| 54.545 to 70.909 | 0.75 | 0.75 | 0.75 | 0.5 |
| 75.758 to 93.939 | 1 | 1 | 1 | 1 |
| 100 | opacity 0 | opacity 0 | opacity 0 | opacity 0 |

In b1 the first step (0 to 0.25 at 12.121%) is removed, so drop 2 raises the coat from 0 to 0.5 in one 0.8 s step (28.485% to 33.333%). In b2 drop 2 adds nothing, so the coat stays at 0.25 and drop 3 raises it to 0.75. In b3 the coat stays at 0.5 and drop 4 raises it to 1. Every variant is at 1 from 75.758%, so the full hold, shake and fade are unchanged (R9.13, R9.18).

Blocked drop. The drop keyframes for variant N are the normal `pd-drop` keyframes with one change: drop N falls to `calc(var(--pd-travel) - var(--pd-up))` instead of `var(--pd-travel)`, then flattens and fades. The fixed `8px` of the earlier build becomes the variable `--pd-up`, because the ghost and palette scales now differ.

How the value is derived (this update). The drop is a vertical fall at ghost x = 19.14 on wide and 18.8 on compact (see "Horizontal landing point"). With the umbrella tilted 18 degrees about the hand nub, the canopy top edge in world coordinates passes through (18.89, -2.84) and (19.44, -2.22), found by rotating points of the dome curve `C11.5 -8 16.5 -4 16.5 1` about (4.5, 18). The canopy centerline is therefore at y = -2.56 at x = 19.14 and at about y = -2.94 at x = 18.8. The earlier build stopped the path's lowest point 0.6 units above the canopy centerline, which seats the drop on the outline stroke. The same rule gives:

| Viewport | Canopy centerline y | Target for the drop's lowest point | Head top y | Rise in ghost units | Scale (ghost px per unit / palette px per unit) | `--pd-up` | Stop offset `--pd-travel - --pd-up` |
|---|---|---|---|---|---|---|---|
| Wide | -2.56 | -3.16 | 3 | 6.16 | 1.75 / 1.5 | **7.2px** | 12.7 - 7.2 = 5.5px |
| Compact | -2.94 | -3.54 | 3 | 6.54 | 1.5625 / 1.375 | **7.4px** | 13.3 - 7.4 = 5.9px |

The rise is converted from ghost units to palette units by multiplying with the unit ratio: 6.16 x 1.75 / 1.5 = 7.19, and 6.54 x 1.5625 / 1.375 = 7.43. CSS sets `--pd-up: 7.2px` on `.pp-sign` and `7.4px` under `@media (max-width: 600px)`, next to `--pd-travel`.

```css
/* b1, drop 1 */
7.273% { opacity: 1; transform: translateY(calc(var(--pd-travel) - var(--pd-up))) scale(1); }
7.9%   { opacity: 0; transform: translateY(calc(var(--pd-travel) - var(--pd-up))) scale(1.6, .4); }
7.91%  { opacity: 0; transform: translateY(0) scale(1); }
```

The travel shortens to 5.5 px (wider than 600 px) and 5.9 px (600 px or narrower). The splash origin is the bottom center of the drop (`transform-origin: 50% 100%`), so the flattened drop stays on the canopy. The 0.627% splash lasts about 0.1 s. The same offset applies to drops 2 and 3 in `pd-drop-b2` and `pd-drop-b3` (six lines in total).

### Umbrella and laugh keyframes (drop 1 base, shifted by delay)

```css
@keyframes pd-umb {
  0%, 4.848% { opacity: 0; transform: scale(.2); }
  7.273%     { opacity: 1; transform: scale(1); }
  16.364%    { opacity: 1; transform: scale(1); }
  18.182%, 100% { opacity: 0; transform: scale(.2); }
}
@keyframes pd-laugh {
  0%, 7.273%    { opacity: 0; }
  7.4%, 16.364% { opacity: 1; }
  16.491%, 100% { opacity: 0; }
}
```

The `pd-nf` keyframes and the `pd-nf-N` wrappers of the earlier design are removed. The mood keyframes now hide the face during the laugh window.

| Element | Variant | `animation-delay` |
|---|---|---|
| `.pd-umb-1`, `.pd-laugh-1` | drop 1 | 0s |
| `.pd-umb-2`, `.pd-laugh-2` | drop 2 | 3.5s |
| `.pd-umb-3`, `.pd-laugh-3` | drop 3 | 7s |

The umbrella scales from `transform-origin: 4.5px 18px` with `transform-box: view-box`. That point is the center of the hand nub, so the umbrella pops open out of the hand and folds back into it. The keyframes animate only `transform` and `opacity`. The 18 degree tilt is part of the artwork (a `rotate()` attribute on the shared symbol group), so it never competes with the animated CSS transform.

The laugh swap takes 0.127% (about 0.02 s), and the mood faces of the active variant fade out and in over the same 0.127%, so the Laugh_Face and a Mood_Face never show together for more than a frame. There is no bounce on the ghost, because the shake already owns the only transform on the ghost `svg`.

### Umbrella artwork (ghost units, 32 x 32 viewBox)

The artwork is drawn once as `<g id="pd-umb-art" transform="rotate(18 4.5 18)">` in the ghost `<defs>`. The coordinates below are before the rotation. The shaft axis is the vertical line x = 4.5, and the hand nub center is (4.5, 18).

| Part | Path (before rotation) | Paint |
|---|---|---|
| Shaft with J-hook | `M4.5 -7V24.5Q4.5 27 2.5 27Q1 27 1 25.5` | stroke `#000`, 1.5, round caps and joins, no fill |
| Panel 1 | `M-7.5 1C-7.5 -4 -2.5 -8 4.5 -8Q-3 -4 -1.5 1Q-4.5 -1.5 -7.5 1z` | fill `#ff9f43` |
| Panel 2 | `M4.5 -8Q-3 -4 -1.5 1Q1.5 -1.5 4.5 1z` | fill `#fff3d6` |
| Panel 3 | `M4.5 -8V1Q7.5 -1.5 10.5 1Q12 -4 4.5 -8z` | fill `#ff9f43` |
| Panel 4 | `M4.5 -8Q12 -4 10.5 1Q13.5 -1.5 16.5 1C16.5 -4 11.5 -8 4.5 -8z` | fill `#fff3d6` |
| Rib lines | `M4.5 -8V1M4.5 -8Q-3 -4 -1.5 1M4.5 -8Q12 -4 10.5 1` | stroke `#000`, 1, round caps, no fill |
| Canopy outline | `M-7.5 1C-7.5 -4 -2.5 -8 4.5 -8C11.5 -8 16.5 -4 16.5 1Q13.5 -1.5 10.5 1Q7.5 -1.5 4.5 1Q1.5 -1.5 -1.5 1Q-4.5 -1.5 -7.5 1z` | stroke `#000`, 1.5, round joins, no fill |
| Finial | `M4.5 -8V-9.4` and `circle cx=4.5 cy=-10 r=1.3` | stroke `#000` 1.2, circle fill `#000` |
| Hand_Nub | `circle cx=4.5 cy=18 r=2.2` | fill `#ffffff`, stroke `#000` 1.2 |

Draw order inside the group: shaft, the four panels, the rib lines, the canopy outline, the finial, the hand nub. The shaft starts inside the canopy, so the dome hides its top end.

Geometry after the 18 degree clockwise rotation about (4.5, 18). The rotation maps a point at local offset a (right) and d (up) from the hand to world x = 4.5 + 0.9511a + 0.309d and world y = 18 - (0.9511d - 0.309a).

| Point | Local (a, d) | World (x, y) |
|---|---|---|
| Canopy left tip | (-12, 17) | (-1.7, -1.9) |
| Canopy right tip | (12, 17) | (21.2, 5.5) |
| Dome apex | (0, 26) | (12.5, -6.7) |
| Canopy surface at x = 17, where the drop lands | (5, 25.2) | (17.0, -4.4) |
| Finial top | (0, 29.3) | (13.6, -9.9) |
| Hook end | (-3.5, -7.5) | (-1.2, 24.1) |
| Lowest shaft point | (-2, -9) | (-0.2, 25.9) |

Checks against the requirements:

- The canopy lowest point is the right tip at y = 5.5, plus 0.75 for the outline, so below 6.3. After the face moved up 1.5 units, the highest eye edge is y = 10.3 (Level 0) and the highest eyebrow edge is y = 7.25 (Level 4 inner end). The closest approach of any eyebrow to the canopy is the Level 4 right eyebrow, whose inner end (18.2, 8) has its top edge at y = 7.25, while the canopy lower edge there is at y = 3.4 to 4.2, so the gap is at least 3 units. The outer end of the right eyebrow (22.4, 9.8) is 3 units from the right tip of the canopy. The canopy stays clear of the face (R9.15, R9.25, R12.7).
- The leftmost point is the canopy left tip at x = -1.7, plus 0.75 for the outline, so 2.5 units left of the icon box, which is under the 3 unit limit (R7.6). That is 4.4 px at 56 px and 3.9 px at 50 px.
- The top is the finial at y = -9.9, which is under the 10 unit limit (R7.6). The palette icon box ends 12 px above the ghost box (6.9 ghost units on wide, 7.7 on compact), but the palette artwork ends about 4 units above its own box bottom, so the finial never touches painted palette artwork. The canopy lies between the palette icon top and the ghost icon bottom (R7.2).
- The shaft and the hook stay above the ghost bottom (y = 27), at most y = 25.9.
- The shaft crosses the upper left of the head from the hand to the canopy. At the eye height (y = 12.5 to 15.5) the shaft is at x = 5.5 to 6.4, which is 3.4 or more units from the left eye edge (x = 9.8). At the eyebrow height (y = 9 to 10) it is at x = 7.2 to 7.4, so with its stroke it reaches x = 8.2. The outer end of the left eyebrow reaches x = 8.85 (Level 4) and x = 9.05 (Level 3), so a gap of at least 0.65 units remains. The umbrella is open only while the Level 0 to 2 faces or the Laugh_Face are visible (Level 3 and Level 4 never share time with an open umbrella), so the closest real pairing is the Level 0 eye edge at x = 9.8.
- Colors `#ff9f43` and `#fff3d6` are not one of the four Paint_Colors (R9.22).
- Readability: at 50 px one unit is 1.5625 px, so the 1.5 unit outline is 2.3 px and the 1 unit ribs are 1.6 px. Each panel is 6 units (9.4 px) wide at the base. The J-hook is 3.5 units wide, which is 5.5 px (R9.24).

## Mood_Face design

### Mechanism

Only `transform`, `opacity` and `fill` may animate, so a mouth cannot morph from a smile to a frown. Each Mood_Level gets its own face group, and the groups crossfade by opacity. The crossfade runs over the same window as the coat step that causes it (0.8 s, 4.848% of the cycle), so the face blends while the paint spreads (R10.7). Opacity timing stays linear, like the coat.

The faces use the same restart-free pattern as the umbrella: every face element has the `pd-anim` class, runs the shared 16.5 s clock from the moment `pd-run` is added, and is never stopped or restarted. A block class only changes which elements are visible.

### Which variants need their own face elements

A mood face is visible while the coat height equals its level. The coat height per variant is in the coat table above, so the face timelines follow from it. Comparing the four variants level by level:

| Level | Normal (n) | b1 | b2 | b3 |
|---|---|---|---|---|
| 0 (0%) | in 0 to 7.273, out 7.273 to 12.121, back in over the shake | same as n, plus a dip 7.273 to 16.491 for the laugh, and held until drop 2 (out 28.485 to 33.333) | same as n | same as n |
| 1 (25%) | in 7.273 to 12.121, held to 28.485, out 28.485 to 33.333 | never shown | in 7.273 to 12.121, dip 28.485 to 37.703 for the laugh, held to 49.697, out 49.697 to 54.545 | same as n |
| 2 (50%) | in 28.485 to 33.333, held to 49.697, out 49.697 to 54.545 | same as n | never shown | in 28.485 to 33.333, dip 49.697 to 58.915 for the laugh, held to 70.909, out 70.909 to 75.758 |
| 3 (75%) | in 49.697 to 54.545, held to 70.909, out 70.909 to 75.758 | same as n | same as n | never shown |
| 4 (100%) | in 70.909 to 75.758, held to 93.939, out over the shake | same as n | same as n | same as n |

Result: most (variant, level) pairs share the keyframes of the normal variant, so they share the element too. Only three pairs differ from the normal variant, and they get their own elements:

| Element class | Level | Replaces | Used when |
|---|---|---|---|
| `pd-mood-0b1` | 0 | `pd-mood-0` | `pd-block-1` |
| `pd-mood-1b2` | 1 | `pd-mood-1` | `pd-block-2` |
| `pd-mood-2b3` | 2 | `pd-mood-2` | `pd-block-3` |

That makes eight mood elements in total (five normal, three variant), instead of twenty. The visibility rules:

| Class on `<html>` | Hidden normal elements | Visible replacement | Levels never shown |
|---|---|---|---|
| none | none | none | none |
| `pd-block-1` | `pd-mood-0`, `pd-mood-1` | `pd-mood-0b1` | 1 |
| `pd-block-2` | `pd-mood-1`, `pd-mood-2` | `pd-mood-1b2` | 2 |
| `pd-block-3` | `pd-mood-2`, `pd-mood-3` | `pd-mood-2b3` | 3 |

Each variant element is forced to `opacity: 0 !important` while its own block class is absent. Each hidden normal element is forced to `opacity: 0 !important` while a block class that hides it is present. The hiding rules for the normal elements sit inside `@media (prefers-reduced-motion: no-preference)`. Under reduced motion the animations are off, so the base styles apply: only `pd-mood-0` has `opacity: 1`, and it must not be hidden by a leftover block class (R5.5). The variant elements have a base `opacity: 0`, so they never show in a static state.

### Mood keyframes

All percentages come from the timeline table. Each segment is linear. A pair such as `12.121%, 28.485%` holds one value across the pause.

```css
/* normal variant, shared by n and by the levels that b1, b2 and b3 do not change */
@keyframes pd-mood-0 {
  0%, 7.273%        { opacity: 1; }
  12.121%, 93.939%  { opacity: 0; }
  100%              { opacity: 1; }
}
@keyframes pd-mood-1 {
  0%, 7.273%        { opacity: 0; }
  12.121%, 28.485%  { opacity: 1; }
  33.333%, 100%     { opacity: 0; }
}
@keyframes pd-mood-2 {
  0%, 28.485%       { opacity: 0; }
  33.333%, 49.697%  { opacity: 1; }
  54.545%, 100%     { opacity: 0; }
}
@keyframes pd-mood-3 {
  0%, 49.697%       { opacity: 0; }
  54.545%, 70.909%  { opacity: 1; }
  75.758%, 100%     { opacity: 0; }
}
@keyframes pd-mood-4 {
  0%, 70.909%       { opacity: 0; }
  75.758%, 93.939%  { opacity: 1; }
  100%              { opacity: 0; }
}

/* variant-only faces: the laugh window hides the face, the coat height decides the level */
@keyframes pd-mood-0b1 {
  0%, 7.273%        { opacity: 1; }
  7.4%, 16.364%     { opacity: 0; }
  16.491%, 28.485%  { opacity: 1; }
  33.333%, 93.939%  { opacity: 0; }
  100%              { opacity: 1; }
}
@keyframes pd-mood-1b2 {
  0%, 7.273%        { opacity: 0; }
  12.121%, 28.485%  { opacity: 1; }
  28.612%, 37.576%  { opacity: 0; }
  37.703%, 49.697%  { opacity: 1; }
  54.545%, 100%     { opacity: 0; }
}
@keyframes pd-mood-2b3 {
  0%, 28.485%       { opacity: 0; }
  33.333%, 49.697%  { opacity: 1; }
  49.824%, 58.788%  { opacity: 0; }
  58.915%, 70.909%  { opacity: 1; }
  75.758%, 100%     { opacity: 0; }
}
```

Checks:

- At 0% and 100% every animated face has the same value: `pd-mood-0` and `pd-mood-0b1` are 1, all others are 0. The loop is seamless (R10.16, R9.14).
- The level 4 face fades out and the level 0 face fades in over 93.939% to 100%, the same window as the coat fade (R10.10).
- A crossfade shows at most two faces, and only inside a coat step window or the shake window (R10.13). A laugh swap overlaps the Laugh_Face and one mood face for 0.127% at most.
- The laugh dips line up with the existing `pd-laugh` keyframes shifted by delay: drop 1 at 7.273%, drop 2 at 28.485% and drop 3 at 49.697%. Fade out spans 0.127%, hold 8.964%, fade in 0.127% (R10.11).
- In `pd-block-1`, the face is happy through the drop 1 laugh and stays happy until drop 2. Then it crossfades from level 0 straight to level 2 over 28.485% to 33.333%, because the coat jumps from 0% to 50% in that step (R10.8, R10.9).
- In `pd-block-2`, the face stays at level 1 through the drop 2 laugh and crossfades from level 1 to level 3 at drop 3. In `pd-block-3`, the face stays at level 2 through the drop 3 laugh and crossfades from level 2 to level 4 at drop 4.

### Face artwork (ghost units, 32 x 32 viewBox)

The ghost body spans x = 5 to 27 and y = 3 to 27. Its wavy bottom edge has wave tops at y = 24 (at x = 8.7, 16 and 23.3) and wave bottoms at y = 27. The earlier faces put the mouth as low as y = 23.5, which left almost no room above the wave. This update moves every face feature up by 1.5 units and makes the two open mouths (Level 0 and the Laugh_Face) 0.5 units shallower, so the lowest point of any mouth, stroke included, is y = 21.5. That leaves 2.5 units of clear space above the wave tops.

The faces keep the eye centers x = 12 and x = 20 and stay between x = 8 and 24 and between y = 7 and 21.5 (R10.14, R10.17). Every face is a `<g id="pd-face-N">` in the ghost `<defs>`, drawn in black on the white or painted body. The eye radius is 2 for Levels 1 to 4 and 2.2 for Level 0, as before.

| Level | Id | Elements (new paths, final coordinates) |
|---|---|---|
| 0, happiest | `pd-face-0` | `circle cx=12 cy=12.5 r=2.2` and `circle cx=20 cy=12.5 r=2.2`, fill `#000`. Highlights: `circle cx=12.8 cy=11.7 r=.7` and `circle cx=20.8 cy=11.7 r=.7`, fill `#fff`. Big open smile: `M11 16.5H21Q20.5 21.5 16 21.5Q11.5 21.5 11 16.5z`, fill `#000`. Lowest point y = 21.5. |
| 1, small smile | `pd-face-1` | `circle cx=12 cy=12.5 r=2` and `circle cx=20 cy=12.5 r=2`, fill `#000`. Mouth: `M12.5 17.5Q16 20.7 19.5 17.5`, stroke `#000` 1.6, round caps, no fill. Lowest point 19.1 plus 0.8 stroke = 19.9. |
| 2, flat and unsure | `pd-face-2` | Same two eye circles as Level 1. Mouth: `M12.5 19Q14.2 17.5 16 19T19.5 19`, stroke `#000` 1.6, round caps, no fill (a flat wavy line). |
| 3, mild frown | `pd-face-3` | Eyes: `circle cx=12 cy=13 r=2` and `circle cx=20 cy=13 r=2`, fill `#000`. Flat-ish worried eyebrows: `M9.8 9L13.8 8.3M22.2 9L18.2 8.3`, stroke `#000` 1.5, round caps (inner ends 0.7 higher, a slant of about 10 degrees). Slight frown: `M12.5 19.8Q16 18.2 19.5 19.8`, stroke `#000` 1.6, round caps, no fill (0.8 deep). |
| 4, sad | `pd-face-4` | Eyes, set 0.5 lower than Level 3: `circle cx=12 cy=13.5 r=2` and `circle cx=20 cy=13.5 r=2`, fill `#000`. Strongly slanted worried eyebrows: `M9.6 9.8L13.8 8M22.4 9.8L18.2 8`, stroke `#000` 1.5, round caps (inner ends 1.8 higher, a slant of about 23 degrees). Deeper frown: `M11.8 20.6Q16 16.6 20.2 20.6`, stroke `#000` 1.8, round caps, no fill (2.0 deep). Lowest point 20.6 plus 0.9 stroke = 21.5. |
| Laugh | `pd-face-lf` | Closed arc eyes: `M10 13.5Q12 10 14 13.5M18 13.5Q20 10 22 13.5`, stroke `#000` 1.6, round caps, no fill. Grin: `M11.5 16.5H20.5Q20 21.5 16 21.5Q12 21.5 11.5 16.5z`, fill `#000`. Lowest point y = 21.5. |

The Tear is already gone. No `pd-tear` element, rule or keyframe exists any more, and the Level 4 face has no droopy half-disc eyes. It uses the same round dot eyes as the other faces.

Old paths, for the find-and-replace in `index.html`:

| Id | Old paths replaced |
|---|---|
| `pd-face-0` | both eye circles at `cy=14`, highlights at `cy=13.2`, and `M11 18H21Q20.5 23.5 16 23.5Q11.5 23.5 11 18z` |
| `pd-face-1` | eyes at `cy=14` and `M12.5 19Q16 22.2 19.5 19` |
| `pd-face-2` | eyes at `cy=14` and `M12.5 20.5Q14.2 19 16 20.5T19.5 20.5` |
| `pd-face-3` | eyes at `cy=14.5`, `M9.5 12.2L14.2 10.4M22.5 12.2L17.8 10.4` and `M12.5 21.8Q16 18.6 19.5 21.8` |
| `pd-face-4` | the two half-disc paths `M10 14.2L14 13A2.1 ...` and `M22 14.2L18 13A2.1 ...`, and `M11.5 23Q16 17.6 20.5 23` |
| `pd-face-lf` | `M10 15Q12 11.5 14 15M18 15Q20 11.5 22 15` and `M11.5 18H20.5Q20 23.5 16 23.5Q12 23.5 11.5 18z` |

How Level 3 and Level 4 differ, so they read as two clear steps:

| Feature | Level 3 (75%) | Level 4 (100%) |
|---|---|---|
| Eye center y | 13 | 13.5 |
| Eyebrow outer end | y = 9 | y = 9.8 |
| Eyebrow inner end | y = 8.3 | y = 8 |
| Eyebrow slant | 0.7 over 4 units, about 10 degrees | 1.8 over 4.2 units, about 23 degrees |
| Frown depth | 0.8 | 2.0 |
| Frown width | 7 (x = 12.5 to 19.5) | 8.4 (x = 11.8 to 20.2) |
| Frown stroke | 1.6 | 1.8 |

Checks for the face artwork (all values in ghost units):

- Canopy clearance. The lowest canopy edge is the right tip at y = 5.5, plus 0.75 outline, so 6.25. The highest eyebrow edge is the Level 4 inner end, y = 8 minus 0.75 = 7.25. The canopy lower edge at x = 18.2 is at y = 3.4 to 4.2, so the gap there is at least 3. The outer end of the right Level 4 eyebrow is at (22.4, 9.8), 3 or more units from the right tip. The highest eye edge is y = 10.3 (Level 0), 4 below the canopy. Level 3 and Level 4 are never on screen while the umbrella is open, so these checks also hold with a margin in time.
- Eyebrow to eye. Level 3: at x = 12 the eyebrow center line is at y = 8.6, its lower edge at 9.4, and the eye top at 11, so the gap is 1.6. Level 4: the eyebrow lower edge at x = 12 is 9.5 and the eye top is 11.5, so the gap is 2.0. At the outer end (9.6, 9.8) the distance to the Level 4 eye is 1.7 after both strokes. Both are at least 1.5 (R10.19).
- Mouth floor. Level 0 and Laugh grin end at y = 21.5. Level 4 frown ends at 20.6 plus 0.9. Level 3 frown ends at 19.8 plus 0.8 = 20.6. All stay at or above 21.5 (R10.17). The nearest wave top is y = 24, so at least 2.5 units stay clear of the mouth edge. The 2 unit outline stroke is centered on the body path, so its inner edge at the wave top is y = 23, which still leaves 1.5 units.
- Extents. The leftmost point is the Level 4 left eyebrow at x = 8.85, and the rightmost is x = 23.15. The highest point is y = 7.25 (R10.14).
- Not cluttered at 56 px and 50 px. One unit is 1.75 px (wide) or 1.5625 px (compact). The eyebrows are 4 units (7 px, 6.3 px) long with a 1.5 unit (2.6 px, 2.3 px) stroke, and the gaps to the eyes are at least 1.6 units (2.8 px, 2.5 px). The eyes are 4 units wide. These sizes remain readable at both icon sizes.
- The Level 0 grin (x = 11 to 21, y = 16.5 to 21.5) looks like the Laugh_Face grin, but the Laugh_Face has closed arc eyes and no highlights, so the two stay distinct.

### Static state

The base style gives `pd-mood-0` `opacity: 1` and every other mood element `opacity: 0`. The no-script state, the reduced-motion state and the Game_Open_State therefore show the white ghost with the happiest face (R4.6, R4.7, R5.2, R6.5, R10.15).

### Gate state machine

```mermaid
stateDiagram-v2
  [*] --> Idle: script loads
  Idle --> Running: both signs eligible, set red, add pd-run
  Running --> Idle: any Game_Open_State, remove pd-run
  Idle --> Running: state ends, restart from 0, red
  Running --> Paused: document hidden, add pd-paused
  Paused --> Running: document visible, remove pd-paused
```

A sign is eligible when it is not `hidden`, `disabled` or `aria-disabled="true"`, and `html` has neither `gb-running` nor `pp-open`. The animation runs only while both signs are eligible (R4.5, R4.7). Both animations always restart together (R4.6). Because the shake is part of the same `html.pd-run` animation, it also stops in a Game_Open_State and under reduced motion (R5.1, R5.4).

## Thought_Bubble design

### Choosing the windows

Each line group has its own bubble element, and each bubble is shown only in the cycles that use its group. Happy lines show only in cycles without a Block_Class. Painted lines show only in cycles with a Block_Class. This is the existing alternation of the Umbrella_Schedule, so the bubble choice is keyed on the existing `pd-block-N` classes and needs no extra class.

That choice removes two earlier problems:

- A cycle without a Block_Class never has a Laugh_Window, so a Happy_Window has no laugh to avoid and needs no cap. It can be a full 3.5 s.
- Each window now lies fully inside one cycle. Nothing wraps the loop point, so the text can be written at 0%, while both bubbles are hidden.

Working from the Mood_Face timeline table (see "Which variants need their own face elements" above):

- **Happy_Window, non-block cycle.** The ghost is white (Mood_Level 0) until 7.273%, then crossfades to the small smile (Mood_Level 1) by 12.121% and holds it until 28.485%. A window of 1% to 22% shows only levels 0 and 1. It starts after the loop point, so the ghost is already white and the Level 0 face is fully in.
- **Painted_Window, block cycle.** Every variant reaches 100% at 75.758% and holds it until 93.939%. The last Laugh_Window of any variant (b3) ends at 58.915%. A window of 72% to 93% covers the end of the 100% Coat (70.909% to 75.758%) and the Full_Hold, and ends before the Shake at 93.939%. The bubble finishes its pop in at 73.212%, when the coat is nearly complete.

Both windows are about 3.5 s, including a 0.2 s pop in and a 0.2 s pop out. One percent of the cycle is 0.165 s, so 0.2 s is 1.212%.

| Window | Bubble | Used in | Pop in (start to full) | Hold | Pop out (start to gone) | Length | Mood_Level on the ghost |
|---|---|---|---|---|---|---|---|
| Happy_Window | `.pd-bubble-happy` | cycles without a Block_Class | 1% to 2.212% (0.165 s to 0.365 s) | 2.212% to 20.788% (0.365 s to 3.430 s) | 20.788% to 22% (3.430 s to 3.630 s) | 3.465 s | 0 then 1 |
| Painted_Window | `.pd-bubble-painted` | cycles with a Block_Class | 72% to 73.212% (11.880 s to 12.080 s) | 73.212% to 91.788% (12.080 s to 15.145 s) | 91.788% to 93% (15.145 s to 15.345 s) | 3.465 s | 3 to 4, then 4 |

Neither window touches 0% or 100%. The Happy_Window starts 0.165 s after the loop point and the Painted_Window ends 1.155 s before it.

### Restart-free bubble pattern

The umbrella already uses one element per variant, all running always, with an `!important` opacity rule to hide the inactive ones. The bubble uses the same pattern. Swapping `animation-name` between two keyframe sets on one element restarts that animation a few milliseconds after the true loop point, so the bubble would drift from the shared clock over time. With two elements, each keeps one fixed `animation-name` and starts in the same frame as the other `pd-run` animations.

```css
@keyframes pd-bubble-happy {
  0%, 1%          { opacity: 0; transform: scale(.85) translate(6px, 6px); }
  2.212%, 20.788% { opacity: 1; transform: scale(1) translate(0, 0); }
  22%, 100%       { opacity: 0; transform: scale(.85) translate(6px, 6px); }
}
@keyframes pd-bubble-painted {
  0%, 72%           { opacity: 0; transform: scale(.85) translate(6px, 6px); }
  73.212%, 91.788%  { opacity: 1; transform: scale(1) translate(0, 0); }
  93%, 100%         { opacity: 0; transform: scale(.85) translate(6px, 6px); }
}
```

Both keyframe sets use only `transform` and `opacity` (R11.8). Both are hidden at 0% and 100%, so every loop point looks the same.

The inactive bubble is forced hidden by the cascade, without stopping its animation:

```css
html:is(.pd-block-1, .pd-block-2, .pd-block-3) .pd-bubble-happy,
html:not(.pd-block-1):not(.pd-block-2):not(.pd-block-3) .pd-bubble-painted { opacity: 0 !important; }
```

### Text write timing

Each bubble has its own text span. At the start of every cycle, `paintdrip.js` takes the next line of the matching shuffle-bag for that cycle and writes it with `textContent` into the span of the active bubble only. The active bubble is the Happy_Bubble when the cycle's `SCHEDULE` value is 0 and the Painted_Bubble otherwise. The write runs in the `animationiteration` handler, which fires at the loop point (0%), and also once on start or restart for the first cycle. At 0% both bubbles are hidden: both keyframes are at `opacity: 0` and the inactive bubble is also forced hidden. The Happy_Window starts at 1% and the Painted_Window at 72%, so the text never changes while a bubble is visible (R11.6).

Under reduced motion, in the no-script state and in a Game_Open_State, both bubbles are hidden (R11.14, R11.15). `html.pd-paused` pauses both (R11.16).

## Tri_Ghost design

The panel today (`public/index.html`, section `#ghost-busters`) is `.landing-panel.landing-ghost` with a text `div` and one `svg` of 120 px, viewBox `0 0 32 32`, with the lavender body `#c4b0ff`. The CSS (`public/css/styles.css`) makes `.landing-ghost` a column with `gap: 20px; align-items: flex-start`, and from 560 px a row with `align-items: center; justify-content: space-between`. `.landing-ghost svg` carries the tile styling (`var(--line)` border, `var(--radius)`, `var(--card)`, `var(--shadow-sm)`) and `flex: none`, and `.landing-ghost > * { min-width: 0 }` keeps the text column shrinkable. None of this changes. The user rejected an earlier three-ghost crowd design; the tile keeps exactly one ghost, at the exact size and place of the ghost it replaces.

### Drawing

The SVG keeps `viewBox="0 0 32 32" width="120" height="120" aria-hidden="true" focusable="false"`, so the tile layout, the tile width and the panel row/column behavior at every breakpoint stay exactly as they are today (R13.1, R13.7). The body keeps the exact path of the ghost it replaces: `M16 3C9.9 3 5 7.9 5 14v13l3.7-3 3.6 3 3.7-3 3.7 3 3.6-3 3.7 3V14C27 7.9 22.1 3 16 3z`, spanning y = 3 to 27.

The body is filled with three horizontal bands, each a plain `rect` clipped to the body shape by a shared `clipPath`, so no band paints outside the ghost outline:

- Band_Top: y 3 to 11, fill `#ff6b6b`.
- Band_Middle: y 11 to 19, fill `#b57bff`.
- Band_Bottom: y 19 to 27, fill `#5bc8f5`.

A single black outline (the body path again, `fill="none" stroke="#000" stroke-width="2"`) is drawn after the bands, so the outline sits on top of every band seam and reads as one solid ghost shape. The face (two dot eyes and a smile arc) is drawn after the outline, in black, so it sits above everything.

The whole ghost sits inside an inner `<g class="lg-bob">` wrapper with no `transform` attribute, which the bob animation moves. All ids in this tile are unique to it (`lg-ghost-body`, `lg-ghost-clip`), so none clashes with the `pd-*` ids used by the floating ghost sign.

```html
<svg class="landing-ghost-svg" viewBox="0 0 32 32" width="120" height="120" aria-hidden="true" focusable="false">
  <defs>
    <path id="lg-ghost-body" d="M16 3C9.9 3 5 7.9 5 14v13l3.7-3 3.6 3 3.7-3 3.7 3 3.6-3 3.7 3V14C27 7.9 22.1 3 16 3z"/>
    <clipPath id="lg-ghost-clip">
      <use href="#lg-ghost-body"/>
    </clipPath>
  </defs>
  <g class="lg-bob">
    <g clip-path="url(#lg-ghost-clip)">
      <rect x="4" y="3" width="24" height="8" fill="#ff6b6b"/>
      <rect x="4" y="11" width="24" height="8" fill="#b57bff"/>
      <rect x="4" y="19" width="24" height="8" fill="#5bc8f5"/>
    </g>
    <use href="#lg-ghost-body" fill="none" stroke="#000" stroke-width="2" stroke-linejoin="round"/>
    <circle cx="12" cy="14" r="2" fill="#000"/>
    <circle cx="20" cy="14" r="2" fill="#000"/>
    <path d="M12 18Q16 21.5 20 18" fill="none" stroke="#000" stroke-width="1.8" stroke-linecap="round"/>
  </g>
</svg>
```

Each `rect` is 8 units tall (3 to 11, 11 to 19, 19 to 27) and spans the full body width (x = 4 to 28, wider than the body's 5 to 27 so the clip alone decides the edge; no band leaves a sliver at the body's curved sides). The band seams are left straight: at the 120 px tile size a wavy "drip" edge on an 8-unit-tall band reads as noise rather than a drip, so the design keeps the clean straight line called out as the fallback in the requirement. The smile arc keeps the same shape used elsewhere on the site, ending at about y = 21.2, above the wave tops at y = 24.

### Layout

The tile keeps its current footprint exactly, so no CSS width, height or breakpoint rule changes:

- `.landing-ghost svg` still renders at 120 px with the existing tile styling (border, radius, background, shadow) and `flex: none`.
- The column-to-row switch at 560 px, the 20 px gap and the `min-width: 0` on the text column are all unchanged, because the ghost's footprint is identical to the one it replaces (R13.7).

### Bob

```css
@media (prefers-reduced-motion: no-preference) {
  .lg-bob { animation: lg-bob 3s ease-in-out infinite; }
}
@keyframes lg-bob {
  0%, 100% { transform: translateY(0); }
  50%      { transform: translateY(-2px); }
}
```

- The keyframes use only `transform`. In SVG user space, `2px` equals 2 viewBox units (7.5 px on screen at 120 px).
- The animation exists only under `no-preference`. Under `reduce` the ghost keeps its base position, which is the static state. The global reduced-motion rule near the top of the stylesheet (`animation: none !important`) also covers it.
- `.lg-bob` carries the animated `transform`, and the group has no `transform` attribute of its own, so the CSS transform never has to override or fight an inline one.
- No script is involved, so the Tri_Ghost works with scripts blocked.

## Palette_Turn design

### Markup

The palette SVG keeps one `<svg>`, and the body and the four dots move into a wrapper. The four drop paths stay after it as siblings, so they are drawn above the art and never rotate.

```html
<svg class="pp-sign-icon" viewBox="0 0 32 32" ...>
  <g class="pd-pal">
    <path d="M16 3C8.8 3 ..." fill="#ffd89b" .../>
    <circle cx="9.5" cy="14" r="2.2" fill="#ff6b6b" .../>
    <circle cx="13" cy="8.5" r="2.2" fill="#b57bff" .../>
    <circle cx="19.5" cy="8.5" r="2.2" fill="#7ee081" .../>
    <circle cx="23.5" cy="13" r="2.2" fill="#5bc8f5" .../>
  </g>
  <path class="pd-drop pd-drop-n" .../>
  <path class="pd-drop pd-drop-b1 pd-anim" .../>
  <path class="pd-drop pd-drop-b2 pd-anim" .../>
  <path class="pd-drop pd-drop-b3 pd-anim" .../>
</svg>
```

The path and circle attributes do not change. Only the wrapper is new.

### Rotation center

The palette body path spans x = 3 to 29 and y = 3 to 27, so its visual center is (16, 15). The dots lie inside the body. The wrapper uses `transform-box: view-box` with `transform-origin: 16px 15px`, the same pattern the umbrella already uses, so the center is a fixed point of the 32 unit box instead of a value computed from the group's bounding box.

After a 90 degree turn the body spans x = 4 to 28 and y = 2 to 28 (26 by 24 becomes 24 by 26). With the 1 unit outline that stays inside the 32 unit icon box, and `.pp-sign svg` already has `overflow: visible`. The lowest edge moves from y = 27 to y = 28, which is 1 unit (1.5 px) lower, and the icon gap stays at least 11 px.

### CSS

```css
.pd-pal {
  transform-box: view-box;
  transform-origin: 16px 15px;
  transform: rotate(var(--pd-turn, 0deg));
}
html.pd-run .pd-pal { transition: transform .6s cubic-bezier(.4, 0, .2, 1); }
@media (prefers-reduced-motion: reduce) {
  .pd-pal, html.pd-run .pd-pal { transform: none; transition: none; }
}
```

- `--pd-turn` is set on `<html>` and inherited. When it is missing (no script, script failed), `var(--pd-turn, 0deg)` gives `rotate(0deg)`, so the palette is static.
- The transition is declared only under `html.pd-run`. When the script removes `pd-run` and changes `--pd-turn` in the same step, the new value applies at once with no transition (see "Reset").
- The easing curve starts and ends gently, so the turn reads as a smooth settle. At half time (0.3 s) the palette has turned about half way, and at 0.45 s about 90 percent.
- The button keeps its hover `transform: scale(1.1)` and its focus outline, because the rotation is on an inner SVG group.
- Only `transform` changes, so the turn needs no layout work.

### Direction is always clockwise

CSS transitions interpolate the angle between the old and the new `rotate()` value. The script only ever writes a larger angle (90deg, 180deg, 270deg, 360deg, 450deg and so on), so the interpolation always runs in the positive direction, which is clockwise in SVG. After 360deg the value keeps growing (450deg is 360deg plus 90deg), so the palette does not go back. A modulo would write 90deg after 270deg and 0deg after 360deg and turn the palette 270 degrees back, so the script never takes a modulo during a run.

### Timing and the drop

The color changes in the `animationiteration` handler at the loop point. Then the ghost is white, no drop is visible and the face is Level 0, so the turn starts when nothing else moves. Three times matter:

| Moment | Time | Source |
|---|---|---|
| Loop point (animationiteration fires) | 0 s | End of the 16.5 s iteration |
| Style change applied | about 0.02 to 0.03 s | The event handler runs in the next frame, and the style updates in the frame after it |
| Turn finished | about 0.62 to 0.63 s | 0.6 s transition from the style change |
| First drop visible | 0.66 s | `4%` of 16.5 s |

The old drop keyframes show the first drop at 0.01% (0.0017 s), with an ease-in fall of 1.2 s. Moving only 28% of the way in the first 0.6 s (cubic-bezier(.5,0,1,1) at half time), the drop would stay close to the palette for the whole turn, and because the art turns under it the drop would look as if it leaves a moving palette. Four options were compared:

| Option | Result | Verdict |
|---|---|---|
| A. Leave the drop timing, only keep the drop outside the group | The drop falls straight, but it appears at the start of the turn and slides off a moving palette for 0.6 s | Rejected |
| B. Start the turn earlier, before the loop point | The color change event is the trigger (the script cannot know the time before the loop), and a turn at the end of the Shake would show a turning palette before the color changes | Rejected |
| C. Shift the whole timeline by 0.66 s | Moves every landing, Coat, Mood_Face, Umbrella and bubble window, and makes the Cycle 17.16 s | Rejected |
| D. Hold the first drop hidden until the turn is over and fall for the remaining time | Only drop 1 changes. Landing at 7.273% is unchanged, so all other tables stay valid | Chosen |

Option D changes all four drop keyframes, `pd-drop`, `pd-drop-b1`, `pd-drop-b2` and `pd-drop-b3` (drop 1 of the normal and of every variant cycle), like this:

```css
/* before */
0%    { opacity: 0; transform: translateY(0); }
0.01% { opacity: 1; transform: translateY(0); animation-timing-function: cubic-bezier(.5, 0, 1, 1); }
/* after */
0%, 4%  { opacity: 0; transform: translateY(0); }
4.01%   { opacity: 1; transform: translateY(0); animation-timing-function: cubic-bezier(.5, 0, 1, 1); }
```

The line for 7.273% (and for b1, the stop at `calc(var(--pd-travel) - var(--pd-up))`) stays. The first drop therefore falls for 7.273% - 4.01% = 3.263% of 16.5 s, which is 0.54 s instead of 1.2 s, with the same ease-in curve. The other three drops keep the full 1.2 s fall. The shorter first fall is the cost of the wait. It is a fall of about 0.5 s over a distance of 12.7 units (19 px), which reads as a quick drop. Drops 2, 3 and 4 do not change.

Margin: the turn is done at about 0.63 s at worst and the drop shows at 0.66 s, so the drop appears about 0.03 s after the palette settles. The ease ends flat, so even the last 0.05 s of the turn moves the art by under 1 degree, which is not visible.

Other timeline checks:

- The first Umbrella opening starts at 4.848% (0.8 s), after the drop has appeared at 0.66 s. For `pd-block-1` the splash on the canopy is at 7.273% as before.
- The color of the drop (`--pd-color`) changes in the same handler, while the drop is hidden, so a drop never shows two colors.
- The first Cycle after a start or restart has no turn (the counter was reset), and the drop still appears at 0.66 s. This keeps every Cycle identical, which is what the user sees.
- The Happy_Window starts at 1% (0.165 s) while the palette is turning. This does not matter, because the bubble is next to the ghost and does not overlap the palette, and the text is written at the loop point as before.
- Paint drop 1 of each Cycle starts at the same place in every Cycle, because the drop paths do not rotate.
- A drop emerges from `(17, 24)` of the palette box. After a quarter turn that point lies over the body of the turned palette instead of its notch, so the drop is drawn over the body for its first units and then leaves the lower edge. The drops are drawn after the art, so they stay visible, and they all start from the same place in the same way. This is checked in the manual QA at all four orientations.

### Script changes

```js
var turns = 0;
function turn() {
  root.style.setProperty('--pd-turn', turns * 90 + 'deg');
}
```

- In the `animationiteration` handler, after `idx` advances: `turns++; turn();` next to `paint()`.
- In `sync()`, after `root.classList.remove('pd-run')` and `idx = 0; paint();`: `turns = Math.ceil(turns / 4) * 4; turn();`.
- The handler already exists, so the turn costs about 150 bytes. The script stays at about 2.5 KB minified, under 3 KB.
- The script writes `--pd-turn` only on `<html>`, like `--pd-color`. No network call, no other write.
- While `pd-paused` is set the timeline is frozen, so `animationiteration` does not fire and no turn starts (R14.12). A turn that already runs when the tab hides finishes by itself, because a CSS transition is not an animation of the `animation-play-state` family.

### Reset on restart

`sync()` runs on every start or stop (a game opens or closes, or a sign becomes hidden or disabled). It removes `pd-run`, resets the color to red and the schedule, and in this update also rounds the counter up to a multiple of 4:

| Counter before | Counter after | Palette position |
|---|---|---|
| 0 | 0 | Base, no change |
| 1, 2, 3 | 4 | Jumps to the base position (90, 180 or 270 degrees to 360 degrees, which looks like 0 degrees) |
| 5 | 8 | Same, 450 degrees to 720 degrees |

- The value still never decreases, so even a browser that would animate the change never spins backward. A modulo would write a lower angle and, if a transition ran, turn the palette backward through a large angle.
- No transition runs at that moment, because the transition rule only exists under `html.pd-run` and `sync()` has just removed that class. The change applies in the same style recalculation as the removal, with the transition property already `none`. On a start, `sync()` forces a reflow (`void root.offsetWidth`) before it adds `pd-run` again, so the reset is committed before the transition is turned on.
- In the usual case the palette is hidden (`display: none` while a game is open), so nobody sees the snap. If the palette stays visible while the ghost sign is disabled, the art jumps to the base position in one frame, which shows no rotation. This case is rare and acceptable, and the QA covers it.
- Because the new Cycle begins with red, which is the dot that sits at the base position, color and orientation agree again after a restart.

### Reduced motion and static state

- Under `prefers-reduced-motion: reduce` the CSS forces `transform: none` on `.pd-pal`, so the palette stays in its base position even if `--pd-turn` has a value (for example when the user switches the preference during a run).
- The existing global rule `animation: none !important` stops the Cycle, so no `animationiteration` fires and the counter does not grow.
- With scripts blocked `--pd-turn` is missing and the palette stays at 0 degrees.

## Components and Interfaces

The coat rect, the umbrella groups, the mood and laugh groups, the drop and coat variants, the color rotation, the schedule and the bubble animation are already built. This update changes the parts listed below and nothing else.

### 1. Markup (`public/index.html`)

**Face and laugh defs.** Replace the content of `pd-face-0` to `pd-face-4` and `pd-face-lf` with the paths in "Face artwork". The wrapper `<g id="...">` elements, the `<use>` placements and the draw order stay as they are. The resulting defs:

```html
<g id="pd-face-0">
  <circle cx="12" cy="12.5" r="2.2" fill="#000"/>
  <circle cx="20" cy="12.5" r="2.2" fill="#000"/>
  <circle cx="12.8" cy="11.7" r=".7" fill="#fff"/>
  <circle cx="20.8" cy="11.7" r=".7" fill="#fff"/>
  <path d="M11 16.5H21Q20.5 21.5 16 21.5Q11.5 21.5 11 16.5z" fill="#000"/>
</g>
<g id="pd-face-1">
  <circle cx="12" cy="12.5" r="2" fill="#000"/>
  <circle cx="20" cy="12.5" r="2" fill="#000"/>
  <path d="M12.5 17.5Q16 20.7 19.5 17.5" fill="none" stroke="#000" stroke-width="1.6" stroke-linecap="round"/>
</g>
<g id="pd-face-2">
  <circle cx="12" cy="12.5" r="2" fill="#000"/>
  <circle cx="20" cy="12.5" r="2" fill="#000"/>
  <path d="M12.5 19Q14.2 17.5 16 19T19.5 19" fill="none" stroke="#000" stroke-width="1.6" stroke-linecap="round"/>
</g>
<g id="pd-face-3">
  <circle cx="12" cy="13" r="2" fill="#000"/>
  <circle cx="20" cy="13" r="2" fill="#000"/>
  <path d="M9.8 9L13.8 8.3M22.2 9L18.2 8.3" fill="none" stroke="#000" stroke-width="1.5" stroke-linecap="round"/>
  <path d="M12.5 19.8Q16 18.2 19.5 19.8" fill="none" stroke="#000" stroke-width="1.6" stroke-linecap="round"/>
</g>
<g id="pd-face-4">
  <circle cx="12" cy="13.5" r="2" fill="#000"/>
  <circle cx="20" cy="13.5" r="2" fill="#000"/>
  <path d="M9.6 9.8L13.8 8M22.4 9.8L18.2 8" fill="none" stroke="#000" stroke-width="1.5" stroke-linecap="round"/>
  <path d="M11.8 20.6Q16 16.6 20.2 20.6" fill="none" stroke="#000" stroke-width="1.8" stroke-linecap="round"/>
</g>
<g id="pd-face-lf">
  <path d="M10 13.5Q12 10 14 13.5M18 13.5Q20 10 22 13.5" fill="none" stroke="#000" stroke-width="1.6" stroke-linecap="round"/>
  <path d="M11.5 16.5H20.5Q20 21.5 16 21.5Q12 21.5 11.5 16.5z" fill="#000"/>
</g>
```

**Bubbles without dots.** Delete the three `<span class="pd-bubble-dot ...">` lines from each bubble. Each bubble keeps its `id`, classes, `aria-hidden="true"` and its single text span:

```html
<div id="pd-bubble-happy" class="pd-bubble pd-bubble-happy" aria-hidden="true">
  <span class="pd-bubble-text"></span>
</div>
<div id="pd-bubble-painted" class="pd-bubble pd-bubble-painted" aria-hidden="true">
  <span class="pd-bubble-text"></span>
</div>
```

**Version bumps.** In `public/index.html`: `styles.css?v=14.2` becomes `14.3`, and `paintdrip.js?v=1.3` becomes `1.4` (R8.1, R8.2).

The ghost `<svg>` element keeps `viewBox="0 0 32 32"`. Its `width="28" height="28"` attributes are overridden by CSS, as for the palette. No other markup changes.

### 2. Styles (`public/css/styles.css`)

**Icon sizes and the palette offset.** The ghost icon rule is split from the palette icon rule.

| Rule | Before | After |
|---|---|---|
| `.ghost-sign svg, .pp-sign svg` ("Floating game signs") | `width: 48px; height: 48px;` | `.ghost-sign svg { width: 56px; height: 56px; }` and `.pp-sign svg { width: 48px; height: 48px; }` |
| Compact override of the same rule | `.ghost-sign svg, .pp-sign svg { width: 44px; height: 44px; }` | `.ghost-sign svg { width: 50px; height: 50px; }` and `.pp-sign svg { width: 44px; height: 44px; }` |
| `.pp-sign` base `bottom` | `76px` | `84px` |
| `.pp-sign` compact `bottom` in the first media block | `calc(max(8px, env(safe-area-inset-bottom)) + 56px)` | `calc(max(8px, env(safe-area-inset-bottom)) + 62px)` |
| `.pp-sign` compact `bottom` in the "Floating game signs" media block | `calc(max(8px, env(safe-area-inset-bottom)) + 56px)` | `calc(max(8px, env(safe-area-inset-bottom)) + 62px)` |

The older `.ghost-sign svg { width: 24px; ... }` and `28px` rules are overridden by the later rules and stay as they are. The ghost `right` and `bottom` rules are not touched.

**Travel variables.** In the paint-drip static block, change `.pp-sign { --pd-travel: 12.2px; }` to `.pp-sign { --pd-travel: 12.7px; --pd-up: 7.2px; }`, and change `@media (max-width: 600px) { .pp-sign { --pd-travel: 12.9px; } }` to `@media (max-width: 600px) { .pp-sign { --pd-travel: 13.3px; --pd-up: 7.4px; } }`. In `pd-drop-b1`, `pd-drop-b2` and `pd-drop-b3`, replace each of the six occurrences of `calc(var(--pd-travel) - 8px)` with `calc(var(--pd-travel) - var(--pd-up))`.

**Bubble rules.** Remove `.pd-bubble-dot` and the three numbered dot rules. Change `.pd-bubble` and its compact override as follows. The border, shadow, font, colors, z-index, opacity and transform stay.

```css
.pd-bubble {
  position: fixed;
  right: calc(16px + 56px + 14px);   /* ghost right offset + ghost width + 14px gap = 86px */
  bottom: 20px;                      /* ghost bottom 16px + 4px, so two lines sit level with the 56px ghost */
  max-width: 160px;
  /* ... unchanged ... */
}
@media (max-width: 600px) {
  .pd-bubble {
    right: calc(max(8px, env(safe-area-inset-right)) + 50px + 12px);
    bottom: calc(max(8px, env(safe-area-inset-bottom)) + 4px);
    max-width: min(130px, calc(100vw - 90px));
  }
}
```

Notes:

- Wide: the ghost occupies 16 to 72 px from the right edge. The bubble's right edge is 86 px from the right, so the gap to the ghost is 14 px. The palette is narrower than the ghost, so the gap to the palette is larger. Vertically the ghost spans 16 to 72 px from the bottom, and a two-line bubble (about 51 px tall) spans 20 to 71 px, which is level with the ghost.
- Compact: the ghost occupies base to base + 50 px. The bubble sits 12 px left of it and 4 px above the base. `100vw - 90px` keeps the bubble inside the viewport next to the 8 px safe margin.
- The bubble has no trailing circles, so nothing extends beyond its box and the only overlap risk is the box itself. The `max-width` values are 160 px and 130 px, which gives 136 px and 106 px of text width after the 10 px side padding and 2 px border. The longest line has 32 characters, so most lines wrap to two lines on wide screens and two or three on compact ones.
- The rules that hide the inactive bubble, the `animation-name` rules, the pause rule and the reduced-motion rule do not change (R11.9, R11.10, R11.15).

### 3. Script (`public/js/paintdrip.js`)

The gate, the color rotation, the schedule and the `MutationObserver` wiring stay. The `HAPPY`, `PAINTED`, `lastHappy`, `lastPainted` and `pick()` code is replaced by the lines and the shuffle-bag below. `say(b)` keeps its name and its call sites (`animationiteration` handler and `sync()`).

```js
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
  var b = bags[k], i, j, t;
  if (!b.length) {
    b = bags[k] = lines.slice();
    for (i = b.length - 1; i > 0; i--) {
      j = Math.floor(Math.random() * (i + 1));
      t = b[i]; b[i] = b[j]; b[j] = t;
    }
    if (b[b.length - 1] === lastLine[k]) {
      t = b[0]; b[0] = b[b.length - 1]; b[b.length - 1] = t;
    }
  }
  lastLine[k] = b.pop();
  return lastLine[k];
}
function say(b) {
  var k = b ? 1 : 0;
  var el = k ? paintedText : happyText;
  var line = next(k ? PAINTED : HAPPY, k);
  if (el) el.textContent = line;
}
```

How the bag works:

- The bag is read from the end with `pop()`. When it is empty, it is refilled with a copy of the group (`lines.slice()`) and shuffled with Fisher-Yates.
- After a refill, the line that `pop()` will return first is the last array element. If it equals the last line taken from this group, it is swapped with the first element. Every line of a group is unique and each group has at least two lines, so the swap always gives a different line (R11.21).
- One bag per group (index 0 happy, 1 painted). `lastLine[k]` and the bags persist across cycles and restarts, so no-immediate-repeat holds across refills and restarts too.
- Every line of a group is shown once, in random order, before any repeats: six cycles without a Block_Class show all six happy lines, and five cycles with a Block_Class show all five painted lines (R11.5).
- `Math.random` is the only dependency, and the text is written with `textContent` (R11.6). The lengths are 31, 30, 27, 30, 24, 30 for the happy lines and 14, 32, 31, 26, 26 for the painted lines, all at most 32 (R11.22).

Size. The eleven strings are about 300 bytes, the bag code about 400 bytes, and the rest of the script (gate, colors, schedule) about 1.5 KB. The minified total is about 2.3 KB, under the 3 KB limit (R6.4). The test minifies by removing comments and collapsing whitespace, then checks `strlen`.

Contract: the script writes `pd-run`, `pd-paused`, `pd-block-1` to `pd-block-3`, the custom properties `--pd-color` and `--pd-turn` on `<html>`, and the `textContent` of the two `.pd-bubble-text` spans (R6.6). No network call, no other DOM write. The `--pd-turn` part comes from the Palette_Turn update (part 6 below).

### 4. Landing Tri_Ghost (`public/index.html`, `public/css/styles.css`)

**Markup.** In `#ghost-busters`, inside `.landing-panel.landing-ghost`, replace the whole old `<svg viewBox="0 0 32 32" width="120" height="120" ...>` element (the lavender body path, two circles and the ellipse) with the Tri_Ghost markup in "Tri_Ghost design" (same `viewBox`, `width` and `height`, same body path, a `clipPath` of three bands, the black outline, and the face). The text `div`, its two paragraphs and the `<button class="landing-cta landing-cta-ghost" data-gb-launch>` stay exactly as they are.

**CSS.** Add the `@media (prefers-reduced-motion: no-preference)` block with `.lg-bob` and the `lg-bob` keyframes next to the other landing rules. Do not edit the existing `.landing-ghost` rules, the 560 px media rule or the tile styling, because the Tri_Ghost keeps the same 120 px footprint.

### 5. Palette wrapper, turn CSS and drop wait (`public/index.html`, `public/css/styles.css`)

**Markup.** In `#pp-sign`, wrap the palette body `path` and the four `circle` elements in `<g class="pd-pal">...</g>`, directly after the opening `<svg>` tag. Leave the four drop paths after the wrapper, with their classes and attributes unchanged.

**CSS.** In the "Paint drip: static state" block, add the `.pd-pal` rule. After the `html.pd-run .pd-drop, ...` timeline rules, add `html.pd-run .pd-pal { transition: ... }`. In the reduced-motion block at the end of the paint-drip rules, add the `.pd-pal` override. In `@keyframes pd-drop`, `pd-drop-b1`, `pd-drop-b2` and `pd-drop-b3`, replace the first two lines (`0%` and `0.01%`) with the `0%, 4%` and `4.01%` lines in "Palette_Turn design". Change no other keyframe line.

### 6. Script (`public/js/paintdrip.js`)

Add `var turns = 0;` and the `turn()` function after `paint()`. Call `turns++; turn();` in the `animationiteration` handler after `paint()`, and `turns = Math.ceil(turns / 4) * 4; turn();` in `sync()` after `paint()`. Update the header comment to this contract: "Writes only pd-run, pd-paused, pd-block-N, --pd-color and --pd-turn on `<html>`, and the bubble text spans' textContent. No network calls."

### 7. Version bumps (`public/index.html`)

`css/styles.css?v=14.4` becomes `14.5`. `js/paintdrip.js` stays at `1.5`, since this update changes no script. No other file reference changes (R8.1, R8.2).

## Data Models

No database, API or storage changes. The state is a handful of classes and one custom property on `<html>`, one text node, plus the constants below.

| Constant | Value | Where |
|---|---|---|
| Cycle length | 16.5 s | `animation-duration` in CSS |
| Drop, coat, pause, full hold, shake | 1.2 s, 0.8 s, 1.5 s, 3.0 s, 1.0 s | keyframe percentages |
| Paint colors, in order | `#ff6b6b`, `#b57bff`, `#7ee081`, `#5bc8f5` | `COLORS` in `paintdrip.js` |
| Coat scales | 0.25, 0.5, 0.75, 1 | `pd-coat` keyframes |
| Icon sizes | Ghost 56 px (50 px compact), palette 48 px (44 px compact) | `.ghost-sign svg`, `.pp-sign svg` |
| Palette sign bottom | 84 px, and `max(8px, safe-area) + 62px` on compact | `.pp-sign` |
| Drop travel | 12.7 px (wider than 600 px), 13.3 px (600 px or narrower) | `--pd-travel` |
| Shake peak | 6 deg, 1.5 px | `pd-shake` keyframes |
| Blocked-drop rise | `--pd-up`: 7.2 px wide, 7.4 px compact, so the drop stops at `calc(var(--pd-travel) - var(--pd-up))` (5.5 px wide, 5.9 px compact) | `pd-drop-b1` to `pd-drop-b3` |
| Face extents | x 8.85 to 23.15, y 7.25 to 21.5, every mouth ends at or above y = 21.5 | `pd-face-*` defs |
| Level 3 and 4 faces | Eyes y 13 and 13.5, brow slant 10 and 23 degrees, frown depth 0.8 and 2.0 | `pd-face-3`, `pd-face-4` |
| Umbrella tilt, hand nub | 18 deg clockwise about (4.5, 18) | `pd-umb-art` group |
| Umbrella panel colors | `#ff9f43`, `#fff3d6` | `pd-umb-art` paths |
| Mood levels and coat heights | 0 to 4 for 0%, 25%, 50%, 75%, 100% | `pd-mood-*` keyframes |
| Mood crossfade windows | coat steps (4.848%) and the shake (6.061%) | `pd-mood-*` keyframes |
| Umbrella_Schedule | `[0, 1, 0, 2, 0, 3]`, 6-cycle repeating period | `SCHEDULE` in `paintdrip.js` |
| Happy_Lines | "Click me to play Ghost Busters!", "I love my ghostly white color!", "Stop gazing, go read the explainers!", "Search first. It's free!", "Aiming at that $30k grand prize" | `HAPPY` in `paintdrip.js` |
| Painted_Lines | "I hate colors!", "Someone fix the palette, please!", "Watch an explainer while I dry.", "Bust me out of this paint!", "Pixels did this. Not cool." | `PAINTED` in `paintdrip.js` |
| Line choice | One shuffle-bag per group, refilled and reshuffled when empty, first line of a refill never equals the last line taken | `bags`, `lastLine`, `next()` in `paintdrip.js` |
| Bubble box | `max-width` 160 px wide and 130 px compact, `right` 86 px wide and `safe + 62px` compact, `bottom` 20 px wide and `safe + 4px` compact, no dots | `.pd-bubble` |
| Happy_Window | 1% to 22% (0.165 s to 3.630 s, about 3.5 s), 0.2 s pop in and out, only in cycles without a Block_Class | `pd-bubble-happy` keyframes, `.pd-bubble-happy` |
| Painted_Window | 72% to 93% (11.880 s to 15.345 s, about 3.5 s), 0.2 s pop in and out, only in cycles with a Block_Class | `pd-bubble-painted` keyframes, `.pd-bubble-painted` |
| Bubble pop in and out | 1.212% (0.2 s) at each end of a window | `pd-bubble-happy`, `pd-bubble-painted` keyframes |
| Tri_Ghost drawing | viewBox 32 by 32, shown at 120 by 120 px, same body path and size as the ghost it replaces | `lg-ghost-body`, `lg-ghost-clip` |
| Tri_Ghost bands | Band_Top `#ff6b6b` (y 3-11), Band_Middle `#b57bff` (y 11-19), Band_Bottom `#5bc8f5` (y 19-27), clipped to the body | three `rect` elements under `clip-path="url(#lg-ghost-clip)"` |
| Tri_Ghost bob | 2 units up, 3 s ease-in-out, only under `no-preference` | `.lg-bob`, `lg-bob` keyframes |
| Palette_Turn | 90 degrees clockwise per color change, 0.6 s, ease `cubic-bezier(.4, 0, .2, 1)`, center (16, 15) | `.pd-pal`, `--pd-turn` |
| Turn_Counter | Integer in `paintdrip.js`, `--pd-turn` is the counter times 90deg, rounded up to a multiple of 4 on stop or restart | `turns`, `turn()` |
| First drop wait | Hidden until 4% (0.66 s), falls 0.54 s to land at 7.273% | `pd-drop`, `pd-drop-b1`, `pd-drop-b2`, `pd-drop-b3` keyframes |

## Error Handling

| Situation | Behavior |
|---|---|
| `paintdrip.js` fails to load or throws | `pd-run` is never set (or is removed). Static white ghost, palette without a drop, no shake, no bubble, both buttons clickable (R6.5, R11.9). |
| JavaScript disabled | Same static state. |
| `prefers-reduced-motion: reduce` | `animation: none` on drop, coat, ghost svg and bubble. The ghost stays white with no drop, shake or bubble (R5.1, R5.2, R11.10). Changing the setting takes effect live (R5.3). |
| `.pd-coat` missing from the page | The gate still runs. The color never advances and stays red. The schedule and the bubble still advance, because `block()` and `say()` are called from the same handler as `paint()`; if the handler itself never fires, all three stay at their cycle-1 state. |
| Browser without `clipPath` on `use` | Not expected on supported browsers. Ghost stays white because the coat starts at `scaleY(0)`. |
| Tab hidden | `pd-paused` freezes the timeline, umbrella, faces and bubble together. It resumes at the same step when visible (R11.11). |
| No Block_Class (an unblocked cycle in the schedule) | Inactive-variant rules keep umbrellas, Laugh_Faces and the variant-only mood faces at `opacity: 0`. The normal mood faces follow the coat height. |
| Block_Class set while the animation is idle | `sync()` clears every block class on each start and stop, and the base styles hide the umbrella anyway. |
| Block_Class present under reduced motion | The rules that hide the normal mood faces sit in a `no-preference` media query, so `pd-mood-0` stays visible and the ghost keeps its happy face (R5.5). |
| Browser without `<use>` of `<g>` in `<defs>` | Not expected on supported browsers. The faces and umbrella would not show, and the white ghost would have no face. Check this in the browser QA. |
| Browser without `:is()` or `:not()` selector lists | Not expected on supported browsers. The normal coat and drop would then stay visible together with the variants during a block, so check this in QA. |
| Game starts or ends | The observer removes or restarts `pd-run`, so the ghost is white, the color is red, the schedule resets to position 0 and the bubble starts hidden whenever a Game_Open_State begins or ends (R9.1, R11.9). |
| `paintdrip.js` fails after the palette has turned | `pd-run` is removed in the `catch`, so the transition rule is gone. The palette keeps the last `--pd-turn` value until reload, which is a valid palette position. Nothing else moves. |
| `.pd-pal` missing from the page | The `--pd-turn` writes have no effect. The Cycle, drops and coats run as before, and the first drop still waits 0.66 s. |
| `transform-box: view-box` not supported | Not expected on supported browsers. The group would rotate about the SVG origin, so the QA checks Safari, Chrome and Firefox. |
| Tri_Ghost `<use>` or `clipPath` not supported | Not expected on supported browsers. The page already relies on `<use href>` and `clipPath` for the ghost faces and coats. |
| A `.pd-bubble-text` span missing from the page | `say()` skips that write; the bubble itself still pops by its CSS keyframes, but stays empty. Not expected once the markup task is complete. |

## Testing Strategy

Property-based testing does not apply. The feature is SVG and CSS presentation plus a small DOM-observing script with no data transformation, so there is no input space where "for all inputs" statements add value over a few examples. The Correctness Properties section and the prework step are therefore omitted. Testing uses example-based checks and manual QA.

### Automated example checks (`tests/PaintDripAssetsTest.php`, PHPUnit, reads files only)

This file already exists and already covers the umbrella artwork, the mood faces, the coat/drop variants and the base paint-drip rules. This update adds and changes the following checks only:

- `index.html` has no `pd-tear` element anywhere in the ghost SVG (R2.7 no longer applies to a tear; the tear is removed outright).
- `index.html` defines `#pd-bubble-happy` and `#pd-bubble-painted` once each, as siblings of `#ghost-sign` and `#pp-sign`, both with `aria-hidden="true"`, each with one child `.pd-bubble-text` with no starting text content, no `pd-bubble-dot` element, and no `id="pd-bubble"` element (R11.1, R11.6, R11.13, R11.18).
- `styles.css` has no `.pd-tear` selector and no `@keyframes pd-tear` (tear removal, complete).
- `styles.css` defines `.pd-bubble` with `pointer-events: none`, `position: fixed`, a `border` referencing `var(--ink)`, a `box-shadow` referencing `var(--shadow-sm)`, and `max-width: 160px`, plus a `@media (max-width: 600px)` override with `max-width: min(130px, ...)`, no `.pd-bubble-dot` selector anywhere, and `right` values `calc(16px + 56px + 14px)` wide and `calc(max(8px, env(safe-area-inset-right)) + 50px + 12px)` compact (R11.1, R11.13, R11.17, R11.18, R11.19, R11.23).
- `styles.css` sets `.ghost-sign svg` to 56px and 50px (compact) and `.pp-sign svg` to 48px and 44px (compact), sets `.pp-sign` `bottom` to `84px` and to `+ 62px` in both compact rules, sets `--pd-travel` to `12.7px` and `13.3px`, sets `--pd-up` to `7.2px` and `7.4px`, and has no remaining `- 8px` in the `pd-drop-b*` keyframes (R12.1 to R12.5).
- `styles.css` defines `@keyframes pd-bubble-happy` and `@keyframes pd-bubble-painted`, both using only `transform` and `opacity` (R11.8). The percentages of the happy keyframes stay between 1% and 22% and those of the painted keyframes between 72% and 93%, with `opacity: 0` at 0% and 100% (R11.11, R11.12). The file sets `animation-name` for each bubble only under `html.pd-run .pd-bubble-happy` and `html.pd-run .pd-bubble-painted`, has no `pd-say-painted` selector, has the `!important` hide rules for the inactive bubble, and the reduced-motion block forces `.pd-bubble` to `animation: none; opacity: 0;` (R11.9, R11.10, R11.15).
- `paintdrip.js` contains no `Math.random() < 1 / 3` (the old umbrella chance) and defines a `SCHEDULE` array with exactly the six values `0, 1, 0, 2, 0, 3` in order (R9.1 to R9.5).
- `index.html` face defs: each `pd-face-*` and `pd-face-lf` contains the exact paths of the "Face artwork" section, no mouth path reaches below y = 21.5 (parse the mouth `d` values), and `pd-face-4` has no `A2.1` arc path (R10.5, R10.6, R10.17 to R10.19).
- `paintdrip.js` contains the six Happy_Lines and five Painted_Lines exactly as listed in the glossary, each at most 32 characters, a `bags` array and a `lastLine` array, no `pick(` function, and contains `textContent` (never `innerHTML`) (R11.5, R11.21, R11.22, R11.6).
- `paintdrip.js` is at most 3 KB minified, contains no `fetch`, `XMLHttpRequest` or `api/` string, lists the four paint colors in order, and still contains `animationiteration` and the string `pd-block-` (R3.5, R3.6, R6.2, R6.4).
- `index.html` references `styles.css?v=14.3` and `paintdrip.js?v=1.4` (R8.1, R8.2).
- Optional: run the schedule logic in a small Node script that replays `SCHEDULE` for 12 simulated cycles (two full periods) and asserts the Block_Class sequence is `none, 1, none, 2, none, 3, none, 1, none, 2, none, 3`, and that it resets to `none` after a simulated restart (R9.1 to R9.5).
- Optional: run `say()` and `next()` in a small Node script with a stubbed `Math.random` and a fake DOM. Check that `say(0)` writes only the Happy_Bubble span from `HAPPY`, `say(1)` writes only the Painted_Bubble span from `PAINTED`, that 6 happy calls show all 6 happy lines once, that 5 painted calls show all 5 painted lines once, and that over 200 calls (refills included) the same line never appears twice in a row (R11.5, R11.21).

### Manual QA (record in `devlogs/game-icon-paint-drip-manual-qa.md`)

Items 1 to 10, 12 to 15 and 19 to 20 of the previous manual QA pass (timing, drop landing, no bobbing, click/keyboard, game open/close, generation-disabled restart, tab visibility, reduced motion, browser matrix, script-blocked fallback, loop-point smoothness, 390px umbrella fit, tab-switch during a laugh, block-class invariants, umbrella artwork readability, static-state checks) still apply unchanged and are not repeated here. This pass adds and replaces the schedule- and mood-specific items:

1. Watch 6 consecutive cycles from a fresh page load. Confirm the exact sequence: no umbrella, umbrella on drop 1, no umbrella, umbrella on drop 2, no umbrella, umbrella on drop 3. Reload and confirm the sequence starts over from "no umbrella" every time.
2. Watch a further 6 cycles (cycles 7 to 12 of the same run) and confirm the sequence repeats identically: no umbrella, drop 1, no umbrella, drop 2, no umbrella, drop 3.
3. Mood check in an unblocked cycle: the face is happiest while white, a small smile after drop 1, a flat wavy mouth after drop 2, a mild frown with flat-ish worried eyebrows after drop 3, and a sad, still face with strongly slanted eyebrows, round dot eyes and a deeper frown after drop 4, with no tear or drip motion. Zoom in on the Level 3 and Level 4 faces at 56 px and 50 px: they must read as two clear steps and neither may look cluttered. Each change blends over the coat step and never shows a hard jump.
4. Mood check in a blocked cycle for each of `pd-block-1`, `pd-block-2` and `pd-block-3`: the laugh face replaces the mood face for the laugh window, the mood face then returns at the old level, and the next coat step jumps two levels (for `pd-block-1` from level 0 to 2, for `pd-block-2` from level 1 to 3, for `pd-block-3` from level 2 to 4).
5. Shake check: the sad face blends back to the happiest face during the shake with no tear or drip visible at any point, and the loop point shows the happiest face with no visible jump.
6. Watch the Thought_Bubble across one 6-cycle schedule period. Confirm the bubble pops in once per cycle with one line of text, in the cycles without an umbrella (1, 3, 5) as a Happy_Lines line about 0.2 s to 3.6 s after the loop point while the ghost is white and then has the small smile, and in the cycles with an umbrella (2, 4, 6) as a Painted_Lines line from about 11.9 s to 15.3 s while the ghost is fully painted, ending before the shake. Confirm the line always matches the face.
7. Watch 12 happy windows and 10 painted windows. Confirm every line of a group appears once before any line of that group repeats, and that no line shows twice in a row, including where the bag refills.
8. Watch for 10 minutes. Confirm the bubble keeps the same timing against the paint every cycle, with no drift. Confirm the text never changes while a bubble is visible, including across the loop point.
9. Confirm the bubble pops in and out using only a small scale and fade, with no layout shift, no overlap with either Game_Icon at 1280px and at 390px width, and no part of the bubble leaving the viewport at 390px.
10. Confirm both bubbles are hidden while a game is open, while `paintdrip.js` is blocked in dev tools, and while reduced motion is on. Switch tabs during a bubble pop and back; both bubbles must resume at the same step together with the rest of the animation.
11. Confirm the bubble never intercepts a click or tap meant for either Game_Icon.
12. Mouth room check at 56 px and 50 px: every face, and the laugh face, leaves a visible gap between the mouth and the wavy bottom edge of the ghost. Check that the drop still lands on the head (and on the canopy for a blocked drop) at 1280px and 390px, and that the gap between the palette and the ghost looks the same as before the update.
13. Bubble position check: at 1280px and 390px the bubble sits left of both icons, level with the ghost, with no dots, and never overlaps an icon. The bubble text wraps in at most three lines.

### Added for the Tri_Ghost and Palette_Turn update

Property-based testing still does not apply. Both changes are SVG, CSS and a counter, so the checks are example-based.

**Automated example checks** (`tests/PaintDripAssetsTest.php`, file reads only). These replace the version check above, which now reads `styles.css?v=14.5` and `paintdrip.js?v=1.5`.

- `index.html`: the `#ghost-busters` panel holds exactly one ghost SVG with `aria-hidden="true"` and `viewBox="0 0 32 32" width="120" height="120"`, one `id="lg-ghost-body"` and one `id="lg-ghost-clip"` in the whole file, three band `rect` elements with the fills `#ff6b6b`, `#b57bff` and `#5bc8f5` inside a `clip-path="url(#lg-ghost-clip)"` group, no `#7ee081` and no `#c4b0ff` in that panel, and no `lg-b1`, `lg-b2`, `lg-b3` or `lg-trio` class anywhere in the file (R13.1 to R13.6).
- `index.html`: the button `landing-cta landing-cta-ghost` with `data-gb-launch` and the text "Play Ghost Busters" is unchanged (R13.11).
- `index.html`: `#pp-sign` has one `<g class="pd-pal">` that contains the body path and four `circle` elements, and none of the four `pd-drop` paths is inside it (R14.1, R14.7).
- `styles.css`: no `.lg-trio`, `.lg-b2` or `.lg-b3` selector remains; `.lg-bob` and the `lg-bob` keyframes use only `transform`, and the animation sits inside a `prefers-reduced-motion: no-preference` block (R13.9, R13.10).
- `styles.css`: `.pd-pal` has `transform-box: view-box`, `transform-origin: 16px 15px` and `rotate(var(--pd-turn`; the `transition` on `.pd-pal` appears only in a selector that starts with `html.pd-run`; the reduced-motion block sets `.pd-pal` to `transform: none` (R14.2, R14.5, R14.10, R14.11, R14.14).
- `styles.css`: all four drop keyframes (`pd-drop`, `pd-drop-b1`, `pd-drop-b2`, `pd-drop-b3`) hold `0%, 4%` and `4.01%`, and no `0.01%` line remains in them (R14.6).
- `paintdrip.js`: contains `--pd-turn`, `turns`, `* 90`, `Math.ceil(turns / 4) * 4`, no `%` modulo on `turns`, no `fetch`, `XMLHttpRequest` or `api/`, the header comment lists `--pd-turn`, and the minified size is at most 3 KB (R6.6, R14.3, R14.9, R14.15).
- Optional Node check of the counter: stub `document` and `MutationObserver`, run the handler 6 times and assert `--pd-turn` takes the values `90deg`, `180deg`, `270deg`, `360deg`, `450deg`, `540deg`, always growing, then run a stop and assert the value is `720deg` and that no written value is ever lower than the one before (R14.3, R14.9).

**Manual QA** (add to `devlogs/game-icon-paint-drip-manual-qa.md`):

14. Landing page at 1280, 880, 600, 560 and 390 px: the ghost shows one body in three horizontal bands (red top, purple middle, blue bottom) with a thick black outline and a happy face, at the same 120 px size and place as the ghost it replaces, and the green button is clearly distinct from it. The layout at every width looks exactly as it did before this change.
15. Watch the ghost for 10 seconds: the whole ghost bobs about 2 units up and back, and nothing else on the landing page moves. With reduced motion on, the ghost is still.
16. Palette turn: watch 8 consecutive color changes. The palette turns a quarter clockwise each time, in about 0.6 s, with no counter-clockwise move, and is back to the start orientation after four changes.
17. At each of the four orientations, watch the first drop: it appears after the turn is over, falls straight, and lands on the head (and on the canopy in a blocked cycle) at 1280 px and at 390 px. The drop starts over the turned palette body without looking odd, and the shorter first fall is not distracting.
18. Open and close Ghost Busters and Puzzled Pixels when the palette is turned: the animation restarts with red, the palette shows its base position, and no spin is visible. Disable the ghost sign through a game start while the palette stays visible, and confirm the palette shows at most one single-frame jump to the base position.
19. Switch tabs while a turn runs and while the animation is paused: no new turn starts while the tab is hidden, and the animation resumes in step when it comes back.
20. With reduced motion on, the palette never turns. Hover and keyboard focus on the palette button look and work as before in all four orientations.
