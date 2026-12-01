<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * Feature: 04-leaderboard-and-ghost-busters, Property 9: Contributors ordering.
 *
 * leaderboard_contributors() returns rows with points non-increasing, and rows with equal
 * points ordered by username non-decreasing in case-sensitive ASCII (byte) order. Ranks run
 * 1..n, and the seeded Members' points equal 2 * published explainers + completed collabs
 * (counted for both the requester and the creator).
 *
 * Runs against the *_test database inside the CreditTestCase transaction (rolled back).
 * Usernames use a small mixed-case alphabet so case-sensitive ties are exercised.
 *
 * **Validates: Requirements 12.8**
 */
#[Group('db')]
final class LeaderboardContributorsOrderTest extends CreditTestCase
{
    use TestTrait;

    private const ITERATIONS = 100;
    private const MEMBERS = 8;
    private const COLLABS = 6;
    private const ALPHABET = ['a', 'A', 'b', 'B', '0'];

    private function insertUser(string $username): int
    {
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([strtolower($username) . '@example.test', $username, $username, 'x']);
        return (int) $this->pdo->lastInsertId();
    }

    private function insertExplainer(int $creatorId, string $status): int
    {
        $slug = 'lb-' . bin2hex(random_bytes(8));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, $slug, $status, $creatorId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function testContributorsAreOrderedByPointsThenUsername(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::vector(self::MEMBERS, Generators::vector(2, Generators::elements(self::ALPHABET))),
                Generators::vector(self::MEMBERS, Generators::choose(0, 3)),
                Generators::vector(
                    self::COLLABS,
                    Generators::tuple(Generators::choose(0, self::MEMBERS - 1), Generators::choose(0, self::MEMBERS - 1))
                )
            )
            ->then(function (array $nameChars, array $published, array $collabPairs): void {
                $this->pdo->exec('SAVEPOINT lb_iter');
                try {
                    $prefix = 'Q' . bin2hex(random_bytes(3));
                    $ids = [];
                    $names = [];
                    $expected = [];
                    foreach ($nameChars as $i => $chars) {
                        // The trailing index keeps names unique under the case-insensitive column collation.
                        $names[$i] = $prefix . implode('', $chars) . $i;
                        $ids[$i] = $this->insertUser($names[$i]);
                        $expected[$names[$i]] = 0;
                    }
                    foreach ($published as $i => $count) {
                        for ($k = 0; $k < $count; $k++) {
                            $this->insertExplainer($ids[$i], 'published');
                            $expected[$names[$i]] += 2;
                        }
                    }
                    foreach ($collabPairs as [$req, $cre]) {
                        if ($req === $cre) {
                            continue;
                        }
                        $exId = $this->insertExplainer($ids[$cre], 'draft');
                        $this->pdo->prepare(
                            "INSERT INTO xit_collab_requests
                               (explainer_id, requester_user_id, creator_user_id, proposal_text, frozen_credits, status, expires_at)
                             VALUES (?, ?, ?, 'p', 10, 'completed', NOW() + INTERVAL 1 DAY)"
                        )->execute([$exId, $ids[$req], $ids[$cre]]);
                        $expected[$names[$req]] += 1;
                        $expected[$names[$cre]] += 1;
                    }

                    $rows = leaderboard_contributors($this->pdo, 100000);

                    // Ordering: points non-increasing, ties by username non-decreasing (byte order).
                    $prev = null;
                    foreach ($rows as $n => $row) {
                        $this->assertSame($n + 1, $row['rank']);
                        $this->assertGreaterThan(0, $row['points']);
                        if ($prev !== null) {
                            $this->assertGreaterThanOrEqual($row['points'], $prev['points'], 'points must not increase');
                            if ($prev['points'] === $row['points']) {
                                $this->assertLessThan(
                                    0,
                                    strcmp($prev['username'], $row['username']),
                                    'ties must be ordered by username ascending: ' . $prev['username'] . ' before ' . $row['username']
                                );
                            }
                        }
                        $prev = $row;
                    }

                    // The seeded Members appear exactly when they have points, with the expected points.
                    $byName = [];
                    foreach ($rows as $row) {
                        $byName[$row['username']] = $row['points'];
                    }
                    foreach ($expected as $name => $points) {
                        if ($points > 0) {
                            $this->assertSame($points, $byName[$name] ?? null, 'points for ' . $name);
                        } else {
                            $this->assertArrayNotHasKey($name, $byName);
                        }
                    }
                } finally {
                    $this->pdo->exec('ROLLBACK TO SAVEPOINT lb_iter');
                }
            });
    }
}
