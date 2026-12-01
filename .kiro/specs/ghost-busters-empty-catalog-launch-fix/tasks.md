# Implementation Plan

Test harness note: `tests/js/` is empty and no Node or JS test runner exists in the repo (`composer.json` has PHPUnit only). Automated checks are therefore PHPUnit source-shape tests in `tests/`, modelled on `tests/GhostSignMarkupTest.php`. Runtime behavior (launch restore, busy button) is covered by the manual verification steps in task 5. No JS harness is introduced.

- [ ] 1. Write bug condition exploration test
  - **Property 1: Bug Condition** - Launch does not restore the default catalog and the button ignores generation busy state
  - **CRITICAL**: This test MUST FAIL on unfixed code - failure confirms the bug exists
  - **DO NOT attempt to fix the test or the code when it fails**
  - **NOTE**: This test encodes the expected behavior - it will validate the fix when it passes after implementation
  - **GOAL**: Surface counterexamples that demonstrate the bug exists
  - **Scoped PBT Approach**: The bug is deterministic and lives in static wiring, so scope the property to concrete source facts. Create `tests/GhostLaunchRestoreSourceTest.php` (PHPUnit, no database) that reads `public/js/*.js` and `public/index.html` and asserts, from the Bug Condition `isBugCondition(X)` (Start pressed, catalog not default, full catalog has cards) and `isButtonBugCondition(X)`:
    - `search.js` exposes `isDefaultCatalog` and `resetToDefault` on `window.Search`
    - `generator.js` defines `beginBusy`, `endBusy`, `isBusy`, `dismiss` and dispatches `generator:busy`
    - `generator.js` calls `beginBusy`/`endBusy` in `submitGeneration` and `handleCollabAccept`
    - `collab.js` calls `Generator.beginBusy`/`endBusy` around the accept `withLoader` call
    - `ghostbusters.js` `beginLaunch` calls `isDefaultCatalog`, `Generator.dismiss` and `resetToDefault` before `waitForGrid`, `launch()` returns early on `Generator.isBusy()`, and a `syncBusy` sets `disabled` and `aria-disabled` on `#ghost-sign` from the `generator:busy` event
    - `ghostbusters.js` still contains the message "The catalog needs at least one card to haunt." and `GRID_WAIT_MS` (expected behavior for 2.5, so this part passes already)
  - Run on UNFIXED code: `vendor/bin/phpunit tests/GhostLaunchRestoreSourceTest.php`
  - **EXPECTED OUTCOME**: Test FAILS (this is correct - it proves the bug exists)
  - Document counterexamples found (for example "`Search.resetToDefault` is not defined", "`Generator.isBusy` is not defined", "`beginLaunch` calls `waitForGrid` directly with no restore")
  - Mark task complete when test is written, run, and failure is documented
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 2.1, 2.2, 2.3, 2.4, 2.6_

- [ ] 2. Write preservation property tests (BEFORE implementing fix)
  - **Property 2: Preservation** - Non-buggy launches and unrelated flows are unchanged
  - **IMPORTANT**: Follow observation-first methodology
  - Observe on UNFIXED code (read `ghostbusters.js`, `search.js`, `generator.js`): `GRID_WAIT_MS` is 3000, the "needs at least one card" message exists, `beginCountdown` scrolls 12 px below the sticky header, `start` is sent only after the Countdown, Escape/hashchange/popstate cancel the launch, `launch()` ignores clicks while a Run, Countdown, Info_Box or modal is open, `Generator.close()` exists, `Search.reload`, `refresh`, `searchTag`, `openDetail` exist, `.ghost-sign[disabled]` and `[aria-disabled="true"]` CSS rules exist, and the `?v=` values for `ghostbusters.js` (2.6), `search.js` (3.1), `generator.js` (1.8), `collab.js` (1.1), `views.js` (1.7) and `css/styles.css` (11.7) in `public/index.html`
  - Write `tests/GhostLaunchPreservationSourceTest.php` (PHPUnit, no database) capturing these observed facts as assertions. Use a data provider to cover each preserved symbol and message, and assert the `?v=` values are at least the observed baseline (so the later bump does not fail them)
  - Also run the existing `GhostSignMarkupTest`, `LoaderMarkupTest`, `PreservationMarkupTest` and `DrawerScrollPreservationTest` to record the baseline
  - Run tests on UNFIXED code
  - **EXPECTED OUTCOME**: Tests PASS (this confirms baseline behavior to preserve)
  - Mark task complete when tests are written, run, and passing on unfixed code
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 2.5_

- [ ] 3. Fix for Ghost Busters launch blocked by non-default catalog and unguarded launch button

  - [ ] 3.1 Add default-state check and reset to `public/js/search.js`
    - Add `Search.isDefaultCatalog()`: true only when `currentQuery === null`, no active lens, `catalogPage === 1`, search input empty, no `.generator-offer` and no open generator panel, and `#results .card-grid .card` exists with no pending load
    - Add `Search.resetToDefault()`: bump `searchSeq`, clear `pending`, empty the input, clear `activeLens` and set every lens button to `aria-pressed="false"` without `setLens` side effects, clear the form error, reset `searchPage` and `catalogPage` to 1, and return `loadCatalog(1)` as a promise that never rejects
    - Confirm `runSearch` clears `pending` for stale responses; otherwise clear it in `resetToDefault`
    - Bump `js/search.js?v=3.1` to `?v=3.2` in `public/index.html`
    - _Bug_Condition: isBugCondition(X) where X.startPressed AND NOT catalogIsDefaultState AND X.fullCatalogCardCount > 0_
    - _Expected_Behavior: expectedBehavior(result) from design (input empty, no lens, page 1, up to 6 cards)_
    - _Preservation: Search, filter, pagination and generate flows outside the Launch_Sequence are unchanged_
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 3.7_

  - [ ] 3.2 Add busy state and dismiss helper to `public/js/generator.js`
    - Add private `busyCount`, plus `Generator.beginBusy()`, `endBusy()` (never below 0), `isBusy()`
    - Dispatch `document` `CustomEvent('generator:busy', { detail: { busy } })` only when the state flips between 0 and 1
    - Call `beginBusy()` with `setBusy(p, true)` in `submitGeneration` and `endBusy()` in its `finally`; wrap `handleCollabAccept` in the same way inside the `acceptBusy` try/finally
    - Add `Generator.dismiss()`: close the panel and remove offers with no API call, no-op while busy. Leave `Generator.close()` unchanged
    - Bump `js/generator.js?v=1.8` to `?v=1.9` in `public/index.html`
    - _Bug_Condition: isButtonBugCondition(X) where X.generationUnderway AND NOT X.launchButtonDisabled_
    - _Expected_Behavior: launchButtonDisabled'(X) = X.generationUnderway_
    - _Preservation: 20-credit cost, preview and publish flow, and Generator.close() behavior are unchanged_
    - _Requirements: 2.4, 2.6, 2.7, 3.7_

  - [ ] 3.3 Cover the collab accept request in `public/js/collab.js`
    - Call `Generator.beginBusy()` before the `withLoader('Building the new version…', ...)` accept call and `Generator.endBusy()` when it settles, guarded by `window.Generator && typeof Generator.beginBusy === 'function'`
    - Bump `js/collab.js?v=1.1` to `?v=1.2` in `public/index.html`
    - _Bug_Condition: isButtonBugCondition(X) for the collab-accept generation flow_
    - _Expected_Behavior: no gap between the accept request and `handleCollabAccept` busy windows_
    - _Preservation: Collab accept, decline and credit settlement are unchanged_
    - _Requirements: 2.6, 3.5, 3.7_

  - [ ] 3.4 Restore the catalog and guard the button in `public/js/ghostbusters.js`
    - Add `syncBusy()`: re-query `#ghost-sign`, set or remove `disabled` and `aria-disabled="true"` from `Generator.isBusy()`. Call it on load and on every `generator:busy` event
    - In `launch()`, return early when `window.Generator && Generator.isBusy()`. Do not dismiss anything when the Info_Box opens (offer is dismissed only after Start)
    - In `beginLaunch`, after `Views.show('catalog')` and listener setup and before `waitForGrid(p)`: if `Search.isDefaultCatalog()` is false, call `Generator.dismiss()` then `Search.resetToDefault().then(function () { if (pre === p) waitForGrid(p); })`; if true, call `waitForGrid(p)` directly with no reload; if `Search` is missing, call `waitForGrid(p)`
    - Keep `waitForGrid`, `GRID_WAIT_MS` and the "needs at least one card" message unchanged
    - Bump `js/ghostbusters.js?v=2.6` to `?v=2.7` in `public/index.html`
    - Leave `views.js` and `css/styles.css` untouched, so their `?v=` values stay at 1.7 and 11.7 (the design needs no edit there)
    - _Bug_Condition: isBugCondition(X) from design_
    - _Expected_Behavior: expectedBehavior(result) from design_
    - _Preservation: Preservation Requirements from design (default-state launch with no reload, Cancel/Escape, Countdown, Run, credits, cancel on navigation)_
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 3.1, 3.2, 3.3, 3.6, 3.8_

  - [ ] 3.5 Add cache-bust assertions
    - Extend `tests/GhostLaunchRestoreSourceTest.php` with assertions that `public/index.html` links `ghostbusters.js?v=2.7`, `search.js?v=3.2`, `generator.js?v=1.9`, `collab.js?v=1.2`, and still links `views.js?v=1.7` and `css/styles.css?v=11.7` (use the `version()` helper pattern from `GhostSignMarkupTest`)
    - Re-read the current `?v=` values at implementation time and adjust if they have moved
    - _Requirements: 3.7_

  - [ ] 3.6 Verify bug condition exploration test now passes
    - **Property 1: Expected Behavior** - Launch restores the default catalog and the button tracks generation busy state
    - **IMPORTANT**: Re-run the SAME test from task 1 - do NOT write a new test
    - The test from task 1 encodes the expected behavior
    - Run `vendor/bin/phpunit tests/GhostLaunchRestoreSourceTest.php`
    - **EXPECTED OUTCOME**: Test PASSES (confirms bug is fixed)
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8_

  - [ ] 3.7 Verify preservation tests still pass
    - **Property 2: Preservation** - Non-buggy launches and unrelated flows are unchanged
    - **IMPORTANT**: Re-run the SAME tests from task 2 - do NOT write new tests
    - Run `tests/GhostLaunchPreservationSourceTest.php` plus `GhostSignMarkupTest`, `LoaderMarkupTest`, `PreservationMarkupTest`, `DrawerScrollPreservationTest`
    - **EXPECTED OUTCOME**: Tests PASS (confirms no regressions)
    - Confirm all tests still pass after fix (no regressions)

- [ ] 4. Manual verification in the browser (no JS harness exists)
  - Hard refresh is not needed because the `?v=` values were bumped. Run the app with the project's usual local server and check each case:
    - No-match search, open the Ghost Busters Info_Box, press Start: offer closes, input is empty, 6 cards load, Countdown runs, no "needs at least one card" message
    - Lens filter with no explainers, then Start: lens buttons reset, default page 1 shows, Countdown runs
    - Search with 1 to 5 cards, then exactly 6 cards, then Start: keyword cleared, default 6 cards
    - Catalog on page 2, then Start: page 1 loads, Countdown runs
    - Generator form open, then Start: form closes, no generation request, no credit change
    - Default catalog already showing, then Start: no catalog request in the network tab
    - Open the Info_Box on the offer view and press Cancel or Escape: offer, input and lens unchanged
    - Press Escape or change the hash during the restore: launch cancels and no lock remains
    - Submit the generator form: `#ghost-sign` is disabled with `aria-disabled="true"` and clicks do nothing; it is enabled again after the Studio opens or an error shows
    - Accept a collab from My Space as the creator: the button is disabled for the whole accept and build phase, then enabled again
    - Empty catalog or a failing catalog request (stop the API): the message appears, no `start` request, no Ghost_Session
    - Member run after Countdown: `start` is sent only after the Countdown, and the `finish` flow, 100-point reward and cooldown behave as before
  - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 3.1, 3.2, 3.3, 3.5, 3.8_

- [ ] 5. Checkpoint - Ensure all tests pass
  - Run `vendor/bin/phpunit` (database-backed tests may be skipped by the existing `TestDbGuard`) and confirm the new and existing markup tests pass. Ask the user if questions arise.
