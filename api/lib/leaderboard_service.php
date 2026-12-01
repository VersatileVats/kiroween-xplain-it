<?php
declare(strict_types=1);

/**
 * Leaderboard service: read-only rankings for Top Contributors and Top Ghost Busters.
 *
 * Every query is a prepared statement. The limit is bound as an integer, so the number of
 * statements run never depends on it. No query selects an email, password hash, session token
 * or user id into the result: rows carry only rank, username and the board's own figures.
 * No function here reads the session or writes to any table.
 *
 * Username ties are ordered with the binary collation so the order is case-sensitive ASCII.
 */

/**
 * Base query: one row per Member with points > 0.
 * explainers = published explainers created; collabs = completed collabs on either side.
 */
function leaderboard_contributors_base_sql(): string
{
    return "SELECT u.username AS username,
                   SUM(t.ex) AS explainers,
                   SUM(t.co) AS collabs,
                   SUM(t.ex) * 2 + SUM(t.co) AS points
            FROM (
                SELECT creator_user_id AS user_id, COUNT(*) AS ex, 0 AS co
                FROM xit_explainers
                WHERE status = 'published' AND creator_user_id IS NOT NULL
                GROUP BY creator_user_id
                UNION ALL
                SELECT requester_user_id AS user_id, 0 AS ex, COUNT(*) AS co
                FROM xit_collab_requests
                WHERE status = 'completed'
                GROUP BY requester_user_id
                UNION ALL
                SELECT creator_user_id AS user_id, 0 AS ex, COUNT(*) AS co
                FROM xit_collab_requests
                WHERE status = 'completed'
                GROUP BY creator_user_id
            ) t
            INNER JOIN xit_users u ON u.id = t.user_id
            GROUP BY t.user_id, u.username
            HAVING points > 0";
}

/**
 * Base query: one row per Member holding their Best_Run among finished sessions with score > 0.
 * Best_Run = highest score, then earliest ended_at, then lowest id.
 */
function leaderboard_ghosts_base_sql(): string
{
    return "SELECT u.username AS username,
                   s.score AS best_score,
                   s.ghosts_busted AS ghosts_busted,
                   s.ended_at AS ended_at,
                   UNIX_TIMESTAMP(s.ended_at) AS ended_at_unix,
                   DATE_FORMAT(s.ended_at, '%Y-%m-%d') AS run_date
            FROM xit_ghost_sessions s
            INNER JOIN xit_users u ON u.id = s.user_id
            WHERE s.ended_at IS NOT NULL AND s.user_id IS NOT NULL AND s.score > 0
              AND NOT EXISTS (
                SELECT 1 FROM xit_ghost_sessions o
                WHERE o.user_id = s.user_id AND o.ended_at IS NOT NULL AND o.score > 0
                  AND (o.score > s.score
                       OR (o.score = s.score AND o.ended_at < s.ended_at)
                       OR (o.score = s.score AND o.ended_at = s.ended_at AND o.id < s.id))
              )";
}

if (!defined('PUZZLE_LEADERBOARD_LIMIT')) {
    define('PUZZLE_LEADERBOARD_LIMIT', 10);
}

/**
 * Base query: one row per Member holding today's Best_Daily_Score among finished Puzzle Rounds.
 * Guest Rounds (user_id NULL) and non-finished Rounds are excluded. Best = highest score,
 * then earliest ended_at, then lowest id.
 */
function leaderboard_puzzles_base_sql(): string
{
    return "SELECT u.username AS username, r.score AS best_score, r.ended_at AS ended_at
            FROM xit_puzzle_rounds r
            INNER JOIN xit_users u ON u.id = r.user_id
            WHERE r.status = 'finished' AND r.user_id IS NOT NULL
              AND r.ended_at >= CURDATE() AND r.ended_at < CURDATE() + INTERVAL 1 DAY
              AND NOT EXISTS (
                SELECT 1 FROM xit_puzzle_rounds o
                WHERE o.user_id = r.user_id AND o.status = 'finished'
                  AND o.ended_at >= CURDATE() AND o.ended_at < CURDATE() + INTERVAL 1 DAY
                  AND (o.score > r.score
                       OR (o.score = r.score AND o.ended_at < r.ended_at)
                       OR (o.score = r.score AND o.ended_at = r.ended_at AND o.id < r.id))
              )";
}

/**
 * Top Puzzlers Today (one Best_Daily_Score per Member), ranked 1..n, at most
 * PUZZLE_LEADERBOARD_LIMIT rows. Username and score only.
 *
 * @return array<int, array{rank:int, username:string, best_score:int}>
 */
function leaderboard_puzzles(PDO $pdo, int $limit): array
{
    $stmt = $pdo->prepare(
        'SELECT b.username, b.best_score
         FROM (' . leaderboard_puzzles_base_sql() . ') b
         ORDER BY b.best_score DESC, b.ended_at ASC, b.username COLLATE utf8mb4_bin ASC
         LIMIT ?'
    );
    $stmt->bindValue(1, max(0, min($limit, PUZZLE_LEADERBOARD_LIMIT)), PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    $rank = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rank++;
        $rows[] = [
            'rank' => $rank,
            'username' => (string) $r['username'],
            'best_score' => (int) $r['best_score'],
        ];
    }
    return $rows;
}

/**
 * Top contributors, ranked 1..n.
 *
 * @return array<int, array{rank:int, username:string, explainers:int, collabs:int, points:int}>
 */
function leaderboard_contributors(PDO $pdo, int $limit): array
{
    $stmt = $pdo->prepare(
        'SELECT b.username, b.explainers, b.collabs, b.points
         FROM (' . leaderboard_contributors_base_sql() . ') b
         ORDER BY b.points DESC, b.username COLLATE utf8mb4_bin ASC
         LIMIT ?'
    );
    $stmt->bindValue(1, max(0, $limit), PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    $rank = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rank++;
        $rows[] = [
            'rank' => $rank,
            'username' => (string) $r['username'],
            'explainers' => (int) $r['explainers'],
            'collabs' => (int) $r['collabs'],
            'points' => (int) $r['points'],
        ];
    }
    return $rows;
}

/**
 * Top Ghost Busters (one Best_Run per Member), ranked 1..n.
 *
 * @return array<int, array{rank:int, username:string, best_score:int, ghosts_busted:int, date:string}>
 */
function leaderboard_ghosts(PDO $pdo, int $limit): array
{
    $stmt = $pdo->prepare(
        'SELECT b.username, b.best_score, b.ghosts_busted, b.run_date, b.ended_at_unix
         FROM (' . leaderboard_ghosts_base_sql() . ') b
         ORDER BY b.best_score DESC, b.ended_at ASC, b.username COLLATE utf8mb4_bin ASC
         LIMIT ?'
    );
    $stmt->bindValue(1, max(0, $limit), PDO::PARAM_INT);
    $stmt->execute();

    $rows = [];
    $rank = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rank++;
        $rows[] = [
            'rank' => $rank,
            'username' => (string) $r['username'],
            'best_score' => (int) $r['best_score'],
            'ghosts_busted' => (int) $r['ghosts_busted'],
            'date' => (string) $r['run_date'],
            'ended_at_unix' => (int) $r['ended_at_unix'],
        ];
    }
    return $rows;
}

/**
 * The true rank and row of one Member on a board, or null when they are not ranked.
 * Rank is 1 + the number of rows ordered strictly before theirs.
 *
 * @param string $board 'contributors', 'ghosts' or 'puzzles'
 * @return array<string, mixed>|null Same keys as the board's rows, without is_me.
 */
function leaderboard_rank_of(PDO $pdo, string $board, int $userId): ?array
{
    if ($board === 'contributors') {
        $stmt = $pdo->prepare(
            'SELECT b.username, b.explainers, b.collabs, b.points
             FROM (' . leaderboard_contributors_base_sql() . ') b
             INNER JOIN xit_users me ON me.username = b.username
             WHERE me.id = ?'
        );
        $stmt->execute([$userId]);
        $mine = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mine) {
            return null;
        }
        $points = (int) $mine['points'];

        $cnt = $pdo->prepare(
            'SELECT COUNT(*) FROM (' . leaderboard_contributors_base_sql() . ') b
             WHERE b.points > ?
                OR (b.points = ? AND b.username COLLATE utf8mb4_bin < ? COLLATE utf8mb4_bin)'
        );
        $cnt->execute([$points, $points, (string) $mine['username']]);

        return [
            'rank' => (int) $cnt->fetchColumn() + 1,
            'username' => (string) $mine['username'],
            'explainers' => (int) $mine['explainers'],
            'collabs' => (int) $mine['collabs'],
            'points' => $points,
        ];
    }

    if ($board === 'ghosts') {
        $stmt = $pdo->prepare(
            'SELECT b.username, b.best_score, b.ghosts_busted, b.ended_at, b.ended_at_unix, b.run_date
             FROM (' . leaderboard_ghosts_base_sql() . ') b
             INNER JOIN xit_users me ON me.username = b.username
             WHERE me.id = ?'
        );
        $stmt->execute([$userId]);
        $mine = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mine) {
            return null;
        }
        $score = (int) $mine['best_score'];

        $cnt = $pdo->prepare(
            'SELECT COUNT(*) FROM (' . leaderboard_ghosts_base_sql() . ') b
             WHERE b.best_score > ?
                OR (b.best_score = ? AND b.ended_at < ?)
                OR (b.best_score = ? AND b.ended_at = ?
                    AND b.username COLLATE utf8mb4_bin < ? COLLATE utf8mb4_bin)'
        );
        $cnt->execute([
            $score,
            $score, (string) $mine['ended_at'],
            $score, (string) $mine['ended_at'], (string) $mine['username'],
        ]);

        return [
            'rank' => (int) $cnt->fetchColumn() + 1,
            'username' => (string) $mine['username'],
            'best_score' => $score,
            'ghosts_busted' => (int) $mine['ghosts_busted'],
            'date' => (string) $mine['run_date'],
            'ended_at_unix' => (int) $mine['ended_at_unix'],
        ];
    }

    if ($board === 'puzzles') {
        $stmt = $pdo->prepare(
            'SELECT b.username, b.best_score, b.ended_at
             FROM (' . leaderboard_puzzles_base_sql() . ') b
             INNER JOIN xit_users me ON me.username = b.username
             WHERE me.id = ?'
        );
        $stmt->execute([$userId]);
        $mine = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$mine) {
            return null;
        }
        $score = (int) $mine['best_score'];

        $cnt = $pdo->prepare(
            'SELECT COUNT(*) FROM (' . leaderboard_puzzles_base_sql() . ') b
             WHERE b.best_score > ?
                OR (b.best_score = ? AND b.ended_at < ?)
                OR (b.best_score = ? AND b.ended_at = ?
                    AND b.username COLLATE utf8mb4_bin < ? COLLATE utf8mb4_bin)'
        );
        $cnt->execute([
            $score,
            $score, (string) $mine['ended_at'],
            $score, (string) $mine['ended_at'], (string) $mine['username'],
        ]);

        return [
            'rank' => (int) $cnt->fetchColumn() + 1,
            'username' => (string) $mine['username'],
            'best_score' => $score,
        ];
    }

    throw new InvalidArgumentException('board must be contributors, ghosts or puzzles');
}

/**
 * A board's top rows with is_me flags, plus a separate "me" row when the viewer ranks below
 * the limit.
 *
 * - $userId null (Guest) or not ranked: rows carry is_me=false and no 'me' key is returned.
 * - True rank <= $limit: the viewer's own row is in 'rows' with is_me=true; no 'me' key.
 * - True rank > $limit: 'me' holds the viewer's row with its true rank and is_me=true.
 *
 * @param string $board 'contributors', 'ghosts' or 'puzzles'
 * @return array{rows: array<int, array<string, mixed>>, me?: array<string, mixed>}
 */
function leaderboard_with_me(PDO $pdo, string $board, int $limit, ?int $userId): array
{
    if ($board === 'contributors') {
        $rows = leaderboard_contributors($pdo, $limit);
    } elseif ($board === 'ghosts') {
        $rows = leaderboard_ghosts($pdo, $limit);
    } elseif ($board === 'puzzles') {
        $limit = min($limit, PUZZLE_LEADERBOARD_LIMIT);
        $rows = leaderboard_puzzles($pdo, $limit);
    } else {
        throw new InvalidArgumentException('board must be contributors, ghosts or puzzles');
    }

    $mine = $userId === null ? null : leaderboard_rank_of($pdo, $board, $userId);

    foreach ($rows as $i => $row) {
        $rows[$i]['is_me'] = $mine !== null && $row['username'] === $mine['username'];
    }

    $out = ['rows' => $rows];
    if ($mine !== null && (int) $mine['rank'] > max(0, $limit)) {
        $mine['is_me'] = true;
        $out['me'] = $mine;
    }
    return $out;
}
