<?php
declare(strict_types=1);

/**
 * Ghost service: pure helpers for Ghost Busters result validation and reward decisions.
 * No database access and no I/O in this section.
 *
 * Result rules (revision 4, Requirement 21): there is no fixed total of ghosts and no
 * score maximum, because clearing a Wave spawns the next one at once. A result is valid when
 *  - score is a multiple of 5 between max(0, busted * 10 - misses * 5) and busted * 10,
 *  - busted <= floor(3 * t) + 2 (human-speed ceiling),
 *  - 1 <= max_wave <= floor((t + 2) / 10) + 1 + ghost_waves_clearable(busted),
 *  - busted + misses <= 8 * t + 8 (click-rate ceiling).
 */

/** Seconds between wave starts. Wave k starts at (k - 1) * GHOST_WAVE_INTERVAL. */
const GHOST_WAVE_INTERVAL = 10;
/** Tolerance in seconds applied to the server-measured elapsed time. */
const GHOST_TIME_TOLERANCE = 2;
/** Points per busted ghost. */
const GHOST_POINTS_PER_BUST = 10;
/** Points lost per miss. */
const GHOST_POINTS_PER_MISS = 5;
/** Highest plausible busts + misses per elapsed second (plus 8 flat). */
const GHOST_MAX_ACTIONS_PER_SECOND = 8;
/** Minimum score for a Quest_Reward. */
const GHOST_REWARD_MIN_SCORE = 100;
/** Minimum elapsed seconds for a Quest_Reward. */
const GHOST_REWARD_MIN_ELAPSED = 5;
/** Reward cooldown in seconds. */
const GHOST_REWARD_COOLDOWN_SECONDS = 86400;

/**
 * Highest wave number that may have started by $elapsedSeconds (with tolerance). Minimum 1.
 * floor((elapsed + 2) / 10) + 1
 */
function ghost_max_wave_for(int $elapsedSeconds): int
{
    $elapsed = max(0, $elapsedSeconds);
    return intdiv($elapsed + GHOST_TIME_TOLERANCE, GHOST_WAVE_INTERVAL) + 1;
}

/**
 * Number of whole Waves that $busted ghosts can clear: the largest w >= 0 with
 * w * (w + 3) / 2 <= $busted (Wave k holds k + 1 ghosts).
 */
function ghost_waves_clearable(int $busted): int
{
    $busted = max(0, $busted);
    $w = 0;
    while (intdiv(($w + 1) * ($w + 4), 2) <= $busted) {
        $w++;
    }
    return $w;
}

/** Most ghosts a human can bust in $elapsedSeconds: floor(3 * t) + 2. */
function ghost_human_bust_ceiling(int $elapsedSeconds): int
{
    return 3 * max(0, $elapsedSeconds) + 2;
}

/**
 * True when a submitted result is possible for the elapsed time.
 * All inputs must be non-negative.
 */
function ghost_validate_result(int $elapsedSeconds, int $score, int $ghostsBusted, int $misses, int $maxWave): bool
{
    if ($elapsedSeconds < 0 || $score < 0 || $ghostsBusted < 0 || $misses < 0) {
        return false;
    }
    if ($score % 5 !== 0) {
        return false;
    }
    $upper = $ghostsBusted * GHOST_POINTS_PER_BUST;
    $lower = max(0, $upper - $misses * GHOST_POINTS_PER_MISS);
    if ($score < $lower || $score > $upper) {
        return false;
    }
    if ($ghostsBusted > ghost_human_bust_ceiling($elapsedSeconds)) {
        return false;
    }
    if ($maxWave < 1 || $maxWave > ghost_max_wave_for($elapsedSeconds) + ghost_waves_clearable($ghostsBusted)) {
        return false;
    }
    if ($ghostsBusted + $misses > GHOST_MAX_ACTIONS_PER_SECOND * $elapsedSeconds + 8) {
        return false;
    }
    return true;
}

/**
 * Decide the reward status for a finished run.
 *
 * @param int|null $secondsSinceLastReward null when the Member never received a reward
 * @return string 'awarded' | 'too_short' | 'not_reached' | 'cooldown'
 */
function ghost_reward_decision(int $score, int $elapsedSeconds, ?int $secondsSinceLastReward): string
{
    if ($elapsedSeconds < GHOST_REWARD_MIN_ELAPSED) {
        return 'too_short';
    }
    if ($score < GHOST_REWARD_MIN_SCORE) {
        return 'not_reached';
    }
    if ($secondsSinceLastReward !== null && $secondsSinceLastReward < GHOST_REWARD_COOLDOWN_SECONDS) {
        return 'cooldown';
    }
    return 'awarded';
}

// ---------------------------------------------------------------------------
// Database-backed Ghost_Session lifecycle
// ---------------------------------------------------------------------------

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/search_service.php';
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/credit_service.php';
require_once __DIR__ . '/activity_service.php';

/** Credits paid by a Quest_Reward. */
const GHOST_REWARD_CREDITS = 10;
/** Open sessions older than this many seconds are deleted at start. */
const GHOST_STALE_SESSION_SECONDS = 7200;

/**
 * Seconds left until the Member can earn another Quest_Reward, based on the last
 * session that paid 10 credits (86400 seconds from its ended_at). 0 when eligible.
 */
function ghost_reward_cooldown_remaining(PDO $pdo, int $userId, bool $forUpdate = false): int
{
    // $forUpdate makes this a current (locking) read that sees committed rows
    // even when the transaction already holds a REPEATABLE READ snapshot.
    $stmt = $pdo->prepare(
        'SELECT TIMESTAMPDIFF(SECOND, ended_at, NOW()) AS since
           FROM xit_ghost_sessions
          WHERE user_id = :uid AND credits_awarded = :credits AND ended_at IS NOT NULL
          ORDER BY ended_at DESC, id DESC
          LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $stmt->execute([':uid' => $userId, ':credits' => GHOST_REWARD_CREDITS]);
    $since = $stmt->fetchColumn();
    if ($since === false || $since === null) {
        return 0;
    }
    return max(0, GHOST_REWARD_COOLDOWN_SECONDS - max(0, (int) $since));
}

/**
 * Unix time at which the Member can win the Quest_Reward again: UNIX_TIMESTAMP(ended_at) + 86400
 * of the latest paid session. Null when there is no paid session or that time has passed.
 * The passed check runs in SQL against UNIX_TIMESTAMP(NOW()), so no PHP or client clock is used.
 */
function ghost_next_eligible_at(PDO $pdo, int $userId, bool $forUpdate = false): ?int
{
    $stmt = $pdo->prepare(
        'SELECT UNIX_TIMESTAMP(ended_at) + ' . GHOST_REWARD_COOLDOWN_SECONDS . ' AS next_at,
                (UNIX_TIMESTAMP(ended_at) + ' . GHOST_REWARD_COOLDOWN_SECONDS . ') > UNIX_TIMESTAMP(NOW()) AS pending
           FROM xit_ghost_sessions
          WHERE user_id = :uid AND credits_awarded = :credits AND ended_at IS NOT NULL
          ORDER BY ended_at DESC, id DESC
          LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $stmt->execute([':uid' => $userId, ':credits' => GHOST_REWARD_CREDITS]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['next_at'] === null || (int) $row['pending'] !== 1) {
        return null;
    }
    return (int) $row['next_at'];
}

/**
 * Read-only reward status (no session row, no wallet or ledger change).
 *
 * @return array<string, mixed> {guest:true} for Guests, otherwise the Member status shape
 */
function ghost_status(PDO $pdo, ?int $userId): array
{
    if ($userId === null) {
        return ['guest' => true];
    }
    $cooldown = ghost_reward_cooldown_remaining($pdo, $userId);
    return [
        'reward_eligible' => $cooldown === 0,
        'cooldown_remaining_seconds' => $cooldown,
        'next_eligible_at_unix' => $cooldown === 0 ? null : ghost_next_eligible_at($pdo, $userId),
        'reward_score' => GHOST_REWARD_MIN_SCORE,
        'reward_credits' => GHOST_REWARD_CREDITS,
        'personal_best' => ghost_personal_best($pdo, $userId),
    ];
}

/**
 * Highest score among the Member's finished sessions, or null when none exist.
 */
function ghost_personal_best(PDO $pdo, int $userId): ?int
{
    $stmt = $pdo->prepare(
        'SELECT MAX(score) FROM xit_ghost_sessions WHERE user_id = :uid AND ended_at IS NOT NULL'
    );
    $stmt->execute([':uid' => $userId]);
    $best = $stmt->fetchColumn();
    return ($best === false || $best === null) ? null : (int) $best;
}

/**
 * Open a Ghost_Session. Guests get a play-only response and no row is written.
 *
 * @return array{guest?: bool, session_token: ?string, reward_eligible: bool,
 *               cooldown_remaining_seconds: int, reward_score: int,
 *               reward_credits: int, personal_best: ?int}
 * @throws ApiError 429 when the Member starts too many sessions
 */
function ghost_start(PDO $pdo, ?int $userId): array
{
    if ($userId === null) {
        return [
            'guest' => true,
            'session_token' => null,
            'reward_eligible' => false,
            'cooldown_remaining_seconds' => 0,
            'next_eligible_at_unix' => null,
            'reward_score' => GHOST_REWARD_MIN_SCORE,
            'reward_credits' => GHOST_REWARD_CREDITS,
            'personal_best' => null,
        ];
    }

    $del = $pdo->prepare(
        'DELETE FROM xit_ghost_sessions
          WHERE user_id = :uid AND ended_at IS NULL
            AND started_at < (NOW() - INTERVAL ' . GHOST_STALE_SESSION_SECONDS . ' SECOND)'
    );
    $del->execute([':uid' => $userId]);

    if (!rate_limit_take($pdo, 'start:u:' . $userId, 20, 60)) {
        throw new ApiError(429, 'Too many Ghost Busters starts. Try again in a minute.');
    }

    $token = bin2hex(random_bytes(32));
    $ins = $pdo->prepare('INSERT INTO xit_ghost_sessions (user_id, session_token) VALUES (:uid, :token)');
    $ins->execute([':uid' => $userId, ':token' => $token]);

    $cooldown = ghost_reward_cooldown_remaining($pdo, $userId);

    return [
        'session_token' => $token,
        'reward_eligible' => $cooldown === 0,
        'cooldown_remaining_seconds' => $cooldown,
        'next_eligible_at_unix' => $cooldown === 0 ? null : ghost_next_eligible_at($pdo, $userId),
        'reward_score' => GHOST_REWARD_MIN_SCORE,
        'reward_credits' => GHOST_REWARD_CREDITS,
        'personal_best' => ghost_personal_best($pdo, $userId),
    ];
}

/**
 * Decide and pay the Quest_Reward for a session that was just closed.
 *
 * Must run inside the caller's open transaction: credit_apply() joins it, so a
 * failure here rolls back the session close as well. The wallet row is locked
 * FOR UPDATE and the cooldown is re-checked under that lock.
 *
 * @param int $score   final score of the session
 * @param int $elapsed server-measured elapsed seconds of the session
 * @return array{status: string, credits?: int, balance?: int, cooldown_remaining_seconds?: int}
 */
function ghost_pay_reward(PDO $pdo, int $userId, int $sessionId, int $score, int $elapsed): array
{
    // Cheap pre-check without a lock: runs that can never qualify skip the wallet.
    $pre = ghost_reward_decision($score, $elapsed, null);
    if ($pre !== 'awarded') {
        return ['status' => $pre];
    }

    $lock = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE');
    $lock->execute([$userId]);
    if ($lock->fetchColumn() === false) {
        throw new ApiError(404, 'Wallet not found');
    }

    // Re-check the cooldown under the wallet lock (serializes concurrent finishes).
    $remaining = ghost_reward_cooldown_remaining($pdo, $userId, true);
    $since = $remaining > 0 ? GHOST_REWARD_COOLDOWN_SECONDS - $remaining : null;
    $decision = ghost_reward_decision($score, $elapsed, $since);
    if ($decision === 'cooldown') {
        return [
            'status' => 'cooldown',
            'cooldown_remaining_seconds' => $remaining,
            'next_eligible_at_unix' => ghost_next_eligible_at($pdo, $userId, true),
        ];
    }
    if ($decision !== 'awarded') {
        return ['status' => $decision];
    }

    $entry = credit_apply(
        $pdo,
        $userId,
        GHOST_REWARD_CREDITS,
        'quest_reward',
        'ghost_session',
        $sessionId,
        'quest_reward:' . $sessionId
    );
    activity_record($pdo, $userId, 'quest_reward', null, null, null, null, GHOST_REWARD_CREDITS);

    $upd = $pdo->prepare('UPDATE xit_ghost_sessions SET credits_awarded = ? WHERE id = ?');
    $upd->execute([GHOST_REWARD_CREDITS, $sessionId]);

    return ['status' => 'awarded', 'credits' => GHOST_REWARD_CREDITS, 'balance' => $entry->resultingBalance];
}

/**
 * Close a Member's Ghost_Session with a final result and pay the Quest_Reward.
 *
 * Validation runs before any write. The session close and the payout share one
 * transaction, so a payout failure leaves the session open for a retry.
 *
 * @return array{score:int, ghosts_busted:int, misses:int, max_wave:int,
 *               personal_best:int, is_personal_best:bool, reward:array<string,mixed>}
 * @throws ApiError 404 unknown/foreign token, 409 already closed, 422 impossible result, 500 payout failure
 */
function ghost_finish(PDO $pdo, int $userId, string $sessionToken, int $score, int $ghostsBusted, int $misses, int $maxWave): array
{
    $stmt = $pdo->prepare(
        'SELECT id, ended_at, TIMESTAMPDIFF(SECOND, started_at, NOW()) AS elapsed
           FROM xit_ghost_sessions WHERE session_token = ? AND user_id = ?'
    );
    $stmt->execute([$sessionToken, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($row)) {
        throw new ApiError(404, 'Session not found');
    }
    if ($row['ended_at'] !== null) {
        throw new ApiError(409, 'This run has already been submitted');
    }
    $sessionId = (int) $row['id'];
    $elapsed = max(0, (int) $row['elapsed']);

    if (!ghost_validate_result($elapsed, $score, $ghostsBusted, $misses, $maxWave)) {
        throw new ApiError(422, 'Result could not be verified');
    }

    try {
        $pdo->beginTransaction();

        // Lock the wallet first so concurrent finishes serialize before any
        // consistent (snapshot) read. Missing wallet is handled in ghost_pay_reward.
        $walletLock = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE');
        $walletLock->execute([$userId]);
        $walletLock->fetchColumn();
        $walletLock->closeCursor();

        $previousBest = ghost_personal_best($pdo, $userId);

        $upd = $pdo->prepare(
            'UPDATE xit_ghost_sessions
                SET score = ?, ghosts_busted = ?, misses = ?, max_wave = ?, ended_at = NOW()
              WHERE id = ? AND ended_at IS NULL'
        );
        $upd->execute([$score, $ghostsBusted, $misses, $maxWave, $sessionId]);
        if ($upd->rowCount() !== 1) {
            throw new ApiError(409, 'This run has already been submitted');
        }

        $reward = ghost_pay_reward($pdo, $userId, $sessionId, $score, $elapsed);

        $pdo->commit();
    } catch (ApiError $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('ghost', 'finish_failed', ['session_id' => $sessionId, 'error' => get_class($e)]);
        throw new ApiError(500, 'Something went wrong, please try again');
    }

    return [
        'score' => $score,
        'ghosts_busted' => $ghostsBusted,
        'misses' => $misses,
        'max_wave' => $maxWave,
        'personal_best' => max($score, $previousBest ?? 0),
        'is_personal_best' => $score > 0 && ($previousBest === null || $score > $previousBest),
        'reward' => $reward,
    ];
}
