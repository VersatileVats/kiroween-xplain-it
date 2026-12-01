<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 2: Human-speed ceiling
 *
 * ghost_human_bust_ceiling(t) = 3t + 2, and ghost_validate_result() rejects a result
 * exactly when busted > 3t + 2 (no fixed total cap), with every other rule satisfied.
 *
 * **Validates: Requirements 21.8, 21.9**
 */
final class GhostHumanSpeedCeilingTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testCeilingEqualsThreeTPlusTwo(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generators::choose(0, 3600))
            ->then(function (int $t): void {
                $this->assertSame(3 * $t + 2, ghost_human_bust_ceiling($t));
            });
    }

    public function testBustedAcceptedIffWithinCeiling(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(0, 3600),
                Generators::choose(-3, 6)
            )
            ->then(function (int $t, int $offset): void {
                $ceiling = 3 * $t + 2;
                $busted = max(0, $ceiling + $offset);
                // Perfect run, no misses; max_wave at its own maximum so only the busted rule can fail.
                $maxWave = intdiv($t + 2, 10) + 1 + ghost_waves_clearable($busted);
                // Click rate: busted <= 8t + 8 holds for every busted <= 3t + 2 and, for
                // busted above the ceiling, the rejection must come from the busted rule alone.
                $accepted = ghost_validate_result($t, $busted * 10, $busted, 0, $maxWave);
                $this->assertSame($busted <= $ceiling, $accepted, "t=$t busted=$busted");
            });
    }

    public function testBustedAbove25IsAcceptedWhenCeilingAllows(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(10, 3600),
                Generators::choose(26, 3000)
            )
            ->then(function (int $t, int $busted): void {
                $busted = min($busted, 3 * $t + 2);
                $maxWave = intdiv($t + 2, 10) + 1 + ghost_waves_clearable($busted);
                $this->assertTrue(ghost_validate_result($t, $busted * 10, $busted, 0, $maxWave), "t=$t busted=$busted");
            });
    }
}
