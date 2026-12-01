# Implementation Plan

- [x] 1. Write bug condition exploration test
  - **Property 1: Bug Condition** - Open Drawer Shows Second Scrollbar and Page Stays Scrollable
  - **CRITICAL**: This test MUST FAIL on unfixed code - failure confirms the bug exists
  - **DO NOT attempt to fix the test or the code when it fails**
  - **NOTE**: This test encodes the expected behavior - it will validate the fix when it passes after implementation
  - **GOAL**: Surface counterexamples that demonstrate the bug exists
  - **Scoped PBT Approach**: The bug is deterministic and applies to every state with `drawerOpen = true`, so scope the property to that single concrete state (drawer open, ledger taller than the viewport)
  - Add a PHPUnit source-level check in `tests/` (for example `tests/DrawerScrollLockTest.php`) that reads `public/css/styles.css` and `public/js/drawer.js` and asserts the expected behavior from design (`isBugCondition(X)` where `X.drawerOpen = true`):
    - `.drawer` declares `overscroll-behavior: contain`, `scrollbar-width: none` and a `.drawer::-webkit-scrollbar { display: none }` rule
    - `html.drawer-open` declares `overflow: hidden` and `padding-right: var(--drawer-sbw, 0px)`
    - `drawer.js` adds and removes the `drawer-open` class on `document.documentElement` and sets and removes `--drawer-sbw`, and does not write `document.body.style.overflow`
  - Also run the scripted browser steps from design "Exploratory Bug Condition Checking" on the unfixed code: log in as `Vats`, shrink the window to about 500px high, open the drawer, then check for two scrollbars, page scroll after wheeling at the ledger bottom, and page scroll when wheeling over the backdrop
  - Run on UNFIXED code
  - **EXPECTED OUTCOME**: Test FAILS (this is correct - it proves the bug exists)
  - Document counterexamples found (for example `getComputedStyle(drawer).overscrollBehaviorY` is `auto`, and `document.documentElement.scrollTop` changes while the drawer is open)
  - Mark task complete when the test is written, run, and the failure is documented
  - _Requirements: 1.1, 1.2, 1.3, 2.1, 2.2, 2.3_

- [x] 2. Write preservation property tests (BEFORE implementing fix)
  - **Property 2: Preservation** - Drawer Closed and Non-Drawer Scroll Behavior Unchanged
  - **IMPORTANT**: Follow observation-first methodology
  - Observe on UNFIXED code, for states where `drawerOpen = false`:
    - The page scrolls normally with its native scrollbar and `html` has no `drawer-open` class
    - `modal.js` still sets `document.body.style.overflow = 'hidden'` on open and restores the previous value on close
    - The collab panel, My Space lists, tab bars, textareas and the Ghost Busters arena keep their scrollbars
    - Ledger entries, balance and entry links render the same, and Tab focus shows the outline and scrolls the entry into view
    - A short ledger (no overflow) looks unchanged and does not scroll
    - `body.is-loading { overflow: hidden }` is present
  - Write tests capturing the observed behavior:
    - PHPUnit source-level checks in `tests/` (same file as task 1 or a sibling): `modal.js` lock code and `body.is-loading` rule are unchanged, `modal.js` and `ledger.js` contain no `drawer-open` references, and no scrollbar-hiding rules apply to selectors other than `.drawer`
    - Recorded manual matrix of window sizes and ledger lengths for the closed state (page scroll, video modal open/close, collab panel, My Space tabs, ledger links), noting before-fix screenshots and scroll positions for later comparison
  - Property-based style: generate the matrix of window sizes and ledger lengths, and assert that closed-state results do not depend on the fix
  - Run tests on UNFIXED code
  - **EXPECTED OUTCOME**: Tests PASS (this confirms baseline behavior to preserve)
  - Mark task complete when tests are written, run, and passing on unfixed code
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6_

- [x] 3. Fix for double scrollbar and page scroll behind the Credits & activity drawer

  - [x] 3.1 Implement the fix
    - In `public/css/styles.css`, in the "Ledger drawer" section (around line 312), add to `.drawer`: `overscroll-behavior: contain`, `scrollbar-width: none`, `-ms-overflow-style: none`, keeping `overflow-y: auto`
    - Add `.drawer::-webkit-scrollbar { display: none; width: 0; height: 0; }`
    - Add `html.drawer-open { overflow: hidden; padding-right: var(--drawer-sbw, 0px); }`
    - Add `.backdrop { overscroll-behavior: contain; touch-action: none; }`
    - Check `styles.css` for full-width `position: fixed` elements (such as the page header); if any exist, add the same `padding-right` or `right` compensation under `html.drawer-open`
    - In `public/js/drawer.js`, add `lockPage()` and call it from `open()`: skip if `drawer-open` is already on `document.documentElement`, otherwise measure `window.innerWidth - document.documentElement.clientWidth`, set `--drawer-sbw` to that value in px on `document.documentElement`, then add the `drawer-open` class
    - In `public/js/drawer.js`, add `unlockPage()` and call it from `close()`: remove the `drawer-open` class and the `--drawer-sbw` property, so every close path (button, backdrop, Escape, `auth:changed` sign-out, `LedgerDrawer.close()`) unlocks the page
    - Do not use `document.body.style.overflow` and do not reset `drawer.scrollTop` on open
    - Do not change `modal.js`, `ledger.js` or any other scroll container
    - In `public/index.html`, bump `css/styles.css?v=11.1` to `?v=11.2` and `js/drawer.js?v=2.1` to `?v=2.2` (verify the current values first and bump each by 0.1; leave other `?v=` values unchanged)
    - _Bug_Condition: isBugCondition(input) where input.drawerOpen = true_
    - _Expected_Behavior: result.drawerScrollbarVisible = false AND result.drawerScrollableByWheelTouchKeyboard = true AND result.pageScrollable = false AND result.layoutShift = false_
    - _Preservation: Page scrolling and scrollbar with the drawer closed, drawer content and links, other scroll areas, the `modal.js` lock and keyboard focus behavior stay unchanged_
    - _Requirements: 1.1, 1.2, 1.3, 2.1, 2.2, 2.3, 3.1, 3.2, 3.3, 3.4, 3.5, 3.6_

  - [x] 3.2 Verify bug condition exploration test now passes
    - **Property 1: Expected Behavior** - Open Drawer Hides Its Scrollbar and Locks the Page
    - **IMPORTANT**: Re-run the SAME test from task 1 - do NOT write a new test
    - The test from task 1 encodes the expected behavior
    - When this test passes, it confirms the expected behavior is satisfied
    - Run the PHPUnit source-level check and repeat the scripted browser steps from task 1 (only the page scrollbar area is hidden by the lock, no drawer scrollbar, no page scroll when wheeling at the ledger ends or over the backdrop, no horizontal shift of the header, page position identical after close)
    - Also check keyboard (Tab, Page Down, End, Home, Space scroll the ledger), touch emulation (drag in drawer scrolls the ledger only, drag on backdrop does nothing), and Chrome, Firefox and Safari where available
    - **EXPECTED OUTCOME**: Test PASSES (confirms bug is fixed)
    - _Requirements: 2.1, 2.2, 2.3_

  - [x] 3.3 Verify preservation tests still pass
    - **Property 2: Preservation** - Drawer Closed and Non-Drawer Scroll Behavior Unchanged
    - **IMPORTANT**: Re-run the SAME tests from task 2 - do NOT write new tests
    - Run the preservation PHPUnit checks and repeat the closed-state manual matrix, comparing against the before-fix recordings
    - Confirm opening and closing the drawer through each close path leaves `html` without `drawer-open`, that ledger links still close the drawer and open My Space or the video modal, and that page scrolling works afterwards
    - **EXPECTED OUTCOME**: Tests PASS (confirms no regressions)
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6_

- [x] 4. Checkpoint - Ensure all tests pass
  - Ensure all tests pass (run PHPUnit from the project root and complete the manual browser checks), ask the user if questions arise.
