<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 12: Leaderboard row shape never leaks identity fields
 *
 * **Validates: Requirements 12.13**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class LeaderboardRowShapePropertyTest extends CreditTestCase
{
    use TestTrait;

    private const CONTRIBUTOR_KEYS = ['rank', 'username', 'explainers', 'collabs', 'points', 'is_me'];
    private const GHOST_KEYS = ['rank', 'username', 'best_score', 'ghosts_busted', 'date', 'ended_at_unix', 'is_me'];
    private const FORBIDDEN_KEYS = ['email', 'user_id', 'id', 'password_hash', 'session_token', 'token'];

    /**
     * For any mix of Members, published explainers, completed collabs and finished runs,
     * every row (and the me row) from both boards has only documented keys and never an
     * identity field, and no value equals a member's email or password hash.
     */
    public function testRowsContainOnlyDocumentedKeys(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(1, 4),                       // members
                Generators::choose(0, 3),                       // published explainers per member
                Generators::choose(0, 3),                       // finished runs per member
                Generators::choose(0, 2),                       // completed collabs (member i -> member i+1)
                Generators::choose(1, 50)                       // limit
            )
            ->then(function (int $members, int $explainers, int $runs, int $collabs, int $limit): void {
                $ids = [];
                for ($i = 0; $i < $members; $i++) {
                    $ids[] = $this->createUser(0);
                }

                $firstExplainer = null;
                foreach ($ids as $uid) {
                    for ($e = 0; $e < $explainers; $e++) {
                        $slug = 'lb-' . bin2hex(random_bytes(8));
                        $this->pdo->prepare(
                            "INSERT INTO xit_explainers (slug, title, status, creator_user_id)
                             VALUES (?, ?, 'published', ?)"
                        )->execute([$slug, 'Title ' . $slug, $uid]);
                        $firstExplainer ??= [(int) $this->pdo->lastInsertId(), $uid];
                    }
                    for ($r = 0; $r < $runs; $r++) {
                        $this->pdo->prepare(
                            'INSERT INTO xit_ghost_sessions (user_id, session_token, score, ghosts_busted, ended_at)
                             VALUES (?, ?, ?, ?, NOW())'
                        )->execute([$uid, bin2hex(random_bytes(32)), 5 * random_int(1, 40), random_int(0, 25)]);
                    }
                }

                if ($firstExplainer !== null && $members >= 2) {
                    for ($c = 0; $c < $collabs; $c++) {
                        $this->pdo->prepare(
                            "INSERT INTO xit_collab_requests
                               (explainer_id, requester_user_id, creator_user_id, proposal_text,
                                frozen_credits, status, expires_at)
                             VALUES (?, ?, ?, 'p', 10, 'completed', NOW())"
                        )->execute([$firstExplainer[0], $ids[1], $firstExplainer[1]]);
                    }
                }

                $secrets = [];
                foreach ($ids as $uid) {
                    $row = $this->pdo->query('SELECT email, password_hash FROM xit_users WHERE id = ' . $uid)
                        ->fetch(PDO::FETCH_ASSOC);
                    $secrets[] = $row['email'];
                    $secrets[] = $row['password_hash'];
                }

                $boards = [
                    'contributors' => [self::CONTRIBUTOR_KEYS, leaderboard_contributors($this->pdo, $limit)],
                    'ghosts' => [self::GHOST_KEYS, leaderboard_ghosts($this->pdo, $limit)],
                ];

                foreach ($boards as $board => [$allowed, $rows]) {
                    foreach ($ids as $uid) {
                        $me = leaderboard_rank_of($this->pdo, $board, $uid);
                        if ($me !== null) {
                            $rows[] = $me;
                            $rows[] = $me + ['is_me' => true];
                        }
                    }
                    foreach ($rows as $row) {
                        $this->assertSame([], array_values(array_diff(array_keys($row), $allowed)), "$board row has undocumented keys");
                        $this->assertArrayHasKey('rank', $row);
                        $this->assertArrayHasKey('username', $row);
                        if ($board === 'ghosts') {
                            $this->assertArrayHasKey('ended_at_unix', $row);
                            $this->assertIsInt($row['ended_at_unix']);
                        }
                        $this->assertSame([], array_values(array_intersect(array_keys($row), self::FORBIDDEN_KEYS)));
                        foreach ($row as $value) {
                            $this->assertNotContains($value, $secrets, "$board row leaks an email or password hash");
                        }
                    }
                }
            });
    }
}
