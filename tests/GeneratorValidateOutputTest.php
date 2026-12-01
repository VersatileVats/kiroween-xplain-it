<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02-landing-and-generator, Property 8: Output validation accepts
 * exactly the documented shapes.
 *
 * **Validates: Requirements 16.8**
 */
final class GeneratorValidateOutputTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;
    private const TAG_POOL = [
        'physics', 'gravity', 'space time', 'black-holes', 'orbits', 'energy', 'mass',
        'light', 'waves', 'quantum', 'atoms', 'forces', 'motion', 'heat',
    ];

    /** Text of exactly $len characters built from letters and spaces. */
    private function text(int $len, int $seed): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz ';
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[($seed + $i * 7 + intdiv($i, 3)) % 27];
        }
        $out = trim($out);
        return str_pad($out, $len, 'x');
    }

    /** @return array{title:string,summary:string,script:string,tags:list<string>} */
    private function valid(int $tl, int $sl, int $cl, int $tagCount, int $seed): array
    {
        $pool = self::TAG_POOL;
        $tags = [];
        for ($i = 0; $i < $tagCount; $i++) {
            $tags[] = $pool[($seed + $i * 3) % count($pool)];
        }
        return [
            'title' => $this->text($tl, $seed),
            'summary' => $this->text($sl, $seed + 1),
            'body' => $this->text($cl, $seed + 2),
            'video_script' => $this->text(200, $seed + 3),
            'scenes' => self::scenes(),
            'tags' => array_values(array_unique($tags)),
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function scenes(): array
    {
        $out = [];
        for ($i = 0; $i < 5; $i++) {
            $out[] = ['start' => $i * 6, 'duration' => 6, 'heading' => 'Heading', 'text' => 'Some text', 'items' => ['a'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'];
        }
        return $out;
    }

    private function assertRejected(mixed $raw, string $why): void
    {
        try {
            generator_validate_output($raw);
        } catch (GeneratorOutputError) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("expected rejection: {$why}");
    }

    public function testAcceptsDocumentedShapesAndNormalizesTags(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(GENERATION_TITLE_MIN, GENERATION_TITLE_MAX),
                Generator\choose(GENERATION_SUMMARY_MIN, GENERATION_SUMMARY_MAX),
                Generator\choose(GENERATION_BODY_MIN, GENERATION_BODY_MAX),
                Generator\choose(GENERATION_TAGS_MIN, GENERATION_TAGS_MAX),
                Generator\choose(0, 1000)
            )
            ->then(function (int $tl, int $sl, int $cl, int $n, int $seed): void {
                $v = $this->valid($tl, $sl, $cl, $n, $seed);
                // Upper-case and pad tags: output must be lowercase and trimmed.
                $input = $v;
                $input['tags'] = array_map(fn(string $t): string => '  ' . strtoupper($t) . ' ', $v['tags']);
                $input['title'] = '  ' . $v['title'] . '  ';

                $out = generator_validate_output($input);
                $this->assertSame($v['title'], $out['title']);
                $this->assertSame($v['summary'], $out['summary']);
                $this->assertSame($v['body'], $out['body']);
                $this->assertSame($v['video_script'], $out['video_script']);
                $this->assertCount(5, $out['scenes']);
                foreach ($out['scenes'] as $scene) {
                    $this->assertSame(['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt', 'image_url'], array_keys($scene));
                    $this->assertNull($scene['image_url']);
                }
                $this->assertSame($v['tags'], $out['tags']);
                $this->assertGreaterThanOrEqual(GENERATION_TAGS_MIN, count($out['tags']));
                $this->assertLessThanOrEqual(GENERATION_TAGS_MAX, count($out['tags']));
                $this->assertSame($out['tags'], array_values(array_unique($out['tags'])));
                foreach ($out['tags'] as $t) {
                    $this->assertSame(strtolower($t), $t);
                    $this->assertMatchesRegularExpression(GENERATION_TAG_PATTERN, $t);
                }
            });
    }

    public function testRejectsOutOfRangeLengths(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\choose(0, 7), Generator\choose(0, 1000))
            ->then(function (int $case, int $seed): void {
                $ok = [GENERATION_TITLE_MIN, GENERATION_SUMMARY_MIN, GENERATION_BODY_MIN];
                $raw = $this->valid(10, 40, 300, 4, $seed);
                switch ($case) {
                    case 0: $raw['title'] = str_repeat('a', GENERATION_TITLE_MIN - 1); break;
                    case 1: $raw['title'] = str_repeat('a', GENERATION_TITLE_MAX + 1 + $seed % 20); break;
                    case 2: $raw['summary'] = str_repeat('a', GENERATION_SUMMARY_MIN - 1); break;
                    case 3: $raw['summary'] = str_repeat('a', GENERATION_SUMMARY_MAX + 1 + $seed % 20); break;
                    case 4: $raw['body'] = str_repeat('a', GENERATION_BODY_MIN - 1); break;
                    case 5: $raw['body'] = str_repeat('a', GENERATION_BODY_MAX + 1 + $seed % 20); break;
                    case 6: $raw['tags'] = array_slice(self::TAG_POOL, 0, GENERATION_TAGS_MIN - 1); break;
                    case 7: $raw['tags'] = array_slice(self::TAG_POOL, 0, GENERATION_TAGS_MAX + 1); break;
                }
                $this->assertNotEmpty($ok);
                $this->assertRejected($raw, "length case {$case}");
            });
    }

    public function testRejectsBadContent(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\choose(0, 9), Generator\choose(0, 1000))
            ->then(function (int $case, int $seed): void {
                $raw = $this->valid(10, 40, 300, 4, $seed);
                switch ($case) {
                    case 0: $raw['title'] = 'Hello <b>world</b>'; break;
                    case 1: $raw['summary'] = str_repeat('a', 30) . '<script>x</script>'; break;
                    case 2: $raw['body'] = str_repeat('a', 300) . ' <img src=x>'; break;
                    case 3: $raw['tags'] = ['physics', 'Physics', 'gravity']; break;
                    case 4: $raw['tags'] = ['physics', 'gravity', 'bad_tag!']; break;
                    case 5: $raw['tags'] = ['physics', 'gravity', 42]; break;
                    case 6: $raw['tags'] = ['physics', 'gravity', str_repeat('a', 31)]; break;
                    case 7: $raw['title'] = "Line\x00break title"; break;
                    case 8: $raw['tags'] = ['a' => 'physics', 'b' => 'gravity', 'c' => 'light']; break;
                    case 9: unset($raw[['title', 'summary', 'body', 'video_script', 'tags', 'scenes'][$seed % 6]]); break;
                }
                $this->assertRejected($raw, "content case {$case}");
            });
    }

    public function testRejectsNonObjectsAndNonStringFields(): void
    {
        foreach ([null, 'text', 5, true, []] as $raw) {
            $this->assertRejected($raw, 'non-object ' . json_encode($raw));
        }
        $raw = $this->valid(10, 40, 300, 4, 1);
        $raw['title'] = 123;
        $this->assertRejected($raw, 'numeric title');
    }

    public function testRejectsSceneMissingImagePromptAndDropsModelImageUrl(): void
    {
        $raw = $this->valid(10, 40, 300, 4, 1);
        unset($raw['scenes'][2]['image_prompt']);
        $this->assertRejected($raw, 'missing image_prompt');

        $raw = $this->valid(10, 40, 300, 4, 1);
        $raw['scenes'][0]['image_url'] = 'uploads/scenes/some-slug/v1-scene-1.png';
        $out = generator_validate_output($raw);
        $this->assertNull($out['scenes'][0]['image_url']);
    }

    public function testBodyAndVideoScriptMayContainNewlines(): void
    {
        $raw = $this->valid(10, 40, 300, 4, 1);
        $raw['body'] = str_repeat('word ', 70) . "\n\n" . str_repeat('more ', 30);
        $raw['video_script'] = str_repeat('word ', 20) . "\n" . str_repeat('more ', 20);
        $out = generator_validate_output($raw);
        $this->assertStringContainsString("\n", $out['body']);
        $this->assertStringContainsString("\n", $out['video_script']);
    }
}
