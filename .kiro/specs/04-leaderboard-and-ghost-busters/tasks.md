# Implementation Plan: Leaderboard and Ghost Busters

## Overview

The implementation language is PHP 8.x (backend) and plain browser JavaScript (frontend), as used in the design. Work proceeds bottom-up: schema and entry types, pure validation helpers, DB-backed Ghost_Service, Leaderboard_Service, the thin `api/ghost-quest.php` endpoint, then the two frontend scripts, wiring, cache busting and docs.

Property tests use Eris with at least 100 iterations, one file per property, following the existing `tests/` conventions. Pure properties (1-5) need no database. Properties 6-12 are in the `db` group and need `TEST_DB_DSN`.

## Tasks

- [x] 1. Schema migration and entry types
  - [x] 1.1 Create migration 006 and mirror it in the schema
    - Create `sql/migrations/006_ghost_sessions.sql` with `CREATE TABLE IF NOT EXISTS xit_ghost_sessions` (columns, nullable `user_id` FK with `ON DELETE CASCADE`, unique `session_token`, `credits_awarded IN (0, 10)` CHECK, `(user_id, ended_at)` index, `score` index). DDL only, repeatable, phpMyAdmin-compatible, following `005_reactions.sql`.
    - Add the identical table to `sql/schema.sql`. Leave `sql/seed.sql` unchanged.
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.10_

  - [x] 1.2 Write migration idempotency test
    - Add `tests/MigrationGhostSessionsIdempotencyTest.php` mirroring `MigrationIdempotencyTest`: running 006 twice is a no-op and `schema.sql` creates the same table.
    - _Requirements: 15.4_

  - [x] 1.3 Register the `quest_reward` entry and activity types
    - Add `entry_type_register('quest_reward');` in `api/lib/entry_types.php`.
    - Add `'quest_reward'` to `ACTIVITY_EVENT_TYPES` in `api/lib/activity_service.php`.
    - _Requirements: 2.1, 2.2, 2.6_

- [x] 2. Ghost_Service pure helpers
  - [x] 2.1 Implement the pure validation and reward helpers
    - Create `api/lib/ghost_service.php` with `ghost_max_spawnable()`, `ghost_max_wave_for()`, `ghost_validate_result()` and `ghost_reward_decision(score, elapsed, secondsSinceLastReward)`. No DB or I/O. Wave `k` spawns `k + 1` at `(k - 1) * 10` seconds, with 2 seconds tolerance and a cap of 25.
    - _Requirements: 4.7, 4.8, 4.9, 4.10, 5.1, 5.5, 5.6, 5.7, 5.8, 8.1, 8.2_

  - [x] 2.2 Write property test for score bound acceptance
    - **Property 1: Score bound acceptance**
    - **Validates: Requirements 4.7, 10.1, 10.2**

  - [x] 2.3 Write property test for wave-schedule spawn ceiling
    - **Property 2: Wave-schedule spawn ceiling**
    - **Validates: Requirements 4.8, 8.1, 8.2, 8.4, 8.5**

  - [x] 2.4 Write property test for max-wave range acceptance
    - **Property 3: Max-wave range acceptance**
    - **Validates: Requirements 4.9**

  - [x] 2.5 Write property test for click-rate ceiling
    - **Property 4: Click-rate ceiling**
    - **Validates: Requirements 4.10**

  - [x] 2.6 Write property test for the reward decision function
    - **Property 5: Reward decision function**
    - **Validates: Requirements 3.4, 3.5, 5.1, 5.5, 5.6, 5.7, 5.8**

  - [x] 2.7 Write unit tests for boundary cases
    - Cover exact boundaries: score one above and below the bound, score not a multiple of 5, wave times 9/10/19/20 seconds, the 25-ghost cap, 86399 vs 86400 seconds of cooldown, and 4 vs 5 seconds elapsed.
    - _Requirements: 4.7, 4.8, 4.9, 4.10, 5.1, 5.6, 15.1_

- [x] 3. Ghost_Service database logic
  - [x] 3.1 Implement start, cooldown and personal best
    - In `api/lib/ghost_service.php` add `ghost_start()` (Guest returns `guest: true` with no row; Member gets stale-session cleanup, `rate_limit_take()` at 20 per 60s, `bin2hex(random_bytes(32))` token, insert), `ghost_reward_cooldown_remaining()` and `ghost_personal_best()`.
    - _Requirements: 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8, 3.9, 3.10_

  - [x] 3.2 Implement finish and reward payout
    - Add `ghost_finish()` (ownership lookup by token and user, 409 on closed session, DB-measured elapsed time, validation before any write, guarded `UPDATE ... WHERE ended_at IS NULL`) and `ghost_pay_reward()` (wallet `FOR UPDATE`, cooldown re-check, `credit_apply()` with key `quest_reward:<id>`, `activity_record()`), all in one transaction. A payout failure rolls back and leaves the session open. Log internal failures through `app_log.php`.
    - _Requirements: 2.3, 2.4, 4.4, 4.5, 4.6, 4.11, 4.12, 4.13, 4.14, 5.1, 5.2, 5.3, 5.4, 5.5, 5.8, 5.9, 5.10, 5.11, 5.12, 14.4_

  - [x] 3.3 Write property test for reward payout idempotency
    - **Property 6: Reward payout idempotency**
    - **Validates: Requirements 2.3, 2.4, 5.4**

  - [x] 3.4 Write property test for concurrent payout reconciliation
    - **Property 7: Concurrent payout reconciliation**
    - Use worker processes in the style of `CreditConcurrencyTest`; assert at most one payout and that wallet balance equals the ledger sum.
    - **Validates: Requirements 5.3, 5.12**

  - [x] 3.5 Write unit and DB tests for start and finish
    - Cover guest start writes no row, token shape, start rate limit (429 path), stale cleanup, token ownership (404), replay rejection (409), failed validation leaves session open, payout rollback as a whole, and a client-supplied user id being ignored.
    - _Requirements: 3.6, 3.7, 3.9, 3.10, 4.4, 4.5, 4.11, 5.11, 15.1, 15.2_

- [x] 4. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 5. Leaderboard_Service
  - [x] 5.1 Implement the ranking queries
    - Create `api/lib/leaderboard_service.php` with `leaderboard_contributors()`, `leaderboard_ghosts()` and `leaderboard_rank_of()`. Use PDO prepared statements, bind `limit` as an integer, keep the query count independent of `limit`, and never select email or other identity columns. Contributor points are `explainers * 2 + collabs`, with both sides of a `completed` collab credited. The ghosts board uses each Member's Best_Run (highest score, then earliest `ended_at`, then lowest `id`).
    - _Requirements: 12.5, 12.6, 12.7, 12.8, 12.9, 12.10, 12.11, 12.12, 12.13, 12.14, 12.15_

  - [x] 5.2 Write property test for contributor points formula
    - **Property 8: Contributor points formula**
    - **Validates: Requirements 12.5, 12.6, 12.7**

  - [x] 5.3 Write property test for contributors ranking order
    - **Property 9: Contributors ranking order**
    - **Validates: Requirements 12.8**

  - [x] 5.4 Write property test for best-run selection and ghosts ranking order
    - **Property 10: Best-run selection and ghosts ranking order**
    - **Validates: Requirements 12.9, 12.10, 12.11**

  - [x] 5.5 Write property test for personal rank and me-row placement
    - **Property 11: Personal rank and "me" row placement**
    - **Validates: Requirements 12.12**

  - [x] 5.6 Write property test for leaderboard row shape
    - **Property 12: Leaderboard row shape never leaks identity fields**
    - **Validates: Requirements 12.13**

  - [x] 5.7 Write unit tests for the leaderboard service
    - Cover both Approved_Collab sides, tie-breaking, zero-point exclusion, and an identical prepared-statement count for `limit=1` and `limit=50`.
    - _Requirements: 12.6, 12.7, 12.8, 12.11, 12.14, 15.3_

- [x] 6. Quest endpoint
  - [x] 6.1 Implement `api/ghost-quest.php`
    - Add a thin `ghost_quest_handle()` dispatcher for `start`, `finish` and `leaderboard`, following `collabs.php`. `start` and `finish` require POST (405 otherwise); `finish` requires a session (401), JSON content type (415), a body of at most 4096 bytes and field validation (422); `start` tolerates a Guest. `leaderboard` is GET only, validates `board` and `limit` (1 to 50, default 20), needs no login and marks `is_me` and the `me` row when a session exists. User id comes only from the session. Use the standard envelope.
    - _Requirements: 3.1, 3.6, 3.7, 4.1, 4.2, 4.3, 4.14, 12.1, 12.2, 12.3, 12.4, 12.12, 14.1, 14.2, 14.3_

  - [x] 6.2 Write endpoint tests
    - Cover status codes (405, 415, 413, 422, 401, 404, 409, 429), guest `start` shape, no-login leaderboard, and no wallet or ledger change from `leaderboard`.
    - _Requirements: 3.1, 3.6, 4.1, 4.2, 4.3, 12.1, 12.2, 12.4, 12.15, 14.1_

- [x] 7. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 8. Frontend
  - [x] 8.1 Add the ledger labels
    - In `public/js/ledger.js`, add a readable label for the `quest_reward` ledger entry and activity event.
    - _Requirements: 2.5_

  - [x] 8.2 Implement the Leaderboard_View
    - Create `public/js/leaderboard.js` exposing `window.Leaderboard.open()`: modal with two tabs (`role="tablist"`, `role="tab"`, `aria-selected`, arrow keys), lazy load once per tab, loading, error with Retry, and empty states, `is_me` highlight and `me` row, recognition-only note, and `textContent` for all API values. Do not open while a Run is active.
    - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5, 13.6, 13.7, 13.8, 13.9, 13.10, 13.11, 13.12_

  - [x] 8.3 Implement the Game_Engine
    - Create `public/js/ghostbusters.js` exposing `window.GhostBusters.launch()`: HUD with Score, `X / 25`, Wave, Reward_Meter and Stop & Save; `start` call before spawning with local fallback; wave spawner (2 at 0s, then `k + 1` every 10s); inline SVG ghosts moved by CSS transform and `requestAnimationFrame`; hide, peek and dart behavior; hit (+10) and miss (-5, floor 0) scoring with pointer events; Haunt_Overload at 25; capturing click block for cards and pagination; inert search and lens controls; `visibilitychange` pause; end-run on arena re-render or view change; full cleanup; reduced-motion handling; `aria-live` announcer; End_Screen through `Modal` with `finish`, Retry, balance refresh, Play Again, View Leaderboard, focus return, and local best for Guests. Keep the token in memory only and make no Gemini call.
    - _Requirements: 6.3, 6.4, 6.5, 6.6, 6.7, 6.8, 6.9, 6.10, 6.11, 6.12, 7.1, 7.2, 7.3, 7.4, 7.5, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.7, 8.8, 9.1, 9.2, 9.3, 9.4, 9.5, 9.6, 9.7, 9.8, 9.9, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 10.7, 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 11.7, 11.8, 11.9, 11.10, 11.11, 11.12, 11.13, 14.5, 14.6, 14.7, 14.8_

  - [x] 8.4 Wire the UI and bump cache-busting versions
    - In `public/index.html`, add the navbar "Leaderboard" button (all views) and the catalog-header "Ghost Busters" launch button, and add `<script>` tags for `leaderboard.js?v=1.0` and `ghostbusters.js?v=1.0`.
    - Show the launch button only on the catalog view, using the existing show/hide convention in `public/js/views.js`, and hook button clicks (and any card-grid hooks needed) in `public/js/cards.js` or `public/js/search.js`.
    - Add the Neo-Brutalist styles for buttons, HUD, ghosts, tabs and End_Screen in `public/css/styles.css`.
    - Bump each changed existing asset's `?v=` by 0.1 in `public/index.html` (for example `styles.css`, `ledger.js`, `views.js`, and `cards.js` or `search.js`, only if edited). New files start at `?v=1.0`.
    - _Requirements: 6.1, 6.2, 13.1, 15.6_

- [x] 9. Documentation and deploy manifest
  - [x] 9.1 Update `sql/README.md`
    - List migration 006 and `xit_ghost_sessions`, and replace the reserved-rule wording `ghost_quest_bonus` with `quest_reward`.
    - _Requirements: 15.5_

  - [x] 9.2 Update `deploy/bundle-manifest.json`
    - List the new migration under `manual_import_sql` and add `api/ghost-quest.php`, `api/lib/ghost_service.php`, `api/lib/leaderboard_service.php`, `public/js/ghostbusters.js` and `public/js/leaderboard.js`, following the existing pattern.
    - _Requirements: 15.7_

  - [x] 9.3 Write README and manifest test
    - Assert `sql/README.md` lists migration 006 and no longer contains `ghost_quest_bonus`, and that the manifest lists the new files.
    - _Requirements: 15.5, 15.7_

- [x] 10. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 11. Follow-up: floating Ghost_Sign, Countdown and Live_Score_Tracker
  - Follow-up to the completed tasks above. Frontend only. No change to PHP, SQL, credit, validation or security rules.
  - [x] 11.1 Replace the launch button with the floating Ghost_Sign in `public/index.html`
    - Remove the catalog-header "Ghost Busters" launch button. Add one `<button type="button" id="ghost-sign" class="ghost-sign" aria-label="Play Ghost Busters">` with an inline SVG ghost and a visible label, placed outside the view containers so it exists on every view.
    - Add the Countdown_Overlay and Live_Score_Tracker mount points only if the engine does not create them itself.
    - _Requirements: 6.1, 6.2_

  - [x] 11.2 Add Ghost_Sign, Countdown and Live_Score_Tracker styles in `public/css/styles.css`
    - `.ghost-sign`: fixed bottom-left (moved to bottom-right by task 13.1), Neo-Brutalist border and shadow, `ghost-float` keyframes using `transform` only, `prefers-reduced-motion: reduce` sets `animation: none`, and a `max-width: 600px` rule with a compact size and safe-area offsets. Add a hidden or `aria-disabled` state.
    - `.gb-countdown`, `.gb-countdown-num` (reduced-motion fade instead of pulse) and `.gb-score-tracker` (fixed, large number, below the sticky navbar, usable on mobile; repositioned to the Ghost_Sign spot by task 13.1).
    - _Requirements: 6.16, 6.17, 6.18, 16.8, 16.9_

  - [x] 11.3 Implement the Launch_Sequence and Countdown in `public/js/ghostbusters.js`
    - Change `launch()` to take no arguments, ignore calls while a Run or Countdown is active or the Leaderboard is open, navigate to `#catalog` through `views.js`, wait for the First_Page_Grid, and call `scrollIntoView` on it (smooth unless reduced motion). Show the "needs at least one card" message when the grid is empty.
    - Add the 3, 2, 1 Countdown with an `aria-live="polite"` announcement, card, pagination and filter locks from the first step, and no Ghost spawn, `start` request or scoring during it.
    - Abort cleanly on Escape, view change or Arena re-render, removing the overlay, timers, listeners and locks and sending no `start`. Pause and resume on `visibilitychange`.
    - Call `start` when the Countdown ends, then set Game_Time 0 and spawn Wave 1. Keep the local-fallback behavior when `start` fails. Make Play Again run the full Launch_Sequence. Return focus to `#ghost-sign` when the End_Screen closes. Add `isActive()`.
    - _Requirements: 6.3, 6.4, 6.10, 6.11, 6.12, 6.13, 6.14, 7.5, 7.6, 7.7, 11.11, 11.13, 13.12, 16.1, 16.2, 16.3, 16.4, 16.5, 16.6, 16.7, 16.14_

  - [x] 11.4 Add the Live_Score_Tracker in `public/js/ghostbusters.js`
    - Mount a fixed `.gb-score-tracker` with `aria-hidden="true"`, outside the `aria-live` region, when the Run begins. Update its number with `textContent` on every Hit and Miss, in the same frame. Keep the HUD (Score, `X / 25`, Wave, Reward_Meter, Stop & Save). Remove the tracker when the Run ends, before the End_Screen finishes opening.
    - _Requirements: 14.8, 16.8, 16.9, 16.10, 16.11, 16.12, 16.13_

  - [x] 11.5 Wire the Ghost_Sign in `public/js/views.js`
    - Hook `#ghost-sign` click to `GhostBusters.launch()`. Remove the old catalog-header button show/hide code. Hide or set `aria-disabled="true"` on the sign while `GhostBusters.isActive()` is true and restore it afterward. Expose or reuse the view switch to show `#catalog`, and notify the engine on a view change so it can cancel the Countdown or end the Run.
    - _Requirements: 6.2, 6.13, 6.15, 7.4, 16.6_

  - [x] 11.6 Bump cache-busting versions in `public/index.html`
    - Bump `?v=` by 0.1 for each changed asset: `styles.css`, `ghostbusters.js`, `views.js`, and any other asset edited in tasks 11.1 to 11.5. Leave unchanged assets alone.
    - _Requirements: 15.6, 15.8_

  - [x] 11.7 Write a static markup and version test
    - Add `tests/GhostSignMarkupTest.php`, in the style of the README string tests: assert `public/index.html` contains `id="ghost-sign"` with an `aria-label`, no longer contains the old catalog-header launch button markup, and links `ghostbusters.js`, `views.js` and `styles.css` with `?v=` values higher than the pre-follow-up values recorded in the test. Assert `styles.css` contains `.ghost-sign`, a `prefers-reduced-motion` rule for it, `.gb-countdown` and `.gb-score-tracker`.
    - _Requirements: 6.1, 6.2, 6.17, 15.8, 16.8_

  - [x] 11.8 Update docs
    - Update `README.md` (and `DEPLOY.md` only if it mentions the launch button) to describe the floating Ghost_Sign, the 3-second Countdown and the Live_Score_Tracker. Update `deploy/bundle-manifest.json` only if its listed paths changed.
    - _Requirements: 15.5, 15.7_

- [x] 12. Final checkpoint for the follow-up - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 13. Follow-up revision: Ghost_Sign at bottom-right and bare-number Live_Score_Tracker in the same spot
  - Revises task groups 11. Frontend only. The Ghost_Sign floats at the bottom-right on every view. When play begins after the Countdown, the Live_Score_Tracker appears at the identical fixed position and size and shows only the current score as a bare number with no label or other text. The sign is hidden during the launch and the Run, so the tracker takes its place. No change to PHP, SQL, credit, validation or security rules.
  - [x] 13.1 Move the Ghost_Sign and align the tracker in `public/css/styles.css`
    - Change `.ghost-sign` from `left` to `right: 16px; bottom: 16px`. In the `max-width: 600px` rule use `right: max(8px, env(safe-area-inset-right))` and `bottom: max(8px, env(safe-area-inset-bottom))`.
    - Place `.gb-score-tracker` at the identical fixed position, size and safe-area offsets as `.ghost-sign` (share the rule or the same custom properties). Remove the top-center, under-navbar placement and drop all label styling.
    - _Requirements: 6.1, 6.16, 16.8, 16.9_

  - [x] 13.2 Render a digit-only tracker in `public/js/ghostbusters.js`
    - Mount `.gb-score-tracker` when play begins after the Countdown, containing only the number node (no label element, no other text). Update it with `textContent` on every Hit and Miss, keep it outside the `aria-live` region with `aria-hidden="true"` (the HUD carries the accessible Score) or an `aria-label` that is not announced on change, and remove it when the Run ends, before the End_Screen finishes opening.
    - Keep the Ghost_Sign hidden or `aria-disabled` during the Countdown and Run so the tracker takes its place.
    - _Requirements: 6.15, 16.8, 16.9, 16.10, 16.11, 16.12, 16.13_

  - [x] 13.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.1`, `ghostbusters.js?v=1.1` at the time of writing), then bump each changed asset by 0.1 (`styles.css` to 10.2, `ghostbusters.js` to 1.2). Leave unchanged assets alone.
    - _Requirements: 15.6, 15.8_

  - [x] 13.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - In the test, assert `styles.css` places `.ghost-sign` at `right` (not `left`), contains `.gb-score-tracker` with the same position values, and has no label styling for the tracker. Raise the expected `?v=` floor for `styles.css` and `ghostbusters.js` to the new values. Keep the existing assertions that still apply.
    - In `README.md`, change the Ghost_Sign description from bottom-left to bottom-right and the Live_Score_Tracker description to a bare score number with no label at the same bottom-right position, shown when play begins and removed on end.
    - _Requirements: 6.1, 15.5, 15.7, 15.8, 16.8, 16.9_

- [x] 14. Final checkpoint for the revision - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 15. Follow-up revision: compact vertical HUD panel fixed on the right
  - Replaces the wide horizontal HUD bar above the card grid. Frontend only. No change to PHP, SQL, credit, validation or security rules.
  - [x] 15.1 Restyle the HUD as a vertical fixed panel in `public/css/styles.css`
    - Rework `.gb-hud` to `position: fixed` on the right (about `right: 12px`, vertically centered or below the navbar), width 150 to 180px, `flex-direction: column`, `max-height` with safe margins, and a bottom reserve so it stays above the bottom-right `.gb-score-tracker` corner. Remove the `sticky` and wide-bar rules.
    - Set `pointer-events: none` on `.gb-hud` and `pointer-events: auto` only on `.gb-stop`. Size the Reward_Meter track to the panel width. Keep the Neo-Brutalist borders and shadow, and add no transitions under `prefers-reduced-motion`.
    - Add rules for viewports of 900px and narrower: a smaller panel (about 120px) or a compact top-right stack below the navbar, never covering the tracker. Replace the old `max-width: 640px` HUD rule.
    - _Requirements: 6.5, 6.6, 6.14, 6.15, 6.16, 6.17, 6.18_

  - [x] 15.2 Mount the HUD as a fixed body-level panel in `public/js/ghostbusters.js`
    - Update `mountHud` so the HUD is appended to `document.body` (not above the Arena) in the order Score, Ghosts, Wave, Reward_Meter, Stop & Save. Keep the class names. Move the `aria-live` announcer and the notice out of the panel into body-level siblings. Remove all of them when the Run ends.
    - Confirm the page does not shift when the HUD mounts, and that the Hit/Miss handler still counts no Hit and no Miss for clicks on the HUD.
    - _Requirements: 6.5, 6.6, 6.17, 9.1, 10.5, 14.8_

  - [x] 15.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.2`, `ghostbusters.js?v=1.2` at the time of writing), then bump each changed asset by 0.1 (`styles.css` to 10.3, `ghostbusters.js` to 1.3). Leave unchanged assets alone.
    - _Requirements: 15.6, 15.8_

  - [x] 15.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - In the test, assert `styles.css` gives `.gb-hud` `position: fixed` with a right offset, a column layout and no `sticky`, sets `pointer-events` on `.gb-stop`, and has a `max-width: 900px` HUD rule. Raise the expected `?v=` floors for `styles.css` and `ghostbusters.js`. Keep the assertions that still apply.
    - In `README.md`, describe the HUD as a compact vertical panel fixed on the right of the viewport, above the bottom-right score tracker, with Stop & Save at the bottom.
    - _Requirements: 6.6, 6.14, 6.15, 15.5, 15.8_

- [x] 16. Final checkpoint for the HUD revision - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 17. Revision: how-to-play Info_Box, short guest meter label and card eating
  - Frontend only. No change to PHP, SQL, API, credit, validation, scoring bounds or Wave schedule.
  - [x] 17.1 Add styles in `public/css/styles.css`
    - Add `.gb-info` (bullet list, button row, compact checkbox row, Neo-Brutalist look), `.gb-eaten` (darkened or ghosted card with bite marks or an empty-slot look, `pointer-events: none`), `.gb-restoring` (fade-in) and `.gb-restore-fx` ("+restore" floating text).
    - Fix the Reward_Meter label overflow: `max-width: 100%`, `overflow-wrap: anywhere`, ellipsis or a two-line clamp, so it stays inside the 168px HUD panel at every width.
    - Add no transition or animation for the new rules under `prefers-reduced-motion: reduce`.
    - _Requirements: 6.19, 17.7, 17.8, 18.5, 18.8, 18.12_

  - [x] 17.2 Update `public/js/ghostbusters.js`
    - Info_Box: show it through `window.Modal` after the grid scroll and before the Countdown, with the Requirement 17.2 bullets, a Guest login note, "Start" and "Cancel", default focus on Start, focus trap, Escape and Cancel abort (no `start`, no session, focus back to `#ghost-sign`), `role="dialog"`, `aria-modal="true"` and an accessible name.
    - Play Again goes through the Info_Box with a compact "Don't show again this session" checkbox. Store the Skip_Flag in `sessionStorage` (try/catch) and bypass the box to the Countdown when set.
    - Short guest notice: set the Guest Meter_Label to "Log in to earn" (at most 16 characters). Put the longer login text only in the Info_Box and End_Screen.
    - Card-eating scheduler: Game_Time based, one card at a time, Eat_Interval from 12 s shortening gently with the Wave to a floor of 8 s, at most N-1 cards eaten, paused with the tab. Mark cards with `gb-eaten` and `aria-hidden="true"` and never change their content, data or listeners.
    - Restore on Hit: remove `gb-eaten` from the most recently eaten card with a fade (instant under reduced motion) and show "+restore". Keep Score, reward and Wave logic unchanged.
    - Hide limit: restrict duck, hide and peek to non-eaten cards. Keep ghosts visible when only eaten slots remain, and reveal a ghost hidden behind a card that becomes eaten.
    - Full cleanup: on Run end or cancel, restore all cards, remove `gb-eaten`, `gb-restoring`, `aria-hidden` and inline styles, and clear timers before the End_Screen opens, so cards stay keyboard accessible.
    - _Requirements: 6.3, 6.9, 7.5, 7.8, 7.9, 8.9, 9.3, 9.4, 9.6, 9.10, 9.11, 11.11, 11.14, 17.1, 17.2, 17.3, 17.4, 17.5, 17.6, 17.7, 17.9, 17.10, 17.11, 17.12, 17.13, 18.1, 18.2, 18.3, 18.4, 18.5, 18.6, 18.7, 18.8, 18.9, 18.10, 18.11, 18.12, 18.13, 18.14_

  - [x] 17.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.3` and `ghostbusters.js?v=1.3` at the time of writing), then bump each changed asset by 0.1 (`styles.css` to 10.4, `ghostbusters.js` to 1.4). Leave unchanged assets alone.
    - _Requirements: 15.6, 15.8_

  - [x] 17.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - In the test, assert `styles.css` contains `.gb-info`, `.gb-eaten` with `pointer-events: none`, `.gb-restoring`, and the Meter_Label overflow rule, and raise the expected `?v=` floors for `styles.css` and `ghostbusters.js`. Keep the assertions that still apply.
    - In `README.md`, describe the how-to-play Info_Box (with the session skip option on Play Again), the short guest meter label and the card-eating and restore mechanic as client-side only.
    - _Requirements: 15.5, 15.8, 17.1, 18.5_

- [x] 18. Final checkpoint for the Info_Box and card-eating revision - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 19. Revision 2: ghost-driven bite-by-bite card eating
  - Supersedes the timer-based Eat_Scheduler of task 17.2 and the hide, peek and dart behavior. Frontend only. No change to PHP, SQL, API, credit, validation, scoring bounds or Wave schedule. Design: "Ghost-driven card eating (revision 2, Requirement 19)".
  - [x] 19.1 Update bite and ghost styles in `public/css/styles.css`
    - Add bite-level card styles for `.gb-bite-1` to `.gb-bite-4` (growing grey or bitten overlay and a bite-mark pseudo-element per level, matching `data-bites` 1 to 4). Rework `.gb-eaten` into the 4-bite state: empty-slot look, descendants `visibility: hidden`, `pointer-events: none`, with the card keeping its grid size.
    - Add the `.gb-ghost-eating` feeding pose (ghost sits on the card) and the `.gb-ghost-fleeing` style (lean or speed lines). Keep `.gb-restoring` and `.gb-restore-fx`.
    - Remove every hidden, peek and card-duck rule, including any `z-index` or `pointer-events` rule that hides a ghost behind a card. Add no transition or animation for the new rules under `prefers-reduced-motion: reduce`.
    - _Requirements: 19.1, 19.4, 19.10, 19.13, 19.20, 19.23_

  - [x] 19.2 Replace hide, peek, dart and the Eat_Scheduler in `public/js/ghostbusters.js`
    - Remove `pickHidingCard()`, the hidden state, peek and dart code, `eatIntervalFor()`, `nextEatAt` and the `eaten` stack. Keep ghosts visible and clickable in every state.
    - Add the per-Ghost state machine (Glide, Seek, Eat, Flee) with target choice (non-eaten cards with the fewest ghosts, nearest first, exclude the card just fled from when another exists, fall back to any non-eaten card). Add per-Ghost `biteTimer` (1 to 2 s of Game_Time per Bite) and `fleeTimer` (1.5 to 2.5 s at 1.5 to 2 times the glide speed).
    - Add `setBites(card, n)` as the single writer of `data-bites`, `gb-bite-*`, `gb-eaten` and `aria-hidden`, and `biteLog` for restore: a Hit removes the ghost, keeps +10, and restores one Bite of the newest `biteLog` card with the "+restore" cue (none when the log is empty). A ghost removed mid-feed stops biting.
    - Add Disturbance handling: a Miss within 150 px of a feeding ghost, or the pointer entering the 60 px radius (transition only, with a 1 s landing grace). Fleeing ghosts stay clickable and are not disturbed again.
    - When all cards are eaten, keep the grid layout and let ghosts glide until Haunt_Overload, Stop & Save or a view change. Promote gliding ghosts to Seek when a Bite is restored.
    - Follow the design's tick order. Pause all timers with the hidden tab. Add `cleanupCards()` that removes `data-bites`, `gb-bite-*`, `gb-eaten`, `gb-restoring`, `aria-hidden` and inline styles before the End_Screen opens. Add the reduced-motion path (jumps, instant bites, no flee animation).
    - Update the Info_Box bullets (bite-by-bite eating, miss-click or pointer scares a feeding ghost, bust ghosts to restore bites, no hide wording). Leave the HUD, guest label "Log in to earn", Live_Score_Tracker, scoring and Wave logic unchanged.
    - _Requirements: 19.1, 19.2, 19.3, 19.4, 19.5, 19.6, 19.7, 19.8, 19.9, 19.10, 19.11, 19.12, 19.13, 19.14, 19.15, 19.16, 19.17, 19.18, 19.19, 19.20, 19.21, 19.22, 19.23, 19.24, 19.25_

  - [x] 19.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.4` and `ghostbusters.js?v=1.4` at the time of writing), then bump each changed asset by 0.1 (`styles.css` to 10.5, `ghostbusters.js` to 1.5). Leave unchanged assets alone.
    - _Requirements: 15.6, 15.8_

  - [x] 19.4 Update `tests/GhostSignMarkupTest.php`, `README.md` and the Info_Box text
    - In the test, raise the expected `?v=` floors to 10.5 for `styles.css` and 1.5 for `ghostbusters.js`. Add static assertions that `styles.css` contains `.gb-bite-1` to `.gb-bite-4`, `.gb-ghost-eating` and `.gb-ghost-fleeing`, and that `.gb-eaten` keeps `pointer-events: none`, and that `ghostbusters.js` contains `data-bites`, `setBites` and `cleanupCards`.
    - Adjust assertions that referenced removed behavior: remove any check for hide, peek, dart or the Eat_Scheduler. Keep the `meterLabel()` guest-label check ("Log in to earn", at most 16 characters) and the `gb-info`, `.gb-restoring`, `.gb-restore-fx`, `sessionStorage` and `xit_gb_skip_info` checks. Assert `ghostbusters.js` no longer contains `pickHidingCard`.
    - In `README.md`, replace the card-eating description with the ghost-driven bite-by-bite mechanic (ghosts fly to a card and eat 4 bites, a miss-click or the pointer near a feeding ghost scares it away, busting a ghost restores a bite, all cards may be eaten, everything is client-side only), and make sure the Info_Box text in the README and in `ghostbusters.js` match.
    - _Requirements: 15.5, 15.8, 19.22, 19.25_

- [x] 20. Final checkpoint for the ghost-driven eating revision - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 21. Revision 3: travel fade and mouse-approach dash
  - Frontend only. No change to PHP, SQL, API, credit, validation, scoring bounds or Wave schedule. Design: "Travel fade and mouse-approach dash (revision 3, Requirement 20)".
  - [x] 21.1 Add fade and dash styles in `public/css/styles.css`
    - Add `.gb-ghost-faded` (`opacity: 0.12` with a short opacity transition, pointer events unchanged) and `.gb-ghost-dashing` (reuse the lean and speed-line look of `.gb-ghost-fleeing`, fully opaque).
    - Under `@media (prefers-reduced-motion: reduce)`, set `transition: none` on `.gb-ghost-faded` and no animation on `.gb-ghost-dashing`.
    - _Requirements: 20.2, 20.8, 20.11, 20.12_

  - [x] 21.2 Add the fade timer and approach dash in `public/js/ghostbusters.js`
    - Add the constants `FADE_OPACITY`, `FADE_MS`, `FADE_GAP_MS`, `APPROACH_RADIUS_PX`, `DASH_SPEED_MULT`, `DASH_MS` and `DASH_COOLDOWN_MS`. Add per-Ghost `fadeGap`, `fadeLeft`, `dashLeft`, `dashCooldown` and the saved state, all counted on Game_Time so they pause with the hidden tab.
    - Add the Travel_Fade: start in Seek or Glide when `fadeGap` reaches 0, toggle `gb-ghost-faded`, end it when `fadeLeft` reaches 0 and clear it on entering Eat, Dash or Flee. Keep faded ghosts clickable and `aria-hidden`.
    - Add the Dash: transition-only 120 px pointer check for Seek and Glide ghosts that are not on cooldown, mouse or hover pointers only, move away at 2 to 2.5 times speed for 0.6 to 0.9 s with wall bounces, then return to the saved state (recompute the Seek path), start the 1.2 s cooldown and remove `gb-ghost-dashing`. Use a short single jump under reduced motion. Leave the 60 px and 150 px Eat Disturbance unchanged.
    - Update the tick order as in the design, add the one Info_Box bullet (ghosts sometimes fade out while flying and dodge your mouse, but you can still click them), and extend `cleanupCards()` and the Run-end path to remove both classes and clear the timers.
    - _Requirements: 20.1, 20.2, 20.3, 20.4, 20.5, 20.6, 20.7, 20.9, 20.10, 20.11, 20.12, 20.13, 20.14, 20.15, 20.16, 20.17, 20.18, 20.19, 20.20, 20.21, 20.22_

  - [x] 21.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.5` and `ghostbusters.js?v=1.5` were confirmed at the time of writing), then bump each by 0.1 (`styles.css` to 10.6, `ghostbusters.js` to 1.6). Leave unchanged assets alone.
    - _Requirements: 20.23_

  - [x] 21.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - Raise the expected `?v=` floors to 10.6 for `styles.css` and 1.6 for `ghostbusters.js`. Assert that both `styles.css` and `ghostbusters.js` contain `gb-ghost-faded` and `gb-ghost-dashing`, and that `ghostbusters.js` contains `APPROACH_RADIUS_PX`.
    - In `README.md`, describe the travel fade and the mouse-approach dash (client-side only, ghosts stay clickable) and make the Info_Box text in the README match `ghostbusters.js`.
    - _Requirements: 15.5, 20.20, 20.22, 20.23_

- [x] 22. Final checkpoint for the travel fade and dash revision - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 23. Revision 4: redirect only when playing, instant next Wave, human-speed validation
  - Implements Requirement 21. Supersedes Requirements 4.8 and 4.9, amends Requirements 6.x, 8.2 and 17.x, and replaces design Properties 2 and 3 (adds Property 13). Pure PHP helper changes plus client JavaScript. No schema, SQL, API shape, credit or reward rule change.
  - [x] 23.1 Update the pure helpers and `ghost_validate_result()` in `api/lib/ghost_service.php`
    - Add `ghost_waves_clearable(int $busted): int` (largest `w >= 0` with `w * (w + 3) / 2 <= $busted`, integer math) and `ghost_human_bust_ceiling(int $elapsed): int` (`3 * $elapsed + 2`).
    - In `ghost_validate_result()` remove the `ghost_max_spawnable()` check and the total cap of 25, add `ghosts_busted <= ghost_human_bust_ceiling(elapsed)`, and change the max-wave rule to `1 <= max_wave <= floor((elapsed + 2) / 10) + 1 + ghost_waves_clearable(ghosts_busted)`. Keep the score bound (4.7), the click-rate ceiling `busted + misses <= 8 * elapsed + 8` (4.10) and all reward rules.
    - Keep `ghost_max_wave_for()` as the timer term if the new rule uses it. Remove `ghost_max_spawnable()` if nothing else calls it, otherwise mark it unused in its docblock. Update the file header comment to describe the new rules and the absence of a total cap (best scores above 250 are valid).
    - _Requirements: 21.8, 21.9, 21.10, 21.17_

  - [x] 23.2 Update the tests for the new rules
    - Replace `tests/GhostSpawnCeilingTest.php` with a human-speed ceiling property test (keep the filename, or create `tests/GhostHumanSpeedCeilingTest.php` and delete the old file). Eris, at least 100 iterations, tag `Feature: leaderboard-and-ghost-busters, Property 2`.
    - Rewrite `tests/GhostMaxWaveRangeTest.php` for `1 <= max_wave <= floor((t + 2) / 10) + 1 + W(busted)` (Property 3). Add a property test for `ghost_waves_clearable()` (Property 13): `w * (w + 3) / 2 <= b < (w + 1) * (w + 4) / 2`, monotonic, with the examples 0, 2, 5 and 9.
    - Update `tests/GhostServiceBoundaryTest.php`: remove or change the 25-ghost cap cases, add boundaries `busted = 3t + 2` accepted and `3t + 3` rejected (including `t = 0`), a `busted` above 25 accepted when the ceiling and click rate allow it, and max-wave boundaries at `W` steps (busted 1, 2, 4, 5, 8, 9).
    - Make sure `tests/GhostScoreBoundTest.php` and the click-rate ceiling test (Property 4) still isolate their own rule: choose `elapsed`, `max_wave` and `ghosts_busted` inside the new ceilings so only the rule under test can fail.
    - Review the database tests for fixtures that relied on the old ceilings and update them: `tests/GhostServiceStartFinishDbTest.php`, `tests/GhostConcurrencyTest.php` (with `tests/GhostConcurrencyWorker.php`), `tests/GhostRewardIdempotencyPropertyTest.php` and `tests/GhostQuestEndpointTest.php`. Keep their intent, the reward rules and the ledger reconciliation unchanged.
    - _Requirements: 21.8, 21.9, 21.10, 21.14, 15.1_

  - [x] 23.3 Update `public/js/ghostbusters.js`
    - Ghost_Sign click: run the guards (Run or Countdown active, Info_Box or other modal open, Leaderboard open), then open the Info_Box on the current view with no navigation, scroll or lock. Split the Start path into `beginPlay()` (navigate to the catalog through `views.js` when needed, wait for the grid cards, scroll the 6-card first page into view, lock controls, run the 3-second Countdown, keep the no-card message).
    - Start calls `beginPlay()`. Cancel, Escape and close leave the page as it was, send no `start` and create no session, and return focus to `#ghost-sign`. When the Skip_Flag is set, a sign click calls `beginPlay()` directly. Play Again (already on the catalog) shows the Info_Box unless the Skip_Flag is set.
    - Wave scheduler: keep `waveNo` and `nextWaveAt`. Spawn Wave `waveNo + 1` when live Ghosts reach 0 after Wave 1 (same tick) or when Game_Time reaches `nextWaveAt`, always with `k + 1` Ghosts, and set `nextWaveAt = gameTime + WAVE_MS` (10 s) on every spawn. Keep Haunt_Overload at 25 live Ghosts, the pause rules and Max_Wave. Optionally announce "Wave k!" through the existing announcer.
    - HUD Ghosts stat: show live Ghosts out of 25 (`3 / 25` means 3 alive), updated on every spawn and Hit. Update the Info_Box text only if it mentions the fixed timetable.
    - _Requirements: 21.1, 21.2, 21.3, 21.4, 21.5, 21.6, 21.7, 21.11, 21.12, 21.13, 21.15, 21.16_

  - [x] 23.4 Bump cache-busting versions in `public/index.html`
    - Verify the current value first (`ghostbusters.js?v=1.6` at the time of writing), then bump it by 0.1 (to 1.7). Bump any other asset changed in this group (for example `styles.css` or `views.js`) by 0.1 and leave the rest alone.
    - _Requirements: 21.18, 15.8_

  - [x] 23.5 Update `tests/GhostSignMarkupTest.php`, `README.md` and `sql/README.md`
    - Raise the expected `?v=` floor for `ghostbusters.js` to 1.7 (and for any other bumped asset). Assert that `ghostbusters.js` contains `WAVE_MS` and `beginPlay`.
    - In `README.md`, describe that the Ghost_Sign opens the how-to-play box without leaving the page, that Start moves to the catalog, that clearing every ghost spawns the next Wave at once with the schedule shifting by 10 seconds, and that there is no fixed maximum score (the old 250 maximum is gone). Update any README text about the Ghosts stat to "live out of 25".
    - In `sql/README.md`, update any wording that mentions the 25-ghost cap or the Wave-schedule ceiling. Change nothing else.
    - _Requirements: 21.8, 21.9, 21.13, 21.18, 15.5_

- [x] 24. Final checkpoint for revision 4 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass. The database tests need a `*_test` database (`TEST_DB_DSN`), so run them only when that database exists.

- [x] 25. Close out: leaderboard INTERNAL ERROR (no longer reproduces)
  - Status: the error no longer reproduces. The Leaderboard loads, and the ghosts board shows Vats with 670 points, 88 ghosts busted and the date 2026-11-29. `logs/log.txt` holds no `unhandled_exception` entry from the endpoint, only one written by `tests/EnvelopeTest.php`. The most likely cause is that migration 006 (`xit_ghost_sessions`) had not been imported on the dev database when the call failed. This is not confirmed. No requirement or design change results from this group.
  - [x] 25.1 Record the diagnosis
    - Confirm on the local dev database that `api/ghost-quest.php?action=leaderboard&board=contributors` and `&board=ghosts` return `ok: true`, as a Guest and as a logged-in Member. Do not use the `*_test` database.
    - Record the finding in the task notes: the failure is not reproducible locally, the likely cause is a missing migration 006 on the dev database at the time, and the cause is unconfirmed. Check that `sql/migrations/006_ghost_sessions.sql` is listed under `manual_import_sql` in `deploy/bundle-manifest.json` and in `sql/README.md` so a fresh deployment imports it.
    - Change no endpoint, service or frontend code in this task.
    - _Requirements: 12.1, 12.2, 12.4, 12.9, 13.1, 15.5, 15.7_

  - [x] 25.2 Verify the logging of unexpected exceptions (already done in `api/lib/envelope.php`)
    - `envelope_handle()` now calls `envelope_log_unhandled()`, which writes `app_log('api', 'unhandled_exception', ...)` for every unexpected `Throwable` before it returns the generic 500 envelope. Check by reading the code that the logged context holds no secrets, no request body, no cookies, no session data and no email, and that the logger never throws.
    - Check that `leaderboard` needs no extra try/catch of its own, because the endpoint runs inside `envelope_handle()`.
    - _Requirements: 12.1, 12.15, 13.6_

  - [x] 25.3 Verify the regression test for `envelope_log_unhandled`
    - Check that `tests/EnvelopeTest.php` covers `envelope_log_unhandled()`: an unexpected `Throwable` produces the generic 500 envelope without leaking the message, and one `unhandled_exception` line is written with the exception class and no secret.
    - The log shows the existing test writes to the real `logs/log.txt`. Change the test to point `APP_LOG_PATH` at a temp file (the logger already reads `config_app_log_path()`, which honors `APP_LOG_PATH`), assert on that file, and restore the previous value and delete the temp file in `tearDown()`. Add the missing assertion if the test does not yet check the log line.
    - No frontend asset changes, so no `?v=` bump.
    - _Requirements: 12.1, 13.6_

- [x] 26. Checkpoint for the leaderboard close-out - Ensure all tests pass
  - Ensure the non-database suite passes and that running it leaves no new `unhandled_exception` line in the real `logs/log.txt`. Ask the user if questions arise.

- [x] 27. Revision 5: local time on the Leaderboard and next-reward time in the rules (Requirement 22)
  - No change to the reward rules (rolling 24 hours), the score rules or the schema. Adds `ended_at_unix` to ghosts rows, a read-only `status` action, `ghost_next_eligible_at()` and local-time display. Design: "Local time and next-reward time (revision 5, Requirement 22)".
  - [x] 27.1 Add server helpers and response fields in `api/lib/ghost_service.php` and `api/lib/leaderboard_service.php`
    - In `ghost_service.php` add `ghost_next_eligible_at(PDO $pdo, int $userId): ?int`: `UNIX_TIMESTAMP(ended_at) + 86400` of the Member's latest paid session (`credits_awarded = 10`, `ended_at IS NOT NULL`, ordered by `ended_at DESC`), or null when there is none or the time has already passed. Compute the passed-or-not check in SQL against `UNIX_TIMESTAMP(NOW())`, so no PHP or client clock is involved.
    - Reuse it in `ghost_start()`, in the `cooldown` reward response of `ghost_finish()` (new key `next_eligible_at_unix`), and in the new status helper. Keep `cooldown_remaining_seconds` and keep the reward rules unchanged. Add a `ghost_status(PDO $pdo, ?int $userId): array` helper that returns the shapes of Requirement 22.6 and 22.7 and writes nothing.
    - In `leaderboard_service.php` add `UNIX_TIMESTAMP(ended_at) AS ended_at_unix` (cast to int) to the ghosts board rows and to the `leaderboard_rank_of()` me row. Keep the `date` string field. Keep the number of prepared statements independent of `limit`. The contributors board is unchanged.
    - _Requirements: 22.1, 22.2, 22.3, 22.4, 22.7, 22.8, 22.10, 22.11, 22.23_

  - [x] 27.2 Add the `status` action to `api/ghost-quest.php`
    - Add `status` to the `ghost_quest_handle()` dispatcher: GET only (405 otherwise), no login required, user id from the session only, no request parameters read, no session row created, no wallet or ledger change, no rate limit. Return the Guest or Member shape through the standard envelope.
    - _Requirements: 22.6, 22.7, 22.8, 22.9, 22.23_

  - [x] 27.3 Show local date and time in `public/js/leaderboard.js`
    - Rename the Top Ghost Busters "Date" column header to "When". Format each row (and the `me` row) from `ended_at_unix * 1000` with `Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' })`, and set a `title` with the full local timestamp (`dateStyle: 'full'`, `timeStyle: 'medium'`, `timeZoneName: 'short'`). Fall back to the `date` string when `ended_at_unix` is missing or not a finite number. Use `textContent` and `setAttribute('title', ...)` only.
    - _Requirements: 22.12, 22.13, 22.14_

  - [x] 27.4 Show the reward status in `public/js/ghostbusters.js`
    - When the Info_Box opens for a Member, fetch `Api.get('ghost-quest', {action: 'status'})` and add one status line: eligible "The 10-credit prize is available now: reach 100 points." or cooldown "You already won today's prize. You can win 10 credits again from <local date and time>.", with the time formatted from `next_eligible_at_unix`. Guests keep the existing login note. If the call fails or is slow, show no status line and keep the box working (no blocking, no error text). Write the line with `textContent`, ignore a late answer after the box closed, and send no other request.
    - Make the End_Screen `cooldown` message show the same "from <local date and time>" text using `reward.next_eligible_at_unix`, keeping the remaining-time text when the field is missing.
    - _Requirements: 22.15, 22.16, 22.17, 22.18, 22.19, 22.20_

  - [x] 27.5 Write and update tests
    - Update `LeaderboardRowShapePropertyTest` (Property 12): allowed ghosts-row keys now include `ended_at_unix` (an int), and the disallowed-key assertions stay.
    - Add a property test for `ghost_next_eligible_at()` against the cooldown (Property 14, db group), and unit tests in the db group: null with no paid session, null after 86400 seconds, the exact 86399 and 86400 boundaries, and agreement with `ghost_reward_cooldown_remaining()`.
    - Add endpoint tests for `status`: method 405, Guest shape (`guest: true`), Member shape and values, no `xit_ghost_sessions` row, no wallet and no ledger change, and a client-supplied user id being ignored. Add a `finish` test for `next_eligible_at_unix` in the cooldown response and in the start response.
    - Update `tests/GhostSignMarkupTest.php`: raise the `?v=` floors for `leaderboard.js` and `ghostbusters.js` to the values set in task 27.6.
    - _Requirements: 22.1, 22.9, 22.11, 22.21_

  - [x] 27.6 Bump cache-busting versions and update the README
    - In `public/index.html` verify the current values first (`leaderboard.js?v=1.1` and `ghostbusters.js?v=1.8` at the time of writing), then bump each changed asset by 0.1 (`leaderboard.js` to 1.2, `ghostbusters.js` to 1.9). Leave unchanged assets alone.
    - In `README.md` describe the local time shown on the Top Ghost Busters board, the reward status line in the rules box and the `status` action. Update `deploy/bundle-manifest.json` only if its listed paths changed.
    - _Requirements: 22.22_

- [x] 28. Final checkpoint for revision 5 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass. The database tests need a `*_test` database (`TEST_DB_DSN`), so run them only when that database exists.

- [x] 29. Revision 6: one-line guest note, shortest-first rules, reward callout, leaderboard time fix (Requirement 23)
  - Frontend and tests only. No change to PHP, SQL, API, credit, validation or security rules. Root cause of the time bug: `Intl.DateTimeFormat` throws a TypeError when `dateStyle` or `timeStyle` is combined with `timeZoneName`, the shared try/catch then set both formatters to null, and every cell fell back to the `date` string.
  - [x] 29.1 Update the Info_Box in `public/js/ghostbusters.js`
    - Change the Guest_Note text to "Guests can play. Log in to win credits." (at most 40 characters). Keep the HUD Meter_Label "Log in to earn" and the longer End_Screen explanation unchanged.
    - Replace the bullets with one fixed array pre-sorted by the character length of the final strings (shortest first), using the wording listed in Requirement 23.9. If the lengths do not give that order, follow the length order and update the list in Requirement 23.9.
    - Render the Reward_Status_Line with the shared class `gb-info-callout` (together with `gb-info-status`), placed after the rules list and before the buttons, with the local date and time in a `<strong>` element. Give the Guest_Note the same shared class (together with `gb-info-note`). Use `textContent` and DOM text nodes only. If the file builds any `Intl.DateTimeFormat` options, never combine `dateStyle` or `timeStyle` with `timeZoneName`.
    - _Requirements: 23.1, 23.2, 23.5, 23.6, 23.7, 23.8, 23.9, 23.10, 23.11, 23.12, 23.13, 23.18_

  - [x] 29.2 Update `public/css/styles.css`
    - Add the shared yellow Callout class `.gb-info-callout` (Neo-Brutalist border, padding, yellow background) and make `.gb-info-note` and `.gb-info-status` use it, with identical padding.
    - Make the Guest_Note fit on one line at desktop widths in the 480px dialog (compact font size, no forced wrapping). Allow wrapping with `overflow-wrap: anywhere` on very narrow screens, so there is no clipping and no horizontal scroll.
    - _Requirements: 23.3, 23.4, 23.11_

  - [x] 29.3 Fix the formatters in `public/js/leaderboard.js`
    - Create the cell formatter `{ dateStyle: 'medium', timeStyle: 'short' }` and the tooltip formatter each in its own try/catch, so one failure leaves the other working.
    - Use `{ dateStyle: 'full', timeStyle: 'long' }` for the tooltip (timeStyle long includes the zone), or explicit fields (weekday, year, month, day, hour, minute, second, timeZoneName) with no `dateStyle` or `timeStyle`. Keep the fallback to the `date` string only when `ended_at_unix` is not finite or the cell formatter is null.
    - _Requirements: 23.14, 23.15, 23.16, 23.17, 23.18_

  - [x] 29.4 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`styles.css?v=10.6`, `ghostbusters.js?v=1.9` and `leaderboard.js?v=1.2` at the time of writing), then bump each changed asset by 0.1: `styles.css` to 10.7, `ghostbusters.js` to 2.0 and `leaderboard.js` to 1.3. Leave unchanged assets alone.
    - _Requirements: 23.19_

  - [x] 29.5 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - Raise the `?v=` floors for `styles.css` (10.7), `ghostbusters.js` (2.0) and `leaderboard.js` (1.3).
    - Add checks that the Info_Box bullets in `ghostbusters.js` appear in ascending character length, that the Guest_Note string is at most 40 characters, and that the `gb-info-callout` class appears in both `ghostbusters.js` and `styles.css`.
    - Add a static regression test that reads `leaderboard.js` and `ghostbusters.js` and asserts that no single `Intl.DateTimeFormat` options object combines `dateStyle` or `timeStyle` with `timeZoneName`.
    - In `README.md` note the one-line guest note, the shortest-first rules, the reward callout and the formatter fix. Update `deploy/bundle-manifest.json` only if its listed paths changed.
    - _Requirements: 23.2, 23.7, 23.8, 23.11, 23.18, 23.19_

- [x] 30. Final checkpoint for revision 6 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.

- [x] 31. Fix: playing field top hidden under the sticky header (Requirement 24)
  - Frontend and tests only. Root cause: `beginCountdown()` calls `grid.scrollIntoView({ block: 'start' })`, which aligns the grid top with the viewport top, where the sticky `.site-header` (z-index 20) covers it. Late layout shifts after the view change can also make a single early scroll land wrong.
  - [x] 31.1 Add `scrollArenaIntoView` in `public/js/ghostbusters.js`
    - Add a helper that scrolls to `max(0, window.scrollY + grid.getBoundingClientRect().top - headerHeight - 12)`, with `headerHeight` from the `.site-header` bounding rect (0 if absent). Use smooth behavior unless `prefers-reduced-motion: reduce`.
    - Call it in `beginCountdown()` in place of the `scrollIntoView({ block: 'start' })` call (keep `scrollIntoView` only as a catch-path fallback).
    - In `beginPlay()`, re-check once just before play begins: scroll instantly, and only when the grid top is more than 4 px away from `headerHeight + 12`. Do not scroll during the Run.
    - _Requirements: 24.1_
  - [x] 31.2 Add the CSS fallback in `public/css/styles.css`
    - Add `scroll-margin-top: calc(var(--header-h, 72px) + 12px)` to the `.card-grid` rule (or an equivalent offset).
    - _Requirements: 24.1_
  - [x] 31.3 Bump cache-busting versions in `public/index.html`
    - Verify the current values first (`ghostbusters.js?v=2.0` and `styles.css?v=10.7` at the time of writing), then bump `ghostbusters.js` to 2.1 and `styles.css` to 10.8. Leave unchanged assets alone.
    - _Requirements: 24.1_
  - [x] 31.4 Update `tests/GhostSignMarkupTest.php`
    - Raise the `?v=` floors for `ghostbusters.js` (2.1) and `styles.css` (10.8).
    - Assert that `ghostbusters.js` references `site-header` and no longer calls `scrollIntoView` with `block: 'start'` as the primary path, and that `styles.css` contains `scroll-margin-top`.
    - _Requirements: 24.1_

- [x] 32. Final checkpoint for revision 7 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.

- [x] 33. Fix: GAME OVER screen and spooky sound (Requirements 25 and 26)
  - Frontend and tests only. Root cause of the bug: `showEndScreen()` opens the End_Screen with `Modal.open()`, and `modal.js` closes any modal on a backdrop mousedown and click, so a fast-clicking player closes the End_Screen at once. The sound layer is synthesized in the browser, with no audio files, no network call and no Gemini call.
  - [x] 33.1 Add the `dismissOnBackdrop` option in `public/js/modal.js`
    - `Modal.open()` accepts `dismissOnBackdrop`, default `true`. When it is `false`, the backdrop mousedown and click handler ignores the event. The X button, Escape and `close()` stay unchanged, and callers that pass nothing behave as before.
    - _Requirements: 25.1, 25.2, 25.3_
  - [x] 33.2 Create `public/js/ghostsound.js`
    - Add the IIFE exposing `window.GhostSound` with `init`, `setMuted`, `isMuted`, `play`, `say`, `startAmbience`, `stopAmbience` and `stopAll`. Use only Web Audio nodes (oscillator, gain, biquad filter, generated noise buffer), a master gain of about 0.25, a maximum of 8 simultaneous voices and a 250 ms throttle on `bite`.
    - Implement the effects `hit`, `miss`, `bite`, `eaten`, `wave`, `tick`, `go` and `overload`, the two-oscillator low-pass ambience with a slow LFO and fade-out, and `say()` with SpeechSynthesis (pitch about 0.5, rate about 0.85, English voice when available, no overlap, skipped when unavailable).
    - Store the Sound_Preference in `localStorage['xit_gb_sound']` inside a try/catch, default on. Do nothing when Web Audio is unavailable. Make no `fetch`, `XMLHttpRequest` or `new Audio(url)` call.
    - _Requirements: 26.1, 26.2, 26.3, 26.4, 26.5, 26.6, 26.7, 26.8, 26.9, 26.10, 26.11, 26.12, 26.13, 26.14, 26.18, 26.25, 26.27, 26.28, 26.31, 26.32_
  - [x] 33.3 Update `public/js/ghostbusters.js`
    - Add `showGameOver(reason, score, done)`: the `gb-gameover` overlay for 1600 ms with the title, reason line ("Haunt Overload! 25 ghosts took over.", "You stopped the run.", "Run ended.") and Score, swallowing all pointer input, one `aria-live="assertive"` announcement, fade out (none under reduced motion), Escape or a click after 600 ms skipping to the End_Screen, a `finished` flag so `done()` runs once, and removal on view change or a new launch. Start `finish` before the overlay as today and keep its answer for the End_Screen.
    - Open the End_Screen with `dismissOnBackdrop: false`, add the 500 ms Input_Guard on its buttons, and set the title to "Game over: Haunt Overload!" or "Game over: Run saved".
    - Add the sound hooks listed in the design (init on Start, tick, go, ambience, wave, hit, miss, bite, eaten, overload, stop, end, tab hidden and visible), the 6 s hit-line limit, the miss streak of 3 line, the HUD `gb-sound-toggle` button with `aria-pressed` and the labels "Sound on" and "Sound off", the Info_Box "Sound" checkbox, the new bullet "Turn sound on for spooky effects." as the second entry of the sorted bullets array, and `GhostSound.stopAll()` in the cleanup, cancel and view-change paths.
    - _Requirements: 25.4, 25.5, 25.6, 25.7, 25.8, 25.9, 25.10, 25.11, 25.12, 25.13, 25.14, 25.15, 25.16, 25.17, 25.18, 25.19, 25.20, 25.21, 25.22, 26.16, 26.17, 26.19, 26.20, 26.21, 26.22, 26.23, 26.24, 26.26, 26.29, 26.30, 26.34, 26.35, 26.36_
  - [x] 33.4 Update `public/css/styles.css`
    - Add `.gb-gameover` (full-screen spooky Neo-Brutalist overlay with a large title, reason line and Score, highest game z-index, `pointer-events: auto`), the fade classes, and `.gb-sound-toggle` with `pointer-events: auto` next to `.gb-stop`. Under `prefers-reduced-motion: reduce` give the new rules no transition or animation.
    - _Requirements: 25.10, 25.14, 25.16, 26.29, 26.33_
  - [x] 33.5 Update `public/index.html`
    - Verify the current values first (`modal.js?v=1`, `ghostbusters.js?v=2.1` and `styles.css?v=10.8` at the time of writing), then bump `modal.js` to 1.1, `ghostbusters.js` to 2.2 and `styles.css` to 10.9. Add `<script src="js/ghostsound.js?v=1.0" defer></script>` before the `ghostbusters.js` tag. Leave unchanged assets alone.
    - _Requirements: 25.23, 26.37_
  - [x] 33.6 Update tests, the bundle manifest and README
    - In `tests/GhostSignMarkupTest.php` raise the `?v=` floors (`modal.js` 1.1, `ghostbusters.js` 2.2, `styles.css` 10.9, `ghostsound.js` 1.0), assert the `ghostsound.js` tag comes before the `ghostbusters.js` tag, assert `gb-gameover` and `gb-sound-toggle` are defined in `styles.css`, assert `ghostbusters.js` passes `dismissOnBackdrop: false` and `modal.js` reads `dismissOnBackdrop`, assert `ghostsound.js` contains no `fetch`, `XMLHttpRequest` or `new Audio(` call, and assert the Info_Box bullets are still in ascending length and include "Turn sound on for spooky effects."
    - Add `public/js/ghostsound.js` to `include_override` in `deploy/bundle-manifest.json` next to `public/js/ghostbusters.js`. In `README.md` note the GAME OVER overlay, the End_Screen backdrop fix and the optional sound layer with the `xit_gb_sound` preference.
    - _Requirements: 25.1, 25.4, 25.23, 26.2, 26.17, 26.37_

- [x] 34. Final checkpoint for revision 8 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.

- [x] 35. Revision 9: wave line, HUD sound toggle placement, checkbox-free Info_Box and strict End_Screen dismissal (Requirement 27)

  - Frontend and tests only. No PHP, SQL, API, credit or schema change. Design: "Wave line, HUD toggle, Info_Box cleanup and End_Screen dismissal (revision 9, Requirement 27)". Amends or supersedes the criteria marked in Requirements 11.11, 11.13, 17.1, 17.3, 17.9 to 17.12, 25.5, 26.17, 26.20, 26.29 and 26.30.
  - [x] 35.1 Add the `dismissOnEscape` option in `public/js/modal.js`
    - `Modal.open(opts)` reads `opts.dismissOnEscape`, which defaults to true. The Escape branch of the keydown handler skips closing only when the value is explicitly `false`. Keep the Tab focus trap working, and leave `dismissOnBackdrop` and every other caller unchanged.
    - _Requirements: 27.13, 27.14_

  - [x] 35.2 Update `public/js/ghostbusters.js`
    - Wave voice line: keep `play('wave')` on every Wave, say "Wave 1... they are hungry." only in the branch guarded by the first-Wave condition (`waveNo === 1`), and say "Wave N." for later Waves through the same `say()` call.
    - Move the `.gb-sound-toggle` button to be the first child of the right HUD panel, above the Score stat, in its own row. Keep `aria-pressed`, the "Sound on" / "Sound off" labels, the `xit_gb_sound` preference and its exclusion from Hit and Miss counting.
    - Remove the `gb-info-sound` Sound checkbox and the `gb-info-skip` "Don't show again this session" checkbox from the Info_Box builder, delete every read and write of `xit_gb_skip_info`, and call `sessionStorage.removeItem('xit_gb_skip_info')` inside a try/catch once on load. The Ghost_Sign and Play Again always open the Info_Box.
    - Replace the bullet "Turn sound on for spooky effects." with "Use the speaker button to mute sound." and keep the bullets array sorted by ascending length.
    - Open the End_Screen with `dismissOnBackdrop: false` and `dismissOnEscape: false`. Make the Game_Over_Overlay Escape handler call `preventDefault()` and `stopImmediatePropagation()` and remove its listener before `done()`, so one keydown is never handled twice. Keep the 500 ms button guard.
    - _Requirements: 27.1, 27.2, 27.3, 27.4, 27.5, 27.7, 27.8, 27.9, 27.10, 27.11, 27.12, 27.14, 27.15, 27.16_

  - [x] 35.3 Update `public/css/styles.css`
    - Make the Sound_Toggle row the first row of the right HUD panel: a flex row with `justify-content: flex-end` above the Score stat, with `pointer-events: auto` on `.gb-sound-toggle` kept. Delete the `.gb-info-sound` and `.gb-info-skip` rules.
    - _Requirements: 27.4, 27.6, 27.17_

  - [x] 35.4 Bump the cache-busting versions in `public/index.html`
    - Verify the current values first (`modal.js?v=1.1`, `ghostbusters.js?v=2.2` and `styles.css?v=10.9` at the time of writing), then bump `modal.js` to 1.2, `ghostbusters.js` to 2.3 and `styles.css` to 11.0. Leave unchanged assets alone.
    - _Requirements: 27.17_

  - [x] 35.5 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - Raise the `?v=` floors to `modal.js` 1.2, `ghostbusters.js` 2.3 and `styles.css` 11.0.
    - Assert `ghostbusters.js` has no `gb-info-sound`, no `gb-info-skip` and no "Don't show again", and passes `dismissOnEscape: false` (and still `dismissOnBackdrop: false`) for the End_Screen. Assert `modal.js` reads `dismissOnEscape`. Assert `styles.css` has no `.gb-info-sound` or `.gb-info-skip` rule.
    - Assert that "they are hungry" appears only in a first-Wave branch: keep it simple by checking that the line containing the text sits within a few lines after a `waveNo === 1` (or equivalent first-wave) condition, and that the text appears once.
    - Assert the Info_Box bullets are still in ascending length and include "Use the speaker button to mute sound." and not "Turn sound on for spooky effects."
    - Remove or update the earlier assertions that required `xit_gb_skip_info`, the skip checkbox or `gb-info-sound`. In `README.md` note the shorter wave voice line, the speaker button at the top of the HUD, the checkbox-free How to play box and the End_Screen that closes only by its X or action buttons.
    - _Requirements: 27.1, 27.7, 27.8, 27.9, 27.11, 27.12, 27.13, 27.14, 27.17_

- [x] 36. Final checkpoint for revision 9 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.

- [x] 37. Revision 10: Sound_Toggle in a bottom-right Corner_Stack above the Live_Score_Tracker (Requirement 28)

  - Frontend and tests only. No PHP, SQL, API, credit or schema change. Design: "Corner_Stack: Sound_Toggle above the Live_Score_Tracker (revision 10, Requirement 28)". Amends Requirements 26.29, 26.33 and 27.4 for placement.
  - [x] 37.1 Update `public/js/ghostbusters.js`
    - In `beginPlay()`, create a `div.gb-corner` wrapper, append the `.gb-sound-toggle` button first and the `.gb-score-tracker` second, and append the wrapper to `document.body`. Remove the toggle from the HUD builder, so the HUD no longer contains it.
    - Make the cleanup path (run end, cancel, view change) remove the wrapper, which removes both children. Keep `aria-pressed`, the "Sound on" / "Sound off" labels, the `xit_gb_sound` preference and the exclusion of the toggle click from Hit and Miss counting.
    - _Requirements: 28.1, 28.2, 28.5, 28.7, 28.8_

  - [x] 37.2 Update `public/css/styles.css`
    - Add `.gb-corner` (fixed, `right: 16px; bottom: 16px`, flex column, `align-items: flex-end`, `gap: 10px`, `pointer-events: none`), with `right: max(8px, env(safe-area-inset-right)); bottom: max(8px, env(safe-area-inset-bottom))` at 600 px or less.
    - Remove the fixed positioning from `.gb-score-tracker` (the wrapper positions it) and split it out of the rule it shares with the Ghost_Sign. Give the Ghost_Sign its own fixed rule so it still sits at `right: 16px; bottom: 16px` (and the safe-area form at 600 px or less).
    - Style `.gb-sound-toggle` for the corner (`pointer-events: auto`) and delete the HUD-top toggle rules from revision 9 (the first-row flex rule, `order: -1` and related alignment).
    - Check the HUD bottom reserve and raise it to at least `calc(120px + env(safe-area-inset-bottom))` if it is smaller, so the HUD never covers the toggle or the tracker.
    - _Requirements: 28.3, 28.4, 28.6, 28.7, 28.9_

  - [x] 37.3 Bump the cache-busting versions in `public/index.html`
    - Verify the current values first. Revision 9 (task 35.4) already set `ghostbusters.js?v=2.3` and `styles.css?v=11.0`, so if those are still current, bump them to 2.4 and 11.1. Always bump each changed file by 0.1 from whatever value is in the file now. Leave unchanged assets alone.
    - _Requirements: 28.10_

  - [x] 37.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - Raise the `?v=` floors to the values set in 37.3 (expected `ghostbusters.js` 2.4 and `styles.css` 11.1).
    - Update the assertion that the tracker shares the Ghost_Sign's fixed rule so it matches the separate rules: the Ghost_Sign has its own fixed rule and `.gb-corner` carries the tracker's corner position.
    - Assert `.gb-corner` is defined in `styles.css` with `position: fixed` and `flex-direction: column`. Assert `ghostbusters.js` creates the wrapper and appends it to `document.body`, and does not append the toggle to the HUD element.
    - In `README.md` note the speaker button above the score in the bottom-right corner.
    - _Requirements: 28.1, 28.3, 28.5, 28.6, 28.10_

- [x] 38. Final checkpoint for revision 10 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.

- [x] 39. Revision 11: clearer hit voice lines (Requirement 29)

  - Frontend and tests only. No PHP, SQL, API, credit or schema change. Design: "Clearer hit voice lines (revision 11, Requirement 29)". Amends Requirements 26.18, 26.21 and 26.25.
  - [x] 39.1 Update `public/js/ghostsound.js`
    - Change `say(text)` to `say(text, opts)`. Accept `{ interrupt, pitch, rate, volume, delayMs }` and treat a boolean second argument as `{ interrupt: bool }`. Defaults: pitch 0.7, rate 0.9, volume 0.8, delayMs 0.
    - For `delayMs` above 0, schedule a timer tracked in a pending set. At the timer, drop the line when muted or when `speechSynthesis.speaking` or `.pending` is true. Clear every timer in `stopAll()` and `setMuted(true)`.
    - Track a `speaking` flag through the utterance `onstart`, `onend` and `onerror`. While set, the `hit` recipe uses 0.8 of its normal peak gain. Clear the flag in `stopAll()`.
    - _Requirements: 29.3, 29.5, 29.6, 29.7, 29.9, 29.10, 29.11_

  - [x] 39.2 Update `public/js/ghostbusters.js`
    - Replace the hit lines with `HIT_LINES = ['Gotcha!', 'Busted!', 'Begone, spirit!', 'Back to the grave!']`. Pick at random from the lines other than the last one used, and keep the 6 s window, stamped when the line is requested.
    - Call `say(line, { interrupt: false, pitch: 0.9, rate: 1.0, volume: 1, delayMs: 180 })`. Leave the Story_Line call sites unchanged unless one sets its own pitch or rate, in which case remove it so the new defaults apply.
    - _Requirements: 29.1, 29.2, 29.4, 29.8_

  - [x] 39.3 Bump the cache-busting versions in `public/index.html`
    - Verify the current values first (`ghostsound.js?v=1.0` and `ghostbusters.js?v=2.4` at the time of writing), then bump each changed asset by 0.1 (`ghostsound.js` to 1.1, `ghostbusters.js` to 2.5). Leave unchanged assets alone.
    - _Requirements: 29.12_

  - [x] 39.4 Update `tests/GhostSignMarkupTest.php` and `README.md`
    - Raise the `?v=` floors to the values set in 39.3. Assert `ghostbusters.js` contains "Gotcha!", "Busted!", "Begone, spirit!" and "Back to the grave!", and does not contain "One less haunting." or "Boo to you!". Assert `ghostsound.js` contains `delayMs`.
    - In `README.md`, update the voice line list to the four hit lines and note the new voice settings.
    - _Requirements: 29.1, 29.3, 29.6, 29.12_

- [x] 40. Final checkpoint for revision 11 - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise. The non-database suite must pass.
## Notes

- Task group 39 and checkpoint 40 (Requirement 29) replace the hit voice lines, add say(text, opts) with delay, drop-if-busy and a small hit-sound duck, and raise story-line pitch and rate. Frontend and tests only.

- Task group 37 and checkpoint 38 (Requirement 28) move the speaker button out of the HUD into a `.gb-corner` column wrapper that stacks it above the Live_Score_Tracker in the bottom-right corner, mounted at play start and removed at run end. Frontend and tests only.
- Task group 35 and checkpoint 36 (Requirement 27) shorten the wave voice line after Wave 1, move the speaker button to the top of the HUD, remove the Info_Box checkboxes and the session skip flag, and make the End_Screen close only through its X or action buttons (new `dismissOnEscape` modal option). Frontend and tests only.
- Task group 33 and checkpoint 34 (Requirements 25 and 26) fix the End_Screen that closed at once under fast clicking (new `dismissOnBackdrop` modal option, a 1.6 s GAME OVER overlay, a 500 ms button guard and a result title) and add an optional client-side sound layer in `ghostsound.js` (Web Audio effects, ambience and SpeechSynthesis voice lines, no audio files, no network and no Gemini). Frontend and tests only.
- Task group 31 and checkpoint 32 (Requirement 24) scroll the card grid to 12 px below the sticky header when the Countdown starts, re-check once before play, and add a `scroll-margin-top` fallback. Frontend and tests only.
- Task group 29 and checkpoint 30 (Requirement 23) shorten the Guest_Note, sort the rules shortest first from a fixed array, show the reward status in a shared yellow Callout and fix the Leaderboard local time by creating each `Intl.DateTimeFormat` separately without combining `dateStyle` or `timeStyle` with `timeZoneName`. Frontend and tests only.
- Task group 27 and checkpoint 28 (Requirement 22) add local date and time to the Top Ghost Busters board through `ended_at_unix`, a read-only `status` action, `ghost_next_eligible_at()` and a reward status line in the Info_Box and End_Screen. Reward rules stay a rolling 24 hours. Property 12 is updated and Property 14 is added.
- Task group 25 and checkpoint 26 close out the leaderboard INTERNAL ERROR report. The error no longer reproduces, the likely cause is a missing migration 006 on the dev database (unconfirmed), `envelope.php` now logs unexpected exceptions, and the remaining work is verification plus moving the `EnvelopeTest` log writes to a temp `APP_LOG_PATH`.
- Task group 23 and checkpoint 24 (Requirement 21) move the redirect to the Start press, add the instant next Wave and replace the timetable-based server ceilings with a human-speed ceiling and a new max-wave formula. Properties 2 and 3 are replaced and Property 13 is added. Leaderboard best scores can now exceed 250.
- Task group 21 and checkpoint 22 (Requirement 20) add the travel fade and mouse-approach dash to the ghost state machine and amend Requirement 19.4. Frontend only, verified by the manual checklist in the design.

- Task group 19 and checkpoint 20 (Requirement 19) replace the timer-based card eating of task 17.2 (Requirement 18.1 to 18.4) and the hide, peek and dart behavior (Requirements 9.3 to 9.6, 9.8, 9.10, 9.11) with ghost-driven bite-by-bite eating. Those criteria stay in requirements.md marked SUPERSEDED. Frontend only, verified by the manual checklist in the design.
- Task group 17 and checkpoint 18 add the Info_Box, the short guest meter label and the card-eating mechanic (Requirements 17 and 18). Frontend only, verified by the manual checklist in the design.
- Tasks marked with `*` are optional and can be skipped for a faster MVP.
- Each task references specific requirements for traceability.
- Property tests validate the 12 correctness properties from the design. Unit tests cover boundaries and endpoint behavior.
- Task group 11 and checkpoint 12 are a follow-up to the completed work. They replace the catalog-header launch button from task 8.4 with the Ghost_Sign and add the Countdown and Live_Score_Tracker. The manual checklist in the design's Testing Strategy covers behavior the PHP tests cannot reach.
- Task group 15 and checkpoint 16 replace the wide top HUD bar with a compact vertical fixed panel on the right side of the viewport. Frontend only.
- Task group 13 and checkpoint 14 revise the follow-up: the Ghost_Sign moves to the bottom-right and the Live_Score_Tracker takes the same spot as a bare number with no label.
- Frontend files have no JS test harness in this project, so tasks 8.x are verified by convention and manual review.
- No CRON script is built. The leaderboard pays no credits.
- Steering and doc discrepancies (flag only, do not edit steering files in this spec):
  - `product.md` section 6 still describes a daily 5-credit CRON payout to the top contributor, which was removed.
  - `product.md` section 6 ranks "video generations" at 2 points. This spec ranks Published_Explainers instead.
  - `product.md` section 8 marks Side Quest as deferred. This spec defines it as Ghost Busters.
  - `tech.md` says `collab_expire_overdue()` can run from the daily CRON (Spec 04). No CRON is built, and the function already runs on reads.
  - `structure.md` lists no leaderboard file. The `leaderboard` action lives in `api/ghost-quest.php`.
  - `sql/README.md` reserved rule names `ghost_quest_bonus`. Task 9.1 changes it to `quest_reward` with a flat +10.
  - The score rule uses `max(0, busted*10 - misses*5)` as a lower bound, because in-play Score clamps at 0 on each Miss.
  - "Approved collab" is read as `status = 'completed'`, with both requester and creator credited. This is an assumption to confirm.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "1.3", "2.1"] },
    { "id": 1, "tasks": ["1.2", "2.2", "2.3", "2.4", "2.5", "2.6", "2.7", "3.1"] },
    { "id": 2, "tasks": ["3.2"] },
    { "id": 3, "tasks": ["3.3", "3.4", "3.5"] },
    { "id": 4, "tasks": ["4"] },
    { "id": 5, "tasks": ["5.1"] },
    { "id": 6, "tasks": ["5.2", "5.3", "5.4", "5.5", "5.6", "5.7"] },
    { "id": 7, "tasks": ["6.1"] },
    { "id": 8, "tasks": ["7"] },
    { "id": 9, "tasks": ["6.2", "8.1", "8.2", "8.3"] },
    { "id": 10, "tasks": ["8.4", "9.1", "9.2"] },
    { "id": 11, "tasks": ["9.3"] },
    { "id": 12, "tasks": ["10"] },
    { "id": 13, "tasks": ["11.1", "11.2"] },
    { "id": 14, "tasks": ["11.3"] },
    { "id": 15, "tasks": ["11.4"] },
    { "id": 16, "tasks": ["11.5"] },
    { "id": 17, "tasks": ["11.6", "11.8"] },
    { "id": 18, "tasks": ["11.7"] },
    { "id": 19, "tasks": ["12"] },
    { "id": 20, "tasks": ["13.1", "13.2"] },
    { "id": 21, "tasks": ["13.3", "13.4"] },
    { "id": 22, "tasks": ["14"] },
    { "id": 23, "tasks": ["15.1", "15.2"] },
    { "id": 24, "tasks": ["15.3", "15.4"] },
    { "id": 25, "tasks": ["16"] },
    { "id": 26, "tasks": ["17.1"] },
    { "id": 27, "tasks": ["17.2"] },
    { "id": 28, "tasks": ["17.3"] },
    { "id": 29, "tasks": ["17.4"] },
    { "id": 30, "tasks": ["18"] },
    { "id": 31, "tasks": ["19.1"] },
    { "id": 32, "tasks": ["19.2"] },
    { "id": 33, "tasks": ["19.3"] },
    { "id": 34, "tasks": ["19.4"] },
    { "id": 35, "tasks": ["20"] },
    { "id": 36, "tasks": ["21.1"] },
    { "id": 37, "tasks": ["21.2"] },
    { "id": 38, "tasks": ["21.3"] },
    { "id": 39, "tasks": ["21.4"] },
    { "id": 40, "tasks": ["22"] },
    { "id": 41, "tasks": ["23.1", "23.3"] },
    { "id": 42, "tasks": ["23.2", "23.4"] },
    { "id": 43, "tasks": ["23.5"] },
    { "id": 44, "tasks": ["24"] },
    { "id": 45, "tasks": ["25.1"] },
    { "id": 46, "tasks": ["25.2"] },
    { "id": 47, "tasks": ["25.3"] },
    { "id": 48, "tasks": ["26"] },
    { "id": 49, "tasks": ["27.1"] },
    { "id": 50, "tasks": ["27.2"] },
    { "id": 51, "tasks": ["27.3", "27.4"] },
    { "id": 52, "tasks": ["27.6"] },
    { "id": 53, "tasks": ["27.5"] },
    { "id": 54, "tasks": ["28"] },
    { "id": 55, "tasks": ["29.1", "29.2", "29.3"] },
    { "id": 56, "tasks": ["29.4"] },
    { "id": 57, "tasks": ["29.5"] },
    { "id": 58, "tasks": ["30"] },
    { "id": 59, "tasks": ["31.1", "31.2"] },
    { "id": 60, "tasks": ["31.3"] },
    { "id": 61, "tasks": ["31.4"] },
    { "id": 62, "tasks": ["32"] },
    { "id": 63, "tasks": ["33.1", "33.2"] },
    { "id": 64, "tasks": ["33.3", "33.4"] },
    { "id": 65, "tasks": ["33.5"] },
    { "id": 66, "tasks": ["33.6"] },
    { "id": 67, "tasks": ["34"] },
    { "id": 68, "tasks": ["35.1", "35.3"] },
    { "id": 69, "tasks": ["35.2"] },
    { "id": 70, "tasks": ["35.4"] },
    { "id": 71, "tasks": ["35.5"] },
    { "id": 72, "tasks": ["36"] },
    { "id": 73, "tasks": ["37.1", "37.2"] },
    { "id": 74, "tasks": ["37.3"] },
    { "id": 75, "tasks": ["37.4"] },
    { "id": 76, "tasks": ["38"] },
    { "id": 77, "tasks": ["39.1"] },
    { "id": 78, "tasks": ["39.2"] },
    { "id": 79, "tasks": ["39.3"] },
    { "id": 80, "tasks": ["39.4"] },
    { "id": 81, "tasks": ["40"] }
  ]
}
```
