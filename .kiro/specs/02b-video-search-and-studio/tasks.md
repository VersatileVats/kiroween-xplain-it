# Implementation Plan: Video Search and Studio

## Overview

Implementation is PHP 8.x (PDO, MySQL) plus plain HTML/CSS/JS, replacing parts of `02-landing-and-generator` as described in `requirements.md`. The plan builds bottom-up: SQL migration and seed, config and the embedding service, the Gemini client and prompt/schema changes, the generator service (scenes, publish, delete), media/upload, search dispatch, the explainers endpoint actions, then the frontend (grid, modal, player, Studio, My Space), then removal of superseded code and verification. Backend tests use PHPUnit with Eris against the MySQL test database, with fake Gemini transports and no live calls except the existing `live` group. Every change to a stylesheet or script bumps its `?v=` in `public/index.html` by 0.1 in the same change.

## Tasks

- [x] 1. Additive schema migration and schema.sql
  - [x] 1.1 Write `sql/migrations/001_video_search_and_studio.sql`
    - One `information_schema`-guarded `ALTER TABLE` per column (`xit_explainers.embedding_json`; `xit_explainer_versions.video_script`, `scenes_json`, `narration_path`), each skipped when the column already exists
    - A repeatable `UPDATE` that copies `media_path` into `narration_path` and clears `media_path` for rows where `media_path LIKE 'uploads/narration/%'` and `narration_path IS NULL`
    - No `DELIMITER`, procedure, trigger, event, `CREATE DATABASE`, or `USE`; must pass `sql_lint()`
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.7_
  - [x] 1.2 Add the same four columns to `sql/schema.sql`'s `CREATE TABLE IF NOT EXISTS` statements
    - _Requirements: 1.6_
  - [x] 1.3 Update `deploy/bundle-manifest.json` and `sql/README.md`
    - List the migration file in `manual_import_sql`; document import order for fresh vs. existing installs and the Vats public-password warning
    - _Requirements: 1.8, 1.9, 2.10, 16.6_
  - [x] 1.4 Write `tests/MigrationIdempotencyTest.php`
    - Scratch-database import of schema + migration + seed twice; assert no error, unchanged row counts, and the legacy `media_path` copy runs exactly once
    - _Requirements: 1.3, 1.5, 17.5_

- [x] 2. Seed rewrite around Vats
  - [x] 2.1 Rewrite `sql/seed.sql`
    - `INSERT IGNORE` Vats (`xit_users`, precomputed `password_hash()` literal, no plain password anywhere), his wallet (balance 100), and his `welcome_grant` ledger row, all keyed on unique columns
    - `INSERT IGNORE` plus a repair `UPDATE ... WHERE creator_user_id IS NULL` to set `creator_user_id` to Vats on the 9 explainers
    - `INSERT ... ON DUPLICATE KEY UPDATE` for the 9 versions, each with a rich `summary`, `body`, `video_script`, and canonical `scenes_json` (4 to 8 scenes, durations summing to 27.0-33.0s, themes from the allowed set)
    - Keep existing tag inserts; keep every derived-table join `COLLATE utf8mb4_unicode_ci`; stay under 2 MB and pass `sql_lint()`
    - _Requirements: 2.1, 2.2, 2.3, 2.5, 2.6, 2.7, 2.9_
  - [x] 2.2 Write `tests/SeedIdempotencyReconciliationTest.php`
    - **Property 14: Re-seeding Vats is a no-op regardless of prior spending**
    - **Validates: Requirements 2.4, 2.8, 17.5**
  - [x] 2.3 Write `tests/SeededScenesValidTest.php`
    - Every seeded `scenes_json` and `video_script` passes the same validator written in task 5
    - _Requirements: 17.6_

- [x] 3. Config additions
  - [x] 3.1 Add config accessors to `api/lib/config.php`
    - `config_gemini_embedding_model()`, `config_embedding_dimensions()`, `config_search_similarity_threshold()`, `config_media_max_video_bytes()`, each with the documented default and clamp
    - Add the four new keys with placeholder values to `.env.example`, and flip `NARRATION_ENABLED` default documentation to `true`
    - _Requirements: 16.2_
  - [x] 3.2 Write unit tests for the new config accessors
    - Unset, blank, valid, out-of-range (clamped) cases for each accessor
    - _Requirements: 16.2_

- [x] 4. Embedding service
  - [x] 4.1 Implement `api/lib/embedding_service.php`: `embedding_validate_vector`, `embedding_encode`, `embedding_decode`
    - Pure; reject non-list, wrong length, non-finite entries; encode rounds to 6 decimals; decode returns null on any malformed input
    - _Requirements: 3.4, 17.4_
  - [x] 4.2 Write property tests
    - **Property 6: Embedding vector validation accepts exactly well-formed vectors**
    - **Validates: Requirements 3.4**
  - [x] 4.3 Write `tests/EmbeddingJsonRoundTripTest.php`
    - **Validates: Requirements 17.4** (round-trip of `embedding_encode`/`embedding_decode`)
  - [x] 4.4 Implement `embedding_cosine` and `embedding_rank` in `api/lib/embedding_service.php`
    - Cosine: bounded, symmetric, scale-invariant, null for zero vector or length mismatch
    - Rank: threshold filter, sort by similarity desc/title/id, cap at limit, order-independent of input
    - _Requirements: 4.5, 4.6_
  - [x] 4.5 Write property tests
    - **Property 7: Cosine similarity is bounded, symmetric and scale invariant**
    - **Validates: Requirements 17.3**
  - [x] 4.6 Write property tests
    - **Property 8: Semantic ranking keeps only matches at or above the threshold, ordered and capped**
    - **Validates: Requirements 4.5, 17.3**
  - [x] 4.7 Implement `embedding_document_text` and `embedding_for_explainer` in `api/lib/embedding_service.php`
    - Document text from title/tags/summary/body truncated to 2000 chars; `embedding_for_explainer` loads the row, calls the Gemini client (task 5), validates, writes `embedding_json` with a prepared `UPDATE`, returns false on any failure without throwing
    - _Requirements: 3.2, 3.5, 3.6_
  - [x] 4.8 Write unit tests for `embedding_document_text` and `embedding_for_explainer`
    - Truncation boundary; failure paths return false and leave the row unchanged
    - _Requirements: 3.2, 3.6_

- [x] 5. Gemini client: embeddings, and explainer prompt/schema for scenes
  - [x] 5.1 Add `gemini_embed_text` to `api/lib/gemini_client.php`
    - POST to `models/<model>:embedContent`, `taskType` and `outputDimensionality` from config, key only in the header, one attempt, 8s timeout, 64KB cap, reusing `gemini_http_post`; returns `{ok, vector, status}` with the existing status vocabulary
    - _Requirements: 3.1, 3.3, 15.1_
  - [x] 5.2 Write tests with fake transports for `gemini_embed_text`
    - Success, timeout, 429, 5xx, malformed JSON map to the right statuses; key never appears in the built request outside the header; `RETRIEVAL_QUERY` vs `RETRIEVAL_DOCUMENT` task type is sent correctly
    - _Requirements: 3.1, 3.2, 3.3, 15.1_
  - [x] 5.3 Rewrite `api/lib/gemini_explainer_schema.php` and `gemini_explainer_prompt.php`
    - Schema: object with `title`, `summary`, `body`, `tags[]`, `video_script`, `scenes[]` (each `start`, `duration`, `heading`, `text`, `items[]`, `theme` enum)
    - Prompt: topic stays in the delimited data block; instructs plain text only, body 150-250 words, video_script ~75 spoken words, 5-6 scenes summing to 30s
    - _Requirements: 5.1, 5.2_
  - [x] 5.4 Write a prompt-construction unit test
    - Prompt contains the delimited topic and no API key; schema matches the documented shape
    - _Requirements: 5.1, 5.2_

- [x] 6. Generator service: scene validation and extended output validation
  - [x] 6.1 Implement `generator_validate_scenes` in `api/lib/generator_service.php`
    - Structural bounds (count 4-8; per-scene duration/heading/text/items/theme); timing rule (start tolerance 0.2, total 27.0-33.0); canonicalization (recomputed starts, rounded to 1 decimal)
    - _Requirements: 5.4, 5.5, 5.6, 5.7_
  - [x] 6.2 Write property tests
    - **Property 1: Scene list acceptance is exactly the conjunction of structural rules**
    - **Validates: Requirements 5.4, 5.5**
  - [x] 6.3 Write property tests
    - **Property 2: Scene timing acceptance**
    - **Validates: Requirements 5.6**
  - [x] 6.4 Write property tests
    - **Property 3: Scene canonicalization is idempotent and contiguous**
    - **Validates: Requirements 5.7**
  - [x] 6.5 Write property tests
    - **Property 5: Scenes JSON round-trips through storage**
    - **Validates: Requirements 5.10**
  - [x] 6.6 Extend `generator_validate_output` to require `body`, `video_script`, and `scenes`, reusing `generator_clean_text` bounds (body 300-1800, video_script 150-700) and `generator_validate_scenes`
    - Reject HTML tags and stray control characters as the existing helper already does
    - _Requirements: 5.3, 5.8, 5.9_
  - [x] 6.7 Write property tests
    - **Property 4: Text fields reject HTML and stray control characters, accept clean text**
    - **Validates: Requirements 5.3, 5.8**

- [x] 7. Generator service: generate, narrate, publish, delete, my_space
  - [x] 7.1 Update `generator_generate` in `api/lib/generator_service.php`
    - Keep validate/rate-limit/replay/duplicate-title/balance steps; call the new schema; on success run TTS against `video_script` with the existing time budget; store `body`, `video_script`, canonical `scenes_json`, `narration_path`, `media_path = NULL`, and the 20-credit debit in one transaction, keyed as before
    - _Requirements: 5.9, 6.1, 6.2, 6.3, 6.4, 6.5, 6.6_
  - [x] 7.2 Write property tests
    - **Property 9: An invalid generation response never creates a draft or a ledger row**
    - **Validates: Requirements 5.9, 6.2, 6.3, 6.4**
  - [ ] 7.3 Implement `generator_narrate` in `api/lib/generator_service.php`
    - Own-Draft-or-published check; requires scenes and no existing narration; rate limited 3/60s; synthesizes once, charges nothing
    - _Requirements: 6.7, 6.8_
  - [x] 7.4 Write unit tests for `generator_narrate`
    - Not owned -> 404; narration disabled -> 503; already has narration -> no-op or 409 per chosen message; success stores `narration_path`
    - _Requirements: 6.7, 6.8_
  - [x] 7.5 Update `generator_publish` in `api/lib/generator_service.php`
    - Require `media_path` when the version has `scenes_json`; publish legacy no-scene drafts unchanged; on success delete the narration file, clear `narration_path`, then call `embedding_for_explainer` in a try/catch that swallows failure; idempotent on an already-published own explainer
    - _Requirements: 9.1, 9.2, 9.3, 9.4, 9.5_
  - [x] 7.6 Write `tests/GeneratorPublishRulesTest.php`
    - Scenes + no media -> 409; after media set -> publishes; legacy no-scenes draft publishes without video; double publish is idempotent with no second embedding call
    - _Requirements: 9.1, 9.2, 9.3, 9.4_
  - [x] 7.7 Implement `generator_delete_draft` in `api/lib/generator_service.php`
    - Owner-and-draft-status check; deletes tags/versions/explainer in one transaction; deletes the two media files after commit; never calls `credit_apply`
    - _Requirements: 14.2, 14.3, 14.4, 14.5_
  - [x] 7.8 Write property tests
    - **Property 13: Draft deletion is owner-scoped and atomic, with no credit effect**
    - **Validates: Requirements 14.2, 14.3, 14.5, 17.8**
  - [x] 7.9 Implement `generator_my_space` and extend `generator_load_owned` in `api/lib/generator_service.php`
    - `created`/`drafts` tabs query by `creator_user_id` and status; `collaborated` returns an empty page; `generator_load_owned` adds `video_script`, `scenes`, `narration_path`, `has_video`, `has_scenes`, `has_narration`
    - _Requirements: 13.6, 13.7, 13.8, 13.14, 13.15_
  - [x] 7.10 Write `tests/MySpaceEndpointTest.php`
    - `my_space` and `draft` return only the session user's rows for each tab; `collaborated` is always empty; a foreign or missing draft id returns 404 for `action=draft`
    - _Requirements: 13.6, 13.7, 13.8, 13.14, 13.15, 17.10_

- [x] 8. Media service: video upload validation and storage
  - [x] 8.1 Implement `media_sniff_video`, `media_validate_video_head`, `media_video_mime_ext` in `api/lib/media.php`
    - Allow-list `video/mp4`/`video/webm` ignoring codec parameters; signature check (`ftyp` at offset 4 for mp4, EBML `1A 45 DF A3` for webm); size cap enforced before full read
    - _Requirements: 8.5, 8.6, 8.7_
  - [x] 8.2 Write property tests
    - **Property 10: Video upload validation accepts exactly a well-typed, well-signed, size-bounded body**
    - **Validates: Requirements 8.5, 8.6, 8.7**
  - [x] 8.3 Implement `media_require_owned_uploadable`, `media_store_video_stream`, `media_attach_video` in `api/lib/media.php`
    - Ownership/state check (draft owned by user, or `media_path` NULL); stream-to-temp-file-then-rename with a random 32-hex name under `uploads/video/`; attach updates `media_path` and deletes the prior video file after the DB write
    - _Requirements: 8.1, 8.3, 8.4, 8.8, 8.9, 8.10_
  - [x] 8.4 Write property tests
    - **Property 11: Stored upload file names never depend on client input**
    - **Validates: Requirements 8.8**
  - [x] 8.5 Extend `media_delete` in `api/lib/media.php` to also match `uploads/video/<hex>.(mp4|webm)`
    - _Requirements: 8.14_
  - [x] 8.6 Write property tests
    - **Property 12: Media deletion only ever touches the two safe path shapes**
    - **Validates: Requirements 8.14**
  - [x] 8.7 Update `public/uploads/.htaccess`
    - Serve `.mp4` as `video/mp4` and `.webm` as `video/webm`; keep script execution disabled
    - _Requirements: 8.13_

- [x] 9. Search service: remove the catalog matcher, add embedding fallback
  - [x] 9.1 Remove `gemini_search_match`, `gemini_filter_items`, `gemini_result`, `gemini_log_failure` and their only-used constants from `api/lib/gemini_client.php`; delete `api/lib/gemini_search_prompt.php`, `api/lib/gemini_search_schema.php`, `api/lib/merge.php`
    - Remove `search_ai_candidates`, `search_ai`, `search_ai_rate_limit_take` and the `merge.php` require from `api/lib/search_service.php`
    - _Requirements: 4.11_
  - [x] 9.2 Write `tests/GeminiSearchRemovedTest.php`
    - Grep-style assertion that the removed symbols and files no longer exist under `api/lib/`
    - _Requirements: 4.11_
  - [x] 9.3 Implement `search_semantic` in `api/lib/search_service.php`
    - Cheap existence check for any embedded published explainer; rate limit key `emb:<subject>` (10/60s); embed the query (`RETRIEVAL_QUERY`); load up to 500 newest published rows with embeddings; rank via `embedding_rank` with the configured threshold and cap 20; every `Throwable` maps to `unavailable`
    - _Requirements: 4.3, 4.4, 4.5, 4.6, 4.7, 4.8_
  - [x] 9.4 Write `tests/SearchDispatchTest.php`
    - A direct match makes zero embedding calls; zero direct matches makes exactly one embedding call; a rate-limited subject makes zero calls; the embedding request body contains only the query text, never catalog data
    - _Requirements: 4.1, 4.2, 4.3, 4.7, 17.9_
  - [x] 9.5 Update `search_direct` and `search_run` in `api/lib/search_service.php`
    - `search_direct` adds `has_video` and `source`/`score`; `search_run` dispatches to `search_direct` then, only on zero rows, `search_semantic`; lens filtering, totals and the 20-item cap stay as in Spec 02
    - _Requirements: 4.9, 4.10, 4.13_
  - [x] 9.6 Write/update `tests/SearchServiceDbTest.php` and `tests/SearchServiceDegradationTest.php`
    - Replace AI-candidate fixtures with embedding fixtures; assert `ai_status` values `skipped`, `ok`, `rate_limited`, `unavailable`, `invalid_response`; assert no ledger row is ever created by search
    - _Requirements: 4.4, 4.8, 4.13_

- [x] 10. Explainers endpoint: new and changed actions
  - [x] 10.1 Update the catalog list and detail handlers in `api/explainers.php`
    - List adds `total` and per-item `has_video`; detail adds `video_script` and `has_video`; both stay published-only
    - _Requirements: 10.4, 11.6_
  - [x] 10.2 Add `action=my_space`, `action=draft`, and remove `action=my_draft` in `api/explainers.php`
    - `my_space` requires a session user, validates `tab`/`limit`/`offset`, calls `generator_my_space`; `draft` requires ownership and returns the full Draft shape or 404
    - _Requirements: 13.6, 13.14, 13.15_
  - [x] 10.3 Add `action=narrate`, `action=upload_video`, `action=delete_draft` in `api/explainers.php`
    - `narrate` and `delete_draft` are JSON POST actions calling the task 7 functions; `upload_video` reads the raw body (capped by `Content-Length` and a streaming cap), skips the JSON content-type check, and calls the task 8 functions
    - _Requirements: 6.7, 8.1, 8.2, 8.11, 14.1, 15.2, 15.3_
  - [x] 10.4 Write/update `tests/ExplainersGenerateEndpointTest.php` and add `tests/ExplainersUploadEndpointTest.php`, `tests/MyDraftRemovedTest.php`
    - End-to-end envelope checks for each new/changed action, including the 401/404/415/400/413/429 upload error mapping and that `my_draft` is gone
    - _Requirements: 6.7, 8.2, 8.4, 8.5, 8.6, 8.7, 8.11, 13.13, 17.10_

- [x] 11. Checkpoint: backend tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 12. Embedding backfill script
  - [x] 12.1 Implement `scripts/backfill-embeddings.php` using `embedding_backfill` from `api/lib/embedding_service.php`
    - CLI-only guard; `--force`, `--limit=N`, `--pause-ms=N` options; prints only processed/failed/skipped counts, never the API key
    - _Requirements: 3.7, 3.8, 3.9, 3.10, 3.11_
  - [x] 12.2 Write `tests/EmbeddingBackfillScriptTest.php`
    - Non-CLI guard; a second run without `--force` makes no Gemini call for already-embedded rows; `--force` re-embeds
    - _Requirements: 3.9, 3.10_

- [x] 13. Frontend: shared modal and card grid
  - [x] 13.1 Implement `public/js/modal.js`
    - `Modal.open({ title, className, onClose })`: dialog semantics, focus trap, Escape, backdrop click, scroll lock, focus return
    - _Requirements: 11.7, 11.8_
  - [x] 13.2 Implement `public/js/cards.js`
    - `Cards.renderGrid(container, items, { onOpen, renderActions })` as buttons with `textContent` only; `Cards.renderPager(container, { page, pages, onPage })`
    - _Requirements: 10.1, 10.2, 10.3, 10.8, 10.9_
  - [x] 13.3 Add card-grid, pager, and modal CSS to `public/css/styles.css`
    - `.card-grid` 3/2/1 columns at the documented breakpoints; `.card`, `.card-band`, `.pager`, `.modal-*` using existing tokens; honor `prefers-reduced-motion`
    - Bump `?v=` for `styles.css` in `index.html`
    - _Requirements: 10.1, 16.5_

- [x] 14. Frontend: catalog grid, pagination, and search updates
  - [x] 14.1 Rewrite the catalog/results rendering in `public/js/search.js` to use `Cards`/pager
    - `limit=6`/`offset` requests for the catalog; client-side 6-per-page slicing of up to 20 search results; reset to page 1 on query/lens/Try change; stale-response guard kept
    - Rename `source` labels to "Direct match"/"Semantic match", drop the reason line, remove any `ai_status` notice
    - Remove the `#explainer-detail` rendering code and the vertical `result-list` build function
    - _Requirements: 4.12, 10.1, 10.2, 10.3, 10.5, 10.6, 10.7, 10.9, 10.10_
  - [x] 14.2 Bump `?v=` for `search.js` in `index.html`; remove the now-unused `#explainer-detail` section from `index.html`
    - _Requirements: 10.10, 16.4_

- [x] 15. Frontend: player modal
  - [x] 15.1 Implement `public/js/player.js`
    - `Player.open(id, opener)`: loads detail, 16:9 media area (`<video controls preload="metadata" playsinline>` or "No video yet" placeholder), version tabs, summary/body/transcript sections, loading and error states
    - Uses `Modal` for dialog behavior; pauses and unloads the video on close
    - _Requirements: 11.1, 11.2, 11.3, 11.4, 11.5, 11.7, 11.8, 11.9, 11.10_
  - [x] 15.2 Wire card clicks in `search.js` and `myspace.js` (task 17) to `Player.open`
    - _Requirements: 10.8, 11.1_
  - [x] 15.3 Add `player.js?v=1` to `index.html` and player CSS to `styles.css` (bump `?v=`)
    - _Requirements: 16.4_

- [x] 16. Frontend: Studio
  - [x] 16.1 Implement the pure helpers in `public/js/studio.js`: `Studio.pickMimeType`, `Studio.sceneAt`, `Studio.scaleTimeline`
    - MIME order: mp4 variants, then webm vp9/opus, vp8/opus, webm; scale factor clamped 0.6-1.6
    - _Requirements: 7.3, 7.6_
  - [x] 16.2 Implement `Studio.open(draft, balance)`: unsupported-browser state, canvas setup, scene drawing with `fillText` only
    - Capability check disables rendering with a named message when `MediaRecorder` or `captureStream` is missing
    - _Requirements: 7.1, 7.2, 7.5, 7.7_
  - [x] 16.3 Implement recording: `MediaRecorder` over the canvas stream (+ audio stream when a narration exists), progress bar, cancel, visibility-change abort
    - _Requirements: 7.4, 7.8, 7.9, 7.10_
  - [x] 16.4 Implement upload and post-upload states: `Api.upload('explainers', {action:'upload_video', id}, blob, blob.type)`, saving indicator, success swap to `<video controls>`, retry-upload-on-failure keeping the Blob, render-again, retry-narration button
    - _Requirements: 7.11, 7.12, 7.13, 7.14, 7.15, 7.16_
  - [x] 16.5 Wire `generator.js`: replace `renderPreview`/`showPreview` with `Studio.open`; remove `resumeDraft`, the draft notice, and the `my_draft` call
    - _Requirements: 6.9, 6.10, 6.11, 13.13_
  - [x] 16.6 Add `Api.upload` and `Api.mediaUrl` to `public/js/api.js`
    - _Requirements: 15.7, 16.3_
  - [x] 16.7 Add `studio.js?v=1` to `index.html`, Studio CSS to `styles.css` (bump `?v=` for both edited files and the new ones)
    - _Requirements: 16.4_

- [x] 17. Frontend: My Space
  - [x] 17.1 Implement `public/js/myspace.js`
    - `#my-space` section toggle on hash change and header link; tablist with roving tabindex; Created-by-Me via `Cards.renderGrid` with "Add video" action; Collaborated empty state; Drafts rows with Open/Publish/Delete and video-status text
    - Guest opening `#my-space` falls back to the catalog and opens the Sign In / Join dialog
    - Delete uses a `Modal`-based confirm with the no-refund text; on success removes the row without touching the balance
    - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5, 13.9, 13.10, 13.11, 13.12, 14.6, 14.7_
  - [x] 17.2 Add the "My Space" header link to `public/js/auth.js` for Members only
    - _Requirements: 13.1_
  - [x] 17.3 Add the `#my-space` section markup to `index.html`, `myspace.js?v=1`, and My Space CSS to `styles.css` (bump `?v=` for edited files)
    - _Requirements: 16.4_

- [x] 18. Frontend: landing cleanup and copy
  - [x] 18.1 Remove `#landing-cta` and its handler from `index.html`; delete `public/js/landing.js` and its `<script>` tag
    - _Requirements: 12.1, 12.2_
  - [x] 18.2 Update the Landing_Intro copy in `index.html` to describe 30-second video explainers and the preview-and-approve generation step
    - _Requirements: 12.3_

- [x] 19. Checkpoint: full test suite and manual verification
  - Ensure all tests pass, ask the user if questions arise.
  - Perform the manual Studio verification checklist from the design (MIME selection branches, scene drawing at 4/6/8 scenes, cancel-on-hide, retry-upload, the three Studio states) in at least one Chromium-based and one other browser.

- [x] 20. Documentation updates
  - [x] 20.1 Update `README.md` and `DEPLOY.md`
    - Document the four new config keys, the migration step for existing installs, and how to run `scripts/backfill-embeddings.php`
    - _Requirements: 16.6_

## Notes

- Tasks marked with `*` are optional test sub-tasks and can be skipped for a faster MVP; core implementation tasks are never optional.
- Each task references specific requirement numbers for traceability; property-based test sub-tasks also name their design-document property number and are tagged `Feature: 02b-video-search-and-studio, Property N: <text>` in code.
- Checkpoints (tasks 11 and 19) ensure incremental validation before moving to the next layer.
- Task 9 removes code before task 9's own tests are added in the same task group, keeping the repository buildable at every checkpoint.
- No JS test runner is introduced; Studio/grid/modal/My Space behavior that cannot be expressed as a pure PHP property is covered by the manual checklist in task 19, per the design's testing strategy.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "1.2", "1.3"] },
    { "id": 1, "tasks": ["1.4"] },
    { "id": 2, "tasks": ["2.1"] },
    { "id": 3, "tasks": ["2.2", "2.3"] },
    { "id": 4, "tasks": ["3.1"] },
    { "id": 5, "tasks": ["3.2", "4.1"] },
    { "id": 6, "tasks": ["4.2", "4.3", "4.4"] },
    { "id": 7, "tasks": ["4.5", "4.6", "4.7"] },
    { "id": 8, "tasks": ["4.8", "5.1"] },
    { "id": 9, "tasks": ["5.2", "5.3"] },
    { "id": 10, "tasks": ["5.4", "6.1"] },
    { "id": 11, "tasks": ["6.2", "6.3", "6.4", "6.5", "6.6"] },
    { "id": 12, "tasks": ["6.7", "7.1"] },
    { "id": 13, "tasks": ["7.2", "7.3"] },
    { "id": 14, "tasks": ["7.4", "7.5"] },
    { "id": 15, "tasks": ["7.6", "7.7"] },
    { "id": 16, "tasks": ["7.8", "7.9"] },
    { "id": 17, "tasks": ["7.10", "8.1"] },
    { "id": 18, "tasks": ["8.2", "8.3"] },
    { "id": 19, "tasks": ["8.4", "8.5"] },
    { "id": 20, "tasks": ["8.6", "8.7", "9.1"] },
    { "id": 21, "tasks": ["9.2", "9.3"] },
    { "id": 22, "tasks": ["9.4", "9.5"] },
    { "id": 23, "tasks": ["9.6", "10.1"] },
    { "id": 24, "tasks": ["10.2", "10.3"] },
    { "id": 25, "tasks": ["10.4"] },
    { "id": 26, "tasks": ["11"] },
    { "id": 27, "tasks": ["12.1", "13.1"] },
    { "id": 28, "tasks": ["12.2", "13.2"] },
    { "id": 29, "tasks": ["13.3"] },
    { "id": 30, "tasks": ["14.1"] },
    { "id": 31, "tasks": ["14.2"] },
    { "id": 32, "tasks": ["15.1"] },
    { "id": 33, "tasks": ["15.2", "15.3"] },
    { "id": 34, "tasks": ["16.1"] },
    { "id": 35, "tasks": ["16.2"] },
    { "id": 36, "tasks": ["16.3"] },
    { "id": 37, "tasks": ["16.4"] },
    { "id": 38, "tasks": ["16.5", "16.6"] },
    { "id": 39, "tasks": ["16.7", "17.1"] },
    { "id": 40, "tasks": ["17.2", "17.3"] },
    { "id": 41, "tasks": ["18.1"] },
    { "id": 42, "tasks": ["18.2"] },
    { "id": 43, "tasks": ["19"] },
    { "id": 44, "tasks": ["20.1"] }
  ]
}
```
