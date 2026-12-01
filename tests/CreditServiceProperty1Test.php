<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 1: Non-negative wallet invariant
 *
 * **Validates: Requirements 15.1**
 */
final class CreditServiceProperty1Test extends CreditTestCase
{
    use TestTrait;

    /**
     * For any non-negative starting balance and any sequence of credit_apply
     * operations, the balance is >= 0 after every operation (rejected
     * overdrafts leave it unchanged and still >= 0).
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testBalanceNeverNegativeAcrossOperationSequences(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),
                Generators::seq(Generators::choose(-3000, 3000))
            )
            ->then(function (int $start, array $amounts): void {
                $userId = $this->createUser($start);
                $expected = $start;
                foreach ($amounts as $amount) {
                    if ($amount === 0) {
                        continue; // zero is not a valid operation
                    }
                    try {
                        credit_apply($this->pdo, $userId, $amount, 'adjustment');
                        $expected += $amount;
                    } catch (InsufficientCreditsError $e) {
                        $this->assertLessThan(0, $expected + $amount);
                    }
                    $balance = $this->fetchBalance($userId);
                    $this->assertGreaterThanOrEqual(0, $balance);
                    $this->assertSame($expected, $balance);
                }
            });
    }

    /** Validation-only (no MySQL): invalid amounts are rejected with 400 before any DB access. */
    public function testOutOfRangeAmountsRejectedWithoutDatabase(): void
    {
        $pdo = $this->nullPdo();
        $this->limitTo(100)
            ->forAll(Generators::oneOf(
                Generators::choose(1000001, 5000000),
                Generators::choose(-5000000, -1000001),
                Generators::constant(0)
            ))
            ->then(function (int $amount) use ($pdo): void {
                try {
                    credit_apply($pdo, 1, $amount, 'adjustment');
                    $this->fail('Expected ApiError');
                } catch (ApiError $e) {
                    $this->assertSame(400, $e->getHttpStatus());
                }
            });
    }

    protected function setUp(): void
    {
        // The validation-only test must run without MySQL.
        if ($this->name() === 'testOutOfRangeAmountsRejectedWithoutDatabase') {
            return;
        }
        parent::setUp();
    }
}
