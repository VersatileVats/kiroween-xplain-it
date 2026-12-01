<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * DB-backed lens filter checks; skipped when TEST_DB_DSN is unset.
 *
 * Property 10: the lens filter returns an ordered subset of the unfiltered
 * results, every item has the requested lens, and has_existing_match
 * (and total_matches) do not change. An invalid lens is rejected with 400.
 *
 * Validates: Requirements 16.10
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class SearchLensFilterDbTest extends CreditTestCase
{
    private const LENSES = ['eli12', 'visual_analogy', 'technical_deep_dive'];

    /** AI transport that always fails, so results come from direct matching only. */
    private function failingTransport(): callable
    {
        return static fn(): array => ['status' => 500, 'body' => null, 'error' => null];
    }

    private function addExplainer(string $title, string $lens): int
    {
        $uid = $this->createUser();
        $slug = 'lens-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, $title, 'published', $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, $lens, 'summary', 'body']);
        return $id;
    }

    private function runSearch(string $query, ?string $lens): array
    {
        return search_run($this->pdo, $query, 'lens-test-' . bin2hex(random_bytes(4)), $this->failingTransport(), $lens);
    }

    public function testFilterReturnsOrderedSubsetOfRequestedLensAndKeepsExistingMatch(): void
    {
        for ($iter = 0; $iter < 20; $iter++) {
            $token = 'lensq' . bin2hex(random_bytes(5));
            $count = random_int(3, 9);
            for ($i = 0; $i < $count; $i++) {
                $this->addExplainer($token . ' item ' . $i, self::LENSES[random_int(0, 2)]);
            }

            $unfiltered = $this->runSearch($token, null);
            $this->assertTrue($unfiltered['has_existing_match']);
            $this->assertSame($count, $unfiltered['total_matches']);
            $unfilteredIds = array_column($unfiltered['results'], 'id');

            foreach (self::LENSES as $lens) {
                $filtered = $this->runSearch($token, $lens);

                $expected = array_values(array_map(
                    static fn(array $r): int => (int) $r['id'],
                    array_filter($unfiltered['results'], static fn(array $r): bool => $r['lens'] === $lens)
                ));
                $ids = array_column($filtered['results'], 'id');

                // Ordered subset: same relative order as the unfiltered list.
                $this->assertSame($expected, $ids);
                $this->assertSame($ids, array_values(array_intersect($unfilteredIds, $ids)));
                foreach ($filtered['results'] as $item) {
                    $this->assertSame($lens, $item['lens']);
                }

                // The filter never changes the unfiltered match facts.
                $this->assertSame($unfiltered['has_existing_match'], $filtered['has_existing_match']);
                $this->assertSame($unfiltered['total_matches'], $filtered['total_matches']);
            }
        }
    }

    public function testHasExistingMatchStaysTrueWhenNoItemHasTheLens(): void
    {
        $token = 'lensonly' . bin2hex(random_bytes(5));
        $this->addExplainer($token . ' a', 'eli12');
        $this->addExplainer($token . ' b', 'eli12');

        $r = $this->runSearch($token, 'technical_deep_dive');
        $this->assertSame([], $r['results']);
        $this->assertTrue($r['has_existing_match']);
        $this->assertSame(2, $r['total_matches']);
    }

    public function testFilterAppliesBeforeTwentyItemCap(): void
    {
        $token = 'lenscap' . bin2hex(random_bytes(5));
        // 'A' titles sort ahead of 'Z' titles, so unfiltered top 20 hold only visual_analogy.
        for ($i = 0; $i < 20; $i++) {
            $this->addExplainer($token . ' A' . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'visual_analogy');
        }
        $eli = [];
        for ($i = 0; $i < 3; $i++) {
            $eli[] = $this->addExplainer($token . ' Z' . $i, 'eli12');
        }

        $unfiltered = $this->runSearch($token, null);
        $this->assertCount(20, $unfiltered['results']);
        $this->assertSame(23, $unfiltered['total_matches']);

        $filtered = $this->runSearch($token, 'eli12');
        $this->assertSame($eli, array_column($filtered['results'], 'id'));
        $this->assertTrue($filtered['has_existing_match']);
        $this->assertSame(23, $filtered['total_matches']);
    }

    public function testInvalidLensIsRejectedWith400(): void
    {
        foreach (['bogus', '', 'ELI12', 'eli12 '] as $bad) {
            try {
                $this->runSearch('anything', $bad);
                $this->fail('Expected ApiError for lens ' . var_export($bad, true));
            } catch (ApiError $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        }
    }
}
