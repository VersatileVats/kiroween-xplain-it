<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Bug condition exploration (isBugCondition_b): generator_thumbnail_url() must honor
 * the creator's chosen scene index. Needs no database.
 * Expected to FAIL on unfixed code (the second argument is ignored, scene 0 is returned).
 *
 * **Validates: Requirements 1.3, 2.3**
 */
final class GeneratorThumbnailTest extends TestCase
{
    private function scene(int $n, ?string $url): array
    {
        return [
            'start' => ($n - 1) * 6.0,
            'duration' => 6.0,
            'heading' => 'Scene ' . $n,
            'text' => 'Text ' . $n,
            'items' => [],
            'theme' => 'lavender',
            'image_prompt' => 'prompt ' . $n,
            'image_url' => $url,
        ];
    }

    private function url(int $n, string $hash): string
    {
        return 'uploads/scenes/black-holes/v1-scene-' . $n . '-' . $hash . '.png';
    }

    public function testChosenSceneIndexIsReturnedInsteadOfSceneZero(): void
    {
        $scenes = [
            $this->scene(1, $this->url(1, 'aaaaaaaa')),
            $this->scene(2, null),
            $this->scene(3, $this->url(3, 'cccccccc')),
            $this->scene(4, null),
            $this->scene(5, null),
        ];
        $json = json_encode($scenes, JSON_THROW_ON_ERROR);

        $this->assertSame($this->url(3, 'cccccccc'), generator_thumbnail_url($json, 2));
    }

    public function testChosenSceneIndexHoldsForGeneratedSceneLists(): void
    {
        $hashes = ['0a0a0a0a', '1b1b1b1b', '2c2c2c2c', '3d3d3d3d', '4e4e4e4e', '5f5f5f5f', '60606060', '71717171'];
        for ($count = 3; $count <= 8; $count++) {
            for ($chosen = 1; $chosen < $count; $chosen++) {
                $scenes = [];
                for ($i = 0; $i < $count; $i++) {
                    $scenes[] = $this->scene($i + 1, $this->url($i + 1, $hashes[$i]));
                }
                $json = json_encode($scenes, JSON_THROW_ON_ERROR);
                $this->assertSame(
                    $scenes[$chosen]['image_url'],
                    generator_thumbnail_url($json, $chosen),
                    "count={$count} chosen={$chosen}"
                );
            }
        }
    }

    /* ---------- Preservation (Task 2): NULL index keeps the original scene-0 logic ---------- */

    /** Local copy of the original generator_thumbnail_url() logic, used as the oracle. */
    private function originalThumbnail(?string $scenesJson): ?string
    {
        if ($scenesJson === null || $scenesJson === '') {
            return null;
        }
        $scenes = json_decode($scenesJson, true);
        if (!is_array($scenes) || !isset($scenes[0]) || !is_array($scenes[0])) {
            return null;
        }
        $url = $scenes[0]['image_url'] ?? null;
        if (!is_string($url) || preg_match(SCENE_IMAGE_URL_PATTERN, $url) !== 1) {
            return null;
        }
        return $url;
    }

    /**
     * **Validates: Requirements 3.2**
     */
    public function testObservedOutputsForFixedInputsWithoutIndex(): void
    {
        $valid = $this->url(1, 'abcdef12');
        $withValid = json_encode([$this->scene(1, $valid), $this->scene(2, $this->url(2, 'bbbbbbbb'))], JSON_THROW_ON_ERROR);
        $this->assertSame($valid, generator_thumbnail_url($withValid));

        $badUrl = json_encode([$this->scene(1, 'https://evil.example/x.png')], JSON_THROW_ON_ERROR);
        $this->assertNull(generator_thumbnail_url($badUrl));

        $sceneZeroNoImage = json_encode([$this->scene(1, null), $this->scene(2, $this->url(2, 'bbbbbbbb'))], JSON_THROW_ON_ERROR);
        $this->assertNull(generator_thumbnail_url($sceneZeroNoImage));

        $this->assertNull(generator_thumbnail_url('[]'));
        $this->assertNull(generator_thumbnail_url('{not json'));
        $this->assertNull(generator_thumbnail_url('"text"'));
        $this->assertNull(generator_thumbnail_url(''));
        $this->assertNull(generator_thumbnail_url(null));
    }

    /**
     * Generated scene lists (0 to 8 scenes, random image presence and URL validity):
     * with no index the result equals the original logic.
     *
     * **Validates: Requirements 3.2**
     */
    public function testNullIndexMatchesOriginalLogicForGeneratedSceneLists(): void
    {
        mt_srand(20260101);
        $badUrls = [
            'http://example.com/a.png',
            '../uploads/scenes/x/v1-scene-1-aaaaaaaa.png',
            'uploads/scenes/x/v1-scene-1-aaaaaaaa.php',
            'uploads/scenes/',
            '',
        ];
        for ($run = 0; $run < 300; $run++) {
            $count = mt_rand(0, 8);
            $scenes = [];
            for ($i = 0; $i < $count; $i++) {
                $kind = mt_rand(0, 3);
                if ($kind === 0) {
                    $url = null;
                } elseif ($kind === 1) {
                    $url = $badUrls[mt_rand(0, count($badUrls) - 1)];
                } else {
                    $url = $this->url($i + 1, bin2hex(random_bytes(4)));
                }
                $scenes[] = $this->scene($i + 1, $url);
            }
            $json = json_encode($scenes, JSON_THROW_ON_ERROR);
            $expected = $this->originalThumbnail($json);
            $this->assertSame($expected, generator_thumbnail_url($json), "run={$run}");
            if ($count > 0 && $expected !== null) {
                $this->assertSame($scenes[0]['image_url'], $expected);
            }
        }
    }
}
