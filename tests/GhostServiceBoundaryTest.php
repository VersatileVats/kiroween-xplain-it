<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Exact boundary cases for the pure helpers in ghost_service.php.
 *
 * **Validates: Requirements 4.7, 4.10, 5.1, 5.6, 15.1, 21.8, 21.9**
 */
final class GhostServiceBoundaryTest extends TestCase
{
    // Score bound: 5 busted, 2 misses => allowed range 40..50, multiples of 5.
    public function testScoreAtAndAroundBounds(): void
    {
        $this->assertTrue(ghost_validate_result(20, 40, 5, 2, 1));
        $this->assertFalse(ghost_validate_result(20, 35, 5, 2, 1), 'one step below lower bound');
        $this->assertTrue(ghost_validate_result(20, 50, 5, 2, 1));
        $this->assertFalse(ghost_validate_result(20, 55, 5, 2, 1), 'one step above upper bound');
        $this->assertTrue(ghost_validate_result(20, 45, 5, 2, 1));
    }

    public function testScoreOffByOneIsRejected(): void
    {
        $this->assertFalse(ghost_validate_result(20, 39, 5, 2, 1));
        $this->assertFalse(ghost_validate_result(20, 51, 5, 2, 1));
    }

    public function testScoreNotMultipleOfFiveIsRejected(): void
    {
        $this->assertFalse(ghost_validate_result(20, 42, 5, 2, 1));
        $this->assertFalse(ghost_validate_result(20, 46, 5, 2, 1));
        $this->assertTrue(ghost_validate_result(20, 45, 5, 2, 1));
    }

    public function testLowerBoundClampsAtZero(): void
    {
        // 1 bust, 5 misses: raw lower bound is negative, clamped to 0.
        $this->assertTrue(ghost_validate_result(20, 0, 1, 5, 1));
        $this->assertFalse(ghost_validate_result(20, -5, 1, 5, 1));
    }

    // Wave number: floor((elapsed + 2) / 10) + 1.
    public function testMaxWaveAroundWaveTimes(): void
    {
        $this->assertSame(1, ghost_max_wave_for(7));
        $this->assertSame(2, ghost_max_wave_for(8));
        $this->assertSame(2, ghost_max_wave_for(9));
        $this->assertSame(2, ghost_max_wave_for(10));
        $this->assertSame(2, ghost_max_wave_for(17));
        $this->assertSame(3, ghost_max_wave_for(18));
        $this->assertSame(3, ghost_max_wave_for(19));
        $this->assertSame(3, ghost_max_wave_for(20));
    }

    public function testMaxWaveAtWaveTimesIsValidatedAgainstElapsed(): void
    {
        // Wave 2 is reachable at 8 s (with tolerance), wave 3 only from 18 s.
        $this->assertTrue(ghost_validate_result(9, 0, 0, 0, 2));
        $this->assertFalse(ghost_validate_result(9, 0, 0, 0, 3));
        $this->assertTrue(ghost_validate_result(19, 0, 0, 0, 3));
        $this->assertFalse(ghost_validate_result(19, 0, 0, 0, 4));
        $this->assertTrue(ghost_validate_result(20, 0, 0, 0, 3));
        $this->assertFalse(ghost_validate_result(20, 0, 0, 0, 4));
        $this->assertFalse(ghost_validate_result(20, 0, 0, 0, 0), 'wave below 1');
    }

    public function testHumanBustCeilingBoundary(): void
    {
        foreach ([0, 1, 5, 18, 100] as $t) {
            $ceiling = 3 * $t + 2;
            $maxWave = intdiv($t + 2, 10) + 1 + ghost_waves_clearable($ceiling + 1);
            $this->assertSame($ceiling, ghost_human_bust_ceiling($t));
            $this->assertTrue(ghost_validate_result($t, $ceiling * 10, $ceiling, 0, 1), "t=$t at ceiling");
            $this->assertFalse(ghost_validate_result($t, ($ceiling + 1) * 10, $ceiling + 1, 0, $maxWave), "t=$t above ceiling");
        }
        $this->assertTrue(ghost_validate_result(0, 20, 2, 0, 1));
        $this->assertFalse(ghost_validate_result(0, 30, 3, 0, 2));
    }

    public function testNoTotalCapOf25(): void
    {
        // 26 and 300 ghosts are valid when the ceiling, wave and click rate allow them.
        $this->assertTrue(ghost_validate_result(300, 260, 26, 0, 6));
        $this->assertTrue(ghost_validate_result(300, 3000, 300, 0, ghost_max_wave_for(300) + ghost_waves_clearable(300)));
    }

    public function testWavesClearableSteps(): void
    {
        foreach ([[1, 0], [2, 1], [4, 1], [5, 2], [8, 2], [9, 3]] as [$busted, $w]) {
            $this->assertSame($w, ghost_waves_clearable($busted), "busted=$busted");
        }
    }

    public function testMaxWaveBoundariesAtClearableSteps(): void
    {
        // t = 2: timer term is still 1 and the human ceiling is 8, so busted 1..8 pass it.
        // Allowed max_wave = 1 + W(busted).
        foreach ([[1, 0], [2, 1], [4, 1], [5, 2], [8, 2]] as [$busted, $w]) {
            $score = $busted * 10;
            $this->assertTrue(ghost_validate_result(2, $score, $busted, 0, 1 + $w), "busted=$busted wave=" . (1 + $w));
            $this->assertFalse(ghost_validate_result(2, $score, $busted, 0, 2 + $w), "busted=$busted wave=" . (2 + $w));
        }
        // busted 9 needs t >= 3 for the human ceiling (3t + 2 >= 9).
        $this->assertTrue(ghost_validate_result(3, 90, 9, 0, 1 + 3));
        $this->assertFalse(ghost_validate_result(3, 90, 9, 0, 1 + 4));
    }
    public function testActionRateCeilingBoundary(): void
    {
        // Elapsed 20 allows busted + misses <= 8 * 20 + 8 = 168.
        $this->assertTrue(ghost_validate_result(20, 90, 9, 159, 3));
        $this->assertFalse(ghost_validate_result(20, 90, 9, 160, 3));
    }

    // Reward cooldown: 86400 seconds.
    public function testCooldownBoundary(): void
    {
        $this->assertSame('cooldown', ghost_reward_decision(100, 10, 86399));
        $this->assertSame('awarded', ghost_reward_decision(100, 10, 86400));
        $this->assertSame('awarded', ghost_reward_decision(100, 10, null));
    }

    // Reward minimum elapsed: 5 seconds.
    public function testElapsedBoundary(): void
    {
        $this->assertSame('too_short', ghost_reward_decision(100, 4, null));
        $this->assertSame('awarded', ghost_reward_decision(100, 5, null));
    }

    public function testRewardScoreBoundary(): void
    {
        $this->assertSame('not_reached', ghost_reward_decision(95, 10, null));
        $this->assertSame('awarded', ghost_reward_decision(100, 10, null));
    }
}
