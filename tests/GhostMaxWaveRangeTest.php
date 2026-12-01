<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 3: Max-wave range acceptance.
 *
 * ghost_validate_result accepts max_wave iff
 * 1 <= max_wave <= floor((t + 2) / 10) + 1 + ghost_waves_clearable(busted),
 * isolated with otherwise valid inputs (busted within 3t + 2, no misses, perfect score).
 *
 * **Validates: Requirements 21.9, 21.10**
 */
final class GhostMaxWaveRangeTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testMaxWaveAcceptedIffWithinRange(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(0, 3600),
                Generators::choose(0, 100000),
                Generators::choose(-5, 400)
            )
            ->then(function (int $t, int $seed, int $maxWave): void {
                $busted = $seed % (3 * $t + 3);   // 0 .. 3t + 2
                $bound = intdiv($t + 2, 10) + 1 + ghost_waves_clearable($busted);
                $expected = $maxWave >= 1 && $maxWave <= $bound;
                $this->assertSame(
                    $expected,
                    ghost_validate_result($t, $busted * 10, $busted, 0, $maxWave),
                    "t=$t busted=$busted maxWave=$maxWave bound=$bound"
                );
            });
    }

    /** Values straddling the bound, so both edges are exercised on every iteration. */
    public function testEdgesAroundBound(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generators::choose(0, 3600), Generators::choose(0, 100000))
            ->then(function (int $t, int $seed): void {
                $busted = $seed % (3 * $t + 3);
                $bound = intdiv($t + 2, 10) + 1 + ghost_waves_clearable($busted);
                $score = $busted * 10;
                $this->assertTrue(ghost_validate_result($t, $score, $busted, 0, 1));
                $this->assertTrue(ghost_validate_result($t, $score, $busted, 0, $bound));
                $this->assertFalse(ghost_validate_result($t, $score, $busted, 0, $bound + 1));
                $this->assertFalse(ghost_validate_result($t, $score, $busted, 0, 0));
            });
    }
}
