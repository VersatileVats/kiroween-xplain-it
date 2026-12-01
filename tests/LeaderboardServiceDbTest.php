<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/leaderboard_service.php';

/**
 * PDO that counts every statement prepared or run through it, so a test can compare the
 * query count of two calls.
 */
final class LeaderboardCountingPdo extends PDO
{
    public int $statements = 0;

    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        $this->statements++;
        return parent::prepare($query, $options);
    }

    #[\ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs)
    {
        $this->statements++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    #[\ReturnTypeWillChange]
    public function exec(string $statement)
    {
        $this->statements++;
        return parent::exec($statement);
    }
}

/**
 * Unit tests for api/lib/leaderboard_service.php against the *_test database.
 *
 * Each test runs in the CreditTestCase transaction (rolled back). Users are created with a
 * unique prefix and results are filtered by it, so other rows in the database do not matter.
 * The query-count test uses its own connection and transaction (rolled back in finally).
 *
 * **Validates: Requirements 12.6, 12.7, 12.8, 12.11, 12.14, 15.3**
 */
#[Group('db')]
final class LeaderboardServiceDbTest extends CreditTestCase
{
    private string $prefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = 'Z' . bin2hex(random_bytes(3));
    }

    private function user(string $suffix, ?PDO $pdo = null): int
    {
        $pdo ??= $this->pdo;
        $name = $this->prefix . $suffix;
        $pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([strtolower($name) . '@example.test', $name, $name, 'x']);
        return (int) $pdo->lastInsertId();
    }

    private function explainer(int $creatorId, string $status, ?PDO $pdo = null): int
    {
        $pdo ??= $this->pdo;
        $slug = 'lbs-' . bin2hex(random_bytes(8));
        $pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, $slug, $status, $creatorId]);
        return (int) $pdo->lastInsertId();
    }

    private function collab(int $requester, int $creator, string $status, ?PDO $pdo = null): void
    {
        $pdo ??= $this->pdo;
        $exId = $this->explainer($creator, 'draft', $pdo);
        $pdo->prepare(
            'INSERT INTO xit_collab_requests
               (explainer_id, requester_user_id, creator_user_id, proposal_text, frozen_credits, status, expires_at)
             VALUES (?, ?, ?, ?, 10, ?, DATE_ADD(NOW(), INTERVAL 1 DAY))'
        )->execute([$exId, $requester, $creator, 'p', $status]);
    }

    private function insertRun(int $userId, int $score, ?string $endedAt, int $busted = 0, ?PDO $pdo = null): int
    {
        $pdo ??= $this->pdo;
        $pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, score, ghosts_busted, ended_at)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$userId, bin2hex(random_bytes(32)), $score, $busted, $endedAt]);
        return (int) $pdo->lastInsertId();
    }

    /** Rows of a board whose username starts with this test's prefix, keyed by username. */
    private function mine(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (str_starts_with($row['username'], $this->prefix)) {
                $out[$row['username']] = $row;
            }
        }
        return $out;
    }

    public function testBothSidesOfACompletedCollabAreCredited(): void
    {
        $req = $this->user('Req');
        $cre = $this->user('Cre');
        $this->collab($req, $cre, 'completed');

        $rows = $this->mine(leaderboard_contributors($this->pdo, 100000));

        foreach (['Req', 'Cre'] as $s) {
            $row = $rows[$this->prefix . $s];
            $this->assertSame(1, $row['collabs']);
            $this->assertSame(0, $row['explainers']);
            $this->assertSame(1, $row['points']);
        }
    }

    public function testPointsAreTwoPerPublishedExplainerPlusOnePerCollab(): void
    {
        $a = $this->user('A');
        $b = $this->user('B');
        $this->explainer($a, 'published');
        $this->explainer($a, 'published');
        $this->explainer($a, 'draft'); // adds nothing
        $this->collab($a, $b, 'completed');
        $this->collab($b, $a, 'completed');

        $rows = $this->mine(leaderboard_contributors($this->pdo, 100000));

        $this->assertSame(2, $rows[$this->prefix . 'A']['explainers']);
        $this->assertSame(2, $rows[$this->prefix . 'A']['collabs']);
        $this->assertSame(6, $rows[$this->prefix . 'A']['points']);
        $this->assertSame(2, $rows[$this->prefix . 'B']['points']);
    }

    public function testZeroPointMembersAreExcluded(): void
    {
        $idle = $this->user('Idle');
        $draftOnly = $this->user('Draft');
        $other = $this->user('Other');
        $this->explainer($draftOnly, 'draft');
        foreach (['pending', 'declined', 'expired'] as $status) {
            $this->collab($idle, $other, $status);
        }

        $rows = $this->mine(leaderboard_contributors($this->pdo, 100000));

        $this->assertSame([], $rows);
    }

    public function testContributorTiesAreOrderedByUsernameInByteOrder(): void
    {
        $lower = $this->user('a1');
        $upper = $this->user('B1');
        $top = $this->user('C1');
        $this->explainer($lower, 'published');
        $this->explainer($upper, 'published');
        $this->explainer($top, 'published');
        $this->explainer($top, 'published');

        $rows = array_keys($this->mine(leaderboard_contributors($this->pdo, 100000)));

        // Higher points first, then equal points by binary username order ('B' before 'a').
        $this->assertSame([$this->prefix . 'C1', $this->prefix . 'B1', $this->prefix . 'a1'], $rows);
    }

    public function testRanksRunFromOneWithoutGaps(): void
    {
        $this->explainer($this->user('A1'), 'published');
        $rows = leaderboard_contributors($this->pdo, 100000);

        foreach ($rows as $i => $row) {
            $this->assertSame($i + 1, $row['rank']);
        }
    }

    public function testGhostsBestRunTieBreaksOnEarliestEndedAtThenLowestId(): void
    {
        $u = $this->user('G');
        $this->insertRun($u, 50, '2030-01-02 10:00:00', 9);
        $earliest = $this->insertRun($u, 50, '2030-01-01 10:00:00', 3);
        $this->insertRun($u, 40, '2030-01-01 09:00:00', 1);

        // Same score and ended_at: the lowest id wins.
        $v = $this->user('H');
        $low = $this->insertRun($v, 30, '2030-01-03 10:00:00', 4);
        $this->insertRun($v, 30, '2030-01-03 10:00:00', 8);

        $rows = $this->mine(leaderboard_ghosts($this->pdo, 100000));

        $this->assertNotSame(0, $earliest);
        $this->assertSame(50, $rows[$this->prefix . 'G']['best_score']);
        $this->assertSame(3, $rows[$this->prefix . 'G']['ghosts_busted']);
        $this->assertSame('2030-01-01', $rows[$this->prefix . 'G']['date']);
        $this->assertNotSame(0, $low);
        $this->assertSame(4, $rows[$this->prefix . 'H']['ghosts_busted']);
    }

    public function testGhostsAreOrderedByScoreThenEndedAtThenUsername(): void
    {
        $hi = $this->user('Hi');
        $early = $this->user('Early');
        $lateB = $this->user('b');
        $lateA = $this->user('A');
        $this->insertRun($hi, 100, '2030-02-05 00:00:00');
        $this->insertRun($early, 60, '2030-02-01 00:00:00');
        $this->insertRun($lateB, 60, '2030-02-02 00:00:00');
        $this->insertRun($lateA, 60, '2030-02-02 00:00:00');

        $names = array_keys($this->mine(leaderboard_ghosts($this->pdo, 100000)));

        $this->assertSame(
            [$this->prefix . 'Hi', $this->prefix . 'Early', $this->prefix . 'A', $this->prefix . 'b'],
            $names
        );
    }

    public function testGhostsExcludeUnfinishedAndZeroScoreRuns(): void
    {
        $unfinished = $this->user('Open');
        $zero = $this->user('Zero');
        $ok = $this->user('Ok');
        $this->insertRun($unfinished, 80, null);
        $this->insertRun($zero, 0, '2030-03-01 00:00:00');
        $this->insertRun($ok, 5, '2030-03-01 00:00:00');

        $names = array_keys($this->mine(leaderboard_ghosts($this->pdo, 100000)));

        $this->assertSame([$this->prefix . 'Ok'], $names);
    }

    public function testStatementCountIsTheSameForLimitOneAndFifty(): void
    {
        $dsn = (string) getenv('TEST_DB_DSN');
        $user = getenv('TEST_DB_USER');
        $pass = getenv('TEST_DB_PASS');
        $counting = new LeaderboardCountingPdo($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $counting->beginTransaction();
        try {
            // Enough rows that limit=1 and limit=50 return different row counts.
            $ids = [];
            for ($i = 0; $i < 4; $i++) {
                $ids[$i] = $this->user('Q' . $i, $counting);
                $this->explainer($ids[$i], 'published', $counting);
                $this->insertRun($ids[$i], 10 + $i, '2030-04-0' . ($i + 1) . ' 00:00:00', 1, $counting);
            }
            $this->collab($ids[0], $ids[1], 'completed', $counting);

            $measure = static function (callable $fn) use ($counting): int {
                $before = $counting->statements;
                $fn();
                return $counting->statements - $before;
            };

            $cases = [
                'contributors' => static fn (int $limit) => leaderboard_contributors($counting, $limit),
                'ghosts' => static fn (int $limit) => leaderboard_ghosts($counting, $limit),
                'with_me contributors' => static fn (int $limit) => leaderboard_with_me($counting, 'contributors', $limit, $ids[3]),
                'with_me ghosts' => static fn (int $limit) => leaderboard_with_me($counting, 'ghosts', $limit, $ids[3]),
            ];

            foreach ($cases as $label => $call) {
                $one = $measure(static fn () => $call(1));
                $fifty = $measure(static fn () => $call(50));
                $this->assertGreaterThan(0, $one, $label);
                $this->assertSame($one, $fifty, "statement count must not depend on limit ($label)");
            }
        } finally {
            if ($counting->inTransaction()) {
                $counting->rollBack();
            }
        }
    }

    public function testLimitIsBoundAsAnIntegerNotInterpolated(): void
    {
        $this->explainer($this->user('L1'), 'published');
        $this->explainer($this->user('L2'), 'published');

        $this->assertCount(1, leaderboard_contributors($this->pdo, 1));
        $this->assertSame([], leaderboard_contributors($this->pdo, 0));
        $this->assertSame([], leaderboard_contributors($this->pdo, -5));
    }
}
