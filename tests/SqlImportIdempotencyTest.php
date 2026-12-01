<?php

declare(strict_types=1);

require_once __DIR__ . '/support/db_guard.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Importing schema.sql then seed.sql twice must not error and must not change row counts.
 *
 * Runs in a dedicated scratch database named "<base>_idem_test" (derived from TEST_DB_DSN's
 * "<base>_test"), created before and dropped after the test, so the shared test database
 * and its tables are never touched. Requires CREATE/DROP DATABASE privilege on that name.
 *
 * Validates: Requirements 1.7, 20.8, 20.9, 20.10
 */
#[Group('db')]
final class SqlImportIdempotencyTest extends TestCase
{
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

    /** @return array<string,int> */
    private function rowCounts(PDO $pdo): array
    {
        $counts = [];
        $tables = $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as $row) {
            $t = (string) $row[0];
            $counts[$t] = (int) $pdo->query('SELECT COUNT(*) FROM `' . str_replace('`', '``', $t) . '`')->fetchColumn();
        }
        ksort($counts);
        return $counts;
    }

    public function testSchemaAndSeedImportTwiceWithoutErrorOrRowChanges(): void
    {
        $dsn = getenv('TEST_DB_DSN');
        $this->assertIsString($dsn);
        $base = test_db_dsn_dbname($dsn);
        $this->assertNotNull($base);
        $this->assertTrue(test_db_name_allowed($base), 'TEST_DB_DSN database must end in _test');

        $this->scratch = substr($base, 0, -5) . '_idem_test';
        $this->assertTrue(test_db_name_allowed($this->scratch));

        $this->admin = $this->connect($dsn);
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->scratch . '`');
        $this->admin->exec('CREATE DATABASE `' . $this->scratch . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

        $scratchDsn = preg_replace('/dbname=[^;]*/i', 'dbname=' . $this->scratch, $dsn, 1, $n);
        $this->assertSame(1, $n);
        $pdo = $this->connect((string) $scratchDsn);

        $this->importFile($pdo, 'schema.sql');
        $this->importFile($pdo, 'seed.sql');
        $first = $this->rowCounts($pdo);
        $this->assertNotEmpty($first, 'schema.sql created no tables');

        $this->importFile($pdo, 'schema.sql');
        $this->importFile($pdo, 'seed.sql');
        $this->assertSame($first, $this->rowCounts($pdo), 'second import changed row counts or tables');
    }
}
