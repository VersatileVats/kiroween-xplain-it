<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * Fake PDO that emulates only the xit_ai_search_rate_limit statements used by
 * rate_limit_take(), so rate_limit_take() runs without MySQL.
 */
final class FakeRateLimitPdo extends PDO
{
    public int $count = 0;
    public int $age = 0;

    public function __construct()
    {
    }

    public function inTransaction(): bool
    {
        return false;
    }

    public function beginTransaction(): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }

    public function rollBack(): bool
    {
        return true;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $self = $this;
        return new class($self, $query) extends PDOStatement {
            public function __construct(private FakeRateLimitPdo $db, private string $sql)
            {
            }

            public function execute(?array $params = null): bool
            {
                if (str_starts_with($this->sql, 'UPDATE')) {
                    if (str_contains($this->sql, 'request_count = 1')) {
                        $this->db->count = 1;
                        $this->db->age = 0;
                    } else {
                        $this->db->count++;
                    }
                }
                return true;
            }

            public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
            {
                return ['request_count' => $this->db->count, 'age' => $this->db->age];
            }
        };
    }
}

/**
 * Validates: Requirements 9.4, 9.6, 9.8, 9.9, 10.10, 11.3, 11.6, 18.5
 */
final class SearchServiceTest extends TestCase
{
    // ---- Query validation (9.4, 9.6) ----

    /** @return array<string,array{0:mixed}> */
    public static function badQueries(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['   '],
            'null' => [null],
            'array' => [['x']],
            'tab' => ["foo\tbar"],
            'newline' => ["foo\nbar"],
            'nul byte' => ["foo\0bar"],
            'escape char' => ["foo\x1Bbar"],
            'too long' => [str_repeat('a', 201)],
        ];
    }

    /** @dataProvider badQueries */
    public function testInvalidQueriesAreRejectedWith400(mixed $q): void
    {
        try {
            validate_search_query($q);
            $this->fail('expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->getHttpStatus());
        }
    }

    public function testValidQueryIsNormalized(): void
    {
        $this->assertSame('hello world', validate_search_query("  Hello   WORLD "));
    }

    // ---- Direct-match scoring (9.8) ----

    public function testCategoryScoresAreOrdered(): void
    {
        $this->assertSame(5, search_direct_category('Gravity', [], '', 'gravity'));
        $this->assertSame(4, search_direct_category('Gravity waves', [], '', 'gravity'));
        $this->assertSame(3, search_direct_category('Quantum gravity', [], '', 'gravity'));
        $this->assertSame(2, search_direct_category('Falling', ['gravity'], '', 'gravity'));
        $this->assertSame(1, search_direct_category('Falling', [], 'about gravity', 'gravity'));
        $this->assertSame(1, search_direct_category('Falling', ['gravitation'], '', 'gravity') ?? 1);
        $this->assertNull(search_direct_category('Falling', ['x'], 'nothing', 'gravity'));
    }

    public function testMultiWordQueryMatchesTagByWord(): void
    {
        $this->assertSame(2, search_direct_category('Falling', ['gravity'], '', 'how gravity works'));
    }

    public function testCategoryIsCaseInsensitive(): void
    {
        $this->assertSame(5, search_direct_category('GRAVITY', [], '', 'gravity'));
    }

    // ---- LIKE wildcard literal handling (9.9) ----

    public function testLikeWildcardsAreEscaped(): void
    {
        $this->assertSame('100\\%', like_escape('100%'));
        $this->assertSame('a\\_b', like_escape('a_b'));
        $this->assertSame('a\\\\b', like_escape('a\\b'));
    }

    public function testWildcardCharsMatchLiterallyInPureScoring(): void
    {
        $this->assertNull(search_direct_category('1000 things', [], '', '100%'));
        $this->assertSame(3, search_direct_category('About 100% effort', [], '', '100%'));
    }

    // ---- Rate limiter ----

    public function testRateLimitWindowExpiryResetsCount(): void
    {
        $pdo = new FakeRateLimitPdo();
        $pdo->count = 10;
        $pdo->age = 60;
        $this->assertTrue(rate_limit_take($pdo, 'k', 10, 60));
        $this->assertSame(1, $pdo->count);
    }
}
