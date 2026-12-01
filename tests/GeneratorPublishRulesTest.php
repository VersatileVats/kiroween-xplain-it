<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';
require_once __DIR__ . '/../api/lib/media.php';

/**
 * generator_publish rules for video explainers.
 * Uses fake Gemini transports only; no network.
 *
 * **Validates: Requirements 9.1, 9.2, 9.3, 9.4, 3.5, 3.6**
 */
final class GeneratorPublishRulesTest extends CreditTestCase
{
    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $embedCalls = 0;
    /** @var list<string> narration files created by tests, removed in tearDown */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'NARRATION_ENABLED'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=TEST-KEY-not-real');
        putenv('NARRATION_ENABLED=false');
        config_reset();
        $this->embedCalls = 0;
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $rel) {
            media_delete($rel);
        }
        $this->files = [];
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    /** @return array{0:int,1:int} user id, draft id (draft has scenes, no media) */
    private function makeDraft(): array
    {
        $userId = $this->createUser(100);
        $title = 'Topic ' . bin2hex(random_bytes(6));
        $scenes = array_map(
            static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line.', 'items' => ['a', 'b'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'],
            range(0, 4)
        );
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'draft\', ?)')
            ->execute(['pub-' . bin2hex(random_bytes(6)), $title, $userId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body, video_script, scenes_json, narration_path, media_path)
             VALUES (?, 1, \'eli12\', ?, ?, ?, ?, NULL, NULL)'
        )->execute([
            $id,
            'A short summary of the topic that is long enough.',
            str_repeat('This is one sentence of the narration script. ', 8),
            str_repeat('This is one sentence of the narration script. ', 4),
            json_encode($scenes, JSON_THROW_ON_ERROR),
        ]);
        foreach (['alpha', 'beta', 'gamma'] as $tag) {
            $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')->execute([$id, $tag]);
        }
        return [$userId, $id];
    }

    private function setMedia(int $id): void
    {
        $this->pdo->prepare('UPDATE xit_explainer_versions SET media_path = ? WHERE explainer_id = ? AND version_number = 1')
            ->execute(['uploads/videos/' . bin2hex(random_bytes(8)) . '.webm', $id]);
    }

    private function makeLegacy(int $id): void
    {
        $this->pdo->prepare('UPDATE xit_explainer_versions SET video_script = NULL, scenes_json = NULL WHERE explainer_id = ?')
            ->execute([$id]);
    }

    private function okEmbedTransport(): callable
    {
        return function (): array {
            $this->embedCalls++;
            $values = array_fill(0, config_embedding_dimensions(), 0.5);
            return ['status' => 200, 'error' => null, 'body' => json_encode(['embedding' => ['values' => $values]])];
        };
    }

    private function failingEmbedTransport(): callable
    {
        return function (): array {
            $this->embedCalls++;
            return ['status' => 0, 'error' => 'timeout', 'body' => null];
        };
    }

    private function column(string $sql, int $id): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        $stmt->closeCursor();
        return $v;
    }

    private function statusOf(int $id): string
    {
        return (string) $this->column('SELECT status FROM xit_explainers WHERE id = ?', $id);
    }

    private function httpStatusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->getHttpStatus();
        }
        $this->fail('Expected ApiError');
    }

    // ---- tests -----------------------------------------------------------

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testScenesWithoutMediaReturns409AndStaysDraft(): void
    {
        [$userId, $id] = $this->makeDraft();

        $status = $this->httpStatusOf(fn () => generator_publish($this->pdo, $userId, $id, $this->okEmbedTransport()));

        $this->assertSame(409, $status);
        $this->assertSame('draft', $this->statusOf($id));
        $this->assertSame(0, $this->embedCalls);
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testPublishesAfterMediaPathIsSet(): void
    {
        [$userId, $id] = $this->makeDraft();
        $this->assertSame(409, $this->httpStatusOf(fn () => generator_publish($this->pdo, $userId, $id, $this->okEmbedTransport())));

        $this->setMedia($id);
        $out = generator_publish($this->pdo, $userId, $id, $this->okEmbedTransport());

        $this->assertSame('published', $out['status']);
        $this->assertTrue($out['has_video']);
        $this->assertSame('published', $this->statusOf($id));
        $this->assertNotNull($this->column('SELECT embedding_json FROM xit_explainers WHERE id = ?', $id));
        $this->assertSame(1, $this->embedCalls);
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testLegacyDraftWithoutScenesPublishesWithoutVideo(): void
    {
        [$userId, $id] = $this->makeDraft();
        $this->makeLegacy($id);

        $out = generator_publish($this->pdo, $userId, $id, $this->okEmbedTransport());

        $this->assertSame('published', $out['status']);
        $this->assertFalse($out['has_video']);
        $this->assertFalse($out['has_scenes']);
        $this->assertNull($out['media_path']);
        $this->assertSame('published', $this->statusOf($id));
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testDoublePublishIsIdempotentWithNoSecondEmbeddingCall(): void
    {
        [$userId, $id] = $this->makeDraft();
        $this->setMedia($id);
        $transport = $this->okEmbedTransport();

        $first = generator_publish($this->pdo, $userId, $id, $transport);
        $this->assertSame(1, $this->embedCalls);
        $stored = $this->column('SELECT embedding_json FROM xit_explainers WHERE id = ?', $id);
        $second = generator_publish($this->pdo, $userId, $id, $transport);

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->embedCalls, 'no second embedding call');
        $this->assertSame($stored, $this->column('SELECT embedding_json FROM xit_explainers WHERE id = ?', $id));
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testEmbeddingFailureStillPublishesWithNullEmbedding(): void
    {
        [$userId, $id] = $this->makeDraft();
        $this->setMedia($id);

        $out = generator_publish($this->pdo, $userId, $id, $this->failingEmbedTransport());

        $this->assertSame('published', $out['status']);
        $this->assertSame('published', $this->statusOf($id));
        $this->assertNull($this->column('SELECT embedding_json FROM xit_explainers WHERE id = ?', $id));
        $this->assertSame(1, $this->embedCalls);
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testPublishDeletesNarrationFileAndClearsPath(): void
    {
        [$userId, $id] = $this->makeDraft();
        $this->setMedia($id);
        $rel = media_store_narration(media_pcm_to_wav(str_repeat("\x00\x01", 500)));
        $this->files[] = $rel;
        $this->pdo->prepare('UPDATE xit_explainer_versions SET narration_path = ? WHERE explainer_id = ? AND version_number = 1')
            ->execute([$rel, $id]);
        $this->assertFileExists(media_web_root() . '/' . $rel);

        $out = generator_publish($this->pdo, $userId, $id, $this->okEmbedTransport());

        $this->assertSame('published', $out['status']);
        $this->assertFileDoesNotExist(media_web_root() . '/' . $rel);
        $this->assertNull($this->column('SELECT narration_path FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = 1', $id));
        $this->assertNull($out['narration_path']);
        $this->assertFalse($out['has_narration']);
    }

    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testForeignOrMissingExplainerReturns404(): void
    {
        [$owner, $id] = $this->makeDraft();
        $this->setMedia($id);
        $other = $this->createUser(100);

        $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $other, $id, $this->okEmbedTransport())));
        $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $owner, $id + 1000000, $this->okEmbedTransport())));
        $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $owner, 0, $this->okEmbedTransport())));
        $this->assertSame('draft', $this->statusOf($id));
        $this->assertSame(0, $this->embedCalls);
    }
}
