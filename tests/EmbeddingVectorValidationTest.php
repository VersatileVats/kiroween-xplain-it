<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 6: Embedding vector validation accepts exactly well-formed vectors
 *
 * **Validates: Requirements 3.4**
 */
final class EmbeddingVectorValidationTest extends TestCase
{
    use TestTrait;

    private function accepts(mixed $v, int $dims): bool
    {
        try {
            embedding_validate_vector($v, $dims);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /** Lists of exactly N finite numbers are accepted and returned as floats. */
    public function testAcceptsWellFormedVectors(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(1, 40), Generators::choose(-1000000, 1000000), Generators::choose(0, 1))
            ->then(function (int $dims, int $seed, int $useInts): void {
                $v = [];
                for ($i = 0; $i < $dims; $i++) {
                    $n = $seed + $i * 7;
                    $v[] = $useInts === 1 ? $n : $n / 1000.0;
                }
                $out = embedding_validate_vector($v, $dims);
                $this->assertCount($dims, $out);
                foreach ($out as $x) {
                    $this->assertIsFloat($x);
                }
            });
    }

    /** Any wrong length is rejected. */
    public function testRejectsWrongLength(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(1, 40), Generators::choose(0, 60))
            ->when(fn (int $dims, int $len) => $dims !== $len)
            ->then(function (int $dims, int $len): void {
                $this->assertFalse($this->accepts(array_fill(0, $len, 0.5), $dims));
            });
    }

    /** One NaN, infinite, or non-numeric entry makes the vector invalid. */
    public function testRejectsBadEntries(): void
    {
        $bad = [NAN, INF, -INF, '0.5', null, true, [], 'abc'];
        $this->limitTo(100)
            ->forAll(Generators::choose(1, 40), Generators::choose(0, 1000), Generators::choose(0, count($bad) - 1))
            ->then(function (int $dims, int $pos, int $badIdx) use ($bad): void {
                $v = array_fill(0, $dims, 0.25);
                $v[$pos % $dims] = $bad[$badIdx];
                $this->assertFalse($this->accepts($v, $dims));
            });
    }

    /** Non-list values (scalars, null, associative arrays) are rejected. */
    public function testRejectsNonLists(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(1, 20), Generators::string())
            ->then(function (int $dims, string $s): void {
                $this->assertFalse($this->accepts($s, $dims));
                $this->assertFalse($this->accepts($dims, $dims));
                $this->assertFalse($this->accepts(null, $dims));
                $assoc = array_fill(0, $dims, 1.0);
                $assoc['k'] = array_pop($assoc);
                $this->assertFalse($this->accepts($assoc, $dims));
                $gap = array_fill(0, $dims + 1, 1.0);
                unset($gap[0]);
                $this->assertFalse($this->accepts($gap, $dims));
            });
    }
}
