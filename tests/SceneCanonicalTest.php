<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 3: Scene canonicalization is idempotent and contiguous
 *
 * **Validates: Requirements 5.7**
 */
final class SceneCanonicalTest extends TestCase
{
    use TestTrait;

    private const THEMES = ['amber', 'lime', 'coral', 'cyan'];

    /**
     * Build an accepted scene list: 5 scenes, durations in hundredths (5.40-6.60 s,
     * so the total is always within 27-33 s), starts jittered within the tolerance.
     *
     * @param list<int> $durations hundredths of a second
     * @param list<int> $jitters   hundredths in [-10, 10]
     * @param list<int> $themes
     */
    private function build(array $durations, array $jitters, array $themes): array
    {
        $scenes = [];
        $expected = 0.0;
        foreach ($durations as $i => $d) {
            $duration = $d / 100;
            $scenes[] = [
                'start' => max(0.0, $expected + $jitters[$i] / 100),
                'duration' => $duration,
                'heading' => 'Heading ' . $i,
                'text' => 'Some text ' . $i,
                'items' => ['one', 'two'],
                'theme' => self::THEMES[$themes[$i]],
            ];
            $expected += $duration;
        }
        return $scenes;
    }

    public function testCanonicalizationIsIdempotentAndContiguous(): void
    {
        $this->limitTo(100)
            ->forAll(
                Generators::vector(5, Generators::choose(540, 660)),
                Generators::vector(5, Generators::choose(-10, 10)),
                Generators::vector(5, Generators::choose(0, 3))
            )
            ->then(function (array $durations, array $jitters, array $themes): void {
                // The first scene must start at 0 within tolerance; never negative.
                $scenes = $this->build($durations, $jitters, $themes);

                $once = generator_validate_scenes($scenes);
                $twice = generator_validate_scenes($once);

                // Idempotent.
                $this->assertSame($once, $twice);

                // Contiguous: start equals the running sum of preceding durations, one decimal.
                $sum = 0.0;
                foreach ($once as $scene) {
                    $this->assertSame(['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt', 'image_url'], array_keys($scene));
                    $this->assertNull($scene['image_prompt']);
                    $this->assertNull($scene['image_url']);
                    $this->assertEqualsWithDelta(round($sum, 1), $scene['start'], 1e-9);
                    $this->assertSame(round($scene['start'], 1), $scene['start']);
                    $this->assertSame(round($scene['duration'], 1), $scene['duration']);
                    $sum += $scene['duration'];
                }
            });
    }
}
