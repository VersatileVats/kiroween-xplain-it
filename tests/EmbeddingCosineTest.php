<?php
declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 7: Cosine similarity is bounded, symmetric and scale invariant
 *
 * **Validates: Requirements 17.3**
 */
final class EmbeddingCosineTest extends TestCase
{
    use TestTrait;

    /** @return array<int,float> */
    private function vec(int $dims, int $seed): array
    {
        mt_srand($seed);
        $v = [];
        for ($i = 0; $i < $dims; $i++) {
            $v[] = mt_rand(-1000000, 1000000) / 100000;
        }
        // Guarantee non-zero.
        $v[0] = ($v[0] === 0.0) ? 1.0 : $v[0];
        return $v;
    }

    public function testBoundedSymmetricAndScaleInvariant(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(1, 64),
                Generators::choose(0, 1000000),
                Generators::choose(0, 1000000),
                Generators::choose(1, 10000)
            )
            ->then(function (int $dims, int $s1, int $s2, int $kInt): void {
                $a = $this->vec($dims, $s1);
                $b = $this->vec($dims, $s2 + 7);
                $k = $kInt / 100.0; // positive scalar 0.01..100

                $ab = embedding_cosine($a, $b);
                $ba = embedding_cosine($b, $a);
                $this->assertNotNull($ab);
                $this->assertNotNull($ba);
                $this->assertGreaterThanOrEqual(-1.0, $ab);
                $this->assertLessThanOrEqual(1.0, $ab);
                $this->assertEqualsWithDelta($ab, $ba, 1e-9);

                $scaled = array_map(static fn(float $x): float => $x * $k, $a);
                $ka = embedding_cosine($scaled, $b);
                $this->assertNotNull($ka);
                $this->assertEqualsWithDelta($ab, $ka, 1e-9);
            });
    }

    public function testNullForZeroVectorOrLengthMismatch(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::choose(1, 64),
                Generators::choose(0, 1000000),
                Generators::choose(1, 10)
            )
            ->then(function (int $dims, int $seed, int $extra): void {
                $a = $this->vec($dims, $seed);
                $zero = array_fill(0, $dims, 0.0);
                $this->assertNull(embedding_cosine($a, $zero));
                $this->assertNull(embedding_cosine($zero, $a));
                $longer = array_merge($a, array_fill(0, $extra, 1.0));
                $this->assertNull(embedding_cosine($a, $longer));
            });
    }
}
