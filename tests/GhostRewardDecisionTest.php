<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: 04-leaderboard-and-ghost-busters, Property 5: Reward decision function.
 *
 * ghost_reward_decision returns 'awarded' iff score >= 100 AND elapsed >= 5 AND
 * (since-last is null OR >= 86400). Otherwise exactly one of too_short (elapsed < 5),
 * not_reached (elapsed >= 5 AND score < 100) or cooldown (the remaining case).
 *
 * **Validates: Requirements 3.4, 3.5, 5.1, 5.5, 5.6, 5.7, 5.8**
 */
final class GhostRewardDecisionTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    private static function expected(int $score, int $t, ?int $s): string
    {
        $statuses = [];
        if ($score >= 100 && $t >= 5 && ($s === null || $s >= 86400)) {
            $statuses[] = 'awarded';
        }
        if ($t < 5) {
            $statuses[] = 'too_short';
        }
        if ($t >= 5 && $score < 100) {
            $statuses[] = 'not_reached';
        }
        if ($t >= 5 && $score >= 100 && $s !== null && $s < 86400) {
            $statuses[] = 'cooldown';
        }
        // Mutual exclusivity and exhaustiveness: exactly one branch applies.
        self::assertCount(1, $statuses, "score=$score t=$t s=" . var_export($s, true));
        return $statuses[0];
    }

    public function testDecisionMatchesFourWayBranch(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(0, 400),
                Generators::choose(0, 120),
                Generators::oneOf(
                    Generators::constant(null),
                    Generators::choose(0, 200000)
                )
            )
            ->then(function (int $score, int $t, ?int $s): void {
                $this->assertSame(
                    self::expected($score, $t, $s),
                    ghost_reward_decision($score, $t, $s),
                    "score=$score t=$t s=" . var_export($s, true)
                );
            });
    }

    /** Values straddling each threshold, so every edge is exercised on every iteration. */
    public function testBoundaries(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(0, 400),
                Generators::choose(0, 120),
                Generators::choose(0, 200000)
            )
            ->then(function (int $score, int $t, int $s): void {
                $this->assertSame('awarded', ghost_reward_decision(100 + $score, 5 + $t, null));
                $this->assertSame('awarded', ghost_reward_decision(100 + $score, 5 + $t, 86400 + $s));
                $this->assertSame('cooldown', ghost_reward_decision(100 + $score, 5 + $t, 86399 - ($s % 86400)));
                $this->assertSame('not_reached', ghost_reward_decision(99 - ($score % 100), 5 + $t, $s));
                $this->assertSame('too_short', ghost_reward_decision(100 + $score, 4 - ($t % 5), $s));
            });
    }
}
