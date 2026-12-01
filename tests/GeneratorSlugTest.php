<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02-landing-and-generator, Property 9: Slug validity (pure part),
 * plus brief generator_validate_input checks.
 *
 * **Validates: Requirements 16.9**
 */
final class GeneratorSlugTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    public function testSlugIsAlwaysValid(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(Generator\string(), Generator\choose(0, 300))
            ->then(function (string $title, int $pad): void {
                $title = mb_convert_encoding($title, 'UTF-8', 'UTF-8');
                foreach ([$title, $title . str_repeat('ab ', $pad), "  É{$title}-- ñ!! "] as $t) {
                    $slug = generator_slugify($t);
                    $this->assertMatchesRegularExpression('/\A[a-z0-9]+(-[a-z0-9]+)*\z/', $slug);
                    $this->assertLessThanOrEqual(GENERATION_SLUG_MAX, strlen($slug));
                }
            });
    }

    public function testSlugExamples(): void
    {
        $this->assertSame('how-black-holes-work', generator_slugify('How Black Holes Work?'));
        $this->assertSame('cafe-au-lait', generator_slugify('Café au lait'));
        $this->assertSame(GENERATION_SLUG_FALLBACK, generator_slugify('!!! ???'));
        $this->assertSame(GENERATION_SLUG_FALLBACK, generator_slugify(''));
        $long = generator_slugify(str_repeat('word ', 100));
        $this->assertLessThanOrEqual(GENERATION_SLUG_MAX, strlen($long));
        $this->assertStringEndsNotWith('-', $long);
    }

    private function body(array $over = []): array
    {
        return $over + ['topic' => 'Black holes', 'lens' => 'eli12', 'request_id' => str_repeat('a', 20)];
    }

    public function testValidateInputAccepts(): void
    {
        $this->assertSame(
            ['Black holes', 'eli12', str_repeat('a', 20)],
            generator_validate_input($this->body(['topic' => "  Black    holes  "]))
        );
    }

    public function testValidateInputRejects(): void
    {
        $bad = [
            ['topic' => null], ['topic' => 5], ['topic' => '   '], ['topic' => "a\x00b"],
            ['topic' => str_repeat('a', GENERATION_TOPIC_MAX + 1)], ['topic' => "\xff\xfe"],
            ['lens' => 'nope'], ['lens' => null],
            ['request_id' => 'short'], ['request_id' => str_repeat('a', 65)], ['request_id' => str_repeat('!', 20)],
        ];
        foreach ($bad as $over) {
            try {
                generator_validate_input($this->body($over));
                $this->fail('expected ApiError for ' . json_encode($over));
            } catch (ApiError $e) {
                $this->assertSame(400, $e->getHttpStatus());
            }
        }
    }
}
