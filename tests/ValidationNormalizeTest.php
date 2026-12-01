<?php
declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/validation.php';

final class ValidationNormalizeTest extends TestCase
{
    use TestTrait;

    /** Fragments mixing ASCII, whitespace variants, controls and multibyte text. */
    private const FRAGMENTS = [
        'a', 'B', 'Z', 'hello', 'World', '0', '9', '-', '%', '_', '\\',
        ' ', '  ', "\t", "\n", "\r\n", "\x0B", "\x0C", "\0",
        "\u{00A0}", "\u{2003}", "\u{3000}", "\u{200B}",
        'É', 'é', 'İ', 'ß', 'ẞ', 'Σ', 'ς', 'Ǆ', 'ǅ', '漢字', '😀', "e\u{0301}",
    ];

    private function stringGenerator(): Generator
    {
        return Generator\map(
            static fn(array $parts): string => implode('', $parts),
            Generator\seq(Generator\elements(self::FRAGMENTS))
        );
    }

    /**
     * Property 10: Query normalization is idempotent.
     *
     * **Validates: Requirements 16.1**
     */
    public function testNormalizeQueryIsIdempotent(): void
    {
        $this->limitTo(100)
            ->forAll($this->stringGenerator())
            ->then(function (string $s): void {
                $once = normalize_query($s);
                $this->assertSame($once, normalize_query($once));
            });
    }

    /**
     * Property 10 over arbitrary Eris strings (valid UTF-8 only).
     *
     * **Validates: Requirements 16.1**
     */
    public function testNormalizeQueryIsIdempotentForArbitraryStrings(): void
    {
        $this->limitTo(100)
            ->forAll(Generator\string())
            ->when(static fn(string $s): bool => mb_check_encoding($s, 'UTF-8'))
            ->then(function (string $s): void {
                $once = normalize_query($s);
                $this->assertSame($once, normalize_query($once));
            });
    }

    public function testNormalizeQueryExamples(): void
    {
        $this->assertSame('hello world', normalize_query("  Hello \t\n  WORLD  "));
        $this->assertSame('', normalize_query("   \n "));
        $this->assertSame('éa', normalize_query('ÉA'));
    }
}
