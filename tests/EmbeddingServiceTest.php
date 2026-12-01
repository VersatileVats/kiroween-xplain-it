<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/gemini_client.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Unit tests for embedding_document_text (pure, no database).
 *
 * **Validates: Requirements 3.2**
 */
final class EmbeddingServiceTest extends TestCase
{
    public function testShortTextIsNotTruncatedAndIncludesAllParts(): void
    {
        $text = embedding_document_text('Title', ['b', ' ', 'a'], 'Summary', 'Body');
        $this->assertSame("Title\nTags: b, a\nSummary\nBody", $text);
    }

    public function testExactly2000CharsIsKept(): void
    {
        // 'ab' + "\n" + 1997 chars = 2000
        $text = embedding_document_text('ab', [], '', str_repeat('é', 1997));
        $this->assertSame(2000, mb_strlen($text, 'UTF-8'));
        $this->assertStringEndsWith('é', $text);
    }

    public function testOver2000CharsIsCutAt2000WithoutBreakingMultibyte(): void
    {
        $text = embedding_document_text('ab', [], '', str_repeat('é', 1998));
        $this->assertSame(2000, mb_strlen($text, 'UTF-8'));
        $this->assertSame(str_repeat('é', 1997), mb_substr($text, 3, null, 'UTF-8'));

        $emoji = embedding_document_text('t', ['x'], 'sum', str_repeat('😀', 5000));
        $this->assertSame(2000, mb_strlen($emoji, 'UTF-8'));
        $this->assertSame(1, preg_match('//u', $emoji));
    }
}

/**
 * Tests for embedding_for_explainer against MySQL with fake transports only.
 *
 * **Validates: Requirements 3.2, 3.6**
 *
 * @group db
 */
final class EmbeddingForExplainerDbTest extends CreditTestCase
{
    private const DIMS = 128;

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $calls = 0;
    /** @var list<string> */
    private array $requestBodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'GEMINI_EMBEDDING_DIMENSIONS'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=TEST-KEY-not-real');
        putenv('GEMINI_EMBEDDING_DIMENSIONS=' . self::DIMS);
        config_reset();
        $this->calls = 0;
        $this->requestBodies = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    /** @return list<float> */
    private function vector(): array
    {
        $v = [];
        for ($i = 0; $i < self::DIMS; $i++) {
            $v[] = ($i % 7 + 1) / 10;
        }
        return $v;
    }

    /** Transport contract: fn(url, headers, body, timeout, maxBytes): {status, body, error}. */
    private function okTransport(array $vector): callable
    {
        return function (string $url, array $headers, string $body, int $timeout, int $maxBytes) use ($vector): array {
            $this->calls++;
            $this->requestBodies[] = $body;
            return ['status' => 200, 'body' => json_encode(['embedding' => ['values' => $vector]]), 'error' => null];
        };
    }

    private function failingTransport(): callable
    {
        return function (): array {
            $this->calls++;
            return ['status' => 0, 'body' => null, 'error' => 'transport'];
        };
    }

    private function createExplainer(string $status = 'published'): int
    {
        $uid = $this->createUser(0);
        $slug = 'emb-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'Embedding Title ' . $slug, $status, $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, 'eli12', 'A summary.', 'A body of text.']);
        $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')
            ->execute([$id, 'alpha']);
        return $id;
    }

    private function embeddingOf(int $id): ?string
    {
        $stmt = $this->pdo->prepare('SELECT embedding_json FROM xit_explainers WHERE id = ?');
        $stmt->execute([$id]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (string) $v;
    }

    public function testSuccessStoresEmbeddingJson(): void
    {
        $id = $this->createExplainer();
        $vector = $this->vector();

        $this->assertTrue(embedding_for_explainer($this->pdo, $id, $this->okTransport($vector)));

        $this->assertSame(1, $this->calls);
        $this->assertStringContainsString('RETRIEVAL_DOCUMENT', $this->requestBodies[0]);
        $this->assertStringNotContainsString('TEST-KEY-not-real', $this->requestBodies[0]);
        $stored = embedding_decode((string) $this->embeddingOf($id), self::DIMS);
        $this->assertNotNull($stored);
        $this->assertCount(self::DIMS, $stored);
        foreach ($vector as $i => $x) {
            $this->assertEqualsWithDelta($x, $stored[$i], 1e-6);
        }
    }

    public function testTransportFailureReturnsFalseAndLeavesRowUnchanged(): void
    {
        $id = $this->createExplainer();

        $this->assertFalse(embedding_for_explainer($this->pdo, $id, $this->failingTransport()));

        $this->assertSame(1, $this->calls);
        $this->assertNull($this->embeddingOf($id));
    }

    public function testInvalidVectorReturnsFalseAndLeavesRowUnchanged(): void
    {
        $id = $this->createExplainer();

        $this->assertFalse(embedding_for_explainer($this->pdo, $id, $this->okTransport([0.1, 0.2, 0.3])));
        $this->assertNull($this->embeddingOf($id));

        $this->assertFalse(embedding_for_explainer($this->pdo, $id, $this->okTransport(array_fill(0, self::DIMS, 'x'))));
        $this->assertNull($this->embeddingOf($id));
    }

    public function testInvalidVectorKeepsPreviousEmbedding(): void
    {
        $id = $this->createExplainer();
        $this->assertTrue(embedding_for_explainer($this->pdo, $id, $this->okTransport($this->vector())));
        $before = $this->embeddingOf($id);

        $this->assertFalse(embedding_for_explainer($this->pdo, $id, $this->okTransport([1.0])));
        $this->assertSame($before, $this->embeddingOf($id));
    }

    public function testMissingOrUnpublishedExplainerReturnsFalseWithoutCallingGemini(): void
    {
        $this->assertFalse(embedding_for_explainer($this->pdo, 2147483000, $this->okTransport($this->vector())));
        $this->assertSame(0, $this->calls);

        $draft = $this->createExplainer('draft');
        $this->assertFalse(embedding_for_explainer($this->pdo, $draft, $this->okTransport($this->vector())));
        $this->assertSame(0, $this->calls);
        $this->assertNull($this->embeddingOf($draft));
    }
}
