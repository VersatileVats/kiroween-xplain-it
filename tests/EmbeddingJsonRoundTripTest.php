<?php
declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Round-trip of embedding_encode / embedding_decode.
 *
 * **Validates: Requirements 17.4**
 */
final class EmbeddingJsonRoundTripTest extends TestCase
{
    use TestTrait;

    public function testDecodedValuesMatchOriginalsWithinRounding(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(1, 64), Generators::choose(0, 1000000))
            ->then(function (int $dims, int $seed): void {
                mt_srand($seed);
                $vec = [];
                for ($i = 0; $i < $dims; $i++) {
                    $vec[] = (mt_rand(-1000000, 1000000) / 1000000) * (mt_rand(0, 1) ? 1.0 : 0.001234567);
                }
                $decoded = embedding_decode(embedding_encode($vec), $dims);
                $this->assertNotNull($decoded);
                $this->assertCount($dims, $decoded);
                foreach ($vec as $i => $x) {
                    $this->assertEqualsWithDelta($x, $decoded[$i], 1e-6);
                }
            });
    }

    public function testWrongDimsDecodesToNull(): void
    {
        $this->limitTo(50)
            ->forAll(Generators::choose(1, 64), Generators::choose(1, 5))
            ->then(function (int $dims, int $delta): void {
                $vec = array_fill(0, $dims, 0.5);
                $json = embedding_encode($vec);
                $this->assertNull(embedding_decode($json, $dims + $delta));
                $this->assertNull(embedding_decode($json, max(0, $dims - $delta)));
            });
    }

    public function testMalformedInputDecodesToNull(): void
    {
        $this->assertNull(embedding_decode(null, 3));
        $this->assertNull(embedding_decode('', 3));
        $this->assertNull(embedding_decode('not json', 3));
        $this->assertNull(embedding_decode('{"a":1,"b":2,"c":3}', 3));
        $this->assertNull(embedding_decode('[1,"x",3]', 3));
    }
}
