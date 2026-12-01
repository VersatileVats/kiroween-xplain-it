<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 6: Reward payout idempotency
 *
 * **Validates: Requirements 2.3, 2.4, 5.4**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class GhostRewardIdempotencyPropertyTest extends CreditTestCase
{
    use TestTrait;

    /**
     * For any qualifying run and any number of repeated ghost_pay_reward() calls for the
     * same session id, exactly one quest_reward ledger row (reference id = session id),
     * one +10 wallet credit and one quest_reward activity row exist.
     */
    public function testRepeatedPayoutForSameSessionPaysOnce(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),                 // starting balance
                Generators::choose(GHOST_REWARD_MIN_SCORE, 400), // qualifying score
                Generators::choose(GHOST_REWARD_MIN_ELAPSED, 600), // qualifying elapsed seconds
                Generators::choose(2, 6)                     // number of repeated calls
            )
            ->then(function (int $balance, int $score, int $elapsed, int $calls): void {
                $userId = $this->createUser($balance);
                $sessionId = $this->createClosedSession($userId, $score);

                $statuses = [];
                for ($i = 0; $i < $calls; $i++) {
                    $result = ghost_pay_reward($this->pdo, $userId, $sessionId, $score, $elapsed);
                    $statuses[] = $result['status'];
                }

                $this->assertSame('awarded', $statuses[0]);

                $ledger = $this->pdo->prepare(
                    "SELECT amount, reference_type, reference_id FROM xit_credit_ledger
                      WHERE user_id = ? AND entry_type = 'quest_reward'"
                );
                $ledger->execute([$userId]);
                $rows = $ledger->fetchAll(PDO::FETCH_ASSOC);
                $this->assertCount(1, $rows);
                $this->assertSame(GHOST_REWARD_CREDITS, (int) $rows[0]['amount']);
                $this->assertSame($sessionId, (int) $rows[0]['reference_id']);

                $this->assertSame($balance + GHOST_REWARD_CREDITS, $this->fetchBalance($userId));

                $act = $this->pdo->prepare(
                    "SELECT COUNT(*) FROM xit_activity_log WHERE user_id = ? AND event_type = 'quest_reward'"
                );
                $act->execute([$userId]);
                $this->assertSame(1, (int) $act->fetchColumn());
            });
    }

    /** Insert a finished session (ended_at set), as ghost_finish() does before paying. */
    private function createClosedSession(int $userId, int $score): int
    {
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, score, ended_at)
             VALUES (?, ?, ?, NOW())'
        )->execute([$userId, bin2hex(random_bytes(32)), $score]);
        return (int) $this->pdo->lastInsertId();
    }
}
