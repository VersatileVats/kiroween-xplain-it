# Implementation Plan

- [x] 1. Write bug condition exploration tests
  - **Property 1: Bug Condition** - Loader, Thumbnail, Catalog Re-entry and Search Clear
  - **CRITICAL**: These tests MUST FAIL on unfixed code. Failure confirms the bugs exist.
  - **DO NOT attempt to fix the tests or the code when they fail**
  - **NOTE**: These tests encode the expected behavior and validate the fixes when they pass after implementation
  - **GOAL**: Surface counterexamples that demonstrate each bug
  - **Scoped PBT Approach**: The bugs are deterministic, so scope each property to the concrete failing cases below
  - Add `tests/GeneratorThumbnailTest.php` (PHPUnit, bootstrap as in the existing tests). For generated scene lists with images on scenes 0 and 2 and `thumbnail_scene_index = 2`, assert `generator_thumbnail_url($scenesJson, 2)` returns scene 2's `image_url` (isBugCondition_b). Unfixed code ignores the second argument and returns scene 0's URL.
  - Add `tests/LoaderMarkupTest.php` (PHPUnit reading `public/index.html` and `public/css/styles.css` as text). Assert the `#app-loader` markup contains no `animateTransform` or `<animate` element, `.app-loader-logo` declares `width: min(660px, 86vw)`, and a `prefers-reduced-motion: reduce` block sets the loader animations to `none` (isBugCondition_a). Unfixed code has SMIL elements and a 440px cap.
  - Manual exploratory checks, run once on UNFIXED code and recorded in the task notes (no JS runner exists):
    - (a) Chrome DevTools Performance, 5 seconds with the loader visible: note Paint/Rasterize time and dropped frames. Repeat with the two SMIL elements removed, and again with the Pacifico font preloaded, to confirm or refute the root cause. If another cause shows up (font swap or main-thread generation work), update design.md (a) before implementing.
    - (c) Open Catalog, publish from a second session, go Home, then Catalog: note that no `explainers` request appears in the Network panel.
    - (d) Search "black holes", delete the text: note that no `explainers` request appears and old results stay.
  - Run the PHPUnit tests on UNFIXED code
  - **EXPECTED OUTCOME**: PHPUnit tests FAIL (this is correct, it proves the bugs exist)
  - Document counterexamples found (for example, "generator_thumbnail_url(json, 2) returns scene 0's URL", "`.app-loader-logo` width is min(440px, 86vw)")
  - Mark the task complete when the tests are written, run, and the failures and manual observations are documented
  - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5_

- [x] 2. Write preservation property tests (BEFORE implementing fix)
  - **Property 2: Preservation** - Thumbnail Fallback, Credit Invariants, Loader API and Search Behavior
  - **IMPORTANT**: Follow observation-first methodology
  - Observe on UNFIXED code: `generator_thumbnail_url($json)` for valid, invalid-URL, empty-list, malformed-JSON and null inputs, and record the outputs (scene 0's URL when valid, otherwise null)
  - Extend `tests/GeneratorThumbnailTest.php` with a property-based test (generated scene lists of 0 to 8 scenes, random image presence and URL validity): with a NULL index, the result equals the observed original logic (first scene with a valid `image_url` under the existing scene-0 rule, else null). Keep a local copy of the original logic in the test as the oracle.
  - Add a PHPUnit check that the loader keeps its message element, `aria-hidden` attribute and the `body.is-loading` scroll-lock rule in `public/index.html`, `public/css/styles.css` and `public/js/loader.js` (`showLoader` and `hideLoader` still set the message, add and remove `is-loading`, and toggle `aria-hidden`)
  - Add a PHPUnit check on `public/js/search.js` text that the form `submit` handler still exists and no `input` listener calls `runSearch` (no per-keystroke search)
  - Manual checks on UNFIXED code, recorded in the task notes: non-empty submit, lens filter, tag link and `?q=` call `search` (SQL first, embeddings only on zero matches); pagination keeps its page after opening and closing a modal; My Space and the player modal stay open across view changes
  - Run tests on UNFIXED code
  - **EXPECTED OUTCOME**: Tests PASS (this confirms the baseline behavior to preserve)
  - Mark the task complete when the tests are written, run, and passing on unfixed code
  - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8_

- [x] 3. Fix for loader lag and size, missing thumbnail choice, stale catalog and uncleared search

  - [x] 3.1 Fix (a): smooth, larger loader
    - In `public/index.html`, remove both SMIL `animateTransform` elements and the animated gradient from `#app-loader`. Build static layers: a static shadow/outline layer, a wide gradient layer moved only by CSS `transform: translate3d()`, a static mask on a non-animated parent, and a shine child moved by `transform` only
    - In `public/css/styles.css`, add the `@keyframes` for the gradient and shine (transform and opacity only), keep the float `transform`-only, add `will-change: transform` to the logo wrapper and remove `scale(1)` from the float keyframes
    - Set `.app-loader-logo { width: min(660px, 86vw); height: auto; }` and `.app-loader-card { max-width: 100%; }`. Add `max-height: 40vh` with `width: auto` if a short viewport overflows
    - Extend the `prefers-reduced-motion: reduce` block so every loader animation is `none`
    - In `public/js/loader.js`, remove the SVG `pauseAnimations()` call. Keep message, `body.is-loading` and `aria-hidden` handling unchanged. If the task 1 profile shows font-swap repaint, wait for `document.fonts.ready` before adding the animation class
    - Fallback if masking still repaints in the profile: keep the static gradient fill and animate only the float and shine
    - Bump cache busting in `public/index.html`: `loader.js?v=1.1` to `?v=1.2` and `css/styles.css?v=8.3` to `?v=8.4` (one bump for all CSS changes in this task list, see 3.3 and 3.5)
    - _Bug_Condition: isBugCondition_a(state) where state.visible AND (state.animationsRunOnMainThread OR state.logoMaxWidth < 660)_
    - _Expected_Behavior: logo width min(660px, 86vw), compositor-only animation, no animation under reduced motion_
    - _Preservation: showLoader/hideLoader message, body.is-loading and aria-hidden unchanged_
    - _Requirements: 2.1, 2.2, 3.1_

  - [x] 3.2 Fix (b): additive migration and schema
    - Create `sql/migrations/004_thumbnail_scene_index.sql` adding `thumbnail_scene_index TINYINT UNSIGNED NULL DEFAULT NULL` to `xit_explainer_versions`, using the guarded `information_schema` + `PREPARE` pattern from `001_video_search_and_studio.sql` so it is safe to re-run
    - Add the column to `sql/schema.sql` and list migration 004 in `sql/README.md`
    - Add a test in `tests/` (for example `tests/MigrationThumbnailSceneIndexTest.php`) that reads the migration file and asserts it is guarded (checks `information_schema`) and adds the column as nullable, plus an assertion that `schema.sql` declares the column. If the repo has a DB-backed migration test pattern, also run the migration twice without error
    - _Bug_Condition: isBugCondition_b(req) where the owner picks a scene index other than 0 with a valid image_
    - _Expected_Behavior: thumbnail_scene_index stored per version, NULL means automatic_
    - _Preservation: existing versions keep NULL and the automatic thumbnail_
    - _Requirements: 2.3, 3.2_

  - [x] 3.3 Fix (b): server logic, endpoint, read path and Studio UI
    - In `api/lib/generator_service.php`, change the signature to `generator_thumbnail_url(?string $scenesJson, ?int $thumbnailSceneIndex = null)`. Return the chosen scene's `image_url` when the index is set, in range and matches `SCENE_IMAGE_URL_PATTERN`. Otherwise run the existing scene-0 logic unchanged
    - Add `generator_set_thumbnail(PDO $pdo, int $userId, array $body): array`: validate `id`, `version_number` and `scene_index` with `validation_strict_int` (scene_index >= 0), call `media_require_owned_uploadable`, reject a `version_number` that is not the latest with 404, and in a transaction `SELECT scenes_json ... FOR UPDATE`, validate with `generator_validate_scenes(..., SCENES_MODE_STORED)`, require `scene_index < count` and a valid `image_url`, then `UPDATE xit_explainer_versions SET thumbnail_scene_index = ?` with a prepared statement. Roll back on any failure. Return `['scene_index' => $i, 'thumbnail_url' => $url]`. Touch no wallet, ledger or Gemini code
    - In `api/explainers.php`, add `set_thumbnail` to the POST action allow-list, require login through `explainers_require_user` (user id from the session only), dispatch it before the generic `id` parse like `scene_image`, and update the header comment
    - Add `v.thumbnail_scene_index` to the SELECTs in `api/explainers.php` (about lines 250 and 360), `api/lib/generator_service.php` (about lines 388 and 958) and `api/lib/search_service.php` (about lines 119 and 260), and pass it at the five `generator_thumbnail_url` call sites. Return `thumbnail_scene_index` in the draft payloads
    - In `public/js/studio.js`, add a "Choose thumbnail" strip below the preview listing scenes with an `image_url` as buttons (`aria-pressed` on the selected one). Clicking calls `Api.post('explainers', { action: 'set_thumbnail' }, ...)` and updates the local draft. Use `textContent` and `Api.mediaUrl`, disable the strip during render, and refresh it when `onScene` adds an image
    - Add the strip styles to `public/css/styles.css` (covered by the single 8.4 bump from 3.1)
    - Add `tests/GeneratorSetThumbnailTest.php` (follow the existing DB-backed or fake-PDO test pattern in `tests/`): owner success, non-owner 404, stale version 404, out-of-range index, scene without image, non-integer and negative index, published explainer with a video rejected, and wallet balance and ledger row count identical before and after. Add a property-based case with generated invalid `scene_index` values (negative, huge, strings, floats) that all reject and leave data unchanged. Add a guest check that `set_thumbnail` is wired through `explainers_require_user` in `api/explainers.php`
    - Bump cache busting in `public/index.html`: `studio.js?v=1.6` to `?v=1.7`
    - _Bug_Condition: isBugCondition_b(req) from design_
    - _Expected_Behavior: stored index equals req.sceneIndex and every thumbnail_url equals that scene's image_url, with no credits, no Gemini call, no ledger row_
    - _Preservation: NULL, out-of-range or image-less index falls back to the existing logic; guest, non-owner and invalid requests change nothing and return the JSON error envelope_
    - _Requirements: 2.3, 3.2, 3.3, 3.4_

  - [x] 3.4 Fix (c): reload the catalog on re-entry
    - In `public/js/search.js`, add `Search.refresh()` to `window.Search`. If `currentQuery !== null`, call `runSearch(currentQuery, searchPage)` with a new optional `page` parameter that replaces the `searchPage = 1` reset, clamped in `renderResultsPage`. Otherwise call `loadCatalog(catalogPage)`. Skip when a search is `pending`. Leave `Search.reload()` unchanged
    - In `public/js/views.js` `apply(name)`, record `var previous = current;` before updating `current`. After applying, if `name === 'catalog' && previous !== null && previous !== 'catalog'`, call `window.Search.refresh()` when it exists. The initial `sync()` has `previous === null`, so first load stays with `search.js`. Do not touch modals or My Space
    - Bump cache busting in `public/index.html`: `views.js?v=1.2` to `?v=1.3`, and `search.js?v=3.0` to `?v=3.1` (one bump covers 3.4 and 3.5)
    - _Bug_Condition: isBugCondition_c(nav) where nav.toView = 'catalog' AND nav.fromView = 'landing' AND catalog rendered before AND no reload_
    - _Expected_Behavior: explainers or search request for the current page, lens and query, and the response is rendered_
    - _Preservation: pagination keeps its page, first load unchanged, Search.reload() callers unchanged, modals and My Space undisturbed_
    - _Requirements: 2.4, 3.7, 3.8_

  - [x] 3.5 Fix (d): clearing the search input restores the full catalog
    - In `public/js/search.js`, add `onInputChanged` that returns when `input.value.trim() !== ''`, returns when `currentQuery === null`, otherwise clears the form error and calls `loadCatalog(1)`. Register it for the `input` and `search` events
    - Confirm non-empty typing returns immediately, so no search or embedding request happens per keystroke, and that `loadCatalog` keeps `activeLens`, cancels any in-flight search through `searchSeq` and resets pending state
    - No further `search.js` version bump is needed beyond 3.4
    - _Bug_Condition: isBugCondition_d(ev) where trim(ev.inputValueAfter) = '' AND ev.currentQuery IS NOT NULL AND NOT ev.submitted_
    - _Expected_Behavior: full catalog at page 1 with the active lens, no search or embedding request_
    - _Preservation: non-empty submit, lens filter, tag links and ?q= keep SQL-first search; partial non-empty typing makes no request_
    - _Requirements: 2.5, 3.5, 3.6_

  - [x] 3.6 Verify bug condition exploration tests now pass
    - **Property 1: Expected Behavior** - Loader, Thumbnail, Catalog Re-entry and Search Clear
    - **IMPORTANT**: Re-run the SAME tests from task 1. Do NOT write new tests
    - Run `tests/GeneratorThumbnailTest.php` and `tests/LoaderMarkupTest.php`
    - Repeat the manual checks from task 1: loader profile shows no per-frame text paint and a 660px logo at a 1440px viewport, with no overflow at 360px width and no animation under reduced motion; Home then Catalog triggers an `explainers` request (page 2 with a lens stays on page 2 with that lens); backspace, select-all delete and the clear button each restore the full catalog with no `search` request
    - Verify the `?v=` values in `public/index.html` match the bumps above (loader.js 1.2, views.js 1.3, search.js 3.1, studio.js 1.7, styles.css 8.4)
    - **EXPECTED OUTCOME**: Tests PASS (confirms the bugs are fixed)
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5_

  - [x] 3.7 Verify preservation tests still pass
    - **Property 2: Preservation** - Thumbnail Fallback, Credit Invariants, Loader API and Search Behavior
    - **IMPORTANT**: Re-run the SAME tests from task 2. Do NOT write new tests
    - Run the preservation PHPUnit tests and the full suite (`vendor/bin/phpunit`) to catch regressions in other callers of `generator_thumbnail_url`
    - Repeat the manual preservation checks from task 2
    - **EXPECTED OUTCOME**: Tests PASS (confirms no regressions)
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8_

- [x] 4. Checkpoint - Ensure all tests pass
  - Run the full PHPUnit suite and confirm it passes
  - Confirm migration 004 is listed in `sql/README.md` and `schema.sql`, and that the `?v=` bumps are in `public/index.html`
  - Ensure all tests pass, ask the user if questions arise.
