<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 1: Scene list acceptance is exactly the conjunction of structural rules
 *
 * Timing is kept valid (contiguous starts, durations in range, total 30 s), so only
 * structure (count, heading, text, items, theme) varies.
 *
 * **Validates: Requirements 5.4, 5.5**
 */
final class SceneStructureTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 200;
    private const THEMES = ['amber', 'lime', 'coral', 'cyan', 'purple', ''];

    /** Scene spec: [headingLen, textLen, itemCount, itemLen, themeIndex]. */
    private static function specGen(): Generator
    {
        $valid = Generator\tuple(
            Generator\choose(1, SCENE_HEADING_MAX),
            Generator\choose(1, SCENE_TEXT_MAX),
            Generator\choose(0, SCENE_ITEMS_MAX),
            Generator\choose(1, SCENE_ITEM_MAX),
            Generator\choose(0, 3)
        );
        $any = Generator\tuple(
            Generator\choose(0, SCENE_HEADING_MAX + 20),
            Generator\choose(0, SCENE_TEXT_MAX + 30),
            Generator\choose(0, SCENE_ITEMS_MAX + 2),
            Generator\choose(0, SCENE_ITEM_MAX + 15),
            Generator\choose(0, 5)
        );
        return Generator\frequency([12, $valid], [1, $any]);
    }

    private static function countGen(): Generator
    {
        return Generator\frequency(
            [4, Generator\choose(SCENES_MIN, SCENES_MAX)],
            [1, Generator\choose(0, 12)]
        );
    }

    /** @param array{0:int,1:int,2:int,3:int,4:int} $s */
    private static function sceneFrom(array $s, float $start, float $duration): array
    {
        return [
            'start' => $start,
            'duration' => $duration,
            'heading' => str_repeat('h', $s[0]),
            'text' => str_repeat('t', $s[1]),
            'items' => array_fill(0, $s[2], str_repeat('i', $s[3])),
            'theme' => self::THEMES[$s[4]],
        ];
    }

    /** Independent oracle for the structural rules. */
    private static function expectedValid(int $count, array $specs): bool
    {
        if ($count < SCENES_MIN || $count > SCENES_MAX) {
            return false;
        }
        foreach ($specs as $s) {
            if ($s[0] < 1 || $s[0] > SCENE_HEADING_MAX) {
                return false;
            }
            if ($s[1] < 1 || $s[1] > SCENE_TEXT_MAX) {
                return false;
            }
            if ($s[2] > SCENE_ITEMS_MAX) {
                return false;
            }
            if ($s[2] > 0 && ($s[3] < 1 || $s[3] > SCENE_ITEM_MAX)) {
                return false;
            }
            if ($s[4] > 3) {
                return false;
            }
        }
        return true;
    }

    public function testAcceptanceIsConjunctionOfStructuralRules(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(self::countGen(), Generator\vector(12, self::specGen()))
            ->then(function (int $count, array $allSpecs): void {
                $specs = array_slice($allSpecs, 0, $count);
                $duration = $count > 0 ? 30.0 / $count : 0.0;
                $scenes = [];
                foreach ($specs as $i => $s) {
                    $scenes[] = self::sceneFrom($s, $i * $duration, $duration);
                }

                $expected = self::expectedValid($count, $specs);
                $accepted = true;
                try {
                    $out = generator_validate_scenes($scenes);
                } catch (GeneratorOutputError) {
                    $accepted = false;
                }

                $this->assertSame($expected, $accepted);
                if ($accepted) {
                    $this->assertCount($count, $out);
                }
            });
    }
}
