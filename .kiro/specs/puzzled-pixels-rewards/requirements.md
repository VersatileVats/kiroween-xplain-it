# Requirements Document

## Introduction

This spec adds server-verified scoring and credit rewards to Puzzled Pixels, the jigsaw mini-game defined in `.kiro/specs/puzzled-pixels/`. Today the game gives no credits and sends nothing to the server. After this spec, each Round is a server-side record: the server creates the Round, derives the starting rotations of the 12 Pieces from the Seed, measures the play time with its own clock, computes the score from the browser's reported turns and wrong drops, and pays credits to logged-in Members through the existing credit ledger.

The design follows the conventions of Ghost Busters (`api/lib/ghost_service.php`, `sql/migrations/006_ghost_sessions.sql`): a single-use session token, server-measured time, a plausibility check, and a transactional, idempotent payout. Credits go through `api/lib/credit_service.php`, the activity panel through `api/lib/activity_service.php`, and the leaderboard through `api/lib/leaderboard_service.php`.

This spec supersedes these statements of the original Puzzled Pixels spec:

- The scope note that the game gives no credits and writes no wallet, ledger or activity data, and the landing text in `public/index.html` that says the game "gives no credits".
- Requirement 2.8 (the Puzzle_Endpoint makes no wallet, ledger or activity change).
- Requirement 9.10 (the Puzzle_UI sends no result to the server).
- Requirement 12.3 (no new database table) and Requirement 13.8 (`DEPLOY.md` needs no change).
- The "Rewards" open question, which this spec answers.

`product.md` currently lists the side quest as the credit source and `tech.md` lists no Puzzled Pixels data. Both steering files are updated as part of this spec (Requirement 13).

Assumptions (defaults, because the owner did not override them):

- Puzzle wins do not count toward the daily top-contributor CRON award. That award keeps its current scoring of 2 points per generated video and 1 point per approved collab.
- Enlarging the Peek_Preview does not lower the score.
- Guests can play and see a score, but earn no credits and appear on no leaderboard.
- The daily reset uses the database server's calendar day, the same day boundary the existing daily CRON and leaderboard use.
- When the remaining daily allowance is smaller than the earned reward, the Member receives the remaining allowance instead of nothing.
- A "wrong drop" is a release of a Piece over the Board area that does not produce a Snap, or a keyboard Enter snap attempt over the Board that fails.
- The existing `GET api/ghost-quest.php?action=puzzle` stays unchanged. It creates no Round, so it can never reward. The Puzzle_UI no longer uses it.
- The game keeps no Gemini call and charges no credits to play.
- The existing UI layout stays unchanged. Only the win screen content and the server calls change.

## Glossary

- **Puzzled_Pixels**: the jigsaw mini-game defined in `.kiro/specs/puzzled-pixels/`.
- **Puzzle_Service**: the PHP helper file `api/lib/puzzle_service.php`.
- **Puzzle_Round_Service**: the new PHP helper file `api/lib/puzzle_round_service.php` that holds Round records, scoring, validation and payout. It reuses `credit_service.php`, `activity_service.php` and `leaderboard_service.php`.
- **Puzzle_Endpoint**: the POST actions `puzzle_start`, `puzzle_finish` and `puzzle_abandon` of `api/ghost-quest.php`. The existing GET action `puzzle` stays as it is and is not part of the Puzzle_Endpoint.
- **Guest_Round**: a Round_Record whose user id is NULL.
- **Puzzle_Board**: the Leaderboard board `puzzles`, titled "Top Puzzlers Today".
- **Puzzle_UI**: the browser script `public/js/puzzledpixels.js` and its styles in `public/css/styles.css`.
- **Round**: one play of Puzzled_Pixels, stored as one row in `xit_puzzle_rounds`.
- **Round_Id**: the random 64-character hexadecimal token that identifies one Round. It is valid for one finish call only.
- **Round_Record**: the row in `xit_puzzle_rounds` for one Round.
- **Seed**: the random 32-bit unsigned integer of the Round, as defined in the original spec.
- **Start_Rotations**: the list of 12 starting rotations, one per Piece index 0 to 11, each 90, 180 or 270 degrees, derived by the Puzzle_Service from the Seed.
- **Minimum_Turns**: the sum over the 12 Pieces of the quarter turns needed to bring the Piece upright: 0 degrees needs 0, 90 or 270 degrees needs 1, 180 degrees needs 2.
- **Reported_Turns**: the count of Rotation_Steps the browser reports at finish.
- **Extra_Turns**: Reported_Turns minus Minimum_Turns.
- **Wrong_Drops**: the count the browser reports of Piece releases over the Board that did not Snap.
- **Elapsed_Seconds**: the whole seconds (rounded down) between the server `started_at` and the server finish time, both read from the database clock.
- **Score**: the integer the Puzzle_Round_Service computes from Elapsed_Seconds, Extra_Turns and Wrong_Drops.
- **Valid_Finish**: a finish call that passes the plausibility checks of Requirement 6 on an open, unexpired Round.
- **Reward_Credits**: the credits the Puzzle_Round_Service pays for one Valid_Finish, before the daily cap is applied.
- **Daily_Cap**: the maximum of 10 credits per Member per calendar day that Puzzled_Pixels may pay.
- **Puzzle_Reward**: the ledger entry of type `puzzle_reward` that pays Reward_Credits.
- **Best_Daily_Score**: the highest Score a Member reached on a given calendar day through a Valid_Finish.
- **Member**: a registered, logged-in user with a verified email.
- **Guest**: a visitor who is not logged in.
- **Credit_Ledger**: the table `xit_credit_ledger` and its helpers in `api/lib/credit_service.php`.
- **Activity_Panel**: the private per-user activity list served through `api/lib/activity_service.php`.
- **Leaderboard**: the public dashboard served through `api/lib/leaderboard_service.php`.

## Requirements

### Requirement 1: Server-side Round start

**User Story:** As a maintainer, I want every Round to begin as a server record with a single-use id, so that results can be verified later.

#### Acceptance Criteria

1. WHEN a client sends `POST api/ghost-quest.php?action=puzzle_start`, THE Puzzle_Endpoint SHALL select an image and create a Seed with the logic of the Puzzle_Service, insert a Round_Record, and return the standard envelope containing the Round fields of the original spec plus `round_id` and `start_rotations`.
2. THE Puzzle_Round_Service SHALL store in the Round_Record the image URL, the Seed, the user id (NULL for a Guest), the server start time taken from the database clock, and the Minimum_Turns.
3. THE Puzzle_Round_Service SHALL create each Round_Id with a cryptographically secure random source.
4. IF the Puzzle_Pool is empty, THEN THE Puzzle_Endpoint SHALL return `{ "ok": true, "data": { "available": false } }` and SHALL create no Round_Record.
5. WHERE the client passes the optional parameter `exclude`, THE Puzzle_Endpoint SHALL apply the same validation and exclusion behavior as the original spec (422 for an invalid URL, a different image when the Puzzle_Pool holds two or more images).
6. THE Puzzle_Endpoint SHALL accept Round starts from Guests and Members.
7. IF the HTTP method of `puzzle_start` is not POST, THEN THE Puzzle_Endpoint SHALL return the 405 error envelope used by the other actions of `api/ghost-quest.php`.
8. WHEN a Member or Guest starts a Round, THE Puzzle_Endpoint SHALL apply the rate limit of 60 Round starts per 10 minutes per client through `rate_limit_take()`, keyed by user id for a Member and by client address for a Guest, and WHEN the limit is exceeded, THE Puzzle_Endpoint SHALL return a 429 error envelope.
9. THE Puzzle_Endpoint SHALL return no Minimum_Turns, no score data and none of the forbidden fields of Requirement 2.6 and 2.7 of the original spec.
10. WHEN the Puzzle_Round_Service creates a Round_Record, THE Puzzle_Round_Service SHALL delete the open Round_Records of the same Member that are older than 30 minutes, so abandoned Rounds do not accumulate.
11. WHEN the Puzzle_Round_Service creates a Round_Record, THE Puzzle_Round_Service SHALL delete open Guest_Rounds that are older than 24 hours, at most 100 per start, so the table cannot grow without bound and no CRON job is needed.
12. THE Puzzle_Endpoint SHALL leave the existing GET action `puzzle` unchanged, and THE existing GET action `puzzle` SHALL create no Round_Record and pay no credits.
13. THE Puzzle_UI SHALL start every Round through the POST action `puzzle_start` and SHALL not call the GET action `puzzle`.

### Requirement 2: Server-derived Start_Rotations

**User Story:** As a maintainer, I want the starting rotations to come from the Seed on the server, so that the server knows the minimum number of turns.

#### Acceptance Criteria

1. THE Puzzle_Service SHALL derive the Start_Rotations deterministically from the Seed with a function `puzzle_start_rotations(int $seed)`, using a random stream that is separate from the stream of the Tear_Map.
2. THE Puzzle_Service SHALL give every Piece a Start_Rotation of 90, 180 or 270 degrees, so that no Piece starts upright.
3. THE Puzzle_Service SHALL compute Minimum_Turns with a function `puzzle_minimum_turns(array $startRotations)`, where 0 degrees counts 0, 90 or 270 degrees counts 1 and 180 degrees counts 2.
4. THE Puzzle_Endpoint SHALL return the Start_Rotations as a list of 12 integers indexed by Piece index.
5. WHEN a Round starts, THE Puzzle_UI SHALL apply the returned Start_Rotations to the 12 Pieces and SHALL generate no starting rotation of its own.
6. WHEN the player activates "Shuffle again", THE Puzzle_UI SHALL re-shuffle only the Tray order and SHALL keep each unplaced Piece at its current rotation, so the Minimum_Turns of the Round stays valid.
7. FOR ALL Seeds, calling `puzzle_start_rotations` twice with the same Seed SHALL return the same list (determinism).
8. FOR ALL Seeds, THE Puzzle_Service SHALL return a list of exactly 12 values, each in the set 90, 180 and 270 (invariant).
9. FOR ALL Seeds, Minimum_Turns SHALL be at least 12 and at most 24 (invariant).

### Requirement 3: Turn and wrong-drop counting in the browser

**User Story:** As a player, I want my turns and wrong drops counted during play, so that the server can score my Round.

#### Acceptance Criteria

1. WHEN the player turns a Piece by one Rotation_Step in either direction, THE Puzzle_UI SHALL increase its turn counter by 1.
2. WHEN the player releases a Piece over the Board and no Snap occurs, THE Puzzle_UI SHALL increase its wrong-drop counter by 1.
3. WHEN the player releases a Piece in a Tray or outside the Board, THE Puzzle_UI SHALL leave the wrong-drop counter unchanged.
4. WHEN the player enlarges or dismisses the Peek_Preview, THE Puzzle_UI SHALL leave the turn counter, the wrong-drop counter and the score unchanged.
5. WHEN the player activates "Shuffle again", THE Puzzle_UI SHALL leave the turn counter and the wrong-drop counter unchanged.
6. THE Puzzle_UI SHALL keep the existing single-line status showing placed, time and turns, and SHALL keep the existing layout of the controls, pieces grid, reference image and Board.
7. WHEN the player presses Enter to snap a Piece that is over the Board and no Snap occurs, THE Puzzle_UI SHALL increase its wrong-drop counter by 1.

### Requirement 4: Finish call

**User Story:** As a player, I want my finished Round sent to the server, so that I get a verified score and my reward.

#### Acceptance Criteria

1. WHEN the Win_State starts, THE Puzzle_UI SHALL send `POST api/ghost-quest.php?action=puzzle_finish` with a JSON body containing `round_id`, `turns` and `wrong_drops`, and no score, no time and no placement data.
2. WHEN the Puzzle_Endpoint receives `puzzle_finish`, THE Puzzle_Endpoint SHALL validate that `round_id` matches the 64-character hexadecimal format and that `turns` and `wrong_drops` are integers from 0 to 10000, and IF a value is invalid, THEN THE Puzzle_Endpoint SHALL return a 422 error envelope.
3. THE Puzzle_Round_Service SHALL ignore every client-supplied score, time, rotation list and placement value.
4. IF the Round_Id is unknown, including a Round_Id whose open Round_Record was deleted by the cleanup of Requirement 1.10 or 1.11, THEN THE Puzzle_Endpoint SHALL return a 404 error envelope.
5. IF the Round_Record belongs to a Member and the session user is not that Member, THEN THE Puzzle_Endpoint SHALL return a 404 error envelope with the same message as for an unknown Round_Id, so Round_Ids of other Members cannot be probed.
6. IF the Round_Record belongs to a Member and the caller is a Guest, THEN THE Puzzle_Endpoint SHALL return a 404 error envelope with the same message as for an unknown Round_Id.
7. IF the Round_Record is already closed, THEN THE Puzzle_Endpoint SHALL return a 409 error envelope and SHALL change no Round_Record, wallet, ledger or activity data.
8. IF the HTTP method of `puzzle_finish` is not POST, THEN THE Puzzle_Endpoint SHALL return the 405 error envelope used by the other actions of `api/ghost-quest.php`.
9. WHEN the Puzzle_Endpoint accepts a finish call, THE Puzzle_Round_Service SHALL close the Round_Record in the same database transaction in which it marks the Round as finished, so each Round_Id works for one finish call only.
10. THE Puzzle_Endpoint SHALL return the Score, Elapsed_Seconds, the credits earned, the reason code of Requirement 12 and, for a Member, the new wallet balance.
11. WHEN the Puzzle_Endpoint handles a Valid_Finish for a Guest_Round, THE Puzzle_Endpoint SHALL return the Score and the reason `guest` with 0 credits, whether the caller is a Guest or a Member.

### Requirement 5: Score calculation

**User Story:** As a player, I want a fair score that rewards speed and clean play, so that better play earns a higher score.

#### Acceptance Criteria

1. THE Puzzle_Round_Service SHALL compute the Score as `max(100, 1000 - 2 * Elapsed_Seconds - 10 * Extra_Turns - 15 * Wrong_Drops)` using integer arithmetic.
2. THE Puzzle_Round_Service SHALL compute Elapsed_Seconds from the `started_at` value of the Round_Record and the database clock at the time of the finish call.
3. THE Puzzle_Round_Service SHALL compute Extra_Turns as Reported_Turns minus Minimum_Turns, using the Minimum_Turns stored in the Round_Record.
4. THE Puzzle_Round_Service SHALL implement the Score calculation as a pure function `puzzle_compute_score(int $elapsedSeconds, int $extraTurns, int $wrongDrops): int`.
5. FOR ALL non-negative Elapsed_Seconds, Extra_Turns and Wrong_Drops, THE Score SHALL be at least 100 and at most 1000 (invariant).
6. FOR ALL non-negative inputs, increasing any one of Elapsed_Seconds, Extra_Turns or Wrong_Drops while the other two stay fixed SHALL never raise the Score (metamorphic property).
7. FOR ALL non-negative inputs, THE `puzzle_compute_score` function SHALL return the same Score when called twice with the same inputs (determinism).

### Requirement 6: Plausibility checks

**User Story:** As a maintainer, I want impossible results rejected, so that cheating does not earn credits.

#### Acceptance Criteria

1. IF Elapsed_Seconds is less than 20, THEN THE Puzzle_Round_Service SHALL reject the finish as invalid, record Score 0, award no credits and close the Round_Record.
2. IF Reported_Turns is less than the Minimum_Turns of the Round_Record, THEN THE Puzzle_Round_Service SHALL reject the finish as invalid, record Score 0, award no credits and close the Round_Record.
3. IF more than 30 minutes (1800 seconds) have passed between `started_at` and the finish call, THEN THE Puzzle_Round_Service SHALL treat the Round as expired, record Score 0, award no credits and close the Round_Record.
4. WHEN the Puzzle_Round_Service rejects a finish as invalid or expired, THE Puzzle_Endpoint SHALL return HTTP status 200 with the Score 0, 0 credits and the matching reason code, so the Puzzle_UI can show the reason.
5. THE Puzzle_Round_Service SHALL implement the plausibility decision as a pure function `puzzle_validate_finish(int $elapsedSeconds, int $reportedTurns, int $minimumTurns): string` that returns `valid`, `too_fast`, `too_few_turns` or `expired`.
6. FOR ALL inputs, `puzzle_validate_finish` SHALL return `expired` when Elapsed_Seconds is greater than 1800, otherwise `too_fast` when Elapsed_Seconds is less than 20, otherwise `too_few_turns` when Reported_Turns is less than Minimum_Turns, otherwise `valid` (decision order).
7. FOR ALL Minimum_Turns, a finish with Elapsed_Seconds from 20 to 1800 and Reported_Turns equal to Minimum_Turns SHALL be valid (boundary).

### Requirement 7: Give up and expiry

**User Story:** As a player, I want giving up to cost nothing and earn nothing, so that quitting is safe.

#### Acceptance Criteria

1. WHEN the player confirms "Give up", THE Puzzle_UI SHALL send `POST api/ghost-quest.php?action=puzzle_abandon` with the `round_id`, and SHALL close the game whether or not the call succeeds.
2. WHEN the Puzzle_Endpoint receives a valid `puzzle_abandon` call for an open Round_Record, THE Puzzle_Round_Service SHALL close the Round_Record with Score 0 and 0 credits.
3. IF a `puzzle_abandon` call names an unknown, foreign or already closed Round_Id, THEN THE Puzzle_Endpoint SHALL return the same error envelope as `puzzle_finish` for that case (404 or 409).
4. IF a Round_Record stays open and 30 minutes pass, THEN THE Puzzle_Round_Service SHALL treat the Round as expired, so a later finish call returns the `expired` result of Requirement 6, unless the cleanup of Requirement 1.10 or 1.11 deleted the Round_Record first, in which case the finish call returns the 404 of Requirement 4.4.
5. THE Puzzle_Round_Service SHALL pay no credits and write no ledger, activity or leaderboard data for a given-up or expired Round.

### Requirement 8: Reward rules

**User Story:** As a Member, I want to earn a few credits for solving puzzles quickly and cleanly, so that the game feels rewarding without being exploitable.

#### Acceptance Criteria

1. WHEN a Member completes a Valid_Finish with a Score below 600, THE Puzzle_Round_Service SHALL set Reward_Credits to 1.
2. WHEN a Member completes a Valid_Finish with a Score from 600 to 849, THE Puzzle_Round_Service SHALL set Reward_Credits to 2.
3. WHEN a Member completes a Valid_Finish with a Score of 850 or higher, THE Puzzle_Round_Service SHALL set Reward_Credits to 3.
4. THE Puzzle_Round_Service SHALL implement the tier decision as a pure function `puzzle_reward_for_score(int $score): int`.
5. IF a Guest completes a Valid_Finish, THEN THE Puzzle_Round_Service SHALL set the credits paid to 0 and SHALL write no ledger, activity or leaderboard data for that Round.
6. WHILE a user is a Guest or has no verified email, THE Puzzle_Round_Service SHALL pay no credits to that user.
7. FOR ALL Scores, `puzzle_reward_for_score` SHALL return a value from the set 1, 2 and 3 (invariant).
8. FOR ALL pairs of Scores where the first is less than or equal to the second, `puzzle_reward_for_score` of the first SHALL be less than or equal to `puzzle_reward_for_score` of the second (monotonicity).
9. THE Puzzle_Round_Service SHALL implement the boundary Scores 599, 600, 849 and 850 as 1, 2, 2 and 3 credits.

### Requirement 9: Daily cap

**User Story:** As a maintainer, I want a daily limit on puzzle credits, so that the game cannot be farmed.

#### Acceptance Criteria

1. THE Puzzle_Round_Service SHALL pay a Member at most 10 credits per calendar day through Puzzle_Reward entries.
2. WHEN the Puzzle_Round_Service computes the credits to pay, THE Puzzle_Round_Service SHALL sum the Member's Puzzle_Reward ledger amounts for the current database calendar day and SHALL pay the smaller of Reward_Credits and the remaining Daily_Cap allowance.
3. IF the remaining Daily_Cap allowance is 0, THEN THE Puzzle_Round_Service SHALL pay 0 credits, write no Puzzle_Reward entry, still record the Score and set the reason code to `daily_cap`.
4. THE Puzzle_Round_Service SHALL implement the cap decision as a pure function `puzzle_apply_daily_cap(int $rewardCredits, int $paidToday): int`.
5. THE Puzzle_Round_Service SHALL read the paid-today sum inside the payout transaction while holding the wallet row lock, so two concurrent finishes cannot exceed the Daily_Cap.
6. FOR ALL Reward_Credits from 1 to 3 and paid-today values from 0 to 20, `puzzle_apply_daily_cap` SHALL return a value from 0 to Reward_Credits, and the sum of paid-today and the returned value SHALL not exceed 10 unless paid-today already exceeded 10 (invariant).
7. FOR ALL sequences of Valid_Finishes by one Member on one day, the total paid SHALL not exceed 10 credits (invariant).

### Requirement 10: Atomic, idempotent payout

**User Story:** As a maintainer, I want every payout recorded once in the ledger, so that balances always reconcile.

#### Acceptance Criteria

1. THE Puzzle_Round_Service SHALL pay a Puzzle_Reward through the same ledger helpers in `api/lib/credit_service.php` as other credit changes, with the Round_Record id as the reference.
2. THE Puzzle_Round_Service SHALL register the entry type `puzzle_reward` in `api/lib/entry_types.php`, following the registration of `quest_reward`.
3. THE Puzzle_Round_Service SHALL perform the wallet update, the Puzzle_Reward ledger row, the Activity_Panel row and the closing of the Round_Record in one database transaction, and WHEN any step fails, THE Puzzle_Round_Service SHALL roll back all of them.
4. THE Puzzle_Round_Service SHALL lock the Round_Record row and the Member's wallet row inside the transaction, so a Round_Id cannot pay twice under concurrent finish calls.
5. THE Puzzle_Round_Service SHALL write at most one Puzzle_Reward entry per Round_Record.
6. WHEN a finish call is repeated for a closed Round_Record, THE Puzzle_Round_Service SHALL change no wallet, ledger, activity or Round_Record data (idempotence).
7. IF the payout transaction fails, THEN THE Puzzle_Endpoint SHALL return a 500 error envelope and SHALL leave the Round_Record open, so the browser may retry the same finish call.
8. FOR ALL Members after any sequence of finish calls, THE wallet `balance` SHALL equal the sum of the Member's ledger rows (reconciliation invariant).
9. THE Puzzle_Round_Service SHALL make no Gemini call and SHALL charge no credits for starting or finishing a Round.

### Requirement 11: Activity Panel and Leaderboard

**User Story:** As a Member, I want my puzzle results in my activity list and my best score on the leaderboard, so that I can see my progress and compare with others.

#### Acceptance Criteria

1. THE Activity_Panel SHALL accept the new event type `puzzle_reward` in the existing activity log, and THE project SHALL change no existing table to support it.
2. WHEN a Member receives a Puzzle_Reward of more than 0 credits, THE Puzzle_Round_Service SHALL write one Activity_Panel row of type `puzzle_reward` through the existing activity helper, with the credits earned in the `amount` field and the Score in the title snapshot text "Puzzled Pixels score N" (N is the Score).
3. THE Activity_Panel SHALL show the `puzzle_reward` row only to the user who earned it.
4. WHEN the activity view merges the Activity_Panel with the Credit_Ledger, THE Puzzle_UI SHALL hide the `puzzle_reward` activity event, as it does for `quest_reward`, and THE Credit_Ledger entry of type `puzzle_reward` SHALL be labelled "Puzzled Pixels reward" for the player.
5. WHEN a Member completes a Valid_Finish, THE Puzzle_Round_Service SHALL store the Score in the Round_Record.
6. THE Leaderboard SHALL provide a third board `puzzles`, titled "Top Puzzlers Today", and SHALL leave the existing boards `contributors` and `ghosts` unchanged.
7. THE Puzzle_Board SHALL rank each Member by the Member's Best_Daily_Score, derived from the finished Round_Records of the current calendar day, and SHALL list the username and the score only, with no email, user id or Round_Id.
8. THE Puzzle_Board SHALL list at most 10 entries, with ties broken by the earlier finish time.
9. THE Puzzle_Board SHALL follow Valid_Finishes and not payouts, so a Member who reached the Daily_Cap and received 0 credits still appears on the Puzzle_Board.
10. THE Puzzle_Board SHALL not list Guests, Guest_Rounds, given-up Rounds, expired Rounds or rejected finishes.
11. IF a Member has no Valid_Finish on the current calendar day, THEN THE Puzzle_Board SHALL omit that Member.
12. WHEN the board name passed to the Leaderboard is `puzzles`, THE Leaderboard endpoint and service SHALL accept it, and WHEN the board name is unknown, THE Leaderboard endpoint SHALL keep returning the existing error.
13. THE daily top-contributor CRON award SHALL not count Puzzled_Pixels Rounds.

### Requirement 12: Win screen content

**User Story:** As a player, I want the win screen to show my verified score and what I earned, so that I understand the result.

#### Acceptance Criteria

1. WHEN the Win_State starts, THE Puzzle_UI SHALL show a pending state while the finish call is running, and SHALL keep the "Close" and "Play again" buttons usable.
2. WHEN the Puzzle_Endpoint returns the finish result, THE Puzzle_UI SHALL show the server Score, the server Elapsed_Seconds, the turn count, the wrong-drop count and the credits earned.
3. THE Puzzle_UI SHALL base every displayed result value on the finish response and SHALL show no locally computed score.
4. THE Puzzle_Endpoint SHALL return exactly one reason code from the set `rewarded`, `guest`, `daily_cap`, `too_fast`, `too_few_turns` and `expired`.
5. WHEN the reason code is `rewarded`, THE Puzzle_UI SHALL show the credits earned and the new balance, and SHALL refresh the wallet balance shown in the site header.
6. WHEN the reason code is `guest`, THE Puzzle_UI SHALL show the Score and a message that logging in is needed to earn credits.
7. WHEN the reason code is `daily_cap`, THE Puzzle_UI SHALL show the Score and a message that the daily limit of 10 puzzle credits is reached.
8. WHEN the reason code is `too_fast`, `too_few_turns` or `expired`, THE Puzzle_UI SHALL show a message that the result was not counted and no credits were given.
9. IF the finish call fails with a network error or an HTTP 5xx status, THEN THE Puzzle_UI SHALL show a message that the result could not be saved, with a "Try again" button that repeats the same finish call.
10. THE Puzzle_UI SHALL render all server-provided text with `textContent`.
11. THE Puzzle_UI SHALL announce the result message through the existing `aria-live` region.
12. WHEN the player activates "Play again", THE Puzzle_UI SHALL start a new Round through `puzzle_start` with `exclude` set to the finished Round's `image_url`.
13. IF the finish call returns HTTP 404 or 409, THEN THE Puzzle_UI SHALL show a message that the result was not counted and no credits were given, and SHALL show no "Try again" button and make no retry.

### Requirement 13: Data model, migration and documentation

**User Story:** As a maintainer, I want a clean additive migration and updated docs, so that deployment stays simple and the specs agree.

#### Acceptance Criteria

1. THE project SHALL add the migration `sql/migrations/007_puzzle_rounds.sql` that creates the table `xit_puzzle_rounds` with `CREATE TABLE IF NOT EXISTS`, and the migration SHALL change no existing table.
2. THE table `xit_puzzle_rounds` SHALL hold the columns `id`, `user_id` (nullable, foreign key to `xit_users` with `ON DELETE CASCADE`), `round_token` (unique, `CHAR(64)`), `image_url`, `seed`, `minimum_turns`, `status`, `score`, `elapsed_seconds`, `turns`, `wrong_drops`, `credits_awarded`, `started_at` and `ended_at`.
3. THE column `status` SHALL hold one of `open`, `finished`, `invalid`, `expired` and `abandoned`, enforced by a `CHECK` constraint.
4. THE column `credits_awarded` SHALL be limited to the values 0 to 3 by a `CHECK` constraint.
5. THE table SHALL have an index on `user_id, ended_at` and an index that supports the daily Best_Daily_Score query.
6. THE migration SHALL express the new table only as an additive file in `sql/migrations/`, and no endpoint SHALL run ad-hoc SQL to create it.
7. THE project SHALL update `.kiro/steering/product.md` so that the Side Quest section lists Puzzled Pixels as a credit source with the reward tiers and the Daily_Cap, and SHALL update `.kiro/steering/tech.md` so that it records the new table, the entry type `puzzle_reward` and the rule that the server alone computes the Score.
8. THE project SHALL update the original `puzzled-pixels` spec files, or add a note in them, that this spec supersedes the statements listed in the Introduction.
9. THE project SHALL list the migration `007_puzzle_rounds.sql` after `006_ghost_sessions.sql` in the import order of `sql/README.md` and in `manual_import_sql` of `deploy/bundle-manifest.json`, and SHALL mirror the table in `sql/schema.sql`.
10. WHEN the Puzzle_UI script or `public/css/styles.css` or any other existing script under `public/` changes for this spec, THE change SHALL bump the `?v=` value of each changed file by 0.1 in `public/index.html` in the same change.
11. THE project SHALL update `DEPLOY.md` only if `DEPLOY.md` lists migration files that a later migration must follow; the current `DEPLOY.md` lists none after 004 and needs no change.
12. THE column `image_url` SHALL be `VARCHAR(255)`, which holds the longest URL that `SCENE_IMAGE_URL_PATTERN` (`MEDIA_SCENE_URL_PATTERN` in `api/lib/media.php`) allows, namely 163 characters (`uploads/scenes/` 15, slug 120, `/` 1, `v` plus 3 digits 4, `-scene-` 7, 2 digits 2, `-` plus 8 hex 9, `.webp` 5).
13. THE landing text of the Puzzled Pixels section in `public/index.html` SHALL describe the credit rewards and the Daily_Cap instead of the sentence that the game gives no credits.

### Requirement 14: Security and privacy

**User Story:** As a maintainer, I want the reward flow to leak nothing and resist tampering, so that credits cannot be forged.

#### Acceptance Criteria

1. THE Puzzle_Endpoint SHALL derive the user id of a Round from the session and SHALL never read a user id from the request.
2. THE Puzzle_Endpoint SHALL use PDO prepared statements for every query on `xit_puzzle_rounds`.
3. THE Puzzle_Endpoint SHALL return no email, password hash, session token, other user id or other Member's Round_Id.
4. THE Puzzle_Round_Service SHALL log failures to `logs/log.txt` through the existing application logger and SHALL log no secrets and no Round_Id.
5. THE Puzzle_Endpoint SHALL require `Content-Type: application/json` for `puzzle_finish` and `puzzle_abandon` bodies and SHALL return a 422 error envelope for a malformed body.
6. THE Puzzle_Service and the Puzzle_Round_Service SHALL contain no Gemini client call.
7. THE `api/ghost-quest.php` file SHALL keep the thin-endpoint pattern, and the Round, scoring, validation and payout logic SHALL live in `api/lib/puzzle_round_service.php` and `api/lib/puzzle_service.php`.

### Requirement 15: Tests

**User Story:** As a maintainer, I want the scoring and payout logic covered by tests, so that later changes stay safe.

#### Acceptance Criteria

1. THE project SHALL add tests under `tests/` that mirror `api/lib/puzzle_round_service.php` and the new functions in `api/lib/puzzle_service.php`.
2. THE tests SHALL verify the score bounds, the monotonicity and the determinism of `puzzle_compute_score` with at least 100 generated inputs.
3. THE tests SHALL verify the boundary results of `puzzle_validate_finish` at 19, 20, 1800 and 1801 seconds, and for Reported_Turns equal to and one below Minimum_Turns.
4. THE tests SHALL verify the reward tiers at the Scores 599, 600, 849 and 850, and the monotonicity of `puzzle_reward_for_score`.
5. THE tests SHALL verify `puzzle_apply_daily_cap` for paid-today values from 0 to 12.
6. THE tests SHALL verify `puzzle_start_rotations` for determinism, the value set and `puzzle_minimum_turns` bounds with at least 100 random Seeds.
7. THE tests SHALL verify with a database fixture that a repeated finish call for one Round_Id writes exactly one Puzzle_Reward and leaves the balance equal to the ledger sum.
8. THE tests SHALL verify that a Guest Round, an invalid finish, an expired Round and a given-up Round write no ledger or activity row.
9. THE tests SHALL verify that a Member cannot finish another Member's Round and that a Guest cannot finish a Member's Round.
10. THE tests SHALL verify that the Daily_Cap holds across several finishes on one day and that a payout is trimmed to the remaining allowance.
11. THE tests SHALL verify that `puzzle_finish` ignores a client-supplied `score` field.
12. THE tests SHALL verify that the Puzzle_Board lists usernames and scores only, no email, ranks by the best valid score of the day, limits to 10 entries, excludes Guest_Rounds and non-finished Rounds, and still lists a Member at the Daily_Cap.
13. THE tests SHALL verify that the `puzzle_reward` activity row stores the credits in `amount` and "Puzzled Pixels score N" in the title snapshot.
14. THE tests SHALL verify that a finish for a Guest_Round returns the reason `guest` for a Guest caller and for a Member caller, and that a finish for a cleaned-up Round returns 404.
15. THE tests SHALL verify that starting a Round deletes open Guest_Rounds older than 24 hours, at most 100 per start.
16. THE tests SHALL verify that `sql/README.md` and `deploy/bundle-manifest.json` list `007_puzzle_rounds.sql` after `006_ghost_sessions.sql`.
17. THE tests SHALL verify that the existing GET action `puzzle` creates no Round_Record.

## Open Questions

1. **Time zone of the day boundary:** The daily cap and Best_Daily_Score use the database calendar day. Confirm if the project owner wants a fixed time zone instead.
2. **Reward balance:** The tiers of 1, 2 and 3 credits against the 20-credit generation cost mean about 7 solved puzzles per generated explainer at the daily cap. The owner should confirm this pace.

Resolved and removed: Guest Round retention (Requirement 1.11, 24-hour cleanup without CRON).
