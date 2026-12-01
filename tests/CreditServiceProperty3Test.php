<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 3: Rejection atomicity
 *
 * **Validates: Requirements 15.3**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty3Test extends CreditTestCase
{
    use TestTrait;

    /**
     * For any balance B and any debit larger than B, credit_apply throws
     * InsufficientCreditsError and leaves the balance and ledger row count unchanged.
     */
    public function testRejectedDebitLeavesBalanceAndLedgerUnchanged(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),
                Generators::choose(1, 5000)
            )
            ->then(function (int $balance, int $excess): void {
                $userId = $this->createUser($balance);
                $ledgerBefore = $this->ledgerCount($userId);
                $debit = -($balance + $excess);

                try {
                    credit_apply($this->pdo, $userId, $debit, 'adjustment');
                    $this->fail('Expected InsufficientCreditsError');
                } catch (InsufficientCreditsError $e) {
                    $this->assertSame(409, $e->getHttpStatus());
                }

                $this->assertSame($balance, $this->fetchBalance($userId));
                $this->assertSame($ledgerBefore, $this->ledgerCount($userId));
            });
    }
}
