# Game Image Drag Bugfix Design

## Overview

During a Ghost Busters run, rapid clicking on ghosts over the card grid (the Arena) lets the browser start a native drag of a card thumbnail (a ghost copy of the picture follows the pointer) or select card text. The game never cancels `dragstart` or `selectstart`, and the only protection today is `user-select: none` on `.gb-arena`, which does not stop image or link dragging and is not applied during the countdown.

The fix has two parts, both active only while a run is in progress (countdown through cleanup):

1. CSS scoped to `html.gb-running` that turns off dragging and selection for the Arena, its images, links and ghosts.
2. JS capturing `dragstart` and `selectstart` listeners on `document` that call `preventDefault()` only when the event target is inside the Arena. They are added when the countdown locks the page and removed in `teardownPre`, `cancelPre` and run `cleanup`.

Inputs outside the Arena (header, forms, inputs, modals, HUD) are not touched.

## Glossary

- **Bug_Condition (C)**: A pointer interaction during an active run, targeting the Arena, that starts a native drag or a text selection.
- **Property (P)**: In that case no native drag starts, no drag image follows the pointer, and no text is selected inside the Arena.
- **Preservation**: Behavior outside a run, outside the Arena, and the game's own hit and miss handling, which must stay unchanged.
- **Arena**: The `.card-grid` element held in `p.arena` (countdown) and `r.arena` (run) in `public/js/ghostbusters.js`. It gets the `gb-arena` class only when the run starts.
- **`html.gb-running`**: Class set on `document.documentElement` in `beginLaunch` (line ~190) and again at run start (line ~564), removed in `teardownPre` (~484) and `cleanup` (~1590).
- **`beginCountdown(p, grid)`**: Sets `p.arena = grid`, `p.phase = 'locked'`, makes search inert, observes the grid, then starts the count.
- **`teardownPre(p)` / `cancelPre(p)`**: Remove the pre-run listeners registered through `preOn` and the `gb-running` class. `cancelPre` calls `teardownPre`. The normal start path also calls `teardownPre` (~423) just before the run is created.
- **`cleanup(r)`**: Removes the run listeners registered through `on(r, ...)` and the `gb-running` class.
- **`onPointerDown` / `onClickCapture`**: Run-phase capturing handlers on `document` that register hits and misses. They must keep working.

## Bug Details

### Bug Condition

The bug appears when the player presses the mouse on content inside the Arena during a run and moves the pointer, or clicks rapidly or drag-selects. Card thumbnails (`img`), card links (`a`) and ghost elements are draggable by default, and `userSelect` is not blocked during the countdown because `.gb-arena` is not yet applied. No handler cancels `dragstart` or `selectstart`.

**Formal Specification:**
```
FUNCTION isBugCondition(input)
  INPUT: input of type PointerInteraction
  OUTPUT: boolean

  RETURN input.runActive = true            // countdown through cleanup
         AND input.target INSIDE Arena
         AND input.type IN ["mousedown-then-move", "rapid-click", "drag-select"]
END FUNCTION
```

### Examples

- Run active, player presses on a card thumbnail and moves 3 px. Actual: the browser shows a drag ghost of the image. Expected: no drag starts.
- Run active, player double-clicks quickly on a card title. Actual: the word is highlighted. Expected: nothing is selected.
- Run active, player presses on a card link and moves. Actual: a link drag starts. Expected: no drag starts.
- Countdown (before `gb-arena` is added), player drags a thumbnail. Actual: drag starts. Expected: no drag starts.
- Edge: run active, player selects text in the page header or types in an input outside the Arena. Expected: unchanged, selection works.
- Edge: no run active, player drags a thumbnail. Expected: unchanged, drag works.

## Expected Behavior

### Preservation Requirements

**Unchanged Behaviors:**
- With no run active, image dragging and text selection on cards work as before.
- With no run active, card links, the video modal and keyboard operation of cards work as before.
- Clicking a ghost registers a hit and updates score, HUD and corner stack as before.
- Clicking empty Arena space or a card registers a miss as before.
- During a run, drag and selection outside the Arena are unchanged.

**Scope:**
All inputs that do not satisfy the bug condition are unaffected. This includes:
- Any interaction when `html.gb-running` is absent.
- Any interaction whose target is outside the Arena.
- Click, pointerdown, pointermove, keydown and touch events. The fix touches only `dragstart` and `selectstart` plus CSS properties. It does not call `preventDefault()` on `pointerdown`, `mousedown` or `click`, so hit detection and focus behavior stay the same.

## Hypothesized Root Cause

1. **No `dragstart` cancellation**: Images and links are natively draggable. `user-select: none` does not prevent `dragstart`, so a press-and-move starts a drag. This is the most likely cause of 1.1 and 1.2.
2. **Selection guard is incomplete**: `.gb-arena` has `user-select: none`, but the class is added at run start, not during the countdown. Descendants such as `img` and `a` do not set `-webkit-user-drag: none`. Safari and older WebKit need the `-webkit-` prefixed properties.
3. **Timing gap**: `teardownPre` runs just before the run is created, so any guard registered with `preOn` is removed at the handoff. The run needs its own registration through `on(r, ...)`, or the guard is lost for the whole run.
4. **Ghost elements**: Ghost markup is injected into the Arena. Ghost SVG already has `pointer-events: none`, but the `.gb-ghost` wrapper has no drag or select rule.

## Correctness Properties

Property 1: Bug Condition - No native drag or text selection in the Arena during a run

_For any_ interaction where the bug condition holds (isBugCondition returns true), the fixed code SHALL NOT start a native drag (the `dragstart` event is cancelled and no drag image follows the pointer) and SHALL NOT select text inside the Arena, from the countdown through run cleanup.

**Validates: Requirements 2.1, 2.2, 2.3, 2.4**

Property 2: Preservation - Behavior outside the bug condition is unchanged

_For any_ interaction where the bug condition does NOT hold (no run active, or the target is outside the Arena, or the event is not a drag or selection start), the fixed code SHALL produce the same result as the original code, preserving normal drag and selection on cards after the run, drag and selection outside the Arena during a run, card links, modal and keyboard behavior, and ghost hit and miss registration.

**Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5**

## Fix Implementation

### Changes Required

**File**: `public/css/styles.css`

Next to the existing `.gb-arena` rule (line ~2079) add a block scoped to `html.gb-running`:

```css
html.gb-running .gb-arena,
html.gb-running .gb-arena img,
html.gb-running .gb-arena a,
html.gb-running .gb-arena .gb-ghost {
  -webkit-user-drag: none;
  user-select: none;
  -webkit-user-select: none;
}
html.gb-running .gb-arena img { -webkit-user-drag: none; user-drag: none; }
```

Scoping to `html.gb-running` means the properties disappear when the run is cleaned up, so requirement 2.4 and 3.1 hold. Leave the existing `.gb-arena` and `.gb-running .gb-arena .card` rules unchanged.

**File**: `public/js/ghostbusters.js`

1. **Shared guard function**: Add one function, for example `isInArena(node, arena)`, that returns true when `arena` exists and `arena.contains(node)`. Targets can be text nodes for `selectstart`, so use `node.nodeType === 1 ? node : node.parentNode` before calling `contains`.
2. **Handlers**: Add `function blockArenaDrag(arenaGetter)` returning a handler that calls `ev.preventDefault()` only when the event target is inside the Arena. It does not call `stopPropagation`, so no other listener changes.
3. **Countdown registration**: In `beginCountdown(p, grid)`, after `p.arena = grid`, register capturing listeners with `preOn(p, document, 'dragstart', h, true)` and `preOn(p, document, 'selectstart', h, true)`, where `h` checks `p.arena`. `preOn` records them in `p.listeners`, so `teardownPre` and `cancelPre` remove them with no extra code.
4. **Run registration**: In the run set-up near `on(r, document, 'click', onClickCapture, true)` (line ~582), register `on(r, document, 'dragstart', h, true)` and `on(r, document, 'selectstart', h, true)`, where `h` checks `r.arena`. `cleanup(r)` removes them through `r.listeners`, which covers the handoff gap described in the root cause.
5. **Teardown**: No new removal code is needed. Confirm in review that both `p.listeners` and `r.listeners` are drained (`teardownPre` ~472, `cleanup` ~1569).
6. **Pointer events**: Do not change `onPointerDown` or `onClickCapture`.

**File**: `public/index.html` (cache busting)

Current values: `css/styles.css?v=11.6` (line 11) and `js/ghostbusters.js?v=2.5` (line 361). Bump by 0.1 to `styles.css?v=11.7` and `ghostbusters.js?v=2.6`. Bump only these two files.

**File**: `tests/GhostSignMarkupTest.php`

`testCacheBustingVersionsWereBumped` asserts minimums (`styles.css` >= 11.1, `ghostbusters.js` >= 2.5), so the bumps keep it passing. `testGameScriptReferencesClasses` and the other static checks read the same files, and the new CSS block must not break these patterns:
- `.ghost-sign`, `.gb-corner`, `.gb-hud` rule regexes use `[^}]*` on a single rule, so do not add properties to those rules.
- `testGhostSignAnimationRespectsReducedMotion` expects the last `@media (prefers-reduced-motion: reduce)` block at the end of the file. Add the new CSS before that block, not after it.
- Add a static test, for example `testArenaDragAndSelectionAreBlockedDuringRun`, asserting that the CSS contains `html.gb-running .gb-arena` with `-webkit-user-drag: none` and that the JS contains `dragstart` and `selectstart` registered through `preOn` and `on`. Raise the minimum versions in `testCacheBustingVersionsWereBumped` to 11.7 and 2.6.

## Testing Strategy

### Validation Approach

First surface the bug on unfixed code, then verify the fix and preservation. The repo has PHP static tests (PHPUnit) for markup and source checks. Behavioral checks run in a browser, since the project has no JS test runner.

### Exploratory Bug Condition Checking

**Goal**: Confirm that `dragstart` and `selectstart` are not cancelled on unfixed code.

**Test Plan**: In a browser with the unfixed build, start a run, then dispatch cancelable `dragstart` and `selectstart` events on a card `img`, `a` and a `.gb-ghost`, and check `defaultPrevented`. Repeat during the countdown.

**Test Cases**:
1. **Thumbnail drag in run**: press and move on a card `img`. Drag ghost appears (fails on unfixed code).
2. **Link drag in run**: press and move on a card `a` (fails on unfixed code).
3. **Rapid double-click**: double-click card text, selection highlights (fails on unfixed code).
4. **Countdown drag**: drag a thumbnail while the count runs, before `gb-arena` exists (fails on unfixed code).

**Expected Counterexamples**:
- `dragstart` is not default-prevented and `getComputedStyle(img).webkitUserDrag` is `auto`.
- Possible causes: no listener, selection rule applied only after the countdown, `-webkit-user-drag` unset.

### Fix Checking

**Goal**: For all inputs where the bug condition holds, the fixed code prevents drag and selection.

**Pseudocode:**
```
FOR ALL input WHERE isBugCondition(input) DO
  result := handleInteraction'(input)
  ASSERT result.nativeDragStarted = false
     AND result.textSelected = false
END FOR
```

### Preservation Checking

**Goal**: For all inputs where the bug condition does not hold, behavior is unchanged.

**Pseudocode:**
```
FOR ALL input WHERE NOT isBugCondition(input) DO
  ASSERT handleInteraction(input) = handleInteraction'(input)
END FOR
```

**Testing Approach**: Property-based testing fits preservation checking because it generates many targets and phases and catches edge cases that hand-written cases miss. Since the project test runner is PHPUnit, the property checks are expressed as browser-side scripted checks over generated (phase, target) pairs, and the PHP tests cover the static source facts.

**Test Plan**: Observe on unfixed code that drag and selection work outside a run and outside the Arena, then check the same after the fix.

**Test Cases**:
1. **No run**: dispatch `dragstart` and `selectstart` on a card `img` with no run, and check `defaultPrevented` is false and the computed style is unchanged.
2. **Outside Arena in run**: dispatch on the header, a search input and the modal. `defaultPrevented` stays false.
3. **Hit and miss**: click a ghost and click empty space, and check the score and misses match the unfixed build.
4. **After cleanup**: end a run, cancel a countdown with Escape, and navigate away mid-countdown. Check that listeners are gone and drag works again.

### Unit Tests

- `isInArena` returns true for the Arena, descendants and text nodes inside it, and false for null, outside nodes and a missing Arena.
- The handler calls `preventDefault()` only for in-Arena targets.
- Static PHPUnit checks for the CSS block, the listener registrations and the raised version minimums in `tests/GhostSignMarkupTest.php`.

### Property-Based Tests

- Generate (phase, target) pairs with phase in {idle, countdown, running, cleaned-up} and target in {img, a, ghost, card text, header, input, modal}. Assert `defaultPrevented` is true exactly when phase is countdown or running and the target is inside the Arena.
- Generate random click sequences on ghosts and empty space during a run and assert hits and misses equal the unfixed build.
- Generate start, cancel (Escape, hashchange, popstate) and finish sequences and assert no `dragstart` or `selectstart` listener remains and `html.gb-running` is gone.

### Integration Tests

- Full run: start from the sign, count down, play with rapid clicks and small mouse moves, end the run. No drag image appears and no text is selected.
- Cancel path: start the countdown, press Escape, then drag a thumbnail. Native drag works.
- Handoff: confirm the guard is active in the first frame after the countdown ends, when `teardownPre` has run and the run listeners take over.
