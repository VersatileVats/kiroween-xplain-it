<?php
declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 8: Semantic ranking keeps only
 * matches at or above the threshold, ordered and capped
 *
 * **Validates: Requirements 4.5, 17.3**
 */
final class EmbeddingRankTest extends TestCase
{
    use TestTrait;

    /**
     * Small integer vectors and few titles make score and title ties likely.
     *
     * @return array{0:list<int>,1:list<array<string,mixed>>}
     */
    private function build(int $seed, int $dims, int $count): array
    {
        mt_srand($seed);
        $titles = ['alpha', 'beta', 'gamma'];
        $query = [];
        for ($i = 0; $i < $dims; $i++) {
            $query[] = mt_rand(-2, 2);
        }
        if (count(array_filter($query)) === 0) {
            $query[0] = 1;
        }
        $candidates = [];
        for ($id = 1; $id <= $count; $id++) {
            $vec = [];
            for ($i = 0; $i < $dims; $i++) {
                $vec[] = mt_rand(-2, 2);
            }
            $candidates[] = [
                'id' => $id,
                'title' => $titles[mt_rand(0, 2)],
                'vector' => $vec,
            ];
        }
        return [$query, $candidates];
    }

    public function testRankKeepsOnlyThresholdMatchesOrderedCappedAndOrderIndependent(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(0, 1000000),
                Generators::choose(1, 4),
                Generators::choose(0, 25),
                Generators::choose(-10, 10),
                Generators::choose(0, 30)
            )
            ->then(function (int $seed, int $dims, int $count, int $thr10, int $limit): void {
                [$query, $candidates] = $this->build($seed, $dims, $count);
                $threshold = $thr10 / 10.0;

                $result = embedding_rank($query, $candidates, $threshold, $limit);

                // Capped.
                $this->assertLessThanOrEqual($limit, count($result));

                // Expected set of qualifying ids, computed independently.
                $qualifying = [];
                foreach ($candidates as $c) {
                    $s = embedding_cosine($query, $c['vector']);
                    if ($s !== null && $s >= $threshold) {
                        $qualifying[$c['id']] = $s;
                    }
                }
                $this->assertSame(min($limit, count($qualifying)), count($result));

                $prev = null;
                foreach ($result as $row) {
                    $this->assertArrayHasKey($row['id'], $qualifying);
                    $this->assertGreaterThanOrEqual($threshold, $row['score']);
                    $this->assertArrayNotHasKey('vector', $row);
                    if ($prev !== null) {
                        $cmp = [-$prev['score'], $prev['title'], $prev['id']]
                            <=> [-$row['score'], $row['title'], $row['id']];
                        $this->assertLessThan(0, $cmp, 'rows must be strictly ordered by score desc, title, id');
                    }
                    $prev = $row;
                }

                // Result is the top of the full ranking and independent of input order.
                $shuffled = $candidates;
                mt_srand($seed + 1);
                shuffle($shuffled);
                $this->assertSame($result, embedding_rank($query, $shuffled, $threshold, $limit));
                $this->assertSame($result, embedding_rank($query, array_reverse($candidates), $threshold, $limit));
            });
    }
}
