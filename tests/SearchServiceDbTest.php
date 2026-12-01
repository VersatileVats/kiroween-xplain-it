<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * DB-backed cases; skipped when TEST_DB_DSN is unset.
 *
 * Validates: Requirements 9.8, 9.9, 10.10, 18.5
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class SearchServiceDbTest extends CreditTestCase
{
    private function addExplainer(string $title, string $summary, array $tags = [], string $status = 'published'): int
    {
        $uid = $this->createUser();
        $slug = 'srch-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, $title, $status, $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, 'eli12', $summary, 'body']);
        foreach ($tags as $tag) {
            $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')->execute([$id, $tag]);
        }
        return $id;
    }

    public function testLikeWildcardsMatchLiterally(): void
    {
        $lit = $this->addExplainer('zq%x literal', 'sum');
        $other = $this->addExplainer('zqAAx other', 'sum');
        $ids = array_column(search_direct($this->pdo, 'zq%x'), 'id');
        $this->assertContains($lit, $ids);
        $this->assertNotContains($other, $ids);

        $under = $this->addExplainer('zq_y literal', 'sum');
        $other2 = $this->addExplainer('zqBy other', 'sum');
        $ids = array_column(search_direct($this->pdo, 'zq_y'), 'id');
        $this->assertContains($under, $ids);
        $this->assertNotContains($other2, $ids);
    }

    public function testDirectResultsOrderedByCategoryThenTitle(): void
    {
        $sub = $this->addExplainer('A zorblax study', 'x');
        $exact = $this->addExplainer('zorblax', 'x');
        $prefix = $this->addExplainer('zorblax basics', 'x');
        $summ = $this->addExplainer('Unrelated', 'about zorblax');
        $this->addExplainer('Draft zorblax', 'x', [], 'draft');

        $items = search_direct($this->pdo, 'zorblax');
        $this->assertSame([$exact, $prefix, $sub, $summ], array_column($items, 'id'));
        $this->assertSame([5, 4, 3, 1], array_column($items, 'category'));
    }

    public function testEmptyResultsWhenEmbeddingFails(): void
    {
        // Embedding fixture: one published explainer with a stored vector, so the fallback runs.
        $prevKey = getenv('GEMINI_API_KEY');
        $prevDims = getenv('GEMINI_EMBEDDING_DIMENSIONS');
        putenv('GEMINI_API_KEY=TEST-KEY-not-real');
        putenv('GEMINI_EMBEDDING_DIMENSIONS=128');
        config_reset();
        try {
            $id = $this->addExplainer('Something else', 'unrelated');
            $this->pdo->prepare('UPDATE xit_explainers SET embedding_json = ? WHERE id = ?')
                ->execute([embedding_encode(array_pad([1.0], 128, 0.0)), $id]);
            $t = static fn(): array => ['status' => 500, 'body' => null, 'error' => null];

            $r = search_run($this->pdo, 'qqzzxxnomatch', 'db-test-' . bin2hex(random_bytes(4)), $t);

            $this->assertSame([], $r['results']);
            $this->assertFalse($r['has_existing_match']);
            $this->assertSame('unavailable', $r['ai_status']);
        } finally {
            putenv($prevKey === false ? 'GEMINI_API_KEY' : 'GEMINI_API_KEY=' . $prevKey);
            putenv($prevDims === false ? 'GEMINI_EMBEDDING_DIMENSIONS' : 'GEMINI_EMBEDDING_DIMENSIONS=' . $prevDims);
            config_reset();
        }
    }
}
