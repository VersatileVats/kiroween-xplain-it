# Design Document

## Overview

Spec 02c adds AI illustrations and motion to the video explainer. It touches five places and adds no database object.

| Area | Change |
| --- | --- |
| Config and steering | `config_gemini_image_model()`, `config_scene_images_enabled()`, `config_scene_image_max_bytes()`, `.env.example`, `tech.md`, README, DEPLOY. |
| Generation contract | The explainer schema and prompt add `image_prompt` per scene. `generator_validate_scenes` carries `image_prompt` and `image_url` in its canonical form. |
| Image action | `POST api/explainers.php?action=scene_image` generates, stores and records one scene image per request. Logic is in a new `api/lib/scene_image_service.php`. |
| Media | `api/lib/media.php` gains image sniffing, validation, storage and deletion. Images live in one folder per explainer, `uploads/scenes/<slug>/` (Requirement 15). `public/uploads/.htaccess` serves images. |
| Frontend | The generate flow gains an Illustrating step in the existing loader. The Studio canvas draws full-bleed images with Ken Burns motion, crossfades, a caption bar and a progress bar. A Studio button illustrates missing scenes. Catalog, search and My Space cards show the first scene image as thumbnail, and the Player uses it as poster (Requirement 16). |

The 20-credit charge, the draft flow, TTS, `MediaRecorder` capture, `upload_video` and publishing are not changed.

### Key design decisions

| Decision | Choice | Alternatives considered | Reason |
| --- | --- | --- | --- |
| Where image calls happen | One image per `scene_image` request, never inside `generate`. | Generate all images in the generate request. | Shared hosting limits a request to about 30 seconds. The generate request already spends up to 25 s on text and TTS. One image per request keeps each call short and lets the browser show progress. |
| Endpoint and body | `POST api/explainers.php?action=scene_image`, body `{ id, version_number, scene_index }`. | New `api/scene-image.php`, or the field name `explainer_id`. | `structure.md` says to extend existing domain files. `id` matches `narrate`, `publish` and `delete_draft`. `explainer_id` is not accepted, so there is one spelling to document and test. |
| Who may call | The Draft owner, or the owner of an own published explainer that has no video. Implemented by calling `media_require_owned_uploadable`. | Any Member, or Drafts only. | The same rule already governs `upload_video`, so the same people who may render a video may illustrate it. No new ownership code. |
| Image data location | `image_url` inside each scene in `scenes_json`. | A new table or column. | No migration. The data is only read together with the scenes. |
| Per-version cap storage | A row in the existing `xit_ai_search_rate_limit` table, key `img:v:<explainer id>:<version>`, 30-day window, limit `scene_count + 2`, taken with the existing `rate_limit_take`. | A new `image_calls` column in `xit_explainer_versions`, or a counter inside `scenes_json`. | A column needs a migration and a schema mirror. A counter inside `scenes_json` pollutes validated content and races with the image writes. The rate-limit table is already server-side, transactional and tested. The 30-day window is long enough that a Draft cannot be milked, and a deleted draft leaves one tiny row. The trade-off is that the cap resets after 30 days, which is acceptable because ownership and the paid draft are still required. |
| Concurrency | Call Gemini first, store the file, then lock the version row with `SELECT ... FOR UPDATE`, modify the decoded list in PHP and write it back. | `JSON_SET(scenes_json, '$[i].image_url', ...)` on a single path. | `JSON_SET` works on MySQL 8 and MariaDB, but it skips the stored-mode re-validation and cannot detect "already set" without a second statement. The lock is held for a few milliseconds and never during the Gemini call. |
| Image failure behaviour | HTTP 200 with a status and a null `image_url`. | HTTP 5xx. | The Draft is paid and intact. The client simply keeps a card scene. Only caller errors (401, 400, 404) and the Member rate limit (429) use error codes. |
| Status precedence | `existing`, then `disabled`, then `no_prompt`, then rate limits, then the Gemini call. | Check `disabled` first. | Returning an already stored URL is free and harmless, even with images switched off. |
| Image folder and names | `uploads/scenes/<slug>/v<version>-scene-<n>.<ext>`, with `-<8 hex>` appended when the plain name already exists. | Keep the flat `<32 hex>` names. | The user chose one folder per explainer named by slug. Readable names make the user's own seed import simple. The plain name is deterministic, so the 8-hex suffix is the cache-busting fallback when a cleared scene is re-illustrated or a file is left over. The slug is stable after creation and comes only from the database row. |
| Old flat shape | Dropped. The single URL pattern accepts only the new shape. | Accept both shapes. | The user re-imports seed data and files. One pattern is simpler to validate, test and keep safe in `media_delete`. Existing flat-shape rows or files on a dev database are not served by validation and must be cleared or re-imported. |
| Thumbnail source | `thumbnail_url` is derived in PHP from the first scene of the latest version's `scenes_json` (selected with prepared statements already used by each list), validated with the shared pattern. | A new column or a join table. | No schema change. A malformed or flat-shape value gives null instead of failing the list. |
| Text-only cards | No marker and no lens colour band. | Keep the `Video` / `Text only` marker. | Every explainer now has scenes and a video, so the marker carries no information. A neutral placeholder is used when no image exists. |
| Image file retention | Scene images are deleted with their Draft and kept after publish. | Delete after the video is saved. | A published explainer without a video may be rendered again, which needs the images. The files are small (4 MB cap, typically 0.3 to 1 MB). |
| Missing API key | Treated as `disabled`. | Return `unavailable`. | Matches how narration treats a missing key and avoids a Gemini call that cannot work. |
| Style text | A fixed Image_Style_Text is prepended server-side to every `image_prompt`. | Trust the model's `image_prompt` alone. | The generate prompt asks for cohesive prompts, but a server-side style block guarantees the look and the "no text" rule even when a prompt drifts. |
| Reduced motion | The Ken Burns motion is part of the produced video file and is not switched off by `prefers-reduced-motion`. | Disable motion. | The setting governs interface animation. The output is a recorded file that the Member explicitly asked to render. |
| JS tests | A throwaway Node script, `tests/js/studio-helpers.check.js`, checks the pure helpers with random inputs. No JS framework is added. | Vitest. | Same decision as spec 02b: the repo has no JS toolchain. `studio.js` already exports through `module.exports` when `module` exists. |

### Research notes

- Gemini image generation uses the normal `generateContent` call. `generationConfig.responseModalities` is set to `["IMAGE"]` and `generationConfig.imageConfig.aspectRatio` selects the shape, `16:9` being a supported value. The image comes back as base64 in an `inlineData` part ([Gemini image generation docs](https://ai.google.dev/gemini-api/docs/image-generation)). Content was rephrased for compliance with licensing restrictions.
- The model name `gemini-3.1-flash-lite-image` and the request shape come from the product request. Because model names change often, the name lives only in config and is documented as overridable, and the first manual check in the final task confirms it against the live account.
- `MediaRecorder` records a canvas stream only when the canvas is not tainted. Images from another origin without CORS headers would taint it. Serving Scene_Images from `public/uploads/scenes/` on the same origin avoids that ([MDN: CORS-enabled images in canvas](https://developer.mozilla.org/en-US/docs/Web/HTML/CORS_enabled_image)).

## Architecture

```mermaid
flowchart LR
  subgraph Browser
    GJ[generator.js] -->|illustrate, 2 at a time| ST[studio.js]
    ST -->|POST scene_image| API
    ST -->|draw + record + upload_video| API
    LD[loader.js showLoader] --- GJ
  end
  subgraph PHP[Hostinger PHP]
    API[api/explainers.php] --> SIS[scene_image_service.php]
    SIS --> GC[gemini_client.php gemini_generate_image]
    GC --> GIP[gemini_image_prompt.php style text]
    SIS --> MD[media.php sniff, store, delete]
    SIS --> GS[generator_service.php validate scenes]
    SIS --> RL[search_service.php rate_limit_take]
  end
  GC -->|generateContent IMAGE| GEM[(Gemini API)]
  SIS --> DB[(xit_explainer_versions.scenes_json, xit_ai_search_rate_limit)]
  MD --> FS[(public/uploads/scenes)]
```

### Generate, illustrate, render flow

```mermaid
sequenceDiagram
  participant U as Member
  participant G as generator.js
  participant E as explainers.php
  participant S as scene_image_service
  participant M as Gemini
  U->>G: Generate
  G->>E: POST generate (loader: Generating...)
  E-->>G: draft (scenes with image_prompt, image_url null), scene_images_enabled
  loop each scene, 2 at a time, no retry
    G->>E: POST scene_image {id, version_number, scene_index}
    E->>S: scene_image_run
    S->>S: owner check, existing? disabled? no_prompt? rate limits
    S->>M: generateContent IMAGE 16:9
    M-->>S: inline image
    S->>S: sniff, size cap, store file, lock row, set image_url, commit
    S-->>G: {status, image_url, scene_index}
    Note over G: loader: Illustrating scene N of M...
  end
  G->>G: hideLoader, open Studio
  U->>G: Render video (canvas draws images, records, uploads as before)
```

### Frame composition

```mermaid
flowchart TD
  T[time t] --> SA[sceneAt]
  SA --> CF{index > 0 and localT < fade?}
  CF -- yes --> PREV[draw previous scene at progress 1]
  CF -- no --> CUR
  PREV --> CUR[draw current scene with alpha]
  CUR --> IMG{image loaded?}
  IMG -- yes --> KB[cover-fit + Ken Burns, then caption bar]
  IMG -- no --> CARD[existing card layout]
  KB --> PB[progress strip]
  CARD --> PB
```

## Components and Interfaces

### Config (`api/lib/config.php`)

```php
const CONFIG_IMAGE_MODEL_DEFAULT = 'gemini-3.1-flash-lite-image';
function config_gemini_image_model(): string;            // GEMINI_IMAGE_MODEL, trimmed, default above
function config_scene_images_enabled(?array $sources = null): bool;
// SCENE_IMAGES_ENABLED: unset/blank => true; false|0|off|no (case-insensitive, trimmed) => false; anything else => true
function config_scene_image_max_bytes(): int;            // SCENE_IMAGE_MAX_BYTES, default 4194304, clamp 262144..8388608
```

`config_scene_images_enabled` looks only at the flag. The API-key check lives in the service (`scene_image_available()` below), so the flag can be tested without a key.

### Gemini client (`api/lib/gemini_client.php`, `api/lib/gemini_image_prompt.php`)

`gemini_image_prompt.php` (new):

```php
const SCENE_IMAGE_STYLE = 'Clean flat editorial study-zine illustration, bold ink outlines, warm paper-toned accents, simple shapes, uncluttered 16:9 composition. The image contains no text, no letters, no numbers, no captions and no logos.';
function gemini_image_build_prompt(string $imagePrompt): string;   // SCENE_IMAGE_STYLE . "\n\nScene: " . sanitized prompt
```

`gemini_explainer_prompt.php` requires this file and uses `SCENE_IMAGE_STYLE` in its `image_prompt` instruction, so the two texts cannot drift apart.

`gemini_client.php` (edit):

```php
const GEMINI_IMAGE_TIMEOUT_SECONDS = 20;
/** @return array{ok:bool, bytes:?string, mime:?string, status:string}  status: ok|unavailable|rate_limited|invalid_response|skipped */
function gemini_generate_image(string $imagePrompt, ?callable $transport = null): array;
```

Request body (the key is only in the `x-goog-api-key` header):

```json
{
  "contents": [ { "role": "user", "parts": [ { "text": "<SCENE_IMAGE_STYLE>\n\nScene: <image_prompt>" } ] } ],
  "generationConfig": { "responseModalities": ["IMAGE"], "imageConfig": { "aspectRatio": "16:9" } }
}
```

It reuses `gemini_post_generate` (single attempt, status mapping, failure logging) with `$maxBytes = intdiv(config_scene_image_max_bytes() * 4, 3) + 65536`. `gemini_post_generate` passes a `$topic` string that is logged truncated; the image call passes the literal `'scene image'`, so the prompt is not logged. The function scans `candidates[0].content.parts` for the first part with `inlineData` or `inline_data`, base64-decodes `data` strictly, and returns `invalid_response` when no image part exists, the data is not valid base64, or the result is empty. No Imagen model name or `:predict` endpoint appears anywhere.

### Scenes (`api/lib/gemini_explainer_schema.php`, `gemini_explainer_prompt.php`, `generator_service.php`)

Schema: each scene gains `'image_prompt' => ['type' => 'STRING', 'maxLength' => GEMINI_EXPLAINER_SCENE_IMAGE_PROMPT_MAX_LENGTH]` (300), added to `required` and `propertyOrdering` (after `theme`).

Prompt additions (inside the existing rules list):

- "Each scene has an image_prompt: one concrete, engaging illustration for that beat of about 5 seconds."
- "All image_prompt values describe one visually cohesive set: {SCENE_IMAGE_STYLE}"
- "An image_prompt never asks for text, letters, numbers, captions, signs or logos inside the picture."

Validator:

```php
const SCENE_IMAGE_PROMPT_MIN = 1; const SCENE_IMAGE_PROMPT_MAX = 300;
// One shared pattern, defined once in media.php (MEDIA_SCENE_URL_PATTERN) and reused here and in media_delete.
// The lookahead caps the slug folder at 120 characters (xit_explainers.slug is VARCHAR(120)).
const SCENE_IMAGE_URL_PATTERN = '#\Auploads/scenes/(?=[^/]{1,120}/)[a-z0-9]+(?:-[a-z0-9]+)*/v[1-9][0-9]{0,2}-scene-[1-9][0-9]?(?:-[0-9a-f]{8})?\.(?:png|jpg|webp)\z#';
const SCENES_MODE_GENERATED = 'generated'; const SCENES_MODE_STORED = 'stored';

function generator_validate_scenes(mixed $raw, string $mode = SCENES_MODE_STORED): array;
```

| Field | `generated` mode (model output) | `stored` mode (database, seed, legacy) |
| --- | --- | --- |
| `image_prompt` | required, `generator_clean_text(..., 1, 300, false)` | optional; absent or null becomes null; a non-null value must pass the same text check |
| `image_url` | discarded, output is null | absent or null becomes null; a non-null value must match `SCENE_IMAGE_URL_PATTERN`, else rejected |

The canonical scene is `{start, duration, heading, text, items, theme, image_prompt, image_url}`. Both new keys are always present and are a string or null, so canonicalizing twice gives the same value. `generator_validate_output` calls the validator in `generated` mode. Every reader of stored data (`generator_load_owned`, the image service, the seed test) uses `stored` mode, the default, so existing callers and tests keep working without a mode argument.

`generator_load_owned` adds `scene_images_enabled` to the draft shape, computed as `config_scene_images_enabled() && config_gemini_api_key() !== null`. It still returns the decoded `scenes` as stored, so seeded scenes without the new keys reach the browser without them. The Frontend treats a missing `image_url` as null.

`generator_generate` stores the canonical `generated`-mode scenes, so `image_prompt` is saved and `image_url` is null. It makes no image call.

`generator_delete_draft` additionally decodes each deleted version's `scenes_json` before the delete, collects every `image_url` that matches the pattern, and passes them to `media_delete` after the commit, next to the existing video and narration paths. It also reads the Explainer's `slug` before the delete. After the files are removed it calls `media_remove_scene_folder($slug)`, which builds `uploads/scenes/<slug>` only when the slug matches `\A[a-z0-9]+(?:-[a-z0-9]+)*\z` (at most 120 characters), checks that the resolved directory is a real directory directly inside `uploads/scenes/`, and runs `rmdir` (silenced, so a non-empty folder stays). It never uses `rm -r`, a glob, or a client-supplied value.

**Slug rules (checked in `generator_service.php`).** `generator_slugify` produces lowercase `a-z0-9` separated by single hyphens, trimmed of leading and trailing hyphens, at most `GENERATION_SLUG_MAX` = 100 characters, with the fallback `explainer`. `generator_unique_slug` may append `-2`, `-3`, ... so a generated slug can reach about 105 characters. The column is `VARCHAR(120)`. The pattern therefore allows 1 to 120 characters, which also covers hand-written seed slugs. A slug is never changed after creation (publish does not touch it).

### Media (`api/lib/media.php`)

```php
const MEDIA_SCENE_SUBDIR = 'uploads/scenes';
function media_sniff_image(string $head): ?string;   // 'png' | 'jpg' | 'webp' | null
function media_image_mime_ext(string $declared): ?string;  // image/png->png, image/jpeg->jpg, image/webp->webp, else null
/** Returns the extension; throws InvalidArgumentException when type, signature match or size fails. */
function media_validate_scene_image(string $declaredMime, string $bytes, int $maxBytes): string;
const MEDIA_SCENE_URL_PATTERN = '...';   // the SCENE_IMAGE_URL_PATTERN above, defined once here
function media_scene_slug_valid(string $slug): bool;   // \A[a-z0-9]+(?:-[a-z0-9]+)*\z and strlen 1..120
/** Writes uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext> via temp file and rename; returns the relative path. */
function media_store_scene_image(string $bytes, string $ext, string $slug, int $version, int $sceneNumber, ?string $webRoot = null): string;
function media_remove_scene_folder(string $slug, ?string $webRoot = null): void;   // rmdir only if empty
function media_delete(string $relativePath, ?string $webRoot = null): void;   // new scenes shape only
```

`media_store_scene_image` throws `InvalidArgumentException` unless the slug is valid, `1 <= version <= 999` and `1 <= sceneNumber <= 99`. It creates `public/uploads/scenes/<slug>/` with `mkdir(..., 0755, true)` when missing, writes `.tmp-<16 hex>` inside that folder with `LOCK_EX`, and picks the final name: `v<version>-scene-<n>.<ext>` when no file of that name exists, else `v<version>-scene-<n>-<8 random hex>.<ext>` (retrying the random suffix a few times if it collides). The final name is claimed atomically with `link(tmp, final)`, which fails when the target exists, followed by `unlink(tmp)`; this is used instead of a bare `rename()` (which would silently overwrite). Two parallel requests for the same scene may both reach this step before the row lock. The first claims the plain name, the second fails the `link()` and takes the suffixed name, so each request owns a distinct file. The loser's rollback (`existing`) then deletes only its own file and never the winner's. Where `link()` is unavailable on the host, the fallback is `rename()` to the suffixed name only. The temp file is removed on every failure. The returned path is validated against `MEDIA_SCENE_URL_PATTERN` before it is returned.

Signatures: PNG `\x89PNG\r\n\x1a\n` at offset 0, JPEG `\xFF\xD8\xFF` at offset 0, WebP `RIFF` at 0 and `WEBP` at 8. `media_validate_scene_image` accepts only when the declared MIME maps to an extension, the sniffed extension is the same, and `0 < strlen($bytes) <= $maxBytes`. The stored name never uses the declared MIME or any client value. The slug comes from the database row, the version from the validated request, and the scene number from `scene_index + 1`.

`media_store_scene_image` follows `media_store_video_stream`: create the directory if needed, write a temp file, `rename()` to the final name, unlink the temp file on any failure. `media_delete` replaces its scenes pattern with `MEDIA_SCENE_URL_PATTERN` (new shape only, old flat shape dropped) and still rejects every non-matching string before touching the disk. It deletes a single file and never a directory.

`public/uploads/.htaccess` gains:

```apache
AddType image/png .png
AddType image/jpeg .jpg .jpeg
AddType image/webp .webp
```

The existing `RemoveHandler`, `RemoveType`, the double-extension `FilesMatch` deny rule and `Options -Indexes` stay. A file named `x.php.png` is still denied by that rule.

### Image service (`api/lib/scene_image_service.php`, new)

```php
const SCENE_IMAGE_USER_LIMIT = 12;  const SCENE_IMAGE_USER_WINDOW = 60;
const SCENE_IMAGE_VERSION_WINDOW = 2592000;   // 30 days
const SCENE_IMAGE_VERSION_EXTRA = 2;
const SCENE_IMAGE_STATUSES = ['ok','existing','disabled','unavailable','rate_limited','invalid_response','no_prompt','limit_reached'];

function scene_image_available(): bool;   // config_scene_images_enabled() && config_gemini_api_key() !== null

/** @return array{status:string, image_url:?string, scene_index:int} */
function scene_image_run(PDO $pdo, int $userId, array $body, ?callable $transport = null, ?string $webRoot = null): array;
```

`scene_image_run` steps:

1. Parse `id`, `version_number`, `scene_index` with `validation_strict_int`. Throw `ApiError(400)` when missing, not an integer, or below the minimum.
2. `media_require_owned_uploadable($pdo, $userId, $id)` (404 for foreign, missing, unscened, or video-already-saved published). Compare `version_number` with the returned latest version (404 on mismatch).
3. Read the version's `scenes_json` and decode it with `generator_validate_scenes($raw, 'stored')`. Corrupt or invalid stored scenes give `status = unavailable`. `scene_index` outside `0..count-1` gives `ApiError(404)`.
4. If the scene has an `image_url`, return `existing` with that URL. No limit is taken.
5. If `!scene_image_available()`, return `disabled`.
6. If the scene has no `image_prompt`, return `no_prompt`.
7. `rate_limit_take('img:u:<userId>', 12, 60)`. When false, throw `ApiError(429, 'Too many illustration requests, try again shortly')`.
8. `rate_limit_take('img:v:<id>:<version>', count + 2, 2592000)`. When false, return `limit_reached`.
9. `gemini_generate_image($scene['image_prompt'], $transport)`. A status other than `ok` is returned as is, with `skipped` mapped to `disabled`.
10. `media_validate_scene_image(...)`. On failure return `invalid_response`.
11. `media_store_scene_image($bytes, $ext, $slug, $version, $scene_index + 1)`. The slug comes from the `xit_explainers` row (`media_require_owned_uploadable` returns the explainer id, and the service selects `slug` with a prepared statement). An invalid slug (`media_scene_slug_valid` false) returns `unavailable` before step 9, so no Gemini call is wasted. A `RuntimeException` returns `unavailable`.
12. Persist (below, and Change 3). The stored file is never deleted after step 11 (Requirement 18).

Persist, in one transaction:

```sql
SELECT scenes_json FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = ? FOR UPDATE;
-- PHP: decode (stored mode); if scene[i].image_url is set: rollback, KEEP own file, return existing (winner URL)
-- PHP: scene[i].image_url = <path>; re-validate (stored mode); encode canonical JSON
UPDATE xit_explainer_versions SET scenes_json = ? WHERE explainer_id = ? AND version_number = ?;
COMMIT;
```

Only the requested scene's `image_url` is modified. Two concurrent requests for different scenes serialize on the row lock. The second reads the first one's result and writes both. Two concurrent requests for the same scene end with one referenced image and `existing` for the loser. The loser's file stays on disk, unreferenced (it was paid for; Change 3). The row lock is never held across the Gemini call.

No code in this file calls `credit_apply`, `credit_*` or writes `xit_credit_ledger` or `xit_wallets`.

### Endpoint (`api/explainers.php`)

| Method and action | Auth | Body | Result |
| --- | --- | --- | --- |
| `POST ?action=scene_image` | session | JSON `{id, version_number, scene_index}` | `{status, image_url, scene_index}` |

Changes: `'scene_image'` joins the POST allow-list. After the JSON content-type and size checks, the branch calls `scene_image_run($pdo, $userId, $body, $imageTransport)` and wraps the result in `envelope_success`. `explainers_handle` gains a final parameter `?callable $imageTransport = null` so tests can inject a fake transport. The branch reads the body with the existing 4096-byte JSON limit. It does not use the `id` pre-parse that `narrate` and `publish` share, because the action needs three fields.

### Frontend

#### `public/js/studio.js` (edit)

Pure helpers (no DOM, exported through the existing `api` object and `module.exports`):

```js
var KB_MAX_ZOOM = 1.12;
function easeInOut(p)                         // 0.5 - 0.5 * cos(pi * clamp(p, 0, 1)); 0 at 0, 1 at 1, monotone
function kenBurnsMode(index)                  // ['zoom_in','zoom_out','pan'][index % 3]
function kenBurnsTransform(index, progress)   // { zoom, panX, panY }, pan values in [-1, 1]
function coverRect(imgW, imgH, dstW, dstH, zoom, panX, panY)   // { sx, sy, sw, sh } source rectangle
function fadeSeconds(duration)                // min(0.45, 0.25 * duration)
function crossfadeAlpha(localT, fade)         // clamp(localT / fade, 0, 1); 1 when fade <= 0
function missingSceneIndexes(scenes)          // indexes with image_prompt and no image_url
function progressText(n, m)                   // "Illustrating scene N of M..."
function runPool(items, limit, worker)        // at most `limit` workers at once; worker may return 'stop'
```

Motion definitions, with `e = easeInOut(progress)`:

| Mode | zoom | panX | panY |
| --- | --- | --- | --- |
| `zoom_in` | `1 + (KB_MAX_ZOOM - 1) * e` | 0 | 0 |
| `zoom_out` | `KB_MAX_ZOOM - (KB_MAX_ZOOM - 1) * e` | 0 | 0 |
| `pan` | `1.1` | `dir * (2 * e - 1)` with `dir = +1` when `floor(index / 3)` is even, else `-1` | 0 |

Cover-fit: `s = max(dstW / imgW, dstH / imgH)`, `sw = dstW / (s * zoom)`, `sh = dstH / (s * zoom)`, `sx = (imgW - sw) / 2 + panX * (imgW - sw) / 2`, `sy = (imgH - sh) / 2 + panY * (imgH - sh) / 2`. Because `|panX|, |panY| <= 1` and `zoom >= 1`, `0 <= sx`, `sx + sw <= imgW`, and the same for y. The destination rectangle is always the full canvas, so the image is full-bleed.

Drawing (all text through `fillText`):

- `drawImageScene(ctx, scene, img, index, localT, progress, alpha)`: `ctx.globalAlpha = alpha`, `drawImage(img, sx, sy, sw, sh, 0, 0, 960, 540)`, then `drawCaptionBar`.
- `drawCaptionBar(ctx, scene, alpha)`: bar at x 32, width 896, bottom edge 32 px above the canvas bottom (above the progress strip). Paper fill `#FAF6EE`, 4 px ink stroke, 8 px hard shadow in ink. A theme-colour label block on the left holds the heading (`800 26px` display font, one line, ellipsised). The scene text uses `500 22px` body font, at most 2 lines through the existing `wrapLines`.
- `drawProgressStrip(ctx, theme, totalProgress)`: the existing strip code moved out of `drawScene` so both layouts use one copy.
- `drawScene` gains an optional `alpha` multiplier applied to its fills, so card scenes also crossfade. With `alpha = 1` it draws as before.
- `drawFrame(ctx, scenes, images, t, total)`: `hit = sceneAt(scenes, t)`. If `hit.index > 0` and `crossfadeAlpha(hit.localT, fadeSeconds(duration)) < 1`, draw the previous scene at progress 1 with alpha 1, then draw the current scene with the crossfade alpha. Each scene is drawn as an Image_Scene when `images[index]` is a loaded image, otherwise as a card. The strip is drawn last.

Loading images before a render: `loadSceneImages(scenes)` creates one `Image` per scene that has an `image_url`, sets `src = Api.mediaUrl(image_url)` (no `crossOrigin`), resolves to the element on `load` (and `decode()` when available), and to null on `error` or after 8 seconds. It returns an array parallel to `scenes`. The result is stored in `session.images`. `onRenderClick` awaits it before `startRender`, and `startRender` calls `drawFrame` with `session.images`. `scaleTimeline` keeps every key of each scene, so the index mapping is unchanged.

The static preview in `open` and after illustrating calls the same loader and draws `drawFrame` at `t = 0`.

Illustrating:

```js
function illustrateScenes(draft, options)   // options: { onProgress(text), onScene(index, result) }
// returns Promise<{ done, failed, stopped: 'disabled'|'limit_reached'|null }>
```

It computes `missingSceneIndexes(draft.scenes)`, runs `runPool(indexes, 2, worker)`, and for each index calls `Api.post('explainers', { action: 'scene_image' }, { id, version_number: draft.version, scene_index })`. A worker increments a started counter, reports `progressText(started, total)`, writes the returned `image_url` into `draft.scenes[index].image_url` when the status is `ok` or `existing`, and returns `'stop'` for `disabled` and `limit_reached`. A rejected request counts as failed and does not stop the pool. There is no retry. It exports as `Studio.illustrateScenes` for `generator.js`.

Studio UI: a new button `ui.illustrate` ("Illustrate missing scenes") sits in `.studio-actions`. `refreshControls` shows it only when `draft.scene_images_enabled` is true and `missingSceneIndexes(session.scenes).length > 0`, and disables it, Render and Publish while `session.illustrating`. Its click handler runs `illustrateScenes` with `onProgress` writing into the status line, refreshes the preview, and ends with a message such as "2 of 6 scenes could not be illustrated. They will use the card layout." The note under the canvas adds "Illustrations cost no extra credits."

#### `public/js/generator.js` (edit)

`submitGeneration` keeps the loader open through both phases:

```js
window.showLoader('Generating your explainer...');
try {
  data = await Api.post('explainers', { action: 'generate' }, payload);
  // refresh balance, panel check as before
  if (data.draft.scene_images_enabled && Studio.missingSceneIndexes(data.draft.scenes).length > 0) {
    await Studio.illustrateScenes(data.draft, { onProgress: window.showLoader });
  }
} catch (e) { showError(...) } finally { window.hideLoader(); ... }
```

`showLoader(message)` already replaces the text on each call, so `loader.js` is not changed. An error thrown by `generate` still shows inline and hides the loader. An error inside the illustrating phase cannot happen because `illustrateScenes` swallows per-scene failures. After the loader closes, the Studio opens with the updated draft, exactly as before.

#### `public/css/styles.css` and `public/index.html`

CSS only needs a small rule for the new button row if the existing `.studio-actions .auth-btn` rules do not already style it. Every changed file bumps its `?v=` by 0.1 in `index.html`: `studio.js`, `generator.js`, and `styles.css` only when it changed.

### Thumbnails on cards (Requirement 16)

**Backend.** A pure helper in `generator_service.php`:

```php
/** First scene's image_url of a stored scenes_json string, or null. Never throws. */
function generator_thumbnail_url(?string $scenesJson): ?string;
```

It decodes the JSON, takes element 0, and returns its `image_url` only when it is a string matching `SCENE_IMAGE_URL_PATTERN`. It does not validate the whole list (a bad later scene must not hide a good first image) and treats invalid JSON as null.

Each list adds `v.scenes_json` to its existing prepared SELECT and maps it with the helper, then drops the raw JSON from the item so that responses stay small:

| List | Place | Change |
| --- | --- | --- |
| Catalog | `explainers_list` in `api/explainers.php` (the `SELECT` at about line 247) | select `v.scenes_json`, add `thumbnail_url` to each item |
| Detail | `explainers_detail` in `api/explainers.php` | select the returned version's `scenes_json`, add `thumbnail_url` (used as the Player poster) |
| Direct search | `search_direct` in `api/lib/search_service.php` (`SELECT` at about line 117) | same |
| Semantic search | `search_semantic` (`SELECT` at about line 256) | same |
| My Space | `generator_my_space` (`SELECT` at about line 749, already selects `v.scenes_json`) | add `thumbnail_url`, keep the existing fields |

All of them already read the latest version row, so no extra query is needed. `has_video` stays in the payload because other code (the Player) may use it, but cards no longer show it.

**Frontend, `public/js/cards.js`.** The `card-band` element becomes the thumbnail frame:

- With `thumbnail_url`: `<img class="card-thumb" src="Api.mediaUrl(thumbnail_url)" alt="" loading="lazy">`. The title is next to it, so `alt` is empty. `object-fit: cover` fills the 16:9 frame.
- Without it: one `<div class="card-thumb card-thumb--empty">` with a paper background and no text, identical for every lens.
- The `Video` / `Text only` marker and the `card-band--<lens>` modifier classes are removed. The lens badge stays. `lensClass` stays if the badge still uses it.
- If the `<img>` fires `error`, it is replaced by the neutral placeholder.

**Detail endpoint.** `explainers_detail` (GET `slug` or `id`, optional `version`) does not return scenes today, so it also adds `thumbnail_url` for the version it returns, using the same helper on that version's `scenes_json`. This makes the poster correct when the viewer switches version tabs.

**Frontend, `public/js/player.js`.** When the detail response has a `thumbnail_url`, the `<video>` gets `poster = Api.mediaUrl(d.thumbnail_url)`. Otherwise no poster is set.

**CSS, `public/css/styles.css`.** Remove the `.card-band--*` lens colour rules and the `.card-marker*` rules. Add `.card-thumb` (`display:block; width:100%; aspect-ratio:16/9; object-fit:cover; border-bottom:4px solid var(--ink)`) and `.card-thumb--empty` (paper background). Cache bust: `cards.js`, `player.js` and `styles.css` each get `?v=` + 0.1 in `public/index.html`, read from the current values first.

### Serving and `.htaccess` inside folders

Apache applies `public/uploads/.htaccess` to every subdirectory below it, so `uploads/scenes/<slug>/` inherits the image MIME types, the script handler removal and the double-extension deny rule. No extra `.htaccess` is created per folder. Because Apache must be allowed to read `.htaccess` (`AllowOverride` is already needed for the existing `uploads/video/` folder), no new host setting is required. A test creates a nested file name and asserts the rules that cover it (the rules have no path anchoring that would stop at one directory level). The PHP built-in dev server (`router.php`) serves static files from the nested folder without any `.htaccess`.

## Data Models

### Scene (stored in `scenes_json`, returned in the draft)

```json
{
  "start": 0.0, "duration": 5.0,
  "heading": "The kitchen", "text": "A leaf is a tiny solar-powered kitchen.",
  "items": ["Sunlight", "Water"], "theme": "lime",
  "image_prompt": "A giant green leaf shaped like a kitchen counter with tiny sun and water droplet chefs",
  "image_url": "uploads/scenes/how-photosynthesis-works/v1-scene-1.webp"
}
```

### Seed data image format (for the user's own seed)

Every seeded scene that has an illustration must use this `image_url` form inside `scenes_json`:

```text
uploads/scenes/<slug>/v<version>-scene-<n>.<png|jpg|webp>
uploads/scenes/<slug>/v<version>-scene-<n>-<8 lowercase hex>.<png|jpg|webp>   (suffix variant, optional)
```

- `<slug>` equals the `slug` column of the seeded explainer. Lowercase `a-z`, `0-9` and single hyphens, 1 to 120 characters.
- `<version>` is the `version_number` of the row that holds the `scenes_json` (1 to 999). `<n>` is the 1-based scene number (1 to 99).
- The file must exist at `public/uploads/scenes/<slug>/v<version>-scene-<n>.<ext>`. The files are not in Git (`.gitignore`), so the user copies them to the server with the seed import.
- The old flat form `uploads/scenes/<32 hex>.<ext>` is invalid and makes stored-mode validation reject the scene list.
- A seeded scene without `image_url` is valid. It reads as null, shows the card layout in the Studio, and the explainer's card shows the neutral placeholder when the first scene has no image.
- `image_prompt` is optional for seeded scenes. Without it, "Illustrate missing scenes" returns `no_prompt` for that scene.

Example: slug `how-photosynthesis-works`, version 1, scene 3 as PNG is `uploads/scenes/how-photosynthesis-works/v1-scene-3.png`, stored at `public/uploads/scenes/how-photosynthesis-works/v1-scene-3.png`.

`image_prompt` and `image_url` are strings or null in canonical form. Seeded and older scenes stored without these keys are valid and read as null.

### `scene_image` response

```json
{ "ok": true, "data": { "status": "ok", "image_url": "uploads/scenes/<slug>/v1-scene-3.png", "scene_index": 2, "reason": null } }
```

| `status` | `image_url` | Meaning |
| --- | --- | --- |
| `ok` | path | Image generated, stored in the explainer's folder and recorded. |
| `existing` | path | The scene already had an image (or a concurrent request stored one). No Gemini call, or our paid file stays unreferenced on disk. |
| `recovered` | path | A matching file already on disk was attached. No Gemini call, no counter taken (Change 3). |
| `disabled` | null | `SCENE_IMAGES_ENABLED` is false or no API key. No Gemini call. |
| `no_prompt` | null | Legacy or seeded scene without `image_prompt`. No Gemini call. |
| `limit_reached` | null | The Version_Image_Cap is used up. No Gemini call. |
| `unavailable` | null | Gemini failed, timed out, or storage failed. |
| `rate_limited` | null | Gemini answered 429. |
| `invalid_response` | null | Gemini returned no usable image (wrong type, mismatch, too big, not an image). |

HTTP errors: 400 invalid input, 401 no session, 404 not found or not allowed, 413 or 415 for a bad JSON request, 429 Member_Rate_Limit.

### Draft shape additions

`scene_images_enabled: bool`. Each entry of `scenes` may carry `image_prompt` and `image_url`.

### Files and tables

| Item | Value |
| --- | --- |
| Image file | `public/uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].(png|jpg|webp)`, at most `SCENE_IMAGE_MAX_BYTES` |
| New tables or columns | none |
| Counters | rows in `xit_ai_search_rate_limit`: `img:u:<userId>` (60 s) and `img:v:<explainerId>:<version>` (30 days) |
| Ledger and wallets | untouched |

### Config keys (`.env.example`)

```text
GEMINI_IMAGE_MODEL=gemini-3.1-flash-lite-image
SCENE_IMAGES_ENABLED=true
SCENE_IMAGE_MAX_BYTES=4194304
```

### Changes to `.kiro/steering/tech.md`

- In **Gemini API Usage and Cost Guardrails**, add: "Default scene illustrations to `gemini-3.1-flash-lite-image` (Nano Banana 2 Lite) through the standard `generateContent` endpoint with `responseModalities ["IMAGE"]` and a 16:9 aspect ratio. Do not use retired Imagen models. The model is configurable with `GEMINI_IMAGE_MODEL`, and `SCENE_IMAGES_ENABLED` (default true) switches illustrations off."
- Replace the line "Never trigger paid image/video generation inside loops..." with a version that keeps the rule and adds the exception: scene images are generated one per request through `api/explainers.php?action=scene_image`, only for a draft (or own explainer without a video) that the logged-in owner already paid the 20-credit cost for, with no extra credits and no ledger row, idempotently (a scene with an `image_url` makes no Gemini call), within a per-Member rate limit and a per-version cap of `scene_count + 2` calls, never in the generate request, and never retried automatically.
- In **30-Second Video Explainers**, add `image_prompt` and `image_url` to the scene description, and state that the canvas draws scene illustrations with Ken Burns motion, crossfades and a caption bar, falling back to the card layout for any scene without an image.
- In **Media Storage**, add `public/uploads/scenes/` for scene images, validated by magic bytes and served as static files.

## Change 3: Paid-image loss fix, diagnostics and recovery (Requirements 18 to 22)

### Problem

On Hostinger the first illustration run made 6 successful Gemini calls (HTTP 200 with images). The folder `public/uploads/scenes/<slug>/` existed but was empty, the PHP error log was empty and every `image_url` stayed null. The retry returned `limit_reached` because the cap `scene_count + 2 = 8` was used up. Reading `scene_image_run`: after `media_store_scene_image` succeeded, step 12 ran inside `catch (Throwable)` that returned `unavailable` without logging, and `finally` called `media_delete($path)` whenever `$keep` was false. So step 12 failed on every scene, and the paid file was deleted each time. Because nothing was logged, the cause is not visible.

### Root cause analysis (cause unknown, diagnosed by the new log)

| Candidate | Why it fits | How the new log shows it |
| --- | --- | --- |
| Stale PDO connection after the 10 to 20 s Gemini wait (`wait_timeout`, "MySQL server has gone away", error 2006 or 2013) | Leading hypothesis. The same `PDO` object was opened at request start and idle during the call. | `db_check` fails, or `db_write_attempt` shows `PDOException` with `2006`/`2013`. |
| Stored-mode re-validation of the fresh list fails (`generator_validate_scenes`) | The new `image_url` or an older scene fails a rule after `SELECT ... FOR UPDATE`. | `db_write_attempt` shows `InvalidArgumentException` or `ApiError` with its message. |
| JSON encoding failure (`JSON_THROW_ON_ERROR`) | Invalid UTF-8 in a stored scene text. | `JsonException` in the log. |
| A transaction already open from an earlier call (`beginTransaction` throws "already an active transaction") | `rate_limit_take` or another helper left a transaction open. | `PDOException` message "already an active transaction" before any SQL. |
| PDO error mode or `ATTR_EMULATE_PREPARES` differences on the host | Only if the host ignored `db()` options. | Different exception text; `db_write_attempt` shows it. |
| `scenes_json` column type or max packet size | Large JSON on a small `max_allowed_packet`. | `PDOException` 1153 or 2006. |

The fix does not depend on which one is true: the file is kept on every failure, the write is retried once on a fresh connection, and every step is logged, so the next run names the cause.

### Decisions

| Decision | Choice | Reason |
| --- | --- | --- |
| Paid file on failure | Never deleted. | The Gemini call is billed. A file on disk can be attached later at no cost (Recovery). |
| Lost race | Return `existing` with the winner's URL and keep our file, unreferenced. | The file is paid. It is small. Recovery or a Draft delete deals with it. The alternative (delete) breaks Requirement 18. |
| New connection | `db_connect_new()` in `api/lib/db.php`, extracted from `db()`. `db()` calls it once and caches the result. The service takes `?callable $pdoFactory`; the default is `db_connect_new`. | `db()` is a static singleton, so it cannot return a second connection. A factory parameter lets tests inject a PDO to the test database. |
| Connection check | `SELECT 1` before the write. | Cheap, and it detects a dead connection before the transaction starts. |
| Retry | The persist step runs at most twice, the second time only after a connection-class error, with a new connection and no Gemini call. | Bounded, never repeats a paid call. |
| Recovery | Before the rate limits. Looks at `uploads/scenes/<slug>/` for `v<version>-scene-<n>` files, newest by `mtime`, validated by name pattern and by sniffing. | Unsticks a draft with orphan files and spends nothing. |
| Cap reset | Documented manual SQL, no new code. | A stuck draft is rare, and the limit table already holds the row. |
| Log location | `<project root>/logs/log.txt`, outside `public/`, with a deny-all `.htaccess` and an empty `index.html`. | Never web-readable even if the project root becomes the document root. |
| Log failure | Always silenced. | A diagnostic must never break a request. |

### Components

**`api/lib/db.php`:**

```php
function db_connect_new(): PDO;   // opens a new connection with the options of db(); throws RuntimeException('Database connection failed') on failure
function db(): PDO;               // unchanged behaviour, now calls db_connect_new() once
```

**`api/lib/config.php`:**

```php
function config_app_log_enabled(?array $sources = null): bool;  // APP_LOG_ENABLED, same parser as SCENE_IMAGES_ENABLED, default true
function config_app_log_path(): string;                          // APP_LOG_PATH or <project root>/logs/log.txt
```

**`api/lib/app_log.php`** (new):

```php
const APP_LOG_MAX_BYTES = 1048576;
function app_log(string $channel, string $event, array $context = []): void;
function app_log_sanitize(array $context): array;    // pure, testable: redaction, truncation, byte sizes
function app_log_prepare_dir(string $dir): void;      // creates dir, .htaccess "Require all denied", index.html
```

`app_log` wraps everything in `try { ... } catch (Throwable) {}` and uses `@` on file calls. Steps: return when disabled; sanitize the context; encode one line with `JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR`; prepare the directory; when the file is larger than `APP_LOG_MAX_BYTES`, `rename` it to `log.1.txt` (overwriting; on Windows `unlink` first); `file_put_contents(..., FILE_APPEND | LOCK_EX)`. Line shape:

```json
{"ts":"2026-01-31T10:15:02+00:00","channel":"scene_image","event":"db_write_attempt","context":{"attempt":1,"error":"PDOException","code":"2006","message":"MySQL server has gone away"}}
```

Sanitizing rules (`app_log_sanitize`, recursive):

- A key whose lower-cased name contains `key`, `secret`, `token`, `password`, `cookie`, `session`, `authorization` or `email` gets the value `[redacted]`.
- A string value matching `AIza[0-9A-Za-z_\-]{20,}`, an email pattern, or a 26 to 128 character session-id-like token in a key named `sid` is replaced by `[redacted]` (the pattern replaces the match inside the string).
- A key named `prompt` is cut to 80 characters.
- A value that is a binary string (not valid UTF-8, or a key named `bytes`) is replaced by its size, `{"bytes_len": N}`.
- Strings are cut to 500 characters, arrays to 40 items and depth 4.

`.gitignore` gets `logs/*` and `!logs/.htaccess`. `logs/.htaccess` is committed with `Require all denied`. `scripts/make-bundle.php` and `deploy/bundle-manifest.json` include `logs/.htaccess` only (the log contents never ship).

**`api/lib/gemini_client.php`:** on a failed image call, `app_log('gemini', 'image_failed', ['status' => ..., 'http' => ..., 'body' => substr($body, 0, 300), 'ms' => ...])`. The key is only in the header, so the body and URL never contain it. The sanitizer removes anything that looks like a key.

**`api/lib/scene_image_service.php`:**

```php
const SCENE_IMAGE_STATUSES = ['ok','existing','recovered','disabled','unavailable','rate_limited','invalid_response','no_prompt','limit_reached'];
function scene_image_run(PDO $pdo, int $userId, array $body, ?callable $transport = null, ?string $webRoot = null, ?callable $pdoFactory = null): array;
// returns {status, image_url, scene_index, reason}
function scene_image_find_orphan(string $slug, int $version, int $sceneNumber, ?string $webRoot): ?string;   // newest valid file, relative path
function scene_image_is_connection_error(Throwable $e): bool;
function scene_image_persist(PDO $pdo, int $id, int $version, int $index, string $path): array;  // {status:'ok'|'existing', url}, throws on failure
function scene_image_reason(string $category, ?Throwable $e = null): string;   // "db_write_failed: PDOException SQLSTATE[HY000] 2006", <= 160 chars
```

Revised step order (replaces steps 4 to 12 of the Image service section; steps 1 to 3 are unchanged):

```mermaid
flowchart TD
  S3[3. stored scenes] --> S4{image_url set?}
  S4 -- yes --> EX[existing]
  S4 -- no --> REC{orphan file on disk?}
  REC -- yes --> RP[persist with locked write] --> RECD[recovered or existing]
  REC -- no --> S5{enabled and key?}
  S5 -- no --> DIS[disabled]
  S5 -- yes --> S6{image_prompt?}
  S6 -- no --> NP[no_prompt]
  S6 -- yes --> S7[user limit 12 per 60 s] --> S8[version cap] --> S9[Gemini call]
  S9 --> S10[validate] --> S11[store file] --> S11b[connection check SELECT 1]
  S11b -- fails --> NEWC[factory: new connection]
  S11b -- ok --> P1[persist attempt 1]
  NEWC --> P1
  P1 -- connection error --> NEWC2[factory: new connection] --> P2[persist attempt 2]
  P1 -- other error --> FAIL[unavailable + reason, file kept]
  P2 -- error --> FAIL
  P1 -- ok --> OK[ok or existing]
  P2 -- ok --> OK
```

Recovery sits after `existing` and `disabled` is evaluated after it, so an orphan can be attached even with images switched off (it costs nothing, same logic as the existing-first precedence). `no_prompt` is also evaluated after Recovery for the same reason. Recovery does not need a key. Recovery needs the slug, so the slug read (6b of the old numbering) moves before Recovery. A file is accepted only when its name matches `MEDIA_SCENE_URL_PATTERN` built as `uploads/scenes/<slug>/<name>`, its prefix is `v<version>-scene-<n>` for this request, and `media_sniff_image` of its first 16 bytes equals the extension of its name. The newest by `filemtime` wins. If the locked write fails during Recovery, the run falls through to the normal path (the file stays).

The persist step:

```php
function scene_image_persist(PDO $pdo, int $id, int $version, int $index, string $path): array
{
    $pdo->beginTransaction();
    try {
        // SELECT ... FOR UPDATE, decode (stored mode), existing? rollback and return ['existing', url]
        // set image_url, re-validate, UPDATE, commit; return ['ok', $path]
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) { $pdo->rollBack(); } } catch (Throwable $ignored) {}
        throw $e;
    }
}
```

The caller:

```php
$conn = $pdo;
try { $conn->query('SELECT 1')->closeCursor(); app_log(... 'db_check', ['ok'=>true]); }
catch (Throwable $e) { app_log(... 'db_check', ['ok'=>false, 'error'=>get_class($e), 'code'=>...]); $conn = $factory(); app_log(... 'db_reconnect', ...); }
for ($attempt = 1; $attempt <= 2; $attempt++) {
    try { $r = scene_image_persist($conn, ...); app_log(... 'db_write_attempt', ['attempt'=>$attempt,'commit'=>true]); return ...; }
    catch (Throwable $e) {
        app_log(... 'db_write_attempt', ['attempt'=>$attempt,'error'=>get_class($e),'code'=>..., 'message'=>$e->getMessage()]);
        if ($attempt === 1 && scene_image_is_connection_error($e) && $factory !== null) { $conn = $factory(); continue; }
        break;
    }
}
return $result('unavailable', null, 'db_write_failed: ' . class . ' ' . code);   // file kept
```

No `media_delete` exists in this function. A test greps the service source to confirm that the string `media_delete` is absent from it.

`scene_image_is_connection_error`: true for a `PDOException` whose `errorInfo[1]` is 2006, 2013 or 2055, or whose message contains `server has gone away` or `Lost connection` (case-insensitive), or whose SQLSTATE is `08S01`.

**Response `reason`.** `$result($status, $url, $reason)` adds `reason`. It is null for `ok`, `existing`, `recovered`. Reason categories: `disabled`, `no_prompt`, `limit_reached`, `gemini_<status>` (for example `gemini_unavailable http_503`), `invalid_image`, `store_failed`, `slug_invalid`, `scenes_invalid`, `db_write_failed: <class> <SQLSTATE or code>`. It never includes messages with paths or SQL, only the exception class, the SQLSTATE and the driver code. `api/explainers.php` returns the array as is.

**Frontend `public/js/studio.js`.** `illustrateScenes` is the one implementation used by `generator.js` and the Studio button. Prefix constant `LOG = '[xplain-it illustrate]'`. Per run: `console.groupCollapsed(LOG + ' run: ' + total + ' scenes (draft ' + id + ' v' + version + ')')`; per scene `console.info(LOG, 'request', {scene: i, start: scenes[i].start})` and on response `console.info(LOG, 'response', {scene: i, status, reason, image_url, ms})`; `console.warn(LOG, ...)` when the status is not `ok`, `existing` or `recovered` or the request rejected (message of the `ApiError`, status code); at the end `console.table(rows)` and `console.groupEnd()`. `recovered` joins `ok` and `existing` as a success that writes `image_url` into the scene. The prompt is never logged on the client. Cache bust: `studio.js` `?v=` + 0.1 in `public/index.html`, read the current value first.

**Docs.** `README.md` and `DEPLOY.md` get a "Scene image troubleshooting" section: where `logs/log.txt` is, how to read it in the Hostinger file manager, the `APP_LOG_*` keys, the `recovered` status, and the reset statement:

```sql
DELETE FROM xit_ai_search_rate_limit WHERE subject_key = 'img:v:<explainer id>:<version>';
```

**Steering.** `.kiro/steering/tech.md` gets one more bullet under the scene illustration guardrails: "A paid image is never deleted after Gemini returns it; failures are logged to the server log file (`logs/log.txt`), never with secrets."

### Testing for Change 3

| Test | File | Group |
| --- | --- | --- |
| A persist failure after storing keeps the file and logs the exception class and message (Property 22) | `tests/SceneImageKeepFileTest.php` | db |
| A dead connection triggers the factory and the write succeeds with one transport call (Property 23, example) | `tests/SceneImageReconnectTest.php` | db |
| A connection-class error on attempt 1 retries once on a new connection, other errors do not (example) | same file | db |
| Recovery attaches an existing file with zero transport calls and zero rate-limit increments (Property 24) | `tests/SceneImageRecoveryTest.php` | db |
| `app_log` never writes secrets and truncates prompts (Property 25) | `tests/AppLogTest.php` | none |
| `app_log` respects the size cap and never throws on an unwritable path (Property 26) | `tests/AppLogTest.php` | none |
| `logs/.htaccess` denies access; bundle includes it and nothing else of `logs/` | `tests/DeploymentBundleTest.php` | none |
| Source of `scene_image_service.php` contains no `media_delete` | `tests/SceneImageKeepFileTest.php` | none |
| Config accessors for the log | `tests/ConfigAppLogTest.php` | none |

Fake transport and a failing PDO: the tests wrap a real test-database PDO in a small subclass or use the `$pdoFactory` to hand the service a PDO whose first `beginTransaction` throws `PDOException` with code 2006 (a `PDO` subclass that overrides `beginTransaction` and `query`), then returns the real connection from the factory.
## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

**Reflection on redundancy before writing the list.** The prework found these overlaps and resolved them:

- Requirements 2.6 (generated mode needs a valid `image_prompt`), 3.3 (stored mode checks a non-null prompt) and 3.5 are one input space, so they became Property 1 with the mode as a generated parameter.
- Requirements 2.8 and the `image_url` half of 3.5 became Property 2. The stored-mode `image_url` pattern (3.4) stays separate as Property 3 because it has a different input space (path strings).
- Requirements 3.1, 3.2, 3.6 and 3.8 became Property 4 (legacy scenes). Requirement 3.7 became Property 5.
- Requirements 7.3, 7.4 and 7.6 became Property 11 (concurrent persistence). A single-request check that only `image_url` changes is the one-element case of the same property.
- Requirements 11.1 and 11.4 became Property 16. Requirements 11.2, 11.3 and 11.5 became Property 17, because the mode, bounds and easing all describe the same transform function.
- Existing spec 02b Properties 1 to 5 stay and are updated for the new canonical form. They are not repeated here.

### Property 1: Image prompt acceptance

For any scene list that is otherwise valid, any validation mode, and any `image_prompt` value, `generator_validate_scenes` in `generated` mode accepts the list if and only if every scene's `image_prompt` is a string of 1 to 300 characters after trimming with no HTML tag and no control character (newlines included, so the text is single-line), and in `stored` mode accepts the list if and only if every scene's `image_prompt` is absent, null, or such a string.

**Validates: Requirements 2.6, 2.7, 3.3, 3.5**

### Property 2: Model-supplied image URLs never survive

For any valid scene list in which each scene carries an arbitrary `image_url` value (a string, a path-like string, null, a number, or a nested array), `generator_validate_scenes` in `generated` mode returns every scene with `image_url` equal to null.

**Validates: Requirements 2.8, 3.5**

### Property 3: Stored image URL pattern

For any string used as a scene's `image_url`, `generator_validate_scenes` in `stored` mode accepts the scene if and only if the string matches the new-shape pattern `uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].(png|jpg|webp)` exactly (slug of 1 to 120 characters made of lowercase letters, digits and single hyphens, version 1 to 999, scene number 1 to 99), so the old flat `<32 hex>` shape, uppercase letters, a leading, trailing or doubled hyphen in the slug, an over-long slug, zero or leading-zero numbers, a suffix that is not 8 lowercase hex characters, nested folders, traversal, backslashes, absolute paths, other extensions, query strings and a trailing newline are all rejected.

**Validates: Requirements 3.4**

### Property 4: Legacy scenes stay valid with null image fields

For any valid scene list, removing `image_prompt` and `image_url` from any subset of its scenes still validates in `stored` mode, and every returned scene has exactly the keys `start`, `duration`, `heading`, `text`, `items`, `theme`, `image_prompt`, `image_url`, with the removed values returned as null and every other field equal to the unmodified result.

**Validates: Requirements 3.1, 3.2, 3.6, 3.8**

### Property 5: Scene canonicalization is idempotent and round-trips through JSON

For any scene list accepted in either mode, validating the canonical output in `stored` mode returns an equal value, and encoding the canonical list to JSON, decoding it and validating it in `stored` mode returns an equal value.

**Validates: Requirements 3.7**

### Property 6: Image type sniffing

For any byte string, `media_sniff_image` returns `png` if and only if it starts with `89 50 4E 47 0D 0A 1A 0A`, `jpg` if and only if it starts with `FF D8 FF`, `webp` if and only if it has `RIFF` at offset 0 and `WEBP` at offset 8, and null otherwise, whatever bytes follow the signature.

**Validates: Requirements 6.1**

### Property 7: Image validation and stored file names

For any byte string, any declared MIME string and any size limit, `media_validate_scene_image` accepts if and only if the declared MIME is `image/png`, `image/jpeg` or `image/webp`, the sniffed type has the same extension, and the length is greater than 0 and at most the limit; and for any accepted image, the path returned by `media_store_scene_image` for a valid slug, version and scene number matches the new-shape pattern, lies inside `uploads/scenes/<slug>/`, uses the sniffed extension whatever the declared MIME string contained, is the plain `v<version>-scene-<n>.<ext>` when that file does not exist, and carries an 8-hex suffix and differs from every existing file name when it does.

**Validates: Requirements 6.2, 6.3**

### Property 8: Media deletion touches only the three safe path shapes

For any string, `media_delete` removes a file if and only if the string matches exactly one of `uploads/narration/<name>.wav`, `uploads/video/<32 hex>.(mp4|webm)` or the new scene shape `uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].(png|jpg|webp)`, and for every other string, including the old flat `uploads/scenes/<32 hex>.<ext>` shape, near misses, traversal, absolute paths, backslashes, NUL bytes and a trailing newline, no file on disk changes (no file is removed and no directory is removed).

**Validates: Requirements 6.7**

### Property 9: Image response parsing round trip

For any non-empty byte string and any MIME string, wrapping the bytes as base64 `inlineData` (or `inline_data`) in a Gemini-shaped response and parsing it with `gemini_generate_image` returns the same bytes and MIME; and for any response with no image part, invalid base64, or empty data, the result has status `invalid_response` and no bytes.

**Validates: Requirements 5.6**

### Property 10: An existing image URL means no Gemini call and no change

For any scene list in which some scenes already have a valid `image_url`, requesting any of those scenes through `scene_image_run` returns status `existing` and that scene's URL, makes zero transport calls, and leaves `scenes_json`, the rate-limit rows and the filesystem unchanged.

**Validates: Requirements 8.1, 8.5**

### Property 11: Concurrent persistence loses no image and changes only image URLs

For any scene list and any non-empty set of scene indexes with an `image_prompt`, running `scene_image_run` for those indexes in parallel processes with a fake transport that returns a valid image ends with every requested scene holding an `image_url` that points to an existing file, every non-requested scene unchanged, and every other field of every scene equal to its value before the run; and when several parallel requests target the same index, every response carries the one stored URL, that file exists, and no stored file is deleted (a loser's file may remain unreferenced).

**Validates: Requirements 7.3, 7.4, 7.6**

### Property 12: The per-version cap bounds Gemini calls

For any scene count from 4 to 8 and any sequence of valid `scene_index` requests against one version using a transport that always fails, the number of transport calls never exceeds `scene_count + 2`, and every request after the cap returns `limit_reached` or `existing` with no further call.

**Validates: Requirements 8.4, 8.5**

### Property 13: Scene image requests never touch credits

For any scene list, any scene index and any outcome of the fake transport (valid image, each failure kind, invalid image bytes), and for the outcomes `existing`, `disabled`, `no_prompt` and `limit_reached`, every wallet balance and every Credit_Ledger row is identical before and after `scene_image_run`.

**Validates: Requirements 4.8, 8.6**

### Property 14: Invalid scene image input is rejected before any work

For any request body in which `id`, `version_number` or `scene_index` is missing, not an integer, or below its minimum, the endpoint responds with HTTP 400 and the fake transport records zero calls.

**Validates: Requirements 4.4**

### Property 15: The images-enabled flag parser

For any string value of `SCENE_IMAGES_ENABLED` (including padding spaces and mixed case), `config_scene_images_enabled` returns false if and only if the trimmed, lower-cased value is `false`, `0`, `off` or `no`, and returns true for an unset or blank value and for every other value.

**Validates: Requirements 1.2, 1.3**

### Property 16: Cover-fit stays inside the image and fills the canvas

For any image size, any destination size, any zoom from 1.0 to 1.15 and any pan values from -1 to 1, `coverRect` returns a source rectangle that lies entirely inside the image (`0 <= sx`, `0 <= sy`, `sx + sw <= imgW`, `sy + sh <= imgH`) and has the same aspect ratio as the destination, so drawing it into the whole destination leaves no empty edge.

**Validates: Requirements 11.1, 11.4**

### Property 17: Ken Burns motion is determined by index, bounded and smooth

For any scene index and any progress from 0 to 1, `kenBurnsMode` equals `zoom_in`, `zoom_out` or `pan` according to `index mod 3`; `kenBurnsTransform` returns a zoom from 1.0 to 1.15 and pan values from -1 to 1; `easeInOut` is 0 at 0, 1 at 1, never decreasing, and has zero slope at both ends; and over increasing progress the zoom and pan values change monotonically within a mode and match the documented start and end values, so no frame jumps.

**Validates: Requirements 11.2, 11.3, 11.5**

### Property 18: Crossfade alpha stays in range and rises

For any scene duration and any scene-local time, `fadeSeconds` is greater than 0 and at most 0.45, `crossfadeAlpha` is within 0 to 1, never decreases as the local time increases, is 0 at local time 0, and is 1 from the fade length onward.

**Validates: Requirements 11.6**

### Property 19: The illustration pool never exceeds its limit and runs each scene once

For any item count and any limit of at least 1, `runPool` never has more than `limit` workers active at the same time, calls the worker exactly once for each item it starts, never calls the worker twice for the same item, and starts no further item after a worker returns `stop`.

**Validates: Requirements 8.8, 9.3, 9.6**

### Property 20: Thumbnail URL derivation

For any `scenes_json` value (valid scenes with or without `image_url`, scenes whose first `image_url` is invalid or in the old flat shape, malformed JSON, an empty list, null), the helper `generator_thumbnail_url` returns the first scene's `image_url` if and only if that scene exists and its `image_url` matches the new-shape pattern, and null in every other case, and it never throws.

**Validates: Requirements 16.2, 16.3**

### Property 21: Draft deletion removes only the validated folder and only when empty

For any explainer slug and any set of files present in `uploads/scenes/<slug>/` and in sibling folders, deleting the draft removes the files referenced by its validated `image_url` values, removes `uploads/scenes/<slug>/` if and only if no file remains in it, and leaves every file in every other folder untouched; and for any slug that does not match the slug pattern, `media_remove_scene_folder` changes nothing.

**Validates: Requirements 6.8, 15.8**

### Property 22: A paid image survives any persist failure

For any scene, any exception thrown at any point of the persist step (connection error, validation error, JSON error, commit error), and any number of failed attempts, `scene_image_run` returns `unavailable` with a non-empty `reason`, the stored file still exists on disk, `scenes_json` is unchanged, and the log file contains a `db_write_attempt` line with the exception class.

**Validates: Requirements 18.1, 18.3, 20.9, 21.1**

### Property 23: A dead connection is replaced and the write succeeds

For any scene, when the connection check or the first persist attempt fails with a connection-class error and the Pdo_Factory returns a healthy connection, `scene_image_run` returns `ok` with the image URL set in `scenes_json`, the factory is called once, and the transport is called exactly once.

**Validates: Requirements 19.2, 19.3, 19.4**

### Property 24: Recovery attaches an existing file for free

For any scene without `image_url` and any set of files in its Scene_Folder of which some match `v<version>-scene-<n>(-<8 hex>)?.<ext>` with valid image bytes, `scene_image_run` returns `recovered` with the newest valid matching file, makes zero transport calls, and leaves every `xit_ai_search_rate_limit` row unchanged; files with a wrong name, a wrong scene number, or bytes that do not sniff to the extension are never attached.

**Validates: Requirements 19.5, 19.6, 8.4**

### Property 25: The log never contains secrets

For any context built from random keys and values that embed a fake API key, a fake email address, a session id in a `session`-named key and a raw byte string, the line written by `app_log` contains none of them, keeps `prompt` values to at most 80 characters, and is one valid JSON object.

**Validates: Requirements 20.1, 20.7**

### Property 26: The log respects its size cap and never throws

For any sequence of `app_log` calls, the active log file never exceeds `APP_LOG_MAX_BYTES` plus one line after rotation, `log.1.txt` holds the previous content, and for an unwritable or invalid path `app_log` returns without raising an error or printing output.

**Validates: Requirements 20.6, 20.8**
## Error Handling

- **Envelope and logging.** Every response uses the existing Envelope. `ApiError` keeps its HTTP status. Any other `Throwable` is logged by class only and answered with a generic 500. Image failures log the operation name and a category (`timeout`, `http_503`, `invalid_envelope`, `invalid_image`), never the key and never the prompt, because the image call passes the literal `scene image` as the log label.
- **Caller errors.** 401 without a session. 400 for a missing, non-integer or too small `id`, `version_number` or `scene_index`. 404, with one message ("Explainer not found"), for a missing or foreign Explainer, a published Explainer that already has a video, an Explainer without scenes, a stale `version_number`, and an out-of-range `scene_index`. 413 and 415 come from the shared JSON body checks. 429 for the Member_Rate_Limit.
- **Image failures (HTTP 200).** `unavailable` for transport, timeout, 5xx or a storage failure, `rate_limited` for Gemini 429, `invalid_response` for a response without a usable image (no image part, bad base64, wrong or mismatched type, over the byte cap, empty). The Draft, `scenes_json`, rate counters beyond the taken hit, and wallets are unchanged.
- **Storage failure after the Gemini call.** `media_store_scene_image` removes only its own temp file. Once a file is stored, the Image_Service never deletes it (Change 3). An unreferenced file stays in the Scene_Folder and is attached later by Recovery.
- **Lost race.** If the locked read finds the Scene already illustrated, the transaction rolls back, the new file is kept on disk, and the response is `existing` with the winner's URL. The Gemini call was already made and is already counted, which is the accepted price of not holding a lock during the call.
- **Corrupt stored scenes.** When `scenes_json` fails stored-mode validation, the action returns `unavailable` and writes nothing.
- **Frontend.** A failed request, a non-`ok` status or a rejected promise leaves that scene as a card scene. `disabled` and `limit_reached` stop the remaining requests. Nothing is retried. The loader is always hidden in a `finally` block. An image that fails to load, decode or times out after 8 seconds is treated as missing and the scene draws as a card. If every image fails the video is identical to a spec 02b video except for the crossfade.
- **Tainted canvas.** Images are same-origin, so `captureStream` keeps working. If a deployment ever served `uploads/` from another origin, the draw would still succeed but the capture would stall. The final checklist task verifies a real recording.

## Testing Strategy

**Approach.** The change has pure logic (scene validation, sniffing, naming, path safety, config parsing, canvas math, the request pool), database behaviour (idempotence, concurrency, caps, no ledger effect) and UI. Property-based testing fits the first two groups. UI drawing, loader behaviour and the Studio buttons are verified by a manual checklist, because no JS or visual test framework exists in the repo and none is added.

**Libraries.** PHP properties use Eris with PHPUnit (already in `composer.json`), each running at least 100 iterations (the database and concurrency properties run fewer, at least 20 iterations for the concurrency property, because each iteration starts processes). JS properties use a plain Node script that loops at least 100 times over a small seeded random generator (a simple LCG), because the repo has no JS test dependency and the pure helpers are small. No property-based framework is written from scratch for PHP.

**Tagging.** Every property test carries a comment `Feature: 02c-illustrated-scene-video, Property N: <text>`.

| Property | File |
| --- | --- |
| 1, 2, 3, 4, 5 | `tests/SceneImageFieldsTest.php` (pure) |
| 6, 7 | `tests/MediaSceneImageTest.php` |
| 8 | `tests/MediaDeleteSafetyTest.php` (extend the existing 02b Property 12 test with the scenes shape) |
| 9 | `tests/GeminiImageClientTest.php` |
| 10, 13, 14 | `tests/SceneImageServiceTest.php` (`#[Group('db')]`) |
| 11 | `tests/SceneImageConcurrencyTest.php` and `tests/SceneImageConcurrencyWorker.php` (`#[Group('db')]`, same worker pattern as `CreditConcurrencyTest`) |
| 12 | `tests/SceneImageCapTest.php` (`#[Group('db')]`) |
| 15 | `tests/ConfigSceneImagesTest.php` |
| 20 | `tests/ThumbnailUrlTest.php` (pure helper) plus DB examples for the three lists |
| 21 | `tests/MediaSceneFolderTest.php` |
| 16, 17, 18, 19 | `tests/js/studio-helpers.check.js` (throwaway Node script, run with `node tests/js/studio-helpers.check.js`) |

**Updated existing tests.** `tests/SceneStructureTest.php`, `tests/SceneTimingTest.php`, `tests/SceneCanonicalTest.php` and `tests/SceneJsonRoundTripTest.php` (spec 02b Properties 1 to 5) expect the eight-key canonical scene. Their generators keep producing scenes without image fields, which exercises the legacy path. The seeded-scenes test continues to validate in stored mode. The explainer prompt and schema tests gain checks for `image_prompt`. Generation tests that build a model response add an `image_prompt` to each scene.

**Unit and integration tests (examples and edge cases).**

- Config: defaults, trimming, clamp bounds for the three accessors.
- `gemini_generate_image`: URL names the configured image model and `:generateContent`; body has `responseModalities ["IMAGE"]` and `aspectRatio "16:9"`; the key appears only in the header; only the style text and the prompt are sent; timeout and size cap values; missing key gives `skipped` with zero calls; no `imagen` or `:predict` string in `api/lib/`.
- `scene_image_run` and the endpoint: 401, 404 matrix (foreign, missing, published with video, no scenes, stale version, bad index), success shape, each failure status leaving the row unchanged, `disabled`, `no_prompt`, the 12 per 60 seconds Member limit giving 429, counters unchanged for `existing`, `disabled`, `no_prompt` and 404, logs contain neither the key nor the prompt, the row lock is not held during the transport call.
- Draft deletion removes referenced scene images and leaves a foreign file. Publishing keeps them.
- `.htaccess` contains the three image types and still denies script names and double extensions. `public/` contains no Gemini URL, no key and no style text. No migration file `002_*` exists.
- `generator_load_owned` reports `scene_images_enabled` correctly for each flag and key combination. `generator_generate` makes zero image transport calls and stores `image_prompt` with a null `image_url`.

**Manual verification** is the final task: loader progress text, two-at-a-time requests in the network panel, card fallback, Ken Burns alternation, crossfade, caption bar, progress bar, recording with narration, upload, publish, and the `disabled` path.

**Why the properties of the image action use a fake transport.** Gemini image calls cost money and are slow. Every test injects a transport closure that returns canned base64 images or failures, so no live call is made.

## Assumptions and Open Questions

1. **The model name `gemini-3.1-flash-lite-image` and the `imageConfig.aspectRatio` field** are taken from the product request. If the live API rejects either, only `GEMINI_IMAGE_MODEL` needs to change. The manual checklist includes one live call.
2. **The 30-day version-cap window** resets a version's allowance after 30 days. This is accepted because the owner and the paid draft are still required. A permanent counter would need a schema change, which this spec avoids.
3. **Orphaned files** after a process crash between file rename and database write are not cleaned automatically.
4. **Published explainers without a video** can still receive images (they may be rendered later). Published explainers that already have a video cannot, which matches the `upload_video` rule.
5. **Image dimensions** are not read or checked, only type, signature and byte size. The canvas cover-fit handles any aspect ratio. A model that ignores `16:9` still renders correctly, with cropping.
6. **Reduced motion** does not switch off Ken Burns motion in the recorded file (see the decisions table).
