<?php
declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 5: Scenes JSON round-trips through storage
 *
 * **Validates: Requirements 5.10**
 */
final class SceneJsonRoundTripTest extends TestCase
{
    use TestTrait;

    private function word(int $maxLen): string
    {
        $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789 .,-éü';
        $pool = preg_split('//u', $chars, -1, PREG_SPLIT_NO_EMPTY);
        $len = mt_rand(1, $maxLen);
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= $pool[mt_rand(0, count($pool) - 1)];
        }
        $s = trim($s);
        return $s === '' ? 'x' : $s;
    }

    /** @return list<array<string,mixed>> */
    private function buildScenes(int $seed): array
    {
        mt_srand($seed);
        $n = mt_rand(SCENES_MIN, SCENES_MAX);
        $total = mt_rand(270, 330); // tenths of a second
        $d = array_fill(0, $n, 20);
        $remaining = $total - 20 * $n;
        while ($remaining > 0) {
            $i = mt_rand(0, $n - 1);
            $add = min($remaining, mt_rand(1, 10), 100 - $d[$i]);
            $d[$i] += $add;
            $remaining -= $add;
        }
        $scenes = [];
        $start = 0;
        foreach ($d as $tenths) {
            $items = [];
            $itemCount = mt_rand(0, SCENE_ITEMS_MAX);
            for ($k = 0; $k < $itemCount; $k++) {
                $items[] = $this->word(SCENE_ITEM_MAX);
            }
            $scenes[] = [
                'start' => $start / 10,
                'duration' => $tenths / 10,
                'heading' => $this->word(SCENE_HEADING_MAX),
                'text' => $this->word(SCENE_TEXT_MAX),
                'items' => $items,
                'theme' => SCENE_THEMES[mt_rand(0, count(SCENE_THEMES) - 1)],
            ];
            $start += $tenths;
        }
        return $scenes;
    }

    public function testCanonicalScenesSurviveJsonRoundTrip(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(0, 1000000))
            ->then(function (int $seed): void {
                $canonical = generator_validate_scenes($this->buildScenes($seed));
                $stored = json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $decoded = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
                $this->assertSame($canonical, generator_validate_scenes($decoded));
            });
    }
}
