<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Static checks for migration 004 and schema.sql (no database needed).
 *
 * Validates: Requirements 2.3, 3.2
 */
final class MigrationThumbnailSceneIndexTest extends TestCase
{
    private function read(string $rel): string
    {
        $text = file_get_contents(__DIR__ . '/../sql/' . $rel);
        $this->assertIsString($text);
        return $text;
    }

    public function testMigrationIsGuardedByInformationSchema(): void
    {
        $sql = $this->read('migrations/004_thumbnail_scene_index.sql');
        $this->assertStringContainsString('information_schema.COLUMNS', $sql);
        $this->assertStringContainsString("COLUMN_NAME = 'thumbnail_scene_index'", $sql);
        $this->assertStringContainsString('PREPARE st FROM @s', $sql);
    }

    public function testMigrationAddsNullableTinyintColumnWithNullDefault(): void
    {
        $sql = $this->read('migrations/004_thumbnail_scene_index.sql');
        $this->assertMatchesRegularExpression(
            '/ADD COLUMN `thumbnail_scene_index` TINYINT UNSIGNED NULL DEFAULT NULL/',
            $sql
        );
        $this->assertStringContainsString('`xit_explainer_versions`', $sql);
        $this->assertDoesNotMatchRegularExpression('/\b(DROP|UPDATE|DELETE)\b/i', $sql);
    }

    public function testSchemaDeclaresTheColumn(): void
    {
        $schema = $this->read('schema.sql');
        $this->assertMatchesRegularExpression(
            '/`thumbnail_scene_index`\s+TINYINT UNSIGNED NULL DEFAULT NULL/',
            $schema
        );
    }

    public function testReadmeListsTheMigration(): void
    {
        $this->assertStringContainsString('004_thumbnail_scene_index.sql', $this->read('README.md'));
    }
}
