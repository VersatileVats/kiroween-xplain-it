<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/validation.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class ValidationLensTest extends TestCase
{
    use TestTrait;

    private const VALID = ['visual_analogy', 'eli12', 'technical_deep_dive'];

    private static function accepts(mixed $value): bool
    {
        try {
            return validate_lens($value) === $value;
        } catch (ApiError $e) {
            self::assertSame(400, $e->getHttpStatus());
            return false;
        }
    }

    /**
     * Feature: catalog-and-search, Property 18: Lens validator accepts exactly the three defined values
     * **Validates: Requirements 16.10**
     */
    public function testArbitraryStringsAcceptedOnlyIfExactLens(): void
    {
        $this->limitTo(100)
            ->forAll(Generator\string())
            ->then(function (string $s): void {
                $this->assertSame(in_array($s, self::VALID, true), self::accepts($s));
            });
    }

    /**
     * Near-miss variants (casing, padding, truncation) of valid lenses are rejected.
     * **Validates: Requirements 16.10**
     */
    public function testNearMissVariantsRejected(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generator\elements(self::VALID),
                Generator\elements(['upper', 'ucfirst', 'lpad', 'rpad', 'nl', 'truncate', 'dash'])
            )
            ->then(function (string $lens, string $mutation): void {
                $variant = match ($mutation) {
                    'upper' => strtoupper($lens),
                    'ucfirst' => ucfirst($lens),
                    'lpad' => ' ' . $lens,
                    'rpad' => $lens . ' ',
                    'nl' => $lens . "\n",
                    'truncate' => substr($lens, 0, -1),
                    'dash' => str_replace('_', '-', $lens) . 'x',
                };
                $this->assertNotSame($lens, $variant);
                $this->assertFalse(self::accepts($variant));
            });
    }

    public function testExactValuesAccepted(): void
    {
        foreach (self::VALID as $lens) {
            $this->assertSame($lens, validate_lens($lens));
        }
    }

    public function testNonStringsRejected(): void
    {
        foreach ([null, 0, 1, 1.5, true, false, [], ['eli12']] as $v) {
            $this->assertFalse(self::accepts($v));
        }
    }

    /** @return array<string, array{0:mixed,1:mixed,2:bool}> */
    public static function limitOffsetBoundaries(): array
    {
        return [
            'limit 0 rejected' => [0, 0, false],
            'limit 1 accepted' => [1, 0, true],
            'limit 100 accepted' => [100, 0, true],
            'limit 101 rejected' => [101, 0, false],
            'limit 1.5 rejected' => [1.5, 0, false],
            'limit "20" accepted' => ['20', 0, true],
            'limit null defaults' => [null, 0, true],
            'offset 0 accepted' => [20, 0, true],
            'offset 1 accepted' => [20, 1, true],
            'offset -1 rejected' => [20, -1, false],
            'offset 1.5 rejected' => [20, 1.5, false],
            'offset "20" accepted' => [20, '20', true],
            'offset null defaults' => [20, null, true],
        ];
    }

    /**
     * @dataProvider limitOffsetBoundaries
     */
    public function testLimitOffsetBoundaries(mixed $limit, mixed $offset, bool $ok): void
    {
        if (!$ok) {
            $this->expectException(ApiError::class);
        }
        $result = validate_limit_offset($limit, $offset, 100, 20);
        $this->assertCount(2, $result);
        $this->assertGreaterThanOrEqual(1, $result[0]);
        $this->assertGreaterThanOrEqual(0, $result[1]);
    }

    public function testLimitNullUsesDefaultAndOffsetNullUsesZero(): void
    {
        $this->assertSame([20, 0], validate_limit_offset(null, null, 100, 20));
        $this->assertSame([20, 20], validate_limit_offset('20', '20', 100, 20));
    }
}
