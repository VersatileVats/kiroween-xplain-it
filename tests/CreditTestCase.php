<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/credit_service.php';

/**
 * Shared base class for credit-service tests that need a real MySQL database.
 *
 * Configuration (environment variables; tests/bootstrap.php aborts the run when TEST_DB_DSN is unset/unreachable,\n * and refuses databases whose name does not end in _test):
 *   TEST_DB_DSN   e.g. mysql:host=127.0.0.1;dbname=xplain_test;charset=utf8mb4
 *   TEST_DB_USER
 *   TEST_DB_PASS
 * Use a dedicated throwaway database: the schema is loaded into it if the
 * `xit_wallets` table is missing.
 *
 * API for subclasses:
 *   $this->pdo                          PDO connected to the test DB (exceptions, native prepares).
 *   $this->createUser(int $balance = 0) Insert a user + wallet with the given starting balance
 *                                       (written directly, no ledger row). Returns the user id.
 *   $this->fetchBalance(int $userId)    Current xit_wallets.balance as int.
 *   $this->ledgerCount(int $userId)     Number of xit_credit_ledger rows for the user.
 *   $this->nullPdo()                    An uninitialized PDO that throws on any use, for
 *                                       validation-only checks (no MySQL needed). A subclass
 *                                       using it must bypass parent::setUp() (see Property1 test).
 *
 * Isolation: every test runs inside a transaction that is rolled back in tearDown().
 * credit_apply() joins the open transaction instead of starting its own, so nothing persists.
 * Do not call DDL inside tests (MySQL would implicitly commit).
 *
 * Subclasses that override setUp()/tearDown() must call parent::setUp()/parent::tearDown().
 * Eris tests: combine with `use Eris\TestTrait;` in the subclass.
 */
abstract class CreditTestCase extends TestCase
{
    protected ?PDO $pdo = null;
    private static ?PDO $shared = null;

    protected function setUp(): void
    {
        parent::setUp();
        $dsn = getenv('TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            $this->fail('TEST_DB_DSN is not set; database tests are never skipped (tests/bootstrap.php should have aborted the run).');
        }
        if (self::$shared === null) {
            $user = getenv('TEST_DB_USER');
            $pass = getenv('TEST_DB_PASS');
            self::$shared = new PDO($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        }
        $this->pdo = self::$shared;
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        $this->pdo->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        parent::tearDown();
    }

    /** Insert a user and wallet with the given starting balance; returns the user id. */
    protected function createUser(int $balance = 0): int
    {
        $name = 'test_' . bin2hex(random_bytes(8));
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([$name . '@example.test', $name, $name, 'x']);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_wallets (user_id, balance) VALUES (?, ?)')
            ->execute([$id, $balance]);
        return $id;
    }

    protected function fetchBalance(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    protected function ledgerCount(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Uninitialized PDO (constructor skipped, no driver needed). Any use throws,
     * so a passing validation-only check proves no DB access happened.
     */
    protected function nullPdo(): PDO
    {
        return new class extends PDO {
            public function __construct()
            {
            }
        };
    }
}
