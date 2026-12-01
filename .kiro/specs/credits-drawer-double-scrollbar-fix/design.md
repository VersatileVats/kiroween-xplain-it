# Credits Drawer Double Scrollbar Bugfix Design

## Overview

The "Credits & activity" drawer (`<aside id="ledger-drawer" class="drawer">` in `public/index.html`) is itself the scroll container: `.drawer` in `public/css/styles.css` sets `overflow-y: auto` and is `position: fixed` against the right edge. When its content is taller than the viewport, the drawer's native scrollbar appears beside the page's scrollbar. The page also stays scrollable behind it, and `.drawer` has no `overscroll-behavior`, so wheel and touch input chains to the page.

The fix is CSS plus a small scroll lock in `drawer.js`:
1. Hide the drawer scrollbar visually while keeping it scrollable (`scrollbar-width: none`, `::-webkit-scrollbar { display: none }`).
2. Stop scroll chaining with `overscroll-behavior: contain` on the drawer.
3. Lock page scrolling while the drawer is open, using a class on `<html>` that `drawer.js` adds on open and removes on close, with right padding that replaces the removed page scrollbar width so nothing shifts.

`ledger.js` only renders content into `#ledger-panel` and does not touch scrolling, so it needs no change.

## Glossary

- **Bug_Condition (C)**: The drawer is open (`#ledger-drawer.open`). Its own scrollbar is visible and the page behind it can scroll.
- **Property (P)**: With the drawer open, no drawer scrollbar is visible, the drawer still scrolls by wheel, touch and keyboard, the page does not scroll, and the layout does not shift.
- **Preservation**: Page scrolling when the drawer is closed, drawer content and links, all other scroll areas, and `modal.js` scroll handling.
- **`.drawer`**: The fixed slide-over panel in `public/css/styles.css` (around line 312). It is the scroll container.
- **`open()` / `close()`**: Functions in `public/js/drawer.js` that toggle `.open`, `aria-hidden`, the backdrop and focus.
- **`lockScroll()` in `modal.js`**: Sets `document.body.style.overflow = 'hidden'` for the video modal and restores the previous value. The drawer lock must not use the same property, so the two never overwrite each other.
- **Scrollbar compensation**: `window.innerWidth - document.documentElement.clientWidth`, measured before the page scrollbar is removed.

## Bug Details

### Bug Condition

The bug manifests whenever the drawer is open. `.drawer` uses the default scrollbar, has no `overscroll-behavior`, and `drawer.js` never limits scrolling of the page behind it.

**Formal Specification:**
```
FUNCTION isBugCondition(input)
  INPUT: input of type DrawerState
  OUTPUT: boolean

  RETURN input.drawerOpen = true
END FUNCTION
```

### Examples

- Drawer open, ledger has 20 entries on a 900px-high window: a drawer scrollbar shows at the right edge beside the page scrollbar. Expected: only the page scrollbar area is hidden by the lock and no drawer scrollbar shows.
- Wheel at the bottom of the ledger: the page behind scrolls. Expected: nothing scrolls.
- Wheel over the backdrop (outside the drawer): the page scrolls. Expected: the page stays still.
- Drawer open, press Page Down after focusing an entry: ledger scrolls. This must still work.
- Drawer closed: page scrolls with its native scrollbar. Unchanged.
- Drawer open with only 3 entries (no overflow): looks unchanged, nothing scrolls.

## Expected Behavior

### Preservation Requirements

**Unchanged Behaviors:**
- With the drawer closed, the page scrolls normally and shows its native scrollbar.
- Open, close (close button, backdrop, Escape, sign-out via `auth:changed`, `LedgerDrawer.close()`), focus handling and ledger content, balance and links are unchanged.
- The video modal keeps its own lock in `modal.js` (`body.style.overflow`). The collab panel, My Space lists, catalog, tab bars, textareas and the Ghost Busters arena keep their scrollbars and behavior.
- `body.is-loading { overflow: hidden }` is untouched.
- Focus outlines on `.ledger-entry.is-link` and scroll-into-view on Tab still work, because the drawer remains a normal scroll container.

**Scope:**
All inputs where the drawer is closed are unaffected. The new rules apply only to `.drawer` (which is `visibility: hidden` when closed) and to the new `html.drawer-open` state.

## Hypothesized Root Cause

1. **Native scrollbar on the scroll container**: `.drawer { overflow-y: auto }` renders a classic scrollbar next to the page's scrollbar. Confirmed by reading the CSS.
2. **No overscroll containment**: `.drawer` lacks `overscroll-behavior: contain`, so leftover wheel/touch scroll goes to the page. Confirmed.
3. **No page scroll lock for the drawer**: `drawer.js` `open()` / `close()` do not touch page scrolling. Only `modal.js` locks scroll, and only for the video modal. Confirmed.
4. **Possible interaction (checked)**: `modal.js` writes `document.body.style.overflow`. If the drawer used the same property, opening the video modal while the drawer closes (ledger links call `LedgerDrawer.close()` first) could restore a stale value. Using a class on `<html>` avoids this.

## Correctness Properties

Property 1: Bug Condition - Drawer open shows no second scrollbar and locks the page

_For any_ state where the drawer is open (isBugCondition returns true), the fixed code SHALL show no drawer scrollbar, keep the drawer scrollable by mouse wheel, touch drag and keyboard, keep the page behind it from scrolling (including by scroll chaining at the drawer's top and bottom edges), and cause no horizontal layout shift when the page scrollbar is removed, restoring page scrolling and scroll position on close.

**Validates: Requirements 2.1, 2.2, 2.3**

Property 2: Preservation - Everything with the drawer closed or outside the drawer is unchanged

_For any_ state where the drawer is closed (isBugCondition returns false), the fixed code SHALL produce the same result as the original code, preserving normal page scrolling and scrollbar, drawer content and links, other scrollable areas, the video modal scroll lock, and keyboard focus behavior.

**Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6**

## Fix Implementation

### Changes Required

**File**: `public/css/styles.css` (section "Ledger drawer", around line 312)

1. **Hide scrollbar, keep scrolling, contain overscroll** on `.drawer`:
   ```css
   .drawer {
     /* existing rules ... */
     overflow-y: auto;
     overscroll-behavior: contain;
     scrollbar-width: none;      /* Firefox */
     -ms-overflow-style: none;   /* legacy Edge */
   }
   .drawer::-webkit-scrollbar { display: none; width: 0; height: 0; }  /* Chrome, Safari */
   ```
2. **Page lock state** (new rule near the drawer rules):
   ```css
   html.drawer-open { overflow: hidden; padding-right: var(--drawer-sbw, 0px); }
   .backdrop { overscroll-behavior: contain; touch-action: none; }
   ```
   `touch-action: none` on the backdrop stops touch drags outside the drawer from scrolling the page on iOS Safari, where `overflow: hidden` on `<html>` alone is not reliable. It does not affect the drawer, which sits above the backdrop.
3. **Bump** `css/styles.css?v=11.1` to `?v=11.2` in `public/index.html`.

**File**: `public/js/drawer.js`

**Functions**: `open()`, `close()`

1. **`lockPage()`** called in `open()`: read `var sbw = window.innerWidth - document.documentElement.clientWidth` before adding the class, set `document.documentElement.style.setProperty('--drawer-sbw', sbw + 'px')`, then add `drawer-open` to `document.documentElement`. Guard so repeated `open()` calls do not re-measure with the scrollbar already gone (skip if the class is present).
2. **`unlockPage()`** called in `close()`: remove the class and the custom property. Because `overflow: hidden` on `<html>` does not change `scrollTop`, the scroll position is kept and no manual save/restore is needed.
3. **Reset drawer scroll** on open (`drawer.scrollTop = 0`) is not added, since it is not required and would change current behavior.
4. **Fixed header check**: if the page header or other `position: fixed` elements span the full width, they would shift by the scrollbar width. During implementation, check for them in `styles.css`; if any exist, add the same `padding-right` / `right` compensation for `html.drawer-open`. Sticky or in-flow elements are covered by the `html` padding.
5. **Bump** `js/drawer.js?v=2.1` to `?v=2.2` in `public/index.html`.

**File**: `public/js/ledger.js` - no change (renders into `#ledger-panel`, no scroll code). Its `?v=3.7` stays.

**File**: `public/index.html` - only the two `?v=` bumps above.

Out of scope: `modal.js`, `.modal*` styles, and any other scroll container.

## Testing Strategy

### Validation Approach

Surface the bug on unfixed code in a real browser (the checks are layout and scroll behavior, which PHPUnit in `tests/` cannot cover), then confirm the fix and preservation. The project has no JS test runner, so checks are scripted manual steps, with an optional browser-driven script if one is added later.

### Exploratory Bug Condition Checking

**Goal**: Show the bug before the fix and confirm the causes above.

**Test Plan**: Log in as `Vats`, make the window short (for example 500px high) so the ledger overflows, open the drawer, and inspect.

**Test Cases**:
1. **Double scrollbar**: Open the drawer with an overflowing ledger. Two scrollbars show (will fail on unfixed code).
2. **Scroll chaining**: Scroll the ledger to the bottom and keep wheeling. The page scrolls (will fail on unfixed code).
3. **Page scroll behind drawer**: Wheel over the backdrop. The page scrolls (will fail on unfixed code).
4. **Short ledger**: Tall window, few entries. No overflow (should already pass).

**Expected Counterexamples**:
- `getComputedStyle(drawer).overscrollBehaviorY` is `auto`, and `document.documentElement.scrollTop` changes while the drawer is open.
- Causes: default scrollbar, missing overscroll containment, missing page lock.

### Fix Checking

**Goal**: For every drawer-open state, the expected behavior holds.

**Pseudocode:**
```
FOR ALL X WHERE isBugCondition(X) DO
  result := renderAndScroll'(X)
  ASSERT result.drawerScrollbarVisible = false
     AND result.drawerScrollableByWheelTouchKeyboard = true
     AND result.pageScrollable = false
     AND result.layoutShift = false
END FOR
```

### Preservation Checking

**Goal**: For every drawer-closed state, behavior matches the original.

**Pseudocode:**
```
FOR ALL X WHERE NOT isBugCondition(X) DO
  ASSERT renderAndScroll(X) = renderAndScroll'(X)
END FOR
```

**Testing Approach**: Property-based testing fits poorly here because the inputs are browser rendering states, not data. Use a matrix of window sizes and ledger lengths, comparing before and after screenshots and scroll positions for the closed state.

**Test Plan**: Record behavior on unfixed code first (page scroll, video modal open/close, collab panel, My Space tabs), then repeat after the fix.

**Test Cases**:
1. **Closed drawer page scroll**: Page scrolls and shows its scrollbar; `html` has no `drawer-open` class.
2. **Video modal**: Open and close a modal with the drawer closed. `body.style.overflow` is set and restored exactly as before.
3. **Other scroll areas**: The collab panel, My Space lists, tab bars and textareas keep their scrollbars.
4. **Ledger links**: Clicking an entry with a link closes the drawer, opens My Space or the modal, and page scrolling works afterwards.

### Unit Tests

- Open then close the drawer: `html` gains then loses `drawer-open`, and `--drawer-sbw` is removed.
- Close through each path (button, backdrop, Escape, `auth:changed` sign-out, `LedgerDrawer.close()`) always removes the lock.
- Double `open()` does not measure a zero scrollbar width after the lock is on.

### Property-Based Tests

- Not applicable to the CSS and DOM behavior. The state machine (open/close sequences in any order, any close path) can be checked by randomized sequences in a small DOM test, asserting the class is present exactly when the drawer is open.

### Integration Tests

- Scroll to the middle of a long page, open the drawer, scroll the ledger to both ends and keep wheeling, close it: page position is identical to before opening and the header did not move horizontally.
- Keyboard: Tab through entries (focused entry scrolls into view and shows the outline), then Page Down, End, Home and Space scroll the ledger.
- Touch (device emulation): drag in the drawer scrolls the ledger only; drag on the backdrop does nothing.
- Chrome, Firefox and Safari (including iOS) show no drawer scrollbar; on macOS overlay scrollbars the compensation is 0 and nothing shifts.
