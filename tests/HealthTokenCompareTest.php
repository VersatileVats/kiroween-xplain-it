<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/health.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class HealthTokenCompareTest extends TestCase
{
    use TestTrait;

    /** @return array{0:string,1:string} */
    private static function derive(string $a, string $kind, int $pos): array
    {
        $len = strlen($a);
        switch ($kind) {
            case 'equal':
                return [$a, $a];
            case 'flip_last':
                return $len === 0 ? [$a, 'x'] : [$a, substr($a, 0, -1) . chr((ord($a[$len - 1]) + 1) & 0xFF)];
            case 'flip_one':
                if ($len === 0) {
                    return [$a, 'x'];
                }
                $i = $pos % $len;
                $b = $a;
                $b[$i] = chr((ord($b[$i]) + 1) & 0xFF);
                return [$a, $b];
            case 'case':
                return [$a, strtoupper($a)];
            case 'prefix':
                return [$a, $len === 0 ? '' : substr($a, 0, $pos % $len)];
            case 'extended':
                return [$a, $a . 'x'];
            case 'trailing_space':
                return [$a, $a . ' '];
            case 'leading_space':
                return [$a, ' ' . $a];
            case 'newline':
                return [$a, $a . "\n"];
            case 'multibyte':
                return [$a . 'é', $a . 'e'];
            case 'empty':
                return [$a, ''];
            default:
                return [$a, $a];
        }
    }

    /**
     * Feature: catalog-and-search, Property 28: Health token comparison is exactly string equality
     * **Validates: Requirements 21.12**
     */
    public function testDerivedPairsMatchStringEquality(): void
    {
        $kinds = ['equal', 'flip_last', 'flip_one', 'case', 'prefix', 'extended',
            'trailing_space', 'leading_space', 'newline', 'multibyte', 'empty'];
        $this->limitTo(100)
            ->forAll(
                Generator\string(),
                Generator\elements($kinds),
                Generator\choose(0, 1000)
            )
            ->then(function (string $a, string $kind, int $pos): void {
                [$x, $y] = self::derive($a, $kind, $pos);
                $this->assertSame($x === $y, health_token_matches($x, $y));
                $this->assertSame($x === $y, health_token_matches($y, $x));
            });
    }

    /**
     * **Validates: Requirements 21.12**
     */
    public function testIndependentStringPairsMatchStringEquality(): void
    {
        $this->limitTo(100)
            ->forAll(Generator\string(), Generator\string())
            ->then(function (string $a, string $b): void {
                $this->assertSame($a === $b, health_token_matches($a, $b));
                $this->assertTrue(health_token_matches($a, $a));
            });
    }

    public function testMultibyteAndEmptyExamples(): void
    {
        $this->assertTrue(health_token_matches('', ''));
        $this->assertFalse(health_token_matches('', 'a'));
        $this->assertFalse(health_token_matches('a', ''));
        $this->assertTrue(health_token_matches('héllo日本', 'héllo日本'));
        $this->assertFalse(health_token_matches('héllo日本', 'héllo日木'));
        $this->assertFalse(health_token_matches('Secret', 'secret'));
        $this->assertFalse(health_token_matches('secret', 'secret '));
    }
}
