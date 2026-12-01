<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 2: Scene timing acceptance
 *
 * For structurally valid scenes (count, duration, text, theme), the list is accepted
 * if and only if: the first start is within 0.2 of 0, every later start equals the
 * previous start + previous duration within 0.2, and the total duration is 27.0 to 33.0.
 *
 * **Validates: Requirements 5.6**
 */
final class SceneTimingTest extends TestCase
{
    use TestTrait;

    /**
     * Build scenes from integer tenths so the oracle is exact.
     *
     * @param list<int> $durTenths   duration of each scene in tenths of a second
     * @param list<int> $offTenths   start offset of each scene in tenths (error vs. contiguous)
     * @return array{0:list<array<string,mixed>>,1:bool}
     */
    private function build(array $durTenths, array $offTenths): array
    {
        $themes = SCENE_THEMES;
        $scenes = [];
        $startTenths = 0;
        $tolOk = true;
        $total = 0;
        foreach ($durTenths as $i => $d) {
            $actualStart = $startTenths + $offTenths[$i];
            if (abs($offTenths[$i]) > 2) {
                $tolOk = false;
            }
            $scenes[] = [
                'start' => $actualStart / 10,
                'duration' => $d / 10,
                'heading' => 'Heading ' . $i,
                'text' => 'Scene text number ' . $i,
                'items' => ['one', 'two'],
                'theme' => $themes[$i % count($themes)],
            ];
            $startTenths = $actualStart + $d;
            $total += $d;
        }
        $accepted = $tolOk && $total >= 270 && $total <= 330;
        return [$scenes, $accepted];
    }

    public function testAcceptedIffTimingRulesHold(): void
    {
        $offsets = Generators::elements([0, 0, 0, 0, 1, -1, 2, -2, 3, -3, 5, -8]);
        $this->limitTo(200)
            ->forAll(
                Generators::bind(
                    Generators::choose(SCENES_MIN, SCENES_MAX),
                    fn(int $n) => Generators::tuple(
                        Generators::choose(240, 360),
                        Generators::vector($n, Generators::choose(-15, 15)),
                        Generators::vector($n, $offsets)
                    )
                )
            )
            ->then(function (array $case): void {
                [$target, $jitters, $offs] = $case;
                $n = count($jitters);
                $base = intdiv($target, $n);
                $durs = [];
                foreach ($jitters as $j) {
                    $durs[] = max(20, min(100, $base + $j));
                }
                // The first scene's offset is its distance from 0; keep a mix of in/out of range.
                [$scenes, $expected] = $this->build($durs, $offs);

                try {
                    $out = generator_validate_scenes($scenes);
                    $accepted = true;
                } catch (GeneratorOutputError $e) {
                    $out = null;
                    $accepted = false;
                }

                $this->assertSame($expected, $accepted, json_encode([$durs, $offs]));
                if ($accepted) {
                    $this->assertCount($n, $out);
                }
            });
    }

    public function testBoundaryTotalsAndTolerances(): void
    {
        // Exactly 27.0 and 33.0 total are accepted; 26.9 and 33.1 are rejected.
        foreach ([[270, true], [330, true], [269, false], [331, false]] as [$total, $ok]) {
            $durs = [intdiv($total, 4), intdiv($total, 4), intdiv($total, 4), $total - 3 * intdiv($total, 4)];
            [$scenes] = $this->build($durs, [0, 0, 0, 0]);
            $this->assertSame($ok, $this->accepts($scenes), "total {$total}");
        }
        // Start offsets of exactly 0.2 are accepted, 0.3 rejected.
        [$scenes] = $this->build([75, 75, 75, 75], [2, -2, 2, -2]);
        $this->assertTrue($this->accepts($scenes));
        [$scenes] = $this->build([75, 75, 75, 75], [0, 3, 0, 0]);
        $this->assertFalse($this->accepts($scenes));
        [$scenes] = $this->build([75, 75, 75, 75], [-3, 0, 0, 0]);
        $this->assertFalse($this->accepts($scenes));
    }

    /** @param list<array<string,mixed>> $scenes */
    private function accepts(array $scenes): bool
    {
        try {
            generator_validate_scenes($scenes);
            return true;
        } catch (GeneratorOutputError) {
            return false;
        }
    }
}
