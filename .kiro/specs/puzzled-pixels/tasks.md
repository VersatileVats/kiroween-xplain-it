# Implementation Plan: Puzzled Pixels

> **Superseded by puzzled-pixels-rewards.** The spec `.kiro/specs/puzzled-pixels-rewards/` replaces these statements of the original spec:
>
> - The scope note that the game gives no credits and writes no wallet, ledger, activity or leaderboard data, and the landing text in `public/index.html` that says the game "gives no credits". This also covers the Overview line "The feature adds no schema, no Gemini call and no credit, ledger or wallet writes" (the no-credit and no-schema parts).
> - Requirement 2.8 (the Puzzle_Endpoint makes no wallet, ledger or activity change).
> - Requirement 9.10 (the Puzzle_UI sends no result to the server).
> - Requirement 12.3 (no new database table) and Requirement 13.8 (`DEPLOY.md` needs no change).
> - The "Rewards" open question, which the new spec answers.
>
> Tasks that implement these statements are historical. All other tasks remain in force.

## Overview

The design names PHP (server) and browser JavaScript, so no language question applies. The plan builds the pure server helpers first (Tear_Map, rotation, snap, win checks), then pool and round selection, then the thin `puzzle` action in `api/ghost-quest.php`. After a checkpoint it builds the browser game, wires the launch button and landing section, applies the cache-busting bumps, and adds a manual QA checklist for UI and touch behavior.

Notes on conventions:
- Tests use PHPUnit plus Eris, like the existing `tests/CreditServiceProperty*Test.php` files. Each property test runs at least 100 iterations and carries the doc-comment tag `Feature: puzzled-pixels, Property N: <text>`.
- Rotation, snap and win logic are written once as pure PHP helpers in `api/lib/puzzle_service.php` so they can be property-tested. `public/js/puzzledpixels.js` mirrors them one to one.
- The feature adds no schema, no Gemini call and no credit, ledger or wallet writes.

## Tasks

- [x] 1. Build the pure Puzzle_Service helpers
  - [x] 1.1 Create `api/lib/puzzle_service.php` with Seed, Tear_Map and JSON helpers
    - Add `puzzle_rng(int $seed): callable` (deterministic xorshift32, no `mt_rand`/`random_bytes`)
    - Add `puzzle_tear_map(int $seed, int $gridCols, int $gridRows, int $width, int $height): array` returning 12 row-major regions (`index`, `points`) and the 17 shared interior `edges`. Each interior edge is built once, split into about 6 segments, displaced perpendicular to the grid line by at most 12% of the shorter adjacent cell side. Outer border edges stay straight. Neighboring regions reuse the same edge polyline (one forward, one reversed).
    - Add `puzzle_tear_map_to_json()` and `puzzle_tear_map_from_json()`
    - Follow the file header and `declare(strict_types=1)` style of `api/lib/ghost_service.php`
    - _Requirements: 4.2, 4.3, 4.4, 4.5, 4.6, 4.8, 4.10, 4.11, 12.3, 12.8, 12.9_

  - [x] 1.2 Add pure rotation, snap and win helpers to `api/lib/puzzle_service.php`
    - `puzzle_rotate(int $degrees, int $steps): int` (clockwise quarter turns, result mod 360; negative steps turn counter-clockwise)
    - `puzzle_snap_decision(int $pieceIndex, int $regionIndex, float $distance, int $rotation, float $tolerance): bool` (true only when indexes match, the distance is within tolerance and rotation is 0)
    - `puzzle_snap_tolerance(float $boardWidth): float` (8% of Board width)
    - `puzzle_is_win(int $placedCount): bool` (true only at 12)
    - _Requirements: 6.5, 6.6, 6.7, 7.3, 7.4, 7.12, 9.3_

  - [ ]* 1.3 Write property test for grid shape
    - **Property 8: Tear_Map always describes a 4x3 grid of 12 regions in row-major order**
    - File: `tests/PuzzleTearMapGridShapePropertyTest.php`
    - **Validates: Requirements 4.2, 4.3**

  - [ ]* 1.4 Write property test for the partition invariant
    - **Property 9: Tear_Map regions partition the image exactly**
    - File: `tests/PuzzleTearMapPartitionPropertyTest.php` (shoelace area sum equals width*height, pairwise overlap is zero)
    - **Validates: Requirements 4.4, 4.7**

  - [ ]* 1.5 Write property test for the straight outer border
    - **Property 10: Outer border stays straight**
    - File: `tests/PuzzleTearMapBorderPropertyTest.php`
    - **Validates: Requirements 4.5**

  - [ ]* 1.6 Write property test for the displacement bound
    - **Property 11: Interior edge displacement is bounded**
    - File: `tests/PuzzleTearMapDisplacementBoundPropertyTest.php`
    - **Validates: Requirements 4.6**

  - [ ]* 1.7 Write property test for determinism
    - **Property 12: Tear_Map generation is deterministic**
    - File: `tests/PuzzleTearMapDeterminismPropertyTest.php`
    - **Validates: Requirements 4.8**

  - [ ]* 1.8 Write property test for seed variation
    - **Property 13: Distinct seeds (sampled) yield distinct tear maps**
    - File: `tests/PuzzleTearMapSeedVariationPropertyTest.php` (100 pairs of distinct Seeds)
    - **Validates: Requirements 4.9**

  - [ ]* 1.9 Write property test for the JSON round trip
    - **Property 14: Tear_Map JSON round-trips**
    - File: `tests/PuzzleTearMapJsonRoundTripPropertyTest.php`
    - **Validates: Requirements 4.11**

  - [ ]* 1.10 Write property test for rotation round trip
    - **Property 15: Four clockwise rotation steps return a Piece to its original rotation**
    - File: `tests/PuzzleRotationRoundTripPropertyTest.php`
    - **Validates: Requirements 6.7**

  - [ ]* 1.11 Write property test for the snap decision
    - **Property 16: A Piece snaps only into its own Region**
    - File: `tests/PuzzleSnapDecisionPropertyTest.php`
    - **Validates: Requirements 7.3, 7.4, 7.12**

  - [ ]* 1.12 Write property test for the win state
    - **Property 17: Win_State triggers exactly at full placement**
    - File: `tests/PuzzleWinStatePropertyTest.php`
    - **Validates: Requirements 9.3**

- [x] 2. Implement pool building and round selection
  - [x] 2.1 Implement `puzzle_pool()` and `puzzle_resolve_image()` in `api/lib/puzzle_service.php`
    - Require `generator_service.php` and `media.php`
    - Extract a pure helper (for example `puzzle_pool_from_rows(array $rows): array`) that takes version rows (`scenes_json`, `thumbnail_scene_index`), keeps only URLs matching `SCENE_IMAGE_URL_PATTERN`, removes each row's thumbnail via `generator_thumbnail_url()` and `generator_row_thumbnail_index()`, removes any URL that is a thumbnail of any row, and de-duplicates
    - `puzzle_pool(PDO $pdo)` runs one prepared SELECT for the latest published version of each published explainer and passes the rows to the helper
    - `puzzle_resolve_image()` joins `media_web_root()` with the relative URL, checks `is_file()` and reads size with `getimagesize()`, returning null when unreadable
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 12.1, 12.3_

  - [x] 2.2 Implement `puzzle_pick_round()` in `api/lib/puzzle_service.php`
    - Signature `puzzle_pick_round(PDO $pdo, ?string $exclude, ?string $webRoot = null, ?callable $resolver = null, ?array $poolOverride = null)` so tests can inject a pool and a fake resolver
    - Remove `$exclude` only when two or more candidates exist, pick with `random_int()`, drop unreadable candidates and retry, return `['available' => false]` when none remain
    - On success create a Seed with `random_int(0, 0x7FFFFFFF)` and return exactly `available`, `image_url`, `seed`, `grid_cols` (4), `grid_rows` (3), `width`, `height`, `tear_map`
    - Return no explainer id, slug, title, creator, scene index, thumbnail flag, pool list or pool size
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 3.1, 3.3, 3.4, 4.1, 4.10, 12.2_

  - [ ]* 2.3 Write property test for thumbnail exclusion
    - **Property 1: Puzzle_Pool excludes every Thumbnail_Image**
    - File: `tests/PuzzlePoolThumbnailExclusionPropertyTest.php` (include creator-chosen non-first thumbnail indexes)
    - **Validates: Requirements 1.2, 1.6, 12.1**

  - [ ]* 2.4 Write property test for de-duplication
    - **Property 2: Puzzle_Pool has no duplicate URLs**
    - File: `tests/PuzzlePoolDedupePropertyTest.php`
    - **Validates: Requirements 1.5**

  - [ ]* 2.5 Write property test for URL pattern filtering
    - **Property 3: Puzzle_Pool contains only pattern-valid URLs**
    - File: `tests/PuzzlePoolUrlPatternPropertyTest.php`
    - **Validates: Requirements 1.4**

  - [ ]* 2.6 Write property test for round availability
    - **Property 4: Round availability matches pool emptiness**
    - File: `tests/PuzzleRoundAvailabilityPropertyTest.php`
    - **Validates: Requirements 3.1, 3.3**

  - [ ]* 2.7 Write property test for skipping unreadable candidates
    - **Property 5: Unreadable candidates are skipped, not fatal**
    - File: `tests/PuzzleRoundSkipsUnreadablePropertyTest.php` (fake resolver marks a random subset unreadable)
    - **Validates: Requirements 3.4**

  - [ ]* 2.8 Write property test for the exclude parameter
    - **Property 6: Excluded image is never re-chosen when an alternative exists**
    - File: `tests/PuzzleRoundExcludePropertyTest.php`
    - **Validates: Requirements 2.3**

  - [ ]* 2.9 Write property test for the response shape
    - **Property 7: Response contains the allowed fields and never the forbidden ones**
    - File: `tests/PuzzleResponseShapePropertyTest.php` (exact key set for both `available` states)
    - **Validates: Requirements 2.1, 2.6, 2.7, 12.2**

  - [ ]* 2.10 Write unit tests for pool and boundary cases
    - `tests/PuzzleServiceDbTest.php` (group `db`): published-only and latest-version-only filtering, creator-chosen non-first thumbnail excluded
    - `tests/PuzzleServiceBoundaryTest.php`: 1x1 image, single-entry pool ignores `exclude`, empty pool returns `available: false`
    - _Requirements: 1.1, 1.2, 2.3, 3.1, 13.2, 13.3, 13.5_

- [x] 3. Add the `puzzle` action to the endpoint
  - [x] 3.1 Extend `api/ghost-quest.php`
    - Add `'puzzle' => 'GET'` to the allowed-methods map and the action to the top doc-comment
    - Add the `puzzle` branch: validate optional `exclude` against `SCENE_IMAGE_URL_PATTERN` (422 on mismatch), rate limit with `rate_limit_take()` at 60 per 600 seconds keyed by user id or client IP (429 when exceeded), then return `envelope_success(puzzle_pick_round($pdo, $exclude, null))`
    - Guests and Members are both allowed, and the action makes no wallet, ledger, activity, leaderboard or Gemini change
    - Keep the endpoint thin; all logic stays in `puzzle_service.php`
    - _Requirements: 2.1, 2.8, 2.9, 2.10, 2.11, 12.5, 12.8, 12.9_

  - [ ]* 3.2 Write endpoint tests
    - File: `tests/PuzzleQuestEndpointTest.php`, calling the handler directly like `GhostQuestEndpointTest.php`
    - Cover 405 on non-GET, 422 on malformed `exclude`, 429 after 60 requests, `available: false` with an empty pool, no forbidden fields in a real response, and Guest access
    - _Requirements: 2.8, 2.9, 2.10, 2.11, 3.1, 13.6, 13.7_

  - [ ]* 3.3 Write a static check that the new files contain no Gemini call
    - File: `tests/PuzzleNoGeminiTest.php`: assert `api/lib/puzzle_service.php` and the `puzzle` branch do not reference `gemini_client` or `gemini_`, and that `puzzledpixels.js` calls only `api/ghost-quest.php`
    - _Requirements: 12.5, 12.8_

- [x] 4. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 5. Build the browser game
  - [x] 5.1 Create `public/js/puzzledpixels.js` core flow
    - IIFE with `'use strict'` exposing `window.PuzzledPixels = { launch, isRunning }`
    - `launch()` refuses to run while `window.GhostBusters && window.GhostBusters.isActive()`; builds a full-view modal (`role="dialog"`, `aria-modal="true"`, focus trap, `Escape` closes and returns focus to the launch control, page scroll locked); fetches `api/ghost-quest.php?action=puzzle`
    - Handle `available: false` (message plus Close button), server error (retry message, game stays closed) and image load failure (retry button requesting a new Round)
    - Load the image once with `draggable="false"`, draw the Board outline from `tear_map` (no picture content), cut 12 Pieces by clipping the loaded image per region polygon, Fisher-Yates shuffle, assign starting rotations from 90/180/270, place 6 Pieces in each Tray
    - Set all text with `textContent`, never `innerHTML`
    - _Requirements: 3.2, 3.5, 5.1, 5.2, 5.3, 5.6, 6.1, 6.2, 6.3, 6.4, 6.9, 10.3, 10.4, 10.5, 10.6, 12.4, 12.5, 12.6, 12.7_

  - [x] 5.2 Add drag, rotate, snap and keyboard handling to `public/js/puzzledpixels.js`
    - Pointer-event drag with `touch-action: none`, native drag and text selection disabled, piece lifted while dragged
    - Rotate and rotate-back buttons plus `R` and `Shift+R`, using the same arithmetic as `puzzle_rotate()`, with CSS transform animation and `prefers-reduced-motion` support
    - Snap decision mirroring `puzzle_snap_decision()` with tolerance 8% of Board width; show a "needs turning" hint for a close drop with wrong rotation; return a piece dropped outside the game view to its Tray; ignore input on snapped pieces
    - Keyboard: arrow keys move a selected Piece by 10 px, `Enter` tries a Snap
    - _Requirements: 6.5, 6.6, 6.7, 6.8, 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10, 7.11, 7.12_

  - [x] 5.3 Add reference preview, progress, win and controls to `public/js/puzzledpixels.js`
    - Peek_Preview labeled "Reference" that never overlaps the Board, can be enlarged by tap or click and dismissed by tap, click or `Escape`, with accessible name on the game view
    - "N / 12 placed" progress, elapsed timer starting at first interaction, rotation step count
    - Win_State mirroring `puzzle_is_win()`: show finished picture, time and rotation steps, `aria-live` announcement, "Play again" (fetch with `exclude=<image_url>`) and "Close"; static highlight under `prefers-reduced-motion`
    - "Shuffle again" (re-shuffle and re-rotate unplaced pieces, no new request) and "Give up" (confirm, close, no server call)
    - Rescale Board and Pieces on viewport resize, keeping snapped pieces in place and free pieces inside the game view
    - Send no result to the server on win or give up
    - _Requirements: 8.1, 8.2, 8.3, 8.6, 8.7, 9.1, 9.2, 9.3, 9.4, 9.5, 9.6, 9.7, 9.8, 9.9, 9.10, 11.8_

  - [x] 5.4 Add Puzzled Pixels styles to `public/css/styles.css`
    - Neo-Brutalist Board, Pieces (thick outline, offset shadow, raised shadow while dragging), Trays, Peek_Preview frame, overlay and landing section styles using existing design tokens
    - Three-column layout at 720 px and wider; below 720 px the Board is full width with Trays as horizontal strips above and below and the Peek_Preview docked above the Board
    - Controls at least 44 by 44 px, text contrast at least 4.5 to 1, no horizontal page scroll from 320 px, `prefers-reduced-motion` rules, `-webkit-user-drag: none` and `user-select: none` on game images
    - _Requirements: 5.4, 6.8, 6.9, 8.4, 8.5, 9.7, 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 11.7_

- [x] 6. Wire the launch button, landing section and cache busting
  - [x] 6.1 Update `public/index.html`
    - Add a "Puzzled Pixels" landing section next to the Ghost Busters section: at most 3 sentences, states that it gives no credits, with a button carrying `data-pp-launch` and accessible label "Play Puzzled Pixels" (follow the existing `landing-cta landing-cta-ghost` markup pattern)
    - Add `<script src="js/puzzledpixels.js?v=1.0" defer></script>` after the existing game scripts
    - _Requirements: 10.1, 10.2, 10.8_

  - [x] 6.2 Add the launch branch and mutual exclusion
    - In `public/js/views.js`, extend the delegated click handler with a `data-pp-launch` branch calling `window.PuzzledPixels.launch()`, checking `window.GhostBusters.isActive()` and `window.PuzzledPixels.isRunning()` first, and no-op when `window.PuzzledPixels` is missing
    - In `public/js/ghostbusters.js`, refuse to launch and disable its launch controls while `window.PuzzledPixels && window.PuzzledPixels.isRunning()`; disable the Puzzled Pixels launch button with a short explanation while a Ghost Busters Run is active
    - _Requirements: 10.3, 10.6, 10.7_

  - [x] 6.3 Bump cache-busting versions in `public/index.html`
    - Read the current `?v=` values first, then bump by 0.1 only the files changed by this feature: `css/styles.css`, `js/views.js` and `js/ghostbusters.js`
    - Keep `js/puzzledpixels.js` at its initial `?v=1.0`
    - Do any later edit to these files with another 0.1 bump in the same change
    - _Requirements: 10.8, 10.9_

- [x] 7. Add the manual QA checklist
  - [x] 7.1 Create `devlogs/puzzled-pixels-manual-qa.md`
    - Checklist for UI behavior that is not covered by automated tests, each item tied to a requirement:
      - Mouse, touch and pen drag, no page scroll while dragging on touch, no native image drag or text selection (7.1, 7.9, 7.10)
      - Rotate buttons, `R` and `Shift+R`, keyboard arrow nudge and `Enter` snap (6.5, 6.6, 7.11)
      - Wrong-rotation hint, drop outside game view returns the Piece to its Tray, snapped Pieces ignore input (7.4, 7.6, 7.8)
      - Board shows no picture content before pieces snap (5.6)
      - Peek_Preview always visible, enlarge and dismiss with tap, click and `Escape` (8.1, 8.2, 8.7)
      - Layout at 320, 719, 720 and 1280 px widths, resize mid-Round, controls at least 44 px, no horizontal scroll (11.3, 11.4, 11.5, 11.6, 11.8)
      - `prefers-reduced-motion` on and off (6.8, 9.7)
      - Focus trap, `Escape` closes and returns focus, screen reader win announcement (10.4, 9.6)
      - Win screen, "Play again" gives a different image when the pool has two or more images, "Shuffle again", "Give up" (9.4, 9.5, 9.8, 9.9)
      - Empty pool message and server-error retry (3.2, 3.5)
      - Ghost Busters and Puzzled Pixels cannot run at the same time (10.6, 10.7)
      - Guest and Member play, and no wallet or ledger change after a win (2.8, 9.10)
      - Safari and Chrome on desktop plus one phone browser
    - _Requirements: 2.8, 3.2, 3.5, 5.6, 6.5, 6.6, 6.8, 7.1, 7.4, 7.6, 7.8, 7.9, 7.10, 7.11, 8.1, 8.2, 8.7, 9.4, 9.5, 9.6, 9.7, 9.8, 9.9, 9.10, 10.4, 10.6, 10.7, 11.3, 11.4, 11.5, 11.6, 11.8_

- [x] 8. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional test sub-tasks and can be skipped for a faster MVP.
- Each task references the requirements it covers.
- Property tests validate the 17 correctness properties in `design.md`. UI, ARIA, layout and animation behavior is covered by the manual checklist in task 7.1.
- `DEPLOY.md` needs no change, because the feature adds no schema, cron job or configuration value (Requirement 13.8).

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1"] },
    { "id": 1, "tasks": ["1.2"] },
    { "id": 2, "tasks": ["1.3", "1.4", "1.5", "1.6", "1.7", "1.8", "1.9", "1.10", "1.11", "1.12", "2.1"] },
    { "id": 3, "tasks": ["2.2"] },
    { "id": 4, "tasks": ["2.3", "2.4", "2.5", "2.6", "2.7", "2.8", "2.9", "2.10", "3.1"] },
    { "id": 5, "tasks": ["3.2", "3.3"] },
    { "id": 6, "tasks": ["4"] },
    { "id": 7, "tasks": ["5.1", "5.4"] },
    { "id": 8, "tasks": ["5.2"] },
    { "id": 9, "tasks": ["5.3"] },
    { "id": 10, "tasks": ["6.1", "6.2"] },
    { "id": 11, "tasks": ["6.3"] },
    { "id": 12, "tasks": ["7.1"] },
    { "id": 13, "tasks": ["8"] }
  ]
}
```
