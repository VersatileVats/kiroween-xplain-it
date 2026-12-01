<?php
declare(strict_types=1);

/**
 * Ghost Quest endpoint: Ghost Busters session start/finish and the public leaderboard.
 *
 *   POST api/ghost-quest.php?action=start        {}  (a Guest is tolerated, nothing is written for them)
 *   POST api/ghost-quest.php?action=finish       {session_token, score, ghosts_busted, misses, max_wave}
 *   POST api/ghost-quest.php?action=puzzle_start [{exclude}]  (Guests tolerated, rate limited 60 per 600 s)
 *   POST api/ghost-quest.php?action=puzzle_finish {round_id, turns, wrong_drops}  (Guests tolerated)
 *   POST api/ghost-quest.php?action=puzzle_abandon {round_id}  (Guests tolerated)
 *   GET  api/ghost-quest.php?action=leaderboard&board=contributors|ghosts|puzzles&limit=1..50
 *   GET  api/ghost-quest.php?action=status  (a Guest is tolerated, read-only)
 *   GET  api/ghost-quest.php?action=puzzle[&exclude=<scene image url>]  (Guests and Members, rate limited 60 per 600 s)
 *
 * The user id always comes from the session, never from request input.
 * Logic lives in ghost_quest_handle() so tests can include this file and call it.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/validation.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/request_helpers.php'; // shared JSON body and session helpers

const GHOST_QUEST_MAX_LIMIT = 50;
const GHOST_QUEST_DEFAULT_LIMIT = 20;
const GHOST_QUEST_BOARDS = ['contributors', 'ghosts', 'puzzles'];

/** Session user id, or null for a Guest (start and leaderboard tolerate Guests). */
function ghost_quest_optional_user(PDO $pdo, ?callable $getUserId): ?int
{
    try {
        return explainers_require_user($pdo, $getUserId);
    } catch (ApiError $e) {
        if ($e->getCode() === 401) {
            return null;
        }
        throw $e;
    }
}

/** Strict non-negative int for a finish field, else ApiError(422). */
function ghost_quest_count(mixed $value): int
{
    if (!is_int($value) || $value < 0) {
        throw new ApiError(422, 'Invalid request');
    }
    return $value;
}

/** Strict int in 0..$max, else ApiError(422). */
function ghost_quest_bounded(mixed $value, int $max): int
{
    if (!is_int($value) || $value < 0 || $value > $max) {
        throw new ApiError(422, 'Invalid request');
    }
    return $value;
}

/**
 * Run the endpoint. Returns the envelope output (the JSON string in testable mode).
 *
 * @param array|callable|null $body decoded POST body, or a callable that returns it
 */
function ghost_quest_handle(
    PDO $pdo,
    string $method,
    array $query,
    $body = null,
    ?callable $getUserId = null,
    ?string $contentType = null
) {
    return envelope_handle(function () use ($pdo, $method, $query, $body, $getUserId, $contentType) {
        $verb = strtoupper($method);
        $action = $query['action'] ?? null;
        $allowed = [
            'start' => 'POST', 'finish' => 'POST', 'leaderboard' => 'GET', 'status' => 'GET', 'puzzle' => 'GET',
            'puzzle_start' => 'POST', 'puzzle_finish' => 'POST', 'puzzle_abandon' => 'POST',
        ];
        if (!is_string($action) || !isset($allowed[$action]) || $allowed[$action] !== $verb) {
            throw new ApiError(405, 'Method not allowed');
        }

        if ($action === 'puzzle_start') {
            require_once __DIR__ . '/lib/search_service.php';
            require_once __DIR__ . '/lib/puzzle_service.php';
            require_once __DIR__ . '/lib/puzzle_round_service.php';
            $exclude = $query['exclude'] ?? null;
            if ($exclude === null) {
                $payload = $body instanceof Closure ? null : $body;
                if ($body instanceof Closure && $contentType !== null && stripos($contentType, 'application/json') !== false) {
                    $payload = $body();
                }
                if (is_array($payload)) {
                    $exclude = $payload['exclude'] ?? null;
                }
            }
            if ($exclude !== null) {
                if (!is_string($exclude) || preg_match(SCENE_IMAGE_URL_PATTERN, $exclude) !== 1) {
                    throw new ApiError(422, 'Invalid request');
                }
            }
            $userId = ghost_quest_optional_user($pdo, $getUserId);
            $subject = $userId !== null
                ? 'puzzle_start:u:' . $userId
                : 'puzzle_start:ip:' . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            if (!rate_limit_take($pdo, $subject, 60, 600)) {
                throw new ApiError(429, 'Too many puzzle requests. Try again shortly.');
            }
            return envelope_success(puzzle_round_start($pdo, $userId, $exclude));
        }

        if ($action === 'puzzle_finish' || $action === 'puzzle_abandon') {
            require_once __DIR__ . '/lib/puzzle_round_service.php';
            $userId = ghost_quest_optional_user($pdo, $getUserId);
            explainers_require_json($contentType);
            if ($body instanceof Closure) {
                $body = $body();
            }
            if (!is_array($body)) {
                throw new ApiError(422, 'Invalid request');
            }
            $roundId = $body['round_id'] ?? null;
            if (!is_string($roundId) || preg_match('/\A[0-9a-f]{64}\z/i', $roundId) !== 1) {
                throw new ApiError(422, 'Invalid request');
            }
            $roundId = strtolower($roundId);
            if ($action === 'puzzle_abandon') {
                return envelope_success(puzzle_round_abandon($pdo, $userId, $roundId));
            }
            $turns = ghost_quest_bounded($body['turns'] ?? null, 10000);
            $wrongDrops = ghost_quest_bounded($body['wrong_drops'] ?? null, 10000);
            return envelope_success(puzzle_round_finish($pdo, $userId, $roundId, $turns, $wrongDrops));
        }

        if ($action === 'puzzle') {
            require_once __DIR__ . '/lib/search_service.php';
            require_once __DIR__ . '/lib/puzzle_service.php';
            $exclude = $query['exclude'] ?? null;
            if ($exclude !== null) {
                if (!is_string($exclude) || preg_match(SCENE_IMAGE_URL_PATTERN, $exclude) !== 1) {
                    throw new ApiError(422, 'Invalid request');
                }
            }
            $userId = ghost_quest_optional_user($pdo, $getUserId);
            $subject = $userId !== null
                ? 'puzzle:u:' . $userId
                : 'puzzle:ip:' . (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            if (!rate_limit_take($pdo, $subject, 60, 600)) {
                throw new ApiError(429, 'Too many puzzle requests. Try again shortly.');
            }
            return envelope_success(puzzle_pick_round($pdo, $exclude, null));
        }

        if ($action === 'leaderboard') {
            $board = $query['board'] ?? null;
            if (!is_string($board) || !in_array($board, GHOST_QUEST_BOARDS, true)) {
                throw new ApiError(422, 'Invalid request');
            }
            $limit = GHOST_QUEST_DEFAULT_LIMIT;
            if (array_key_exists('limit', $query) && $query['limit'] !== null) {
                $raw = $query['limit'];
                if (is_string($raw) && preg_match('/\A[0-9]{1,3}\z/', $raw) === 1) {
                    $raw = (int) $raw;
                }
                if (!is_int($raw) || $raw < 1 || $raw > GHOST_QUEST_MAX_LIMIT) {
                    throw new ApiError(422, 'Invalid request');
                }
                $limit = $raw;
            }
            require_once __DIR__ . '/lib/leaderboard_service.php';
            $userId = ghost_quest_optional_user($pdo, $getUserId);
            $data = leaderboard_with_me($pdo, $board, $limit, $userId);
            return envelope_success(['board' => $board] + $data);
        }

        require_once __DIR__ . '/lib/ghost_service.php';

        if ($action === 'status') {
            return envelope_success(ghost_status($pdo, ghost_quest_optional_user($pdo, $getUserId)));
        }

        if ($action === 'start') {
            return envelope_success(ghost_start($pdo, ghost_quest_optional_user($pdo, $getUserId)));
        }

        // finish
        $userId = explainers_require_user($pdo, $getUserId);
        explainers_require_json($contentType);
        if ($body instanceof Closure) {
            $body = $body();
        }
        if (!is_array($body)) {
            throw new ApiError(400, 'Invalid request body');
        }
        $token = $body['session_token'] ?? null;
        if (!is_string($token) || preg_match('/\A[0-9a-f]{64}\z/i', $token) !== 1) {
            throw new ApiError(422, 'Invalid request');
        }
        $score = ghost_quest_count($body['score'] ?? null);
        $busted = ghost_quest_count($body['ghosts_busted'] ?? null);
        $misses = ghost_quest_count($body['misses'] ?? null);
        $maxWave = ghost_quest_count($body['max_wave'] ?? null);

        return envelope_success(ghost_finish($pdo, $userId, strtolower($token), $score, $busted, $misses, $maxWave));
    });
}

// Run only when requested directly, not when included by tests.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    envelope_handle(static function () {
        $length = isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string) $_SERVER['CONTENT_LENGTH'])
            ? (int) $_SERVER['CONTENT_LENGTH'] : null;
        return ghost_quest_handle(
            db(),
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $_GET,
            static fn (): array => explainers_read_body($length),
            null,
            $_SERVER['CONTENT_TYPE'] ?? null
        );
    });
}
