<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/db_guard.php';

/**
 * Test-database guard and bootstrap helpers (Requirements 22.5, 22.6, 22.7).
 * Pure functions: no database needed.
 */
final class DbGuardTest extends TestCase
{
    use TestTrait;

    public function testAllowedNames(): void
    {
        $this->assertTrue(test_db_name_allowed('xplain_test'));
        $this->assertFalse(test_db_name_allowed('xplain'));
        $this->assertFalse(test_db_name_allowed('xplain_dev'));
        $this->assertFalse(test_db_name_allowed('_test'));
        $this->assertFalse(test_db_name_allowed(''));
        $this->assertFalse(test_db_name_allowed('xplain_test_old'));
        $this->assertFalse(test_db_name_allowed('xplain_TEST'));
    }

    public function testDsnDbname(): void
    {
        $this->assertSame('xplain_test', test_db_dsn_dbname('mysql:host=127.0.0.1;dbname=xplain_test;charset=utf8mb4'));
        $this->assertSame('a_test', test_db_dsn_dbname('mysql:DBNAME=a_test'));
        $this->assertNull(test_db_dsn_dbname('mysql:host=localhost'));
        $this->assertNull(test_db_dsn_dbname('mysql:dbname='));
    }

    public function testGroupSelectionRules(): void
    {
        $this->assertTrue(test_run_needs_database(['phpunit']));
        $this->assertFalse(test_run_needs_database(['phpunit', '--exclude-group', 'db']));
        $this->assertFalse(test_run_needs_database(['phpunit', '--exclude-group=db,live']));
        $this->assertTrue(test_run_needs_database(['phpunit', '--exclude-group', 'live']));
        $this->assertFalse(test_run_needs_database(['phpunit', '--group', 'live']));
        $this->assertTrue(test_run_needs_database(['phpunit', '--group', 'db']));
        $this->assertTrue(test_run_selects_live(['phpunit', '--group=live']));
        $this->assertFalse(test_run_selects_live(['phpunit']));
    }

    public function testSqlSplitRespectsQuotesAndComments(): void
    {
        $sql = "-- c; x\nCREATE TABLE a (x INT); /* ; */ INSERT INTO a VALUES ('a;b', 'it''s');\n# hi;\nINSERT INTO a VALUES (2)";
        $this->assertSame(
            ['CREATE TABLE a (x INT)', "INSERT INTO a VALUES ('a;b', 'it''s')", 'INSERT INTO a VALUES (2)'],
            test_sql_split($sql)
        );
    }
}
