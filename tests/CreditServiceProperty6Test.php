<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 6: Running-balance consistency
 *
 * **Validates: Requirements 15.6**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty6Test extends CreditTestCase
{
    use TestTrait;

    /**
     * For any starting balance and any sequence of credit_apply operations,
     * each ledger row's resulting_balance equals the prior balance plus its
     * amount, when rows are read in id order.
     */
    public function testResultingBalanceEqualsPriorBalancePlusAmount(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),
                Generators::seq(Generators::choose(-3000, 3000))
            )
            ->then(function (int $start, array $amounts): void {
                $userId = $this->createUser($start);
                foreach ($amounts as $amount) {
                    if ($amount === 0) {
                        continue;
                    }
                    try {
                        credit_apply($this->pdo, $userId, $amount, 'adjustment');
                    } catch (InsufficientCreditsError $e) {
                        // Rejected overdraft writes no ledger row.
                    }
                }

                $stmt = $this->pdo->prepare(
                    'SELECT amount, resulting_balance FROM xit_credit_ledger WHERE user_id = ? ORDER BY id ASC'
                );
                $stmt->execute([$userId]);
                $prior = $start;
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $this->assertSame($prior + (int) $row['amount'], (int) $row['resulting_balance']);
                    $prior = (int) $row['resulting_balance'];
                }
                $this->assertSame($prior, $this->fetchBalance($userId));
            });
    }
}
