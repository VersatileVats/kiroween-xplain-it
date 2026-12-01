<?php
declare(strict_types=1);

require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/entry_types.php';

/**
 * Credit service: the single code path that writes xit_wallets.balance and
 * inserts into xit_credit_ledger. There is intentionally no update or delete
 * operation for ledger rows (Requirements 5.11, 5.13).
 */

const CREDIT_AMOUNT_MIN = -1000000;
const CREDIT_AMOUNT_MAX = 1000000;

if (!class_exists('InsufficientCreditsError')) {
    /** Thrown when an operation would drive a wallet balance below zero (HTTP 409). */
    class InsufficientCreditsError extends ApiError
    {
        public function __construct(string $publicMessage = 'Insufficient credits')
        {
            parent::__construct(409, $publicMessage);
        }
    }
}

if (!class_exists('LedgerEntry')) {
    /** Immutable view of one xit_credit_ledger row. */
    final class LedgerEntry
    {
        public function __construct(
            public readonly int $id,
            public readonly int $userId,
            public readonly int $amount,
            public readonly string $entryType,
            public readonly int $resultingBalance,
            public readonly ?string $referenceType,
            public readonly ?int $referenceId,
            public readonly ?string $idempotencyKey,
            public readonly string $createdAt
        ) {
        }

        /** @param array<string,mixed> $row */
        public static function fromRow(array $row): self
        {
            return new self(
                (int) $row['id'],
                (int) $row['user_id'],
                (int) $row['amount'],
                (string) $row['entry_type'],
                (int) $row['resulting_balance'],
                $row['reference_type'] === null ? null : (string) $row['reference_type'],
                $row['reference_id'] === null ? null : (int) $row['reference_id'],
                $row['idempotency_key'] === null ? null : (string) $row['idempotency_key'],
                (string) $row['created_at']
            );
        }
    }
}

/** @internal Fetch an existing ledger row by (user, idempotency key), or null. */
function credit_find_by_key(PDO $pdo, int $userId, string $key): ?LedgerEntry
{
    $stmt = $pdo->prepare(
        'SELECT id, user_id, amount, entry_type, resulting_balance, reference_type, reference_id, idempotency_key, created_at
         FROM xit_credit_ledger WHERE user_id = ? AND idempotency_key = ?'
    );
    $stmt->execute([$userId, $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? LedgerEntry::fromRow($row) : null;
}

/**
 * Apply a signed credit change to a user's wallet and append a ledger row.
 *
 * Validation happens before any transaction is opened. A transaction is
 * opened only if none is active; rollback happens only when this call owns it,
 * otherwise the exception propagates to the caller who owns the transaction.
 *
 * @throws ApiError(400) invalid amount, entry type, or idempotency key
 * @throws ApiError(404) wallet not found
 * @throws InsufficientCreditsError (409)
 */
function credit_apply(
    PDO $pdo,
    int $userId,
    int $amount,
    string $entryType,
    ?string $referenceType = null,
    ?int $referenceId = null,
    ?string $idempotencyKey = null
): LedgerEntry {
    // Validate everything before touching the database.
    if ($amount === 0 || $amount < CREDIT_AMOUNT_MIN || $amount > CREDIT_AMOUNT_MAX) {
        throw new ApiError(400, 'Amount must be a non-zero integer between -1000000 and 1000000');
    }
    if (!entry_type_is_registered($entryType)) {
        throw new ApiError(400, 'Unknown credit entry type');
    }
    if ($referenceType !== null && ($referenceType === '' || strlen($referenceType) > 50)) {
        throw new ApiError(400, 'Invalid reference type');
    }
    if ($referenceId !== null && $referenceId < 0) {
        throw new ApiError(400, 'Invalid reference id');
    }
    if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 100)) {
        throw new ApiError(400, 'Invalid idempotency key');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        // Row lock serializes concurrent changes for this user.
        $stmt = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $balance = $stmt->fetchColumn();
        if ($balance === false) {
            throw new ApiError(404, 'Wallet not found');
        }

        // Idempotent replay: return the original entry unchanged.
        if ($idempotencyKey !== null) {
            $existing = credit_find_by_key($pdo, $userId, $idempotencyKey);
            if ($existing !== null) {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return $existing;
            }
        }

        $newBalance = (int) $balance + $amount;
        if ($newBalance < 0) {
            throw new InsufficientCreditsError();
        }

        try {
            $ins = $pdo->prepare(
                'INSERT INTO xit_credit_ledger
                    (user_id, amount, entry_type, resulting_balance, reference_type, reference_id, idempotency_key)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([$userId, $amount, $entryType, $newBalance, $referenceType, $referenceId, $idempotencyKey]);
        } catch (PDOException $e) {
            // Unique-index guard: a concurrent insert with the same key won; fetch it.
            if ($idempotencyKey !== null && ($e->errorInfo[1] ?? null) === 1062) {
                $existing = credit_find_by_key($pdo, $userId, $idempotencyKey);
                if ($existing !== null) {
                    if ($ownsTransaction) {
                        $pdo->commit();
                    }
                    return $existing;
                }
            }
            throw $e;
        }
        $ledgerId = (int) $pdo->lastInsertId();

        $upd = $pdo->prepare('UPDATE xit_wallets SET balance = ? WHERE user_id = ?');
        $upd->execute([$newBalance, $userId]);

        $sel = $pdo->prepare(
            'SELECT id, user_id, amount, entry_type, resulting_balance, reference_type, reference_id, idempotency_key, created_at
             FROM xit_credit_ledger WHERE id = ?'
        );
        $sel->execute([$ledgerId]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Ledger row missing after insert');
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return LedgerEntry::fromRow($row);
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

// Spec 03: collab escrow amounts.
const COLLAB_FREEZE_CREDITS = 10;
const COLLAB_CREATOR_SHARE = 10;

if (!class_exists('FrozenBalanceError')) {
    /** Thrown when a release or settle exceeds the wallet's frozen balance (HTTP 409). */
    class FrozenBalanceError extends ApiError
    {
        public function __construct(string $publicMessage = 'Insufficient frozen credits')
        {
            parent::__construct(409, $publicMessage);
        }
    }
}

/**
 * @internal Shared body for freeze/release/settle. Locks the wallet row, then
 * moves $amount between balance and frozen_balance.
 *
 * @param string $mode 'freeze' | 'release' | 'settle'
 */
function credit_frozen_move(PDO $pdo, int $userId, int $amount, string $mode, ?string $idempotencyKey): ?LedgerEntry
{
    // Validate before touching the database.
    if ($amount <= 0 || $amount > CREDIT_AMOUNT_MAX) {
        throw new ApiError(400, 'Amount must be a positive integer up to 1000000');
    }
    if ($idempotencyKey !== null && ($idempotencyKey === '' || strlen($idempotencyKey) > 100)) {
        throw new ApiError(400, 'Invalid idempotency key');
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $stmt = $pdo->prepare('SELECT balance, frozen_balance FROM xit_wallets WHERE user_id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $wallet = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($wallet)) {
            throw new ApiError(404, 'Wallet not found');
        }
        $balance = (int) $wallet['balance'];
        $frozen = (int) $wallet['frozen_balance'];

        if ($idempotencyKey !== null && $mode !== 'settle') {
            $existing = credit_find_by_key($pdo, $userId, $idempotencyKey);
            if ($existing !== null) {
                if ($ownsTransaction) {
                    $pdo->commit();
                }
                return $existing;
            }
        }

        if ($mode === 'freeze') {
            if ($balance < $amount) {
                throw new InsufficientCreditsError();
            }
            $newBalance = $balance - $amount;
            $newFrozen = $frozen + $amount;
            $ledgerAmount = -$amount;
            $entryType = 'collab_freeze';
        } else {
            if ($frozen < $amount) {
                throw new FrozenBalanceError();
            }
            $newFrozen = $frozen - $amount;
            $newBalance = $mode === 'release' ? $balance + $amount : $balance;
            $ledgerAmount = $amount;
            $entryType = 'collab_refund';
        }

        $entry = null;
        if ($mode !== 'settle') {
            try {
                $ins = $pdo->prepare(
                    'INSERT INTO xit_credit_ledger
                        (user_id, amount, entry_type, resulting_balance, reference_type, reference_id, idempotency_key)
                     VALUES (?, ?, ?, ?, NULL, NULL, ?)'
                );
                $ins->execute([$userId, $ledgerAmount, $entryType, $newBalance, $idempotencyKey]);
            } catch (PDOException $e) {
                // Unique-index guard: a concurrent insert with the same key won.
                if ($idempotencyKey !== null && ($e->errorInfo[1] ?? null) === 1062) {
                    $existing = credit_find_by_key($pdo, $userId, $idempotencyKey);
                    if ($existing !== null) {
                        if ($ownsTransaction && $pdo->inTransaction()) {
                            $pdo->commit();
                        }
                        return $existing;
                    }
                }
                throw $e;
            }
            $ledgerId = (int) $pdo->lastInsertId();
            $sel = $pdo->prepare(
                'SELECT id, user_id, amount, entry_type, resulting_balance, reference_type, reference_id, idempotency_key, created_at
                 FROM xit_credit_ledger WHERE id = ?'
            );
            $sel->execute([$ledgerId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new RuntimeException('Ledger row missing after insert');
            }
            $entry = LedgerEntry::fromRow($row);
        }

        $upd = $pdo->prepare('UPDATE xit_wallets SET balance = ?, frozen_balance = ? WHERE user_id = ?');
        $upd->execute([$newBalance, $newFrozen, $userId]);

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $entry;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Move $amount from balance to frozen_balance and append a negative
 * collab_freeze ledger row. Replays return the original entry unchanged.
 *
 * @throws ApiError(400|404)
 * @throws InsufficientCreditsError (409)
 */
function credit_freeze(PDO $pdo, int $userId, int $amount, ?string $idempotencyKey = null): LedgerEntry
{
    $entry = credit_frozen_move($pdo, $userId, $amount, 'freeze', $idempotencyKey);
    assert($entry instanceof LedgerEntry);
    return $entry;
}

/**
 * Move $amount from frozen_balance back to balance and append a positive
 * collab_refund ledger row. Replays return the original entry unchanged.
 *
 * @throws ApiError(400|404)
 * @throws FrozenBalanceError (409)
 */
function credit_release_frozen(PDO $pdo, int $userId, int $amount, ?string $idempotencyKey = null): LedgerEntry
{
    $entry = credit_frozen_move($pdo, $userId, $amount, 'release', $idempotencyKey);
    assert($entry instanceof LedgerEntry);
    return $entry;
}

/**
 * Wallet-only: reduce frozen_balance by $amount. Balance and ledger are
 * unchanged because the debit was recorded at freeze time.
 *
 * @throws ApiError(400|404)
 * @throws FrozenBalanceError (409)
 */
function credit_settle_frozen(PDO $pdo, int $userId, int $amount): void
{
    credit_frozen_move($pdo, $userId, $amount, 'settle', null);
}

/**
 * Report the wallet balance and the sum of ledger amounts for a user.
 *
 * @return array{balance:int, ledger_sum:int}
 */
function credit_reconcile(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
    $stmt->execute([$userId]);
    $balance = $stmt->fetchColumn();

    $stmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger WHERE user_id = ?');
    $stmt->execute([$userId]);
    $sum = $stmt->fetchColumn();

    return [
        'balance'    => $balance === false ? 0 : (int) $balance,
        'ledger_sum' => (int) $sum,
    ];
}
