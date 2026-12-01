<?php
declare(strict_types=1);

/**
 * Puzzle Round service: server-verified scoring and credit rewards for Puzzled Pixels.
 * This section holds the constants and the pure rules (no database, no I/O).
 * Puzzled Pixels makes no Gemini call.
 */

require_once __DIR__ . '/puzzle_service.php';
require_once __DIR__ . '/credit_service.php';
require_once __DIR__ . '/activity_service.php';
require_once __DIR__ . '/search_service.php';
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/config.php';

/** Shortest plausible finish, in seconds. */
const PUZZLE_MIN_ELAPSED = 20;
/** A Round finished later than this many seconds is expired. */
const PUZZLE_EXPIRE_AFTER = 1800;
const PUZZLE_SCORE_BASE = 1000;
const PUZZLE_SCORE_FLOOR = 100;
const PUZZLE_SCORE_PER_SECOND = 2;
const PUZZLE_SCORE_PER_EXTRA_TURN = 10;
const PUZZLE_SCORE_PER_WRONG_DROP = 15;
/** Scores 600..849 pay 2 credits. */
const PUZZLE_TIER_MID_SCORE = 600;
/** Scores of 850 or more pay 3 credits. */
const PUZZLE_TIER_HIGH_SCORE = 850;
/** Maximum puzzle credits per Member per calendar day. */
const PUZZLE_DAILY_CAP = 10;
/** Cleanup age for the same Member's open Rounds. */
const PUZZLE_STALE_OPEN_SECONDS = 1800;
/** Upper bound for client-reported turns and wrong drops. */
const PUZZLE_COUNT_MAX = 10000;
const PUZZLE_LEADERBOARD_LIMIT = 10;

/**
 * Score = max(100, 1000 - 2 * elapsed - 10 * extraTurns - 15 * wrongDrops).
 * Negative inputs are treated as 0.
 */
function puzzle_compute_score(int $elapsedSeconds, int $extraTurns, int $wrongDrops): int
{
    $raw = PUZZLE_SCORE_BASE
        - PUZZLE_SCORE_PER_SECOND * max(0, $elapsedSeconds)
        - PUZZLE_SCORE_PER_EXTRA_TURN * max(0, $extraTurns)
        - PUZZLE_SCORE_PER_WRONG_DROP * max(0, $wrongDrops);
    return max(PUZZLE_SCORE_FLOOR, $raw);
}

/**
 * Decision order: expired, too_fast, too_few_turns, valid.
 *
 * @return string 'expired'|'too_fast'|'too_few_turns'|'valid'
 */
function puzzle_validate_finish(int $elapsedSeconds, int $reportedTurns, int $minimumTurns): string
{
    if ($elapsedSeconds > PUZZLE_EXPIRE_AFTER) {
        return 'expired';
    }
    if ($elapsedSeconds < PUZZLE_MIN_ELAPSED) {
        return 'too_fast';
    }
    if ($reportedTurns < $minimumTurns) {
        return 'too_few_turns';
    }
    return 'valid';
}

/** Credits for a Score: below 600 -> 1, 600..849 -> 2, 850 or more -> 3. */
function puzzle_reward_for_score(int $score): int
{
    if ($score >= PUZZLE_TIER_HIGH_SCORE) {
        return 3;
    }
    if ($score >= PUZZLE_TIER_MID_SCORE) {
        return 2;
    }
    return 1;
}

/** Trim a reward to the remaining Daily_Cap allowance; never negative. */
function puzzle_apply_daily_cap(int $rewardCredits, int $paidToday): int
{
    return max(0, min($rewardCredits, PUZZLE_DAILY_CAP - $paidToday));
}

/**
 * Map a finish decision to the Round status and the reason code.
 *
 * @param string $validation result of puzzle_validate_finish()
 * @return array{status:string, reason:string}
 */
function puzzle_finish_outcome(string $validation, bool $isMember, int $paidCredits): array
{
    if ($validation === 'expired') {
        return ['status' => 'expired', 'reason' => 'expired'];
    }
    if ($validation === 'too_fast') {
        return ['status' => 'invalid', 'reason' => 'too_fast'];
    }
    if ($validation === 'too_few_turns') {
        return ['status' => 'invalid', 'reason' => 'too_few_turns'];
    }
    if (!$isMember) {
        return ['status' => 'finished', 'reason' => 'guest'];
    }
    if ($paidCredits > 0) {
        return ['status' => 'finished', 'reason' => 'rewarded'];
    }
    return ['status' => 'finished', 'reason' => 'daily_cap'];
}

/**
 * Start a Round: pick an image, derive start rotations and minimum turns, run cleanup and
 * store the Round row. The returned array never contains minimum_turns.
 * $webRoot, $resolver and $poolOverride are passed to puzzle_pick_round() (used by tests).
 *
 * @return array<string,mixed> pick array plus round_id and start_rotations, or ['available' => false]
 */
function puzzle_round_start(
    PDO $pdo,
    ?int $userId,
    ?string $exclude,
    ?string $webRoot = null,
    ?callable $resolver = null,
    ?array $poolOverride = null
): array {
    $pick = puzzle_pick_round($pdo, $exclude, $webRoot, $resolver, $poolOverride);
    if (($pick['available'] ?? false) !== true) {
        return $pick;
    }

    $seed = (int) $pick['seed'];
    $rotations = puzzle_start_rotations($seed);
    $minimumTurns = puzzle_minimum_turns($rotations);

    if ($userId !== null) {
        $del = $pdo->prepare(
            "DELETE FROM xit_puzzle_rounds
              WHERE user_id = ? AND status = 'open'
                AND started_at < (NOW() - INTERVAL " . PUZZLE_STALE_OPEN_SECONDS . " SECOND)
              LIMIT 100"
        );
        $del->execute([$userId]);
    }
    $delGuest = $pdo->prepare(
        "DELETE FROM xit_puzzle_rounds
          WHERE user_id IS NULL AND status = 'open'
            AND started_at < (NOW() - INTERVAL 24 HOUR)
          LIMIT 100"
    );
    $delGuest->execute();

    $token = bin2hex(random_bytes(32));
    $ins = $pdo->prepare(
        'INSERT INTO xit_puzzle_rounds (user_id, round_token, image_url, seed, minimum_turns)
         VALUES (?, ?, ?, ?, ?)'
    );
    $ins->execute([$userId, $token, (string) $pick['image_url'], $seed, $minimumTurns]);

    $pick['round_id'] = $token;
    $pick['start_rotations'] = $rotations;
    return $pick;
}

/**
 * Sum of puzzle_reward credits paid to the Member today (database calendar day).
 * Locking read: call only inside the payout transaction, after the wallet lock.
 */
function puzzle_paid_today(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger
          WHERE user_id = ? AND entry_type = 'puzzle_reward' AND created_at >= CURDATE() FOR UPDATE"
    );
    $stmt->execute([$userId]);
    return (int) $stmt->fetchColumn();
}

/**
 * Finish a Round in one transaction. The server alone decides time (database clock),
 * score and payout; the caller supplies only the Round token and the two counters.
 *
 * @return array{score:int, elapsed_seconds:int, turns:int, wrong_drops:int, credits:int, reason:string, balance?:int}
 * @throws ApiError 404 unknown or foreign Round, 409 Round already closed, 500 unexpected failure
 */
function puzzle_round_finish(PDO $pdo, ?int $userId, string $roundToken, int $turns, int $wrongDrops): array
{
    $notFound = 'Round not found';
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT id, user_id, status, minimum_turns,
                    TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed
               FROM xit_puzzle_rounds WHERE round_token = ? FOR UPDATE'
        );
        $stmt->execute([$roundToken]);
        $round = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($round)) {
            throw new ApiError(404, $notFound);
        }

        $roundId = (int) $round['id'];
        $ownerId = $round['user_id'] === null ? null : (int) $round['user_id'];
        if ($ownerId !== null && $ownerId !== $userId) {
            throw new ApiError(404, $notFound);
        }
        if ((string) $round['status'] !== 'open') {
            throw new ApiError(409, 'Round already closed');
        }

        $elapsed = max(0, (int) $round['elapsed']);
        $validation = puzzle_validate_finish($elapsed, $turns, (int) $round['minimum_turns']);
        $score = 0;
        if ($validation === 'valid') {
            $score = puzzle_compute_score($elapsed, $turns - (int) $round['minimum_turns'], $wrongDrops);
        }

        $isMember = $ownerId !== null;
        $credits = 0;
        $balance = null;
        if ($isMember) {
            $w = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE');
            $w->execute([$ownerId]);
            $bal = $w->fetchColumn();
            if ($bal === false) {
                throw new ApiError(404, $notFound);
            }
            $balance = (int) $bal;

            if ($validation === 'valid') {
                // Defensive: only an email-verified Member is ever paid.
                $v = $pdo->prepare('SELECT email_verified_at FROM xit_users WHERE id = ?');
                $v->execute([$ownerId]);
                $verified = $v->fetch(PDO::FETCH_NUM);
                $isVerified = is_array($verified) && $verified[0] !== null;

                if ($isVerified) {
                    $paid = puzzle_paid_today($pdo, $ownerId);
                    $credits = puzzle_apply_daily_cap(puzzle_reward_for_score($score), $paid);
                    if ($credits > 0) {
                        $entry = credit_apply(
                            $pdo,
                            $ownerId,
                            $credits,
                            'puzzle_reward',
                            'puzzle_round',
                            $roundId,
                            'puzzle_reward:' . $roundId
                        );
                        $balance = $entry->resultingBalance;
                        activity_record(
                            $pdo,
                            $ownerId,
                            'puzzle_reward',
                            null,
                            'Puzzled Pixels score ' . $score,
                            null,
                            null,
                            $credits
                        );
                    }
                }
            }
        }

        $outcome = puzzle_finish_outcome($validation, $isMember, $credits);
        $upd = $pdo->prepare(
            "UPDATE xit_puzzle_rounds
                SET status = ?, score = ?, elapsed_seconds = ?, turns = ?, wrong_drops = ?,
                    credits_awarded = ?, ended_at = NOW()
              WHERE id = ? AND status = 'open'"
        );
        $upd->execute([$outcome['status'], $score, $elapsed, $turns, $wrongDrops, $credits, $roundId]);
        if ($upd->rowCount() !== 1) {
            throw new ApiError(409, 'Round already closed');
        }

        $pdo->commit();

        $result = [
            'score' => $score,
            'elapsed_seconds' => $elapsed,
            'turns' => $turns,
            'wrong_drops' => $wrongDrops,
            'credits' => $credits,
            'reason' => $outcome['reason'],
        ];
        if ($isMember && $balance !== null) {
            $result['balance'] = $balance;
        }
        return $result;
    } catch (ApiError $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('puzzle', 'finish_failed', ['error' => get_class($e)]);
        throw new ApiError(500, 'Something went wrong, please try again');
    }
}

/**
 * Abandon an open Round. Same lookup, ownership and 404/409 rules as puzzle_round_finish().
 * Writes no wallet, ledger or activity data.
 *
 * @return array{abandoned:bool}
 * @throws ApiError 404 unknown or foreign Round, 409 Round already closed, 500 unexpected failure
 */
function puzzle_round_abandon(PDO $pdo, ?int $userId, string $token): array
{
    $notFound = 'Round not found';
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            'SELECT id, user_id, status FROM xit_puzzle_rounds WHERE round_token = ? FOR UPDATE'
        );
        $stmt->execute([$token]);
        $round = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($round)) {
            throw new ApiError(404, $notFound);
        }

        $ownerId = $round['user_id'] === null ? null : (int) $round['user_id'];
        if ($ownerId !== null && $ownerId !== $userId) {
            throw new ApiError(404, $notFound);
        }
        if ((string) $round['status'] !== 'open') {
            throw new ApiError(409, 'Round already closed');
        }

        $upd = $pdo->prepare(
            "UPDATE xit_puzzle_rounds
                SET status = 'abandoned', score = 0, credits_awarded = 0, ended_at = NOW()
              WHERE id = ? AND status = 'open'"
        );
        $upd->execute([(int) $round['id']]);
        if ($upd->rowCount() !== 1) {
            throw new ApiError(409, 'Round already closed');
        }

        $pdo->commit();
        return ['abandoned' => true];
    } catch (ApiError $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('puzzle', 'abandon_failed', ['error' => get_class($e)]);
        throw new ApiError(500, 'Something went wrong, please try again');
    }
}
