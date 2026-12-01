# Implementation Plan: Illustrated Scene Video

## Overview

Implementation is PHP 8.x (PDO, MySQL) plus plain HTML/CSS/JS, extending the completed spec `02b-video-search-and-studio`. The plan builds bottom-up: config and steering, the Gemini image client and the `image_prompt` contract, scene validation, media storage, the image service and endpoint action, then the pure JS helpers, the canvas renderer, the Illustrating step and the Studio button, and a final checkpoint with a manual browser checklist. Backend tests use PHPUnit with Eris (database tests in the `db` group) with fake Gemini transports and no live calls. JS helpers are checked by a throwaway Node script. Every change to a stylesheet or script bumps its `?v=` in `public/index.html` by 0.1 in the same change (done in task 8.4 for all changed files). Do not change the 20-credit charge, the upload endpoint, TTS or the recording code path.

## Tasks

- [x] 1. Configuration, steering and documentation
  - [x] 1.1 Add the image config accessors to `api/lib/config.php`
    - `config_gemini_image_model()` (default `gemini-3.1-flash-lite-image`, trimmed), `config_scene_images_enabled(?array $sources = null)` (unset or blank is true; `false`, `0`, `off`, `no` case-insensitive and trimmed is false; anything else is true), `config_scene_image_max_bytes()` (default 4194304, clamp 262144 to 8388608, non-numeric gives the default)
    - _Requirements: 1.1, 1.2, 1.3, 1.4_
  - [ ]* 1.2 Write `tests/ConfigSceneImagesTest.php`
    - **Property 15: The images-enabled flag parser**
    - **Validates: Requirements 1.2, 1.3**
    - Add example tests for the model default and trimming, and the byte clamp bounds and default
    - _Requirements: 1.1, 1.4_
  - [x] 1.3 Update steering, `.env.example`, `README.md` and `DEPLOY.md`
    - Edit `.kiro/steering/tech.md` exactly as listed under "Changes to `.kiro/steering/tech.md`" in `design.md`: default image model and `generateContent` with `responseModalities ["IMAGE"]` and 16:9, no Imagen, the explicit scene-image exception to the "no paid image generation" rule (one per request, owner of a paid draft, no extra credits, no ledger row, idempotent, Member rate limit, per-version cap `scene_count + 2`, never in the generate request, no automatic retry), scene fields `image_prompt` and `image_url`, and `public/uploads/scenes/`
    - Add `GEMINI_IMAGE_MODEL`, `SCENE_IMAGES_ENABLED`, `SCENE_IMAGE_MAX_BYTES` with placeholder values to `.env.example`
    - Document the three keys, the `public/uploads/scenes/` folder, and "no database migration needed" in `README.md` and `DEPLOY.md`
    - _Requirements: 1.5, 1.6, 1.7, 1.8, 13.4_

- [x] 2. Gemini image client and the `image_prompt` contract
  - [x] 2.1 Add `api/lib/gemini_image_prompt.php` and `gemini_generate_image` in `api/lib/gemini_client.php`
    - `SCENE_IMAGE_STYLE` constant and `gemini_image_build_prompt()` (strip control characters and delimiter look-alikes)
    - `gemini_generate_image(string $imagePrompt, ?callable $transport = null)`: reuse `gemini_post_generate` with model `config_gemini_image_model()`, `generationConfig.responseModalities ["IMAGE"]`, `imageConfig.aspectRatio "16:9"`, timeout 20 s, max response bytes `intdiv(config_scene_image_max_bytes() * 4, 3) + 65536`, log label `scene image` so the prompt is never logged; return `{ok, bytes, mime, status}`; strict base64 decode of the first `inlineData` or `inline_data` part; `skipped` without a key and without a network call; no Imagen model or `:predict` endpoint
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.7, 5.8, 5.9, 8.9_
  - [ ]* 2.2 Write `tests/GeminiImageClientTest.php`
    - **Property 9: Image response parsing round trip**
    - **Validates: Requirements 5.6**
    - Example tests: request URL names the image model and `:generateContent`; body has `responseModalities ["IMAGE"]` and aspect ratio `16:9`; the key appears only in the `x-goog-api-key` header; only style text and prompt are sent; timeout and size cap values; missing key returns `skipped` with zero transport calls; 429, 5xx, timeout and malformed bodies map to the right statuses; no `imagen` or `:predict` string in `api/lib/`
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.7, 5.8_
  - [x] 2.3 Add `image_prompt` to `api/lib/gemini_explainer_schema.php` and `api/lib/gemini_explainer_prompt.php`
    - Schema: `image_prompt` STRING with `maxLength` 300 (new constant `GEMINI_EXPLAINER_SCENE_IMAGE_PROMPT_MAX_LENGTH`), added to scene `required` and `propertyOrdering`
    - Prompt: require `gemini_image_prompt.php`; add rules that each scene has one concrete `image_prompt` for a beat of about 5 seconds, that all prompts form one cohesive set in `SCENE_IMAGE_STYLE`, and that no prompt asks for text, letters, numbers, captions or logos in the image
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5_
  - [ ]* 2.4 Update the prompt and schema tests
    - Assert the schema requires `image_prompt` with `maxLength` 300 and that the prompt contains the cohesion, style and no-text instructions and still contains the delimited topic and no API key
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5_

- [x] 3. Scene validation with image fields
  - [x] 3.1 Extend `generator_validate_scenes` and related code in `api/lib/generator_service.php`
    - Add constants `SCENE_IMAGE_PROMPT_MIN` 1, `SCENE_IMAGE_PROMPT_MAX` 300, `SCENE_IMAGE_URL_PATTERN`, `SCENES_MODE_GENERATED`, `SCENES_MODE_STORED`; signature `generator_validate_scenes(mixed $raw, string $mode = SCENES_MODE_STORED)`
    - Generated mode: `image_prompt` required through `generator_clean_text(..., 1, 300, false)`, `image_url` discarded to null. Stored mode: `image_prompt` optional (absent or null gives null), `image_url` optional and must match the pattern. Canonical scene always has the 8 keys `start, duration, heading, text, items, theme, image_prompt, image_url`
    - `generator_validate_output` calls generated mode; `generator_generate` stores the canonical scenes with no image call; `generator_load_owned` adds `scene_images_enabled` (`config_scene_images_enabled()` and an API key present)
    - _Requirements: 2.6, 2.7, 2.8, 2.9, 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 13.6_
  - [ ]* 3.2 Write `tests/SceneImageFieldsTest.php`
    - **Property 1: Image prompt acceptance**
    - **Property 2: Model-supplied image URLs never survive**
    - **Property 3: Stored image URL pattern**
    - **Property 4: Legacy scenes stay valid with null image fields**
    - **Property 5: Scene canonicalization is idempotent and round-trips through JSON**
    - **Validates: Requirements 2.6, 2.7, 2.8, 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8**
    - One Eris test per property, at least 100 iterations each, tagged `Feature: 02c-illustrated-scene-video, Property N: ...`
  - [x] 3.3 Update existing tests and fixtures for the new canonical form
    - Update `tests/SceneStructureTest.php`, `tests/SceneTimingTest.php`, `tests/SceneCanonicalTest.php`, `tests/SceneJsonRoundTripTest.php` (spec 02b Properties 1 to 5) to expect the 8-key canonical scene while keeping scene generators without image fields
    - Add `image_prompt` to every scene in generation test fixtures and fake model responses (generator generate, validate-output, atomic-charge tests); add an example that a response missing `image_prompt` creates no Draft and no ledger row, and that `generator_generate` makes zero image transport calls and stores a null `image_url`
    - Confirm the seeded-scenes test (`tests/SeededScenesValidTest.php`) passes in stored mode with no change to `sql/seed.sql`; add `scene_images_enabled` examples for each flag and key combination
    - _Requirements: 2.7, 2.9, 3.6, 3.8, 8.7, 13.6_

- [x] 4. Media storage for scene images
  - [x] 4.1 Add image helpers and extend `media_delete` in `api/lib/media.php`
    - `MEDIA_SCENE_SUBDIR`, `media_sniff_image`, `media_image_mime_ext`, `media_validate_scene_image` (declared MIME, sniffed type and extension must agree, `0 < length <= max`), `media_store_scene_image` (temp file, `LOCK_EX`, rename, random 32-hex name, cleanup on failure)
    - `media_delete` also honors `uploads/scenes/<32 hex>.(png|jpg|webp)`
    - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.7_
  - [ ]* 4.2 Write `tests/MediaSceneImageTest.php`
    - **Property 6: Image type sniffing**
    - **Property 7: Image validation and stored file names**
    - **Validates: Requirements 6.1, 6.2, 6.3**
    - Add an example that an unwritable root leaves no `.tmp-` file behind (Requirement 6.4)
  - [ ]* 4.3 Extend `tests/MediaDeleteSafetyTest.php`
    - **Property 8: Media deletion touches only the three safe path shapes**
    - **Validates: Requirements 6.7**
    - Generator includes near misses of the scenes shape (uppercase hex, 31 or 33 characters, `.gif`, trailing newline, `uploads/scenes/../x.png`)
  - [x] 4.4 Serve images, and delete scene images with their Draft
    - `public/uploads/.htaccess`: `AddType image/png .png`, `AddType image/jpeg .jpg .jpeg`, `AddType image/webp .webp`; keep script removal and the double-extension deny rule
    - `generator_delete_draft` in `api/lib/generator_service.php`: before the delete transaction, decode each version's `scenes_json`, collect `image_url` values that match the pattern, and delete them with `media_delete` after the commit together with the video and narration paths; a missing file never raises
    - Make sure generated files under `public/uploads/scenes/` are git-ignored the same way as `public/uploads/video/` (check `.gitignore`)
    - _Requirements: 6.5, 6.6, 6.8, 6.9_
  - [ ]* 4.5 Write tests for serving and deletion
    - `.htaccess` example test (three image types present, script handlers still removed, `x.php.png` pattern still denied)
    - DB example: deleting a Draft removes both referenced scene images and leaves a foreign file; publishing keeps the images
    - _Requirements: 6.5, 6.8, 6.9_

- [x] 5. Scene image service and endpoint action
  - [x] 5.1 Create `api/lib/scene_image_service.php`
    - Constants (12 per 60 s, 30-day version window, `+2` extra), `scene_image_available()`, and `scene_image_run(PDO $pdo, int $userId, array $body, ?callable $transport = null, ?string $webRoot = null)` following the 12 steps in `design.md`: input parse (400), `media_require_owned_uploadable` plus latest-version match plus index range (one 404 message), stored-mode decode, `existing`, `disabled` (flag false or no key), `no_prompt`, `rate_limit_take('img:u:<id>', 12, 60)` (429), `rate_limit_take('img:v:<id>:<version>', count + 2, 2592000)` (`limit_reached`), `gemini_generate_image`, `media_validate_scene_image`, `media_store_scene_image`, then one transaction with `SELECT ... FOR UPDATE`, set only that scene's `image_url`, re-validate, write, commit
    - Gemini is called before the transaction opens, a lost race deletes the new file and returns `existing`, any later failure deletes the stored file; no ledger or wallet code
    - _Requirements: 4.1, 4.3, 4.4, 4.5, 4.6, 4.7, 4.8, 4.9, 7.1, 7.2, 7.4, 7.5, 7.6, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.9, 13.1_
  - [x] 5.2 Wire `action=scene_image` in `api/explainers.php`
    - Add `scene_image` to the POST allow-list, require the session user (401) and `application/json` with the 4096-byte body cap, call `scene_image_run`, return `envelope_success`; add the final parameter `?callable $imageTransport = null` to `explainers_handle` and pass it through; update the header comment
    - _Requirements: 4.1, 4.2, 4.3, 4.10, 13.1, 13.2_
  - [ ]* 5.3 Write `tests/SceneImageServiceTest.php` (`#[Group('db')]`)
    - **Property 10: An existing image URL means no Gemini call and no change**
    - **Property 13: Scene image requests never touch credits**
    - **Property 14: Invalid scene image input is rejected before any work**
    - **Validates: Requirements 4.4, 4.8, 8.1, 8.5, 8.6**
    - Example tests: 401; 404 matrix (foreign, missing, published with video, no scenes, stale version, bad index, same message); success shape and the stored file; each failure status leaves `scenes_json` unchanged; `disabled` (flag false, missing key); `no_prompt`; the 13th call in 60 seconds gives 429 with no extra transport call; counters unchanged for `existing`, `disabled`, `no_prompt` and 404; logs contain neither key nor prompt; the transport can update the row from a second connection (lock not held during the call); a client-supplied user id is ignored
    - _Requirements: 4.2, 4.3, 4.5, 4.6, 4.7, 4.8, 4.9, 7.1, 8.2, 8.3, 8.5, 8.9_
  - [ ]* 5.4 Write `tests/SceneImageCapTest.php` (`#[Group('db')]`)
    - **Property 12: The per-version cap bounds Gemini calls**
    - **Validates: Requirements 8.4, 8.5**
  - [ ]* 5.5 Write `tests/SceneImageConcurrencyTest.php` and `tests/SceneImageConcurrencyWorker.php` (`#[Group('db')]`)
    - **Property 11: Concurrent persistence loses no image and changes only image URLs**
    - **Validates: Requirements 7.3, 7.4, 7.6**
    - Follow the `CreditConcurrencyTest` and `CreditConcurrencyWorker` pattern; at least 20 iterations; include the same-index race
    - _Requirements: 7.3, 7.4, 7.6_

- [x] 6. Checkpoint - backend complete
  - Ensure all tests pass (`vendor/bin/phpunit`, including `--group db` against the test database), ask the user if questions arise.

- [x] 7. Pure Studio helpers
  - [x] 7.1 Add the pure helpers to `public/js/studio.js` and export them
    - `KB_MAX_ZOOM` 1.12, `easeInOut`, `kenBurnsMode`, `kenBurnsTransform` (zoom_in, zoom_out, pan at zoom 1.1 with direction alternating by `floor(index / 3)`), `coverRect`, `fadeSeconds`, `crossfadeAlpha`, `missingSceneIndexes`, `progressText`, `runPool` (at most `limit` workers, one call per item, stops starting items after a worker returns `'stop'`)
    - Add them to the `api` object exported through `module.exports`; no DOM access in any of them
    - _Requirements: 8.8, 9.2, 9.3, 11.2, 11.3, 11.4, 11.5, 11.6, 11.13_
  - [ ]* 7.2 Write the throwaway Node script `tests/js/studio-helpers.check.js`
    - **Property 16: Cover-fit stays inside the image and fills the canvas**
    - **Property 17: Ken Burns motion is determined by index, bounded and smooth**
    - **Property 18: Crossfade alpha stays in range and rises**
    - **Property 19: The illustration pool never exceeds its limit and runs each scene once**
    - **Validates: Requirements 8.8, 9.3, 9.6, 11.1, 11.2, 11.3, 11.4, 11.5, 11.6**
    - Plain `node:assert`, a seeded LCG, at least 100 iterations per property, exit code 1 on failure; also example checks for `progressText` and `missingSceneIndexes`; run with `node tests/js/studio-helpers.check.js`
    - _Requirements: 11.13, 14.10_

- [x] 8. Illustrated renderer, Illustrating step and Studio button
  - [x] 8.1 Illustrated frame drawing in `public/js/studio.js`
    - Move the progress strip into `drawProgressStrip`; give `drawScene` an optional `alpha` multiplier (default 1, same output as before); add `drawCaptionBar` (paper fill, 4 px ink border, 8 px hard shadow, theme-colour heading label, text limited to 2 lines through `wrapLines`) and `drawImageScene` (cover-fit with `coverRect` and `kenBurnsTransform`, full 960x540 destination); add `drawFrame(ctx, scenes, images, t, total)` that draws the previous scene at progress 1 and then the current scene with `crossfadeAlpha`, uses a card for any scene whose image is missing, and draws the strip last
    - Add `loadSceneImages(scenes)` (same-origin `Image` via `Api.mediaUrl`, no `crossOrigin`, `decode()` when available, null on error or after 8 s); store the result in `session.images`; `onRenderClick` awaits it before `startRender`, and `startRender` and the static preview call `drawFrame`; keep the recording, pause, cancel, silent-video and upload code unchanged
    - _Requirements: 11.1, 11.7, 11.8, 11.9, 11.10, 11.11, 11.12, 12.1, 12.2, 12.3, 12.4, 12.5, 12.6_
  - [x] 8.2 Illustrate missing scenes in `public/js/studio.js`
    - `illustrateScenes(draft, { onProgress, onScene })` using `missingSceneIndexes`, `runPool(indexes, 2, worker)` and `Api.post('explainers', { action: 'scene_image' }, { id, version_number: draft.version, scene_index })`; write `image_url` into the scene on `ok` or `existing`; return `'stop'` on `disabled` and `limit_reached`; a rejected request counts as failed and never retries; export as `Studio.illustrateScenes`
    - Studio UI: "Illustrate missing scenes" button shown only when `draft.scene_images_enabled` and scenes are missing, disabled together with Render and Publish while illustrating, progress text in the status line, a closing message that names the failed count or the stop reason, preview redrawn after each image, note "Illustrations cost no extra credits."
    - _Requirements: 8.8, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 10.7, 10.8_
  - [x] 8.3 Illustrating step in `public/js/generator.js`
    - In `submitGeneration` keep the loader open after a successful generate; when `data.draft.scene_images_enabled` and scenes are missing, `await Studio.illustrateScenes(data.draft, { onProgress: window.showLoader })` so the loader shows "Illustrating scene N of M..."; hide the loader in `finally` on every path; open the Studio with the updated draft as before; skip the step entirely when images are disabled; never retry; `loader.js` stays unchanged
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.5, 9.6, 9.7, 9.8, 9.9, 9.10_
  - [x] 8.4 Styles and cache busting
    - Add a small rule in `public/css/styles.css` only if the new button needs styling beyond `.studio-actions .auth-btn`
    - Bump `?v=` by 0.1 in `public/index.html` for each changed file only: `js/studio.js` (currently 1.1), `js/generator.js` (currently 1.2), and `css/styles.css` (currently 6.2) if it changed; read the current values first
    - Confirm `public/` contains no Gemini URL, API key or style text
    - _Requirements: 13.3, 13.5_

- [x] 9. Final checkpoint - full suite and manual browser checklist
  - Ensure all tests pass: `vendor/bin/phpunit`, `vendor/bin/phpunit --group db`, and `node tests/js/studio-helpers.check.js`. Ask the user if questions arise.
  - Manual browser checklist (Chrome or Edge, then Firefox or Safari if available), with `GEMINI_API_KEY` set and `SCENE_IMAGES_ENABLED` unset:
    - Generate an explainer. The loader shows "Generating your explainer...", then "Illustrating scene 1 of N..." up to N. The network panel shows `scene_image` requests with at most 2 in flight, one per scene, and no retries. The balance dropped by 20 only.
    - The Studio opens with an illustrated preview. Images contain no text. Render video: scenes zoom in, zoom out and pan in turn, crossfade for about 0.4 to 0.5 s, the caption bar shows heading and text, the progress bar runs along the bottom edge, and the narration stays in sync.
    - The recording works (canvas not tainted), uploads, shows the saved `<video controls>` and publishes. Reload the published explainer in the player and confirm it plays with images.
    - Stop the server request for one scene (offline throttle or a bad model name for one run). That scene renders as the coloured card and the others as images. "Illustrate missing scenes" appears, works once per click, and no request is sent without a click.
    - Reopen a draft from My Space Drafts that has missing images and use the button. Set `SCENE_IMAGES_ENABLED=false`: generate again, confirm there is no illustrating step, no `scene_image` call and an all-card video.
    - Confirm the `GEMINI_IMAGE_MODEL` default works against the live account (one real image call); if it is rejected, set `GEMINI_IMAGE_MODEL` and note the working name in `README.md`.
    - Delete a draft and confirm its files are gone from `public/uploads/scenes/`; confirm the ledger shows no rows for images.
    - Check that the card-only video (all images missing) matches the previous look apart from the crossfade.

- [x] 10. Scene images in a folder per explainer (Change 1)
  - [x] 10.1 Switch the URL pattern and storage to `uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>`
    - In `api/lib/media.php` define `MEDIA_SCENE_URL_PATTERN` once (`\Auploads/scenes/(?=[^/]{1,120}/)[a-z0-9]+(?:-[a-z0-9]+)*/v[1-9][0-9]{0,2}-scene-[1-9][0-9]?(?:-[0-9a-f]{8})?\.(?:png|jpg|webp)\z`, see `design.md`), add `media_scene_slug_valid`, and use the pattern in `media_delete` in place of the old flat scenes regex (the old shape is dropped, not kept)
    - Rewrite `media_store_scene_image($bytes, $ext, $slug, $version, $sceneNumber, $webRoot)`: validate slug, version 1 to 999 and scene number 1 to 99; `mkdir` the Scene_Folder if missing; temp file inside that folder; claim the plain name with `link()` (fallback: suffixed name through `rename()`); use the `-<8 hex>` name when the plain name exists; remove the temp file on every failure; validate the returned path against the pattern
    - Point `SCENE_IMAGE_URL_PATTERN` in `api/lib/generator_service.php` at the same pattern (reuse `MEDIA_SCENE_URL_PATTERN`, confirm `media.php` is loaded before use) so stored-mode validation accepts only the new shape
    - _Requirements: 3.4, 6.3, 6.4, 6.7, 15.1, 15.2, 15.4, 15.5, 15.7_
  - [x] 10.2 Pass the slug through the image service
    - In `api/lib/scene_image_service.php` select `slug` for the owned explainer id with a prepared statement; if `media_scene_slug_valid` is false return `unavailable` before any rate-limit hit or Gemini call; call `media_store_scene_image(..., $slug, $version, $scene_index + 1, $webRoot)`; ignore any client slug or file name
    - _Requirements: 15.1, 15.3, 15.6_
  - [x] 10.3 Delete the folder with its draft
    - Add `media_remove_scene_folder(string $slug, ?string $webRoot = null)` (valid slug only, real directory directly under `uploads/scenes/`, silenced `rmdir`, never recursive, never a glob)
    - In `generator_delete_draft` read the explainer's `slug` before the delete, delete referenced images after the commit as today, then call `media_remove_scene_folder($slug)`; a missing file or a non-empty folder never raises
    - _Requirements: 6.8, 15.8, 15.10_
  - [x] 10.4 Confirm `.htaccess` coverage of subfolders
    - Re-read `public/uploads/.htaccess` and confirm no rule is anchored to one directory level; leave the file unchanged unless a rule fails to cover `uploads/scenes/<slug>/x.png`, and do not add per-folder `.htaccess` files
    - _Requirements: 6.5, 15.9_
  - [x] 10.5 Update existing tests for the old hex shape
    - Update `tests/MediaSceneImageTest.php` (Properties 6 and 7: new signature of `media_store_scene_image`, path inside the slug folder, plain name versus 8-hex suffix when the file exists, extension from the sniffed type only)
    - Update `tests/SceneImageFieldsTest.php` (Property 3: new-shape accept and reject lists, including the old flat shape, uppercase, doubled or edge hyphens, slug over 120, leading-zero numbers, bad suffix, traversal, backslash, trailing newline) and fix every fixture that builds an `image_url` in the old shape
    - Update `tests/SceneImageServiceTest.php`, `tests/SceneImageCapTest.php`, `tests/SceneImageConcurrencyTest.php` and its worker so expected paths use the slug folder; assert same-index parallel requests leave exactly one referenced file and never delete the winner's file
    - Update `tests/SeededScenesValidTest.php` and any other test that asserts `uploads/scenes/<32 hex>` (search `tests/` for `uploads/scenes`)
    - _Requirements: 3.4, 6.3, 6.4, 14.3, 15.1, 15.2, 15.5_
  - [ ]* 10.6 Write the `media_delete` safety property test for the new shape
    - **Property 8 (updated): Media deletion touches only the three safe path shapes**
    - **Validates: Requirements 6.7, 14.4, 15.4, 15.5**
    - Extend `tests/MediaDeleteSafetyTest.php`: generated valid new-shape paths are removed; the old flat shape, near misses (other folder depth, uppercase slug, bad suffix, `..` segments, absolute path, backslash, NUL byte, trailing newline) leave every file on disk unchanged; a decoy file outside `uploads/scenes/<slug>/` is never touched; no directory is ever removed by `media_delete`
    - _Requirements: 6.7, 14.4_
  - [ ]* 10.7 Write `tests/MediaSceneFolderTest.php`
    - **Property 21: Draft deletion removes only the validated folder and only when empty**
    - **Validates: Requirements 6.8, 15.8**
    - Examples: folder created on first write; draft delete removes its images and the empty folder; a foreign file inside the folder keeps the folder; sibling folders untouched; invalid slugs (`..`, uppercase, slash, empty) change nothing; publish leaves the folder and images in place; `.htaccess` rules cover a nested path (Requirement 15.9)
    - _Requirements: 6.8, 15.7, 15.8, 15.9, 15.10_

- [x] 11. Thumbnail URL in lists, search, My Space and detail (Change 2, backend)
  - [x] 11.1 Add `generator_thumbnail_url(?string $scenesJson): ?string` in `api/lib/generator_service.php`
    - Decode, take scene 0, return its `image_url` only when it matches `SCENE_IMAGE_URL_PATTERN`; null for invalid JSON, empty list, missing or invalid value; never throws
    - _Requirements: 16.2, 16.3_
  - [x] 11.2 Return `thumbnail_url` from every list
    - Catalog `explainers_list` and `explainers_detail` in `api/explainers.php`, `search_direct` and `search_semantic` in `api/lib/search_service.php`, `generator_my_space` in `api/lib/generator_service.php`: add `v.scenes_json` to the existing prepared SELECT of the latest (detail: returned) version, map it with the helper, drop the raw JSON from the item, keep all existing fields, make no Gemini call; update the item-shape comment at the top of `search_service.php`
    - _Requirements: 16.1, 16.2, 16.3, 16.4_
  - [ ]* 11.3 Write `tests/ThumbnailUrlTest.php`
    - **Property 20: Thumbnail URL derivation**
    - **Validates: Requirements 16.2, 16.3**
    - Eris generators over scenes JSON (valid first image, no image, old flat shape, invalid string, malformed JSON, empty list, null); DB examples (`db` group) that the catalog list, direct search, semantic search (fake embedding transport), My Space and detail return `thumbnail_url` for a seeded row with a new-shape first image and null otherwise, and that existing item fields are unchanged
    - _Requirements: 16.1, 16.2, 16.3, 16.4, 14.1_

- [x] 12. Card thumbnails, poster and CSS (Change 2, frontend)
  - [x] 12.1 Render the thumbnail in `public/js/cards.js`
    - Replace the `card-band` and `card-marker` code with a frame that holds `<img class="card-thumb" alt="" loading="lazy">` (`src` from `Api.mediaUrl(item.thumbnail_url)`) when `thumbnail_url` is set, else one neutral `card-thumb card-thumb--empty` placeholder with no text; on image `error` swap in the placeholder; remove the `Video` / `Text only` marker and the per-lens band class; keep the lens badge
    - _Requirements: 16.5, 16.6, 16.7_
  - [x] 12.2 Poster in `public/js/player.js`
    - Set `video.poster = Api.mediaUrl(d.thumbnail_url)` when the detail response has `thumbnail_url`; set no poster otherwise
    - _Requirements: 16.8_
  - [x] 12.3 CSS and cache busting
    - In `public/css/styles.css` remove `.card-band--*` and `.card-marker*`, add `.card-thumb` (16:9, `object-fit: cover`, ink bottom border) and `.card-thumb--empty` (paper background); check `myspace.js` and `search.js` for use of the removed classes
    - Bump `?v=` by 0.1 in `public/index.html` for each changed file only, reading current values first (at the time of writing: `css/styles.css` 6.3, `js/cards.js` 1, `js/player.js` 1, plus `js/myspace.js` or `js/search.js` only if edited)
    - _Requirements: 16.5, 16.6, 16.7, 16.9_

- [x] 13. Documentation for the seed image format
  - [x] 13.1 Document the format in `README.md` and `DEPLOY.md`
    - State: seed `image_url` form `uploads/scenes/<slug>/v<version>-scene-<n>.<ext>` (and the 8-hex suffix variant), `<slug>` equal to the explainer's slug, files at `public/uploads/scenes/<slug>/...`, the old flat shape is invalid, scene files are not in Git, and a scene without `image_url` is valid and shows the neutral placeholder; update the earlier note about `public/uploads/scenes/` to mention per-explainer folders
    - Confirm `.gitignore` already ignores `public/uploads/scenes/` content at any depth
    - _Requirements: 17.1, 17.2, 17.3, 17.4_

- [x] 14. Final checkpoint - folders, thumbnails and manual checklist
  - Ensure all tests pass: `vendor/bin/phpunit`, `vendor/bin/phpunit --group db`, and `node tests/js/studio-helpers.check.js`. Ask the user if questions arise.
  - Manual checklist (after the user imports their seed and image files):
    - A seeded explainer with `uploads/scenes/<slug>/v1-scene-1.<ext>` shows that image as its card thumbnail in the catalog, in search results (direct and semantic) and in My Space; the card has no `Video` or `Text only` marker and no lens colour band, and the lens badge is still shown.
    - A card whose first scene has no image shows the neutral paper placeholder, the same for all three lenses.
    - The player modal shows the first scene image as the video poster before play.
    - Generate a new explainer: the images land in `public/uploads/scenes/<slug>/v1-scene-<n>.<ext>`; clear one scene's `image_url` in the database and illustrate it again: the new file has the 8-hex suffix and the browser shows the new picture.
    - Delete a draft: its image files and its now-empty `public/uploads/scenes/<slug>/` folder disappear; a folder with a foreign file inside stays.
    - Open an image URL in a nested folder directly: it is served with the right image type, and a `.php` file placed there is not executed.
    - Check the page source: `?v=` values were raised only for changed files.

- [x] 15. Config, database factory, log helper and steering (Change 3)
  - [x] 15.1 Add `db_connect_new()` to `api/lib/db.php`
    - Extract the connection code of `db()` into `db_connect_new(): PDO` (same DSN and options, same generic `RuntimeException`); `db()` keeps its static cache and calls it once
    - _Requirements: 19.1_
  - [x] 15.2 Add the log config accessors to `api/lib/config.php` and `.env.example`
    - `config_app_log_enabled(?array $sources = null)` (same parser as `config_scene_images_enabled`, default true) and `config_app_log_path()` (`APP_LOG_PATH` or `<project root>/logs/log.txt`); add `APP_LOG_ENABLED=true` and `APP_LOG_PATH=` placeholders to `.env.example`
    - _Requirements: 20.2_
  - [x] 15.3 Create `api/lib/app_log.php`
    - `app_log`, `app_log_sanitize` and `app_log_prepare_dir` as in the Change 3 section of `design.md`: one JSON line per event, redaction by key name and by value pattern, `prompt` cut to 80 characters, binary data logged as a size, 1 MB rotation to `log.1.txt`, deny-all `.htaccess` and empty `index.html` created when missing, everything wrapped so it never throws or prints
    - _Requirements: 20.1, 20.3, 20.4, 20.6, 20.7, 20.8_
  - [x] 15.4 Create `logs/.htaccess` and update ignore, bundle and manifest
    - `logs/.htaccess` with `Require all denied` (Apache 2.4 syntax only); `.gitignore`: `logs/*` and `!logs/.htaccess`; add `logs/.htaccess` (and nothing else of `logs/`) to `scripts/make-bundle.php` and `deploy/bundle-manifest.json`; update `tests/DeploymentBundleTest.php` so it asserts the bundle contains `logs/.htaccess` and no other `logs/` file, and that `logs/.htaccess` has `Require all denied`
    - _Requirements: 20.5, 22.7_
  - [x] 15.5 Add the steering line to `.kiro/steering/tech.md`
    - Under the scene illustration guardrails add: a paid image is never deleted after Gemini returns it, and failures are logged to the server log file (`logs/log.txt`), never with secrets
    - _Requirements: 22.6_
  - [ ]* 15.6 Write `tests/AppLogTest.php` and `tests/ConfigAppLogTest.php`
    - **Property 25: The log never contains secrets**
    - **Property 26: The log respects its size cap and never throws**
    - **Validates: Requirements 20.1, 20.6, 20.7, 20.8**
    - Eris generators for contexts that embed fake keys (`AIza...`), emails and session ids; examples for rotation to `log.1.txt`, disabled flag writes nothing, unwritable and invalid paths do not throw, the directory gets `.htaccess` and `index.html`, config defaults and parsing
    - _Requirements: 20.2, 20.3, 20.4, 22.4, 22.5_

- [x] 16. Keep the paid image, reconnect, recover and log (Change 3)
  - [x] 16.1 Rewrite step 12 of `scene_image_run` in `api/lib/scene_image_service.php`
    - Add the optional `?callable $pdoFactory = null` parameter (default `db_connect_new`) and the `reason` key to every result; add `recovered` to `SCENE_IMAGE_STATUSES`
    - Add `scene_image_persist`, `scene_image_is_connection_error` and `scene_image_reason`; remove the `finally` and every `media_delete` call from the file (a lost race returns `existing` with the winner's URL and leaves our file); run `SELECT 1` before the write and use a new connection from the factory when it fails; retry the persist step once on a connection-class error with a new connection and no new Gemini call; at most two attempts; a final failure returns `unavailable` with `db_write_failed: <class> <SQLSTATE or code>` and keeps the file
    - Keep the rule that the Gemini call and the file write happen before any transaction and that no lock is held during the call
    - _Requirements: 7.4, 7.5, 18.1, 18.2, 18.3, 19.2, 19.3, 19.4, 21.1, 21.2, 21.3_
  - [x] 16.2 Add Recovery before the rate limits
    - Read the slug right after the stored scenes are decoded; add `scene_image_find_orphan` (newest by `filemtime`, name must match `MEDIA_SCENE_URL_PATTERN` and the prefix `v<version>-scene-<n>`, bytes must sniff to the extension); when found, attach it through `scene_image_persist` and return `recovered`; no Gemini call and no `rate_limit_take`; if the write fails, fall through to the normal path
    - _Requirements: 19.5, 19.6, 19.7, 8.4_
  - [x] 16.3 Log every step with `app_log`
    - Events `request`, `early_return`, `recovered`, `gemini_result`, `validation`, `stored`, `db_check`, `db_reconnect`, `db_write_attempt`, `final` on channel `scene_image`; in `api/lib/gemini_client.php` log `image_failed` on channel `gemini` with the HTTP status and the error body cut to 300 characters; make sure no context holds a key, an email, a session id, raw bytes or more than 80 characters of a prompt
    - _Requirements: 20.9, 20.10, 20.11, 8.9_
  - [x] 16.4 Pass `reason` through `api/explainers.php`
    - Return the service array unchanged in `envelope_success`; update the header comment; no other endpoint change
    - _Requirements: 21.1, 21.3_
  - [ ]* 16.5 Write `tests/SceneImageKeepFileTest.php` (`#[Group('db')]`)
    - **Property 22: A paid image survives any persist failure**
    - **Validates: Requirements 18.1, 18.3, 20.9, 21.1**
    - Fake transport and a PDO subclass that throws at `beginTransaction`, at the `SELECT ... FOR UPDATE`, at the `UPDATE` and at `commit`; assert the file exists, `scenes_json` is unchanged, the log has the exception class, `reason` is set, and the source of `scene_image_service.php` contains no `media_delete`
    - _Requirements: 18.1, 18.3, 22.1_
  - [ ]* 16.6 Write `tests/SceneImageReconnectTest.php` (`#[Group('db')]`)
    - **Property 23: A dead connection is replaced and the write succeeds**
    - **Validates: Requirements 19.2, 19.3, 19.4**
    - A PDO subclass that throws error 2006 on `query('SELECT 1')` or on the first `beginTransaction`; the factory returns the real test connection; assert `ok`, one factory call, one transport call; a non-connection error does not call the factory a second time and returns `unavailable`
    - _Requirements: 19.2, 19.3, 19.4, 22.2_
  - [ ]* 16.7 Write `tests/SceneImageRecoveryTest.php` (`#[Group('db')]`)
    - **Property 24: Recovery attaches an existing file for free**
    - **Validates: Requirements 19.5, 19.6, 8.4**
    - Eris generators for file sets (right name, wrong scene number, wrong version, bad bytes, suffix variants, different mtimes); assert `recovered`, the newest valid file, zero transport calls and unchanged `xit_ai_search_rate_limit` rows; an example that a lost race keeps both files
    - _Requirements: 19.5, 19.6, 22.3_
  - [ ]* 16.8 Update existing scene image tests
    - Update `tests/SceneImageServiceTest.php`, `tests/SceneImageCapTest.php`, `tests/SceneImageConcurrencyTest.php` and its worker for the `reason` key, the `recovered` status, and the rule that no stored file is deleted after a lost race (replace "exactly one file remains" by "the referenced file exists and no file was removed"); a failed Gemini call still consumes the cap and `recovered` and `existing` do not
    - _Requirements: 8.4, 18.2, 14.5, 14.6, 14.8_

- [x] 17. Browser console log, `recovered` handling and documentation (Change 3)
  - [x] 17.1 Add console logging and `recovered` to `illustrateScenes` in `public/js/studio.js`
    - Prefix `[xplain-it illustrate]`; one `console.groupCollapsed` per run; `console.info` per scene request (scene index, start time) and per response (status, reason, image_url, duration in ms); `console.warn` for every non-success status and every rejected request; `console.table` summary and `console.groupEnd` at the end (also when a worker throws); treat `recovered` like `ok` and `existing`; show the `reason` in the closing Studio message for failed scenes; log no prompt text
    - Bump `?v=` of `js/studio.js` by 0.1 in `public/index.html` (read the current value first)
    - _Requirements: 19.8, 21.4, 21.5, 21.6, 21.7_
  - [x] 17.2 Document the log, recovery and cap reset in `README.md` and `DEPLOY.md`
    - Add a "Scene image troubleshooting" section: `logs/log.txt` location and how to read it in the Hostinger file manager, `APP_LOG_ENABLED` and `APP_LOG_PATH`, the 1 MB rotation, the `recovered` status, and the cap reset statement `DELETE FROM xit_ai_search_rate_limit WHERE subject_key = 'img:v:<explainer id>:<version>';`
    - _Requirements: 19.9, 20.2, 20.5_

- [x] 18. Final checkpoint - paid-image fix and manual Hostinger checklist
  - Ensure all tests pass: `vendor/bin/phpunit`, `vendor/bin/phpunit --group db`, and `node tests/js/studio-helpers.check.js`. Ask the user if questions arise.
  - Manual checklist (on Hostinger after uploading the new files):
    - Unblock the stuck draft: delete its cap row in phpMyAdmin with `DELETE FROM xit_ai_search_rate_limit WHERE subject_key = 'img:v:<explainer id>:<version>';`, then reopen the draft and click "Illustrate missing scenes". Any file already in `public/uploads/scenes/<slug>/` is attached as `recovered` with no Gemini call.
    - Generate an explainer. Open the browser console: a collapsed `[xplain-it illustrate]` group shows one request and one response per scene and a final table with status, reason and duration.
    - Open `logs/log.txt` in the Hostinger file manager and confirm the lines `request`, `gemini_result`, `validation`, `stored`, `db_check`, `db_write_attempt` and `final` per scene, with no API key, email or session id.
    - Confirm the images are saved in `public/uploads/scenes/<slug>/` and the scenes show them in the Studio preview.
    - Confirm that `https://<site>/logs/log.txt` (or the path of the project root on the web) returns 403 or 404.
    - If a scene still fails, copy its `reason` from the console and the matching `db_write_attempt` line from the log; the file stays on disk and the next click recovers it.

## Notes

- Tasks marked with `*` are optional test sub-tasks and can be skipped for a faster MVP. Core implementation tasks are never optional.
- Each task references specific requirements for traceability. Properties 1 to 15 are PHP (Eris, 100 iterations minimum, concurrency at least 20); Properties 16 to 19 run in the Node script.
- Tasks 1 to 9 are completed history and are kept as written. Tasks 10 to 14 amend that work: they replace the flat `uploads/scenes/<32 hex>` file shape with per-explainer folders (the old shape is dropped), add `thumbnail_url` and remove the card video/text marker. Where a completed task text mentions the flat shape, tasks 10 to 14 take precedence.
- Tasks 15 to 18 fix the production bug where paid images were deleted after a silent database write failure. Where an earlier task says the stored file is deleted on a lost race or a failed write (tasks 5.1, 5.3, 10.5), tasks 15 to 18 take precedence: a paid image is never deleted.
- No database migration is added. Per-version image call counts use the existing `xit_ai_search_rate_limit` table.
- The 20-credit charge, `upload_video`, TTS and the `MediaRecorder` code path stay unchanged. Image calls never happen inside `generate`.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1"] },
    { "id": 1, "tasks": ["1.2", "1.3", "2.1", "3.1", "4.1"] },
    { "id": 2, "tasks": ["2.2", "2.3", "3.2", "3.3", "4.2", "4.3", "4.4"] },
    { "id": 3, "tasks": ["2.4", "4.5", "5.1"] },
    { "id": 4, "tasks": ["5.2"] },
    { "id": 5, "tasks": ["5.3", "5.4", "5.5"] },
    { "id": 6, "tasks": ["6"] },
    { "id": 7, "tasks": ["7.1"] },
    { "id": 8, "tasks": ["7.2", "8.1"] },
    { "id": 9, "tasks": ["8.2"] },
    { "id": 10, "tasks": ["8.3"] },
    { "id": 11, "tasks": ["8.4"] },
    { "id": 12, "tasks": ["9"] },
    { "id": 13, "tasks": ["10.1", "11.1"] },
    { "id": 14, "tasks": ["10.2", "10.3", "10.4", "11.2"] },
    { "id": 15, "tasks": ["10.5", "10.6", "10.7", "11.3", "12.1", "12.2"] },
    { "id": 16, "tasks": ["12.3", "13.1"] },
    { "id": 17, "tasks": ["14"] },
    { "id": 18, "tasks": ["15.1", "15.2", "15.3", "15.4", "15.5"] },
    { "id": 19, "tasks": ["15.6", "16.1"] },
    { "id": 20, "tasks": ["16.2", "16.3", "16.4"] },
    { "id": 21, "tasks": ["16.5", "16.6", "16.7", "16.8", "17.1", "17.2"] },
    { "id": 22, "tasks": ["18"] }
  ]
}
```
