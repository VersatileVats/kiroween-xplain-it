<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/validation.php';

/**
 * Feature: 01-catalog-and-search, Property 12: Limit/offset validators accept
 * exactly the documented ranges.
 *
 * **Validates: Requirements 16.3**
 *
 * Documented ranges: ledger limit 1-100 (default 20), explainers limit 1-50
 * (default 20), offset integer >= 0 for both.
 */
final class ValidationLimitOffsetTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    /** Endpoint max limits; the default limit is 20 for both. */
    private const ENDPOINT_MAX = [100, 50];
    private const DEFAULT_LIMIT = 20;

    private function rejects(mixed $limit, mixed $offset, int $max): bool
    {
        try {
            validate_limit_offset($limit, $offset, $max, self::DEFAULT_LIMIT);
            return false;
        } catch (ApiError $e) {
            return true;
        }
    }

    /** Integer values around and far outside the documented ranges. */
    private function intGen(): mixed
    {
        return Generator\oneOf(
            Generator\choose(-5, 160),
            Generator\int(),
            Generator\elements([0, 1, 49, 50, 51, 99, 100, 101, -1, PHP_INT_MAX, PHP_INT_MIN])
        );
    }

    /** Values that are not integers: floats, booleans, arrays, non-integer strings. */
    private function nonIntGen(): mixed
    {
        return Generator\oneOf(
            Generator\float(),
            Generator\bool(),
            Generator\map(fn($n) => [$n], Generator\int()),
            Generator\elements(['', ' ', '1.5', '1e2', '+5', ' 5', '5 ', '05', '0x10', 'abc', '-', '--1', '٣', '1.0', 1.0, 20.0, 0.0, 1.5]),
            Generator\suchThat(
                fn($s) => preg_match('/\A-?[0-9]+\z/', $s) !== 1,
                Generator\string()
            )
        );
    }

    public function testLimitAcceptedIffIntegerInRange(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll($this->intGen(), Generator\elements(self::ENDPOINT_MAX), Generator\elements(['int', 'string']))
            ->then(function (int $n, int $max, string $form): void {
                $value = $form === 'int' ? $n : (string) $n;
                $inRange = $n >= 1 && $n <= $max;
                if ($inRange) {
                    $this->assertSame([$n, 0], validate_limit_offset($value, null, $max, self::DEFAULT_LIMIT));
                } else {
                    $this->assertTrue($this->rejects($value, null, $max), "limit {$n} must be rejected for max {$max}");
                }
            });
    }

    public function testOffsetAcceptedIffNonNegativeInteger(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll($this->intGen(), Generator\elements(self::ENDPOINT_MAX), Generator\elements(['int', 'string']))
            ->then(function (int $n, int $max, string $form): void {
                // Digit strings beyond 18 digits are rejected by design (documented
                // out-of-range guard in validation_strict_int), so use the int form there.
                $value = ($form === 'int' || abs($n) >= 10 ** 17) ? $n : (string) $n;
                if ($n >= 0) {
                    $this->assertSame([self::DEFAULT_LIMIT, $n], validate_limit_offset(null, $value, $max, self::DEFAULT_LIMIT));
                } else {
                    $this->assertTrue($this->rejects(null, $value, $max), "offset {$n} must be rejected");
                }
            });
    }

    public function testNonIntegerLimitAlwaysRejected(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll($this->nonIntGen(), Generator\elements(self::ENDPOINT_MAX))
            ->then(function (mixed $value, int $max): void {
                $this->assertTrue($this->rejects($value, null, $max), 'non-integer limit must be rejected');
            });
    }

    public function testNonIntegerOffsetAlwaysRejected(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll($this->nonIntGen(), Generator\elements(self::ENDPOINT_MAX))
            ->then(function (mixed $value, int $max): void {
                $this->assertTrue($this->rejects(null, $value, $max), 'non-integer offset must be rejected');
            });
    }

    public function testNullFallsBackToDefaults(): void
    {
        foreach (self::ENDPOINT_MAX as $max) {
            $this->assertSame([20, 0], validate_limit_offset(null, null, $max, self::DEFAULT_LIMIT));
        }
    }
}
