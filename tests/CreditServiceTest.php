<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';

/**
 * Unit tests for the credit service.
 *
 * **Validates: Requirements 5.1, 5.4, 5.11, 17.2, 17.3, 17.4**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CreditServiceTest extends CreditTestCase
{
    public function testCreditHappyPath(): void
    {
        $uid = $this->createUser(10);
        $entry = credit_apply($this->pdo, $uid, 5, 'adjustment');

        $this->assertSame(5, $entry->amount);
        $this->assertSame(15, $entry->resultingBalance);
        $this->assertSame('adjustment', $entry->entryType);
        $this->assertSame($uid, $entry->userId);
        $this->assertSame(15, $this->fetchBalance($uid));
        $this->assertSame(1, $this->ledgerCount($uid));
    }

    public function testDebitHappyPathToExactlyZero(): void
    {
        $uid = $this->createUser(7);
        $entry = credit_apply($this->pdo, $uid, -7, 'adjustment');

        $this->assertSame(0, $entry->resultingBalance);
        $this->assertSame(0, $this->fetchBalance($uid));
    }

    public function testOverdraftRejectedWith409AndNothingWritten(): void
    {
        $uid = $this->createUser(3);

        try {
            credit_apply($this->pdo, $uid, -4, 'adjustment');
            $this->fail('Expected InsufficientCreditsError');
        } catch (InsufficientCreditsError $e) {
            $this->assertSame(409, $e->getHttpStatus());
        }

        $this->assertSame(3, $this->fetchBalance($uid));
        $this->assertSame(0, $this->ledgerCount($uid));
    }

    public function testReferenceColumnsAreStored(): void
    {
        $uid = $this->createUser(0);
        $entry = credit_apply($this->pdo, $uid, 20, 'adjustment', 'explainer', 42, 'ref-key-1');

        $this->assertSame('explainer', $entry->referenceType);
        $this->assertSame(42, $entry->referenceId);
        $this->assertSame('ref-key-1', $entry->idempotencyKey);

        $stmt = $this->pdo->prepare(
            'SELECT reference_type, reference_id, idempotency_key FROM xit_credit_ledger WHERE id = ?'
        );
        $stmt->execute([$entry->id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('explainer', $row['reference_type']);
        $this->assertSame(42, (int) $row['reference_id']);
        $this->assertSame('ref-key-1', $row['idempotency_key']);
    }

    public function testReferenceColumnsDefaultToNull(): void
    {
        $uid = $this->createUser(0);
        $entry = credit_apply($this->pdo, $uid, 1, 'adjustment');

        $this->assertNull($entry->referenceType);
        $this->assertNull($entry->referenceId);
        $this->assertNull($entry->idempotencyKey);
    }

    public function testJoinsCallerTransactionAndLeavesItOpen(): void
    {
        $this->assertTrue($this->pdo->inTransaction());
        $a = $this->createUser(10);
        $b = $this->createUser(0);

        credit_apply($this->pdo, $a, -4, 'adjustment');
        credit_apply($this->pdo, $b, 4, 'adjustment');

        $this->assertTrue($this->pdo->inTransaction());
        $this->assertSame(6, $this->fetchBalance($a));
        $this->assertSame(4, $this->fetchBalance($b));
    }

    public function testFailureInsideCallerTransactionDoesNotRollBackCaller(): void
    {
        $uid = $this->createUser(5);
        credit_apply($this->pdo, $uid, 2, 'adjustment');

        try {
            credit_apply($this->pdo, $uid, -100, 'adjustment');
            $this->fail('Expected InsufficientCreditsError');
        } catch (InsufficientCreditsError $e) {
            // expected
        }

        $this->assertTrue($this->pdo->inTransaction());
        $this->assertSame(7, $this->fetchBalance($uid));
        $this->assertSame(1, $this->ledgerCount($uid));
    }

    public function testOperatesOnAnyUserNotJustActiveSessionUser(): void
    {
        $active = $this->createUser(10);
        $other = $this->createUser(10);
        $_SESSION['user_id'] = $active;

        try {
            $entry = credit_apply($this->pdo, $other, 5, 'adjustment');
        } finally {
            unset($_SESSION['user_id']);
        }

        $this->assertSame($other, $entry->userId);
        $this->assertSame(15, $this->fetchBalance($other));
        $this->assertSame(10, $this->fetchBalance($active));
        $this->assertSame(0, $this->ledgerCount($active));
    }

    public function testMissingWalletReturns404(): void
    {
        try {
            credit_apply($this->pdo, 2000000000, 1, 'adjustment');
            $this->fail('Expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame(404, $e->getHttpStatus());
        }
    }

    public function testReconcileMatchesBalanceAndLedgerSum(): void
    {
        $uid = $this->createUser(0);
        credit_apply($this->pdo, $uid, 50, 'adjustment');
        credit_apply($this->pdo, $uid, -20, 'adjustment');
        credit_apply($this->pdo, $uid, 5, 'adjustment');

        $r = credit_reconcile($this->pdo, $uid);
        $this->assertSame(35, $r['balance']);
        $this->assertSame(35, $r['ledger_sum']);
    }

    public function testReconcileForUserWithNoEntries(): void
    {
        $uid = $this->createUser(0);
        $this->assertSame(['balance' => 0, 'ledger_sum' => 0], credit_reconcile($this->pdo, $uid));
    }
}
