# Design Document: Puzzled Pixels Rewards

## Overview

This design adds server-verified scoring and credit rewards to Puzzled Pixels. A Round becomes a row in a new table `xit_puzzle_rounds`. The server creates the Round, derives the 12 starting rotations from the Seed, measures time with the database clock, computes the Score from the reported turns and wrong drops, and pays 1 to 3 credits to a logged-in Member through the existing credit ledger. A Member can earn at most 10 puzzle credits per database calendar day.

The design copies the Ghost Busters pattern in `api/lib/ghost_service.php`: a single-use token, a server-measured clock, a plausibility check, a wallet-locked transaction and an idempotent ledger key. It adds no Gemini call and charges nothing to play.

Key decisions:

- All pure rules (rotations, minimum turns, score, validation, reward tier, daily cap) are small functions. Rotation and minimum-turn functions go in `api/lib/puzzle_service.php`. Score, validation, tier and cap functions go in the new `api/lib/puzzle_round_service.php`. This keeps them testable with property-based tests.
- The finish call runs in one transaction that locks the Round row, then the wallet row. The paid-today sum is read as a locking read under the wallet lock.
- The browser layout stays as it is. Only the Round start source, the counters, the "Shuffle again" rule, the give-up call and the win screen change.

### Resolved Against the Existing Code

An earlier draft of this design listed places where the requirements and the existing code disagreed. The requirements now absorb every one of them, so no mismatch remains. The design decisions behind them:

- The Leaderboard gets a third board `puzzles`, because the existing boards (`contributors`, `ghosts`) each have their own SQL, rank branch and tab (Req 11.6, 11.12).
- `xit_activity_log` has no score column, so the credits go into `amount` and the Score into the title snapshot text (Req 11.1, 11.2). The activity event is hidden in the merged activity view, like `quest_reward` (Req 11.4).
- The import order lives in `sql/README.md` and `deploy/bundle-manifest.json`. `DEPLOY.md` needs no change (Req 13.9, 13.11).
- `GET puzzle` stays unchanged and the three POST actions are added (Req 1.12, 1.13).
- The rotation stream uses its own salt, separate from the Tear_Map stream (Req 2.1).
- A Round deleted by cleanup finishes with 404, and the UI does not retry on 404 or 409 (Req 4.4, 7.4, 12.13).
- A Guest_Round always returns reason `guest`, whoever the caller is (Req 4.11).
- The landing text, cache busting and `image_url` length are covered by Req 13.13, 13.10 and 13.12.

## Architecture

```mermaid
flowchart LR
  UI["puzzledpixels.js"] -->|POST puzzle_start| EP["api/ghost-quest.php"]
  UI -->|POST puzzle_finish / puzzle_abandon| EP
  EP --> RS["lib/puzzle_round_service.php"]
  RS --> PS["lib/puzzle_service.php (pick round, rotations, min turns)"]
  RS --> CS["lib/credit_service.php credit_apply()"]
  RS --> AS["lib/activity_service.php activity_record()"]
  RS --> DB[("xit_puzzle_rounds, xit_wallets, xit_credit_ledger, xit_activity_log")]
  LB["lib/leaderboard_service.php (puzzles board)"] --> DB
  EP -->|GET leaderboard&board=puzzles| LB
```

Round lifecycle:

```mermaid
stateDiagram-v2
  [*] --> open: puzzle_start
  open --> finished: valid finish
  open --> invalid: too_fast / too_few_turns
  open --> expired: finish after 1800 s
  open --> abandoned: puzzle_abandon
  finished --> [*]
  invalid --> [*]
  expired --> [*]
  abandoned --> [*]
```

Finish sequence (Member):

```mermaid
sequenceDiagram
  participant B as Browser
  participant E as ghost-quest.php
  participant S as puzzle_round_service
  participant D as MySQL
  B->>E: POST puzzle_finish {round_id, turns, wrong_drops}
  E->>S: puzzle_round_finish(pdo, userId|null, token, turns, drops)
  S->>D: BEGIN
  S->>D: SELECT round ... FOR UPDATE (with TIMESTAMPDIFF elapsed)
  S->>S: ownership, status, validate, score, tier
  S->>D: SELECT wallet FOR UPDATE
  S->>D: SELECT SUM(puzzle_reward today) FOR UPDATE
  S->>D: credit_apply(trimmed, 'puzzle_reward', key puzzle_reward:ID)
  S->>D: activity_record('puzzle_reward')
  S->>D: UPDATE round (status, score, ended_at ...)
  S->>D: COMMIT
  S-->>E: result
  E-->>B: {ok:true, data:{score, elapsed_seconds, credits, reason, balance}}
```

## Components and Interfaces

### `sql/migrations/007_puzzle_rounds.sql` (new, mirrored in `sql/schema.sql`)

Additive, repeatable, `CREATE TABLE IF NOT EXISTS` only. See Data Models. The same DDL is appended to `sql/schema.sql` with a "mirrors migration 007" comment, as for 005 and 006.

### `api/lib/entry_types.php`

Append `entry_type_register('puzzle_reward');` after `quest_reward`. Nothing else changes (Req 10.2).

### `api/lib/activity_service.php`

Add `'puzzle_reward'` to `ACTIVITY_EVENT_TYPES`. No other change. `activity_list()` already returns `explainer_title` and `amount`, and only to the owning user (Req 11.1 to 11.3).

### `api/lib/puzzle_service.php` (additions, pure)

```php
const PUZZLE_ROTATION_SEED_SALT = 0x5BD1E995;
const PUZZLE_START_ROTATION_CHOICES = [90, 180, 270];

/** @return list<int> 12 values, each 90|180|270, deterministic in $seed. */
function puzzle_start_rotations(int $seed): array;

/** @param list<int> $startRotations @return int quarter turns: 0 -> 0, 90|270 -> 1, 180 -> 2 */
function puzzle_minimum_turns(array $startRotations): int;
```

`puzzle_start_rotations` draws `$rng = puzzle_rng(($seed ^ PUZZLE_ROTATION_SEED_SALT) & 0xFFFFFFFF)` and, for each of the 12 Pieces, picks `PUZZLE_START_ROTATION_CHOICES[(int) floor($rng() * 3)]`. `puzzle_minimum_turns` throws `InvalidArgumentException` for any value outside 0, 90, 180, 270 (so a corrupted stored list cannot silently score).

### `api/lib/puzzle_round_service.php` (new)

Requires `puzzle_service.php`, `credit_service.php`, `activity_service.php`, `search_service.php` (for `rate_limit_take`), `app_log.php`, `envelope.php`, `config.php`.

Constants:

```php
const PUZZLE_MIN_ELAPSED = 20;            // seconds
const PUZZLE_EXPIRE_AFTER = 1800;         // seconds
const PUZZLE_SCORE_BASE = 1000;
const PUZZLE_SCORE_FLOOR = 100;
const PUZZLE_SCORE_PER_SECOND = 2;
const PUZZLE_SCORE_PER_EXTRA_TURN = 10;
const PUZZLE_SCORE_PER_WRONG_DROP = 15;
const PUZZLE_TIER_MID_SCORE = 600;        // 600..849 -> 2
const PUZZLE_TIER_HIGH_SCORE = 850;       // >= 850   -> 3
const PUZZLE_DAILY_CAP = 10;
const PUZZLE_STALE_OPEN_SECONDS = 1800;   // cleanup of the same Member's open Rounds
const PUZZLE_COUNT_MAX = 10000;
const PUZZLE_LEADERBOARD_LIMIT = 10;
```

Pure functions (no database, no I/O):

```php
function puzzle_compute_score(int $elapsedSeconds, int $extraTurns, int $wrongDrops): int;
// max(100, 1000 - 2*elapsed - 10*extra - 15*drops). Never above 1000 for non-negative inputs.

function puzzle_validate_finish(int $elapsedSeconds, int $reportedTurns, int $minimumTurns): string;
// 'expired' if elapsed > 1800; else 'too_fast' if elapsed < 20; else 'too_few_turns'
// if turns < minimum; else 'valid'.

function puzzle_reward_for_score(int $score): int;     // <600 -> 1, 600..849 -> 2, >=850 -> 3
function puzzle_apply_daily_cap(int $rewardCredits, int $paidToday): int;
// max(0, min($rewardCredits, PUZZLE_DAILY_CAP - $paidToday))

/** Pure mapping of a finish decision to status and reason code. */
function puzzle_finish_outcome(string $validation, bool $isMember, int $paidCredits): array;
// returns ['status' => 'finished'|'invalid'|'expired', 'reason' => 'rewarded'|'guest'|'daily_cap'|'too_fast'|'too_few_turns'|'expired']
```

`puzzle_apply_daily_cap` uses `max(0, ...)` so `paidToday` above 10 (a past config change) returns 0 and never a negative.

Database-backed functions:

```php
/** @return array<string,mixed> the puzzle_pick_round() array plus round_id and start_rotations, or ['available'=>false] */
function puzzle_round_start(PDO $pdo, ?int $userId, ?string $exclude): array;

/** @return array{score:int, elapsed_seconds:int, turns:int, wrong_drops:int, credits:int, reason:string, balance?:int} */
function puzzle_round_finish(PDO $pdo, ?int $userId, string $roundToken, int $turns, int $wrongDrops): array;

/** @return array{abandoned:true} */
function puzzle_round_abandon(PDO $pdo, ?int $userId, string $roundToken): array;

/** Paid-today sum (locking read). Call only inside the payout transaction. */
function puzzle_paid_today(PDO $pdo, int $userId): int;
```

`puzzle_round_start`:

1. Call `puzzle_pick_round($pdo, $exclude, null)`. If `available` is not true, return it and write nothing (Req 1.4).
2. `$rotations = puzzle_start_rotations($seed)`, `$min = puzzle_minimum_turns($rotations)`.
3. Cleanup (prepared statements): for a Member, delete that Member's open Rounds with `started_at < NOW() - INTERVAL 1800 SECOND` (Req 1.10). For every start, also delete open Guest_Rounds older than 24 hours, `LIMIT 100` (Req 1.11).
4. `$token = bin2hex(random_bytes(32))`, then `INSERT` (user id or NULL, token, image URL, Seed, minimum turns; `started_at` takes its `DEFAULT CURRENT_TIMESTAMP`, which is the database clock).
5. Return the pick array plus `round_id` and `start_rotations`. The array never contains `minimum_turns`.

The Guest_Round cleanup keeps the table from growing without bound and needs no CRON (Req 1.11). A finish for a Round that cleanup deleted returns 404 (Req 4.4).

`puzzle_round_finish` (all inside one transaction):

1. `BEGIN`.
2. `SELECT id, user_id, status, minimum_turns, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed FROM xit_puzzle_rounds WHERE round_token = ? FOR UPDATE`. No row (unknown id, or a Round deleted by the cleanup of Req 1.10 or 1.11): rollback and `ApiError(404)` (Req 4.4).
3. If `user_id` is not NULL and differs from the session user (or the caller is a Guest): rollback and `ApiError(404)` with the same message as an unknown id, so ids cannot be probed (Req 4.5, 4.6). A Round with `user_id` NULL passes this step for a Guest and for a Member caller.
4. If `status !== 'open'`: rollback and `ApiError(409)`. No data changes (Req 4.7, 10.6).
5. `$validation = puzzle_validate_finish($elapsed, $turns, $min)` (Req 6.1 to 6.3, 6.5).
6. If valid: `$score = puzzle_compute_score($elapsed, $turns - $min, $wrongDrops)` (Req 5.1 to 5.3); otherwise `$score = 0` (Req 6.4).
7. If valid and the Round's `user_id` is not NULL (a Guest_Round pays nothing and returns reason `guest`, Req 4.11, 8.5): lock the wallet (`SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE`, 404 if missing), read `puzzle_paid_today()`, then `$credits = puzzle_apply_daily_cap(puzzle_reward_for_score($score), $paid)`. If `$credits > 0`: `credit_apply($pdo, $userId, $credits, 'puzzle_reward', 'puzzle_round', $roundId, 'puzzle_reward:' . $roundId)` and `activity_record($pdo, $userId, 'puzzle_reward', null, 'Puzzled Pixels score ' . $score, null, null, $credits)`.
8. `$out = puzzle_finish_outcome(...)` (Req 4.10, 12.4), then `UPDATE xit_puzzle_rounds SET status, score, elapsed_seconds, turns, wrong_drops, credits_awarded, ended_at = NOW() WHERE id = ? AND status = 'open'`. If `rowCount() !== 1`, throw 409 (rolls back everything).
9. `COMMIT`. On `ApiError`, rollback and rethrow. On any other `Throwable`, rollback, `app_log('puzzle', 'finish_failed', ['error' => get_class($e)])` (no Round_Id, no secrets) and throw `ApiError(500, 'Something went wrong, please try again')`. The Round stays open, so the browser can retry (Req 10.3, 10.7, 14.4).

Lock order is Round row, then wallet. No other code path locks a wallet first and then a Puzzle Round, so no lock cycle exists. Every read inside the transaction before the payout is a locking read (`FOR UPDATE`). This matters because the Ghost service documents that a plain read in a REPEATABLE READ transaction would use a stale snapshot and miss a concurrent committed payout. `puzzle_paid_today()` therefore uses:

```sql
SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger
 WHERE user_id = ? AND entry_type = 'puzzle_reward' AND created_at >= CURDATE() FOR UPDATE
```

The unique ledger idempotency key `puzzle_reward:<round id>` is a second guard: even if the status check were bypassed, `credit_apply()` returns the original entry instead of paying twice.

`puzzle_round_abandon` (Req 7.2, 7.3, 7.5): same lookup and ownership/404/409 rules as finish, then `UPDATE ... SET status = 'abandoned', score = 0, credits_awarded = 0, ended_at = NOW() WHERE id = ? AND status = 'open'` inside a transaction. It writes no wallet, ledger or activity data.

### `api/lib/leaderboard_service.php` (additions)

```php
function leaderboard_puzzles_base_sql(): string;
function leaderboard_puzzles(PDO $pdo, int $limit): array;   // [{rank, username, best_score}]
```

Base SQL: one row per Member, the Best_Daily_Score of today among Rounds with `status = 'finished'` and `user_id IS NOT NULL`, using the same `NOT EXISTS` pattern as `leaderboard_ghosts_base_sql()`:

```sql
SELECT u.username AS username, r.score AS best_score, r.ended_at AS ended_at
  FROM xit_puzzle_rounds r INNER JOIN xit_users u ON u.id = r.user_id
 WHERE r.status = 'finished' AND r.user_id IS NOT NULL
   AND r.ended_at >= CURDATE() AND r.ended_at < CURDATE() + INTERVAL 1 DAY
   AND NOT EXISTS (
     SELECT 1 FROM xit_puzzle_rounds o
      WHERE o.user_id = r.user_id AND o.status = 'finished'
        AND o.ended_at >= CURDATE() AND o.ended_at < CURDATE() + INTERVAL 1 DAY
        AND (o.score > r.score
             OR (o.score = r.score AND o.ended_at < r.ended_at)
             OR (o.score = r.score AND o.ended_at = r.ended_at AND o.id < r.id)))
```

Order: `best_score DESC, ended_at ASC, username COLLATE utf8mb4_bin ASC`. The limit is `min($limit, PUZZLE_LEADERBOARD_LIMIT)` (Req 11.8). The select list has no email, user id or Round_Id. `leaderboard_rank_of()` and `leaderboard_with_me()` get a `puzzles` branch with the same shape (rank, username, best_score, plus `is_me`). Because the board lists at most 10 rows and the "me" row logic compares against that clamped limit, a Member ranked 11 or lower sees their own true rank in the `me` row, as on the other boards. The board name list in both functions' error text is updated.

Because all `finished` Rounds count, the Member who gets 0 credits through `daily_cap` still appears on the board. This is intended: Req 11.9 ties the board to valid finishes, not to payouts. Guest_Rounds and non-finished Rounds are excluded (Req 11.10), and a Member without a finished Round today is omitted (Req 11.11).

### `api/ghost-quest.php` (thin additions)

- `$allowed` gets `puzzle_start`, `puzzle_finish`, `puzzle_abandon`, all `POST`. A wrong method returns the existing 405 (Req 1.7, 4.8).
- `GHOST_QUEST_BOARDS` gets `'puzzles'`; an unknown board keeps the existing error (Req 11.12).
- `puzzle_start`: validate optional `exclude` in the JSON body or query (same `SCENE_IMAGE_URL_PATTERN` check, 422 on failure, Req 1.5). Apply `rate_limit_take($pdo, 'puzzle_start:u:' . $userId` or `'puzzle_start:ip:' . $ip, 60, 600)`, 429 on exceed (Req 1.8). Call `puzzle_round_start()`. A Guest is tolerated via `ghost_quest_optional_user()` (Req 1.6).
- `puzzle_finish`: tolerate a Guest, `explainers_require_json($contentType)`, resolve the body (closure allowed), require an array body (422 otherwise, Req 14.5), validate `round_id` against `/\A[0-9a-f]{64}\z/i` (lowercased before use), validate `turns` and `wrong_drops` with a new helper `ghost_quest_bounded($value, 10000)` (strict `int`, 0 to 10000, else 422, Req 4.2). It reads no other body key, so a client-supplied `score`, `elapsed`, `rotations` or `user_id` is ignored by construction (Req 4.3, 14.1). It then calls `puzzle_round_finish()`.
- `puzzle_abandon`: same body handling, only `round_id` (Req 7.3).
- The existing `GET puzzle` branch is unchanged and creates no Round_Record (Req 1.12).

### `public/js/puzzledpixels.js` (changes only, layout preserved)

Preserved as is: left half (rotate controls and one pieces grid), right half (reference image above the drop board), Close at the top right, the one-line status (placed, time, turns), the launcher above the Ghost Busters sign, and "non-snapping drops return the piece to its slot in the pieces panel" (`onDrop` calls `returnToTray()`).

Changes:

1. **Start** (Req 1.13): `requestRound()` calls `Api.post('ghost-quest', { action: 'puzzle_start' }, exclude ? { exclude: exclude } : {})`. `validRound()` additionally requires `typeof round_id === 'string'` and `start_rotations` as an array of 12 values from 90, 180, 270. The Round stores `round.id`.
2. **Start rotations** (Req 2.5): `dealPieces()` sets `p.rotation = data.start_rotations[p.index]` (and `p.visual` to the same value). `randomStartRotation()` and `START_ROTATIONS` are removed. The Tray order is still shuffled on the client.
3. **Shuffle again** (Req 2.6): `shuffleAgain()` keeps `p.rotation` and `p.visual` unchanged and only reorders and re-splits the Trays.
4. **Counters** (Req 3.1 to 3.7): `round.rotationSteps` already counts `rotatePiece()` calls and stays as is (Peek_Preview and Shuffle do not touch it). Add `round.wrongDrops`. A helper `overBoard(round, p)` tests whether the piece center lies inside `boardEl.getBoundingClientRect()`. In `onDrop()`, when `trySnap()` returns `'none'` or `'turn'` and `overBoard()` is true, increment `round.wrongDrops`. A drop onto a Tray or outside the Board leaves it unchanged. For keyboard play, a failed Enter snap while the piece is over the Board increments `round.wrongDrops` the same way (Req 3.7).
5. **Finish** (Req 4.1, 12.1): `hooks.allPlaced` builds the existing win block, then calls `sendFinish(s, round)`. It sends `Api.post('ghost-quest', { action: 'puzzle_finish' }, { round_id, turns: round.rotationSteps, wrong_drops: round.wrongDrops })`. While pending, the block shows "Saving your result\u2026" and "Play again" and "Close" stay usable. The existing local "You finished in ... with N turns" text is removed (Req 12.3).
6. **Result rendering** (Req 12.2 to 12.13; all with `textContent`, announced through `s.liveEl`): `rewarded` shows Score, time, turns, wrong drops, credits earned and the new balance, then calls `window.Auth.refresh()` when it exists (the call the Ghost Busters client uses). `guest` shows Score and a log-in message. `daily_cap` shows Score and the daily limit message. `too_fast`, `too_few_turns` and `expired` show "result not counted, no credits given". A 404 or 409 shows the same "not counted" message and no retry (Req 12.13). Any other error or a network failure shows "The result could not be saved" with a "Try again" button that repeats the same call (Req 12.9). Late responses after Close or a new Round are ignored by comparing `s.seq` and `round`.
7. **Give up** (Req 7.1): after `confirm`, call `puzzle_abandon` with the Round id (fire and forget, errors ignored) and then `closeGame()`. If the Round already finished (`round.won`), no call is made. Closing with the Close button during play does not abandon the Round; the server expires it after 1800 seconds.
8. **Play again** (Req 12.12): `requestRound(s, round.data.image_url)` as today, now through `puzzle_start` with `exclude` set to the finished Round's `image_url`.

### `public/js/leaderboard.js`

Add a `puzzles` entry to `BOARDS` (label "Top Puzzlers Today", columns Rank, Username, Best Score, empty text) and append it to `ORDER` (Req 11.6).

### `public/js/ledger.js`

Add `puzzle_reward: 'Puzzled Pixels reward'` to `TYPE_LABELS` and hide the `puzzle_reward` activity event in the timeline merge, mirroring `quest_reward` (Req 11.4).

### Other files

- `public/index.html`: change the landing sentence in the Puzzled Pixels section so it describes the credit rewards and the Daily_Cap (Req 13.13), and bump `?v=` by 0.1 for each changed script (Req 13.10): `puzzledpixels.js` 1.3 to 1.4, `leaderboard.js` 1.3 to 1.4, `ledger.js` 3.7 to 3.8, and `styles.css` only if edited.
- `.kiro/steering/product.md`, `.kiro/steering/tech.md`: updated as listed in Req 13.7. `tech.md` also records that the server alone computes the Score and that Puzzled Pixels makes no Gemini call.
- `.kiro/specs/puzzled-pixels/`: add a "Superseded by puzzled-pixels-rewards" note listing the statements in the requirements Introduction (Req 13.8).
- `sql/README.md`, `deploy/bundle-manifest.json` (`manual_import_sql`), `tests/DeployDocsTest.php`: add `sql/migrations/007_puzzle_rounds.sql` after 006 (Req 13.9). `DEPLOY.md` stays unchanged (Req 13.11).

## Data Models

### Table `xit_puzzle_rounds`

```sql
CREATE TABLE IF NOT EXISTS `xit_puzzle_rounds` (
  `id`              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED      NULL,
  `round_token`     CHAR(64)          NOT NULL,
  `image_url`       VARCHAR(255)      NOT NULL,
  `seed`            INT UNSIGNED      NOT NULL,
  `minimum_turns`   TINYINT UNSIGNED  NOT NULL,
  `status`          VARCHAR(10)       NOT NULL DEFAULT 'open',
  `score`           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `elapsed_seconds` INT UNSIGNED      NULL DEFAULT NULL,
  `turns`           SMALLINT UNSIGNED NULL DEFAULT NULL,
  `wrong_drops`     SMALLINT UNSIGNED NULL DEFAULT NULL,
  `credits_awarded` TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `started_at`      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ended_at`        DATETIME          NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_puzzle_rounds_token` (`round_token`),
  KEY `idx_puzzle_rounds_user_ended` (`user_id`, `ended_at`),
  KEY `idx_puzzle_rounds_daily` (`status`, `ended_at`, `score`),
  CONSTRAINT `fk_xit_puzzle_rounds_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_xit_puzzle_rounds_status` CHECK (`status` IN ('open','finished','invalid','expired','abandoned')),
  CONSTRAINT `chk_xit_puzzle_rounds_credits` CHECK (`credits_awarded` BETWEEN 0 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Notes:

- Column types follow `xit_ghost_sessions` (006): `BIGINT UNSIGNED` id, `INT UNSIGNED` user id, `CHAR(64)` token, named FK and CHECK constraints, same engine and collation. `seed` is `INT UNSIGNED` so a full 32-bit Seed fits. `image_url` is `VARCHAR(255)`, which holds the 163-character maximum of `SCENE_IMAGE_URL_PATTERN` (Req 13.12).
- `minimum_turns` is at most 24, so `TINYINT UNSIGNED` is enough.
- `score` is at most 1000, so `SMALLINT UNSIGNED` is enough.
- Stored `turns` and `wrong_drops` are capped at 10000 by endpoint validation and fit `SMALLINT UNSIGNED`.
- No existing table changes, so the migration is safe to re-run. The migration test pattern of `tests/MigrationGhostSessionsIdempotencyTest.php` is copied for 007.

### Credit ledger and activity entries

| Item | Value |
|---|---|
| Ledger `entry_type` | `puzzle_reward` (registered in `entry_types.php`) |
| Ledger `amount` | the trimmed credits, 1 to 3 |
| Ledger `reference_type` / `reference_id` | `puzzle_round` / the Round row id |
| Ledger `idempotency_key` | `puzzle_reward:<round row id>` (at most 100 characters) |
| Activity `event_type` | `puzzle_reward` |
| Activity `amount` | the credits earned |
| Activity `explainer_title` | `Puzzled Pixels score <score>` |

### API shapes

`POST ?action=puzzle_start` response: `available`, `image_url`, `seed`, `grid_cols`, `grid_rows`, `width`, `height`, `tear_map` (exactly the keys of `puzzle_pick_round()`), plus `round_id` (64 hex characters) and `start_rotations` (list of 12 integers). It never contains `minimum_turns`. When the pool is empty it returns `{ "available": false }`.

`POST ?action=puzzle_finish` request: `{ "round_id": "...", "turns": 0..10000, "wrong_drops": 0..10000 }`. Response:

```json
{ "score": 742, "elapsed_seconds": 96, "turns": 17, "wrong_drops": 2,
  "credits": 2, "reason": "rewarded", "balance": 131 }
```

`balance` is present only for a Member. `reason` is exactly one of `rewarded`, `guest`, `daily_cap`, `too_fast`, `too_few_turns`, `expired`.

`POST ?action=puzzle_abandon` request `{ "round_id": "..." }`, response `{ "abandoned": true }`.

`GET ?action=leaderboard&board=puzzles`: `{ "board": "puzzles", "rows": [{ "rank", "username", "best_score", "is_me" }], "me"?: {...} }`.

### Finish decision table

| Condition (checked in this order) | Round status | Reason | Score | Credits |
|---|---|---|---|---|
| unknown id, or Member Round with another or no user | no change | 404 | | |
| Round not open | no change | 409 | | |
| elapsed > 1800 | `expired` | `expired` | 0 | 0 |
| elapsed < 20 | `invalid` | `too_fast` | 0 | 0 |
| turns < minimum | `invalid` | `too_few_turns` | 0 | 0 |
| valid, Round has no user | `finished` | `guest` | computed | 0 |
| valid, Member, allowance 0 | `finished` | `daily_cap` | computed | 0 |
| valid, Member, allowance > 0 | `finished` | `rewarded` | computed | min(tier, allowance) |

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

Prework reflection: the determinism criterion for the score (5.7) is covered by the formula property, the value-set and determinism criteria for rotations (2.1, 2.2, 2.7, 2.8) are one property, the tier criteria (8.1 to 8.4, 8.7, 8.8) are one property, and the cap criteria (9.2, 9.4, 9.6) are one property. The cap sequence (9.7) stays separate because it checks the running total, not one call.

### Property 1: Start rotations are deterministic and valid

*For any* Seed, `puzzle_start_rotations($seed)` returns a list of exactly 12 values, each one of 90, 180 or 270, and two calls with the same Seed return identical lists.

**Validates: Requirements 2.1, 2.2, 2.4, 2.7, 2.8**

### Property 2: Minimum turns equals the per-piece sum and stays in range

*For any* list of 12 rotations drawn from 90, 180 and 270, `puzzle_minimum_turns` equals the number of entries equal to 90 or 270 plus twice the number of entries equal to 180, and the result is between 12 and 24. For any Seed, `puzzle_minimum_turns(puzzle_start_rotations($seed))` is between 12 and 24.

**Validates: Requirements 2.3, 2.9**

### Property 3: Score follows the formula and stays within bounds

*For any* non-negative Elapsed_Seconds, Extra_Turns and Wrong_Drops, `puzzle_compute_score` equals `max(100, 1000 - 2*elapsed - 10*extra - 15*drops)`, is between 100 and 1000, and returns the same value when called twice with the same inputs.

**Validates: Requirements 5.1, 5.4, 5.5, 5.7**

### Property 4: Score never rises when a penalty input grows

*For any* non-negative inputs and any one of the three inputs increased by a non-negative amount while the other two stay fixed, the Score of the increased input set is less than or equal to the original Score.

**Validates: Requirements 5.6**

### Property 5: Finish validation follows the decision order

*For any* non-negative Elapsed_Seconds, Reported_Turns and Minimum_Turns, `puzzle_validate_finish` returns `expired` when elapsed is greater than 1800, otherwise `too_fast` when elapsed is less than 20, otherwise `too_few_turns` when turns are below the minimum, otherwise `valid`. For any minimum, elapsed from 20 to 1800 with turns equal to the minimum returns `valid`.

**Validates: Requirements 6.5, 6.6, 6.7**

### Property 6: Reward tier mapping is correct and monotonic

*For any* Score from 0 to 1000, `puzzle_reward_for_score` returns 1 when the Score is below 600, 2 when it is 600 to 849, and 3 when it is 850 or more, so the result is always 1, 2 or 3. *For any* two Scores where the first is less than or equal to the second, the first result is less than or equal to the second.

**Validates: Requirements 8.1, 8.2, 8.3, 8.4, 8.7, 8.8, 8.9**

### Property 7: Daily cap trims the payout to the remaining allowance

*For any* reward from 1 to 3 and any paid-today value from 0 to 20, `puzzle_apply_daily_cap` returns `max(0, min(reward, 10 - paidToday))`, so the result is between 0 and the reward, and when paid-today is at most 10 the sum of paid-today and the result is at most 10.

**Validates: Requirements 9.1, 9.2, 9.3, 9.4, 9.6**

### Property 8: A day of finishes never pays more than the cap

*For any* sequence of rewards from 1 to 3 applied one after another with a running paid-today total starting at 0, each payout equals `puzzle_apply_daily_cap(reward, runningTotal)` and the final running total is at most 10.

**Validates: Requirements 9.7**

### Property 9: Every finish outcome has exactly one consistent status and reason

*For any* validation result from `valid`, `too_fast`, `too_few_turns` and `expired`, any Member flag and any paid credits from 0 to 3 (0 for non-members and for non-valid results), `puzzle_finish_outcome` returns exactly one reason from `rewarded`, `guest`, `daily_cap`, `too_fast`, `too_few_turns`, `expired`, and the status is `finished` only for `rewarded`, `guest` and `daily_cap`, `invalid` for `too_fast` and `too_few_turns`, and `expired` for `expired`.

**Validates: Requirements 4.10, 4.11, 6.4, 12.4**

### Property 10: Repeated finish pays once and the wallet reconciles

*For any* starting balance, any valid finish, and any number of repeated finish calls for the same Round_Id, exactly one `puzzle_reward` ledger row exists for that Round (when the allowance was above 0), exactly one activity row exists, the later calls raise a 409 and change nothing, and `credit_reconcile()` returns a balance equal to the ledger sum. This is a database-backed property run with fewer iterations.

**Validates: Requirements 4.7, 4.9, 10.1, 10.5, 10.6, 10.8**

## Error Handling

All errors use the standard envelope `{ "ok": false, "error": "..." }` through `ApiError`.

| Case | HTTP | Effect on data |
|---|---|---|
| Wrong method for an action | 405 | none |
| Invalid `exclude` URL | 422 | none |
| Round start limit exceeded (60 per 600 s) | 429 | none |
| Malformed JSON body, non-array body, wrong content type, bad `round_id` format, `turns` or `wrong_drops` not an integer from 0 to 10000 (Req 4.2, 14.5) | 422 | none |
| Unknown Round_Id, Round deleted by cleanup, Member Round with another user, Member Round with a Guest caller (Req 4.4 to 4.6) | 404, same message for all | none |
| Round already closed (Req 4.7) | 409 | none |
| Wallet missing for a Member payout | 404, transaction rolled back | Round stays open |
| Any unexpected failure inside the payout transaction | 500 `Something went wrong, please try again` | everything rolled back, Round stays open, retry allowed |
| Empty Puzzle_Pool (Req 1.4) | 200 with `available: false` | no Round row |
| Implausible finish (too fast, too few turns, expired) (Req 6.4) | 200 with Score 0, 0 credits and the reason | Round closed, nothing paid |

- Logging goes through `app_log('puzzle', ...)` with the exception class only. No Round_Id, token or secret is logged (Req 14.4).
- `activity_record()` throws on an unknown type; the transaction rolls back, which is why `puzzle_reward` must be in `ACTIVITY_EVENT_TYPES` before the payout code ships.
- The browser handles errors as follows: start failure shows the existing "puzzle could not be loaded" message with "Try again"; finish 404 or 409 shows "result not counted" without retry (Req 12.13); finish network or 5xx error shows "result could not be saved" with "Try again" that repeats the same call. A repeat is safe because the Round stays open after a failed transaction and a successful one returns 409 afterwards.
- A client that is offline at the win moment and never retries leaves the Round open. The server expires it after 1800 seconds (Req 7.4), and the next start by the same Member deletes it (Req 1.10). A Guest_Round is deleted after 24 hours (Req 1.11).

## Testing Strategy

Property-based testing applies to the pure rules (rotations, minimum turns, score, validation, tier, cap, outcome mapping) and to the idempotent payout. It does not apply to the endpoint wiring, the SQL, the leaderboard query or the browser UI; those get example-based and integration tests.

### Property-based tests

- **Library:** Eris (`giorgiosironi/eris`), already used by `tests/GhostRewardIdempotencyPropertyTest.php` with `use Eris\TestTrait` and `Generators`. No custom property framework.
- **Iterations:** at least 100 per property (`->limitTo(100)`). The database-backed Property 10 may use fewer (for example 30) to keep the suite fast, matching how the Ghost property is run.
- **Tagging:** each test carries the comment `Feature: puzzled-pixels-rewards, Property N: <title>` and validates its listed requirements.
- **One test per property.** Files mirror the code they cover:
  - `tests/PuzzleStartRotationsPropertyTest.php`: Properties 1 and 2 (covers `puzzle_service.php`).
  - `tests/PuzzleRoundServicePureTest.php`: Properties 3 to 9 (covers the pure part of `puzzle_round_service.php`).
  - `tests/PuzzleRoundPayoutPropertyTest.php`: Property 10 (database, group `db`, extends `CreditTestCase`).

### Example-based unit tests (`tests/PuzzleRoundServiceTest.php` and related)

- Boundary examples: `puzzle_validate_finish` at 19, 20, 1800 and 1801 seconds and at turns equal to and one below the minimum; tiers at 599, 600, 849 and 850; `puzzle_apply_daily_cap` for paid-today 0 to 12; score floor at 100 for very large penalties.
- Database fixtures (group `db`, using `CreditTestCase` helpers):
  - A Guest Round, an invalid finish, an expired Round (set `started_at` back with SQL) and an abandoned Round write no ledger row and no activity row.
  - A Member cannot finish another Member's Round (404), and a Guest cannot finish a Member's Round (404). A Guest Round returns reason `guest` and writes nothing.
  - A repeated finish returns 409 and leaves the Round row, wallet, ledger and activity unchanged.
  - The daily cap holds across several finishes on one day and the last payout is trimmed to the remaining allowance. A finish with allowance 0 returns `daily_cap`, pays 0 and still records the Score.
  - A payout failure (for example a forced exception in `activity_record` through an invalid state) rolls back the ledger, wallet and Round, and the Round stays open for a retry.
  - Concurrency: two parallel finishes for the same Round pay once, modeled on `GhostConcurrencyTest.php` and its worker.
  - `puzzle_round_start` stores the Seed and Minimum_Turns, returns `round_id` and `start_rotations` and no `minimum_turns`, creates no row for an empty pool, and deletes the Member's open Rounds older than 30 minutes (Req 15.15 covers the 24-hour Guest_Round cleanup, at most 100 per start; Req 1.10, 1.11).
  - A finish for a Guest_Round returns reason `guest` for a Guest caller and for a Member caller, and a finish for a cleaned-up Round returns 404 (Req 4.4, 4.11, 15.14).
  - The `puzzle_reward` activity row stores the credits in `amount` and "Puzzled Pixels score N" in `explainer_title` (Req 11.2, 15.13).
  - The existing GET action `puzzle` creates no Round_Record (Req 1.12, 15.17).
- Endpoint tests (extend the style of `GhostQuestEndpointTest.php`): 405 for wrong methods, 422 for bad body values, 429 on the sixty-first start in the window, a client `score` field being ignored, and the 200 response shape for each reason code.
- Leaderboard (`tests/LeaderboardServiceDbTest.php` style): the `puzzles` board lists only today's best valid finish per Member, excludes Guests and `invalid`, `expired` and `abandoned` Rounds, breaks ties by the earlier `ended_at`, limits to 10 rows, and returns no email, user id or Round_Id. The `me` row appears with the true rank when the viewer is below the limit.
- Migration: `tests/MigrationPuzzleRoundsIdempotencyTest.php` copied from the 006 test (run twice, no error, no change to other tables, CHECK constraints reject a bad status and `credits_awarded` of 4). `SqlFilesLintTest` already scans migration files for ad-hoc SQL rules.
- Docs: `tests/DeployDocsTest.php` asserts `007_puzzle_rounds.sql` after `006_ghost_sessions.sql` in `sql/README.md` and in `deploy/bundle-manifest.json` (Req 13.9, 15.16).
- Entry type and activity type: assert `entry_type_is_registered('puzzle_reward')` and that `activity_record(..., 'puzzle_reward', ...)` succeeds.
- Frontend: the repository already has JS tests under `tests/js`. Add markup and script checks that `puzzledpixels.js` calls `puzzle_start`, `puzzle_finish` and `puzzle_abandon`, sends no `score` key in the finish body, keeps `shuffleAgain` from changing `rotation`, never calls the GET action `puzzle` (Req 1.13), counts a failed Enter snap over the Board as a wrong drop (Req 3.7), makes no retry on 404 or 409 (Req 12.13), and renders results with `textContent`. Layout is checked by the existing `PreservationMarkupTest` style checks, not by new visual tests.
- Cache busting: a check (or a manual step in the tasks) that `index.html` has the bumped `?v=` values for each changed script.

### Out of scope for tests

Gemini calls (none exist in this feature). A static check, similar to `GeminiSearchRemovedTest.php`, asserts that `puzzle_service.php` and `puzzle_round_service.php` do not reference the Gemini client.
