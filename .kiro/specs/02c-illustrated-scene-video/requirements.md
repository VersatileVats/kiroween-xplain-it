# Requirements Document

## Introduction

Spec 02c upgrades the 30-second video explainer from plain text slides to AI-illustrated motion videos. It builds on the completed spec `02b-video-search-and-studio` and changes only the scene visuals and the canvas renderer. The following stay exactly as they are: the 20-credit generation charge, the draft flow, Gemini TTS narration, `MediaRecorder` capture, the `upload_video` endpoint, and publishing.

What changes:

1. **Configuration and steering.** New settings `GEMINI_IMAGE_MODEL`, `SCENE_IMAGES_ENABLED` and `SCENE_IMAGE_MAX_BYTES`, and a matching update to `.kiro/steering/tech.md`.
2. **`image_prompt` per scene.** The structured generation response gains one short illustration description per scene, written in one shared visual style so the illustrations look like one set.
3. **One image per request.** A new member-only action `POST api/explainers.php?action=scene_image` generates, stores and records one scene illustration per call. The main generate request never makes image calls, so each request stays well inside the 30-second limit of shared hosting.
4. **Illustrating step and Studio renderer.** After a successful generation, the full-page loader fetches the scene images two at a time with live progress text. The 16:9 canvas then draws each image full-bleed with Ken Burns motion, crossfades between scenes, a caption bar and a progress bar. A scene without an image keeps the existing coloured card layout.

### Design decisions fixed by project rules

| Decision | Choice | Source |
| --- | --- | --- |
| Endpoint placement | `POST api/explainers.php?action=scene_image`, no new endpoint file | `structure.md` |
| Request field naming | JSON body `{ "id", "version_number", "scene_index" }`. The existing `id` convention (used by `narrate`, `publish`, `delete_draft`) is kept. `explainer_id` is not accepted. | Consistency with spec 02b |
| Who may call it | A logged-in Member who owns the Draft (or an own Published_Explainer without a video), the same rule as `media_require_owned_uploadable` | `tech.md` cost rules |
| Cost | No credit charge and no ledger row. The 20-credit generation cost already covers the images. | `tech.md`, `product.md` |
| Retries | No automatic retry anywhere. A failed scene stays a card scene until the Member clicks "Illustrate missing scenes". | `tech.md` |
| Storage of image data | Inside `scenes_json` (`image_url`). No schema change. | `structure.md` |
| Image model | Standard Gemini `generateContent` endpoint with `responseModalities ["IMAGE"]`. Retired Imagen models are not used. | User request |

Out of scope: video generation models (Veo), image editing, regenerating an existing image, per-scene image styles chosen by the Member, server-side video encoding, and any change to credits, the ledger, collaboration or search.

## Glossary

- **Backend**: The PHP 8.x JSON endpoints in `api/*.php` and helpers in `api/lib/`.
- **Frontend**: The HTML, CSS and JavaScript served from `public/`.
- **Member**: A logged-in user. **Guest**: a visitor without a session user.
- **Draft**: An Explainer with `status = 'draft'`. Its creator already paid the 20-credit generation cost.
- **Scene**: One timed visual segment of a video, as defined in spec 02b, now with the optional fields `image_prompt` and `image_url`.
- **Scenes_JSON**: The JSON list of Scenes stored in `xit_explainer_versions.scenes_json`.
- **Image_Prompt**: The plain-text illustration description of one Scene, 1 to 300 characters, stored in `image_prompt`.
- **Slug**: The `slug` column of `xit_explainers`: lowercase letters `a-z`, digits `0-9` and single hyphens between them, 1 to 120 characters (generated slugs are at most 100 characters plus an optional `-N` collision suffix). The Backend reads it from the database row and never from client input.
- **Scene_Folder**: The directory `public/uploads/scenes/<Slug>/` that holds all Scene_Images of one Explainer.
- **Image_URL**: The relative path `uploads/scenes/<Slug>/v<version>-scene-<n>.<png|jpg|webp>` stored in `image_url`, where `<version>` is the version number and `<n>` is the 1-based scene number. When that file name is already taken, the name is `v<version>-scene-<n>-<8 lowercase hex characters>.<png|jpg|webp>`. Only the Backend writes it. The earlier flat shape `uploads/scenes/<32 hex>.<ext>` is no longer valid.
- **Thumbnail_URL**: The `thumbnail_url` field of a catalog, search or My Space item: the `image_url` of the first Scene of the latest version when it matches the Image_URL pattern, otherwise null.
- **Card_Thumbnail**: The 16:9 image band at the top of a catalog, search or My Space card.
- **Scene_Image**: The stored image file that an Image_URL points to.
- **Image_Style_Text**: The fixed style paragraph that the Backend sends to the Image_Model together with every Image_Prompt (clean flat editorial study-zine illustration, bold ink outlines, warm paper accents, no text, letters or numbers, 16:9 composition).
- **Image_Model**: The Gemini model named by `GEMINI_IMAGE_MODEL`, default `gemini-3.1-flash-lite-image`.
- **Scene_Image_Action**: `POST api/explainers.php?action=scene_image`.
- **Image_Service**: `api/lib/scene_image_service.php`, which holds the logic of the Scene_Image_Action.
- **Gemini_Client**: `api/lib/gemini_client.php`.
- **Generator_Service**: `api/lib/generator_service.php`.
- **Media_Service**: `api/lib/media.php`.
- **Config**: `api/lib/config.php`.
- **Image_Status**: The `status` string in a Scene_Image_Action response: `ok`, `existing`, `recovered`, `disabled`, `unavailable`, `rate_limited`, `invalid_response`, `no_prompt`, or `limit_reached`.
- **Paid_Image**: A Scene_Image whose bytes Gemini returned and that passed validation and was stored on disk. The Gemini call was already counted and billed.
- **Recovery**: Attaching an existing Scene_Image file found on disk to a Scene that has no `image_url`, with no Gemini call.
- **Reason**: The short `reason` string of a Scene_Image_Action response that explains a non-success Image_Status. It never contains a secret.
- **App_Log**: The server diagnostics file written by `app_log()` in `api/lib/app_log.php`, default `<project root>/logs/log.txt`, one JSON object per line.
- **Log_Directory**: The `logs/` directory that holds the App_Log. It is never served by the web server.
- **Pdo_Factory**: An optional callable that returns a new PDO connection. The default is `db_connect_new()` in `api/lib/db.php`.
- **Member_Rate_Limit**: At most 12 Gemini image calls per Member per rolling 60 seconds.
- **Version_Image_Cap**: At most `scene_count + 2` Gemini image calls per explainer version over the life of that version, counted on the server.
- **Studio**: The Frontend modal that renders, records, uploads and publishes a Draft's video (`public/js/studio.js`).
- **Loader**: The full-page overlay opened with `showLoader(message)` and closed with `hideLoader()`.
- **Illustrating_Step**: The Frontend phase after a successful generation in which the Loader shows progress while Scene_Images are fetched.
- **Canvas_Renderer**: The Studio code that draws Scenes onto the 960x540 canvas.
- **Image_Scene**: A Scene whose Scene_Image has loaded in the browser. **Card_Scene**: A Scene drawn with the existing coloured card layout.
- **Ken_Burns_Motion**: The slow zoom or pan applied to an Image_Scene. There are three modes: `zoom_in`, `zoom_out` and `pan`.
- **Caption_Bar**: The compact Neo-Brutalist bar at the bottom of an Image_Scene frame that shows the Scene heading and short text.
- **Crossfade**: The blend from the previous Scene to the next one during the first 0.45 seconds of the next Scene.
- **Envelope**: The JSON response shape `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`.
- **Credit_Ledger**: The table `xit_credit_ledger`, changed only through `api/lib/credit_service.php`.

## Requirements

### Requirement 1: Image Configuration and Steering Update

**User Story:** As the project owner, I want the image model and the image switch to be configurable and documented, so that I can change models or turn images off without code changes.

#### Acceptance Criteria

1. THE Config SHALL provide `config_gemini_image_model()` that returns the trimmed value of `GEMINI_IMAGE_MODEL`, and the string `gemini-3.1-flash-lite-image` WHEN the key is unset or blank.
2. THE Config SHALL provide `config_scene_images_enabled()` that returns true WHEN `SCENE_IMAGES_ENABLED` is unset or blank, and false WHEN the trimmed, lower-cased value is `false`, `0`, `off` or `no`.
3. IF `SCENE_IMAGES_ENABLED` holds a non-blank value that is none of `true`, `1`, `on`, `yes`, `false`, `0`, `off`, `no`, THEN THE Config SHALL return true.
4. THE Config SHALL provide `config_scene_image_max_bytes()` that returns the integer value of `SCENE_IMAGE_MAX_BYTES`, clamped to 262144 through 8388608, and 4194304 WHEN the key is unset or not numeric.
5. THE `.env.example` file SHALL list `GEMINI_IMAGE_MODEL`, `SCENE_IMAGES_ENABLED` and `SCENE_IMAGE_MAX_BYTES` with placeholder values and no real key.
6. THE `.kiro/steering/tech.md` file SHALL name `gemini-3.1-flash-lite-image` as the default image model, describe the single-scene image action, and state that scene images are covered by the 20-credit generation cost with no ledger row.
7. THE `.kiro/steering/tech.md` file SHALL state the guardrails of Requirement 8 (ownership, idempotence, Member_Rate_Limit, Version_Image_Cap, no automatic retry, no image calls in the main generate request).
8. THE `README.md` and `DEPLOY.md` files SHALL describe the three new keys, the `public/uploads/scenes/` folder and the fact that no database migration is needed.

### Requirement 2: Image Prompts in the Generation Response

**User Story:** As a member, I want every scene to come with a clear illustration description in one consistent style, so that the generated pictures look like one set.

#### Acceptance Criteria

1. THE Generator_Service SHALL request an `image_prompt` string for every Scene in the structured generation response, using a response schema defined in `api/lib/`.
2. THE schema SHALL limit `image_prompt` to 300 characters and SHALL list it among the required Scene fields.
3. THE explainer prompt SHALL instruct the model that each `image_prompt` describes one clear, engaging illustration for a beat of about 5 seconds.
4. THE explainer prompt SHALL instruct the model to keep all `image_prompt` values visually cohesive, in a clean flat editorial study-zine style with bold ink outlines and warm paper accents.
5. THE explainer prompt SHALL instruct the model that no `image_prompt` asks for text, letters, numbers, captions or logos inside the image.
6. WHEN the Generator_Service validates a model response, THE Generator_Service SHALL require each Scene to carry an `image_prompt` of 1 to 300 characters that passes `generator_clean_text` (plain text, no HTML, no control characters).
7. IF any Scene of a model response lacks a valid `image_prompt`, THEN THE Generator_Service SHALL reject the response, create no Draft, and charge no credits.
8. WHEN a model response contains an `image_url` in any Scene, THE Generator_Service SHALL discard that value and store `image_url` as null.
9. THE Generator_Service SHALL keep the 20-credit cost, the request rules, the idempotent charge and the Draft creation unchanged, and SHALL make no image call during the generate request.

### Requirement 3: Scene Validation and Canonical Form with Image Fields

**User Story:** As a maintainer, I want stored scenes to validate with and without image data, so that seeded rows and older drafts keep working.

#### Acceptance Criteria

1. THE Generator_Service SHALL return every validated Scene in a canonical form that carries the keys `start`, `duration`, `heading`, `text`, `items`, `theme`, `image_prompt` and `image_url`, where `image_prompt` and `image_url` are strings or null.
2. WHEN `generator_validate_scenes` validates stored Scenes (seed rows, older drafts, rows read back from the database), THE Generator_Service SHALL accept a Scene without `image_prompt` and without `image_url` and SHALL return both as null.
3. WHEN `generator_validate_scenes` validates stored Scenes, THE Generator_Service SHALL accept a non-null `image_prompt` only if it passes the rules of Requirement 2.6.
4. WHEN `generator_validate_scenes` validates stored Scenes, THE Generator_Service SHALL accept a non-null `image_url` only if the string matches the Image_URL pattern `\Auploads/scenes/<Slug>/v<1 to 999>-scene-<1 to 99>(-<8 lowercase hex>)?\.(png|jpg|webp)\z` exactly, and SHALL reject any other value, including the old flat `uploads/scenes/<32 hex>.<ext>` shape, traversal, backslashes and absolute paths.
5. WHEN `generator_validate_scenes` validates a model response, THE Generator_Service SHALL require `image_prompt` (Requirement 2.6) and SHALL return `image_url` as null.
6. THE Generator_Service SHALL keep every existing Scene rule of spec 02b Requirement 5 (count 4 to 8, durations, text lengths, themes, contiguous starts, total 27.0 to 33.0 seconds).
7. FOR ALL valid canonical Scenes_JSON values, decoding the stored JSON and validating it again SHALL produce the same canonical value (round-trip and idempotence property).
8. THE seed file `sql/seed.sql` SHALL remain valid without change, and every seeded `scenes_json` SHALL pass validation in stored mode.

### Requirement 4: Scene Image Action

**User Story:** As a member, I want to fetch the illustration for one scene of my draft, so that the video can use real pictures without one slow request.

#### Acceptance Criteria

1. THE Backend SHALL provide `POST api/explainers.php?action=scene_image` with a JSON body `{ "id": <int>, "version_number": <int>, "scene_index": <int> }`.
2. IF no session user exists, THEN THE Backend SHALL respond with HTTP 401 and SHALL make no Gemini call.
3. THE Backend SHALL derive the user from the session and SHALL ignore any user id supplied by the client.
4. IF `id`, `version_number` or `scene_index` is missing, is not an integer, or is less than its minimum (`id` 1, `version_number` 1, `scene_index` 0), THEN THE Backend SHALL respond with HTTP 400.
5. THE Image_Service SHALL accept the request only WHEN the Explainer exists, its `creator_user_id` equals the session user, its latest version has `scenes_json`, and either its status is `draft` or its latest version has no `media_path`.
6. IF the ownership or state check fails, or `version_number` differs from the latest version number, or `scene_index` is not a valid index of the Scenes, THEN THE Backend SHALL respond with HTTP 404 and the same message for every one of these cases.
7. WHEN the request succeeds, THE Backend SHALL respond with HTTP 200 and the Envelope `{ "ok": true, "data": { "status": <Image_Status>, "image_url": <string|null>, "scene_index": <int>, "reason": <string|null> } }`.
8. IF the Image_Model call fails, times out, is rate limited, or returns an unusable image, THEN THE Image_Service SHALL respond with HTTP 200, `status` set to `unavailable`, `rate_limited` or `invalid_response`, `image_url` null, and SHALL leave the Draft, `scenes_json` and the wallet unchanged, and SHALL include a Reason (Requirement 21).
9. WHEN the Scene has no `image_prompt`, THE Image_Service SHALL respond with `status` `no_prompt` and `image_url` null and SHALL make no Gemini call.
10. THE Scene_Image_Action SHALL accept the JSON body only up to 4096 bytes and SHALL require the content type `application/json`.

### Requirement 5: Gemini Image Generation Call

**User Story:** As the project owner, I want one narrow, safe image call to the current Gemini image model, so that cost and risk stay small.

#### Acceptance Criteria

1. THE Gemini_Client SHALL provide `gemini_generate_image(string $imagePrompt, ?callable $transport)` that POSTs to `models/<Image_Model>:generateContent` on the standard Gemini endpoint.
2. THE request SHALL contain `generationConfig.responseModalities` equal to `["IMAGE"]` and `generationConfig.imageConfig.aspectRatio` equal to `"16:9"`.
3. THE Gemini_Client SHALL send the API key only in the `x-goog-api-key` header and SHALL NOT place it in the URL, a log line, or any response.
4. THE Gemini_Client SHALL send only the Image_Prompt and the Image_Style_Text as content, and SHALL NOT send the topic, the body, the narration or any user data.
5. THE Gemini_Client SHALL make one attempt per call, with a timeout of at most 20 seconds, and SHALL cap the response size at the base64 size of `SCENE_IMAGE_MAX_BYTES` plus 64 KB.
6. THE Gemini_Client SHALL read the first `inlineData` (or `inline_data`) part of the first candidate, base64-decode it, and return the bytes with the reported MIME type and a status in `ok`, `unavailable`, `rate_limited`, `invalid_response` or `skipped`.
7. IF the API key is missing, THEN THE Gemini_Client SHALL return status `skipped` and make no network call.
8. THE Backend SHALL NOT call any Imagen model.
9. THE Image_Style_Text and the request construction SHALL live in `api/lib/` and SHALL NOT appear in an endpoint file or in Frontend code.

### Requirement 6: Scene Image Storage and Serving

**User Story:** As the project owner, I want stored images verified and named by the server, so that uploads cannot carry scripts or surprise paths.

#### Acceptance Criteria

1. THE Media_Service SHALL identify an image by its leading bytes: PNG signature `89 50 4E 47 0D 0A 1A 0A`, JPEG signature `FF D8 FF`, WebP `RIFF` at offset 0 with `WEBP` at offset 8.
2. THE Media_Service SHALL accept an image only WHEN the sniffed type is one of PNG, JPEG or WebP, the MIME type reported by Gemini is `image/png`, `image/jpeg` or `image/webp` and matches the sniffed type, and the byte length is greater than 0 and at most `config_scene_image_max_bytes()`.
3. THE Media_Service SHALL name the stored file `uploads/scenes/<Slug>/v<version>-scene-<n>.<png|jpg|webp>`, choosing the extension from the sniffed type only, taking the Slug from the database row, and taking `<version>` and `<n>` from the validated request.
4. THE Media_Service SHALL create the Scene_Folder WHEN the folder is missing, write the bytes to a temporary file inside the Scene_Folder, rename it to the final name, and remove the temporary file on any failure.
5. THE `public/uploads/.htaccess` file SHALL serve `.png`, `.jpg`, `.jpeg` and `.webp` as `image/png`, `image/jpeg` and `image/webp`, and SHALL keep script execution disabled and double-extension script names denied.
6. THE Scene_Image files SHALL be served from the same origin as the Frontend, so that a canvas that draws them stays untainted and `captureStream` keeps working.
7. THE `media_delete` function SHALL delete a file only WHEN the relative path matches `uploads/narration/<name>.wav`, `uploads/video/<32 hex>.(mp4|webm)` or an Image_URL of the new shape (Requirement 15.4), and SHALL ignore every other string, including the old flat scenes shape, traversal, absolute paths, backslashes, NUL bytes and a trailing newline.
8. WHEN a Draft is deleted, THE Generator_Service SHALL delete every Scene_Image referenced by the `scenes_json` of its versions after the database transaction commits, then remove the Scene_Folder of that Explainer only WHEN the folder is empty, and a missing file or a non-empty folder SHALL NOT cause an error.
9. WHEN an Explainer is published, THE Generator_Service SHALL keep its Scene_Images, because a later re-render needs them.

### Requirement 7: Concurrency-Safe Persistence of Image_URL

**User Story:** As a member, I want two images that finish at the same time to both be saved, so that no illustration disappears.

#### Acceptance Criteria

1. THE Image_Service SHALL call the Image_Model and store the file before it opens the database transaction that records the Image_URL, so that no row lock is held during the Gemini call.
2. WHEN the Image_Service records an Image_URL, THE Image_Service SHALL run one transaction that reads the version row with `SELECT ... FOR UPDATE`, sets `image_url` on the requested Scene in the decoded list, re-validates the list in stored mode, writes `scenes_json`, and commits.
3. WHEN two Scene_Image_Action requests for different Scenes of the same version run at the same time, THE Image_Service SHALL end with both Image_URLs present in `scenes_json`.
4. IF the locked read shows that the requested Scene already has an Image_URL, THEN THE Image_Service SHALL roll back, KEEP the file it just stored (Requirement 18), and return `status` `existing` with the stored Image_URL of the winning request.
5. IF the database write fails after the retry of Requirement 19, THEN THE Image_Service SHALL KEEP the file it stored (Requirement 18) and return `status` `unavailable` with a Reason.
6. THE Image_Service SHALL change only the `image_url` of the requested Scene and SHALL leave every other Scene field and every other Scene unchanged.

### Requirement 8: Cost and Abuse Guardrails

**User Story:** As the project owner, I want image generation bounded and free for the member, so that spend cannot run away.

#### Acceptance Criteria

1. WHEN the requested Scene already has an Image_URL, THE Image_Service SHALL return `status` `existing` with that Image_URL and SHALL make no Gemini call and no rate-limit hit.
2. IF `SCENE_IMAGES_ENABLED` is false or the API key is missing, THEN THE Image_Service SHALL return `status` `disabled` with `image_url` null and SHALL make no Gemini call.
3. THE Image_Service SHALL allow at most 12 Gemini image calls per Member per rolling 60 seconds, and IF a Member exceeds that, THEN THE Backend SHALL respond with HTTP 429 and make no Gemini call.
4. THE Image_Service SHALL allow at most `scene_count + 2` Gemini image calls per explainer version (Recovery consumes none), counted on the server in the existing rate-limit table with a 30-day window, and IF the cap is reached, THEN THE Image_Service SHALL return `status` `limit_reached` with `image_url` null and make no Gemini call.
5. THE Image_Service SHALL count a call against both limits immediately before the Gemini request, and SHALL count no call for `existing`, `recovered`, `disabled`, `no_prompt` or a failed ownership check.
6. THE Image_Service SHALL create no Credit_Ledger row and SHALL NOT change any wallet balance for any outcome.
7. THE Backend SHALL make no Gemini image call in the generate request, in a search request, in an unauthenticated request, or in a loop on the server.
8. THE Frontend SHALL NOT retry a failed or limited Scene automatically, and SHALL send one request per Scene per Illustrating_Step or per click on "Illustrate missing scenes".
9. THE Backend SHALL write image diagnostics only to the App_Log (Requirement 20) and the PHP error log, and SHALL NOT log the API key, raw image bytes, or more than 80 characters of a prompt.

### Requirement 9: Illustrating Step in the Loader

**User Story:** As a member, I want to see progress while my pictures are made, so that the wait feels short and clear.

#### Acceptance Criteria

1. WHEN generation succeeds and the Draft has Scenes with an `image_prompt` and no `image_url` and `scene_images_enabled` is true, THE Frontend SHALL keep the Loader open and begin the Illustrating_Step.
2. WHILE the Illustrating_Step runs, THE Frontend SHALL update the Loader text to "Illustrating scene N of M..." where N is the number of Scenes started or finished (at most M) and M is the number of Scenes to illustrate.
3. THE Frontend SHALL run at most 2 Scene_Image_Action requests at the same time.
4. WHEN a Scene_Image_Action response returns an Image_URL, THE Frontend SHALL store it on the Draft's Scene in memory.
5. WHEN a Scene_Image_Action response has an Image_Status other than `ok` or `existing`, or the request fails, THE Frontend SHALL keep that Scene as a Card_Scene and SHALL continue with the remaining Scenes.
6. IF a response has Image_Status `disabled` or `limit_reached`, THEN THE Frontend SHALL stop sending requests for the remaining Scenes.
7. WHEN every Scene has been tried, THE Frontend SHALL call `hideLoader()` and open the Studio with the updated Draft.
8. IF `scene_images_enabled` is false, THEN THE Frontend SHALL skip the Illustrating_Step and open the Studio directly.
9. THE Frontend SHALL call `hideLoader()` on success, on error, and when the panel closes, as in spec 02b Requirement 6.9.
10. THE Frontend SHALL NOT cancel or repeat the generate request because of an image failure, and the Draft SHALL stay in My Space Drafts whatever the image result.

### Requirement 10: Illustrate Missing Scenes in the Studio

**User Story:** As a member, I want to add missing pictures later, so that a draft I reopen or a failed scene can still get an illustration.

#### Acceptance Criteria

1. WHILE the Studio shows a Draft with `scene_images_enabled` true and at least one Scene that has an `image_prompt` and no `image_url`, THE Studio SHALL show an "Illustrate missing scenes" button.
2. WHEN the Member selects "Illustrate missing scenes", THE Studio SHALL send one Scene_Image_Action request per missing Scene, at most 2 at the same time, and SHALL show progress text "Illustrating scene N of M..." in the Studio status line.
3. WHILE the Studio illustrates scenes, THE Studio SHALL disable "Render video", "Publish to catalog" and "Illustrate missing scenes".
4. WHEN a request returns an Image_URL, THE Studio SHALL store it on the Scene and SHALL redraw the static preview.
5. WHEN a response has Image_Status `disabled` or `limit_reached`, THE Studio SHALL stop sending requests and SHALL show a message that names the reason.
6. THE Studio SHALL NOT call the Scene_Image_Action without a click on "Illustrate missing scenes", except through the Illustrating_Step of Requirement 9.
7. THE Studio SHALL state that scene illustrations cost no extra credits.
8. WHEN every Scene has an `image_url`, THE Studio SHALL hide "Illustrate missing scenes".

### Requirement 11: Illustrated Canvas Renderer

**User Story:** As a viewer, I want a video with moving pictures and readable captions, so that it feels like a real explainer.

#### Acceptance Criteria

1. WHEN a Scene has an `image_url` and the image loads, THE Canvas_Renderer SHALL draw the image on the whole 960x540 canvas with cover-fit (scaled to cover, centered, cropped, aspect ratio preserved).
2. THE Canvas_Renderer SHALL assign Ken_Burns_Motion by Scene index: `zoom_in` for index 0, 3, 6, `zoom_out` for index 1, 4, 7, and `pan` for index 2, 5, 8.
3. WHILE an Image_Scene is drawn, THE Canvas_Renderer SHALL derive the zoom factor and pan offset from the Scene progress with a smooth ease-in-out curve, so that the motion has no jump at the start or end of a Scene.
4. THE Canvas_Renderer SHALL keep the drawn source region inside the image at every progress value, so that no empty edge appears.
5. THE Canvas_Renderer SHALL keep the zoom factor between 1.0 and 1.15 and SHALL pan by at most the surplus that the zoom factor leaves, so that the motion stays slow and gentle.
6. WHEN a Scene other than the first begins, THE Canvas_Renderer SHALL blend the previous Scene, drawn at its final progress, with the new Scene over `min(0.45, 0.25 x Scene duration)` seconds, using an alpha that rises from 0 to 1 and never leaves the range 0 to 1.
7. THE Canvas_Renderer SHALL draw on every Image_Scene frame a Caption_Bar near the bottom edge, with a paper-coloured fill, a 4-pixel ink border, a hard shadow, the Scene heading in the display font, and the Scene text limited to 2 lines.
8. THE Canvas_Renderer SHALL draw a progress bar along the bottom edge of every frame, Image_Scene and Card_Scene alike.
9. WHERE a Scene has no `image_url`, or its image fails to load or decode, THE Canvas_Renderer SHALL draw that Scene with the existing Card_Scene layout, and the Crossfade SHALL also work between a Card_Scene and an Image_Scene.
10. THE Studio SHALL load every Scene_Image before recording starts, with a timeout of 8 seconds per image, and SHALL treat a timeout as a failed image.
11. THE Canvas_Renderer SHALL draw all Scene text with canvas text methods and SHALL NOT insert any API-supplied text as HTML.
12. THE Studio SHALL load Scene_Images through `Api.mediaUrl` from the same origin and SHALL NOT set a cross-origin mode that would require extra headers.
13. THE Studio SHALL provide pure functions without DOM access for the cover-fit rectangle, the Ken_Burns_Motion transform, the easing curve and the Crossfade alpha, so that they can be checked in Node.

### Requirement 12: Recording and Upload Stay Unchanged

**User Story:** As a member, I want my render, save and publish steps to work exactly as before, so that nothing I rely on breaks.

#### Acceptance Criteria

1. THE Studio SHALL keep recording with `canvas.captureStream(30)`, the synced narration audio track, `MediaRecorder` and the type choice of `pickMimeType`.
2. THE Studio SHALL keep the timeline scaling to the audio length, the pause on a hidden tab, the cancel button and the silent-video fallback.
3. THE Studio SHALL keep uploading the recorded Blob with `upload_video` and saving the path in `media_path`, and the upload endpoint SHALL stay unchanged.
4. THE Studio SHALL keep the publish rule that a Draft with Scenes needs a saved video.
5. THE Generator_Service SHALL keep the 20-credit charge, the Request_Id idempotence and the Draft flow unchanged.
6. WHEN every Scene of a Draft is a Card_Scene, THE Canvas_Renderer SHALL draw the same card layout and progress strip as before this spec, with only the Crossfade between Scenes added.

### Requirement 13: Files, Cache Busting, Migration and Documentation

**User Story:** As a developer, I want the change to follow the project structure, so that later specs build cleanly.

#### Acceptance Criteria

1. THE Backend SHALL place image generation in `api/lib/gemini_client.php` (`gemini_generate_image`), the Image_Style_Text in `api/lib/gemini_image_prompt.php`, the action logic in `api/lib/scene_image_service.php`, and storage and validation in `api/lib/media.php`, and SHALL add the action only to `api/explainers.php`.
2. THE `api/explainers.php` endpoint SHALL stay thin: parse and validate input, call the Image_Service, return the Envelope.
3. WHEN a stylesheet or script under `public/` changes, THE Frontend SHALL raise its `?v=` value in `public/index.html` by 0.1 in the same change, and only for the files that changed.
4. THE Backend SHALL need no new table and no new column, because image data lives in `scenes_json` and the Version_Image_Cap uses the existing `xit_ai_search_rate_limit` table.
5. THE Frontend SHALL NOT contain the API key, the Image_Style_Text or any Gemini URL.
6. THE draft object returned by `generate`, `narrate`, `upload_video`, `draft` and `publish` SHALL include `scene_images_enabled` (true only WHEN `config_scene_images_enabled()` is true and an API key exists).

### Requirement 14: Correctness Properties and Tests

**User Story:** As a maintainer, I want automated checks for the new rules, so that validation, storage, cost and concurrency hold under any input.

#### Acceptance Criteria

1. THE test suite SHALL include property tests for Scene validation with `image_prompt` and `image_url`: acceptance and rejection, canonical idempotence, JSON round-trip, and acceptance of legacy Scenes without `image_prompt`.
2. THE test suite SHALL include a property test that a model-supplied `image_url` never survives validation.
3. THE test suite SHALL include property tests for image type sniffing and for stored file names.
4. THE test suite SHALL include a property test that `media_delete` touches only the three safe path shapes, including the new `uploads/scenes/<Slug>/v<version>-scene-<n>[-<8 hex>].<ext>` shape, and none of the old flat shape.
5. THE test suite SHALL include a database property test that a Scene with an existing `image_url` causes zero Gemini calls and no data change.
6. THE test suite SHALL include a database property test that concurrent Scene_Image_Action requests for different Scenes of one version never lose an `image_url`.
7. THE test suite SHALL include a database property test that no Scene_Image_Action outcome creates a Credit_Ledger row or changes a wallet balance.
8. THE test suite SHALL include a property test that the number of Gemini image calls for one version never exceeds `scene_count + 2` for any request sequence.
9. THE test suite SHALL include unit tests for the three new config accessors, for the request built by `gemini_generate_image`, for 401, 404 and 400 handling, for the `disabled` status, for Draft deletion removing Scene_Images, and for the `.htaccess` file.
10. THE repository SHALL include a throwaway Node script that checks the pure helpers of Requirement 11.13 over many generated inputs.
11. THE test suite SHALL use fake Gemini transports and make no live Gemini call.

### Requirement 15: Scene Images in a Folder per Explainer

**User Story:** As the project owner, I want each explainer's illustrations in one folder named after its slug, so that files are easy to find, import and clean up.

#### Acceptance Criteria

1. WHEN the Image_Service stores a Scene_Image, THE Media_Service SHALL write it to `public/uploads/scenes/<Slug>/v<version>-scene-<n>.<ext>`, where `<n>` is `scene_index + 1`, `<version>` is the validated `version_number`, and `<ext>` is the extension of the sniffed type.
2. IF the file `v<version>-scene-<n>.<ext>` already exists in the Scene_Folder, THEN THE Media_Service SHALL store the image as `v<version>-scene-<n>-<8 random lowercase hex characters>.<ext>` so that a browser never shows a stale cached image for a replaced file.
3. THE Image_Service SHALL read the Slug from the `xit_explainers` row selected by the owned Explainer id, and THE Image_Service SHALL ignore any slug, folder or file name supplied by the client.
4. THE Image_URL pattern SHALL be `\Auploads/scenes/[a-z0-9]+(?:-[a-z0-9]+)*/v[1-9][0-9]{0,2}-scene-[1-9][0-9]?(?:-[0-9a-f]{8})?\.(?:png|jpg|webp)\z`, combined with a limit of 120 characters on the Slug segment, and THE Generator_Service and THE Media_Service SHALL use this one pattern for stored-mode validation and for `media_delete`.
5. THE Image_URL pattern SHALL reject the old flat shape `uploads/scenes/<32 hex>.<ext>`, because the project owner re-imports seed data and files in the new shape.
6. IF the Slug read from the database does not match the Slug segment of the Image_URL pattern, THEN THE Image_Service SHALL return `status` `unavailable`, store no file, and make no Gemini call.
7. WHEN a Scene_Image is written, THE Media_Service SHALL create the Scene_Folder if missing, write a temporary file inside the Scene_Folder, rename it to the final name, and remove the temporary file on any failure.
8. WHEN a Draft is deleted, THE Generator_Service SHALL delete the Scene_Images listed in its versions and then call `rmdir` on the Scene_Folder built from that Explainer's own validated Slug, and the `rmdir` SHALL leave a non-empty folder in place without raising an error.
9. THE `public/uploads/.htaccess` rules SHALL apply to every Scene_Folder, because Apache applies a `.htaccess` file to all subdirectories below it, and the image MIME types, the disabled script execution and the double-extension deny rule SHALL therefore hold at `uploads/scenes/<Slug>/`.
10. WHEN an Explainer is published, THE Generator_Service SHALL leave its Slug, its Scene_Folder and its Scene_Images unchanged.

### Requirement 16: Illustrated Card Thumbnails

**User Story:** As a viewer, I want each card to show the explainer's first illustration, so that I can recognise a topic at a glance.

#### Acceptance Criteria

1. THE Backend SHALL return `thumbnail_url` on every item of the catalog list (`GET api/explainers.php`), of the direct search and semantic search results in `api/lib/search_service.php`, of the My Space items from `generator_my_space`, and in the explainer detail response for the returned version.
2. THE Backend SHALL set `thumbnail_url` to the `image_url` of the first Scene of the latest version (for the detail response, of the returned version) WHEN that value matches the Image_URL pattern, and to null in every other case, including a missing or invalid `scenes_json` and a first Scene without `image_url`.
3. THE Backend SHALL derive `thumbnail_url` from the stored `scenes_json` with prepared statements and stored-mode validation, and SHALL use no client-supplied value for it.
4. THE Backend SHALL keep the existing item fields of the three lists unchanged and SHALL make no Gemini call to produce `thumbnail_url`.
5. WHERE the item has a `thumbnail_url`, THE Frontend SHALL render the Card_Thumbnail as a lazy-loading `<img>` with source `Api.mediaUrl(thumbnail_url)`, an empty `alt` attribute, and `object-fit: cover` inside the 16:9 band.
6. WHERE the item has no `thumbnail_url`, THE Frontend SHALL render the Card_Thumbnail as one neutral paper-coloured placeholder that is the same for every lens and carries no text.
7. THE Frontend SHALL NOT render a `Video` or `Text only` marker and SHALL NOT colour the Card_Thumbnail by lens, while the lens badge on the card SHALL stay.
8. WHERE the detail response carries a `thumbnail_url`, THE Player modal SHALL use it as the `poster` of the `<video>` element, and SHALL set no poster WHERE it is null.
9. WHEN `public/js/cards.js`, `public/js/player.js` or `public/css/styles.css` changes, THE Frontend SHALL raise the `?v=` value of each changed file in `public/index.html` by 0.1 in the same change.

### Requirement 17: Seed Data Image Format and Documentation

**User Story:** As the project owner, I want the exact image format for seed data written down, so that I can import my own seed and files without breaking validation.

#### Acceptance Criteria

1. THE `design.md` of this spec SHALL state that every seeded scene `image_url` must have the form `uploads/scenes/<slug>/v<version>-scene-<n>.<ext>` where `<slug>` equals the `slug` of the seeded explainer, and that the file must exist at `public/uploads/scenes/<slug>/v<version>-scene-<n>.<ext>`.
2. THE `README.md` and `DEPLOY.md` files SHALL state the same format, the 8-hex suffix variant, the rule that the old flat shape is invalid, and the fact that scene image files are not part of the Git repository.
3. THE `sql/seed.sql` file SHALL stay valid without an image field, because a seeded scene without `image_url` reads as null and shows the neutral placeholder.
4. IF a seeded or imported `image_url` does not match the Image_URL pattern, THEN THE Generator_Service SHALL reject that scene list in stored mode, as for any other invalid stored value.

### Requirement 18: A Paid Image Is Never Deleted

**User Story:** As the project owner, I want an image that Gemini already returned and billed to stay on disk whatever happens next, so that a database hiccup never wastes money.

#### Acceptance Criteria

1. WHEN a Paid_Image has been stored, THE Image_Service SHALL NOT call `media_delete` on it on any later path, including a database error, a lost race, a corrupt re-read and an unexpected exception.
2. IF the locked read shows that another request already set `image_url` for the requested Scene, THEN THE Image_Service SHALL return `status` `existing` with the winner's Image_URL and SHALL leave the file it stored on disk, unreferenced, so that Recovery or a Draft delete can use it later.
3. IF persisting the Image_URL fails, THEN THE Image_Service SHALL return `status` `unavailable` and SHALL leave the stored file on disk.
4. THE Image_Service SHALL still remove its own temporary file inside `media_store_scene_image` on a failed write, because that file holds no complete Paid_Image.
5. WHEN a Draft is deleted, THE Generator_Service SHALL delete the Scene_Folder files as in Requirement 6.8, and a leftover unreferenced file in the Scene_Folder SHALL keep the folder in place.

### Requirement 19: Fresh Connection, Retried Write and Recovery

**User Story:** As the project owner, I want the image to be saved even when the database connection went stale during the slow Gemini call, and I want an image already on disk to be attached without paying again.

#### Acceptance Criteria

1. THE Image_Service SHALL accept an optional Pdo_Factory, and `api/lib/db.php` SHALL provide `db_connect_new()` that opens a new PDO connection with the same options as `db()` and never returns the shared one.
2. WHEN the Gemini call has returned and the image has been stored, THE Image_Service SHALL check the connection with `SELECT 1` inside a try block, and IF that check throws, THEN THE Image_Service SHALL open a new connection through the Pdo_Factory and use it for the persist step.
3. IF the persist step throws a connection-class error (MySQL error 2006, 2013, 2055 or a message that contains "server has gone away" or "Lost connection"), THEN THE Image_Service SHALL open a new connection through the Pdo_Factory and run the persist step once more, with no new Gemini call.
4. THE Image_Service SHALL run the persist step at most twice per request.
5. WHEN a Scene has no `image_url` and a file matching `uploads/scenes/<Slug>/v<version>-scene-<n>(-<8 hex>)?.(png|jpg|webp)` exists in its Scene_Folder, THE Image_Service SHALL perform Recovery BEFORE the rate limits and the Gemini call: choose the newest file by modification time, accept it only WHEN its name matches `MEDIA_SCENE_URL_PATTERN` and its leading bytes sniff to the same extension as its file name, attach it through the same locked write, and return `status` `recovered` with its Image_URL.
6. THE Recovery SHALL make no Gemini call and SHALL take no rate-limit counter (neither `img:u:` nor `img:v:`).
7. IF no valid file is found, or the locked write fails, THEN THE Image_Service SHALL continue to the normal path, or return `unavailable` with a Reason when the write failed after the retry.
8. THE Frontend SHALL treat `recovered` as a success exactly like `ok` and `existing`.
9. THE `README.md` and `DEPLOY.md` files SHALL state how to reset a stuck draft: delete the row with `subject_key = 'img:v:<explainer id>:<version>'` from `xit_ai_search_rate_limit`.

### Requirement 20: Server Diagnostics Log

**User Story:** As the project owner, I want a log file on the server that shows every step of an image run, so that I can find the cause of a failure on shared hosting without a server error log.

#### Acceptance Criteria

1. THE Backend SHALL provide `app_log(string $channel, string $event, array $context = []): void` in `api/lib/app_log.php` that appends one JSON line with the keys `ts` (ISO-8601), `channel`, `event` and `context` to the App_Log.
2. THE Config SHALL provide `config_app_log_enabled()` (`APP_LOG_ENABLED`, unset or blank is true, parsed like `SCENE_IMAGES_ENABLED`) and `config_app_log_path()` (`APP_LOG_PATH`, default `<project root>/logs/log.txt`), and `.env.example` SHALL list both keys with placeholder values.
3. WHILE `APP_LOG_ENABLED` is false, THE `app_log` function SHALL write nothing.
4. THE `app_log` function SHALL create the Log_Directory WHEN it is missing, together with a `.htaccess` file that contains `Require all denied` and an empty `index.html`.
5. THE repository SHALL contain `logs/.htaccess` with `Require all denied`, `.gitignore` SHALL ignore the other contents of `logs/`, and the deployment bundle and `deploy/bundle-manifest.json` SHALL include `logs/.htaccess`.
6. WHEN the App_Log exceeds 1048576 bytes, THE `app_log` function SHALL rename it to `log.1.txt` in the same directory, overwriting an older `log.1.txt`, and start a new file.
7. THE `app_log` function SHALL replace the value of any context key whose name contains `key`, `secret`, `token`, `password`, `cookie`, `session`, `authorization` or `email` with `[redacted]`, SHALL replace any string value that looks like an API key (`AIza` followed by at least 20 URL-safe characters), an email address or a session id with `[redacted]`, SHALL truncate any key named `prompt` to 80 characters, and SHALL log byte data only as a size.
8. IF writing the App_Log fails for any reason (unwritable path, full disk, JSON failure), THEN THE `app_log` function SHALL return without raising an error and without output.
9. THE Image_Service SHALL log through `app_log('scene_image', <event>, <context>)` each of these events: `request` (explainer id, version, scene index, user id), `early_return` (existing, disabled, no_prompt, limit_reached, rate_limited, unavailable, each with its cause), `recovered`, `gemini_result` (status, HTTP status when available, MIME, byte size, duration in milliseconds), `validation` (result), `stored` (relative path), `db_check` (connection check result), `db_reconnect`, `db_write_attempt` (attempt number, exception class and message, or commit ok), and `final` (status, reason).
10. WHEN `gemini_generate_image` fails, THE Gemini_Client SHALL log through `app_log('gemini', 'image_failed', ...)` the HTTP status and the error body truncated to 300 characters, never the API key.
11. THE Backend SHALL pass the Image_Service enough context to be logged without the API key, the request cookie or the user email.

### Requirement 21: Response Reason and Browser Console Log

**User Story:** As a member or the project owner, I want the browser to show why an image failed, so that I can report the cause without server access.

#### Acceptance Criteria

1. WHEN the Image_Status is none of `ok`, `existing` and `recovered`, THE Scene_Image_Action response SHALL include `reason`, a string of at most 160 characters, for example `db_write_failed: PDOException SQLSTATE[HY000] 2006`.
2. THE Reason SHALL contain only a category, an exception class name and the SQLSTATE or error code, and SHALL NOT contain the API key, a prompt, an email, a file-system path or raw image data.
3. WHEN the Image_Status is `ok`, `existing` or `recovered`, THE response SHALL carry `reason` null.
4. THE `illustrateScenes` function in `public/js/studio.js` SHALL open one `console.groupCollapsed` per run, SHALL call `console.info` for each scene request (scene index, start time) and each response (status, reason, image_url, duration in milliseconds), SHALL call `console.warn` for every failure, and SHALL end with a `console.table` summary, all prefixed `[xplain-it illustrate]`.
5. THE console output SHALL contain no API key and no prompt text.
6. THE Frontend `illustrateScenes` function SHALL be used by both the Loader flow in `generator.js` and the Studio button, so that one implementation logs for both.
7. WHEN `public/js/studio.js` changes, THE Frontend SHALL raise its `?v=` value in `public/index.html` by 0.1 in the same change.

### Requirement 22: Tests and Steering for the Paid-Image Fix

**User Story:** As a maintainer, I want automated checks for the new behaviour and a steering line that protects it, so that a paid image is never lost again.

#### Acceptance Criteria

1. THE test suite SHALL include a database test that a persist failure after storing keeps the file on disk and writes an exception log line.
2. THE test suite SHALL include a database test that a dead connection triggers the Pdo_Factory, the write succeeds on the new connection, and the transport was called once.
3. THE test suite SHALL include a database property test that Recovery attaches an existing valid file with zero transport calls and zero rate-limit counter changes.
4. THE test suite SHALL include a property test that `app_log` never writes a fake API key, a fake email or a fake session id, that it truncates prompts to 80 characters, and that it never throws for an unwritable path.
5. THE test suite SHALL include an example test for the size cap rotation and a test that `logs/.htaccess` contains `Require all denied`.
6. THE `.kiro/steering/tech.md` file SHALL state that a paid image is never deleted after Gemini returns it and that failures are logged to the server log file, never with secrets.
7. THE `tests/DeploymentBundleTest.php` file SHALL assert that `logs/.htaccess` is in the bundle and that no other file of `logs/` is.
