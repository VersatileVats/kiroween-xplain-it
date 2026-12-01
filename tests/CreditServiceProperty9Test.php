<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 9: Invalid operations are rejected without side effects
 *
 * Runs without a database: a spy PDO records every transaction call and every
 * prepared statement, so "no side effects" means all of those counters stay zero.
 *
 * **Validates: Requirements 15.9**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty9Test extends CreditTestCase
{
    use TestTrait;

    /** Bypass the DB-requiring parent setUp(); this test never connects to MySQL. */
    protected function setUp(): void
    {
    }

    protected function tearDown(): void
    {
    }

    /** PDO spy: counts transaction and statement activity, never touches a database. */
    private function spyPdo(): PDO
    {
        return new class extends PDO {
            public int $begins = 0;
            public int $commits = 0;
            public int $rollbacks = 0;
            public int $prepares = 0;
            public int $execs = 0;

            public function __construct()
            {
            }

            public function beginTransaction(): bool
            {
                $this->begins++;
                return true;
            }

            public function commit(): bool
            {
                $this->commits++;
                return true;
            }

            public function rollBack(): bool
            {
                $this->rollbacks++;
                return true;
            }

            public function inTransaction(): bool
            {
                return false;
            }

            #[\ReturnTypeWillChange]
            public function prepare(string $query, array $options = [])
            {
                $this->prepares++;
                throw new LogicException('prepare() must not be called for invalid operations');
            }

            #[\ReturnTypeWillChange]
            public function exec(string $statement)
            {
                $this->execs++;
                throw new LogicException('exec() must not be called for invalid operations');
            }
        };
    }

    private function assertRejectedWithoutSideEffects(callable $call, PDO $spy): void
    {
        try {
            $call();
            $this->fail('Expected a validation error');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->getHttpStatus());
        }
        $this->assertSame(0, $spy->begins);
        $this->assertSame(0, $spy->commits);
        $this->assertSame(0, $spy->rollbacks);
        $this->assertSame(0, $spy->prepares);
        $this->assertSame(0, $spy->execs);
    }

    public function testOutOfRangeOrZeroAmountRejected(): void
    {
        $badAmounts = Generators::oneOf(
            Generators::constant(0),
            Generators::choose(1000001, PHP_INT_MAX),
            Generators::choose(PHP_INT_MIN, -1000001)
        );
        $this->limitTo(100)
            ->forAll($badAmounts, Generators::choose(1, 100000))
            ->then(function (int $amount, int $userId): void {
                $spy = $this->spyPdo();
                $this->assertRejectedWithoutSideEffects(
                    fn () => credit_apply($spy, $userId, $amount, 'adjustment'),
                    $spy
                );
            });
    }

    public function testUnregisteredEntryTypeRejected(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::suchThat(
                    fn (string $s) => !entry_type_is_registered($s),
                    Generators::string()
                ),
                Generators::choose(-1000000, 1000000),
                Generators::choose(1, 100000)
            )
            ->then(function (string $type, int $amount, int $userId): void {
                if ($amount === 0) {
                    $amount = 1;
                }
                $spy = $this->spyPdo();
                $this->assertRejectedWithoutSideEffects(
                    fn () => credit_apply($spy, $userId, $amount, $type),
                    $spy
                );
            });
    }

    public function testBadIdempotencyKeyRejected(): void
    {
        $badKeys = Generators::oneOf(
            Generators::constant(''),
            Generators::map(
                fn (int $n) => str_repeat('k', $n),
                Generators::choose(101, 400)
            )
        );
        $this->limitTo(100)
            ->forAll($badKeys, Generators::choose(1, 100000), Generators::choose(1, 1000000))
            ->then(function (string $key, int $userId, int $amount): void {
                $spy = $this->spyPdo();
                $this->assertRejectedWithoutSideEffects(
                    fn () => credit_apply($spy, $userId, $amount, 'adjustment', null, null, $key),
                    $spy
                );
            });
    }

    public function testNonIntegerAmountRejectedWithoutSideEffects(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::float(), Generators::choose(1, 100000))
            ->then(function (float $amount, int $userId): void {
                $spy = $this->spyPdo();
                try {
                    credit_apply($spy, $userId, $amount, 'adjustment'); // strict_types: TypeError
                    $this->fail('Expected a TypeError');
                } catch (TypeError $e) {
                    $this->assertTrue(true);
                }
                $this->assertSame(0, $spy->begins);
                $this->assertSame(0, $spy->prepares);
            });
    }
}
