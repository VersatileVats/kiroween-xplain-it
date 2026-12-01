<?php

declare(strict_types=1);

require_once __DIR__ . '/support/db_guard.php';

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * schema.sql + migrations/001 + seed.sql imported twice must not error, must not change
 * row counts, and the legacy media_path -> narration_path copy must run exactly once.
 *
 * Runs in a dedicated scratch database named "<base>_mig_test" (derived from TEST_DB_DSN's
 * "<base>_test"), created before and dropped after each test, so the shared test database
 * is never touched. Requires CREATE/DROP DATABASE privilege on that name.
 *
 * Validates: Requirements 1.3, 1.5, 17.5
 */
#[Group('db')]
final class MigrationIdempotencyTest extends TestCase
{
    private const IMPORT_ORDER = [
        'schema.sql',
        'migrations/001_video_search_and_studio.sql',
        'migrations/002_email_verification.sql',
        'seed.sql',
    ];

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

    private function importAll(PDO $pdo): void
    {
        foreach (self::IMPORT_ORDER as $file) {
            $this->importFile($pdo, $file);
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

    /** @return array<string,mixed> */
    private function versionRow(PDO $pdo, string $slug): array
    {
        $st = $pdo->prepare(
            'SELECT v.media_path, v.narration_path FROM xit_explainer_versions v
             JOIN xit_explainers e ON e.id = v.explainer_id WHERE e.slug = ?'
        );
        $st->execute([$slug]);
        $row = $st->fetch();
        $this->assertIsArray($row);
        return $row;
    }

    public function testImportTwiceKeepsRowCountsAndCopiesLegacyMediaPathOnce(): void
    {
        $pdo = $this->scratchPdo();

        $this->importAll($pdo);

        // A legacy row: narration audio stored in media_path, narration_path not yet set.
        $slug = 'migration-idem-legacy';
        $pdo->prepare('INSERT INTO xit_explainers (slug, title, status) VALUES (?, ?, ?)')
            ->execute([$slug, 'Legacy', 'published']);
        $eid = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body, media_path)
             VALUES (?, 1, ?, ?, ?, ?)'
        )->execute([$eid, 'eli12', 's', 'b', 'uploads/narration/legacy.mp3']);

        // Second import: the copy runs and moves the legacy path.
        $this->importAll($pdo);
        $row = $this->versionRow($pdo, $slug);
        $this->assertSame('uploads/narration/legacy.mp3', $row['narration_path']);
        $this->assertNull($row['media_path']);
        $afterCopy = $this->rowCounts($pdo);

        // A later value in media_path must survive further imports (narration_path is set,
        // so the copy must not run again).
        $pdo->prepare('UPDATE xit_explainer_versions SET media_path = ? WHERE explainer_id = ?')
            ->execute(['uploads/narration/later.mp3', $eid]);

        $this->importAll($pdo);
        $this->importAll($pdo);

        $row = $this->versionRow($pdo, $slug);
        $this->assertSame('uploads/narration/legacy.mp3', $row['narration_path'], 'copy ran more than once');
        $this->assertSame('uploads/narration/later.mp3', $row['media_path'], 'copy ran more than once');
        $this->assertSame($afterCopy, $this->rowCounts($pdo), 're-import changed row counts or tables');
    }

    public function testMigrationAddsMissingColumnsOnceOnPreMigrationSchema(): void
    {
        $pdo = $this->scratchPdo();
        $this->importFile($pdo, 'schema.sql');

        // Simulate an install that predates the migration.
        $pdo->exec('ALTER TABLE xit_explainers DROP COLUMN embedding_json');
        $pdo->exec('ALTER TABLE xit_explainer_versions DROP COLUMN video_script, DROP COLUMN scenes_json, DROP COLUMN narration_path');

        $this->importFile($pdo, 'migrations/001_video_search_and_studio.sql');
        $this->importFile($pdo, 'migrations/001_video_search_and_studio.sql');

        $cols = $pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND COLUMN_NAME IN ('embedding_json', 'video_script', 'scenes_json', 'narration_path')"
        )->fetchAll();
        $found = array_map(static fn(array $c): string => $c['TABLE_NAME'] . '.' . $c['COLUMN_NAME'], $cols);
        sort($found);
        $this->assertSame([
            'xit_explainer_versions.narration_path',
            'xit_explainer_versions.scenes_json',
            'xit_explainer_versions.video_script',
            'xit_explainers.embedding_json',
        ], $found);
    }
}
