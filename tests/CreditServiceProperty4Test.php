<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 4: Idempotent replay
 *
 * **Validates: Requirements 15.4**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty4Test extends CreditTestCase
{
    use TestTrait;

    /**
     * Repeating credit_apply with the same user and idempotency key returns
     * the same entry and changes neither the balance nor the ledger row count.
     */
    public function testReplayReturnsSameEntryWithoutSideEffects(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(1000, 5000),
                Generators::choose(-1000, 1000),
                Generators::choose(1, 5),
                Generators::suchThat(
                    static fn (string $s): bool => $s !== '' && strlen($s) <= 100,
                    Generators::string()
                )
            )
            ->then(function (int $start, int $amount, int $replays, string $key): void {
                if ($amount === 0) {
                    return; // zero is not a valid amount
                }
                $userId = $this->createUser($start);

                $first = credit_apply($this->pdo, $userId, $amount, 'adjustment', null, null, $key);
                $balanceAfterFirst = $this->fetchBalance($userId);
                $rowsAfterFirst = $this->ledgerCount($userId);
                $this->assertSame($start + $amount, $balanceAfterFirst);
                $this->assertSame(1, $rowsAfterFirst);

                for ($i = 0; $i < $replays; $i++) {
                    // Replay may even carry a different amount; the original entry wins.
                    $again = credit_apply($this->pdo, $userId, $amount, 'adjustment', null, null, $key);
                    $this->assertEquals($first, $again);
                    $this->assertSame($first->id, $again->id);
                    $this->assertSame($balanceAfterFirst, $this->fetchBalance($userId));
                    $this->assertSame($rowsAfterFirst, $this->ledgerCount($userId));
                }
            });
    }
}
