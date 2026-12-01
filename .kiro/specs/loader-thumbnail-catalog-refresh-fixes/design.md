# Loader, Thumbnail, Catalog Refresh and Search Clear Bugfix Design

## Overview

Four independent defects are fixed together. Each has its own condition and fix, and none touches credits or Gemini calls.

- **(a) Loader.** The full-page loader lags and its logo is capped at 440px. The lag comes from main-thread paint work, not from the CSS float animation (see Hypothesized Root Cause). The fix moves all motion onto compositor layers and raises the logo cap to 660px.
- **(b) Thumbnail.** `generator_thumbnail_url()` always uses scene 0. The fix stores the creator's chosen scene index in a new nullable column `xit_explainer_versions.thumbnail_scene_index`, adds a validated `set_thumbnail` action to `api/explainers.php`, and lets `generator_thumbnail_url()` honor the index with the current behavior as the fallback.
- **(c) Stale catalog.** `views.js` only toggles `hidden`, and `search.js` loads once at startup. The fix makes `views.js` call a new `Search.refresh()` whenever the Catalog view is entered from another view. `refresh()` reloads the current page, filter and search state.
- **(d) Clearing search.** Only the form `submit` handler treats an empty query. The fix adds an `input` listener that loads the full catalog when the field becomes empty, and makes no request for non-empty text.

## Glossary

- **Bug_Condition (C)**: The condition that triggers a defect. There is one per fix: C_a, C_b, C_c, C_d.
- **Property (P)**: The behavior required when C holds.
- **Preservation**: Behavior for inputs where C does not hold, which must stay identical.
- **`showLoader` / `hideLoader`**: Functions in `public/js/loader.js` that show and hide `#app-loader`.
- **`#app-loader`**: Overlay markup in `public/index.html` containing an inline SVG logo (`.app-loader-logo`).
- **SMIL**: SVG `<animate*>` elements. The loader uses two `animateTransform` elements.
- **`generator_thumbnail_url`**: Function in `api/lib/generator_service.php` that returns a version's thumbnail URL from `scenes_json`.
- **`thumbnail_scene_index`**: New nullable `TINYINT UNSIGNED` column on `xit_explainer_versions`. NULL means automatic.
- **`SCENE_IMAGE_URL_PATTERN`**: Existing regex a scene `image_url` must match to be served as a thumbnail.
- **`media_require_owned_uploadable`**: Existing helper in `api/lib/media.php`. It returns the latest version of an explainer owned by the user that is a draft or has no video, and throws a uniform 404 otherwise.
- **`Search.refresh`**: New function in `public/js/search.js` that re-runs the current view state (page, lens, query) without resetting it.
- **Catalog view**: The `#catalog-view` and `.workspace` elements shown by `views.js` when the hash is `#catalog`.

## Bug Details

### Bug Condition

**(a) Loader.** The loader is visible and the animation runs. The logo has three text `<use>` layers, a text `clipPath`, a gradient fill with a SMIL `gradientTransform` animation, a SMIL sweep, and a CSS float on the whole SVG. The gradient and sweep animations change what is painted inside the text shape on every frame, so the browser repaints the text with stroke and clip on the main thread. The maximum width is a fixed 440px.

**(b) Thumbnail.** A draft has scenes with images, and the creator has no way to pick one other than scene 0.

**(c) Catalog.** The Catalog view is entered from Home after having been shown before. `apply('catalog')` only un-hides existing DOM.

**(d) Search clear.** The input value becomes empty or whitespace-only while results of a non-empty search are on screen, and no submit happens.

**Formal Specification:**
```
FUNCTION isBugCondition_a(state)
  INPUT: state of type LoaderState {visible, logoMaxWidth, animationsRunOnMainThread}
  OUTPUT: boolean
  RETURN state.visible
         AND (state.animationsRunOnMainThread OR state.logoMaxWidth < 660)
END FUNCTION

FUNCTION isBugCondition_b(req)
  INPUT: req of type {user, explainerId, versionNumber, sceneIndex}
  OUTPUT: boolean
  RETURN req.user OWNS draft(req.explainerId, req.versionNumber)
         AND scenes(draft)[req.sceneIndex].image_url MATCHES SCENE_IMAGE_URL_PATTERN
         AND req.sceneIndex != 0
         AND thumbnailOf(draft) != scenes(draft)[req.sceneIndex].image_url
END FUNCTION

FUNCTION isBugCondition_c(nav)
  INPUT: nav of type {fromView, toView, catalogRenderedBefore}
  OUTPUT: boolean
  RETURN nav.toView = 'catalog'
         AND nav.fromView = 'landing'
         AND nav.catalogRenderedBefore
         AND NOT catalogReloadedOnEntry(nav)
END FUNCTION

FUNCTION isBugCondition_d(ev)
  INPUT: ev of type {inputValueAfter, currentQuery, submitted}
  OUTPUT: boolean
  RETURN trim(ev.inputValueAfter) = ''
         AND ev.currentQuery IS NOT NULL
         AND NOT ev.submitted
         AND resultsShown != fullCatalog
END FUNCTION
```

### Examples

- **(a)** Generating a video shows the loader. The logo stutters, and on a 1440px wide screen it is 440px wide. Expected: smooth motion and up to 660px.
- **(b)** A draft has 5 scenes with images. The creator likes scene 3, but the card, search result, My Space and player poster all show scene 0. Expected: after choosing scene index 2, all four show scene 2.
- **(b, rejected)** A guest, a non-owner, an index of 9 on a 5-scene draft, or a scene with no image all return `{ "ok": false, ... }` and change nothing.
- **(c)** The user opens Catalog, then Home, then another user publishes an explainer, then the user clicks Catalog. Expected: the new explainer appears. Actual: it is missing.
- **(c, edge)** The user is on catalog page 2 with the Analogy lens, goes Home and back. Expected: page 2 with the Analogy lens, reloaded.
- **(d)** The user searches "black holes", then selects the text and deletes it. Expected: the full catalog (page 1, active lens) appears. Actual: the old results stay until Enter.
- **(d, edge)** The user types "bl". Expected: no request, so no search and no embedding call.

## Expected Behavior

### Preservation Requirements

**Unchanged Behaviors:**
- `showLoader(message)` and `hideLoader()` keep the message text, `body.is-loading` scroll lock and `aria-hidden` handling (3.1).
- No thumbnail choice, or an existing version without one, keeps the current automatic thumbnail, and `thumbnail_url` stays null when scene 0 has no valid image (3.2).
- Choosing a thumbnail spends no credits, makes no Gemini call and writes no ledger row (3.3).
- Guest, non-owner, missing scene and image-less scene requests change nothing and return the JSON error envelope (3.4).
- Non-empty submit, lens filter, tag links and `?q=` run the SQL search first and use embeddings only as the fallback (3.5).
- Typing a partial non-empty query triggers nothing until submit (3.6).
- Pagination keeps the current page and is not reset by the refresh logic (3.7).
- My Space and the player modal stay on top of the current view, and returning to Catalog does not close or disturb them (3.8).

**Scope:**
All inputs outside the four conditions are unaffected. This includes first page load, existing `Search.reload()` callers (publish, collab change), Home-to-Home navigation, My Space open and close, and every other `generator_thumbnail_url` caller input with a NULL index.

## Hypothesized Root Cause

1. **(a) Main-thread SVG repaint (most likely).** SMIL `animateTransform` on `gradientTransform` (`xit-flow`) and on the sweep rect changes paint content, not a compositable property. The text uses stroke, `paint-order`, a text-shaped `clipPath` and an offset shadow copy, so each frame repaints three text draws plus the clip. The CSS float on the SVG adds a layer that is invalidated by those repaints. Alternatives to rule out: the Pacifico web font swapping in while the loader shows, and generation work on the main thread (canvas and `MediaRecorder` in `studio.js`) competing for frames. **The cause must be confirmed with a Performance profile before the change is accepted** (see Exploratory Checking).
2. **(a) Size cap.** `.app-loader-logo { width: min(440px, 86vw) }` is a fixed cap.
3. **(b) Hard-coded scene 0.** `generator_thumbnail_url()` reads `$scenes[0]` and nothing stores a choice.
4. **(c) No re-entry hook.** `views.js apply()` toggles `hidden` only, and `search.js` calls `loadCatalog(1)` or `runSearch()` once at script start. `Search.reload()` exists but is only called after publish and collab events, and it resets to page 1.
5. **(d) Submit-only empty handling.** The empty-query branch sits inside the `submit` listener. No `input` or `search` listener exists.

## Correctness Properties

Property 1: Bug Condition - Loader animates smoothly and larger

_For any_ loader state where the loader is visible (isBugCondition_a returns true), the fixed loader SHALL animate only `transform` and `opacity` on compositor layers (no SMIL, no animated gradient, clip or filter, no per-frame paint of text), SHALL render the logo with `width: min(660px, 86vw)` and no horizontal overflow, and SHALL stop animating when `prefers-reduced-motion: reduce` is set.

**Validates: Requirements 2.1, 2.2**

Property 2: Bug Condition - Creator-chosen thumbnail is stored and served

_For any_ request by the owner of a draft naming a scene index in range whose scene has a valid `image_url` (isBugCondition_b returns true), the fixed system SHALL store that index in `thumbnail_scene_index`, and every `thumbnail_url` for that version (catalog, search, My Space, detail and player poster) SHALL equal that scene's `image_url`. The request SHALL cost no credits, call no Gemini endpoint and write no ledger row.

**Validates: Requirements 2.3, 3.3**

Property 3: Bug Condition - Catalog reloads on re-entry

_For any_ navigation into the Catalog view from another view (isBugCondition_c returns true), the fixed system SHALL request the catalog or search results from the server for the current page, lens and query, and render the response.

**Validates: Requirements 2.4**

Property 4: Bug Condition - Clearing the input restores the full catalog

_For any_ input event where the trimmed value is empty and a search result is shown (isBugCondition_d returns true), the fixed system SHALL load the full catalog at page 1 with the active lens, without submit, and SHALL issue no search or embedding request.

**Validates: Requirements 2.5**

Property 5: Preservation - Thumbnail selection and rejection

_For any_ version with a NULL, out-of-range or image-less `thumbnail_scene_index`, the fixed `generator_thumbnail_url` SHALL return the same value as the original function. _For any_ guest, non-owner, wrong-version, out-of-range or image-less `set_thumbnail` request, the fixed system SHALL leave data unchanged and return the JSON error envelope.

**Validates: Requirements 3.2, 3.4**

Property 6: Preservation - Loader API, search behavior and views

_For any_ input where the bug condition does NOT hold, the fixed code SHALL behave as the original: `showLoader`/`hideLoader` keep message, scroll lock and `aria-hidden`; non-empty submits, lens filters, tag links and `?q=` run SQL search first with embeddings as fallback; partial non-empty typing makes no request; pagination keeps its page; My Space and the player modal stay open across view changes.

**Validates: Requirements 3.1, 3.5, 3.6, 3.7, 3.8**

## Fix Implementation

### Changes Required

**(a) Files**: `public/index.html`, `public/css/styles.css`, `public/js/loader.js`

1. **Replace SMIL with compositor animation.** Remove both `animateTransform` elements and the animated gradient. Build the logo as static layers:
   - Layer 1 (static): shadow and dark outline of the word, painted once.
   - Layer 2 (moving color): a wide element (about 2x logo width) holding the repeating gradient, moved with `transform: translate3d()` in a CSS `@keyframes`, with `will-change: transform`.
   - The color layer is shown only through the word shape using a static mask (an SVG or `mask-image` of the word). The mask is on a non-animated parent, and only the child moves, so the mask is not re-rasterized each frame.
   - The shine sweep is a child that also moves by `transform` only.
   - Fallback if masking still repaints in the profile: drop the moving gradient and keep the static gradient fill with only the float and shine moving as `transform`/`opacity`.
2. **Keep the float but make it cheap.** The float animation stays `transform`-only. Add `will-change: transform` to the logo wrapper and remove `scale(1)` from the keyframes.
3. **Reduced motion.** Extend the existing media query so all loader animations are `none` (the SVG `pauseAnimations()` call in `loader.js` is removed with the SMIL).
4. **Larger logo.** `.app-loader-logo { width: min(660px, 86vw); height: auto; }` and `.app-loader-card { max-width: 100%; }`. The viewBox keeps its 640:220 ratio, so a 660px logo is 227px tall and fits any viewport of 600px height or more. Add `max-height: 40vh` with `width: auto` if a short viewport overflows.
5. **Font readiness.** In `showLoader`, do not change the message or lock behavior. If the profile shows font-swap repaint, render the word as SVG paths or wait for `document.fonts.ready` before starting the animation class.
6. **Cache busting.** Bump `loader.js` `?v=1.1` to `?v=1.2` and the stylesheet `?v=` by 0.1 in `public/index.html` in the same change.

**(b) Files**: `sql/migrations/004_thumbnail_scene_index.sql`, `sql/schema.sql`, `api/lib/generator_service.php`, `api/explainers.php`, `api/search.php` and `api/lib/search_service.php` (SELECTs only), `public/js/studio.js`, `public/css/styles.css`, `public/index.html`

1. **Additive migration.** `004_thumbnail_scene_index.sql` adds `thumbnail_scene_index TINYINT UNSIGNED NULL DEFAULT NULL` to `xit_explainer_versions` using the same guarded `information_schema` + `PREPARE` pattern as migration 001, so it is safe to re-run. Add the column to `sql/schema.sql` and list the migration in `sql/README.md`.
2. **Service function.** Add `generator_set_thumbnail(PDO $pdo, int $userId, array $body): array` in `api/lib/generator_service.php`:
   - Validate `id`, `version_number` and `scene_index` with `validation_strict_int` (scene_index >= 0).
   - Call `media_require_owned_uploadable($pdo, $userId, $id)`. This enforces ownership, a draft or video-less version, and a uniform 404. Reject with 404 if `version_number` is not the latest.
   - In a transaction, `SELECT scenes_json ... FOR UPDATE`, decode and validate with `generator_validate_scenes(..., SCENES_MODE_STORED)`, require `scene_index < count` and the scene's `image_url` to match `SCENE_IMAGE_URL_PATTERN`, then `UPDATE xit_explainer_versions SET thumbnail_scene_index = ?` with a prepared statement. Roll back on any failure.
   - Return `['scene_index' => $i, 'thumbnail_url' => $url]`. No wallet, ledger or Gemini code is touched.
3. **Endpoint.** In `api/explainers.php` add `set_thumbnail` to the POST action allow-list (line 93), require login through `explainers_require_user`, and dispatch before the generic `id` parse, the same way `scene_image` does. Update the header comment.
4. **Read path.** Change the signature to `generator_thumbnail_url(?string $scenesJson, ?int $thumbnailSceneIndex = null)`. If the index is set, in range and its `image_url` matches the pattern, return it. Otherwise run the existing scene-0 logic unchanged. Add `v.thumbnail_scene_index` to the SELECTs at `explainers.php` (about lines 250 and 360), `generator_service.php` (about lines 388 and 958) and `search_service.php` (about lines 119 and 260), and pass it at the five call sites. Return `thumbnail_scene_index` in the draft payloads so the Studio can show the current choice.
5. **Studio UI.** In `public/js/studio.js`, add a "Choose thumbnail" strip below the preview that lists scenes with an `image_url` as buttons (`aria-pressed` on the selected one). Clicking calls `Api.post('explainers', { action: 'set_thumbnail' }, ...)`, then updates the local draft. It uses `textContent` and `Api.mediaUrl` like the existing code, is disabled during render, and refreshes when `onScene` adds an image. Bump the `?v=` of `studio.js` and `styles.css`.
6. **Collab versions.** `collab_service.php` creates v2 rows without the column, so it defaults to NULL (automatic). No change is needed there.

**(c) Files**: `public/js/search.js`, `public/js/views.js`

1. **`Search.refresh()`.** Add to `window.Search`:
   - If `currentQuery !== null`, re-run `runSearch(currentQuery, searchPage)`. Add an optional `page` parameter to `runSearch` that replaces the `searchPage = 1` reset, and clamp it in `renderResultsPage`.
   - Otherwise call `loadCatalog(catalogPage)`. `loadCatalog` already clears the input only for page 1 and already falls back to the last page when the page is empty.
   - Do not call it while a search is pending (`pending`) so it never races a user action. The existing `searchSeq` token discards stale responses.
   - `Search.reload()` stays unchanged for its existing callers.
2. **Re-entry hook.** In `views.js apply(name)`, record `var previous = current;` before updating `current`. After applying, if `name === 'catalog' && previous !== null && previous !== 'catalog'`, call `window.Search.refresh()` when it exists. The initial `sync()` has `previous === null`, so first load is left to `search.js`. Hash changes to `#my-space` return `current` from `wanted()`, so opening My Space does not count as a view change, and closing it back to the same view does not refresh. Modals are separate DOM and are not touched (3.8).
3. **Cache busting.** Bump `views.js` and `search.js` versions in `public/index.html`.

**(d) Files**: `public/js/search.js`

1. **Input listener.** After the form is built, add:
   ```
   function onInputChanged() {
     if (input.value.trim() !== '') return;
     if (currentQuery === null) return;   // full catalog already shown
     showFormError('');
     loadCatalog(1);
   }
   input.addEventListener('input', onInputChanged);
   input.addEventListener('search', onInputChanged);   // clear (x) button in some browsers
   ```
2. **No per-keystroke search.** Non-empty values return immediately, so no request and no Gemini call is made while typing. `loadCatalog(1)` calls only `explainers`, which is a SQL query.
3. **Lens and pending state.** `loadCatalog` keeps `activeLens`, bumps `searchSeq` to cancel an in-flight search, and calls `setPending(false)`, so the spinner and disabled button reset.
4. **Cache busting.** Covered by the `search.js` bump in (c). Both fixes share one bump per file per change.

## Testing Strategy

### Validation Approach

First surface counterexamples on the unfixed code, then verify each fix and the preserved behavior. The repo has PHPUnit in `tests/` (PHP only). Server logic is covered by PHPUnit, and the frontend behavior is checked with a short manual script plus the browser Performance panel because there is no JS test runner.

### Exploratory Bug Condition Checking

**Goal**: Confirm or refute the root causes before fixing.

**Test Plan**: Run these on the UNFIXED code.

**Test Cases**:
1. **Loader profile (a)**: In Chrome DevTools Performance, record 5 seconds with the loader visible. Expect high Paint and Rasterize time per frame and dropped frames (will fail on unfixed code). Repeat with the two SMIL elements removed to confirm they are the cause. Repeat with the font preloaded to rule out font swap.
2. **Loader size (a)**: Measure `.app-loader-logo` at a 1440px viewport. Expect 440px (will fail on unfixed code).
3. **Thumbnail (b)**: PHPUnit test: a stored `scenes_json` with images on scenes 0 and 2 and an index of 2. Expect scene 2's URL, got scene 0's (will fail on unfixed code).
4. **Catalog re-entry (c)**: In the browser, open Catalog, publish from another session, go Home, then Catalog. Watch the Network panel for no `explainers` request (will fail on unfixed code).
5. **Search clear (d)**: Search "black holes", delete the text, and watch for no `explainers` request and unchanged results (will fail on unfixed code).

**Expected Counterexamples**:
- Per-frame paint cost from SVG text with SMIL, a fixed 440px logo, a thumbnail that is always scene 0, no network call on view re-entry, and no network call on input clear.
- If the profile shows another cause for (a), such as font swap or main-thread generation work, update the root cause and the Fix Implementation for (a) before coding.

### Fix Checking

**Goal**: For all inputs where each bug condition holds, the fixed code produces the expected behavior.

**Pseudocode:**
```
FOR ALL req WHERE isBugCondition_b(req) DO
  result := set_thumbnail_fixed(req)
  ASSERT stored(thumbnail_scene_index) = req.sceneIndex
  AND thumbnailOf(draft) = scenes[req.sceneIndex].image_url
  AND creditsSpent = 0 AND geminiCalls = 0 AND ledgerRowsAdded = 0
END FOR

FOR ALL nav WHERE isBugCondition_c(nav) DO
  ASSERT explainersRequestIssued(page = currentPage, lens = activeLens) AND gridMatchesResponse
END FOR

FOR ALL ev WHERE isBugCondition_d(ev) DO
  ASSERT fullCatalogShown(page = 1, lens = activeLens) AND searchRequests = 0
END FOR
```

### Preservation Checking

**Goal**: For all inputs where the bug condition does NOT hold, the fixed code matches the original.

**Pseudocode:**
```
FOR ALL input WHERE NOT isBugCondition(input) DO
  ASSERT original(input) = fixed(input)
END FOR
```

**Testing Approach**: Property-based style checks for `generator_thumbnail_url` (PHPUnit with generated scene lists), because it is a pure function with a wide input space. Manual checks for the UI.

**Test Plan**: Capture current outputs on the unfixed code first, then assert they hold after the change.

**Test Cases**:
1. **Thumbnail fallback**: For generated `scenes_json` values (valid, invalid URL, empty list, malformed JSON, null) and index NULL, the new function equals the old one. Out-of-range and image-less indexes also fall back to the old result.
2. **Loader API**: `showLoader('x')` sets the message, adds `is-loading` and sets `aria-hidden="false"`. `hideLoader()` reverses all three.
3. **Search behavior**: Non-empty submit, lens toggle, tag link and `?q=` still call `search`. Typing "bl" without submit makes no request.
4. **Pagination**: Go to catalog page 2, click a card and close the modal, and the page is unchanged. Home then Catalog reloads page 2, not page 1.
5. **Modals and My Space**: Open My Space and the player modal, switch views, and nothing closes or reloads unexpectedly.

### Unit Tests

- `tests/GeneratorThumbnailTest.php`: index honored, NULL falls back, out-of-range falls back, bad URL falls back, malformed JSON gives null.
- `tests/GeneratorSetThumbnailTest.php`: owner success, guest (login check at the endpoint), non-owner 404, stale version 404, out-of-range index, scene without image, non-integer and negative index, published explainer with a video rejected.
- Credit invariants: wallet balance and ledger row count are identical before and after `set_thumbnail`.
- Migration test: `004` runs twice without error (follow the pattern of the existing migration tests, if any).

### Property-Based Tests

- Generate random scene lists (0 to 8 scenes, random image presence and URL validity) and random indexes. Assert that the result is the chosen scene's URL if and only if the index is in range and valid, otherwise the original function's result.
- Generate random `scene_index` values (negative, huge, strings, floats). Assert that `set_thumbnail` rejects every invalid value and never changes data.

### Integration Tests

- Full flow: generate a draft, illustrate scenes, choose scene 3, publish, then confirm the same URL in `explainers`, `search`, `my_space` and `explainer` detail.
- Browser flow (two profiles): Catalog, Home, publish elsewhere, Catalog, and the new explainer appears. Repeat with a lens and page 2.
- Browser flow: search, clear with backspace, select-all and delete, and the `x` button. Each restores the full catalog with no Enter, and the Network panel shows no `search` call after the clear.
- Loader: profile again after the fix and expect no per-frame paint, a 660px logo at a 1440px viewport, no overflow at 360px width, and no animation with reduced motion enabled.
