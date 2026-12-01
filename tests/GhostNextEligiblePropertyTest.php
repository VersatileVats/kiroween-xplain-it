<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: 04-leaderboard-and-ghost-busters, Property 14: Next-eligible time agrees with the cooldown
 *
 * Unit cases plus a property test for ghost_next_eligible_at() against
 * ghost_reward_cooldown_remaining(). All time is database time.
 *
 * **Validates: Requirements 22.1, 22.3, 22.4, 22.11**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class GhostNextEligiblePropertyTest extends CreditTestCase
{
    use TestTrait;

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

    /** Finished session that ended $ageSeconds ago; $paid sets credits_awarded to 10. */
    private function insertFinished(int $userId, int $ageSeconds, bool $paid): void
    {
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, score, credits_awarded, started_at, ended_at)
             VALUES (?, ?, ?, ?, NOW() - INTERVAL ' . ($ageSeconds + 60) . ' SECOND, NOW() - INTERVAL ' . $ageSeconds . ' SECOND)'
        )->execute([$userId, bin2hex(random_bytes(32)), $paid ? 120 : 20, $paid ? 10 : 0]);
    }

    private function endedUnixOfLatestPaid(int $userId): int
    {
        return (int) $this->pdo->query(
            'SELECT UNIX_TIMESTAMP(MAX(ended_at)) FROM xit_ghost_sessions
              WHERE user_id = ' . $userId . ' AND credits_awarded = 10'
        )->fetchColumn();
    }

    public function testNullWithNoSessionsAndWithOnlyUnpaidSessions(): void
    {
        $uid = $this->createUser(0);
        $this->assertNull(ghost_next_eligible_at($this->pdo, $uid));

        $this->insertFinished($uid, 60, false);
        $this->assertNull(ghost_next_eligible_at($this->pdo, $uid));
        $this->assertSame(0, ghost_reward_cooldown_remaining($this->pdo, $uid));
    }

    public function testValueIsEndedAtPlus86400WhilePending(): void
    {
        $uid = $this->createUser(0);
        $this->insertFinished($uid, 3600, true);
        $this->assertSame(
            $this->endedUnixOfLatestPaid($uid) + 86400,
            ghost_next_eligible_at($this->pdo, $uid)
        );
    }

    public function testLatestPaidSessionDecides(): void
    {
        $uid = $this->createUser(0);
        $this->insertFinished($uid, 200000, true);
        $this->insertFinished($uid, 1000, true);
        $this->insertFinished($uid, 10, false);
        $this->assertSame(
            $this->endedUnixOfLatestPaid($uid) + 86400,
            ghost_next_eligible_at($this->pdo, $uid)
        );
    }

    public function testNullOnceTheCooldownHasPassed(): void
    {
        $uid = $this->createUser(0);
        $this->insertFinished($uid, 86400 + 30, true);
        $this->assertNull(ghost_next_eligible_at($this->pdo, $uid));
        $this->assertSame(0, ghost_reward_cooldown_remaining($this->pdo, $uid));
    }

    /**
     * Boundaries. NOW() is fixed per statement, so a second tick between the INSERT and the
     * read can move a session by 1 s; the 86399 case therefore accepts null only when a tick
     * made it 86400 s old, and the 86400 case is null either way.
     */
    public function testBoundariesAt86399And86400Seconds(): void
    {
        $a = $this->createUser(0);
        $this->insertFinished($a, 86399, true);
        $got = ghost_next_eligible_at($this->pdo, $a);
        $this->assertTrue(
            $got === null || $got === $this->endedUnixOfLatestPaid($a) + 86400,
            '86399 s old: pending (about 1 s left) or just expired by a tick'
        );

        $b = $this->createUser(0);
        $this->insertFinished($b, 86400, true);
        $this->assertNull(ghost_next_eligible_at($this->pdo, $b), '86400 s old: already eligible');
    }

    /**
     * Feature: 04-leaderboard-and-ghost-busters, Property 14: Next-eligible time agrees with the cooldown
     */
    public function testProperty14NextEligibleAgreesWithCooldown(): void
    {
        $this->limitTo(50)
            ->forAll(
                Generators::seq(Generators::tuple(Generators::choose(0, 259200), Generators::bool()))
            )
            ->then(function (array $sessions): void {
                $uid = $this->createUser(0);
                foreach ($sessions as [$age, $paid]) {
                    $this->insertFinished($uid, $age, $paid);
                }

                $remaining = ghost_reward_cooldown_remaining($this->pdo, $uid);
                $dbNow = (int) $this->pdo->query('SELECT UNIX_TIMESTAMP(NOW())')->fetchColumn();
                $next = ghost_next_eligible_at($this->pdo, $uid);

                if ($remaining === 0) {
                    $this->assertNull($next);
                } else {
                    $this->assertNotNull($next);
                    $this->assertEqualsWithDelta($dbNow + $remaining, $next, 1);
                }
            });
    }

    public function testFinishCooldownRewardAndStartCarryNextEligibleTime(): void
    {
        $uid = $this->createUser(0);
        $this->purgeUsers[] = $uid;
        $this->insertFinished($uid, 3600, true);
        $paidEnded = $this->endedUnixOfLatestPaid($uid);

        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, started_at) VALUES (?, ?, NOW() - INTERVAL 60 SECOND)'
        )->execute([$uid, $token]);
        $this->pdo->commit();

        $res = ghost_finish($this->pdo, $uid, $token, 100, 10, 0, 3);
        $this->assertSame('cooldown', $res['reward']['status']);
        $this->assertSame($paidEnded + 86400, $res['reward']['next_eligible_at_unix']);
        $this->assertGreaterThan(0, $res['reward']['cooldown_remaining_seconds']);

        $start = ghost_start($this->pdo, $uid);
        $this->assertFalse($start['reward_eligible']);
        $this->assertSame($paidEnded + 86400, $start['next_eligible_at_unix']);
    }
}
