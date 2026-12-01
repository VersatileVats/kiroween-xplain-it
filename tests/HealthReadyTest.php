<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/health.php';

/**
 * Feature: 01-catalog-and-search, Property 23: Health readiness is the
 * logical AND of its four checks.
 *
 * **Validates: Requirements 21.2**
 */
final class HealthReadyTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testReadyEqualsAndOfFourChecksForRandomCombinations(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\bool(),
                Generator\bool(),
                Generator\bool(),
                Generator\bool()
            )
            ->then(function (bool $php, bool $ext, bool $db, bool $uploads): void {
                $this->assertSame(
                    $php && $ext && $db && $uploads,
                    health_compute_ready($php, $ext, $db, $uploads)
                );
            });
    }

    public function testAllSixteenCombinations(): void
    {
        $seen = 0;
        for ($mask = 0; $mask < 16; $mask++) {
            $a = (bool) ($mask & 1);
            $b = (bool) ($mask & 2);
            $c = (bool) ($mask & 4);
            $d = (bool) ($mask & 8);
            $expected = $mask === 15;
            $this->assertSame($expected, health_compute_ready($a, $b, $c, $d), "mask {$mask}");
            $seen++;
        }
        $this->assertSame(16, $seen);
    }
}
