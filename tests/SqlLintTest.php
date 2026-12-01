<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/sql_lint.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class SqlLintTest extends TestCase
{
    use TestTrait;

    private static function table(string $name, bool $ine = true, bool $engine = true, bool $charset = true): string
    {
        return 'CREATE TABLE ' . ($ine ? 'IF NOT EXISTS ' : '') . "`t_$name` (\n  id INT NOT NULL PRIMARY KEY\n)"
            . ($engine ? ' ENGINE=InnoDB' : '')
            . ($charset ? ' DEFAULT CHARSET=utf8mb4' : '')
            . ';';
    }

    /** @param list<string> $names */
    private static function cleanSql(array $names, string $text): string
    {
        $parts = [];
        foreach ($names as $n) {
            $parts[] = self::table($n);
        }
        $parts[] = "INSERT INTO t_x (v) VALUES ('" . str_replace("'", "''", $text) . "');";
        return implode("\n", $parts) . "\n";
    }

    private static function names(): \Eris\Generator
    {
        return Generator\vector(2, Generator\map(
            fn(string $s): string => 'n' . preg_replace('/[^a-z0-9]/', '', strtolower($s)),
            Generator\string()
        ));
    }

    private static function safeText(string $s): string
    {
        // printable, no quotes/backslashes/comment chars/newlines
        return preg_replace('/[^A-Za-z0-9 ]/', '', $s) ?? '';
    }

    private static function hasViolation(array $v, string $needle): bool
    {
        foreach ($v as $msg) {
            if (stripos($msg, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Feature: catalog-and-search, Property 22: SQL lint flags exactly the forbidden constructs
     * **Validates: Requirements 20.9, 20.1, 20.2, 20.3, 20.4, 20.6**
     */
    public function testCleanSnippetsHaveNoViolations(): void
    {
        $this->limitTo(100)
            ->forAll(self::names(), Generator\string())
            ->then(function (array $names, string $text): void {
                $this->assertSame([], sql_lint(self::cleanSql($names, self::safeText($text))));
            });
    }

    public function testSingleInjectedConstructIsFlagged(): void
    {
        $constructs = [
            'CREATE DATABASE' => fn(string $n): string => "CREATE DATABASE db_$n;\n",
            'USE' => fn(string $n): string => "USE db_$n;\n",
            'DELIMITER' => fn(string $n): string => "DELIMITER \$\$\n",
            'CREATE PROCEDURE' => fn(string $n): string => "CREATE PROCEDURE p_$n() SELECT 1;\n",
            'CREATE TRIGGER' => fn(string $n): string => "CREATE TRIGGER tr_$n BEFORE INSERT ON t_x FOR EACH ROW SET NEW.id = 1;\n",
            'CREATE EVENT' => fn(string $n): string => "CREATE EVENT ev_$n ON SCHEDULE EVERY 1 DAY DO SELECT 1;\n",
            'CREATE OR REPLACE PROCEDURE' => fn(string $n): string => "CREATE OR REPLACE PROCEDURE p_$n() SELECT 1;\n",
        ];
        $expectedNeedle = ['CREATE OR REPLACE PROCEDURE' => 'CREATE PROCEDURE'];

        $this->limitTo(100)
            ->forAll(
                self::names(),
                Generator\elements(array_keys($constructs)),
                Generator\elements(['prefix', 'suffix'])
            )
            ->then(function (array $names, string $kind, string $where) use ($constructs, $expectedNeedle): void {
                $base = self::cleanSql($names, 'ok');
                $inj = $constructs[$kind]($names[0]);
                $sql = $where === 'prefix' ? $inj . $base : $base . $inj;
                $v = sql_lint($sql);
                $this->assertNotEmpty($v, "no violation for $kind");
                $this->assertTrue(self::hasViolation($v, $expectedNeedle[$kind] ?? $kind), "$kind not mentioned: " . implode('|', $v));
            });
    }

    public function testTableMissingExactlyOnePartIsFlagged(): void
    {
        $this->limitTo(100)
            ->forAll(self::names(), Generator\elements(['IF NOT EXISTS', 'ENGINE=InnoDB', 'utf8mb4']))
            ->then(function (array $names, string $missing): void {
                $t = self::table(
                    $names[0],
                    $missing !== 'IF NOT EXISTS',
                    $missing !== 'ENGINE=InnoDB',
                    $missing !== 'utf8mb4'
                );
                $v = sql_lint($t . "\n" . self::table($names[1]));
                $this->assertCount(1, $v, implode('|', $v));
                $this->assertStringContainsString($missing, $v[0]);
            });
    }

    public function testConstructsOnlyInCommentsOrStringsAreClean(): void
    {
        $payloads = [
            'CREATE DATABASE foo;',
            'USE foo;',
            'DELIMITER $$',
            'CREATE PROCEDURE p() SELECT 1;',
            'CREATE TRIGGER t BEFORE INSERT ON x FOR EACH ROW SET a=1;',
            'CREATE EVENT e ON SCHEDULE EVERY 1 DAY DO SELECT 1;',
            'CREATE TABLE bad (id INT);',
        ];
        $this->limitTo(100)
            ->forAll(
                self::names(),
                Generator\elements($payloads),
                Generator\elements(['line--', 'line#', 'block', 'string', 'dstring', 'backtick'])
            )
            ->then(function (array $names, string $payload, string $style): void {
                $hidden = match ($style) {
                    'line--' => "-- $payload\n",
                    'line#' => "# $payload\n",
                    'block' => "/* $payload\n$payload */\n",
                    'string' => "INSERT INTO t_x (v) VALUES ('" . str_replace("'", "''", $payload) . "');\n",
                    'dstring' => 'INSERT INTO t_x (v) VALUES ("' . str_replace('"', '""', $payload) . "\");\n",
                    'backtick' => 'SELECT 1 AS `' . str_replace('`', '', $payload) . "`;\n",
                };
                $this->assertSame([], sql_lint($hidden . self::cleanSql($names, 'ok')));
            });
    }

    /** Example-based check against the real SQL files (Requirements 20.1-20.4, 20.6). */
    public function testRealSqlFilesAreClean(): void
    {
        foreach (glob(__DIR__ . '/../sql/*.sql') ?: [] as $file) {
            $this->assertSame([], sql_lint((string) file_get_contents($file)), basename($file));
        }
    }
}
