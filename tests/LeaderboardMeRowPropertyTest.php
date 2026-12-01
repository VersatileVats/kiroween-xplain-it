<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 11: Personal rank and "me" row placement
 *
 * **Validates: Requirements 12.12**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class LeaderboardMeRowPropertyTest extends CreditTestCase
{
    use TestTrait;

    /**
     * For any set of ranked Members, any limit and any viewing Member: when the true rank r
     * is <= limit the viewer's row is in the returned rows with is_me true and there is no
     * separate me row; when r > limit a separate me row carries the true rank r.
     */
    public function testMeRowPlacementOnGhostsBoard(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::vector(8, Generators::choose(1, 6)), // scores (ties likely)
                Generators::choose(2, 8),                        // number of ranked members
                Generators::choose(1, 10),                       // limit
                Generators::choose(0, 7)                         // index of the viewer
            )
            ->then(function (array $scores, int $n, int $limit, int $viewerIdx): void {
                $viewerIdx %= $n;
                $userIds = [];
                $names = [];
                for ($i = 0; $i < $n; $i++) {
                    $uid = $this->createUser(0);
                    $userIds[] = $uid;
                    $stmt = $this->pdo->prepare('SELECT username FROM xit_users WHERE id = ?');
                    $stmt->execute([$uid]);
                    $names[$uid] = (string) $stmt->fetchColumn();
                    $this->pdo->prepare(
                        'INSERT INTO xit_ghost_sessions (user_id, session_token, score, ended_at)
                         VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND))'
                    )->execute([$uid, bin2hex(random_bytes(32)), $scores[$i] * 5, $i + 1]);
                }
                $viewer = $userIds[$viewerIdx];

                // Oracle: position of the viewer in the full (unlimited) ordering.
                $full = leaderboard_ghosts($this->pdo, 100000);
                $trueRank = null;
                foreach ($full as $row) {
                    if ($row['username'] === $names[$viewer]) {
                        $trueRank = $row['rank'];
                    }
                }
                $this->assertNotNull($trueRank);

                $this->assertSame($trueRank, leaderboard_rank_of($this->pdo, 'ghosts', $viewer)['rank']);

                $result = leaderboard_with_me($this->pdo, 'ghosts', $limit, $viewer);
                $this->assertLessThanOrEqual($limit, count($result['rows']));

                $flagged = array_values(array_filter($result['rows'], static fn (array $r): bool => $r['is_me'] === true));

                if ($trueRank <= $limit) {
                    $this->assertArrayNotHasKey('me', $result);
                    $this->assertCount(1, $flagged);
                    $this->assertSame($names[$viewer], $flagged[0]['username']);
                    $this->assertSame($trueRank, $flagged[0]['rank']);
                } else {
                    $this->assertCount(0, $flagged);
                    $this->assertArrayHasKey('me', $result);
                    $this->assertSame($names[$viewer], $result['me']['username']);
                    $this->assertSame($trueRank, $result['me']['rank']);
                    $this->assertTrue($result['me']['is_me']);
                }
            });
    }
}
