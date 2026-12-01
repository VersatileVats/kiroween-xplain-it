<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/sql_lint.php';

use PHPUnit\Framework\TestCase;

/**
 * Lint and size checks over every real SQL file under sql/ (no database).
 *
 * Validates: Requirements 1.7, 20.9, 20.10
 */
final class SqlFilesLintTest extends TestCase
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    /** @return list<string> */
    private static function sqlFiles(): array
    {
        $files = glob(__DIR__ . '/../sql/*.sql') ?: [];
        sort($files);
        return $files;
    }

    public function testSqlFilesExist(): void
    {
        $names = array_map('basename', self::sqlFiles());
        $this->assertContains('schema.sql', $names);
        $this->assertContains('seed.sql', $names);
    }

    public function testEverySqlFileHasZeroLintViolations(): void
    {
        foreach (self::sqlFiles() as $file) {
            $text = file_get_contents($file);
            $this->assertIsString($text, $file);
            $this->assertSame([], sql_lint($text), basename($file) . ' has lint violations');
        }
    }

    public function testEverySqlFileIsAtMostTwoMegabytes(): void
    {
        foreach (self::sqlFiles() as $file) {
            $size = filesize($file);
            $this->assertIsInt($size, $file);
            $this->assertLessThanOrEqual(self::MAX_BYTES, $size, basename($file) . ' exceeds 2 MB');
        }
    }
}
