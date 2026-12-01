<?php

declare(strict_types=1);

require_once __DIR__ . '/support/db_guard.php';

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Feature: 02b-video-search-and-studio, Property 14: Re-seeding Vats is a no-op regardless of prior spending
 *
 * Runs in a dedicated scratch database "<base>_seedrec_test" (derived from TEST_DB_DSN's "<base>_test"),
 * created before and dropped after, so the shared test database is never touched.
 *
 * **Validates: Requirements 2.4, 2.8, 17.5**
 */
#[Group('db')]
final class SeedIdempotencyReconciliationTest extends TestCase
{
    use TestTrait;

    private ?PDO $admin = null;
    private ?string $scratch = null;

    protected function tearDown(): void
    {
        if ($this->admin !== null && $this->scratch !== null && test_db_name_allowed($this->scratch)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->scratch . '`');
        }
        parent::tearDown();
    }

    private function connect(string $dsn): PDO
    {
        $user = getenv('TEST_DB_USER');
        $pass = getenv('TEST_DB_PASS');
        return new PDO($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => true,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function importFile(PDO $pdo, string $file): void
    {
        $sql = file_get_contents(__DIR__ . '/../sql/' . $file);
        $this->assertIsString($sql, $file);
        foreach (test_sql_split($sql) as $stmt) {
            $pdo->exec($stmt);
        }
    }

    private function scalar(PDO $pdo, string $sql): int
    {
        return (int) $pdo->query($sql)->fetchColumn();
    }

    public function testReSeedingIsNoOpRegardlessOfPriorSpending(): void
    {
        $dsn = getenv('TEST_DB_DSN');
        $this->assertIsString($dsn);
        $base = test_db_dsn_dbname($dsn);
        $this->assertNotNull($base);
        $this->assertTrue(test_db_name_allowed($base), 'TEST_DB_DSN database must end in _test');

        $this->scratch = substr($base, 0, -5) . '_seedrec_test';
        $this->assertTrue(test_db_name_allowed($this->scratch));

        $this->admin = $this->connect($dsn);
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->scratch . '`');
        $this->admin->exec('CREATE DATABASE `' . $this->scratch . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        $scratchDsn = preg_replace('/dbname=[^;]*/i', 'dbname=' . $this->scratch, $dsn, 1, $n);
        $this->assertSame(1, $n);
        $pdo = $this->connect((string) $scratchDsn);

        $this->importFile($pdo, 'schema.sql');
        $this->importFile($pdo, 'seed.sql');

        $vatsId = $this->scalar($pdo, "SELECT id FROM xit_users WHERE email = 'vats@xplainit.test'");
        $this->assertGreaterThan(0, $vatsId);
        $this->assertSame(0, $this->scalar($pdo, 'SELECT COUNT(*) FROM xit_explainers'), 'seed must not create explainers');

        $this->limitTo(25)
            ->forAll(Generators::seq(Generators::choose(-40, 60)))
            ->then(function (array $amounts) use ($pdo, $vatsId): void {
                // Spend/earn through wallet + ledger, never letting the balance go negative.
                $balance = $this->scalar($pdo, 'SELECT balance FROM xit_wallets WHERE user_id = ' . $vatsId);
                $ins = $pdo->prepare(
                    'INSERT INTO xit_credit_ledger (user_id, amount, entry_type, resulting_balance, idempotency_key)
                     VALUES (?, ?, ?, ?, ?)'
                );
                foreach ($amounts as $amount) {
                    if ($amount === 0 || $balance + $amount < 0) {
                        continue;
                    }
                    $balance += $amount;
                    $pdo->prepare('UPDATE xit_wallets SET balance = ? WHERE user_id = ?')->execute([$balance, $vatsId]);
                    $ins->execute([
                        $vatsId,
                        $amount,
                        $amount < 0 ? 'generation_spend' : 'adjustment',
                        $balance,
                        'prop14-' . bin2hex(random_bytes(8)),
                    ]);
                }

                $this->importFile($pdo, 'seed.sql');

                $this->assertSame(1, $this->scalar($pdo, "SELECT COUNT(*) FROM xit_users WHERE email = 'vats@xplainit.test' OR username = 'Vats'"));
                $this->assertSame(1, $this->scalar($pdo, 'SELECT COUNT(*) FROM xit_wallets WHERE user_id = ' . $vatsId));
                $this->assertSame(1, $this->scalar($pdo, "SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = $vatsId AND entry_type = 'welcome_grant'"));
                $this->assertSame($balance, $this->scalar($pdo, 'SELECT balance FROM xit_wallets WHERE user_id = ' . $vatsId), 'balance changed by re-seed');
                $this->assertSame(
                    $balance,
                    $this->scalar($pdo, 'SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger WHERE user_id = ' . $vatsId),
                    'wallet balance does not reconcile with ledger sum'
                );
                $this->assertSame(0, $this->scalar($pdo, 'SELECT COUNT(*) FROM xit_explainers'), 're-seed created explainers');
            });
    }
}
