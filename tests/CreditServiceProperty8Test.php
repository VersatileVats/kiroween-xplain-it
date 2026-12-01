<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Feature: catalog-and-search, Property 8: Commutativity of credit-only operations
 *
 * **Validates: Requirements 15.8**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceProperty8Test extends CreditTestCase
{
    use TestTrait;

    /**
     * Applying the same positive amounts in original order to one wallet and in a
     * permuted order to another wallet (same start) yields identical final balances.
     */
    public function testPermutedCreditsYieldSameBalance(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 5000),
                Generators::seq(Generators::choose(1, 5000)),
                Generators::choose(0, 1000000)
            )
            ->then(function (int $start, array $amounts, int $seed): void {
                $permuted = $amounts;
                // Deterministic Fisher-Yates shuffle driven by the generated seed.
                $state = $seed;
                for ($i = count($permuted) - 1; $i > 0; $i--) {
                    $state = ($state * 1103515245 + 12345) % 2147483648;
                    $j = $state % ($i + 1);
                    [$permuted[$i], $permuted[$j]] = [$permuted[$j], $permuted[$i]];
                }

                $a = $this->createUser($start);
                $b = $this->createUser($start);
                foreach ($amounts as $amount) {
                    credit_apply($this->pdo, $a, $amount, 'adjustment');
                }
                foreach ($permuted as $amount) {
                    credit_apply($this->pdo, $b, $amount, 'adjustment');
                }

                $expected = $start + array_sum($amounts);
                $this->assertSame($expected, $this->fetchBalance($a));
                $this->assertSame($this->fetchBalance($a), $this->fetchBalance($b));
            });
    }
}
