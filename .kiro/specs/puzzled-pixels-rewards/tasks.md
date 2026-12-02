# Implementation Plan: Puzzled Pixels Rewards

## Overview

This plan adds server-verified scoring and credit rewards to Puzzled Pixels. It starts with the additive migration and registrations, then builds the pure rules, the database-backed Round functions, the leaderboard board and the thin endpoint actions. After a checkpoint it changes the browser script, the leaderboard and ledger scripts, the landing text, cache-busting values, steering files and the old spec. Implementation language is PHP 8.x (backend) and JavaScript (frontend), matching the design. Property tests use Eris, as in `tests/GhostRewardIdempotencyPropertyTest.php`.

## Tasks

- [x] 1. Add the Puzzle Rounds table and register it in the docs
  - [x] 1.1 Create the migration and mirror it in the schema
    - Create `sql/migrations/007_puzzle_rounds.sql` with `CREATE TABLE IF NOT EXISTS xit_puzzle_rounds` exactly as in the design Data Models (columns, unique token key, `idx_puzzle_rounds_user_ended`, `idx_puzzle_rounds_daily`, FK with `ON DELETE CASCADE`, CHECKs for `status` and `credits_awarded` 0 to 3, `image_url VARCHAR(255)`)
    - Append the same DDL to `sql/schema.sql` with a "mirrors migration 007" comment, as done for 005 and 006
    - Change no existing table
    - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5, 13.6, 13.12_

  - [x] 1.2 List migration 007 in the import order docs
    - Add `sql/migrations/007_puzzle_rounds.sql` after 006 in `sql/README.md` and in `manual_import_sql` of `deploy/bundle-manifest.json`
    - Extend `tests/DeployDocsTest.php` to assert 007 comes after 006 in both files
    - Leave `DEPLOY.md` unchanged
    - _Requirements: 13.9, 13.11, 15.16_

  - [ ]* 1.3 Write the migration idempotency test
    - Create `tests/MigrationPuzzleRoundsIdempotencyTest.php`, copied from the 006 test pattern
    - Run the migration twice without error, check no other table changes, check the CHECK constraints reject a bad `status` and a `credits_awarded` of 4
    - _Requirements: 13.1, 13.3, 13.4_

- [x] 2. Register the entry type and the activity event
  - [x] 2.1 Add `puzzle_reward` to the registries
    - In `api/lib/entry_types.php` add `entry_type_register('puzzle_reward');` after `quest_reward`
    - In `api/lib/activity_service.php` add `'puzzle_reward'` to `ACTIVITY_EVENT_TYPES`
    - _Requirements: 10.2, 11.1_

  - [ ]* 2.2 Write unit tests for the registrations
    - Assert `entry_type_is_registered('puzzle_reward')` and that `activity_record(..., 'puzzle_reward', ...)` succeeds
    - _Requirements: 10.2, 11.1_

- [x] 3. Add the pure rotation functions to the Puzzle Service
  - [x] 3.1 Implement `puzzle_start_rotations` and `puzzle_minimum_turns`
    - In `api/lib/puzzle_service.php` add `PUZZLE_ROTATION_SEED_SALT`, `PUZZLE_START_ROTATION_CHOICES`, `puzzle_start_rotations(int $seed)` using its own `puzzle_rng` stream, and `puzzle_minimum_turns(array $startRotations)`
    - Throw `InvalidArgumentException` for any rotation outside 0, 90, 180, 270
    - Add no Gemini call
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 14.6_

  - [ ]* 3.2 Write property test for start rotations
    - Create `tests/PuzzleStartRotationsPropertyTest.php`
    - **Property 1: Start rotations are deterministic and valid**
    - **Validates: Requirements 2.1, 2.2, 2.4, 2.7, 2.8**

  - [ ]* 3.3 Write property test for minimum turns
    - Add to `tests/PuzzleStartRotationsPropertyTest.php`
    - **Property 2: Minimum turns equals the per-piece sum and stays in range**
    - **Validates: Requirements 2.3, 2.9**

- [x] 4. Add the pure scoring rules to the Puzzle Round Service
  - [x] 4.1 Create `api/lib/puzzle_round_service.php` with constants and pure functions
    - Define the constants from the design (`PUZZLE_MIN_ELAPSED`, `PUZZLE_EXPIRE_AFTER`, score and tier constants, `PUZZLE_DAILY_CAP`, and the rest)
    - Implement `puzzle_compute_score`, `puzzle_validate_finish`, `puzzle_reward_for_score`, `puzzle_apply_daily_cap` (with `max(0, ...)`) and `puzzle_finish_outcome`
    - Require the helper files listed in the design
    - _Requirements: 5.1, 5.4, 6.5, 6.6, 8.1, 8.2, 8.3, 8.4, 9.4, 4.10, 12.4, 14.7_

  - [ ]* 4.2 Write property test for the score formula
    - Create `tests/PuzzleRoundServicePureTest.php`
    - **Property 3: Score follows the formula and stays within bounds**
    - **Validates: Requirements 5.1, 5.4, 5.5, 5.7**

  - [ ]* 4.3 Write property test for score monotonicity
    - **Property 4: Score never rises when a penalty input grows**
    - **Validates: Requirements 5.6**

  - [ ]* 4.4 Write property test for finish validation order
    - **Property 5: Finish validation follows the decision order**
    - **Validates: Requirements 6.5, 6.6, 6.7**

  - [ ]* 4.5 Write property test for reward tiers
    - **Property 6: Reward tier mapping is correct and monotonic**
    - **Validates: Requirements 8.1, 8.2, 8.3, 8.4, 8.7, 8.8, 8.9**

  - [ ]* 4.6 Write property test for the daily cap
    - **Property 7: Daily cap trims the payout to the remaining allowance**
    - **Validates: Requirements 9.1, 9.2, 9.3, 9.4, 9.6**

  - [ ]* 4.7 Write property test for a day of finishes
    - **Property 8: A day of finishes never pays more than the cap**
    - **Validates: Requirements 9.7**

  - [ ]* 4.8 Write property test for the finish outcome mapping
    - **Property 9: Every finish outcome has exactly one consistent status and reason**
    - **Validates: Requirements 4.10, 4.11, 6.4, 12.4**

  - [ ]* 4.9 Write boundary unit tests for the pure rules
    - Create `tests/PuzzleRoundServiceTest.php` with `puzzle_validate_finish` at 19, 20, 1800 and 1801 seconds and turns equal to and one below the minimum
    - Tiers at 599, 600, 849 and 850, `puzzle_apply_daily_cap` for paid-today 0 to 12, and the score floor of 100
    - _Requirements: 15.2, 15.3, 15.4, 15.5, 15.6_

- [x] 5. Add the database-backed Round functions
  - [x] 5.1 Implement `puzzle_round_start`
    - Call `puzzle_pick_round`, return `['available' => false]` with no row for an empty pool
    - Derive rotations and minimum turns, delete the same Member's open Rounds older than 1800 s and open Guest_Rounds older than 24 hours (`LIMIT 100`), insert the row with `random_bytes(32)` token (prepared statements, `started_at` from the database default)
    - Return the pick array plus `round_id` and `start_rotations`, never `minimum_turns`
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.9, 1.10, 1.11, 2.4, 14.2_

  - [x] 5.2 Implement `puzzle_round_finish` and `puzzle_paid_today`
    - One transaction: lock the Round row (with `TIMESTAMPDIFF` elapsed), return 404 for unknown, foreign or Guest-vs-Member Rounds with one shared message, return 409 for a closed Round
    - Validate, compute the score, and for a valid Member Round lock the wallet, read the paid-today sum with a locking read, trim by the cap, then `credit_apply` with key `puzzle_reward:<round row id>` and `activity_record('puzzle_reward', ..., 'Puzzled Pixels score N', ..., credits)`
    - Add an explicit defensive check in the payout path: before paying, read the user's `email_verified_at` and, if it is NULL or the user is missing, pay 0 credits and write no ledger or activity row (the Round still closes as `finished`), instead of relying only on sessions existing for verified users
    - Update the Round row with `AND status = 'open'` and throw 409 if `rowCount() !== 1`
    - A Guest_Round returns reason `guest` for any caller; ignore client-supplied score, time and rotations
    - On `ApiError` roll back and rethrow, on other `Throwable` roll back, call `app_log('puzzle', 'finish_failed', ['error' => get_class($e)])` without the Round_Id, and throw `ApiError(500)` leaving the Round open
    - _Requirements: 4.3, 4.4, 4.5, 4.6, 4.7, 4.9, 4.10, 4.11, 5.2, 5.3, 6.1, 6.2, 6.3, 6.4, 8.5, 8.6, 9.2, 9.3, 9.5, 10.1, 10.3, 10.4, 10.5, 10.6, 10.7, 10.9, 11.2, 11.5, 14.3, 14.4_

  - [x] 5.3 Implement `puzzle_round_abandon`
    - Same lookup, ownership, 404 and 409 rules as finish
    - Set `status = 'abandoned'`, `score = 0`, `credits_awarded = 0`, `ended_at = NOW()` with `AND status = 'open'` inside a transaction, and write no wallet, ledger or activity data
    - _Requirements: 7.2, 7.3, 7.5_

  - [ ]* 5.4 Write property test for repeated finish payout
    - Create `tests/PuzzleRoundPayoutPropertyTest.php` (group `db`, extends `CreditTestCase`, fewer iterations)
    - **Property 10: Repeated finish pays once and the wallet reconciles**
    - **Validates: Requirements 4.7, 4.9, 10.1, 10.5, 10.6, 10.8**

  - [ ]* 5.5 Write database tests for the Round service
    - Extend `tests/PuzzleRoundServiceTest.php` (group `db`) for: Guest, invalid, expired (set `started_at` back with SQL) and abandoned Rounds write no ledger or activity row; foreign and Guest-caller 404; Guest_Round reason `guest` for Guest and Member callers; repeated finish returns 409 with no change; cleaned-up Round returns 404; the daily cap across several finishes with a trimmed last payout and `daily_cap` with 0 allowance
    - Test the defensive verified-email check (an unverified user's valid Round pays 0 and writes no ledger or activity row), rollback on payout failure with the Round left open, the activity row (`amount` credits, title "Puzzled Pixels score N"), and that `puzzle_round_start` stores seed and minimum turns, returns no `minimum_turns`, creates no row for an empty pool and runs both cleanups (Member 30 minutes, Guest 24 hours, at most 100)
    - Add a concurrency test of two parallel finishes paying once, modeled on `GhostConcurrencyTest.php`
    - Verify that the existing GET action `puzzle` creates no Round_Record
    - _Requirements: 1.2, 1.4, 1.9, 1.10, 1.11, 1.12, 4.4, 4.5, 4.6, 4.7, 4.11, 6.4, 7.5, 8.5, 8.6, 9.3, 9.5, 10.3, 10.4, 10.7, 11.2, 15.7, 15.8, 15.9, 15.10, 15.13, 15.14, 15.15, 15.17_

  - [ ]* 5.6 Write the Gemini-free static check
    - Add a test, similar to `GeminiSearchRemovedTest.php`, that asserts `puzzle_service.php` and `puzzle_round_service.php` do not reference the Gemini client
    - _Requirements: 10.9, 14.6_

- [x] 6. Add the puzzles leaderboard board
  - [x] 6.1 Implement the board in `api/lib/leaderboard_service.php`
    - Add `leaderboard_puzzles_base_sql()` (finished, non-Guest Rounds of today, `NOT EXISTS` best-per-Member pattern) and `leaderboard_puzzles($pdo, $limit)` limited to 10 and ordered by score, earlier `ended_at`, username
    - Add a `puzzles` branch to `leaderboard_rank_of()` and `leaderboard_with_me()` and update the board-name error text
    - Return username and score only
    - _Requirements: 11.5, 11.6, 11.7, 11.8, 11.9, 11.10, 11.11, 11.13_

  - [ ]* 6.2 Write leaderboard database tests
    - In the style of `tests/LeaderboardServiceDbTest.php`: today's best valid finish per Member, excludes Guest_Rounds and `invalid`, `expired` and `abandoned` Rounds, earlier `ended_at` breaks ties, limit 10, no email or ids, the `me` row with a true rank, and a Member at the Daily_Cap still listed
    - _Requirements: 11.7, 11.8, 11.9, 11.10, 11.11, 15.12_

- [x] 7. Add the thin endpoint actions
  - [x] 7.1 Extend `api/ghost-quest.php`
    - Add POST actions `puzzle_start`, `puzzle_finish`, `puzzle_abandon` (405 for other methods) and add `'puzzles'` to `GHOST_QUEST_BOARDS`
    - `puzzle_start`: validate optional `exclude` (422), rate limit 60 per 600 s by user id or client address (429), tolerate Guests
    - `puzzle_finish` and `puzzle_abandon`: tolerate Guests, require JSON content type, return 422 for a non-array body as designed, validate `round_id` (64 hex, lowercased) and, for finish, `turns` and `wrong_drops` with a new `ghost_quest_bounded($value, 10000)` helper; read no other body key
    - Take the user id only from the session; leave the GET action `puzzle` unchanged
    - _Requirements: 1.1, 1.5, 1.6, 1.7, 1.8, 1.12, 4.2, 4.3, 4.8, 7.3, 11.12, 14.1, 14.2, 14.5, 14.7_

  - [ ]* 7.2 Write endpoint tests
    - In the style of `GhostQuestEndpointTest.php`: 405 for wrong methods, 422 for bad body values and a non-array body, 429 on the sixty-first start in the window, a client `score` field being ignored, the 200 shape for each reason code, and the `puzzles` board name accepted
    - _Requirements: 1.7, 1.8, 4.2, 4.3, 4.8, 11.12, 14.5, 15.11_

- [x] 8. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 9. Update the Puzzled Pixels browser script
  - [x] 9.1 Start from the server and keep rotations on shuffle
    - In `public/js/puzzledpixels.js` make `requestRound()` call `Api.post('ghost-quest', { action: 'puzzle_start' }, ...)` with optional `exclude`, never the GET action `puzzle`
    - Extend `validRound()` to require a string `round_id` and a `start_rotations` array of 12 values from 90, 180, 270, and store `round.id`
    - Apply `start_rotations` in `dealPieces()` and remove `randomStartRotation()` and `START_ROTATIONS`
    - Make `shuffleAgain()` reorder and re-split the Trays only, keeping `p.rotation` and `p.visual`
    - _Requirements: 1.13, 2.5, 2.6_

  - [x] 9.2 Count turns and wrong drops
    - Keep `round.rotationSteps` counting only `rotatePiece()` calls, so Peek_Preview and Shuffle leave it unchanged
    - Add `round.wrongDrops` and an `overBoard(round, p)` helper; increase it in `onDrop()` when `trySnap()` returns `'none'` or `'turn'` over the Board, and on a failed keyboard Enter snap over the Board
    - Leave drops on a Tray or outside the Board uncounted, keep the single-line status and the existing layout
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7_

  - [x] 9.3 Send the finish call and render the win screen
    - From `hooks.allPlaced` call `puzzle_finish` with only `round_id`, `turns` and `wrong_drops`; show "Saving your result\u2026" while pending with "Play again" and "Close" usable
    - Remove the local "You finished in ... with N turns" text and show only server values (Score, time, turns, wrong drops, credits) using `textContent` and the `aria-live` region
    - Render each reason (`rewarded` with credits and balance plus `window.Auth.refresh()` when present, `guest`, `daily_cap`, `too_fast`, `too_few_turns`, `expired`)
    - Show "The result could not be saved" with "Try again" for network or 5xx errors; for 404 or 409 show "not counted" with no retry; ignore late responses by comparing `s.seq` and `round`
    - _Requirements: 4.1, 12.1, 12.2, 12.3, 12.5, 12.6, 12.7, 12.8, 12.9, 12.10, 12.11, 12.13_

  - [x] 9.4 Add the give-up call and Play again
    - After the "Give up" confirm, send `puzzle_abandon` with the Round id (errors ignored, skipped when `round.won`) and then close the game
    - Make "Play again" call `puzzle_start` with `exclude` set to the finished Round's `image_url`
    - _Requirements: 7.1, 12.12_

  - [ ]* 9.5 Write frontend script checks
    - Under `tests/js`, check that `puzzledpixels.js` calls `puzzle_start`, `puzzle_finish` and `puzzle_abandon`, sends no `score` key, never calls the GET action `puzzle`, keeps `shuffleAgain` from changing `rotation`, counts a failed Enter snap as a wrong drop, makes no retry on 404 or 409, and uses `textContent`
    - Keep the layout covered by the existing `PreservationMarkupTest` checks
    - _Requirements: 1.13, 2.6, 3.7, 12.10, 12.13_

- [x] 10. Update the leaderboard and ledger scripts
  - [x] 10.1 Add the puzzles board tab
    - In `public/js/leaderboard.js` add a `puzzles` entry to `BOARDS` (label "Top Puzzlers Today", columns Rank, Username, Best Score, empty text) and append it to `ORDER`
    - _Requirements: 11.6_

  - [x] 10.2 Label the ledger entry and hide the activity event
    - In `public/js/ledger.js` add `puzzle_reward: 'Puzzled Pixels reward'` to `TYPE_LABELS` and hide the `puzzle_reward` activity event in the timeline merge, as for `quest_reward`
    - _Requirements: 11.4_

- [x] 11. Update the landing text and cache-busting values
  - [x] 11.1 Edit `public/index.html`
    - Replace the Puzzled Pixels sentence that says the game "gives no credits" with text describing the 1 to 3 credit rewards and the Daily_Cap of 10
    - Bump `?v=` by 0.1 from the current value, only for changed files: `js/puzzledpixels.js` 1.3 to 1.4, `js/leaderboard.js` 1.3 to 1.4, `js/ledger.js` 3.7 to 3.8, and `css/styles.css` 12.4 to 12.5 only if it was edited
    - _Requirements: 13.10, 13.13_

- [x] 12. Update steering files and the original spec
  - [x] 12.1 Update the steering files
    - In `.kiro/steering/product.md` list Puzzled Pixels as a credit source in the Side Quest section with the 1, 2, 3 tiers and the Daily_Cap
    - In `.kiro/steering/tech.md` record the `xit_puzzle_rounds` table, the `puzzle_reward` entry type, that the server alone computes the Score, and that Puzzled Pixels makes no Gemini call
    - _Requirements: 13.7_

  - [x] 12.2 Mark the original spec as superseded
    - Add a "Superseded by puzzled-pixels-rewards" note in `.kiro/specs/puzzled-pixels/` (requirements and tasks files) listing the statements named in the requirements Introduction; do not touch any `.config.kiro`
    - _Requirements: 13.8_

- [x] 13. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties (Eris, at least 100 iterations; Property 10 uses fewer)
- Unit and database tests validate specific examples and edge cases
- Lock order is Round row, then wallet; the defensive verified-email check runs after the wallet lock and before the ledger write


- [x] 14. Widen the Puzzled Pixels window
  - [x] 14.1 Raise the panel width cap
    - In `public/css/styles.css`, in the "Puzzled Pixels layout v3" block, change `.pp-panel { max-width: 1280px; }` to `.pp-panel { max-width: min(1800px, 96vw); }`.
    - In `public/index.html`, bump the `styles.css?v=` value by 0.1 (12.4 to 12.5).

- [x] 15. Fit all 12 loose pieces in the tray without scrolling
  - [x] 15.1 Scale the loose pieces to a height budget
    - In `public/js/puzzledpixels.js` and `public/css/styles.css`, size the loose pieces in the amber tray so all 12 are visible together at once with no tray scrolling on a typical desktop window (about 1024x600 and up). Compute the piece display size from the tray's available width and height (a height budget such as the viewport height minus the header, while still leaving room for the board), choosing a column count that fits 12 pieces, and recompute on resize. Scale only the display size of the loose pieces; keep their aspect ratio, 90-degree turns, drag and snap behaviour and the board geometry unchanged. A piece must stay large enough to recognise and grab (minimum about 56px on its short side); below that, allow tray scrolling as a fallback.
    - Bump the `?v=` of `puzzledpixels.js` and `styles.css` in `public/index.html` by 0.1 each.

- [x] 16. Landing panel palette and rules screen
  - [x] 16.1 Style the Puzzled Pixels landing panel like the Ghost Busters panel
    - In `public/index.html` and `public/css/styles.css`, give the Puzzled Pixels landing panel the same palette treatment, layout and decorative icon as the Ghost Busters panel (`landing-ghost`): a puzzle-piece SVG icon beside the text, and a Play button that does not wrap its label across lines (the label currently breaks as "Puzzle / d / Pixels" in a narrow column). Reuse the existing palette variables.
    - Bump the `?v=` of changed files by 0.1.

  - [x] 16.2 Show the rules before the game starts
    - In `public/js/puzzledpixels.js`, opening the game (landing button or floating sign) first shows a rules screen inside the overlay, styled with the same palette. It does not call `puzzle_start` and shows no image until the player clicks "Start puzzle". "Close" is available. Starting the round happens only after that click.
    - The rules screen lists: how to play (12 pieces, shuffled and rotated; drag pieces onto the board; Turn buttons rotate a selected piece 90 degrees; the reference image is always visible; Shuffle again reorders only; Give up ends the round with no score); how the Score works (starts at 1000, minus 2 per second, minus 10 per extra turn beyond the minimum, minus 15 per wrong drop on the board, never below 100); the credit tiers (score under 600 earns 1 credit, 600 to 849 earns 2, 850 or more earns 3); the limit of 10 credits per day; Members must be logged in with a confirmed email to earn credits, Guests can play but earn nothing; results are computed by the server.
    - The rules text is built with `textContent`, readable on mobile, keyboard accessible, and the Start button receives focus.
    - Bump the `?v=` of changed files by 0.1.

- [x] 17. Tray selection and win screen polish
  - [x] 17.1 One click selects a loose piece
    - In `public/js/puzzledpixels.js`, a single click or tap on a piece in the left tray only selects it (visible selected outline, Turn back and Turn buttons act on it) and must not move, lift or place it. A piece moves only when the player actually drags it past a small movement threshold (about 6px). Clicking the selected piece again keeps it selected. Keyboard selection and snap behaviour are unchanged.
    - Bump the `?v=` of changed files by 0.1.

  - [x] 17.2 Redesign the win screen
    - In `public/js/puzzledpixels.js` and `public/css/styles.css`, replace the plain green result box with a centered celebration card in the same palette and Neo-Brutalist style as the Ghost Busters end screen (look at how `public/js/ghostbusters.js` renders its result): a large heading, the Score as a big number, time, turns and wrong drops as a compact stat row of bordered tiles, a credits badge (or the guest, daily cap and not-counted messages in a styled note), and prominent Play again and Close buttons.
    - The card must be visible without scrolling the board away (overlay or card placed over the stage), use `textContent` only, keep the aria-live announcement, the pending "Saving your result…" state, the retry state and the stale-response guard working.
    - Bump the `?v=` of changed files by 0.1.

- [x] 18. Calm the win card
  - [x] 18.1 Tone down the win card colours and spacing
    - In `public/css/styles.css` (and `public/js/puzzledpixels.js` only if markup must change), restyle the win card so it is easy on the eyes: a neutral paper card background (`var(--paper)` or `var(--card)`) instead of full lime green, a single accent colour used sparingly (a thin accent bar or heading underline, the Score tile and the credits badge only), white or paper stat tiles with no extra colour fills, softer 1px/2px borders with small shadows instead of heavy ones, comfortable padding and consistent gaps, a smaller Score number, a darker blurred backdrop so the board behind does not compete, a short fade-and-rise entrance (disabled for reduced motion), and clear button hierarchy (Play again as the single primary button, Close as a quiet secondary). Keep behaviour, markup roles and aria-live unchanged. Bump `?v=` of changed files by 0.1.

- [x] 19. Reuse the palette icon on the landing panel
  - [x] 19.1 Use the floating sign's palette icon in the Puzzled Pixels landing panel
    - In `public/index.html`, replace the puzzle-piece SVG in the `#puzzled-pixels` landing panel with the same palette icon used by the floating `#pp-sign` button (same paths, colours and viewBox), keeping it `aria-hidden` and `focusable="false"`. Adjust the `.pp-landing svg` rule in `public/css/styles.css` only if the icon needs different sizing or padding to look right inside its bordered box. Bump `?v=` of changed files by 0.1.

- [ ] 20. Replace the browser alert on Give up
  - [ ] 20.1 Use an in-site confirmation dialog for Give up
    - In `public/js/puzzledpixels.js` and `public/css/styles.css`, replace `window.confirm('Give up this puzzle?')` in `giveUp` with a small in-game confirmation card styled like the win card (paper card, ink border, lime top bar, same backdrop): heading "Give up this puzzle?", one line saying the round ends with no score and no credits, a primary "Keep playing" button (focused by default) and a secondary "Give up" button. Escape or "Keep playing" dismisses it and returns focus to the game; "Give up" sends `puzzle_abandon` (errors ignored) and closes the game as before. Built with `textContent`, role="alertdialog" with aria-labelledby/aria-describedby, focus trapped inside, honours reduced motion. Bump `?v=` of changed files by 0.1.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "2.1", "3.1", "12.1", "12.2"] },
    { "id": 1, "tasks": ["1.2", "1.3", "2.2", "3.2", "4.1", "6.1", "10.1", "10.2"] },
    { "id": 2, "tasks": ["3.3", "4.2", "4.9", "5.1", "6.2"] },
    { "id": 3, "tasks": ["4.3", "5.2"] },
    { "id": 4, "tasks": ["4.4", "5.3"] },
    { "id": 5, "tasks": ["4.5", "5.4", "5.5", "5.6"] },
    { "id": 6, "tasks": ["4.6", "7.1"] },
    { "id": 7, "tasks": ["4.7", "7.2"] },
    { "id": 8, "tasks": ["4.8"] },
    { "id": 9, "tasks": ["8"] },
    { "id": 10, "tasks": ["9.1"] },
    { "id": 11, "tasks": ["9.2"] },
    { "id": 12, "tasks": ["9.3"] },
    { "id": 13, "tasks": ["9.4"] },
    { "id": 14, "tasks": ["9.5", "11.1"] },
    { "id": 15, "tasks": ["13"] },
    { "id": 16, "tasks": ["16.1"] },
    { "id": 17, "tasks": ["16.2"] },
    { "id": 18, "tasks": ["17.1"] },
    { "id": 19, "tasks": ["17.2"] },
    { "id": 20, "tasks": ["18.1"] },
    { "id": 21, "tasks": ["19.1"] },
    { "id": 22, "tasks": ["20.1"] }
  ]
}
```
