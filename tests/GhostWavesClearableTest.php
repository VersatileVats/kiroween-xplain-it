<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 13: Waves clearable by busts
 *
 * w = ghost_waves_clearable(b) satisfies w(w+3)/2 <= b < (w+1)(w+4)/2 and is non-decreasing.
 *
 * **Validates: Requirements 21.9**
 */
final class GhostWavesClearableTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testBracketsBusted(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generators::choose(0, 100000))
            ->then(function (int $b): void {
                $w = ghost_waves_clearable($b);
                $this->assertLessThanOrEqual($b, intdiv($w * ($w + 3), 2));
                $this->assertGreaterThan($b, intdiv(($w + 1) * ($w + 4), 2));
            });
    }

    public function testNonDecreasing(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generators::choose(0, 100000), Generators::choose(0, 1000))
            ->then(function (int $b, int $extra): void {
                $this->assertGreaterThanOrEqual(ghost_waves_clearable($b), ghost_waves_clearable($b + $extra));
            });
    }

    public function testExamples(): void
    {
        $this->assertSame(0, ghost_waves_clearable(0));
        $this->assertSame(0, ghost_waves_clearable(1));
        $this->assertSame(1, ghost_waves_clearable(2));
        $this->assertSame(1, ghost_waves_clearable(4));
        $this->assertSame(2, ghost_waves_clearable(5));
        $this->assertSame(2, ghost_waves_clearable(8));
        $this->assertSame(3, ghost_waves_clearable(9));
    }
}
