<?php

declare(strict_types=1);

require_once __DIR__ . '/support/db_guard.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Migration 006 (xit_ghost_sessions) is repeatable: running it twice is a no-op that keeps
 * existing rows, and it creates exactly the same table as schema.sql.
 *
 * Runs in a dedicated scratch database named "<base>_mig_test" (derived from TEST_DB_DSN's
 * "<base>_test"), created before and dropped after each test, so the shared test database
 * is never touched.
 *
 * Validates: Requirements 15.4
 */
#[Group('db')]
final class MigrationGhostSessionsIdempotencyTest extends TestCase
{
    private const MIGRATION = 'migrations/006_ghost_sessions.sql';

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

    private function scratchPdo(): PDO
    {
        $dsn = getenv('TEST_DB_DSN');
        $this->assertIsString($dsn);
        $base = test_db_dsn_dbname($dsn);
        $this->assertNotNull($base);
        $this->assertTrue(test_db_name_allowed($base), 'TEST_DB_DSN database must end in _test');

        $this->scratch = substr($base, 0, -5) . '_mig_test';
        $this->assertTrue(test_db_name_allowed($this->scratch));

        $this->admin = $this->connect($dsn);
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->scratch . '`');
        $this->admin->exec('CREATE DATABASE `' . $this->scratch . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        $scratchDsn = preg_replace('/dbname=[^;]*/i', 'dbname=' . $this->scratch, $dsn, 1, $n);
        $this->assertSame(1, $n);
        return $this->connect((string) $scratchDsn);
    }

    private function importFile(PDO $pdo, string $file): void
    {
        $sql = file_get_contents(__DIR__ . '/../sql/' . $file);
        $this->assertIsString($sql, $file);
        foreach (test_sql_split($sql) as $stmt) {
            $pdo->exec($stmt);
        }
    }

    private function createStatement(PDO $pdo): string
    {
        $row = $pdo->query('SHOW CREATE TABLE `xit_ghost_sessions`')->fetch(PDO::FETCH_NUM);
        $this->assertIsArray($row);
        // Normalise AUTO_INCREMENT counter, which depends on inserted rows.
        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $row[1]);
    }

    public function testRunningMigrationTwiceIsNoOpAndKeepsRows(): void
    {
        $pdo = $this->scratchPdo();
        $this->importFile($pdo, 'schema.sql');
        $this->importFile($pdo, self::MIGRATION);

        $pdo->exec("INSERT INTO xit_ghost_sessions (user_id, session_token, score) VALUES (NULL, '" . str_repeat('a', 64) . "', 7)");
        $before = $this->createStatement($pdo);

        $this->importFile($pdo, self::MIGRATION);
        $this->importFile($pdo, self::MIGRATION);

        $this->assertSame($before, $this->createStatement($pdo), 'migration changed the table');
        $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn());
        $this->assertSame(7, (int) $pdo->query('SELECT score FROM xit_ghost_sessions')->fetchColumn());
    }

    public function testMigrationCreatesSameTableAsSchema(): void
    {
        $pdo = $this->scratchPdo();
        $this->importFile($pdo, 'schema.sql');
        $fromSchema = $this->createStatement($pdo);

        // Simulate an install that predates the migration, then apply it.
        $pdo->exec('DROP TABLE `xit_ghost_sessions`');
        $this->importFile($pdo, self::MIGRATION);

        $this->assertSame($fromSchema, $this->createStatement($pdo));
    }
}
