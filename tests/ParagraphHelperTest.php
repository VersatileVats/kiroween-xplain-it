<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/lib/paragraph_helper.php';

/**
 * Feature: explainer-body-paragraphs, tests for api/lib/paragraph_helper.php.
 *
 * Tests are grouped by property in sections below. Later tasks (2.6 to 2.17) add their tests
 * to this class and reuse the shared builders (sentenceSpecGen, buildSentence, buildText).
 *
 * Property 6: Only Sentence_Boundary positions split text.
 * **Validates: Requirements 3.8, 4.4**
 */
final class ParagraphHelperTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    /** Words are 5+ letters and never an abbreviation, so they cannot form a Protected_Token. */
    private const WORDS = [
        'alpha', 'bravo', 'charlie', 'delta', 'echoes', 'foxtrot', 'golf', 'hotel', 'india',
        'juliet', 'kilo', 'lima', 'mikes', 'november', 'oscar', 'papas', 'quebec', 'romeo',
    ];

    private const TERMINATORS = ['.', '!', '?'];
    private const CLOSERS = ['', '"', "'", ')', ']', "\u{201D}", "\u{2019}"];
    private const SEPARATORS = [' ', '  ', "\n", "\t", " \n "];

    // ---- shared builders (reused by later property tests) ----------------

    /**
     * Generator of one sentence spec:
     * [wordCount, terminatorIdx, closerIdx, startKind(0 upper,1 digit,2 quote), wordSeed, sepIdx].
     */
    protected function sentenceSpecGen(): Generator
    {
        return Generator\tuple(
            Generator\choose(1, 6),
            Generator\choose(0, count(self::TERMINATORS) - 1),
            Generator\choose(0, count(self::CLOSERS) - 1),
            Generator\choose(0, 2),
            Generator\choose(0, 1000),
            Generator\choose(0, count(self::SEPARATORS) - 1)
        );
    }

    /**
     * Build one sentence from a spec. Its first character is an upper-case letter, a digit or
     * an opening quote, so it is a valid start after a boundary.
     *
     * @param array<int,int> $spec
     */
    protected function buildSentence(array $spec): string
    {
        [$count, $term, $closer, $startKind, $seed] = $spec;
        $words = [];
        for ($i = 0; $i < $count; $i++) {
            $words[] = self::WORDS[($seed + $i * 7) % count(self::WORDS)];
        }
        $words[0] = match ($startKind) {
            0 => ucfirst($words[0]),
            1 => '7 ' . $words[0],
            default => "\u{201C}" . ucfirst($words[0]),
        };
        // A sentence that opens with a quote must not leave the quote unbalanced-looking:
        // the closer is irrelevant to the splitter, so keep the spec simple.
        return implode(' ', $words) . self::TERMINATORS[$term] . self::CLOSERS[$closer];
    }

    /**
     * Join sentence specs with the whitespace each spec selects.
     *
     * @param list<array<int,int>> $specs
     * @return array{0:string,1:list<string>} [text, expected sentences]
     */
    protected function buildText(array $specs): array
    {
        $sentences = [];
        $text = '';
        foreach ($specs as $i => $spec) {
            $s = $this->buildSentence($spec);
            $sentences[] = $s;
            $text .= ($i > 0 ? self::SEPARATORS[$specs[$i - 1][5]] : '') . $s;
        }
        return [$text, $sentences];
    }

    // ---- Property 6: Sentence_Boundary and Protected_Token rules ---------

    public function testSplitsExactlyAtSentenceBoundaries(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\vector(4, $this->sentenceSpecGen()), Generator\choose(1, 4))
            ->then(function (array $specs, int $n): void {
                [$text, $expected] = $this->buildText(array_slice($specs, 0, $n));
                $this->assertSame($expected, paragraph_helper_split_sentences($text));
            });
    }

    public function testNoSplitBeforeLowercaseLetter(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\elements(self::TERMINATORS),
                Generator\elements(self::CLOSERS),
                Generator\elements(self::SEPARATORS),
                Generator\elements(self::WORDS),
                Generator\elements(self::WORDS)
            )
            ->then(function (string $term, string $closer, string $sep, string $w1, string $w2): void {
                $text = ucfirst($w1) . $term . $closer . $sep . $w2 . ' ' . $w1 . '.';
                $this->assertSame([$text], paragraph_helper_split_sentences($text));
            });
    }

    public function testNoSplitWithoutWhitespaceAfterPunctuation(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\elements(self::TERMINATORS),
                Generator\elements(self::CLOSERS),
                Generator\elements(self::WORDS)
            )
            ->then(function (string $term, string $closer, string $w): void {
                $text = ucfirst($w) . $term . $closer . 'Next ' . $w . '.';
                $this->assertSame([$text], paragraph_helper_split_sentences($text));
            });
    }

    public function testFinalPunctuationCreatesNoExtraSentence(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\elements(self::TERMINATORS),
                Generator\elements(self::CLOSERS),
                Generator\elements(self::SEPARATORS),
                Generator\elements(self::WORDS)
            )
            ->then(function (string $term, string $closer, string $trail, string $w): void {
                $sentence = ucfirst($w) . ' ' . $w . $term . $closer;
                $this->assertSame([$sentence], paragraph_helper_split_sentences($sentence));
                $this->assertSame([$sentence], paragraph_helper_split_sentences($sentence . $trail));
            });
    }

    public function testProtectedTokensNeverSplit(): void
    {
        $tokens = ['Dr.', 'dr.', 'Mr.', 'Mrs.', 'Ms.', 'Prof.', 'St.', 'vs.', 'etc.', 'e.g.', 'i.e.', 'U.S.', 'u.s.', 'approx.', '3.5', '10.25'];
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\elements($tokens),
                Generator\elements(self::WORDS),
                Generator\elements(self::WORDS),
                Generator\elements(['Smith', '7 apples', "\u{201C}Quoted"])
            )
            ->then(function (string $token, string $w1, string $w2, string $next): void {
                // The protected token is followed by whitespace and an upper-case/digit/quote start.
                $text = ucfirst($w1) . ' ' . $token . ' ' . $next . ' ' . $w2 . '.';
                $this->assertSame([$text], paragraph_helper_split_sentences($text));

                // A real boundary after the token's sentence still splits exactly once.
                $two = $text . ' Final ' . $w1 . '.';
                $this->assertSame([$text, 'Final ' . $w1 . '.'], paragraph_helper_split_sentences($two));
            });
    }

    // ---- Property 1: paragraph grouping of a long, unbroken Body ---------

    /**
     * Expected paragraph sizes for n >= 4 sentences: 3s, then one 2 (n mod 3 = 2) or two 2s (n mod 3 = 1).
     *
     * @return list<int>
     */
    private function expectedSizes(int $n): array
    {
        return match ($n % 3) {
            0 => array_fill(0, intdiv($n, 3), 3),
            2 => array_merge(array_fill(0, intdiv($n - 2, 3), 3), [2]),
            default => array_merge(array_fill(0, intdiv($n - 4, 3), 3), [2, 2]),
        };
    }

    /**
     * Feature: explainer-body-paragraphs, Property 1: paragraphs have exactly 2 or 3 sentences.
     * **Validates: Requirements 3.2, 3.5**
     */
    public function testLongUnbrokenBodyGroupsIntoTwoOrThreeSentenceParagraphs(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\vector(10, $this->sentenceSpecGen()), Generator\choose(4, 10))
            ->then(function (array $specs, int $n): void {
                [$text, $expected] = $this->buildText(array_slice($specs, 0, $n));
                $this->assertSame($expected, paragraph_helper_split_sentences($text));

                $out = paragraph_helper_format_body($text, 100000);

                $paragraphs = preg_split('/\n[ \t]*\n/', $out);
                $sizes = [];
                $flat = [];
                foreach ($paragraphs as $p) {
                    $sentences = paragraph_helper_split_sentences($p);
                    $sizes[] = count($sentences);
                    array_push($flat, ...$sentences);
                }

                foreach ($sizes as $size) {
                    $this->assertContains($size, [2, 3]);
                }
                $this->assertSame($this->expectedSizes($n), $sizes);
                $this->assertSame($expected, $flat);
            });
    }

    public function testParagraphGroupingExamples(): void
    {
        $make = static function (int $n): string {
            $s = [];
            for ($i = 1; $i <= $n; $i++) {
                $s[] = 'Sentence number ' . $i . ' here.';
            }
            return implode(' ', $s);
        };
        $sizesOf = function (int $n) use ($make): array {
            $out = paragraph_helper_format_body($make($n), 100000);
            return array_map(
                static fn (string $p): int => count(paragraph_helper_split_sentences($p)),
                preg_split('/\n[ \t]*\n/', $out)
            );
        };
        $this->assertSame([2, 2], $sizesOf(4));
        $this->assertSame([3, 2], $sizesOf(5));
        $this->assertSame([3, 3], $sizesOf(6));
        $this->assertSame([3, 2, 2], $sizesOf(7));
    }

    // ---- Property 2: a Body that already has a Paragraph_Break is unchanged ----

    /**
     * Feature: explainer-body-paragraphs, Property 2: a Body with a Paragraph_Break is returned unchanged.
     * **Validates: Requirements 3.3**
     */
    public function testBodyWithParagraphBreakIsReturnedUnchanged(): void
    {
        $breaks = ["\n\n", "\n \n", "\n\t\n", "\n  \n", "\n\n\n"];
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(10, $this->sentenceSpecGen()),
                Generator\choose(1, 10),
                Generator\choose(0, 9),
                Generator\choose(0, count($breaks) - 1)
            )
            ->then(function (array $specs, int $n, int $gapSeed, int $breakIdx) use ($breaks): void {
                $specs = array_slice($specs, 0, $n);
                $sentences = array_map(fn (array $s): string => $this->buildSentence($s), $specs);

                // Join sentences with their own separators, but force a break at one position
                // (or, for a single sentence, append one after it).
                $gap = $n > 1 ? $gapSeed % ($n - 1) : 0;
                $body = '';
                foreach ($sentences as $i => $sentence) {
                    if ($i > 0) {
                        $body .= ($i - 1 === $gap) ? $breaks[$breakIdx] : self::SEPARATORS[$specs[$i - 1][5]];
                    }
                    $body .= $sentence;
                }
                if ($n === 1) {
                    $body .= $breaks[$breakIdx] . 'Tail ' . self::WORDS[$gapSeed % count(self::WORDS)] . '.';
                }

                $this->assertSame(1, preg_match('/\n[ \t]*\n/', $body));
                $this->assertSame($body, paragraph_helper_format_body($body));
                $this->assertSame($body, paragraph_helper_format_body($body, 100000));
            });
    }

    // ---- Property 3: a Short_Body is returned unchanged ------------------

    /**
     * Feature: explainer-body-paragraphs, Property 3: a Short_Body is returned unchanged as a single Paragraph.
     * **Validates: Requirements 3.4**
     */
    public function testShortBodyIsReturnedUnchanged(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\vector(3, $this->sentenceSpecGen()), Generator\choose(1, 3))
            ->then(function (array $specs, int $n): void {
                [$body, $sentences] = $this->buildText(array_slice($specs, 0, $n));
                $this->assertCount($n, $sentences);
                $this->assertSame($n, count(paragraph_helper_split_sentences($body)));
                $this->assertSame(0, preg_match('/\n[ \t]*\n/', $body));

                foreach ([null, 100000] as $max) {
                    $out = paragraph_helper_format_body($body, $max);
                    $this->assertSame($body, $out);
                    $this->assertSame(0, preg_match('/\n[ \t]*\n/', $out));
                }
            });
    }

    // ---- Property 4: non-whitespace characters are preserved in order ----

    /**
     * Feature: explainer-body-paragraphs, Property 4: non-whitespace characters are preserved in order.
     * **Validates: Requirements 3.6**
     */
    public function testFormattingPreservesNonWhitespaceCharactersInOrder(): void
    {
        $strip = static fn (string $s): string => (string) preg_replace('/\s+/u', '', $s);
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(10, $this->sentenceSpecGen()),
                Generator\choose(1, 10),
                Generator\elements([null, 100000, 50])
            )
            ->then(function (array $specs, int $n, ?int $max) use ($strip): void {
                [$text] = $this->buildText(array_slice($specs, 0, $n));
                $out = paragraph_helper_format_body($text, $max);
                $this->assertSame($strip($text), $strip($out));

                // A body that already has a break is covered too.
                $withBreak = $text . "\n\nTail end.";
                $this->assertSame(
                    $strip($withBreak),
                    $strip(paragraph_helper_format_body($withBreak, $max))
                );
            });
    }

    // ---- Property 5: body formatting is idempotent ------------------------

    /**
     * Feature: explainer-body-paragraphs, Property 5: paragraph formatting is idempotent.
     * **Validates: Requirements 3.7**
     */
    public function testBodyFormattingIsIdempotent(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(10, $this->sentenceSpecGen()),
                Generator\choose(1, 10),
                Generator\elements([null, 100000, 50])
            )
            ->then(function (array $specs, int $n, ?int $max): void {
                [$text] = $this->buildText(array_slice($specs, 0, $n));
                $once = paragraph_helper_format_body($text, $max);
                $this->assertSame($once, paragraph_helper_format_body($once, $max));
            });
    }

    // ---- Property 7: summary trimming keeps exactly the first two sentences ----

    /**
     * Feature: explainer-body-paragraphs, Property 7: a Summary with more than 2 sentences is trimmed
     * to its first 2 sentences (a prefix of the input), unless the trim is below the minimum length.
     * **Validates: Requirements 4.2, 4.5**
     */
    public function testSummaryOverTwoSentencesIsTrimmedToFirstTwo(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\vector(8, $this->sentenceSpecGen()), Generator\choose(3, 8))
            ->then(function (array $specs, int $n): void {
                $specs = array_slice($specs, 0, $n);
                [$text, $sentences] = $this->buildText($specs);
                $this->assertCount($n, paragraph_helper_split_sentences($text));

                $expected = $sentences[0] . self::SEPARATORS[$specs[0][5]] . $sentences[1];

                // Minimum length of 0: the trim always applies.
                $out = paragraph_helper_format_summary($text, 0);
                $this->assertSame($expected, $out);
                $this->assertStringStartsWith($out, $text);
                $this->assertSame(
                    [$sentences[0], $sentences[1]],
                    paragraph_helper_split_sentences($out)
                );

                // Minimum length above the trimmed text: the original is returned untrimmed.
                $this->assertSame($text, paragraph_helper_format_summary($text, mb_strlen($expected) + 1));
                // Minimum length equal to the trimmed text still trims.
                $this->assertSame($expected, paragraph_helper_format_summary($text, mb_strlen($expected)));
            });
    }

    // ---- Property 8: a Summary with at most 2 sentences is unchanged ------

    /**
     * Feature: explainer-body-paragraphs, Property 8: a Summary with at most two sentences is returned unchanged.
     * **Validates: Requirements 4.3**
     */
    public function testSummaryOfTwoSentencesOrFewerIsReturnedUnchanged(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(2, $this->sentenceSpecGen()),
                Generator\choose(1, 2),
                Generator\elements([null, 0, 100000])
            )
            ->then(function (array $specs, int $n, ?int $min): void {
                [$text, $sentences] = $this->buildText(array_slice($specs, 0, $n));
                $this->assertCount($n, paragraph_helper_split_sentences($text));
                $this->assertSame($text, paragraph_helper_format_summary($text, $min));
            });
    }

    // ---- Property 9: summary formatting never lengthens the input ---------

    /**
     * Feature: explainer-body-paragraphs, Property 9: the formatted Summary is never shorter than the
     * minimum length unless the input already was, and never longer than the input.
     * **Validates: Requirements 4.6**
     */
    public function testSummaryFormattingNeverLengthensAndRespectsMinimum(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(8, $this->sentenceSpecGen()),
                Generator\choose(1, 8),
                Generator\choose(0, 200)
            )
            ->then(function (array $specs, int $n, int $min): void {
                [$text] = $this->buildText(array_slice($specs, 0, $n));
                $out = paragraph_helper_format_summary($text, $min);

                $this->assertLessThanOrEqual(mb_strlen($text), mb_strlen($out));
                if (mb_strlen($text) >= $min) {
                    $this->assertGreaterThanOrEqual($min, mb_strlen($out));
                }
            });
    }

    // ---- Property 10: summary formatting is idempotent --------------------

    /**
     * Feature: explainer-body-paragraphs, Property 10: summary formatting is idempotent.
     * **Validates: Requirements 4.3, 4.5**
     */
    public function testSummaryFormattingIsIdempotent(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(8, $this->sentenceSpecGen()),
                Generator\choose(1, 8),
                Generator\elements([null, 0, 20, 100000])
            )
            ->then(function (array $specs, int $n, ?int $min): void {
                [$text] = $this->buildText(array_slice($specs, 0, $n));
                $once = paragraph_helper_format_summary($text, $min);
                $this->assertSame($once, paragraph_helper_format_summary($once, $min));
            });
    }

    // ---- Property 11: body formatting stays within the maximum Body length ----

    /**
     * Build a single-space-separated body of $n sentences whose total length is exactly $target
     * characters. The first sentence is padded with one long ASCII word.
     *
     * @param list<array<int,int>> $specs
     */
    private function paddedBody(array $specs, int $target): string
    {
        $rest = [];
        foreach ($specs as $spec) {
            $rest[] = $this->buildSentence($spec);
        }
        $tail = ' ' . implode(' ', $rest);
        $padLen = $target - mb_strlen($tail) - strlen('Padded .');
        return 'Padded ' . str_repeat('x', max(0, $padLen)) . '.' . $tail;
    }

    /**
     * Feature: explainer-body-paragraphs, Property 11: body formatting stays within the maximum Body length.
     * **Validates: Requirements 4.3, 4.5**
     */
    public function testBodyFormattingStaysWithinMaximumBodyLength(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\vector(9, $this->sentenceSpecGen()),
                Generator\choose(3, 9),
                Generator\choose(1500, GENERATION_BODY_MAX)
            )
            ->then(function (array $specs, int $n, int $target): void {
                $body = $this->paddedBody(array_slice($specs, 0, $n), $target);
                $inLen = mb_strlen($body);
                $this->assertLessThanOrEqual(GENERATION_BODY_MAX, $inLen);
                $this->assertGreaterThanOrEqual(4, count(paragraph_helper_split_sentences($body)));

                $out = paragraph_helper_format_body($body);
                $outLen = mb_strlen($out);

                $this->assertLessThanOrEqual(GENERATION_BODY_MAX, $outLen);
                $this->assertGreaterThanOrEqual($inLen, $outLen);
                // Each added break replaces one space with "\n\n", so it grows the text by one.
                $this->assertLessThanOrEqual(substr_count($out, "\n\n"), $outLen - $inLen);
                if ($out !== $body) {
                    $this->assertSame($outLen - $inLen, substr_count($out, "\n\n"));
                }
            });
    }

    public function testBodyAtMaximumLengthNeedingBreakIsReturnedUnformatted(): void
    {
        $sentences = [];
        for ($i = 1; $i <= 4; $i++) {
            $sentences[] = 'Sentence number ' . $i . ' here.';
        }
        $tail = ' ' . implode(' ', $sentences);
        $padLen = GENERATION_BODY_MAX - strlen($tail) - strlen('Padded .');
        $body = 'Padded ' . str_repeat('x', $padLen) . '.' . $tail;

        $this->assertSame(GENERATION_BODY_MAX, mb_strlen($body));
        $this->assertSame(5, count(paragraph_helper_split_sentences($body)));
        $this->assertSame($body, paragraph_helper_format_body($body));
    }

    public function testBoundaryExamples(): void
    {
        $this->assertSame(
            ['Dr. Smith measured 3.5 units.', 'It worked.'],
            paragraph_helper_split_sentences('Dr. Smith measured 3.5 units. It worked.')
        );
        $this->assertSame(
            ['It works, e.g. in the U.S. today.'],
            paragraph_helper_split_sentences('It works, e.g. in the U.S. today.')
        );
        $this->assertSame(
            ['He said "Stop."', 'Then he left.'],
            paragraph_helper_split_sentences('He said "Stop." Then he left.')
        );
        $this->assertSame(
            ['It ended (finally).', '3 more came.', '"Quoted" start.'],
            paragraph_helper_split_sentences('It ended (finally). 3 more came. "Quoted" start.')
        );
        $this->assertSame([], paragraph_helper_split_sentences('   '));
        $this->assertSame(['No end'], paragraph_helper_split_sentences('No end'));
    }

    // ---- Property 12: a failing formatter leaves the validated text unchanged ----

    /**
     * Feature: explainer-body-paragraphs, Property 12: a formatter that throws or returns an invalid
     * shape makes paragraph_helper_apply return the input array unchanged, and it never throws.
     * **Validates: Requirements 5.6, 6.5**
     */
    public function testFailingFormatterLeavesCleanUnchanged(): void
    {
        $failures = [
            static fn (array $c): array => throw new RuntimeException('boom'),
            static fn (array $c): array => throw new Error('fatal'),
            static fn (array $c): array => throw new InvalidArgumentException('bad'),
            static fn (array $c) => null,
            static fn (array $c) => 'not an array',
            static fn (array $c) => [],
            static fn (array $c) => ['body' => 'only body'],
            static fn (array $c) => ['summary' => 'only summary'],
            static fn (array $c) => ['body' => 1, 'summary' => 'x'],
            static fn (array $c) => ['body' => 'x', 'summary' => null],
            static fn (array $c) => ['body' => ['x'], 'summary' => ['y']],
        ];

        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\string(),
                Generator\string(),
                Generator\choose(0, 100000),
                Generator\choose(0, count($failures) - 1)
            )
            ->then(function (string $body, string $summary, int $extra, int $idx) use ($failures): void {
                $clean = [
                    'title' => 'Title ' . $extra,
                    'summary' => $summary,
                    'body' => $body,
                    'tags' => ['a', 'b'],
                    'scenes' => [['start' => 0, 'duration' => 5]],
                ];
                $before = $clean;

                $result = paragraph_helper_apply($clean, $failures[$idx]);

                $this->assertSame($before, $result);
                $this->assertSame($before, $clean);
            });
    }

    // ---- Example unit tests (task 2.17) -----------------------------------

    /** @return list<int> sentence count of each paragraph in $text */
    private function paragraphSizes(string $text): array
    {
        return array_map(
            static fn (string $p): int => count(paragraph_helper_split_sentences($p)),
            preg_split('/\n[ \t]*\n/', $text)
        );
    }

    public function testExampleBodyWithBreakIsUnchanged(): void
    {
        $body = "First sentence here. Second one follows. Third is here. Fourth too.\n\nA new paragraph starts. It has more. And more. And even more.";
        $this->assertSame($body, paragraph_helper_format_body($body));
    }

    public function testExampleSingleBlockBodyIsSplitIntoParagraphs(): void
    {
        $body = 'NFC stands for near field communication. It lets two devices talk over a few centimetres. '
            . 'A phone creates a small magnetic field. A tag or reader picks it up. '
            . 'The tag answers with a short message. This is how contactless payment works. '
            . 'Banks add encryption on top. The result is fast and safe. '
            . 'You tap and the payment is done.';
        $out = paragraph_helper_format_body($body);

        $this->assertStringContainsString("\n\n", $out);
        $sizes = $this->paragraphSizes($out);
        $this->assertSame([3, 3, 3], $sizes);
        foreach ($sizes as $size) {
            $this->assertGreaterThanOrEqual(2, $size);
            $this->assertLessThanOrEqual(3, $size);
        }
        $this->assertSame(
            paragraph_helper_split_sentences($body),
            array_merge(...array_map('paragraph_helper_split_sentences', preg_split('/\n\n/', $out)))
        );
    }

    public function testExampleShortBodyStaysSingleParagraph(): void
    {
        $body = 'One short sentence. Another short sentence. A third one.';
        $out = paragraph_helper_format_body($body);
        $this->assertSame($body, $out);
        $this->assertStringNotContainsString("\n\n", $out);
    }

    public function testExampleAbbreviationsAndDecimalsDoNotSplit(): void
    {
        $this->assertSame(
            ['Dr. Smith saw 3.5 percent growth in the U.S. last year, e.g. in Texas.', 'It was etc. fine.'],
            paragraph_helper_split_sentences('Dr. Smith saw 3.5 percent growth in the U.S. last year, e.g. in Texas. It was etc. fine.')
        );

        // A body full of abbreviations and decimals still breaks only at real boundaries.
        $body = 'Dr. Lee measured 2.5 units. Prof. Kim saw 10.25 units. Mr. Poe agreed, i.e. it held. '
            . 'Mrs. Ray vs. Ms. Fox ended the test. The U.S. team approx. matched it.';
        $this->assertCount(5, paragraph_helper_split_sentences($body));
        $this->assertSame([3, 2], $this->paragraphSizes(paragraph_helper_format_body($body)));
    }

    public function testExampleQuotedSentencesSplitAfterClosingQuote(): void
    {
        $this->assertSame(
            ['She asked "Why?"', 'He said "Because."', '"Fine," she replied.'],
            paragraph_helper_split_sentences('She asked "Why?" He said "Because." "Fine," she replied.')
        );
    }

    public function testExampleSummaryOverTwoSentencesIsTrimmed(): void
    {
        $summary = 'Light bends when it enters water. This is called refraction. It explains why straws look broken. '
            . 'Lenses use the same idea.';
        $this->assertSame(
            'Light bends when it enters water. This is called refraction.',
            paragraph_helper_format_summary($summary)
        );
    }

    public function testExampleSummaryOfTwoOrFewerSentencesIsUnchanged(): void
    {
        $one = 'Light bends when it enters water and changes speed.';
        $two = 'Light bends when it enters water. This is called refraction.';
        $this->assertSame($one, paragraph_helper_format_summary($one));
        $this->assertSame($two, paragraph_helper_format_summary($two));
    }

    public function testExampleSummaryTrimBelowMinimumIsUnchanged(): void
    {
        $summary = 'Hi there. Ok then. This third sentence is long enough to matter. And a fourth one.';
        $this->assertLessThan(GENERATION_SUMMARY_MIN, mb_strlen('Hi there. Ok then.'));
        $this->assertSame($summary, paragraph_helper_format_summary($summary));
        $this->assertSame($summary, paragraph_helper_format_summary($summary, GENERATION_SUMMARY_MIN));
    }
}
