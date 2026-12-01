<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/gemini_client.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';
require_once __DIR__ . '/../scripts/backfill-embeddings.php';

/**
 * Non-database tests for scripts/backfill-embeddings.php.
 *
 * **Validates: Requirements 3.9, 3.10**
 */
final class EmbeddingBackfillScriptTest extends TestCase
{
    public function testNonCliSapiReturns1WithoutTouchingPdoOrTransport(): void
    {
        $pdoCalls = 0;
        $transportCalls = 0;
        $lines = [];
        $code = backfill_embeddings_main(
            ['backfill-embeddings.php', '--force'],
            function () use (&$pdoCalls) {
                $pdoCalls++;
                throw new RuntimeException('must not be called');
            },
            function () use (&$transportCalls): array {
                $transportCalls++;
                return ['status' => 0, 'body' => null, 'error' => 'x'];
            },
            function (string $l) use (&$lines): void {
                $lines[] = $l;
            },
            'fpm-fcgi'
        );
        $this->assertSame(1, $code);
        $this->assertSame(0, $pdoCalls);
        $this->assertSame(0, $transportCalls);
        $this->assertSame([], $lines);
    }

    public function testParseArgsDefaultsAndOptions(): void
    {
        $this->assertSame(['force' => false, 'limit' => null, 'pause_ms' => 300], backfill_parse_args([]));
        $this->assertSame(
            ['force' => true, 'limit' => 5, 'pause_ms' => 0],
            backfill_parse_args(['--force', '--limit=5', '--pause-ms=0'])
        );
        $this->assertSame(60000, backfill_parse_args(['--pause-ms=999999'])['pause_ms']);
    }

    /** @dataProvider badArgs */
    public function testBadArgIsRejectedWithExit2WithoutPdo(string $arg): void
    {
        $pdoCalls = 0;
        $lines = [];
        $code = backfill_embeddings_main(
            ['backfill-embeddings.php', $arg],
            function () use (&$pdoCalls) {
                $pdoCalls++;
                throw new RuntimeException('must not be called');
            },
            null,
            function (string $l) use (&$lines): void {
                $lines[] = $l;
            },
            'cli'
        );
        $this->assertSame(2, $code);
        $this->assertSame(0, $pdoCalls);
        $this->assertStringContainsString('Usage', implode("\n", $lines));
    }

    /** @return array<string,array{string}> */
    public static function badArgs(): array
    {
        return [
            'unknown' => ['--bogus'],
            'limit not numeric' => ['--limit=abc'],
            'negative limit' => ['--limit=-1'],
            'pause not numeric' => ['--pause-ms=x'],
            'bare value' => ['force'],
        ];
    }
}

/**
 * Database tests for the backfill script entry point (fake transport only).
 *
 * **Validates: Requirements 3.9, 3.10**
 *
 * @group db
 */
final class EmbeddingBackfillScriptDbTest extends CreditTestCase
{
    private const DIMS = 128;
    private const KEY = 'TEST-KEY-not-real';

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'GEMINI_EMBEDDING_DIMENSIONS'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=' . self::KEY);
        putenv('GEMINI_EMBEDDING_DIMENSIONS=' . self::DIMS);
        config_reset();
        $this->calls = 0;
    }

    protected function tearDown(): void
    {
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    private function transport(): callable
    {
        $vector = [];
        for ($i = 0; $i < self::DIMS; $i++) {
            $vector[] = ($i % 7 + 1) / 10;
        }
        return function () use ($vector): array {
            $this->calls++;
            return ['status' => 200, 'body' => json_encode(['embedding' => ['values' => $vector]]), 'error' => null];
        };
    }

    private function createExplainer(): int
    {
        $uid = $this->createUser(0);
        $slug = 'bf-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'Backfill ' . $slug, 'published', $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, 'eli12', 'A summary.', 'A body.']);
        return $id;
    }

    private function publishedCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM xit_explainers WHERE status = 'published'")->fetchColumn();
    }

    /** @param list<string> $args @return array{int,list<string>} */
    private function runBackfill(array $args): array
    {
        $lines = [];
        $code = backfill_embeddings_main(
            array_merge(['backfill-embeddings.php'], $args),
            fn(): PDO => $this->pdo,
            $this->transport(),
            function (string $l) use (&$lines): void {
                $lines[] = $l;
            },
            'cli',
            static function (int $ms): void {
            }
        );
        return [$code, $lines];
    }

    public function testSecondRunWithoutForceMakesNoGeminiCallAndForceReEmbeds(): void
    {
        $this->createExplainer();
        $this->createExplainer();
        $total = $this->publishedCount();

        [$code1, $out1] = $this->runBackfill(['--pause-ms=0']);
        $this->assertSame(0, $code1);
        $this->assertSame($total, $this->calls);
        $this->assertSame(["processed=$total failed=0 skipped=0"], $out1);

        $this->calls = 0;
        [$code2, $out2] = $this->runBackfill(['--pause-ms=0']);
        $this->assertSame(0, $code2);
        $this->assertSame(0, $this->calls);
        $this->assertSame(["processed=0 failed=0 skipped=$total"], $out2);

        $this->calls = 0;
        [$code3, $out3] = $this->runBackfill(['--force', '--pause-ms=0']);
        $this->assertSame(0, $code3);
        $this->assertSame($total, $this->calls);
        $this->assertSame(["processed=$total failed=0 skipped=0"], $out3);
    }

    public function testLimitCapsCallsAndOutputNeverContainsApiKey(): void
    {
        $this->createExplainer();
        $this->createExplainer();

        [$code, $out] = $this->runBackfill(['--force', '--limit=1', '--pause-ms=0']);
        $this->assertSame(0, $code);
        $this->assertSame(1, $this->calls);
        $this->assertSame(['processed=1 failed=0 skipped=0'], $out);
        $this->assertStringNotContainsString(self::KEY, implode("\n", $out));
    }

    public function testFailuresGiveExit1AndCountsOnly(): void
    {
        $this->createExplainer();
        $lines = [];
        $code = backfill_embeddings_main(
            ['backfill-embeddings.php', '--limit=1', '--pause-ms=0'],
            fn(): PDO => $this->pdo,
            static fn(): array => ['status' => 0, 'body' => null, 'error' => self::KEY],
            function (string $l) use (&$lines): void {
                $lines[] = $l;
            },
            'cli',
            static function (int $ms): void {
            }
        );
        $this->assertSame(1, $code);
        $this->assertSame(['processed=0 failed=1 skipped=0'], $lines);
        $this->assertStringNotContainsString(self::KEY, implode("\n", $lines));
    }
}
