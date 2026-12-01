# Bugfix Requirements Document

## Introduction

Four related defects affect the xplain it! frontend and explainer generation flow.

- **Loader.** The full-page loader shown during video generation animates with visible lag, and its logo is too small. It should be up to 1.5x larger.
- **Thumbnail.** The explainer thumbnail is picked automatically by the server (`generator_thumbnail_url` in `api/lib/generator_service.php` uses the scenes). After generation the creator cannot choose which generated slide (scene) becomes the thumbnail.
- **Catalog refresh.** Switching Catalog to Home and back to Catalog shows stale content. `views.js` only toggles the `hidden` attribute on already rendered DOM, and `search.js` loads the catalog once, when the script starts. Nothing reloads it when the Catalog view is re-entered, so a stale grid, page, filter, or search result stays on screen. Explainers published in the meantime do not appear.
- **Clearing search.** Emptying the search input leaves the previous search results on screen. The full catalog only returns after pressing Enter on the empty field, because `search.js` handles an empty query only on form submit.

## Bug Analysis

### Current Behavior (Defect)

1.1 WHEN the full-page loader is visible during video generation THEN the system animates the logo laggily (dropped frames, stutter)

1.2 WHEN the full-page loader is visible THEN the system renders the logo at a fixed maximum width of 440px, with no larger size available

1.3 WHEN a video has been generated for a draft THEN the system picks the thumbnail automatically from the scenes and gives the creator no way to choose a different generated slide

1.4 WHEN the user switches from Catalog to Home and then back to Catalog THEN the system shows the previously rendered catalog content without reloading it, so new or changed explainers are missing

1.5 WHEN the user deletes the whole text in the search input (by backspace, select-and-delete, or the clear button) THEN the system keeps showing the previous search results instead of the full catalog until the user presses Enter on the empty field

### Expected Behavior (Correct)

2.1 WHEN the full-page loader is visible during video generation THEN the system SHALL animate it smoothly, using only compositor-friendly animation (transform and opacity, no layout or paint-heavy work), with the animation pausing when `prefers-reduced-motion: reduce` is set

2.2 WHEN the full-page loader is visible THEN the system SHALL render the logo up to 1.5x larger than today (maximum width 660px, still capped by `86vw` on small screens) without overflowing the viewport

2.3 WHEN a video has been generated for a draft THEN the system SHALL let the creator choose the thumbnail from the generated scenes that have an image, save the choice with the draft's version (additive migration in `sql/migrations/` for any new column, ownership and login checked server-side, scene index validated), and use the chosen scene for `thumbnail_url` in the catalog, search results, My Space, and the player

2.4 WHEN the user switches from Catalog to Home and then back to Catalog THEN the system SHALL reload the catalog from the server for the current filter and search state, so the grid shows current data

2.5 WHEN the user clears the whole search input THEN the system SHALL load and show the full catalog (page 1, honoring the active lens filter) without requiring Enter

### Unchanged Behavior (Regression Prevention)

3.1 WHEN the loader is shown and hidden by `showLoader(message)` and `hideLoader()` THEN the system SHALL CONTINUE TO display the given message, lock page scroll through `body.is-loading`, and set `aria-hidden` correctly

3.2 WHEN the creator makes no thumbnail choice, or a version already exists without one THEN the system SHALL CONTINUE TO use the existing automatic thumbnail (first scene with a valid `image_url`), and `thumbnail_url` SHALL stay null when no scene has an image

3.3 WHEN the thumbnail is chosen THEN the system SHALL CONTINUE TO spend no extra credits, make no Gemini call, and write no extra ledger row

3.4 WHEN a request to set a thumbnail comes from a guest, a non-owner, or names a scene that does not exist or has no image THEN the system SHALL CONTINUE TO leave data unchanged and return a JSON error envelope (`{ "ok": false, "error": "..." }`)

3.5 WHEN the user submits a non-empty search, uses a lens filter, a tag link, or a `?q=` URL THEN the system SHALL CONTINUE TO run the direct SQL search first, with embeddings only as the fallback

3.6 WHEN the user types a partial, non-empty query THEN the system SHALL CONTINUE TO leave the search to the explicit submit and SHALL NOT trigger a search (and no embedding call) on each keystroke

3.7 WHEN the user paginates the catalog or search results THEN the system SHALL CONTINUE TO keep the current page without being reset by the refresh behavior

3.8 WHEN the user opens My Space or the video player modal THEN the system SHALL CONTINUE TO show them on top of the current view, and returning to Catalog SHALL NOT close or disturb an open modal
