<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * PDO that fails on the ledger INSERT, to inject a payout failure after the
 * session row was already updated inside ghost_finish()'s transaction.
 */
final class GhostFailingLedgerPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        if (str_contains($query, 'INSERT INTO xit_credit_ledger')) {
            throw new PDOException('injected ledger failure');
        }
        return parent::prepare($query, $options);
    }
}

/**
 * Unit and DB tests for ghost_start() and ghost_finish().
 *
 * Start tests run inside the base class's rolled-back transaction. Finish tests
 * need ghost_finish() to run its own real transaction, so they commit the
 * fixtures first and purge them in tearDown().
 *
 * **Validates: Requirements 3.6, 3.7, 3.9, 3.10, 4.4, 4.5, 4.11, 5.11, 15.1, 15.2**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class GhostServiceStartFinishDbTest extends CreditTestCase
{
    /** @var list<int> committed users to purge in tearDown */
    private array $purgeUsers = [];

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->purgeUsers as $uid) {
            $this->pdo->prepare('DELETE FROM xit_ghost_sessions WHERE user_id = ?')->execute([$uid]);
            $this->pdo->prepare('DELETE FROM xit_activity_log WHERE user_id = ?')->execute([$uid]);
            $this->pdo->prepare('DELETE FROM xit_credit_ledger WHERE user_id = ?')->execute([$uid]);
            $this->pdo->prepare('DELETE FROM xit_wallets WHERE user_id = ?')->execute([$uid]);
            $this->pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key = ?')->execute(['start:u:' . $uid]);
            $this->pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$uid]);
        }
        $this->purgeUsers = [];
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    /** Create a user and commit it so ghost_finish() can open its own transaction. */
    private function committedUser(): int
    {
        $uid = $this->createUser(0);
        $this->purgeUsers[] = $uid;
        return $uid;
    }

    private function commitFixtures(): void
    {
        $this->pdo->commit();
    }

    private function insertSession(int $userId, int $ageSeconds, bool $ended = false): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, started_at, ended_at)
             VALUES (?, ?, NOW() - INTERVAL ' . $ageSeconds . ' SECOND, ' . ($ended ? 'NOW()' : 'NULL') . ')'
        )->execute([$userId, $token]);
        return $token;
    }

    private function sessionRow(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM xit_ghost_sessions WHERE session_token = ?');
        $stmt->execute([$token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function sessionCount(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_ghost_sessions WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    private function statusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->getHttpStatus();
        }
        $this->fail('Expected ApiError');
    }

    // ---- ghost_start -----------------------------------------------------

    public function testGuestStartWritesNoRow(): void
    {
        $total = (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn();

        $res = ghost_start($this->pdo, null);

        $this->assertTrue($res['guest']);
        $this->assertNull($res['session_token']);
        $this->assertFalse($res['reward_eligible']);
        $this->assertSame(
            $total,
            (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn()
        );
    }

    public function testMemberStartReturnsSixtyFourHexTokenAndStoresOpenRow(): void
    {
        $uid = $this->createUser(0);

        $res = ghost_start($this->pdo, $uid);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $res['session_token']);
        $this->assertTrue($res['reward_eligible']);
        $this->assertSame(0, $res['cooldown_remaining_seconds']);
        $row = $this->sessionRow($res['session_token']);
        $this->assertNotNull($row);
        $this->assertSame($uid, (int) $row['user_id']);
        $this->assertNull($row['ended_at']);
    }

    public function testTokensAreUniquePerStart(): void
    {
        $uid = $this->createUser(0);
        $a = ghost_start($this->pdo, $uid)['session_token'];
        $b = ghost_start($this->pdo, $uid)['session_token'];
        $this->assertNotSame($a, $b);
    }

    public function testStartRateLimitThrows429AfterTwentyStarts(): void
    {
        $uid = $this->createUser(0);
        for ($i = 0; $i < 20; $i++) {
            ghost_start($this->pdo, $uid);
        }
        $before = $this->sessionCount($uid);

        $status = $this->statusOf(fn() => ghost_start($this->pdo, $uid));

        $this->assertSame(429, $status);
        $this->assertSame($before, $this->sessionCount($uid), 'a limited start writes no session');
    }

    public function testStartDeletesOnlyOwnStaleOpenSessions(): void
    {
        $uid = $this->createUser(0);
        $other = $this->createUser(0);
        $stale = $this->insertSession($uid, 7300);
        $fresh = $this->insertSession($uid, 60);
        $oldEnded = $this->insertSession($uid, 7300, true);
        $otherStale = $this->insertSession($other, 7300);

        ghost_start($this->pdo, $uid);

        $this->assertNull($this->sessionRow($stale));
        $this->assertNotNull($this->sessionRow($fresh));
        $this->assertNotNull($this->sessionRow($oldEnded));
        $this->assertNotNull($this->sessionRow($otherStale));
    }

    public function testStartUsesPassedUserIdAndIgnoresClientSuppliedId(): void
    {
        $uid = $this->createUser(0);
        $victim = $this->createUser(0);
        $prevPost = $_POST;
        $prevGet = $_GET;
        $_POST = ['user_id' => $victim];
        $_GET = ['user_id' => $victim];
        try {
            $res = ghost_start($this->pdo, $uid);
        } finally {
            $_POST = $prevPost;
            $_GET = $prevGet;
        }

        $this->assertSame($uid, (int) $this->sessionRow($res['session_token'])['user_id']);
        $this->assertSame(0, $this->sessionCount($victim));
    }

    // ---- ghost_finish ----------------------------------------------------

    public function testFinishWithUnknownTokenIs404(): void
    {
        $uid = $this->committedUser();
        $this->commitFixtures();

        $status = $this->statusOf(
            fn() => ghost_finish($this->pdo, $uid, bin2hex(random_bytes(32)), 0, 0, 0, 1)
        );

        $this->assertSame(404, $status);
    }

    public function testFinishWithAnotherMembersTokenIs404AndLeavesSessionOpen(): void
    {
        $owner = $this->committedUser();
        $intruder = $this->committedUser();
        $token = $this->insertSession($owner, 30);
        $this->commitFixtures();
        $_POST['user_id'] = $owner; // client-supplied id must change nothing
        try {
            $status = $this->statusOf(fn() => ghost_finish($this->pdo, $intruder, $token, 0, 0, 0, 1));
        } finally {
            unset($_POST['user_id']);
        }

        $this->assertSame(404, $status);
        $this->assertNull($this->sessionRow($token)['ended_at']);
    }

    public function testReplayedFinishIs409AndPaysNothingTwice(): void
    {
        $uid = $this->committedUser();
        $token = $this->insertSession($uid, 60);
        $this->commitFixtures();

        $first = ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3);
        $this->assertSame('awarded', $first['reward']['status']);
        $balance = $this->fetchBalance($uid);
        $ledger = $this->ledgerCount($uid);

        $status = $this->statusOf(fn() => ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3));

        $this->assertSame(409, $status);
        $this->assertSame($balance, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertSame(10, $balance);
    }

    public function testFailedValidationIs422AndLeavesSessionOpenForARetry(): void
    {
        $uid = $this->committedUser();
        $token = $this->insertSession($uid, 1);
        $this->commitFixtures();

        // 10 busted ghosts after about one second exceeds the human-speed ceiling (3t + 2).
        $status = $this->statusOf(fn() => ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3));

        $this->assertSame(422, $status);
        $row = $this->sessionRow($token);
        $this->assertNull($row['ended_at']);
        $this->assertSame(0, (int) $row['score']);
        $this->assertSame(0, $this->ledgerCount($uid));

        // The same token still accepts a valid result.
        $res = ghost_finish($this->pdo, $uid, $token, 0, 0, 0, 1);
        $this->assertSame(0, $res['score']);
        $this->assertNotNull($this->sessionRow($token)['ended_at']);
    }

    public function testPayoutFailureRollsBackSessionCloseAndLeavesSessionOpen(): void
    {
        $uid = $this->committedUser();
        $token = $this->insertSession($uid, 60);
        $this->commitFixtures();

        $failing = new GhostFailingLedgerPdo(
            (string) getenv('TEST_DB_DSN'),
            getenv('TEST_DB_USER') === false ? null : (string) getenv('TEST_DB_USER'),
            getenv('TEST_DB_PASS') === false ? null : (string) getenv('TEST_DB_PASS'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );

        $status = $this->statusOf(fn() => ghost_finish($failing, $uid, $token, 100, 10, 0, 3));

        $this->assertSame(500, $status);
        $this->assertFalse($failing->inTransaction());
        $row = $this->sessionRow($token);
        $this->assertNull($row['ended_at'], 'session close rolled back with the payout');
        $this->assertSame(0, (int) $row['score']);
        $this->assertSame(0, (int) $row['credits_awarded']);
        $this->assertSame(0, $this->fetchBalance($uid));
        $this->assertSame(0, $this->ledgerCount($uid));

        // A retry on a healthy connection succeeds and pays once.
        $res = ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3);
        $this->assertSame('awarded', $res['reward']['status']);
        $this->assertSame(10, $this->fetchBalance($uid));
    }

    public function testFinishPaysUsingSessionUserNotClientSuppliedId(): void
    {
        $uid = $this->committedUser();
        $victim = $this->committedUser();
        $token = $this->insertSession($uid, 60);
        $this->commitFixtures();
        $_POST['user_id'] = $victim;
        try {
            ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3);
        } finally {
            unset($_POST['user_id']);
        }

        $this->assertSame(10, $this->fetchBalance($uid));
        $this->assertSame(0, $this->fetchBalance($victim));
    }
}
