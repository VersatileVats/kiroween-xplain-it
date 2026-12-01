# Requirements Document

## Introduction

Spec 02b is a corrective and extending spec that sits between `02-landing-and-generator` and the collaboration work (Spec 03). It aligns the code with the updated steering files (`product.md`, `tech.md`, `structure.md`). Four things change:

1. **Database and seed.** An additive, idempotent, phpMyAdmin-compatible migration adds `embedding_json`, `video_script`, `scenes_json` (and one supporting column, `narration_path`). The seed is rebuilt around the demo member `Vats`, who owns all 9 seeded explainers, each with rich written text and a 30-second scene script.
2. **Embedding search.** The Gemini chat-model catalog matcher is removed. Search is SQL first and free. Only when SQL finds nothing does the Search_Service embed the query with `gemini-embedding-001` and rank stored embeddings by cosine similarity in PHP.
3. **30-second video generator.** One structured Gemini response returns the written explainer, a narration script, and timed scenes. Gemini TTS makes the voiceover on the server. The browser draws the scenes on a 16:9 canvas, records canvas and audio with `MediaRecorder`, and uploads the file. The 20-credit charge stays atomic and idempotent.
4. **Catalog grid, player and My Space.** The vertical card list becomes a 3-column grid (6 per page). Clicking a card opens a 16:9 video player modal with text below. A new **My Space** view has the tabs Created by Me, Collaborated (placeholder), and Drafts.

### What this spec supersedes from Spec 02

| Spec 02 item | Status in 02b |
| --- | --- |
| Requirement 1.7 and 1.8 (landing call-to-action that scrolls to search) | Removed. The "Find an explainer" button and `landing.js` are deleted. |
| Requirement 2.2 (catalog item uses the vertical result-list layout) | Replaced by the 3-column grid (Requirement 10). |
| Requirement 4.2 (`ai_status` unchanged from Spec 01) | Replaced. `ai_status` is kept but now describes the embedding fallback (Requirement 4). |
| Requirement 10 (script, summary, tags; the script is stored in `body`) | Replaced. Generation returns body and video script separately, plus scenes (Requirements 5 and 6). |
| Requirement 11 (optional narration audio stored in `media_path`) | Replaced. `media_path` now holds the video; narration moves to `narration_path` (Requirements 1 and 6). |
| Requirement 12 (inline preview card with an `<audio>` element and Publish) | Replaced by the Studio modal (Requirements 7 and 9). |
| Requirement 13 (draft-resume notice and `my_draft` action) | Replaced by My Space Drafts. The notice and the `my_draft` action are removed (Requirement 13). |
| Requirements 3, 5, 6, 7, 8 (lens filter, generation offer, guest gate, generator panel, request id) | Kept, with the changes listed in the requirements below. |
| Requirement 9 (atomic 20-credit debit) | Kept unchanged. |

Out of scope: collaboration forms and requests, PHP emails, the activity panel, the leaderboard and daily CRON, "Explain It Back", the Side Quest, real AI video models (Veo), and AI image generation. The Collaborated tab is a placeholder that returns an empty list.

## Glossary

- **Backend**: The PHP 8.x JSON endpoints in `api/*.php` and helpers in `api/lib/`.
- **Frontend**: The HTML, CSS and JavaScript served from `public/`.
- **Migration_File**: The plain-SQL file `sql/migrations/001_video_search_and_studio.sql` that upgrades an existing database.
- **Schema_File**: `sql/schema.sql`, the fresh-install schema.
- **Seed_File**: `sql/seed.sql`.
- **Vats**: The demo member with username `Vats`, email `vats@xplainit.test`, and a seeded password hash.
- **Explainer**: A row in `xit_explainers` with one or more versions in `xit_explainer_versions`.
- **Draft**: An Explainer with `status = 'draft'`. Its creator already paid the generation cost.
- **Published_Explainer**: An Explainer with `status = 'published'`.
- **Scene**: One timed visual segment of the video: `start`, `duration`, `heading`, `text`, `items`, `theme`.
- **Scenes_JSON**: The JSON array of Scenes stored in `xit_explainer_versions.scenes_json`.
- **Video_Script**: The roughly 30-second narration text stored in `xit_explainer_versions.video_script`.
- **Narration_File**: The WAV voiceover made by Gemini TTS and stored under `public/uploads/narration/`. Its path is `xit_explainer_versions.narration_path`.
- **Video_File**: The MP4 or WebM recorded in the browser and stored under `public/uploads/video/`. Its path is `xit_explainer_versions.media_path`.
- **Embedding_Service**: The helpers in `api/lib/embedding_service.php` (vector validation, cosine similarity, ranking, storage, backfill).
- **Embedding_Vector**: A list of finite floats of the configured dimension, stored as JSON in `xit_explainers.embedding_json`.
- **Similarity_Threshold**: The minimum cosine similarity for a semantic match. Config key `SEARCH_SIMILARITY_THRESHOLD`, default `0.60`.
- **Search_Service**: `api/lib/search_service.php`.
- **Generator_Service**: `api/lib/generator_service.php`.
- **Media_Service**: `api/lib/media.php`.
- **Credit_Service**: `api/lib/credit_service.php`, the only code path that changes a wallet balance.
- **Studio**: The Frontend modal that renders, records, uploads and publishes a Draft's video.
- **Player_Modal**: The Frontend modal that plays a Published_Explainer's video and shows its text.
- **Catalog_Grid**: The Frontend card grid used for the catalog, search results, and My Space lists.
- **My_Space**: The member-only Frontend view with the tabs Created by Me, Collaborated and Drafts.
- **Backfill_Script**: `scripts/backfill-embeddings.php`, a CLI script.
- **Request_Id**: The client-generated idempotency token for one generation, as defined in Spec 02.
- **Envelope**: The JSON response shape `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`.
- **Member**: A logged-in user. **Guest**: a visitor without a session user.

## Requirements

### Requirement 1: Additive Schema Migration

**User Story:** As the project owner, I want an importable, repeatable upgrade script, so that I can update the live database through phpMyAdmin without losing data.

#### Acceptance Criteria

1. THE Migration_File SHALL add the column `embedding_json` (type JSON, nullable) to `xit_explainers`.
2. THE Migration_File SHALL add the columns `video_script` (TEXT, nullable), `scenes_json` (JSON, nullable) and `narration_path` (VARCHAR(255), nullable) to `xit_explainer_versions`.
3. WHEN a column from criterion 1 or 2 already exists, THE Migration_File SHALL skip that column and leave all rows unchanged, so that importing the file twice produces no error and no data change.
4. THE Migration_File SHALL detect existing columns with `information_schema.COLUMNS` and run each `ALTER TABLE` through a prepared statement, with no stored procedure, trigger, event, `DELIMITER`, `CREATE DATABASE`, or `USE` statement.
5. WHEN the Migration_File runs on a database whose `xit_explainer_versions.media_path` begins with `uploads/narration/` and whose `narration_path` is NULL, THE Migration_File SHALL copy that path into `narration_path` and set `media_path` to NULL.
6. THE Schema_File SHALL define the same four columns, so that a fresh install and a migrated database have the same structure.
7. THE Migration_File SHALL pass the existing `sql_lint()` checks and stay under 2 MB.
8. THE `deploy/bundle-manifest.json` SHALL list the Migration_File in `manual_import_sql`.
9. THE `sql/README.md` SHALL state the import order: `schema.sql` then `seed.sql` for a fresh install, and the Migration_File then `seed.sql` for an existing install.

### Requirement 2: Seed Refresh Around the Vats Account

**User Story:** As a reviewer, I want the demo database to open with a known member who owns nine rich explainers, so that I can see the whole product without creating content first.

#### Acceptance Criteria

1. THE Seed_File SHALL create the user Vats with username `Vats`, display name `Vats`, email `vats@xplainit.test`, and a `password_hash` value that is a precomputed `password_hash()` output.
2. THE Seed_File SHALL NOT contain the plain-text password anywhere, including in comments.
3. WHEN the Seed_File runs, THE Seed_File SHALL create a wallet for Vats with balance 100 and one ledger row with `entry_type = 'welcome_grant'`, `amount = 100`, `resulting_balance = 100`, `reference_type = 'user'`, `reference_id` equal to the Vats user id, and `idempotency_key = 'welcome_grant'`.
4. WHEN the Seed_File runs more than once, THE Seed_File SHALL leave exactly one Vats user, one Vats wallet and one `welcome_grant` ledger row, and SHALL leave the Vats wallet balance unchanged even when Vats has spent credits since the first run.
5. THE Seed_File SHALL set `creator_user_id` to the Vats user id on all 9 seeded explainers, including rows that already exist with `creator_user_id` NULL.
6. THE Seed_File SHALL give each seeded version a `summary` of 20 to 300 characters, a `body` of 600 to 1800 characters that can be read without the video, a `video_script` of 150 to 700 characters, and a `scenes_json` that satisfies the Scene rules in Requirement 5.
7. THE Seed_File SHALL leave `embedding_json`, `media_path` and `narration_path` NULL on seeded rows.
8. WHEN the Seed_File runs again, THE Seed_File SHALL restore the seeded `summary`, `body`, `video_script` and `scenes_json` values for the 9 seeded versions and SHALL NOT change any other row.
9. THE Seed_File SHALL use `INSERT IGNORE` or `ON DUPLICATE KEY UPDATE` keyed on unique columns, SHALL add `COLLATE utf8mb4_unicode_ci` to every derived-table join on a literal, and SHALL pass `sql_lint()`.
10. THE `sql/README.md` and `DEPLOY.md` SHALL state that the Vats password is public and that a public production deployment must change it or remove the Vats user.

### Requirement 3: Embedding Generation, Storage and Backfill

**User Story:** As the project owner, I want every published explainer to carry a stored embedding, so that semantic search never has to re-embed the catalog.

#### Acceptance Criteria

1. THE Backend SHALL call the Gemini embedding endpoint with the model from `GEMINI_EMBEDDING_MODEL` (default `gemini-embedding-001`) and `outputDimensionality` from `GEMINI_EMBEDDING_DIMENSIONS` (default 768), sending the API key only in the `x-goog-api-key` header.
2. THE Embedding_Service SHALL build the document text for an Explainer from its title, tags, summary and body, truncated to 2000 characters, and SHALL request task type `RETRIEVAL_DOCUMENT`.
3. THE Embedding_Service SHALL request task type `RETRIEVAL_QUERY` when embedding a search query.
4. IF an embedding response is not a list of finite numbers whose length equals the configured dimension, THEN THE Embedding_Service SHALL reject the vector and report an invalid response.
5. WHEN an Explainer is published, THE Generator_Service SHALL compute the Embedding_Vector after the status change is committed and store it in `xit_explainers.embedding_json`.
6. IF the embedding call fails when an Explainer is published, THEN THE Generator_Service SHALL still publish the Explainer, leave `embedding_json` NULL, and log the failure category without the API key.
7. WHEN the Backfill_Script runs, THE Backfill_Script SHALL embed each Published_Explainer whose `embedding_json` is NULL, one at a time, and print the counts of processed, failed and skipped rows.
8. WHERE the `--force` option is given, THE Backfill_Script SHALL re-embed Published_Explainers that already have an embedding.
9. IF the Backfill_Script is started outside the command line, THEN THE Backfill_Script SHALL exit without touching the database or calling Gemini.
10. WHEN the Backfill_Script runs a second time without `--force`, THE Backfill_Script SHALL make no Gemini call for rows that already have an embedding.
11. THE Backend SHALL NOT compute embeddings for the catalog during a search request.

### Requirement 4: SQL-First Search with Embedding Fallback

**User Story:** As a learner, I want search to be free and fast, and to still find related explainers when the words do not match, so that I generate only when something is truly missing.

#### Acceptance Criteria

1. WHEN a search request arrives, THE Search_Service SHALL first run the direct SQL match over published explainers' title, tags and latest-version summary, using prepared statements and making no Gemini call.
2. WHEN the direct match returns at least one explainer, THE Search_Service SHALL make no embedding call and SHALL report `ai_status` as `skipped`.
3. WHEN the direct match returns zero explainers before any lens filter, THE Search_Service SHALL take one embedding rate-limit hit for the subject and then embed the query text.
4. IF the embedding rate limit of 10 requests per rolling 60 seconds per subject is exceeded, THEN THE Search_Service SHALL make no embedding call, return an empty result list, and report `ai_status` as `rate_limited`.
5. WHEN the query is embedded, THE Search_Service SHALL compute cosine similarity against every stored Embedding_Vector of a Published_Explainer, keep matches whose similarity is at least the Similarity_Threshold, order them by similarity descending then title then id, and return at most 20.
6. THE Search_Service SHALL load at most the 500 newest Published_Explainers that have an Embedding_Vector for ranking.
7. THE Search_Service SHALL send only the normalized query text to Gemini and SHALL NOT send any catalog data.
8. IF the embedding call fails, times out, or returns an invalid vector, THEN THE Search_Service SHALL return the empty result list with HTTP 200, report `ai_status` as `unavailable` or `invalid_response`, and create no Ledger_Entry.
9. THE `api/search.php` response SHALL contain `query`, `results`, `ai_status`, `has_existing_match` and `total_matches`, and each result SHALL contain `id`, `slug`, `title`, `lens`, `summary`, `tags`, `has_video`, `source` (`direct` or `semantic`) and `score`.
10. WHEN a `lens` parameter is supplied, THE Search_Service SHALL decide the fallback from the unfiltered direct match, filter the final list by the latest-version lens, and compute `has_existing_match` and `total_matches` from the unfiltered list, as Spec 02 Requirements 3.6 to 3.9 require.
11. THE Backend SHALL no longer contain `gemini_search_match`, the catalog search prompt, the catalog search response schema, `search_ai_candidates`, or `merge.php`.
12. THE Frontend SHALL label semantic results "Semantic match", SHALL NOT render a reason line, and SHALL NOT render any notice for any `ai_status` value.
13. THE Search_Service SHALL create no Ledger_Entry and make no wallet change for any search.

### Requirement 5: Structured Generation Output and Scene Validation

**User Story:** As a member, I want one generation to give me readable text and a ready-to-render video plan, so that the 20 credits buy a complete explainer.

#### Acceptance Criteria

1. THE Generator_Service SHALL request one structured JSON response from the text model containing `title`, `summary`, `body`, `tags`, `video_script` and `scenes`, using a response schema defined in `api/lib/`.
2. THE Generator_Service SHALL build the prompt in `api/lib/`, SHALL place the topic in a delimited data block, and SHALL instruct the model to write plain text only and a Video_Script of about 30 seconds of speech.
3. THE Generator_Service SHALL accept `title` of 3 to 120 characters, `summary` of 20 to 300, `body` of 300 to 1800, `video_script` of 150 to 700, and 3 to 6 unique lowercase `tags`.
4. THE Generator_Service SHALL accept 4 to 8 Scenes.
5. THE Generator_Service SHALL accept a Scene only when its `duration` is 2.0 to 10.0 seconds, its `heading` is 1 to 50 characters, its `text` is 1 to 140 characters, its `items` list has 0 to 4 entries of 1 to 40 characters, and its `theme` is one of `amber`, `lime`, `coral`, `cyan`.
6. THE Generator_Service SHALL accept the Scenes only when the first `start` is 0 within 0.2 seconds, each later `start` equals the previous `start` plus the previous `duration` within 0.2 seconds, and the sum of durations is 27.0 to 33.0 seconds.
7. WHEN the Scenes are accepted, THE Generator_Service SHALL store them in canonical form, with every `start` recomputed as the running sum of durations and every number rounded to one decimal place.
8. IF any text field contains an HTML tag or a control character other than newline, carriage return or tab in `body` and `video_script`, THEN THE Generator_Service SHALL reject the response.
9. IF the response fails any rule in criteria 3 to 8, THEN THE Generator_Service SHALL reject the response, log the rule category, and charge no credits.
10. FOR ALL valid Scenes_JSON values, decoding the stored JSON and validating it again SHALL produce the same canonical value (round-trip property).

### Requirement 6: Generation, Voiceover and Atomic Charge

**User Story:** As a member, I want to be charged exactly 20 credits once for a valid result, and to never lose a paid draft, so that I can trust the balance.

#### Acceptance Criteria

1. THE Generator_Service SHALL keep the Spec 02 request rules unchanged: topic and lens validation, `request_id` format, 3 generation requests per Member per rolling 60 seconds, duplicate-title check, replay for a known Request_Id, and the balance pre-check with HTTP 409.
2. WHEN the model returns a valid response, THE Generator_Service SHALL create the Draft, its version 1 (with `video_script`, `scenes_json`, and `media_path` NULL), its tags, and a ledger debit of 20 credits in one database transaction.
3. THE Generator_Service SHALL charge 20 credits at most once per Request_Id, including when the same Request_Id arrives concurrently or is replayed.
4. IF the model call fails or its response is invalid, THEN THE Generator_Service SHALL create no Draft and no ledger row.
5. WHERE narration is enabled and at least 5 seconds of the request time budget remain, THE Generator_Service SHALL synthesize the Video_Script with Gemini TTS, wrap the PCM in a WAV, store it as a Narration_File, and save its path in `narration_path`.
6. IF the voiceover step fails or is skipped, THEN THE Generator_Service SHALL still create the Draft and charge 20 credits, leave `narration_path` NULL, and set `has_narration` to false in the response.
7. WHEN a Member requests `action=narrate` for an own Explainer that has Scenes and no Narration_File, THE Generator_Service SHALL synthesize the voiceover once, charge no credits, and return the updated Draft shape.
8. THE `action=narrate` request SHALL be limited to 3 per Member per rolling 60 seconds and SHALL respond with HTTP 503 and a clear message when narration is turned off.
9. WHILE a generate request is pending, THE Frontend SHALL show the full-page loader with `showLoader` and SHALL call `hideLoader` on success, on error, and when the panel closes.
10. WHEN generation succeeds, THE Frontend SHALL refresh the balance and open the Studio for the new Draft.
11. THE Frontend SHALL NOT retry a generate or narrate request automatically.
12. IF the Member closes the browser tab after the charge, THEN THE Draft SHALL appear in My Space Drafts on the next visit.

### Requirement 7: Studio Rendering and Recording

**User Story:** As a member, I want to see my explainer play as a video and save it, so that viewers get a real video file.

#### Acceptance Criteria

1. WHEN the Studio opens for a Draft, THE Frontend SHALL show a modal with a 16:9 canvas, the summary and body text, a "Render video" button, and a "Close, keep as draft" button.
2. IF the browser lacks `MediaRecorder` or `HTMLCanvasElement.captureStream`, THEN THE Frontend SHALL disable "Render video", show a message that names the problem and suggests a current Chrome, Edge, Firefox or Safari, and keep the Draft unchanged.
3. THE Frontend SHALL choose the recording type by calling `MediaRecorder.isTypeSupported()` on, in order, `video/mp4` variants, `video/webm;codecs=vp9,opus`, `video/webm;codecs=vp8,opus`, and `video/webm`, and SHALL use the first supported type.
4. WHEN the Member selects "Render video", THE Frontend SHALL draw the Scenes on the canvas on their timeline, play the Narration_File in sync, and record the canvas stream and the audio stream into one file.
5. WHERE the Draft has no Narration_File, THE Frontend SHALL render a silent video that shows each Scene's on-screen text.
6. WHEN a Narration_File exists, THE Frontend SHALL scale the Scene timeline so that the last Scene ends when the audio ends, limited to a factor between 0.6 and 1.6.
7. THE Frontend SHALL draw all Scene text with canvas text methods and SHALL NOT insert any API-supplied text as HTML.
8. WHILE rendering, THE Frontend SHALL show a progress bar and a "Cancel render" button, and WHEN the Member cancels, THE Frontend SHALL stop recording and upload nothing.
9. IF the page becomes hidden while rendering, THEN THE Frontend SHALL pause the render and show a message to bring the tab back, and SHALL resume the render when the page becomes visible again; if the browser cannot pause recording, THE Frontend SHALL stop the render, upload nothing, and show a message to keep the tab visible.
10. IF the Narration_File cannot be loaded or decoded, THEN THE Frontend SHALL show a message and offer to render a silent video.
11. WHEN recording ends with a non-empty Blob, THE Frontend SHALL upload it with the `upload_video` action, show "Saving video" while the request is pending, and then replace the canvas with a 16:9 `<video controls>` that plays the saved file.
12. IF the upload fails, THEN THE Frontend SHALL keep the recorded Blob in memory, show the error, and offer "Retry upload" without a new render.
13. IF the Studio is closed before a successful upload, THEN THE Draft SHALL stay in My Space Drafts and the Member SHALL be able to render again.
14. WHEN a Draft already has a Video_File, THE Studio SHALL show the saved video and a "Render again" button that replaces the file.
15. WHERE a Draft has a Narration_File, THE Frontend SHALL NOT call the `narrate` action automatically; WHERE a Draft has none, THE Studio SHALL show a "Retry narration" button that calls it once per click.
16. THE Studio SHALL show that rendering and uploading cost no credits.

### Requirement 8: Video Upload and Media Validation

**User Story:** As the project owner, I want uploads locked down, so that only the draft's owner can attach a real video of a safe size and type.

#### Acceptance Criteria

1. THE Backend SHALL accept a video upload only through `POST api/explainers.php?action=upload_video&id=<explainer id>` with the video bytes as the request body.
2. THE Backend SHALL derive the user from the session, and IF there is no session user, THEN THE Backend SHALL respond with HTTP 401.
3. THE Media_Service SHALL accept the upload only when the Explainer exists, its `creator_user_id` equals the session user, its latest version has `scenes_json`, and either its status is `draft` or its `media_path` is NULL.
4. IF the ownership or state check fails, THEN THE Backend SHALL respond with HTTP 404 and the same message for a missing and a foreign Explainer.
5. THE Media_Service SHALL accept only the declared media types `video/mp4` and `video/webm` (codec parameters ignored), and IF the type is not allowed, THEN THE Backend SHALL respond with HTTP 415.
6. THE Media_Service SHALL check that the first bytes of the body match the declared type (an `ftyp` box at offset 4 for MP4, the EBML signature `1A 45 DF A3` for WebM), and IF they do not match, THEN THE Backend SHALL respond with HTTP 400.
7. THE Media_Service SHALL reject an empty body with HTTP 400 and a body larger than `MEDIA_MAX_VIDEO_BYTES` (default 15 728 640) with HTTP 413, stopping the read at the cap.
8. THE Media_Service SHALL name the stored file `uploads/video/<32 random hex characters>.<mp4|webm>` and SHALL ignore any client-supplied file name, path or extension.
9. THE Media_Service SHALL write the bytes to a temporary file in the same directory, rename it to the final name, and remove the temporary file on any failure.
10. WHEN the file is stored, THE Backend SHALL save the path in `media_path`, and WHEN an earlier Video_File exists, THE Backend SHALL delete it after the database update.
11. THE Backend SHALL limit uploads to 10 per Member per rolling 60 seconds and SHALL respond with HTTP 429 beyond that.
12. THE upload SHALL create no ledger row and SHALL NOT change any wallet balance.
13. THE `public/uploads/.htaccess` SHALL serve `.mp4` as `video/mp4` and `.webm` as `video/webm`, and SHALL keep script execution disabled.
14. THE Media_Service SHALL delete files only when the relative path matches `uploads/narration/<name>.wav` or `uploads/video/<name>.mp4|webm`, and SHALL ignore any other string, including traversal and absolute paths.

### Requirement 9: Publishing Rules

**User Story:** As a member, I want to publish only a finished video explainer, so that the catalog stays consistent with the product promise.

#### Acceptance Criteria

1. WHEN a Member publishes an own Draft whose latest version has `scenes_json`, THE Generator_Service SHALL require `media_path` to be non-NULL, and IF it is NULL, THEN THE Backend SHALL respond with HTTP 409 and the message "Render and save the video before publishing".
2. WHEN a Member publishes an own Draft whose latest version has no `scenes_json` (a Spec 02 legacy Draft), THE Generator_Service SHALL publish it without a video.
3. WHEN publishing succeeds, THE Generator_Service SHALL set the status to `published`, delete the Narration_File, clear `narration_path`, and then attempt the embedding as Requirement 3 describes.
4. WHEN the Member publishes an already published own Explainer, THE Generator_Service SHALL return it unchanged and make no embedding call.
5. IF the Explainer is missing or belongs to another user, THEN THE Backend SHALL respond with HTTP 404.
6. WHILE the Draft has no saved Video_File and has Scenes, THE Studio SHALL keep the "Publish to catalog" button disabled and show why.
7. WHEN publishing succeeds in the Studio, THE Frontend SHALL close the Studio, reload the catalog, and open the new Explainer in the Player_Modal.

### Requirement 10: Three-Column Catalog Grid with Pagination

**User Story:** As a visitor, I want to scan explainers as cards, so that I can pick one quickly.

#### Acceptance Criteria

1. THE Frontend SHALL show the catalog and search results as a Catalog_Grid with 3 columns at 901 px width and above, 2 columns from 561 to 900 px, and 1 column at 560 px and below.
2. THE Frontend SHALL show 6 cards per page and Previous and Next buttons with the text "Page X of Y".
3. THE Frontend SHALL disable Previous on the first page and Next on the last page, and SHALL hide the pagination control when there is only one page.
4. THE `GET api/explainers.php` list response SHALL add `total` (the count of Published_Explainers matching the lens filter) and each item SHALL add `has_video`.
5. WHEN the catalog is shown, THE Frontend SHALL request `limit=6` and `offset=(page-1)*6`, with the lens filter when one is selected.
6. WHEN search results are shown, THE Frontend SHALL paginate the returned list (at most 20 items) in the browser, 6 per page.
7. WHEN the lens filter, the search query, or the Try keyword changes, THE Frontend SHALL return to page 1 and SHALL ignore responses from superseded requests.
8. THE Frontend SHALL render each card as one button containing a 16:9 header band (lens colour with a "Video" or "Text only" marker), the title, a summary limited to 3 lines, the lens badge, and the tags.
9. THE Frontend SHALL render every API-supplied string with `textContent`.
10. THE Frontend SHALL remove the vertical `result-list` layout and the `#explainer-detail` column.

### Requirement 11: Video Player Modal

**User Story:** As a viewer, I want a clean player with the text below it, so that I can watch or read.

#### Acceptance Criteria

1. WHEN a Member or Guest selects a card, THE Frontend SHALL open the Player_Modal and request the Explainer detail.
2. THE Player_Modal SHALL show the title, the lens badge, the version tabs when more than one version exists, and a 16:9 media area.
3. WHERE the version has a `media_path`, THE Player_Modal SHALL render a `<video controls preload="metadata" playsinline>` in the media area.
4. IF the version has no `media_path`, THEN THE Player_Modal SHALL show a 16:9 placeholder with the text "No video yet" and SHALL keep the text sections visible.
5. THE Player_Modal SHALL show, below the media area, the summary, the written body under "Explanation", and the Video_Script under "Transcript" when the Video_Script exists.
6. THE `GET api/explainers.php?id=` detail response SHALL add `video_script` and `has_video`.
7. WHEN the Member presses Escape, selects the close button, or selects the backdrop, THE Player_Modal SHALL close, pause the video, and return focus to the card.
8. WHILE the Player_Modal is open, THE Frontend SHALL keep keyboard focus inside the modal and prevent the page behind from scrolling.
9. WHILE the detail request is pending, THE Player_Modal SHALL show a loading state, and IF it fails, THEN THE Player_Modal SHALL show the error text and a "Try again" button.
10. WHEN the Member selects another version tab, THE Player_Modal SHALL load that version and replace the video source.

### Requirement 12: Landing Cleanup

**User Story:** As a visitor, I want the page to show only useful controls, so that I am not confused by a button that does nothing new.

#### Acceptance Criteria

1. THE Frontend SHALL remove the "Find an explainer" button (`#landing-cta`) from `public/index.html`.
2. THE Frontend SHALL delete `public/js/landing.js` and its `<script>` tag.
3. THE Landing_Intro text SHALL describe the product as 30-second video explainers wherever Spec 02 wrote "1-minute", and SHALL describe the Generate step as creating a video explainer that the Member previews and approves.

### Requirement 13: My Space

**User Story:** As a member, I want one private place for my explainers and drafts, so that I never lose paid work.

#### Acceptance Criteria

1. WHILE a Member is logged in, THE Frontend SHALL show a "My Space" link in the header next to the credit pill, and WHILE the visitor is a Guest, THE Frontend SHALL NOT show it.
2. WHEN the Member selects "My Space" or opens the URL fragment `#my-space`, THE Frontend SHALL show the My_Space view in place of the landing intro, the catalog and the search area, with a "Back to catalog" control.
3. IF a Guest opens `#my-space`, THEN THE Frontend SHALL show the catalog and open the Sign In / Join dialog.
4. WHEN the Member logs out while in My_Space, THE Frontend SHALL return to the catalog.
5. THE My_Space view SHALL show three tabs, Created by Me, Collaborated and Drafts, using `role="tablist"`, `role="tab"` and `role="tabpanel"` and arrow-key navigation.
6. THE Backend SHALL provide `GET api/explainers.php?action=my_space&tab=created|collaborated|drafts&limit=&offset=` that requires a session user and returns `{ tab, items, total, limit, offset }` for the session user only, with default limit 6 and maximum 20.
7. THE `created` tab SHALL list the session user's Published_Explainers, newest first, and the `drafts` tab SHALL list the session user's Drafts, newest first.
8. THE `collaborated` tab SHALL return an empty list and `total` 0 until Spec 03, and THE Frontend SHALL show the empty state "No collaborations yet. They arrive in the next release."
9. THE Frontend SHALL show Created by Me items in the Catalog_Grid, open the Player_Modal on selection, and show an "Add video" button on items without a `media_path`.
10. THE Frontend SHALL show each Draft with its title, lens, creation date, and a video status ("Video ready", "Video not rendered", or "Text only"), with the buttons "Open", "Publish" and "Delete".
11. WHEN the Member selects "Open" or "Add video", THE Frontend SHALL open the Studio for that Explainer.
12. WHEN the Member selects "Publish" on a Draft without a saved video that has Scenes, THE Frontend SHALL open the Studio instead of calling publish.
13. THE Backend SHALL remove the `my_draft` action and THE Frontend SHALL remove the draft notice from `generator.js`.
14. THE My_Space list items SHALL contain `id`, `slug`, `title`, `lens`, `summary`, `tags`, `status`, `has_video`, `has_scenes`, `has_narration`, `version`, `created_at`, and the Studio SHALL load the full Draft through `GET api/explainers.php?action=draft&id=`.
15. THE `action=draft` request SHALL return the Draft shape (including `body`, `video_script`, `scenes`, `media_path`, `narration_path`) only for an own Explainer, and HTTP 404 otherwise.

### Requirement 14: Draft Deletion

**User Story:** As a member, I want to delete a draft I do not want, so that My Space stays tidy, knowing the credits are not returned.

#### Acceptance Criteria

1. THE Backend SHALL provide `POST api/explainers.php?action=delete_draft` with body `{ "id": <int> }` that requires a session user.
2. THE Generator_Service SHALL delete the Explainer only when `creator_user_id` equals the session user and `status` is `draft`, and IF either check fails, THEN THE Backend SHALL respond with HTTP 404 and the same message for a missing, foreign, or published Explainer.
3. THE Generator_Service SHALL delete the tags, versions and Explainer rows in one transaction.
4. WHEN the transaction commits, THE Generator_Service SHALL delete the Video_File and the Narration_File of the Draft, and a missing file SHALL NOT cause an error.
5. THE Generator_Service SHALL NOT refund credits, SHALL NOT write any ledger row, and SHALL NOT change any wallet balance when deleting a Draft.
6. WHEN the Member selects "Delete" on a Draft, THE Frontend SHALL ask for confirmation with the text "Delete this draft? The 20 credits you spent will not be refunded."
7. WHEN deletion succeeds, THE Frontend SHALL remove the Draft from the list and keep the credit balance unchanged.

### Requirement 15: Security and Cost Guardrails

**User Story:** As the project owner, I want the new features to be safe and cost-bounded, so that credits, uploads and API spend cannot be abused.

#### Acceptance Criteria

1. THE Backend SHALL keep `GEMINI_API_KEY` server-side and SHALL NOT include it in any response, log line, or Frontend file.
2. THE Backend SHALL derive the user id for `generate`, `narrate`, `publish`, `upload_video`, `delete_draft`, `draft` and `my_space` from the session and SHALL ignore any user id supplied by the client.
3. THE Backend SHALL use PDO prepared statements for every query and SHALL respond with the Envelope and a fitting HTTP status for every outcome.
4. THE Backend SHALL make no paid image or video generation call and no AI call inside a loop, an unauthenticated request, or an automatic retry.
5. THE Backend SHALL read the upload body with a hard cap and SHALL NOT load a body larger than the cap into memory.
6. THE Frontend SHALL render every API-supplied string with `textContent` or through canvas text methods.
7. THE Frontend SHALL build media URLs relative to the document base, so that the app works in a subfolder.

### Requirement 16: Files, Configuration, Cache Busting and Documentation

**User Story:** As a developer, I want the changes to follow the project structure, so that later specs build cleanly.

#### Acceptance Criteria

1. THE Backend SHALL place the new code in `api/lib/embedding_service.php`, `api/lib/media.php`, `api/lib/generator_service.php`, `api/lib/gemini_client.php`, `api/lib/gemini_explainer_prompt.php`, `api/lib/gemini_explainer_schema.php` and `api/lib/search_service.php`, and SHALL add actions only to the existing `api/explainers.php` and `api/search.php`.
2. THE Backend SHALL add config accessors `GEMINI_EMBEDDING_MODEL`, `GEMINI_EMBEDDING_DIMENSIONS`, `SEARCH_SIMILARITY_THRESHOLD` and `MEDIA_MAX_VIDEO_BYTES` to `api/lib/config.php`, and THE `.env.example` SHALL document them with placeholder values.
3. THE Frontend SHALL add `modal.js`, `cards.js`, `player.js`, `studio.js` and `myspace.js` under `public/js/`, and SHALL extend `api.js` with an upload helper and a media URL helper.
4. WHEN a stylesheet or script under `public/` changes, THE Frontend SHALL raise its `?v=` value in `public/index.html` by 0.1 in the same change, and SHALL list each new script with `?v=1`.
5. THE Frontend SHALL reuse the Study-Zine / Neo-Brutalist tokens in `styles.css` (paper background, ink borders, hard shadows, amber, lime, coral and cyan) and SHALL honor `prefers-reduced-motion`.
6. THE `README.md` and `DEPLOY.md` SHALL describe the new config keys, the migration, and how to run the Backfill_Script.
7. THE existing tests that assert the removed behavior (`gemini_search_match`, `merge_results`, `search_ai`, the `script` field, `my_draft`) SHALL be replaced by tests of the new behavior.

### Requirement 17: Correctness Properties and Tests

**User Story:** As a maintainer, I want automated checks for the core rules, so that credit math, validation and ownership hold under any input.

#### Acceptance Criteria

1. THE test suite SHALL include a property test that scene validation accepts every well-formed Scenes list and rejects every list with a count, duration, total, text length, theme, or HTML violation.
2. THE test suite SHALL include a property test that scene canonicalization is idempotent and yields contiguous starts.
3. THE test suite SHALL include property tests for cosine similarity (range, symmetry, scale invariance, zero-vector and length-mismatch handling) and for ranking (threshold, order, cap, input-order independence).
4. THE test suite SHALL include a round-trip property test for Embedding_Vector JSON storage.
5. THE test suite SHALL include a database test that importing the Seed_File repeatedly, from any prior state of Vats's spending, leaves one Vats user, one wallet and one `welcome_grant` row, and a wallet balance equal to the sum of the ledger.
6. THE test suite SHALL include a test that every seeded `scenes_json` and `video_script` passes the same validation as generated output.
7. THE test suite SHALL include property tests for upload validation (accept only allowed type, matching signature, size within the cap) and for server-generated file names.
8. THE test suite SHALL include a database property test that deleting a Draft removes only the session user's own Draft, leaves every other row and every wallet and ledger row unchanged, and removes the media files.
9. THE test suite SHALL include tests that a search with at least one SQL match makes no embedding call, and that a failed or rate-limited embedding call returns an empty list and no ledger row.
10. THE test suite SHALL include tests that `my_space` and `draft` return only the session user's data.
11. THE test suite SHALL include a test that generation charges 20 credits exactly once for repeated identical Request_Ids and charges nothing for an invalid model response.
12. THE test suite SHALL use fake Gemini transports and make no live Gemini call, except tests in the existing `live` group.
