<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/validation.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Feature: catalog-and-search, Property 11: LIKE-escaping preserves literal matching
 *
 * The in-memory tests evaluate the escaped pattern with a reference LIKE
 * matcher (backslash escape, % = any run, _ = any one char, case-insensitive).
 * When TEST_DB_DSN / TEST_DB_USER / TEST_DB_PASS are set, the same property is
 * also checked against real MySQL LIKE.
 */
final class ValidationLikeEscapeTest extends TestCase
{
    use TestTrait;

    private const ALPHABET = ['a', 'b', 'A', 'B', 'z', '%', '_', '\\', ' ', '1', 'é', 'É', '-', "'"];

    /** Reference implementation of `haystack LIKE pattern` with the default `\` escape. */
    private static function refLike(string $haystack, string $pattern): bool
    {
        $re = '';
        $chars = preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        for ($i = 0, $n = count($chars); $i < $n; $i++) {
            $c = $chars[$i];
            if ($c === '\\' && $i + 1 < $n) {
                $re .= preg_quote($chars[++$i], '/');
            } elseif ($c === '%') {
                $re .= '.*';
            } elseif ($c === '_') {
                $re .= '.';
            } else {
                $re .= preg_quote($c, '/');
            }
        }
        return preg_match('/\A' . $re . '\z/isu', $haystack) === 1;
    }

    private static function containsCi(string $haystack, string $needle): bool
    {
        return mb_stripos($haystack, $needle, 0, 'UTF-8') !== false;
    }

    private static function genText(int $max = 12): Generator
    {
        return Generator\map(
            fn(array $parts): string => implode('', $parts),
            Generator\seq(Generator\elements(self::ALPHABET))
        );
    }

    private static function pdo(): ?PDO
    {
        $dsn = getenv('TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            return null;
        }
        $pdo = new PDO($dsn, getenv('TEST_DB_USER') ?: '', getenv('TEST_DB_PASS') ?: '', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec('SET NAMES utf8mb4');
        return $pdo;
    }

    /**
     * Escaped pattern wrapped in %...% matches iff haystack contains s literally (case-insensitive).
     * **Validates: Requirements 16.2**
     */
    public function testEscapedPatternMatchesOnlyLiteralSubstring(): void
    {
        $this->limitTo(100)
            ->forAll(self::genText(), self::genText())
            ->then(function (string $s, string $haystack): void {
                $pattern = '%' . like_escape($s) . '%';
                $this->assertSame(
                    self::containsCi($haystack, $s),
                    self::refLike($haystack, $pattern),
                    'needle=' . json_encode($s) . ' haystack=' . json_encode($haystack)
                );
            });
    }

    /**
     * A haystack built around s always matches, so the "if" direction is
     * exercised even when random haystacks rarely contain s.
     * **Validates: Requirements 16.2**
     */
    public function testHaystackContainingNeedleAlwaysMatches(): void
    {
        $this->limitTo(100)
            ->forAll(self::genText(), self::genText(), self::genText())
            ->then(function (string $s, string $pre, string $post): void {
                $this->assertTrue(self::refLike($pre . $s . $post, '%' . like_escape($s) . '%'));
            });
    }

    /**
     * Wildcard characters in s never act as wildcards.
     * **Validates: Requirements 16.2**
     */
    public function testWildcardsDoNotMatchOtherCharacters(): void
    {
        $this->assertFalse(self::refLike('abc', '%' . like_escape('%') . '%'));
        $this->assertFalse(self::refLike('abc', '%' . like_escape('_') . '%'));
        $this->assertFalse(self::refLike('abc', '%' . like_escape('a_c') . '%'));
        $this->assertFalse(self::refLike('a', '%' . like_escape('\\') . '%'));
        $this->assertTrue(self::refLike('50% off', '%' . like_escape('50%') . '%'));
    }

    /**
     * Same property against real MySQL LIKE (skipped without a test database).
     * **Validates: Requirements 16.2**
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testEscapedPatternAgainstMysqlLike(): void
    {
        $pdo = self::pdo();
        if ($pdo === null) {
            $this->fail('TEST_DB_DSN not set; MySQL LIKE comparison must not be skipped silently.');
        }
        $stmt = $pdo->prepare('SELECT ? LIKE ? ESCAPE ' . $pdo->quote('\\'));

        $this->limitTo(100)
            ->forAll(self::genText(), self::genText())
            ->then(function (string $s, string $haystack) use ($stmt): void {
                $stmt->execute([$haystack, '%' . like_escape($s) . '%']);
                $this->assertSame(
                    self::containsCi($haystack, $s),
                    (bool) $stmt->fetchColumn(),
                    'needle=' . json_encode($s) . ' haystack=' . json_encode($haystack)
                );
            });
    }
}
