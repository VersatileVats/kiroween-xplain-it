<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: 01-catalog-and-search, Property 2: Ledger-sum invariant
 *
 * **Validates: Requirements 15.2**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty2Test extends CreditTestCase
{
    use TestTrait;

    /**
     * For any sequence of credit_apply calls (including calls rejected for
     * insufficient credits, invalid amount, or unregistered entry type) on a
     * wallet that starts empty, the wallet balance equals the sum of the
     * amounts of that user's ledger rows, after every call.
     */
    public function testWalletBalanceEqualsLedgerSum(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::seq(Generators::tuple(
                    Generators::oneOf(
                        Generators::choose(-3000, 3000),
                        Generators::choose(-1500000, 1500000)
                    ),
                    Generators::elements(['adjustment', 'seed_grant', 'not_registered_type'])
                ))
            )
            ->then(function (array $ops): void {
                $userId = $this->createUser(0);
                foreach ($ops as [$amount, $type]) {
                    try {
                        credit_apply($this->pdo, $userId, $amount, $type);
                    } catch (ApiError $e) {
                        // Rejected (400 invalid / 409 insufficient): must leave no trace.
                    }
                    $stmt = $this->pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger WHERE user_id = ?');
                    $stmt->execute([$userId]);
                    $sum = (int) $stmt->fetchColumn();
                    $this->assertSame($sum, $this->fetchBalance($userId));

                    $rec = credit_reconcile($this->pdo, $userId);
                    $this->assertSame($rec['balance'], $rec['ledger_sum']);
                }
            });
    }
}
