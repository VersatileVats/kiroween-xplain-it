# Design Document

## Overview

Puzzled Pixels is a client-rendered jigsaw mini-game that reuses existing illustrated Scene_Images. The server's only job is to pick an eligible image and generate a Tear_Map description from a random Seed; everything else (cutting the image into Pieces, shuffling, dragging, rotating, snapping, the win state) runs in the browser, matching how Ghost Busters keeps the Run client-side and only touches the server at well-defined edges.

Because the feature spends no credits and writes no rows, the server surface is intentionally thin: one new read-only action, `action=puzzle`, in the existing `api/ghost-quest.php` endpoint, backed by a new `api/lib/puzzle_service.php` library file. No schema change, no Gemini call.

**Assumptions carried over from the Open Questions in requirements.md** (defaults already fixed by the requirements, not re-opened here):
- No credits or rewards of any kind are given for playing or finishing (Open Question 1).
- The win screen never reveals which explainer or scene the picture came from (Open Question 2).
- Guests may play, identical to Ghost Busters (Open Question 4).
- Pool size depends on existing seeded scene images; this design makes the empty/small-pool case a first-class, well-tested state rather than assuming a minimum size (addresses Open Question 3).
- Difficulty is fixed at 12 pieces / quarter-turn rotation; no difficulty levels (Open Question 5).

## Architecture

```mermaid
flowchart LR
    subgraph Browser
        UI[puzzledpixels.js<br/>Puzzle_UI]
        Canvas[Canvas/CSS clip<br/>piece cutting]
    end
    subgraph Server
        EP[ghost-quest.php<br/>action=puzzle]
        SVC[puzzle_service.php<br/>Puzzle_Service]
        DB[(MySQL<br/>xit_explainers /<br/>xit_explainer_versions)]
        FS[(public/uploads/scenes)]
    end

    UI -- GET ?action=puzzle&exclude= --> EP
    EP --> SVC
    SVC -- PDO prepared SELECT --> DB
    SVC -- filesize/getimagesize --> FS
    EP -- envelope JSON: image_url, seed, grid, tear_map, width, height --> UI
    UI -- single <img>/fetch GET of image_url --> FS
    UI --> Canvas
```

- `api/ghost-quest.php` gains one new action, following the existing dispatch table pattern (`$allowed['puzzle'] = 'GET'`). It stays a thin endpoint: it validates the HTTP verb and the optional `exclude` parameter, resolves the Guest-tolerant user id the same way `status`/`leaderboard` already do, and delegates to `puzzle_service.php`.
- `api/lib/puzzle_service.php` is new and holds all pool selection, Tear_Map generation and the pure/testable helpers. It requires `generator_service.php` (for `generator_thumbnail_url()`, `generator_row_thumbnail_index()`, `SCENE_IMAGE_URL_PATTERN`) and `media.php` (for `media_web_root()`), and uses `rate_limit_take()` from `search_service.php`, exactly like `ghost_service.php` does for its own rate limiting.
- `public/js/puzzledpixels.js` is new and is structured like `ghostbusters.js`: an IIFE exposing `window.PuzzledPixels = { launch(), isRunning() }`, wired from `views.js`'s existing delegated click handler (extended with a `data-pp-launch` branch next to the existing `data-gb-launch` branch).
- No new SQL table or column. No Gemini client import anywhere in the new files (Requirement 12.8).

## Components and Interfaces

### `api/lib/puzzle_service.php`

```php
/** Build the Puzzle_Pool: distinct non-thumbnail Scene_Image URLs from the latest
 *  published version of every published explainer. Pure function of DB state. */
function puzzle_pool(PDO $pdo): array; // list<string> image_url (relative, e.g. "uploads/scenes/...")

/** Resolve one pool entry to an absolute filesystem path and [width, height],
 *  skipping (and effectively removing) entries whose file is missing/unreadable.
 *  Returns null when the url cannot be read. */
function puzzle_resolve_image(string $imageUrl, ?string $webRoot = null): ?array; // ['path'=>string,'width'=>int,'height'=>int]

/** Pick a Round: pool selection with optional exclusion, image read with fallback
 *  to another candidate on read failure, Seed creation, Tear_Map generation.
 *  Returns the full response data array, or ['available' => false]. */
function puzzle_pick_round(PDO $pdo, ?string $exclude, ?string $webRoot = null): array;

/** Pure: build a deterministic Tear_Map for grid_cols x grid_rows regions over
 *  width x height pixels from a Seed. No I/O, no randomness beyond the Seed. */
function puzzle_tear_map(int $seed, int $gridCols, int $gridRows, int $width, int $height): array;

/** Pure: JSON-serializable encode/decode helpers used by the round-trip property. */
function puzzle_tear_map_to_json(array $tearMap): string;
function puzzle_tear_map_from_json(string $json): ?array;

/** Pure: deterministic xorshift32-style PRNG seeded by $seed, used only inside
 *  puzzle_tear_map() so results are reproducible across PHP processes/platforms. */
function puzzle_rng(int $seed): callable; // returns a float-producing generator closure
```

Design notes:

- **Pool query** joins `xit_explainers` (`status = 'published'`) to the latest `xit_explainer_versions` row per explainer (`status = 'published'`, `MAX(version_number)`), the same correlated-subquery shape `search_service.php` already uses for "latest published version." It selects `scenes_json` and `thumbnail_scene_index` with a prepared statement (no user input in this query at all, so no parameters are even needed beyond the fixed strings).
- For each row, `puzzle_pool()` decodes `scenes_json`, collects every scene's `image_url` that matches `SCENE_IMAGE_URL_PATTERN`, computes that row's thumbnail with `generator_thumbnail_url($scenesJson, generator_row_thumbnail_index($row))`, and removes the thumbnail URL from that row's contribution before merging into a global de-duplicated set (`array_unique` over an associative map keyed by URL, preserving the thin "thumbnails excluded globally" semantics even if two explainers happened to reference the same scene file).
- **Image resolution**: `puzzle_resolve_image()` joins `media_web_root()` with the stored relative `uploads/...` URL, checks `is_file()` and reads dimensions with `getimagesize()`. It never trusts a client-supplied path; the only input is a URL that already came out of `puzzle_pool()`.
- **Round selection** (`puzzle_pick_round`): fetch the pool, optionally remove `$exclude` (only when at least 2 entries remain, matching Requirement 2.3's "two or more images" condition), pick uniformly with `random_int(0, count($candidates) - 1)`, try to resolve the image; on failure, drop that candidate and retry until one resolves or candidates are exhausted, at which point return `['available' => false]` (Requirement 3.4). On success, generate a fresh Seed with `random_int(0, 0x7FFFFFFF)` (fits a PHP int on 32- and 64-bit builds while still giving a full 31 bits of entropy; the requirements' "32-bit unsigned" is satisfied by treating the Seed as an opaque unsigned value when serialized, see Data Models) and call `puzzle_tear_map()`.
- **Tear_Map algorithm**: the image is divided into a 4×3 grid of straight cell boundaries from `width`/`height`. Every *interior* edge (there are `(cols-1)*rows + cols*(rows-1) = 3*3 + 4*2 = 17` of them) is perturbed into a jagged polyline: each interior edge is subdivided into a fixed number of segments (e.g. 6), and each interior subdivision point is displaced perpendicular to the straight edge by an amount drawn from the Seed-derived PRNG, clamped to at most 12% of the shorter adjacent cell side (Requirement 4.6). Outer border edges (the 4 sides of the whole image) are left perfectly straight (Requirement 4.5) — they are simply not perturbed. Because every interior edge is generated exactly once and shared by exactly its two neighboring regions (the regions read the same edge polyline, one forward and one reversed), the regions tile the image with no gap and no overlap (Requirement 4.4, 4.7).
- **Determinism**: `puzzle_rng($seed)` is a small deterministic PRNG (xorshift32) seeded only from the integer Seed, never from `mt_rand`/`random_bytes`, so the same Seed always reproduces the same sequence of displacements across requests, processes and PHP versions (Requirement 4.8). Seed creation for a *new* Round, by contrast, uses `random_int()` (CSPRNG) per Requirement 4.1.
- **Response shape**: `puzzle_tear_map()` returns a plain array of the 12 regions (each a polygon: ordered list of `[x, y]` points, pixel coordinates in the original image's space) plus the raw list of interior edges (each a list of `[x, y]` points) so the browser can draw Region outlines and, independently, know which edges to use when clipping two neighboring Pieces. This whole structure is the thing round-tripped through `puzzle_tear_map_to_json()` / `_from_json()`.

### `api/ghost-quest.php` changes

- Extend the `$allowed` map: `'puzzle' => 'GET'`.
- New branch, modeled on the existing `status`/`leaderboard` branches:

```php
if ($action === 'puzzle') {
    require_once __DIR__ . '/lib/puzzle_service.php';
    $exclude = $query['exclude'] ?? null;
    if ($exclude !== null && (!is_string($exclude) || preg_match(SCENE_IMAGE_URL_PATTERN, $exclude) !== 1)) {
        throw new ApiError(422, 'Invalid request');
    }
    // Guest-tolerant: ghost_quest_optional_user() already handles this; the key for the
    // rate limiter falls back to the client IP for Guests, same spirit as other anonymous limits.
    $limitKey = 'puzzle:' . ($userId !== null ? 'u:' . $userId : 'ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    if (!rate_limit_take($pdo, $limitKey, 60, 600)) {
        throw new ApiError(429, 'Too many puzzle requests. Try again soon.');
    }
    return envelope_success(puzzle_pick_round($pdo, $exclude, null));
}
```

  This keeps `ghost-quest.php` a thin dispatcher: validation of the verb and the `exclude` shape, rate limiting (reusing `rate_limit_take()` exactly as `ghost_start()` does), and delegation. All pool/image/Tear_Map logic lives in `puzzle_service.php` (Requirement 12.9).
- `GET api/ghost-quest.php?action=puzzle&exclude=<url>` is added to the file's top doc-comment alongside the existing actions.

### `public/js/puzzledpixels.js`

Mirrors the shape of `ghostbusters.js`:

- IIFE, `'use strict'`, no globals besides `window.PuzzledPixels = { launch, isRunning }`.
- `launch()`:
  1. Refuses to run if `window.GhostBusters && window.GhostBusters.isActive()` is true (Requirement 10.6), and refuses Ghost Busters' own launch while a Puzzled Pixels Round is open (Requirement 10.7) — implemented by `isRunning()` returning true while a Round/overlay exists, checked symmetrically from `ghostbusters.js`'s own launch guard. Because `ghostbusters.js` cannot know about a sibling script that may not have loaded, the mutual exclusion is done defensively: `views.js`'s click delegate checks both `window.GhostBusters && window.GhostBusters.isActive()` and `window.PuzzledPixels && window.PuzzledPixels.isRunning()` before invoking either launcher, and each game's own `launch()` repeats the same check so a direct call is also safe.
  2. Builds the full-view modal overlay (Neo-Brutalist panel, `role="dialog"`, `aria-modal="true"`, focus trap, `Escape` to close and return focus — same pattern as the Ghost Busters pre-game/overlay code), disables page scroll, and fetches `GET api/ghost-quest.php?action=puzzle`.
  3. On `available:false`, shows the "no puzzle picture is ready yet" message with a Close button (Requirement 3.2) and does not build a Board.
  4. On success, loads the one image (`new Image()`/`<img>`, `draggable="false"`, `-webkit-user-drag: none`, `user-select: none`, matching the `game-image-drag-fix` convention already used for other game images), builds the Board (SVG or `<canvas>` outline of the 12 Region polygons from `tear_map`), cuts 12 `<canvas>` Pieces by clipping the loaded image per region polygon (`ctx.clip()` with the polygon path, drawn into a small per-piece canvas sized to that region's bounding box), shuffles with Fisher-Yates, assigns random initial rotation from `{90, 180, 270}`, and distributes 6 Pieces into each of the left/right Trays (top/bottom strips under 720px).
  5. Pointer-event based drag (`pointerdown`/`pointermove`/`pointerup`, `touch-action: none` on Pieces), rotate buttons + `R`/`Shift+R` keys, Snap test against `Region` center within `Snap_Tolerance` (8% of Board width) and 0° rotation, keyboard arrow-key nudge + `Enter`-to-snap for the selected Piece.
  6. Progress counter, elapsed-time counter starting at first interaction, win detection at 12/12, win screen with "Play again" (re-fetches with `exclude=<current image_url>`) and "Close", `aria-live` win announcement, `prefers-reduced-motion` handling for rotation/win animations, "Shuffle again" (re-shuffle + re-rotate unplaced pieces client-side, no new fetch), "Give up" (confirm, then close, no server call).
  7. All server-provided strings (none beyond `image_url`, which is only ever used as an `src`/fetch target, never inserted as text) and all UI-authored strings are set with `textContent`.
- `isRunning()` returns true whenever the overlay/modal is present in the DOM.

### `public/index.html` and `public/css/styles.css`

- New landing section "Puzzled Pixels" placed next to the existing Ghost Busters landing section, ≤3 sentences, stating it gives no credits, with a `data-pp-launch` button labelled "Play Puzzled Pixels" (mirrors the existing `landing-cta landing-cta-ghost` button markup/pattern).
- New `<script src="js/puzzledpixels.js?v=1.0" defer></script>` added after the existing game scripts.
- `views.js`'s existing delegated click handler (the block that currently only checks `data-gb-launch`) gains a `data-pp-launch` branch calling `window.PuzzledPixels.launch()`, with the same busy/disabled guard pattern.
- Every `?v=` bump required by `structure.md` happens in the same change that touches each file: `styles.css`, `views.js`, and `index.html` itself for the new script's initial `?v=1.0`.

## Data Models

No new tables or columns (Requirement 12.3). All data is either read from existing `xit_explainers` / `xit_explainer_versions` columns (`status`, `scenes_json`, `thumbnail_scene_index`) or is ephemeral, generated per request and never persisted.

**Puzzle_Endpoint response (`available: true`)**

```json
{
  "ok": true,
  "data": {
    "available": true,
    "image_url": "uploads/scenes/photosynthesis/v1-scene-3.png",
    "seed": 2866241973,
    "grid_cols": 4,
    "grid_rows": 3,
    "width": 1280,
    "height": 720,
    "tear_map": {
      "regions": [ { "index": 0, "points": [[0,0],[320,0],[318,5], ...] }, ...12 total ],
      "edges": [ { "points": [[320,0],[318,5], ...] }, ... 17 total ]
    }
  }
}
```

**Puzzle_Endpoint response (`available: false`)**

```json
{ "ok": true, "data": { "available": false } }
```

- `seed` is serialized as a JSON number 0–4294967295 (treated as unsigned on the wire; PHP holds it in a signed 63-bit int internally, which covers the full unsigned 32-bit range without overflow).
- `image_url` always matches `SCENE_IMAGE_URL_PATTERN` and is relative (`uploads/scenes/...`), consistent with how `generator_thumbnail_url()` and the rest of the codebase already hand URLs to the browser.
- No explainer id, slug, title, creator, scene index, thumbnail flag, pool listing or pool size is ever included (Requirement 2.6, 2.7), and no email/wallet/session/user id (Requirement 12.2).

**In-memory Round state (client only)**: current `image_url` (used only for the next `exclude`), `tear_map`, per-Piece `{ regionIndex, rotation, snapped, x, y }`, counters (`placedCount`, `rotationSteps`, `elapsedMs`). None of this is sent back to the server (Requirement 9.10).

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system—essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

PBT applies here: `puzzle_tear_map()`, the pool-building logic, and the rotation arithmetic are pure functions over structured inputs (Seeds, grids, image dimensions, DB-row shapes) with a large input space, which is exactly the case PBT is for. UI-only acceptance criteria (layout, ARIA, animation) are left to example-based/manual tests in the Testing Strategy below.

### Prework

Acceptance Criteria Testing Prework:

1.1 Puzzle_Pool built from latest published version's scenes_json
  Thoughts: Pure function of a set of DB rows (title/status/scenes_json/thumbnail_scene_index per explainer). We can construct synthetic rows in-memory (bypassing SQL) and feed them to the pool-merging logic, or test the SQL-dependent `puzzle_pool()` with a DB fixture. The URL-merging/exclusion part is pure and input varies meaningfully (how many explainers, how many scenes, which is the thumbnail).
  Testable: yes - property (on the pure merge/exclude helper); DB wiring itself is an integration test
1.2 Excludes every Scene_Image whose URL equals any Thumbnail_Image URL
  Thoughts: This is the core invariant. For any set of synthetic explainer-version rows, the resulting pool and the resulting thumbnail set must be disjoint.
  Testable: yes - property
1.3 Thumbnail computed with generator_thumbnail_url()/generator_row_thumbnail_index()
  Thoughts: This is an implementation requirement (use these exact functions), verified by code review and by 1.2's property, which would fail if a different thumbnail rule were used. Not independently testable as its own property.
  Testable: no (covered by 1.2)
1.4 Only scenes matching SCENE_IMAGE_URL_PATTERN and present on disk
  Thoughts: For any list of candidate URLs (mix of valid/invalid pattern, mix of existing/missing files), the pool after filtering must contain only pattern-valid URLs, and resolving each must succeed. This is testable with a fake filesystem root.
  Testable: yes - property (pattern filter) / edge-case (missing file during resolution, covered by Requirement 3.4 below)
1.5 Pool has no duplicate URLs
  Thoughts: For any input list of URLs (with repeats), the pool is exactly the set of distinct valid, non-thumbnail URLs.
  Testable: yes - property (subsumed by 1.2's "disjoint from thumbnails" plus a de-duplication check; see Property Reflection)
1.6 Invariant: Puzzle_Pool shares no URL with Thumbnail_Image set
  Thoughts: Same as 1.2, stated as the explicit invariant the requirements name.
  Testable: yes - property (same property as 1.2)
1.7 Reads via PDO prepared statements
  Thoughts: Implementation requirement, verified by code review, not a runtime property.
  Testable: no

2.1-2.8 Endpoint response shape, random selection, exclude handling, fixed grid, dimensions, forbidden fields, Guest/Member access, no side effects
  Thoughts: Response-shape and field-presence checks are testable as properties over synthetic pool/round data (does the returned structure ever contain a forbidden key; does `grid_cols`/`grid_rows` ever differ from 4/3). "Chosen uniformly at random" is not meaningfully property-testable (statistical distribution testing is out of scope and flaky); instead the *support* property is tested: the chosen image is always a pool member, and (2.3) is never the excluded one when ≥2 candidates exist.
  Testable: 2.1/2.4/2.6/2.7 yes - property (shape); 2.2 no (randomness itself, only its support is tested); 2.3 yes - property; 2.5 yes - example (one fixture image, assert width/height match a known file); 2.8 no (access control, example/integration test); 2.9/2.10/2.11 edge-case (method, validation, rate limit)
2.9 Non-GET rejected with existing 405 envelope
  Thoughts: Concrete HTTP behavior, best as an example test exercising ghost_quest_handle() with a POST.
  Testable: yes - example
2.10 Invalid exclude -> 422
  Thoughts: For any string not matching SCENE_IMAGE_URL_PATTERN, the endpoint must 422. Input space (arbitrary strings) is large enough to be a property, but the validation itself is a one-line regex check already covered by existing pattern tests elsewhere; treating it as an edge-case example (a handful of malformed strings) is proportionate.
  Testable: edge-case
2.11 Rate limit 60/10min -> 429
  Thoughts: Exercises `rate_limit_take()`, already covered by its own existing tests; here it's an integration-style example (call the action 61 times, assert the 61st 429s).
  Testable: edge-case

3.1/3.3 Empty pool -> available:false / non-empty -> full Round fields
  Thoughts: For any pool (including the empty pool), `puzzle_pick_round()` returns exactly `{available:false}` when empty and a fully-shaped Round otherwise. This is a property over "pool size" as the varying input.
  Testable: yes - property
3.4 Unreadable chosen file -> try another candidate -> available:false if none remain
  Thoughts: For any pool where an arbitrary subset of files is "unreadable" (simulated via a fake resolver), the function must still return a Round built from a readable candidate if one exists, else available:false. Good property: candidate removal never returns an unreadable file.
  Testable: yes - property
3.2/3.5 UI messages
  Thoughts: UI text/behavior, not a computable property over the service layer.
  Testable: no (UI example test / manual)

4.1 New Seed from CSPRNG each Round
  Thoughts: "Cryptographically secure" is an implementation requirement (use random_int()), not itself a property; what's testable is that repeated calls to puzzle_pick_round() vary the Seed (an example test with a few calls), not a strict property.
  Testable: no (implementation requirement; weak example coverage only)
4.2/4.3 Deterministic Tear_Map from Seed+grid+dimensions, exactly 12 regions in 4x3 row-major order
  Thoughts: For any Seed and any valid (width, height), the generated Tear_Map has exactly 12 regions indexed 0..11 in row-major order. Clear property.
  Testable: yes - property
4.4/4.7 No gap/overlap, full coverage (partition invariant)
  Thoughts: For any Seed and any valid (width, height), the union of the 12 region polygons' areas equals width*height and pairwise intersections have zero area (checked numerically via the shoelace formula on polygon areas, since edges are shared exactly). Strong, high-value property.
  Testable: yes - property
4.5 Straight outer border
  Thoughts: For any Seed and any valid (width, height), every point of every region polygon that lies on the image's outer boundary has a coordinate exactly equal to 0, width or height (no displacement applied to border edges). Clear property.
  Testable: yes - property
4.6 Interior edge displacement bounded to 12% of shorter adjacent cell side
  Thoughts: For any Seed, every interior edge point's perpendicular offset from the straight grid line is <= 0.12 * min(adjacent cell sides). Clear bound-checking property.
  Testable: yes - property
4.8 Determinism: same Seed -> identical Tear_Map
  Thoughts: For any Seed and dimensions, calling puzzle_tear_map() twice yields byte-for-byte equal structures (or equal after normalization). Classic idempotence-style property.
  Testable: yes - property
4.9 Distinct Seeds (sampled) -> at least one differing interior edge
  Thoughts: For any two distinct Seeds (sampled, not exhaustive, over 100 pairs), the resulting Tear_Maps differ in at least one interior edge point. Metamorphic-style property; some theoretical risk of a hash collision in the PRNG but negligible at 32-bit entropy over 100 samples.
  Testable: yes - property
4.10 Endpoint returns Tear_Map edge data for the browser to use directly
  Thoughts: Response-shape requirement, covered by the 2.1/3.3 shape property (tear_map key present and matches the pure function's output).
  Testable: no (covered elsewhere)
4.11 JSON round-trip of Tear_Map
  Thoughts: Textbook round-trip property: for any valid Tear_Map, decode(encode(x)) == x.
  Testable: yes - property

5.1-5.6, 8.1-8.7, 10.x, 11.x Board/UI rendering, Peek_Preview, launch modal, responsiveness
  Thoughts: These are DOM/CSS/ARIA behaviors with no pure input/output function to quantify over. Best covered by manual verification against the acceptance criteria and a few targeted DOM example tests (e.g. a jsdom-based test that the launch button exists with the right attributes), not PBT.
  Testable: no (example/manual, except where noted below)

6.1-6.4 Cutting, Tray split 6/6, Fisher-Yates shuffle, random non-zero starting rotation
  Thoughts: The shuffle and rotation-assignment logic are pure functions over an array of 12 items and can be property-tested independent of the DOM (e.g. a small pure JS/PHP-agnostic helper: "shuffle preserves the multiset of items", "every assigned starting rotation is in {90,180,270}"). Given the project's test suite is PHP/PHPUnit + Eris and the shuffle/rotation live in browser JS with no existing JS test harness (tests/js/ is empty), this is noted as a recommended-but-optional JS property if a JS PBT library is introduced; otherwise covered by manual/example testing.
  Testable: yes - property (if JS PBT tooling is added) / else edge-case
6.5-6.9 Rotate controls, round-trip of 4 clockwise turns, animation/reduced-motion, Tray scrolling
  Thoughts: 6.7 ("four consecutive clockwise Rotation_Steps return to original rotation") is a pure arithmetic property over rotation state (mod 360) and is cheap to test wherever the rotation function lives.
  Testable: 6.7 yes - property; others no (UI/animation)
7.1-7.12 Drag/drop/snap mechanics, Snap_Tolerance, rotation gate, keyboard nudge, Piece never snaps to foreign Region
  Thoughts: 7.12 ("a Piece never snaps into a foreign Region") and the Snap_Tolerance distance check (7.3/7.4) are pure geometric functions of (pieceCenter, regionCenter, rotation, tolerance) and can be tested as properties independent of real pointer events.
  Testable: 7.3/7.4/7.12 yes - property (pure snap-decision function); rest no (pointer/DOM mechanics)
9.1-9.10 Progress, timer, win state, replay exclude, shuffle-again, give-up, no server result
  Thoughts: "Win_State triggers exactly when placedCount reaches 12" is a pure property over a count. The rest (timers, messages, button wiring) are UI behaviors.
  Testable: 9.3 yes - property; rest no (UI/manual)
12.1/12.2 Endpoint returns only pattern-valid, non-thumbnail URLs and no sensitive fields
  Thoughts: Same property as 1.2/1.6 plus the field-shape property from 2.1/2.6/2.7; no new property needed.
  Testable: no (covered elsewhere)
12.3-12.9 No new schema, single image load, no DB/Gemini from the client, textContent usage, thin endpoint
  Thoughts: Architectural/implementation requirements verified by code review and by the absence of forbidden calls (grep-style static check), not runtime properties.
  Testable: no

### Reflection on Redundant Properties

- The 1.2/1.6 "pool disjoint from thumbnails" property and the 1.5 "no duplicates" property are kept as two separate properties: disjointness is about *which* URLs can appear, de-duplication is about *how many times* a URL appears; neither implies the other (a pool could be duplicate-free but still include a thumbnail, or thumbnail-free but list the same URL twice), so they stay distinct rather than merging.
- 4.4 (full coverage) and 4.7 (partition invariant) are the same requirement restated twice in the requirements document; written as one property below.
- 4.2 (exactly 12 regions, row-major 0–11) is folded into the same property as 4.3's grid-shape statement, since testing "12 regions indexed 0-11 in row-major order" already subsumes "a 4×3 grid."
- 2.1/2.6/2.7 (response shape, forbidden fields) are combined into a single "response never leaks forbidden fields and always has exactly the allowed shape" property, since checking the exact key set in one pass covers both the required and the forbidden fields.
- 3.1 and 3.3 are two directions of one property ("available:false iff pool is empty, full Round shape otherwise") and are written as one property.
- 6.7 and 7.12 remain separate: one is about rotation arithmetic in isolation, the other is about snap targeting; they exercise different code paths even though both involve "Pieces and Regions."

### Property 1: Puzzle_Pool excludes every Thumbnail_Image

*For any* set of synthetic published-explainer-version records (each with a `scenes_json` list of scene URLs and an optional chosen thumbnail scene index), the Puzzle_Pool built from that set and the set of Thumbnail_Image URLs computed from the same records SHALL share no URL.

**Validates: Requirements 1.2, 1.6, 12.1**

### Property 2: Puzzle_Pool has no duplicate URLs

*For any* set of synthetic published-explainer-version records, possibly referencing the same Scene_Image URL from more than one record, the Puzzle_Pool built from that set SHALL contain each distinct URL at most once.

**Validates: Requirements 1.5**

### Property 3: Puzzle_Pool contains only pattern-valid URLs

*For any* list of candidate scene URLs (a mix of strings matching and not matching `SCENE_IMAGE_URL_PATTERN`), the Puzzle_Pool built from records referencing that list SHALL contain only URLs that match `SCENE_IMAGE_URL_PATTERN`.

**Validates: Requirements 1.4**

### Property 4: Round availability matches pool emptiness

*For any* Puzzle_Pool (including the empty pool) where every candidate's image file is readable, `puzzle_pick_round()` SHALL return `{available: false}` exactly when the pool is empty, and SHALL return a response containing `image_url`, `seed`, `grid_cols`, `grid_rows`, `width`, `height` and `tear_map` exactly when the pool is non-empty.

**Validates: Requirements 3.1, 3.3**

### Property 5: Unreadable candidates are skipped, not fatal

*For any* Puzzle_Pool and any subset of its entries marked as unreadable, `puzzle_pick_round()` SHALL never return a Round built from an unreadable entry, SHALL return a Round built from some readable entry whenever at least one exists, and SHALL return `{available: false}` only when every entry is unreadable.

**Validates: Requirements 3.4**

### Property 6: Excluded image is never re-chosen when an alternative exists

*For any* Puzzle_Pool of two or more readable entries and any one entry named as `exclude`, `puzzle_pick_round()` SHALL return a Round whose `image_url` differs from `exclude`.

**Validates: Requirements 2.3**

### Property 7: Response contains the allowed fields and never the forbidden ones

*For any* generated Round, the endpoint's `data` object SHALL contain exactly the keys `available`, `image_url`, `seed`, `grid_cols`, `grid_rows`, `width`, `height`, `tear_map` (for `available: true`) or exactly `available` (for `available: false`), and SHALL never contain an explainer id, slug, title, creator id, scene index, thumbnail flag, pool list, pool size, email, wallet value, session token or user id.

**Validates: Requirements 2.1, 2.6, 2.7, 12.2**

### Property 8: Tear_Map always describes a 4x3 grid of 12 regions in row-major order

*For any* Seed and any valid image width and height, `puzzle_tear_map()` SHALL return exactly 12 regions, indexed 0 through 11, ordered so that index equals `row * 4 + col` for `row` in 0..2 and `col` in 0..3.

**Validates: Requirements 4.2, 4.3**

### Property 9: Tear_Map regions partition the image exactly

*For any* Seed and any valid image width and height, the 12 regions produced by `puzzle_tear_map()` SHALL have polygon areas that sum to exactly `width * height`, and every pair of distinct regions SHALL have zero overlapping area.

**Validates: Requirements 4.4, 4.7**

### Property 10: Outer border stays straight

*For any* Seed and any valid image width and height, every point of every region polygon that lies on the image's outer rectangle SHALL have an x-coordinate of exactly 0 or `width`, or a y-coordinate of exactly 0 or `height` — never a value displaced from that boundary.

**Validates: Requirements 4.5**

### Property 11: Interior edge displacement is bounded

*For any* Seed and any valid image width and height, every interior edge point produced by `puzzle_tear_map()` SHALL lie within 12 percent of the shorter side of its two adjacent cells, measured perpendicular to the undisplaced grid line.

**Validates: Requirements 4.6**

### Property 12: Tear_Map generation is deterministic

*For any* Seed and any valid image width and height, calling `puzzle_tear_map()` twice with the same arguments SHALL produce an identical Tear_Map.

**Validates: Requirements 4.8**

### Property 13: Distinct seeds (sampled) yield distinct tear maps

*For any* 100 pairs of distinct random Seeds applied to the same image width and height, `puzzle_tear_map()` SHALL produce Tear_Maps that differ in at least one interior edge point for each pair.

**Validates: Requirements 4.9**

### Property 14: Tear_Map JSON round-trips

*For any* valid Tear_Map produced by `puzzle_tear_map()`, decoding the JSON produced by `puzzle_tear_map_to_json()` with `puzzle_tear_map_from_json()` SHALL produce a Tear_Map equivalent to the original.

**Validates: Requirements 4.11**

### Property 15: Four clockwise rotation steps return a Piece to its original rotation

*For any* starting rotation value, applying the clockwise Rotation_Step function four times in a row SHALL return a value equivalent (mod 360 degrees) to the starting rotation.

**Validates: Requirements 6.7**

### Property 16: A Piece snaps only into its own Region

*For any* Piece/Region index pair, any dropped position, and any rotation, the pure snap-decision function SHALL report a Snap only when the Piece's region index equals the target Region's index, the distance between their centers is within Snap_Tolerance, and the rotation is 0 degrees; it SHALL never report a Snap for a mismatched region index regardless of position or rotation.

**Validates: Requirements 7.3, 7.4, 7.12**

### Property 17: Win_State triggers exactly at full placement

*For any* sequence of placed-piece counts from 0 to 12, the pure win-check function SHALL report Win_State true if and only if the count equals 12.

**Validates: Requirements 9.3**

## Error Handling

- **Invalid `exclude` parameter** (doesn't match `SCENE_IMAGE_URL_PATTERN`): `ApiError(422, 'Invalid request')`, caught by the existing `envelope_handle()` wrapper used by all of `ghost-quest.php` (Requirement 2.10).
- **Non-GET method on `puzzle`**: falls into the existing `405` branch shared by every action in the file (Requirement 2.9).
- **Rate limit exceeded**: `ApiError(429, ...)`, same pattern as `ghost_start()`'s own 429 (Requirement 2.11).
- **Empty pool**: not an error — `envelope_success(['available' => false])` with HTTP 200 (Requirement 3.1).
- **Chosen file unreadable at response time**: handled inside `puzzle_pick_round()` by trying the next candidate; only surfaces as `available: false` if every candidate fails, never as a 5xx (Requirement 3.4).
- **Unexpected server error** (e.g. DB connection failure): bubbles up through the existing `envelope_handle()` try/catch into the standard 500 envelope; the client shows a retry message and keeps the game closed (Requirement 3.5), the same behavior already in place for every other action.
- **Image fails to load in the browser** (network hiccup, corrupt bytes): `puzzledpixels.js` attaches an `onerror` handler to the image load and shows a retry affordance that re-requests a new Round (Requirement 12.6); it never falls back to inserting unescaped content.
- **Script/API unavailable** (e.g. `window.PuzzledPixels` not yet loaded when `views.js` dispatches a click): the delegated handler in `views.js` no-ops exactly as it already does for a missing `window.GhostBusters`, so a slow-loading `defer` script degrades to "button does nothing yet" rather than throwing.

## Testing Strategy

**Dual Testing Approach**: PHPUnit example/integration tests for endpoint wiring, DB-backed pool construction, access control, rate limiting and error responses; PHPUnit + Eris property tests (the project's existing PBT stack, per `composer.json`) for the 17 pure-function properties above, each with a minimum of 100 iterations, tagged with its design property.

**Unit/integration tests** (new files under `tests/`, following existing naming like `GhostQuestEndpointTest.php` / `GhostServiceBoundaryTest.php`):
- `tests/PuzzleServiceDbTest.php` *(group: db)* — `puzzle_pool()` against a real seeded/fixture DB: confirms a creator-chosen (non-first) thumbnail scene is excluded (Requirement 13.2), confirms published-only / latest-version-only filtering.
- `tests/PuzzleQuestEndpointTest.php` — `puzzle_quest_handle()`-style direct calls (mirroring `GhostQuestEndpointTest.php`'s approach of calling the handler function directly with fake `$query`/method/user-id-callable) covering: 405 on non-GET, 422 on a malformed `exclude`, 429 after the limit, the `available:false` shape with an empty pool, and that the forbidden fields (2.6/2.7, 13.6) never appear in a real response.
- `tests/PuzzleServiceBoundaryTest.php` — pure-function edge cases that don't need 100 iterations: zero-area image, 1x1 pixel image, pool with exactly one entry (exclude is ignored per 2.3's "two or more" condition).
- Existing `tests/DeployDocsTest.php`-style check: confirm `DEPLOY.md` needs no edit (Requirement 13.8) is satisfied by inspection; no new test required since the feature adds no schema/cron/config.

**Property tests** (new files under `tests/`, one per property or grouped like the existing `CreditServiceProperty*Test.php` series), each using `Eris\Generators` and `Eris\TestTrait` with `limitTo(100)`, each test method's doc-comment tagged:
`Feature: puzzled-pixels, Property N: <property text>`

- `tests/PuzzlePoolThumbnailExclusionPropertyTest.php` → Property 1
- `tests/PuzzlePoolDedupePropertyTest.php` → Property 2
- `tests/PuzzlePoolUrlPatternPropertyTest.php` → Property 3
- `tests/PuzzleRoundAvailabilityPropertyTest.php` → Property 4
- `tests/PuzzleRoundSkipsUnreadablePropertyTest.php` → Property 5
- `tests/PuzzleRoundExcludePropertyTest.php` → Property 6
- `tests/PuzzleResponseShapePropertyTest.php` → Property 7
- `tests/PuzzleTearMapGridShapePropertyTest.php` → Property 8
- `tests/PuzzleTearMapPartitionPropertyTest.php` → Property 9
- `tests/PuzzleTearMapBorderPropertyTest.php` → Property 10
- `tests/PuzzleTearMapDisplacementBoundPropertyTest.php` → Property 11
- `tests/PuzzleTearMapDeterminismPropertyTest.php` → Property 12
- `tests/PuzzleTearMapSeedVariationPropertyTest.php` → Property 13
- `tests/PuzzleTearMapJsonRoundTripPropertyTest.php` → Property 14
- `tests/PuzzleRotationRoundTripPropertyTest.php` → Property 15 (pure rotation helper extracted into `puzzle_service.php` or a tiny shared constant/function so PHP can test the same arithmetic the JS uses; the JS implementation mirrors it 1:1)
- `tests/PuzzleSnapDecisionPropertyTest.php` → Property 16 (pure snap-decision helper, implemented once in PHP for testability and ported to the equivalent JS logic in `puzzledpixels.js`)
- `tests/PuzzleWinStatePropertyTest.php` → Property 17

Generators needed: `Generators::choose()` for seeds/dimensions/counts, `Generators::elements()`/`Generators::seq()` for building synthetic pool records and URL lists, following the same generator style already used in `GhostWavesClearableTest.php` and the `CreditServiceProperty*Test.php` files.

**Not covered by PBT, by design** (per the requirements-first workflow's PBT applicability rules): DOM rendering, ARIA/focus-trap behavior, responsive layout breakpoints, animation/`prefers-reduced-motion` handling, Peek_Preview docking, and the Neo-Brutalist visual styling (Requirements 5, 8, 10, 11 and the UI parts of 6, 7, 9). These are verified by manual QA against the acceptance criteria and, where practical, lightweight DOM example tests; `tests/js/` exists in the project but is currently empty, so introducing JS-level example tests for `puzzledpixels.js` is left as an implementation-time decision rather than a hard requirement of this design.
