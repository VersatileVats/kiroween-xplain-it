<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 8: Contributor points formula
 *
 * **Validates: Requirements 12.5, 12.6, 12.7**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class LeaderboardContributorPointsPropertyTest extends CreditTestCase
{
    use TestTrait;

    private const MAX_USERS = 5;
    private const MAX_COLLABS = 6;
    private const STATUSES = ['completed', 'completed', 'pending', 'declined', 'expired', 'accepted'];

    /**
     * For any set of Members, published explainers and collabs, every Member with points > 0
     * appears with points = explainers * 2 + collabs, where the requester and the creator of a
     * completed collab each get +1 collab. Members with 0 points do not appear. Drafts and
     * non-completed collabs add nothing.
     */
    public function testContributorPointsEqualExplainersTimesTwoPlusCollabs(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(2, self::MAX_USERS),
                Generators::vector(self::MAX_USERS, Generators::choose(0, 4)),  // published explainers
                Generators::vector(self::MAX_USERS, Generators::choose(0, 2)),  // draft explainers
                Generators::vector(
                    self::MAX_COLLABS,
                    Generators::tuple(
                        Generators::bool(),                                      // collab present
                        Generators::choose(0, self::MAX_USERS - 1),              // requester index
                        Generators::choose(0, self::MAX_USERS - 2),              // creator offset
                        Generators::elements(self::STATUSES)
                    )
                )
            )
            ->then(function (int $n, array $published, array $drafts, array $collabs): void {
                $users = [];
                $expectedEx = [];
                $expectedCo = [];
                for ($i = 0; $i < $n; $i++) {
                    $uid = $this->createUser(0);
                    $users[$i] = $uid;
                    $expectedEx[$uid] = $published[$i];
                    $expectedCo[$uid] = 0;
                    for ($k = 0; $k < $published[$i]; $k++) {
                        $this->insertExplainer($uid, 'published');
                    }
                    for ($k = 0; $k < $drafts[$i]; $k++) {
                        $this->insertExplainer($uid, 'draft');
                    }
                }

                foreach ($collabs as [$present, $reqIdx, $offset, $status]) {
                    if (!$present) {
                        continue;
                    }
                    $reqIdx %= $n;
                    $creIdx = ($reqIdx + 1 + ($offset % ($n - 1))) % $n; // never equal to $reqIdx
                    $requester = $users[$reqIdx];
                    $creator = $users[$creIdx];
                    $explainerId = $this->insertExplainer($creator, 'draft'); // draft: adds no points
                    $this->pdo->prepare(
                        'INSERT INTO xit_collab_requests
                            (explainer_id, requester_user_id, creator_user_id, proposal_text, frozen_credits, status, expires_at)
                         VALUES (?, ?, ?, ?, 10, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))'
                    )->execute([$explainerId, $requester, $creator, 'proposal', $status]);
                    if ($status === 'completed') {
                        $expectedCo[$requester]++;
                        $expectedCo[$creator]++;
                    }
                }

                $names = $this->usernames(array_values($users));
                $rows = leaderboard_contributors($this->pdo, 100000);
                $byName = [];
                foreach ($rows as $row) {
                    $byName[$row['username']] = $row;
                }

                foreach ($users as $uid) {
                    $ex = $expectedEx[$uid];
                    $co = $expectedCo[$uid];
                    $points = $ex * 2 + $co;
                    $name = $names[$uid];
                    if ($points > 0) {
                        $this->assertArrayHasKey($name, $byName);
                        $this->assertSame($ex, $byName[$name]['explainers']);
                        $this->assertSame($co, $byName[$name]['collabs']);
                        $this->assertSame($points, $byName[$name]['points']);
                    } else {
                        $this->assertArrayNotHasKey($name, $byName);
                    }
                }
            });
    }

    private function insertExplainer(int $creatorId, string $status): int
    {
        $slug = 'lbp-' . bin2hex(random_bytes(8));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'Leaderboard ' . $slug, $status, $creatorId]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> user id => username
     */
    private function usernames(array $ids): array
    {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->pdo->prepare("SELECT id, username FROM xit_users WHERE id IN ($in)");
        $stmt->execute($ids);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['id']] = (string) $r['username'];
        }
        return $out;
    }
}
