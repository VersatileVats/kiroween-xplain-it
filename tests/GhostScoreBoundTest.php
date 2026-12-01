<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 1: Score bound acceptance
 *
 * The score rule of ghost_validate_result() accepts a score if and only if it is a
 * multiple of 5 and max(0, busted*10 - misses*5) <= score <= busted*10.
 * Elapsed time, wave and busted/miss counts are chosen so every other rule passes.
 *
 * **Validates: Requirements 4.7, 10.1, 10.2**
 */
final class GhostScoreBoundTest extends TestCase
{
    use TestTrait;

    public function testScoreAcceptedIffMultipleOfFiveAndWithinBounds(): void
    {
        $this->limitTo(100)->forAll(
            Generators::choose(0, 60),                // ghosts busted (well inside 3t + 2 at elapsed 300)
            Generators::choose(0, 60),                // misses
            Generators::choose(0, 2),                 // score mode
            Generators::choose(0, 300)                // raw score seed
        )->then(function (int $busted, int $misses, int $mode, int $seed): void {
            $elapsed = 300;  // bust ceiling 902, action limit 2408, max wave 31 (+ clearable)
            $upper = $busted * 10;
            $lower = max(0, $upper - $misses * 5);

            if ($mode === 0) {
                $score = $seed;                                   // any integer
            } elseif ($mode === 1) {
                // multiple of 5 starting at the lower bound, may overshoot the upper bound
                $score = $lower + 5 * ($seed % (intdiv($upper - $lower, 5) + 3));
            } else {
                $score = 5 * intdiv($seed, 5);                    // multiple of 5 anywhere
            }

            $expected = $score % 5 === 0 && $score >= $lower && $score <= $upper;
            $this->assertSame(
                $expected,
                ghost_validate_result($elapsed, $score, $busted, $misses, 1),
                "busted=$busted misses=$misses score=$score lower=$lower upper=$upper"
            );
        });
    }
}
