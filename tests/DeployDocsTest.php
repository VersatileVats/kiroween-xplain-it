<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Non-DB checks for the migration docs and the deploy bundle manifest. Validates: Requirements 15.5, 15.7 */
final class DeployDocsTest extends TestCase
{
    private const ROOT = __DIR__ . '/..';

    public function testSqlReadmeListsMigration006AndDropsGhostQuestBonus(): void
    {
        $readme = (string) file_get_contents(self::ROOT . '/sql/README.md');
        $this->assertStringContainsString('migrations/006_ghost_sessions.sql', $readme);
        $this->assertStringNotContainsString('ghost_quest_bonus', $readme);
    }

    public function testSqlReadmeListsMigration007After006(): void
    {
        $readme = (string) file_get_contents(self::ROOT . '/sql/README.md');
        $p006 = strpos($readme, 'migrations/006_ghost_sessions.sql');
        $p007 = strpos($readme, 'migrations/007_puzzle_rounds.sql');
        $this->assertNotFalse($p006);
        $this->assertNotFalse($p007);
        $this->assertGreaterThan($p006, $p007);
    }

    public function testManifestListsMigration007After006(): void
    {
        $manifest = json_decode((string) file_get_contents(self::ROOT . '/deploy/bundle-manifest.json'), true);
        $this->assertIsArray($manifest);
        $i006 = array_search('sql/migrations/006_ghost_sessions.sql', $manifest['manual_import_sql'], true);
        $i007 = array_search('sql/migrations/007_puzzle_rounds.sql', $manifest['manual_import_sql'], true);
        $this->assertNotFalse($i006);
        $this->assertNotFalse($i007);
        $this->assertGreaterThan($i006, $i007);
    }

    public function testManifestListsMigrationAndNewFiles(): void
    {
        $manifest = json_decode((string) file_get_contents(self::ROOT . '/deploy/bundle-manifest.json'), true);
        $this->assertIsArray($manifest);
        $this->assertContains('sql/migrations/006_ghost_sessions.sql', $manifest['manual_import_sql']);
        foreach ([
            'api/ghost-quest.php',
            'api/lib/ghost_service.php',
            'api/lib/leaderboard_service.php',
            'public/js/ghostbusters.js',
            'public/js/ghostsound.js',
            'public/js/leaderboard.js',
        ] as $path) {
            $this->assertContains($path, $manifest['include_override'], $path);
        }
    }
}
