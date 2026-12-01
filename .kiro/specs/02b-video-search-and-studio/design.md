# Design Document

## Overview

Spec 02b changes four areas of the Spec 01/02 stack (PHP 8 + PDO + MySQL, plain JavaScript frontend). The design keeps the existing split: thin endpoints in `api/`, logic in `api/lib/`, DOM-only frontend modules that call `api/*.php`. No new endpoint file is added.

| Area | Change |
| --- | --- |
| Database | One idempotent migration, additive edits to `schema.sql`, and a rebuilt `seed.sql` that creates Vats and gives him 9 rich explainers. |
| Search | Remove the Gemini catalog matcher. SQL search runs first. A stored-embedding cosine ranking runs only when SQL returns nothing. |
| Generator | One structured Gemini call returns text, script and scenes. TTS makes the voiceover. The browser renders and records the video and uploads it. Publishing needs the video. |
| UI | 3-column paged grid, a 16:9 player modal, a Studio modal, and My Space with three tabs. |

### Key design decisions

| Decision | Choice | Alternatives considered | Reason |
| --- | --- | --- | --- |
| Where the voiceover WAV lives | New nullable column `xit_explainer_versions.narration_path`. `media_path` holds only the video. | Reuse `media_path` for the WAV until the video replaces it. | `tech.md` says `media_path` is the uploaded video. A separate column lets a Draft keep its voiceover for a re-render without ambiguity. It is one extra nullable column. |
| Upload transport | Raw request body, `Content-Type: video/mp4` or `video/webm`, draft id in the query string. | `multipart/form-data` with `$_FILES`. | The body can be read from `php://input` with a hard cap and no dependence on `upload_max_filesize`. The existing JSON-only POST path is untouched. |
| Embedding size | `outputDimensionality` 768, configurable. | Default 3072. | A 768-value vector is about 7 KB as JSON, so ranking 500 rows in PHP stays cheap. The Gemini docs allow 768 to 3072. Smaller vectors are not unit-length, so cosine similarity normalizes. |
| Embedding fallback trigger | Zero direct matches before the lens filter. | Also fall back when a lens filter empties the list. | A lens filter never triggers a new embedding call or a generation offer (Spec 02 Requirement 3.8). |
| `ai_status` | Kept in the response with the same vocabulary (`skipped`, `ok`, `rate_limited`, `unavailable`, `invalid_response`). It now describes the embedding step. `skipped` also means "SQL found matches". | Remove the field. | Existing clients and tests keep working, and the frontend still ignores it. |
| Publish requires a video | Yes, when the version has scenes. A Spec 02 legacy Draft (no scenes) can publish without video. | Allow text-only publishing. | `product.md` says every version has both. A rule that depends on `scenes_json` avoids stranding old drafts. |
| Timeline vs audio length | The browser scales the scene timeline to the audio length (factor 0.6 to 1.6). | Fixed timeline. | TTS speed varies. Scaling keeps the last scene ending with the voice. |
| Draft delete and credits | No refund and no ledger row. | Refund. | Stated in the requirements: credits were spent on generation. |
| JS tests | No JS test runner is added. Scene timing, MIME choice and canvas drawing are kept in small pure functions and checked by a manual checklist. | Add a JS test framework. | `composer.json` only has PHPUnit and Eris. A JS toolchain is out of scope. |

### Research notes

- `gemini-embedding-001` supports `outputDimensionality` from 768 to 3072 and task types such as `RETRIEVAL_QUERY` and `RETRIEVAL_DOCUMENT` ([Gemini embeddings API](https://ai.google.dev/api/embeddings)). Its default is 3072, so pinning 768 keeps all stored vectors in one space ([example migration note](https://github.com/rohitg00/agentmemory/pull/246)). Content was rephrased for compliance with licensing restrictions.
- `MediaRecorder` works in Chrome, Edge, Firefox and Safari 14.1+, but `video/mp4` support varies, so `isTypeSupported()` must be checked ([MDN](https://developer.mozilla.org/en-US/docs/Web/API/MediaRecorder/MediaRecorder), [WebKit](https://webkit.org/blog/11353/mediarecorder-api/)).
- Canvas recording stalls when the tab is in the background, so the Studio pauses the recorder, audio, and clock while the page is hidden and resumes when it is visible again ([write-up](https://dev.to/hao_yin_58711e69baab27ad7/rendering-a-photo-and-music-video-in-the-browser-with-canvas-and-mediarecorder-4ce4)).

## Architecture

```mermaid
flowchart LR
  subgraph Browser
    SJ[search.js + cards.js] --> PJ[player.js + modal.js]
    GJ[generator.js] --> ST[studio.js]
    MS[myspace.js] --> ST
    MS --> PJ
    ST -->|raw video body| API
    SJ --> API
    GJ --> API
    MS --> API
  end
  subgraph PHP[Hostinger PHP]
    API[api/search.php, api/explainers.php]
    API --> SS[search_service.php]
    API --> GS[generator_service.php]
    GS --> MD[media.php]
    SS --> ES[embedding_service.php]
    GS --> ES
    GS --> GC[gemini_client.php]
    ES --> GC
    GS --> CS[credit_service.php]
  end
  GC -->|text, TTS, embed| GEM[(Gemini API)]
  API --> DB[(MySQL xit_*)]
  MD --> FS[(public/uploads/video, narration)]
```

### Search flow

```mermaid
sequenceDiagram
  participant B as Browser
  participant S as search.php
  participant SS as search_service
  participant ES as embedding_service
  participant G as Gemini
  B->>S: GET q, lens?
  S->>SS: search_run
  SS->>SS: search_direct (SQL, unfiltered)
  alt direct has rows
    SS-->>S: direct results, ai_status skipped
  else zero rows
    SS->>ES: any stored embeddings?
    alt none
      SS-->>S: empty, skipped
    else some
      SS->>SS: rate_limit_take (10 per 60 s)
      alt limited
        SS-->>S: empty, rate_limited
      else allowed
        SS->>G: embed query (RETRIEVAL_QUERY)
        alt failure
          SS-->>S: empty, unavailable or invalid_response
        else vector
          SS->>ES: rank by cosine, threshold, cap 20
          SS-->>S: semantic results, ok
        end
      end
    end
  end
  SS->>SS: lens filter after, totals from unfiltered list
```

### Generate, render, publish flow

```mermaid
sequenceDiagram
  participant U as Member
  participant F as generator.js / studio.js
  participant E as explainers.php
  participant G as Gemini
  U->>F: Generate (topic, lens, request_id)
  F->>E: POST generate (showLoader)
  E->>G: one structured JSON call
  G-->>E: title, summary, body, tags, video_script, scenes
  E->>E: validate and canonicalize scenes
  E->>G: TTS of video_script (best effort)
  E->>E: transaction: draft, version, tags, 20-credit debit
  E-->>F: draft + balance (hideLoader)
  F->>F: Studio opens
  U->>F: Render video
  F->>F: draw scenes + play WAV + MediaRecorder
  F->>E: POST upload_video (raw body)
  E->>E: owner, type, signature, size, server name
  E-->>F: updated draft (media_path)
  U->>F: Publish
  F->>E: POST publish
  E->>E: status, delete WAV, then embed (non-blocking)
```

### Studio state machine

```mermaid
stateDiagram-v2
  [*] --> Unsupported: no MediaRecorder or captureStream
  [*] --> Ready
  Ready --> Rendering: Render video
  Rendering --> Ready: Cancel
  Rendering --> Uploading: recorder stopped, Blob non-empty
  Uploading --> UploadFailed: request error
  UploadFailed --> Uploading: Retry upload
  UploadFailed --> Ready: Render again
  Uploading --> Saved: media_path returned
  Saved --> Rendering: Render again
  Saved --> Published: Publish
  Published --> [*]
```

## Components and Interfaces

### Database files

#### `sql/migrations/001_video_search_and_studio.sql` (new)

One block per column, run with `information_schema` plus a prepared statement, with no `DELIMITER`, procedure, or `USE`:

```sql
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainers` ADD COLUMN `embedding_json` JSON NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainers' AND COLUMN_NAME = 'embedding_json');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
```

The same block is repeated for `video_script` (TEXT), `scenes_json` (JSON) and `narration_path` (VARCHAR(255)) on `xit_explainer_versions`. A final statement moves Spec 02 narration paths:

```sql
UPDATE `xit_explainer_versions`
SET `narration_path` = `media_path`, `media_path` = NULL
WHERE `media_path` LIKE 'uploads/narration/%' AND `narration_path` IS NULL;
```

The `UPDATE` is repeatable because the second run matches no row. The same statements work on MySQL 8 and on MariaDB (`JSON` is an alias there).

#### `sql/schema.sql` (edit)

The four columns are added inside the existing `CREATE TABLE IF NOT EXISTS` statements, so a fresh install matches a migrated database. The header comment changes from "no users, wallets or ledger rows are seeded" to "the seed creates the Vats demo member".

#### `sql/seed.sql` (rewrite)

Statement order, each idempotent:

1. `INSERT IGNORE INTO xit_users` for Vats, with the precomputed bcrypt hash. Unique keys on `email`, `username`, `display_name` make a re-run a no-op.
2. `INSERT IGNORE INTO xit_wallets (user_id, balance)` selecting the Vats id with balance 100. `INSERT IGNORE` keeps a later balance untouched.
3. `INSERT IGNORE INTO xit_credit_ledger` with `welcome_grant`, `amount` 100, `resulting_balance` 100, `reference_type` `user`, `reference_id` the Vats id, `idempotency_key` `welcome_grant`. The unique key `(user_id, idempotency_key)` stops a second row.
4. `INSERT IGNORE INTO xit_explainers` for the 9 slugs with `creator_user_id` selected from Vats.
5. `UPDATE xit_explainers ... SET creator_user_id = <Vats> WHERE slug IN (...) AND creator_user_id IS NULL` repairs existing installs.
6. `INSERT ... ON DUPLICATE KEY UPDATE` into `xit_explainer_versions` for version 1 of each slug, refreshing `summary`, `body`, `video_script` and `scenes_json` (the `VALUES()` form, which MySQL 8 and MariaDB both accept).
7. `INSERT IGNORE INTO xit_explainer_tags` as before.

All literal-built derived tables that join a real table carry `COLLATE utf8mb4_unicode_ci`. The seed contains no plain password, not even in comments. The hash is produced once with `php -r "echo password_hash('<demo password>', PASSWORD_DEFAULT);"` during implementation. Seeded text follows these budgets: summary 20 to 300 characters, body 600 to 1800, `video_script` 150 to 700, 5 to 6 scenes summing to 30.0 seconds. The file must stay below 2 MB (estimated 30 KB).

### Backend (`api/lib/`)

#### `config.php` (edit)

```php
function config_gemini_embedding_model(): string;          // GEMINI_EMBEDDING_MODEL, default 'gemini-embedding-001'
function config_embedding_dimensions(): int;                // GEMINI_EMBEDDING_DIMENSIONS, default 768, clamp 128..3072
function config_search_similarity_threshold(): float;       // SEARCH_SIMILARITY_THRESHOLD, default 0.60, clamp 0..1
function config_media_max_video_bytes(): int;               // MEDIA_MAX_VIDEO_BYTES, default 15728640, clamp 1 MB..64 MB
```

#### `gemini_client.php` (edit)

- Remove `gemini_search_match`, `gemini_filter_items`, `gemini_result`, `gemini_log_failure`, and the constants only they use. Delete `gemini_search_prompt.php` and `gemini_search_schema.php`.
- Add `gemini_embed_text(string $text, string $taskType, ?callable $transport = null): array{ok:bool, vector:?array, status:string}`. It POSTs to `models/<model>:embedContent` with `content.parts[0].text`, `taskType`, `outputDimensionality`, the key only in the `x-goog-api-key` header, one attempt, 8 s timeout, 64 KB response cap. It reuses `gemini_http_post` and returns the same status vocabulary as the existing helpers. The vector is returned unvalidated; `embedding_validate_vector` checks it.
- `gemini_generate_explainer` keeps its signature and now sends the new schema and prompt.
- `gemini_synthesize_speech` keeps its signature. The generator passes `video_script`.

#### `gemini_explainer_schema.php` and `gemini_explainer_prompt.php` (edit)

The schema becomes an object with `title`, `summary`, `body`, `tags[]`, `video_script`, and `scenes[]` where each scene is `{start, duration, heading, text, items[], theme}` (theme as an `enum` of the 4 values, `maxLength` and `maxItems` set from the same constants the validator uses). The prompt text states: write plain text only, `body` is a readable 150 to 250 word explanation, `video_script` is about 75 spoken words for 30 seconds, scenes are 5 to 6 with durations summing to 30 seconds, `heading` is a short label, `text` is one on-screen sentence, `items` are optional short bullets. The topic stays in the `<<<USER_TOPIC ... USER_TOPIC>>>` data block.

#### `generator_service.php` (edit)

New and changed functions:

```php
const GENERATION_BODY_MIN = 300; const GENERATION_BODY_MAX = 1800;
const GENERATION_VSCRIPT_MIN = 150; const GENERATION_VSCRIPT_MAX = 700;
const SCENES_MIN = 4; const SCENES_MAX = 8;
const SCENE_DURATION_MIN = 2.0; const SCENE_DURATION_MAX = 10.0;
const SCENES_TOTAL_MIN = 27.0; const SCENES_TOTAL_MAX = 33.0; const SCENE_START_TOLERANCE = 0.2;
const SCENE_THEMES = ['amber','lime','coral','cyan'];

/** Pure. Validates and canonicalizes the scenes list. Throws GeneratorOutputError. */
function generator_validate_scenes(mixed $raw): array;           // list<array{start,duration,heading,text,items,theme}>
/** Pure. Extends the existing output validator: title, summary, body, tags, video_script, scenes. */
function generator_validate_output(mixed $raw): array;
function generator_generate(PDO $pdo, int $userId, array $body, ?callable $textTransport = null, ?callable $ttsTransport = null): array;
function generator_narrate(PDO $pdo, int $userId, int $explainerId, ?callable $ttsTransport = null): array;
function generator_publish(PDO $pdo, int $userId, int $draftId, ?callable $embedTransport = null): array;
function generator_delete_draft(PDO $pdo, int $userId, int $draftId, ?string $webRoot = null): void;
function generator_load_owned(PDO $pdo, int $userId, int $explainerId): ?array;   // extended shape
function generator_my_space(PDO $pdo, int $userId, string $tab, int $limit, int $offset): array;
```

`generator_generate` keeps steps 1 to 5 of Spec 02 (validate, rate limit, replay, duplicate title, balance pre-check). Step 6 calls the new schema. Step 7 runs TTS on `video_script` and, on success, stores the WAV through `media_store_narration`. Step 8 stores `body`, `video_script`, `scenes_json` (canonical JSON), `narration_path` and `media_path = NULL`, and charges 20 credits in the same transaction exactly as before. Replays use the same ledger key `generate:<request_id>`.

`generator_publish` runs in two stages. Stage 1 (own transaction-free `UPDATE` guarded by owner and status) checks the video rule first. Stage 2 runs after the status is committed: `media_delete` of the narration file, `UPDATE narration_path = NULL`, then `embedding_for_explainer` inside `try/catch (Throwable)`, which logs and swallows failures.

`generator_delete_draft` loads the row with `creator_user_id = ? AND status = 'draft'`. It then deletes tags, versions and the explainer inside one transaction and collects the two file paths. After the commit it calls `media_delete` on each. The function never calls `credit_apply`.

`generator_my_space` returns `{tab, items, total, limit, offset}`. For `created` it selects published rows where `creator_user_id = ?`. For `drafts` it selects `status = 'draft'`. For `collaborated` it returns an empty page without querying. `total` uses a separate `COUNT(*)`.

#### `embedding_service.php` (new)

```php
function embedding_validate_vector(mixed $v, int $dims): array;               // list<float>; throws InvalidArgumentException
function embedding_encode(array $vector): string;                              // JSON, floats rounded to 6 decimals
function embedding_decode(?string $json, int $dims): ?array;                   // null when absent or invalid
function embedding_cosine(array $a, array $b): ?float;                         // null for empty, length mismatch, zero norm; clamped to [-1, 1]
function embedding_rank(array $queryVector, array $candidates, float $threshold, int $limit): array;
function embedding_document_text(string $title, array $tags, string $summary, string $body): string; // max 2000 chars
function embedding_for_explainer(PDO $pdo, int $explainerId, ?callable $transport = null): bool;
function embedding_backfill(PDO $pdo, bool $force, ?int $limit, ?callable $transport, ?callable $progress): array{processed:int,failed:int,skipped:int};
```

`embedding_rank` takes candidates shaped `['id'=>..., 'title'=>..., 'vector'=>list<float>, ...rest]`. It drops candidates whose cosine is null or below the threshold, sorts by `[-similarity, title, id]`, slices to the limit, and returns each candidate's metadata plus `score`.

`embedding_for_explainer` loads the title, tags and latest-version summary and body of a published explainer, calls `gemini_embed_text(..., 'RETRIEVAL_DOCUMENT')`, validates, and writes `embedding_json` with a prepared `UPDATE`. It returns false on any failure.

`embedding_backfill` selects ids of published explainers with `embedding_json IS NULL` (or all when `$force`), processes them one at a time in id order, and counts results. The `scripts/backfill-embeddings.php` wrapper parses `--force`, `--limit=N`, `--pause-ms=N` (default 300), refuses to run unless `PHP_SAPI === 'cli'`, prints counts only, and never prints the key.

#### `search_service.php` (edit)

- Keep `search_direct_words`, `search_direct_category`, `search_direct`, `rate_limit_take`. `search_direct` adds `v.media_path IS NOT NULL AS has_video`, and each item gains `source = 'direct'` and `score = category / 5`.
- Remove `search_ai_candidates`, `search_ai`, `search_ai_rate_limit_take`, and the `merge.php` require. Delete `merge.php`.
- Add `search_semantic(PDO $pdo, string $query, ?string $rateLimitKey, ?callable $transport): array{items:array, status:string}`. Steps: cheap `EXISTS` check for any published explainer with `embedding_json`; rate limit key `emb:<subject>` (10 per 60 s); `gemini_embed_text($query, 'RETRIEVAL_QUERY')`; validate; load up to 500 newest published rows with their latest version summary, lens, `has_video`, tags and `embedding_json`; decode; `embedding_rank` with `config_search_similarity_threshold()` and limit 20. Every `Throwable` is logged by class name and converted to `unavailable`.
- `search_run` becomes: normalize, `search_direct` (unfiltered), choose direct or semantic, compute `total`, apply the lens filter, slice to 20, and return the same keys as before.

#### `media.php` (edit)

```php
const MEDIA_VIDEO_SUBDIR = 'uploads/video';
function media_video_mime_ext(string $declared): ?string;                           // 'video/mp4;codecs=x' -> 'mp4'; unknown -> null
function media_sniff_video(string $head): ?string;                                  // 'mp4' | 'webm' | null from magic bytes
function media_validate_video_head(string $declaredMime, string $head, int $maxBytes): string; // returns ext; throws ApiError 415/400
function media_require_owned_uploadable(PDO $pdo, int $userId, int $explainerId): array;      // ApiError 404 uniform
function media_store_video_stream($in, string $ext, int $maxBytes, ?string $webRoot = null): string; // relative path; ApiError 400/413
function media_attach_video(PDO $pdo, int $userId, int $explainerId, string $relativePath, ?string $webRoot = null): array;
function media_delete(string $relativePath, ?string $webRoot = null): void;         // narration .wav and video .mp4/.webm only
```

`media_store_video_stream` reads at most `maxBytes + 1` bytes from the input resource in 64 KB chunks into `uploads/video/.tmp-<random>`, stops with HTTP 413 once the cap is exceeded, then `rename()`s to `uploads/video/<32 hex>.<ext>`. On any failure it unlinks the temporary file. `media_attach_video` updates `media_path` for the latest version, then deletes the previous video file after the update succeeds. The existing narration functions stay.

#### `api/explainers.php` (edit)

| Method and action | Auth | Body | Result |
| --- | --- | --- | --- |
| `GET` (no action) | none | none | List: items add `has_video`; response adds `total`. |
| `GET ?id=` or `?slug=` | none | none | Detail: adds `video_script`, `has_video`. Still published only. |
| `GET ?action=my_space&tab=&limit=&offset=` | session | none | `{tab, items, total, limit, offset}` |
| `GET ?action=draft&id=` | session | none | Full own explainer in Draft shape, else 404. |
| `POST ?action=generate` | session | JSON | `{draft, balance, cost}` |
| `POST ?action=narrate` | session | JSON `{id}` | `{draft}` |
| `POST ?action=upload_video&id=` | session | raw video | `{draft}` |
| `POST ?action=publish` | session | JSON `{id}` | `{explainer}` |
| `POST ?action=delete_draft` | session | JSON `{id}` | `{deleted: true}` |
| `GET ?action=my_draft` | none | none | Removed. |

`explainers_handle` keeps its testable signature and gains an `?callable $embedTransport` parameter and a `$rawBody` resource parameter (default `php://input`) so tests can inject bytes. The JSON body cap (4096) stays for JSON actions. The upload branch skips `explainers_require_json` and checks the declared `Content-Type` through `media_validate_video_head` instead, and checks `Content-Length` against the cap before reading.

#### `api/search.php` (edit)

The handler stays thin and calls `search_run`. Its header comment changes from "direct + AI relational match" to "SQL first, embedding fallback".

#### `entry_types.php`

No new entry types. Generation keeps `explainer_generation`. Deletion and upload write no ledger rows.

### Frontend (`public/`)

#### Shared and new modules

| File | Responsibility |
| --- | --- |
| `js/api.js` (edit) | Add `Api.upload(endpoint, params, blob, mime)` (raw body, same envelope handling) and `Api.mediaUrl(path)` (`new URL(path, document.baseURI).href`, only for paths starting with `uploads/`). |
| `js/modal.js` (new) | `Modal.open({ title, className, onClose })` returns `{ body, close }`. Handles `role="dialog"`, `aria-modal`, focus trap, Escape, backdrop click, scroll lock, and focus return. |
| `js/cards.js` (new) | `Cards.renderGrid(container, items, { onOpen, renderActions })` and `Cards.renderPager(container, { page, pages, onPage })`. Cards are `<button>` elements. All text via `textContent`. |
| `js/player.js` (new) | `Player.open(id, opener)` loads the detail, builds the 16:9 media area, the version tabs, and the text sections. |
| `js/studio.js` (new) | `Studio.open(draft, balance)`. Contains pure helpers `Studio.pickMimeType(isSupported)`, `Studio.sceneAt(scenes, t)`, `Studio.scaleTimeline(scenes, audioSeconds)`, and the canvas drawing code. |
| `js/myspace.js` (new) | My Space view, tab list, per-tab fetch, pagination, Draft actions. |
| `js/search.js` (edit) | Use `Cards`, paginate 6 per page, remove the detail column code, call `Player.open`. Rename the badge text `Smart match` to `Semantic match`, drop the reason line, and rename the `source` values to `direct` and `semantic`. |
| `js/generator.js` (edit) | Replace `renderPreview` with `Studio.open`. Remove `resumeDraft`, the draft notice and `showPreview`. Keep the offer, panel and `showLoader`/`hideLoader` calls. |
| `js/auth.js` (edit) | Render a "My Space" link (`#my-space`) before the credit pill for Members. |
| `js/landing.js` | Deleted. |
| `index.html` (edit) | Remove `#landing-cta`, the `#explainer-detail` section, and the `landing.js` tag. Add `#my-space` section (hidden), the modal root, and the new script tags. Update the landing copy to "30-second video explainers". |
| `css/styles.css` (edit) | Add `.card-grid`, `.card`, `.card-band`, `.pager`, `.modal-*`, `.player-*`, `.studio-*`, `.myspace-*`, `.tabs`, `.draft-row`. Media queries at 900 px and 560 px. |

#### Grid and pagination behavior

- The catalog requests `explainers?limit=6&offset=(page-1)*6[&lens=]` and renders `total` into "Page X of Y". Search results come back with at most 20 items, and `search.js` slices them 6 at a time.
- A module-level request counter (the existing `searchSeq` pattern) drops stale responses. Any change of query, lens or Try keyword resets the page to 1.
- CSS: `.card-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 20px }`, 2 columns at `max-width: 900px`, 1 column at `max-width: 560px`. Cards use `border: var(--line)`, `box-shadow: var(--shadow)`, and the `.card-band` uses a 16:9 aspect ratio in the lens colour.

#### Studio rendering

```text
open(draft)
  capability = MediaRecorder && HTMLCanvasElement.prototype.captureStream
  mime = pickMimeType(MediaRecorder.isTypeSupported)   // mp4 variants, then webm vp9/opus, vp8/opus, webm
render():
  fonts   = await document.fonts.ready
  audio   = narration_path ? decodeAudioData(await fetch(mediaUrl)) : null
  seconds = audio ? audio.duration : sum(scene.duration)
  scenes  = audio ? scaleTimeline(scenes, audio.duration) : scenes
  canvas  = 960x540; stream = canvas.captureStream(30)
  if audio: ctx = AudioContext; dest = ctx.createMediaStreamDestination();
            source -> dest and source -> ctx.destination; stream.addTrack(dest.stream.audioTracks[0])
  rec = new MediaRecorder(stream, { mimeType: mime, videoBitsPerSecond: 1_500_000 })
  start rec; start source; requestAnimationFrame loop draws sceneAt(scenes, t) and the progress bar
  stop when t >= seconds + 0.3, or on cancel; on visibilitychange pause/resume the recorder, audio context, and clock
upload():
  Api.upload('explainers', { action: 'upload_video', id }, blob, blob.type)
```

At 960x540 and 1.5 Mbit/s a 30-second file is about 6 MB, well under the 15 MB cap. The canvas draws a themed background, a heading in `Bricolage Grotesque`, the scene text wrapped with `measureText`, up to 4 bullet items, and a thin progress strip. All drawing uses `fillText`, never HTML.

#### Player modal layout

```text
+------------------------------------------------+
| Title                                  [X]     |
| [lens badge] [v1][v2]                          |
| +--------------------------------------------+ |
| |        16:9 video  (or "No video yet")     | |
| +--------------------------------------------+ |
| Summary                                        |
| Explanation  (body)                            |
| Transcript   (video_script, when present)      |
| tags                                           |
+------------------------------------------------+
```

The media area uses `aspect-ratio: 16 / 9`, a hard shadow and an ink border. On close, the code calls `video.pause()`, removes `src`, and calls `video.load()` so the download stops.

#### My Space

`#my-space` is a section toggled by `hashchange` and by the header link. The view switch hides `.landing`, `#catalog` and `.workspace`. The tab list uses roving `tabindex` and arrow keys. Created by Me renders `Cards.renderGrid` with an "Add video" action on items where `has_video` is false. Drafts render as rows with the three buttons. Delete uses a confirm dialog built with `Modal`, with the refund warning text. `auth:changed` with no user returns to the catalog.

## Data Models

### Table changes

| Table | Column | Type | Notes |
| --- | --- | --- | --- |
| `xit_explainers` | `embedding_json` | JSON NULL | Float list, 768 values by default, rounded to 6 decimals. |
| `xit_explainer_versions` | `video_script` | TEXT NULL | Narration text, 150 to 700 characters. |
| `xit_explainer_versions` | `scenes_json` | JSON NULL | Canonical scene list. |
| `xit_explainer_versions` | `narration_path` | VARCHAR(255) NULL | `uploads/narration/<hex>.wav`. Cleared on publish. |
| `xit_explainer_versions` | `media_path` | (existing) | Now only `uploads/video/<hex>.mp4` or `.webm`. |

### Scene JSON (stored and returned)

```json
[
  { "start": 0.0, "duration": 5.0, "heading": "The kitchen", "text": "A leaf is a tiny solar-powered kitchen.", "items": ["Sunlight", "Water", "Air"], "theme": "lime" }
]
```

### Draft shape (returned by `generate`, `narrate`, `upload_video`, `draft`, and `publish`)

```json
{
  "id": 12, "slug": "how-tides-work", "title": "How Tides Work", "lens": "visual_analogy", "version": 1,
  "summary": "...", "body": "...", "tags": ["moon", "gravity", "ocean"],
  "video_script": "...", "scenes": [ { "start": 0.0, "duration": 5.0, "heading": "...", "text": "...", "items": [], "theme": "cyan" } ],
  "media_path": null, "narration_path": "uploads/narration/ab12....wav",
  "has_video": false, "has_scenes": true, "has_narration": true,
  "status": "draft",
  "limits": { "max_video_bytes": 15728640 }
}
```

### List item shape (`my_space`, catalog)

`id, slug, title, lens, summary, tags, status, has_video, has_scenes, has_narration, version, created_at`. The public catalog list omits `status`, `has_scenes` and `has_narration`.

### Search result item shape

`id, slug, title, lens, summary, tags, has_video, source ('direct'|'semantic'), score`.

### Config keys (`.env.example`)

```text
GEMINI_EMBEDDING_MODEL=gemini-embedding-001
GEMINI_EMBEDDING_DIMENSIONS=768
SEARCH_SIMILARITY_THRESHOLD=0.60
MEDIA_MAX_VIDEO_BYTES=15728640
NARRATION_ENABLED=true
```

### Ledger

No new ledger entry types. A generation writes one `explainer_generation` row with the key `generate:<request_id>`. Uploads, narrate, publish and delete write none.

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

**Reflection on redundancy before writing the list below:** the prework identified two scene-related checks (count bounds, field bounds) that are naturally one property, "a scene list is accepted exactly when every structural rule holds" (below, titled "Scene list acceptance"), with the timing rule kept as its own property below ("Scene timing acceptance") because it spans the whole list rather than one scene. The "reject invalid response" and "no draft/no ledger row on invalid response" prework items collapse into one property below ("An invalid generation response never creates a draft or a ledger row"), since charging and row creation are one atomic outcome. The cosine-similarity algebraic checks (range, symmetry, scale invariance) are kept as one combined property below ("Cosine similarity is bounded, symmetric and scale invariant") rather than three separate ones, since they are checked together on the same generated vector pairs.

### Property 1: Scene list acceptance is exactly the conjunction of structural rules

For any list of candidate scene objects, `generator_validate_scenes` accepts the list if and only if its length is 4 to 8 AND every scene's `duration` is 2.0 to 10.0, `heading` length is 1 to 50, `text` length is 1 to 140, `items` has 0 to 4 entries each 1 to 40 characters, and `theme` is one of `amber`, `lime`, `coral`, `cyan`.

**Validates: Requirements 5.4, 5.5**

### Property 2: Scene timing acceptance

For any list of scenes with chosen durations, `generator_validate_scenes` accepts the timing if and only if the first `start` is within 0.2 of 0, every later `start` is within 0.2 of the running sum of the previous durations, and the total of all durations is 27.0 to 33.0 seconds; constructing the `start` values honestly from the durations is always accepted when the total is in range, and perturbing any `start` outside its tolerance or the total outside its range is always rejected.

**Validates: Requirements 5.6**

### Property 3: Scene canonicalization is idempotent and contiguous

For any accepted scene list, running `generator_validate_scenes` on its own canonical output returns an equal value, and in that output every `start` equals the running sum of the preceding `duration` values rounded to one decimal place.

**Validates: Requirements 5.7**

### Property 4: Text fields reject HTML and stray control characters, accept clean text

For any string built by inserting an HTML-tag-like substring or a control character outside newline, carriage return and tab into an otherwise valid `body` or `video_script` value, validation rejects it; for any string of valid length built only from printable characters, newlines, carriage returns and tabs, validation accepts it.

**Validates: Requirements 5.3, 5.8**

### Property 5: Scenes JSON round-trips through storage

For any accepted, canonicalized scene list, encoding it to JSON and decoding it with `embedding`-style strict decoding and re-validating produces a value equal to the original canonical list.

**Validates: Requirements 5.10**

### Property 6: Embedding vector validation accepts exactly well-formed vectors

For any value and any configured dimension N, `embedding_validate_vector` accepts it if and only if it is a list of exactly N finite numbers (no NaN, no infinity, no non-numeric entries, no wrong length).

**Validates: Requirements 3.4**

### Property 7: Cosine similarity is bounded, symmetric and scale invariant

For any two numeric vectors of equal, positive length, `embedding_cosine($a, $b)` is in the closed range [-1, 1], equals `embedding_cosine($b, $a)`, and equals `embedding_cosine($k \cdot a, b)` for any positive scalar k (within floating-point tolerance); for a zero vector or for vectors of different lengths, `embedding_cosine` returns null.

**Validates: Requirements 17.3**

### Property 8: Semantic ranking keeps only matches at or above the threshold, ordered and capped

For any query vector, any list of candidate vectors with metadata, any threshold, and any limit, `embedding_rank` returns only candidates whose cosine similarity with the query is greater than or equal to the threshold, sorted by similarity descending, then title ascending, then id ascending, contains at most `limit` items, and returns the same list regardless of the input order of the candidates.

**Validates: Requirements 4.5, 17.3**

### Property 9: An invalid generation response never creates a draft or a ledger row

For any raw model response that fails `generator_validate_output` (missing field, out-of-range text, invalid scene list, or invalid timing), calling the generate flow with that response leaves the explainer tables and the credit ledger exactly as they were before the call, and for any response that passes validation, the flow creates exactly one explainer row, one version row and one ledger debit of 20 credits, even when the same Request_Id is submitted more than once or concurrently.

**Validates: Requirements 5.9, 6.2, 6.3, 6.4**

### Property 10: Video upload validation accepts exactly a well-typed, well-signed, size-bounded body

For any byte string, any declared content type, and any size limit, the upload validator accepts the body if and only if the declared type is `video/mp4` or `video/webm` (ignoring codec parameters), the leading bytes match that type's signature, and the body length is greater than 0 and at most the limit.

**Validates: Requirements 8.5, 8.6, 8.7**

### Property 11: Stored upload file names never depend on client input

For any accepted upload and any client-supplied file name or path (including path traversal and alternate extensions), the relative path returned by `media_store_video_stream` always matches `uploads/video/<32 lowercase hex characters>.<mp4|webm>`, where the extension is chosen from the validated signature, never from the client-supplied name.

**Validates: Requirements 8.8**

### Property 12: Media deletion only ever touches the two safe path shapes

For any string, `media_delete` removes a file if and only if the string matches `uploads/narration/<hex>.wav` or `uploads/video/<hex>.(mp4|webm)` exactly (no leading slash, no `..`, no other directory); every other string, including absolute paths and traversal attempts, causes no filesystem change.

**Validates: Requirements 8.14**

### Property 13: Draft deletion is owner-scoped and atomic, with no credit effect

For any explainer and any acting user, `generator_delete_draft` removes the explainer, its versions and its tags if and only if the explainer's `status` is `draft` and its `creator_user_id` equals the acting user; in every case (success or the resulting 404), every wallet balance and every ledger row in the database is identical before and after the call.

**Validates: Requirements 14.2, 14.3, 14.5, 17.8**

### Property 14: Re-seeding Vats is a no-op regardless of prior spending

For any wallet balance and ledger history that could legitimately result from Vats generating, publishing or deleting explainers, re-running the Seed_File leaves exactly one Vats user row, one wallet row, one `welcome_grant` ledger row, an unchanged wallet balance, and a wallet balance equal to the sum of Vats's ledger amounts.

**Validates: Requirements 2.4, 2.8, 17.5**

## Error Handling

- Every endpoint response uses the existing Envelope; `ApiError` maps to its HTTP status, and any other `Throwable` is logged server-side (class, file, line; never the Gemini key or request body) and answered with a generic 500.
- **Gemini text/scene generation failure or invalid output**: no draft, no ledger row, no narration call; HTTP 502 ("Could not generate a valid explainer. You were not charged.") for a schema/validation failure, HTTP 503 ("Generation is not available right now. You were not charged.") for a transport or key failure, matching Spec 02's existing messages.
- **Narration (TTS) failure during generate**: swallowed. The draft is still created, `narration_path` stays NULL, `has_narration` is false. Logged by category only.
- **Narration failure during `action=narrate`**: HTTP 502 or 503 with a message naming the failure; no row changes other than a possible successful write. Rate-limited to 3 per member per 60 seconds, mirroring the generation limiter.
- **Embedding failure on publish**: swallowed. The explainer still publishes; `embedding_json` stays NULL and is picked up later by the Backfill_Script.
- **Embedding failure or rate limit on search**: HTTP 200 with an empty semantic result list and `ai_status` set to `unavailable`, `invalid_response`, or `rate_limited`; never a 5xx, so a flaky Gemini account never breaks search.
- **Upload failures**: 401 (no session), 404 (not owned or not in an uploadable state, same message for both to avoid revealing existence), 415 (disallowed declared type), 400 (signature mismatch or empty body), 413 (over the size cap, enforced while reading, not after buffering the whole body), 429 (rate limit), 500 (write/rename failure, with the temp file removed).
- **Publish without a saved video (when scenes exist)**: HTTP 409 with "Render and save the video before publishing". The Studio also disables the button client-side so this mostly guards against a stale tab.
- **Delete of a non-draft or foreign explainer**: HTTP 404, same message as "not found", so ownership is never revealed by the error text.
- **Studio browser-side failures**: unsupported `MediaRecorder`/`captureStream` disables rendering with a named-cause message; a hidden tab pauses the render until the tab is visible again (browsers without `MediaRecorder` pause/resume fall back to discarding the render with a keep-visible message); an explicit cancel during recording discards the partial Blob and uploads nothing; an upload network error keeps the recorded Blob in memory so "Retry upload" needs no new render; a narration file that fails to decode offers a silent-video fallback instead of failing outright.
- **Migration run against an unexpected prior state** (e.g. a hand-edited column): the `information_schema` check still finds the existing column and skips the `ALTER`, so the statement is always safe to re-run; it never drops or alters an existing column's type.

## Testing Strategy

Dual approach: PHPUnit property tests (via Eris, the existing dependency) for the universal rules above, each at a minimum of 100 iterations, plus ordinary PHPUnit unit and integration tests for examples, edge cases, DB wiring, and the parts PBT does not fit (migration idempotency, publish control flow, search dispatch control flow, file structure/security greps). No browser/JS test runner is introduced; Studio and the grid/modal/My Space UI are covered by unit tests of their pure JS helper functions only where such a harness already exists (none does in this repo), otherwise by a manual verification checklist recorded in the task list.

**Property-based tests** (new files under `tests/`, named after the property, Eris, ≥100 iterations, each tagged `Feature: 02b-video-search-and-studio, Property N: <text>`):

| Property | File |
| --- | --- |
| 1 | `tests/SceneAcceptanceStructureTest.php` |
| 2 | `tests/SceneAcceptanceTimingTest.php` |
| 3 | `tests/SceneCanonicalizationTest.php` |
| 4 | `tests/GeneratorTextFieldSafetyTest.php` (extends the existing `GeneratorValidateOutputTest` pattern) |
| 5 | `tests/ScenesJsonRoundTripTest.php` |
| 6 | `tests/EmbeddingVectorValidationTest.php` |
| 7 | `tests/EmbeddingCosineTest.php` |
| 8 | `tests/EmbeddingRankTest.php` |
| 9 | `tests/GeneratorAtomicChargeTest.php` (DB test, `#[Group('db')]`, following `CreditConcurrencyTest`) |
| 10 | `tests/MediaUploadValidationTest.php` |
| 11 | `tests/MediaStoredFileNameTest.php` |
| 12 | `tests/MediaDeleteSafetyTest.php` |
| 13 | `tests/DraftDeleteOwnershipTest.php` (DB test, `#[Group('db')]`) |
| 14 | `tests/SeedIdempotencyReconciliationTest.php` (DB test, `#[Group('db')]`, extends `SqlImportIdempotencyTest`'s scratch-database pattern) |

**Unit and integration tests** (examples, edge cases, and non-PBT areas):

- `tests/MigrationIdempotencyTest.php`: imports `schema.sql` + the migration + `seed.sql` twice into a scratch database (same pattern as `SqlImportIdempotencyTest`), asserts no error and unchanged row counts, and asserts the legacy `media_path` → `narration_path` copy runs once.
- `tests/SeededScenesValidTest.php`: every seeded `scenes_json` and `video_script` passes `generator_validate_scenes`/`generator_validate_output` (Requirement 17.6).
- `tests/SearchDispatchTest.php`: a direct match skips the embedding call entirely (mock transport asserts zero calls); zero direct matches triggers exactly one embedding call; a rate-limited subject makes zero calls; the embedding prompt text contains only the query, asserted by inspecting the transport's captured request body (Requirement 17.9, 4.7).
- `tests/GeneratorPublishRulesTest.php`: a Draft with scenes and no `media_path` returns 409 on publish; the same Draft after `media_path` is set publishes; a legacy Draft with no `scenes_json` publishes without a video; publishing twice is idempotent and makes no second embedding call.
- `tests/MySpaceEndpointTest.php` and `tests/MyDraftRemovedTest.php`: `my_space` and `draft` return only the session user's rows; the `collaborated` tab always returns an empty page; the removed `my_draft` action now 404s or is absent from the router (Requirement 17.10).
- `tests/EmbeddingBackfillScriptTest.php`: CLI-only guard, `--force` re-embeds, a second run without `--force` makes no Gemini call for already-embedded rows.
- `tests/GeminiSearchRemovedTest.php`: grep-style test asserting `gemini_search_match`, `search_ai`, `merge_results`, and `merge.php` no longer exist in `api/lib/` (Requirement 4.11).
- Security grep tests extending the Spec 02 pattern: the Gemini key never appears in a response/log fixture; `uploads/.htaccess` serves `.mp4`/`.webm` as static while still denying script execution.
- A manual verification checklist (recorded as a task, not an automated test) for the Studio: MIME selection logs (`isTypeSupported` branches), scene drawing with 4/6/8 scenes, cancel-on-hide, retry-upload-after-network-error, and the three Studio states (no-video / rendered-not-uploaded / published) in Chrome and Firefox.

## Assumptions and Open Questions

1. **Vats's seeded password hash** must be generated once during implementation with `password_hash('<demo password>', PASSWORD_DEFAULT)` and pasted as a literal into `seed.sql`; this design does not compute it, since the hash is salted and not reproducible at design time.
2. **`GEMINI_EMBEDDING_DIMENSIONS` default of 768** balances storage/CPU cost against match quality; raise it later if semantic search feels too coarse, but every stored vector must be re-embedded (via `--force`) if the dimension ever changes, since cosine similarity across different dimensions is undefined.
3. **Legacy Spec 02 Drafts without scenes** are assumed rare (the feature just shipped) and are allowed to publish without a video rather than being migrated or blocked; confirm this is acceptable before implementation.
4. **The embedding-backfill pause (`--pause-ms`, default 300)** is a simple fixed delay rather than a token-bucket limiter, since the script is a one-off/manual operation, not a user-facing request path.
5. **No JS test framework is introduced.** Studio/grid/modal correctness relies on manual verification plus the PHP-side property tests for the logic that can be expressed as pure PHP (scene timing, MIME ordering is not itself tested since it depends on live browser capability). Flag if automated JS testing is wanted; it would need a new dev dependency (e.g. Vitest) which is out of scope for this spec unless requested.
