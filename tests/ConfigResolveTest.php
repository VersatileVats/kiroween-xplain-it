<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/config.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class ConfigResolveTest extends TestCase
{
    use TestTrait;

    private const ABSENT = "\0__absent__";

    /**
     * Build fake sources from per-source specs. A spec is ABSENT (key missing), or the value
     * stored under the key. A noise key is always added so sources are never trivially empty.
     *
     * @param array<int, mixed> $specs
     * @return array<int, array<string, mixed>>
     */
    private static function buildSources(string $key, array $specs): array
    {
        $sources = [];
        foreach ($specs as $i => $spec) {
            $source = ['NOISE_' . $i => 'noise'];
            if ($spec !== self::ABSENT) {
                $source[$key] = $spec;
            }
            $sources[] = $source;
        }
        return $sources;
    }

    /**
     * Documented behavior: a source defines the key when it holds a non-null scalar
     * (an empty string counts as defined). Null and non-scalar values are skipped.
     */
    private static function defines(mixed $spec): bool
    {
        return $spec !== self::ABSENT && $spec !== null && is_scalar($spec);
    }

    /**
     * Feature: catalog-and-search, Property 21: Config resolution honors source priority
     * **Validates: Requirements 19.5**
     */
    public function testFirstDefiningSourceWins(): void
    {
        $value = Generator\oneOf(
            Generator\constant(self::ABSENT),
            Generator\string(),
            Generator\constant(''),
            Generator\constant(null),
            Generator\int(),
            Generator\constant(true),
            Generator\constant([])
        );

        $this->limitTo(100)
            ->forAll(
                Generator\elements(['GEMINI_API_KEY', 'DB_HOST', 'CUSTOM_KEY']),
                Generator\seq($value)
            )
            ->then(function (string $key, array $specs): void {
                $expected = null;
                foreach ($specs as $spec) {
                    if (self::defines($spec)) {
                        $expected = (string) $spec;
                        break;
                    }
                }
                $this->assertSame($expected, config_resolve($key, self::buildSources($key, $specs)));
            });
    }

    /**
     * Focused case over the three real tiers (env, Private_Root, api/ fallback):
     * every presence/absence combination resolves to the highest-priority definer.
     * **Validates: Requirements 19.5**
     */
    public function testThreeTierPresenceCombinations(): void
    {
        $tier = Generator\oneOf(Generator\constant(self::ABSENT), Generator\string());

        $this->limitTo(100)
            ->forAll($tier, $tier, $tier)
            ->then(function (string $env, string $root, string $api): void {
                $specs = [$env, $root, $api];
                $expected = null;
                foreach ($specs as $spec) {
                    if ($spec !== self::ABSENT) {
                        $expected = $spec;
                        break;
                    }
                }
                $this->assertSame($expected, config_resolve('K', self::buildSources('K', $specs)));
            });
    }

    public function testNoSourcesReturnsNull(): void
    {
        $this->assertNull(config_resolve('ANY_KEY', []));
    }

    public function testEmptyStringCountsAsDefinedAndShadowsLowerSources(): void
    {
        $this->assertSame('', config_resolve('K', [['K' => ''], ['K' => 'later']]));
    }

    public function testNullValueFallsThroughToNextSource(): void
    {
        $this->assertSame('later', config_resolve('K', [['K' => null], ['K' => 'later']]));
    }
}
