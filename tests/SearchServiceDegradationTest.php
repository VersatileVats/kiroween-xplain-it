<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * Embedding-fallback degradation: every ai_status value, the lens filter keeping unfiltered
 * match facts, and search never writing the credit ledger. Fake transports only; no network.
 * Dispatch rules (direct first, one call, payload privacy, ranking) live in SearchDispatchTest.
 *
 * Validates: Requirements 4.4, 4.8, 4.13
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class SearchServiceDegradationTest extends CreditTestCase
{
    private const DIMS = 128;

    /** @var array<string,string|false> */
    private array $prevEnv = [];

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
        // Isolate from any pre-existing embeddings (rolled back in tearDown).
        $this->pdo->exec('UPDATE xit_explainers SET embedding_json = NULL');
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

    private function vec(array $head): array
    {
        return array_pad($head, self::DIMS, 0.0);
    }

    private function addExplainer(string $title, ?array $vector, string $lens = 'eli12'): int
    {
        $uid = $this->createUser();
        $this->pdo->prepare(
            'INSERT INTO xit_explainers (slug, title, status, creator_user_id, embedding_json) VALUES (?, ?, \'published\', ?, ?)'
        )->execute([
            'deg-' . bin2hex(random_bytes(6)),
            $title,
            $uid,
            $vector === null ? null : embedding_encode($vector),
        ]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, \'sum\', \'body\')'
        )->execute([$id, $lens]);
        return $id;
    }

    private function bodyTransport(int $status, ?string $body): callable
    {
        return static fn(): array => ['status' => $status, 'body' => $body, 'error' => null];
    }

    private function okTransport(array $vector): callable
    {
        return $this->bodyTransport(200, json_encode(['embedding' => ['values' => $vector]]));
    }

    private function noMatchQuery(): string
    {
        return 'qzx' . bin2hex(random_bytes(6));
    }

    private function subject(): string
    {
        return 'deg-' . bin2hex(random_bytes(4));
    }

    private function ledgerRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM xit_credit_ledger')->fetchColumn();
    }

    /** Runs a no-direct-match search and asserts the empty, quiet outcome for the given status. */
    private function assertDegrades(callable $transport, string $expectedStatus): void
    {
        $this->addExplainer('Degrade ' . bin2hex(random_bytes(4)), $this->vec([1.0]));
        $before = $this->ledgerRows();

        $r = search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $transport);

        $this->assertSame($expectedStatus, $r['ai_status']);
        $this->assertSame([], $r['results']);
        $this->assertFalse($r['has_existing_match']);
        $this->assertSame(0, $r['total_matches']);
        $this->assertSame($before, $this->ledgerRows());
    }

    // ---- ai_status -------------------------------------------------------

    public function testSkippedWhenNoExplainerHasAnEmbedding(): void
    {
        $this->addExplainer('No embedding ' . bin2hex(random_bytes(4)), null);
        $called = false;
        $t = function () use (&$called): array {
            $called = true;
            return ['status' => 200, 'body' => '{}', 'error' => null];
        };

        $r = search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $t);

        $this->assertSame('skipped', $r['ai_status']);
        $this->assertFalse($called);
        $this->assertSame([], $r['results']);
    }

    public function testSkippedWhenDirectSearchMatches(): void
    {
        $token = 'degtok' . bin2hex(random_bytes(4));
        $id = $this->addExplainer('About ' . $token, $this->vec([1.0]));

        $r = search_run($this->pdo, $token, $this->subject(), $this->okTransport($this->vec([1.0])));

        $this->assertSame('skipped', $r['ai_status']);
        $this->assertContains($id, array_column($r['results'], 'id'));
    }

    public function testOkReportsSemanticMatches(): void
    {
        $id = $this->addExplainer('Semantic hit ' . bin2hex(random_bytes(4)), $this->vec([1.0]));

        $r = search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $this->okTransport($this->vec([1.0])));

        $this->assertSame('ok', $r['ai_status']);
        $this->assertContains($id, array_column($r['results'], 'id'));
        $this->assertTrue($r['has_existing_match']);
    }

    public function testOkWithNothingAboveThresholdIsEmpty(): void
    {
        $this->addExplainer('Orthogonal ' . bin2hex(random_bytes(4)), $this->vec([0.0, 1.0]));

        $r = search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $this->okTransport($this->vec([1.0])));

        $this->assertSame('ok', $r['ai_status']);
        $this->assertSame([], $r['results']);
        $this->assertFalse($r['has_existing_match']);
    }

    public function testRateLimitedWhenLocalLimiterIsExhausted(): void
    {
        $this->addExplainer('Limited ' . bin2hex(random_bytes(4)), $this->vec([1.0]));
        $subject = $this->subject();
        for ($i = 0; $i < 10; $i++) {
            $this->assertTrue(rate_limit_take($this->pdo, 'emb:' . $subject, 10, 60));
        }
        $before = $this->ledgerRows();

        $r = search_run($this->pdo, $this->noMatchQuery(), $subject, $this->okTransport($this->vec([1.0])));

        $this->assertSame('rate_limited', $r['ai_status']);
        $this->assertSame([], $r['results']);
        $this->assertSame($before, $this->ledgerRows());
    }

    public function testRateLimitedWhenUpstreamReturns429(): void
    {
        $this->assertDegrades($this->bodyTransport(429, null), 'rate_limited');
    }

    public function testUnavailableOnHttpErrorAndTransportError(): void
    {
        $this->assertDegrades($this->bodyTransport(500, null), 'unavailable');
        $this->assertDegrades(static fn(): array => ['status' => 0, 'body' => null, 'error' => 'timeout'], 'unavailable');
    }

    public function testUnavailableWhenTransportThrows(): void
    {
        $this->assertDegrades(static function (): array {
            throw new RuntimeException('boom');
        }, 'unavailable');
    }

    public function testInvalidResponseOnWrongLengthVector(): void
    {
        $this->assertDegrades($this->okTransport(array_fill(0, self::DIMS - 1, 0.5)), 'invalid_response');
        $this->assertDegrades($this->okTransport(array_fill(0, self::DIMS + 1, 0.5)), 'invalid_response');
        $this->assertDegrades($this->okTransport([]), 'invalid_response');
    }

    public function testInvalidResponseOnNonNumericOrNonFiniteVector(): void
    {
        $bad = $this->vec([1.0]);
        $bad[3] = 'x';
        $this->assertDegrades($this->okTransport($bad), 'invalid_response');
    }

    public function testInvalidResponseOnMalformedBody(): void
    {
        $this->assertDegrades($this->bodyTransport(200, 'not json'), 'invalid_response');
        $this->assertDegrades($this->bodyTransport(200, json_encode(['embedding' => []])), 'invalid_response');
        $this->assertDegrades($this->bodyTransport(200, json_encode(['embedding' => ['values' => 'nope']])), 'invalid_response');
        $this->assertDegrades($this->bodyTransport(200, json_encode(['other' => 1])), 'invalid_response');
    }

    // ---- lens filter -----------------------------------------------------

    public function testLensFilterKeepsMatchFactsFromUnfilteredSemanticList(): void
    {
        $eli = $this->addExplainer('Lens eli ' . bin2hex(random_bytes(4)), $this->vec([1.0]), 'eli12');
        $this->addExplainer('Lens tech ' . bin2hex(random_bytes(4)), $this->vec([1.0]), 'technical_deep_dive');
        $query = $this->noMatchQuery();
        $t = $this->okTransport($this->vec([1.0]));

        $unfiltered = search_run($this->pdo, $query, $this->subject(), $t);
        $filtered = search_run($this->pdo, $query, $this->subject(), $t, 'eli12');
        $none = search_run($this->pdo, $query, $this->subject(), $t, 'visual_analogy');

        $this->assertSame(2, $unfiltered['total_matches']);
        $this->assertSame([$eli], array_column($filtered['results'], 'id'));
        $this->assertSame('ok', $filtered['ai_status']);
        $this->assertTrue($filtered['has_existing_match']);
        $this->assertSame(2, $filtered['total_matches']);

        $this->assertSame([], $none['results']);
        $this->assertTrue($none['has_existing_match']);
        $this->assertSame(2, $none['total_matches']);
    }

    // ---- ledger ----------------------------------------------------------

    public function testSearchNeverWritesLedgerRowsOnAnyPath(): void
    {
        $token = 'ledtok' . bin2hex(random_bytes(4));
        $this->addExplainer('Ledger ' . $token, $this->vec([1.0]));
        $before = $this->ledgerRows();

        search_run($this->pdo, $token, $this->subject(), $this->okTransport($this->vec([1.0])));
        search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $this->okTransport($this->vec([1.0])));
        search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $this->bodyTransport(500, null));
        search_run($this->pdo, $this->noMatchQuery(), $this->subject(), $this->bodyTransport(429, null));
        search_run($this->pdo, '', $this->subject(), $this->okTransport($this->vec([1.0])));

        $this->assertSame($before, $this->ledgerRows());
    }
}
