<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: 04-leaderboard-and-ghost-busters, Property 4: Click-rate ceiling.
 *
 * ghost_validate_result rejects whenever ghosts_busted + misses > 8*t + 8,
 * regardless of score and max_wave.
 *
 * **Validates: Requirements 4.10**
 */
final class GhostClickRateCeilingTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testRejectsWhenClicksExceedCeiling(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generators::choose(0, 3600),
                Generators::choose(1, 500),
                Generators::choose(0, 100),
                Generators::choose(0, 100000),
                Generators::choose(-5, 400)
            )
            ->then(function (int $t, int $excess, int $split, int $score, int $maxWave): void {
                $total = 8 * $t + 8 + $excess;
                // Keep busted inside the human-speed ceiling so only the click-rate rule can fail.
                $busted = min(intdiv($total * $split, 100), 3 * $t + 2);
                $misses = $total - $busted;
                $this->assertFalse(
                    ghost_validate_result($t, $score, $busted, $misses, $maxWave),
                    "t=$t busted=$busted misses=$misses score=$score maxWave=$maxWave"
                );
            });
    }
}
