<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 7: Apply/reverse round trip
 *
 * **Validates: Requirements 15.7**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty7Test extends CreditTestCase
{
    use TestTrait;

    /**
     * Applying +n then -n (distinct idempotency keys) restores the original
     * balance and appends exactly two ledger rows.
     */
    public function testApplyThenReverseRestoresBalance(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),
                Generators::choose(1, 5000)
            )
            ->then(function (int $start, int $n): void {
                $userId = $this->createUser($start);
                $before = $this->ledgerCount($userId);
                $suffix = bin2hex(random_bytes(6));

                credit_apply($this->pdo, $userId, $n, 'adjustment', null, null, "p7-a-$suffix");
                credit_apply($this->pdo, $userId, -$n, 'adjustment', null, null, "p7-b-$suffix");

                $this->assertSame($start, $this->fetchBalance($userId));
                $this->assertSame($before + 2, $this->ledgerCount($userId));
            });
    }
}
