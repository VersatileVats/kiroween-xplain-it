<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 4: Text fields reject HTML
 * and stray control characters, accept clean text.
 *
 * **Validates: Requirements 5.3, 5.8**
 */
final class GeneratorTextFieldsTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;
    private const FIELDS = ['title', 'summary', 'body', 'video_script'];
    private const TAGS = ['<b>', '</p>', '<script>', '<img src=x>', '< div>', '<!-- c -->', '<?php', '</ span>'];
    /** Control characters other than \n, \r, \t (never trimmed when placed mid-text is guaranteed below). */
    private const BAD_CONTROLS = ["\x00", "\x01", "\x07", "\x08", "\x0B", "\x0C", "\x1B", "\x1F", "\x7F"];
    private const WS_CONTROLS = ["\n", "\r", "\t"];

    /** Clean text of exactly $len chars: letters, spaces, safe punctuation; never starts/ends with space. */
    private function text(int $len, int $seed): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz ,.;:!?-()0123456789';
        $n = strlen($alphabet);
        $out = '';
        for ($i = 0; $i < $len; $i++) {
            $out .= $alphabet[($seed + $i * 7 + intdiv($i, 3)) % $n];
        }
        $out[0] = 'a';
        $out[$len - 1] = 'z';
        return $out;
    }

    /** @return array<string,mixed> */
    private function valid(int $seed): array
    {
        $scenes = [];
        for ($i = 0; $i < 5; $i++) {
            $scenes[] = ['start' => $i * 6, 'duration' => 6, 'heading' => 'Heading', 'text' => 'Some text', 'items' => ['a'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'];
        }
        return [
            'title' => $this->text(20, $seed),
            'summary' => $this->text(60, $seed + 1),
            'body' => $this->text(400, $seed + 2),
            'video_script' => $this->text(300, $seed + 3),
            'scenes' => $scenes,
            'tags' => ['physics', 'gravity', 'light'],
        ];
    }

    /** Insert $needle strictly inside the text (never at the edges, so trim() cannot strip it). */
    private function inject(string $text, string $needle, int $pos): string
    {
        $at = 1 + $pos % (strlen($text) - 2);
        return substr($text, 0, $at) . $needle . substr($text, $at);
    }

    private function assertRejected(array $raw, string $why): void
    {
        try {
            generator_validate_output($raw);
        } catch (GeneratorOutputError) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail("expected rejection: {$why}");
    }

    public function testCleanTextWithinBoundsIsAccepted(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(GENERATION_TITLE_MIN, GENERATION_TITLE_MAX),
                Generator\choose(GENERATION_SUMMARY_MIN, GENERATION_SUMMARY_MAX),
                Generator\choose(GENERATION_BODY_MIN, GENERATION_BODY_MAX),
                Generator\choose(GENERATION_VIDEO_SCRIPT_MIN, GENERATION_VIDEO_SCRIPT_MAX),
                Generator\choose(0, 1000)
            )
            ->then(function (int $tl, int $sl, int $bl, int $vl, int $seed): void {
                $raw = $this->valid($seed);
                $raw['title'] = $this->text($tl, $seed);
                $raw['summary'] = $this->text($sl, $seed + 1);
                $raw['body'] = $this->text($bl, $seed + 2);
                $raw['video_script'] = $this->text($vl, $seed + 3);
                $out = generator_validate_output($raw);
                foreach (self::FIELDS as $f) {
                    $this->assertSame($raw[$f], $out[$f]);
                }
            });
    }

    public function testHtmlInAnyTextFieldIsRejected(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(0, 3),
                Generator\choose(0, count(self::TAGS) - 1),
                Generator\choose(0, 1000)
            )
            ->then(function (int $fieldIdx, int $tagIdx, int $seed): void {
                $raw = $this->valid($seed);
                $f = self::FIELDS[$fieldIdx];
                $raw[$f] = $this->inject($raw[$f], self::TAGS[$tagIdx], $seed);
                $this->assertRejected($raw, "HTML {$tagIdx} in {$f}");
            });
    }

    public function testHtmlInSceneTextIsRejected(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(0, 4),
                Generator\choose(0, 2),
                Generator\choose(0, count(self::TAGS) - 1)
            )
            ->then(function (int $scene, int $part, int $tagIdx): void {
                $raw = $this->valid(1);
                $bad = 'ab' . self::TAGS[$tagIdx] . 'cd';
                if ($part === 0) {
                    $raw['scenes'][$scene]['heading'] = $bad;
                } elseif ($part === 1) {
                    $raw['scenes'][$scene]['text'] = $bad;
                } else {
                    $raw['scenes'][$scene]['items'] = [$bad];
                }
                $this->assertRejected($raw, "HTML in scene {$scene} part {$part}");
            });
    }

    public function testStrayControlCharsRejectedInEveryTextField(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(0, 3),
                Generator\choose(0, count(self::BAD_CONTROLS) - 1),
                Generator\choose(0, 1000)
            )
            ->then(function (int $fieldIdx, int $ctlIdx, int $seed): void {
                $raw = $this->valid($seed);
                $f = self::FIELDS[$fieldIdx];
                $raw[$f] = $this->inject($raw[$f], self::BAD_CONTROLS[$ctlIdx], $seed);
                $this->assertRejected($raw, "control {$ctlIdx} in {$f}");
            });
    }

    public function testNewlineCrAndTabAllowedOnlyInBodyAndVideoScript(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\choose(0, 3),
                Generator\choose(0, count(self::WS_CONTROLS) - 1),
                Generator\choose(0, 1000)
            )
            ->then(function (int $fieldIdx, int $wsIdx, int $seed): void {
                $raw = $this->valid($seed);
                $f = self::FIELDS[$fieldIdx];
                $ws = self::WS_CONTROLS[$wsIdx];
                $raw[$f] = $this->inject($raw[$f], $ws, $seed);
                if ($f === 'body' || $f === 'video_script') {
                    $out = generator_validate_output($raw);
                    $this->assertSame($raw[$f], $out[$f]);
                } else {
                    $this->assertRejected($raw, "whitespace control in {$f}");
                }
            });
    }
}
