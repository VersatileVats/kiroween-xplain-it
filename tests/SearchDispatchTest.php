<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * search_run dispatch: direct SQL first (no Gemini), embedding fallback only on zero direct
 * matches, rate limiting, request body privacy, ranking, and quiet failure without ledger writes.
 * Uses fake embedding transports only; no network.
 *
 * Validates: Requirements 4.1, 4.2, 4.3, 4.7, 17.9
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class SearchDispatchTest extends CreditTestCase
{
    private const DIMS = 128;

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $calls = 0;
    /** @var list<string> */
    private array $payloads = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'GEMINI_EMBEDDING_DIMENSIONS', 'SEARCH_SIMILARITY_THRESHOLD'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=TEST-KEY-not-real');
        putenv('GEMINI_EMBEDDING_DIMENSIONS=' . self::DIMS);
        putenv('SEARCH_SIMILARITY_THRESHOLD=0.6');
        config_reset();
        $this->calls = 0;
        $this->payloads = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    /** @param array<int,float> $head leading components; the rest are zero */
    private function vec(array $head): array
    {
        return array_pad($head, self::DIMS, 0.0);
    }

    private function addExplainer(string $title, string $summary, ?array $vector): int
    {
        $uid = $this->createUser();
        $this->pdo->prepare(
            'INSERT INTO xit_explainers (slug, title, status, creator_user_id, embedding_json) VALUES (?, ?, \'published\', ?, ?)'
        )->execute([
            'disp-' . bin2hex(random_bytes(6)),
            $title,
            $uid,
            $vector === null ? null : embedding_encode($vector),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, \'eli12\', ?, \'body\')'
        )->execute([$id, $summary]);
        return $id;
    }

    /** Fake transport returning the given query vector and recording call count and payload. */
    private function okTransport(array $vector): callable
    {
        return function (string $url, array $headers, string $payload) use ($vector): array {
            $this->calls++;
            $this->payloads[] = $payload;
            return ['status' => 200, 'body' => json_encode(['embedding' => ['values' => $vector]]), 'error' => null];
        };
    }

    private function failTransport(): callable
    {
        return function (): array {
            $this->calls++;
            return ['status' => 500, 'body' => null, 'error' => null];
        };
    }

    private function totalLedgerRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM xit_credit_ledger')->fetchColumn();
    }

    private function noMatchQuery(): string
    {
        return 'qzx' . bin2hex(random_bytes(6));
    }

    // ---- tests -----------------------------------------------------------

    public function testDirectMatchMakesNoEmbeddingCall(): void
    {
        $token = 'zorbtok' . bin2hex(random_bytes(4));
        $id = $this->addExplainer('About ' . $token, 'sum', $this->vec([1.0]));

        $r = search_run($this->pdo, $token, 'subj-' . bin2hex(random_bytes(4)), $this->okTransport($this->vec([1.0])));

        $this->assertSame(0, $this->calls);
        $this->assertSame('skipped', $r['ai_status']);
        $this->assertContains($id, array_column($r['results'], 'id'));
        $this->assertTrue($r['has_existing_match']);
    }

    public function testZeroDirectMatchesMakesExactlyOneEmbeddingCall(): void
    {
        $this->addExplainer('Unrelated title ' . bin2hex(random_bytes(4)), 'sum', $this->vec([1.0]));

        $r = search_run($this->pdo, $this->noMatchQuery(), 'subj-' . bin2hex(random_bytes(4)), $this->okTransport($this->vec([1.0])));

        $this->assertSame(1, $this->calls);
        $this->assertSame('ok', $r['ai_status']);
    }

    public function testRateLimitedSubjectMakesNoEmbeddingCall(): void
    {
        $this->addExplainer('Rate limit subject ' . bin2hex(random_bytes(4)), 'sum', $this->vec([1.0]));
        $subject = 'subj-' . bin2hex(random_bytes(4));
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(rate_limit_take($this->pdo, 'emb:' . $subject, 10, 60));
        }

        $r = search_run($this->pdo, $this->noMatchQuery(), $subject, $this->okTransport($this->vec([1.0])));

        $this->assertSame(0, $this->calls);
        $this->assertSame('rate_limited', $r['ai_status']);
        $this->assertSame([], $r['results']);
        $this->assertFalse($r['has_existing_match']);
    }

    public function testEmbeddingRequestContainsOnlyQueryText(): void
    {
        $title = 'Secrettitle' . bin2hex(random_bytes(4));
        $summary = 'Secretsummary' . bin2hex(random_bytes(4));
        $this->addExplainer($title, $summary, $this->vec([1.0]));
        $query = $this->noMatchQuery();

        search_run($this->pdo, $query, 'subj-' . bin2hex(random_bytes(4)), $this->okTransport($this->vec([1.0])));

        $this->assertCount(1, $this->payloads);
        $payload = $this->payloads[0];
        $decoded = json_decode($payload, true);
        $this->assertSame([['text' => $query]], $decoded['content']['parts']);
        $this->assertStringNotContainsString($title, $payload);
        $this->assertStringNotContainsString($summary, $payload);
    }

    public function testResultsAboveThresholdAreRanked(): void
    {
        $best = $this->addExplainer('Rank best ' . bin2hex(random_bytes(4)), 'sum', $this->vec([1.0]));
        $good = $this->addExplainer('Rank good ' . bin2hex(random_bytes(4)), 'sum', $this->vec([0.8, 0.6]));
        $far = $this->addExplainer('Rank far ' . bin2hex(random_bytes(4)), 'sum', $this->vec([0.0, 1.0]));

        $r = search_run($this->pdo, $this->noMatchQuery(), 'subj-' . bin2hex(random_bytes(4)), $this->okTransport($this->vec([1.0])));

        $this->assertSame('ok', $r['ai_status']);
        $ids = array_column($r['results'], 'id');
        $this->assertNotContains($far, $ids);
        $mine = array_values(array_filter($ids, static fn(int $i): bool => $i === $best || $i === $good));
        $this->assertSame([$best, $good], $mine);
        foreach ($r['results'] as $item) {
            $this->assertSame('semantic', $item['source']);
            $this->assertGreaterThanOrEqual(0.6, $item['score']);
        }
        $scores = array_column($r['results'], 'score');
        $sorted = $scores;
        rsort($sorted);
        $this->assertSame($sorted, $scores);
    }

    public function testFailedEmbedReturnsEmptyUnavailableAndNoLedgerRow(): void
    {
        $this->addExplainer('Fail embed ' . bin2hex(random_bytes(4)), 'sum', $this->vec([1.0]));
        $before = $this->totalLedgerRows();

        $r = search_run($this->pdo, $this->noMatchQuery(), 'subj-' . bin2hex(random_bytes(4)), $this->failTransport());

        $this->assertSame(1, $this->calls);
        $this->assertSame([], $r['results']);
        $this->assertSame('unavailable', $r['ai_status']);
        $this->assertFalse($r['has_existing_match']);
        $this->assertSame($before, $this->totalLedgerRows());
    }
}
