<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/lib/config.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Validates: Requirements 16.2 */
final class ConfigSearchStudioTest extends TestCase
{
    private const KEYS = [
        'GEMINI_EMBEDDING_MODEL',
        'GEMINI_EMBEDDING_DIMENSIONS',
        'SEARCH_SIMILARITY_THRESHOLD',
        'MEDIA_MAX_VIDEO_BYTES',
    ];

    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $k) {
            $this->saved[$k] = getenv($k);
            putenv($k);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $k => $v) {
            putenv($v === false ? $k : "$k=$v");
        }
    }

    private function set(string $key, ?string $value): void
    {
        putenv($value === null ? $key : "$key=$value");
    }

    /** @return array<string, array{0: ?string, 1: string}> */
    public static function modelCases(): array
    {
        return [
            'unset'  => [null, 'gemini-embedding-001'],
            'blank'  => ['   ', 'gemini-embedding-001'],
            'valid'  => ['  custom-embed-2 ', 'custom-embed-2'],
        ];
    }

    #[DataProvider('modelCases')]
    public function testEmbeddingModel(?string $value, string $expected): void
    {
        $this->set('GEMINI_EMBEDDING_MODEL', $value);
        $this->assertSame($expected, config_gemini_embedding_model());
    }

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function dimensionCases(): array
    {
        return [
            'unset'      => [null, 768],
            'blank'      => ['  ', 768],
            'non-number' => ['abc', 768],
            'valid'      => ['1024', 1024],
            'too low'    => ['10', 128],
            'too high'   => ['99999', 3072],
            'negative'   => ['-5', 128],
        ];
    }

    #[DataProvider('dimensionCases')]
    public function testEmbeddingDimensions(?string $value, int $expected): void
    {
        $this->set('GEMINI_EMBEDDING_DIMENSIONS', $value);
        $this->assertSame($expected, config_embedding_dimensions());
    }

    /** @return array<string, array{0: ?string, 1: float}> */
    public static function thresholdCases(): array
    {
        return [
            'unset'      => [null, 0.60],
            'blank'      => ['', 0.60],
            'non-number' => ['high', 0.60],
            'valid'      => [' 0.75 ', 0.75],
            'below zero' => ['-0.5', 0.0],
            'above one'  => ['1.7', 1.0],
        ];
    }

    #[DataProvider('thresholdCases')]
    public function testSimilarityThreshold(?string $value, float $expected): void
    {
        $this->set('SEARCH_SIMILARITY_THRESHOLD', $value);
        $this->assertEqualsWithDelta($expected, config_search_similarity_threshold(), 1e-9);
    }

    /** @return array<string, array{0: ?string, 1: int}> */
    public static function bytesCases(): array
    {
        return [
            'unset'      => [null, 15728640],
            'blank'      => ['   ', 15728640],
            'non-number' => ['big', 15728640],
            'valid'      => ['5242880', 5242880],
            'too low'    => ['100', 1048576],
            'too high'   => ['999999999', 67108864],
        ];
    }

    #[DataProvider('bytesCases')]
    public function testMaxVideoBytes(?string $value, int $expected): void
    {
        $this->set('MEDIA_MAX_VIDEO_BYTES', $value);
        $this->assertSame($expected, config_media_max_video_bytes());
    }
}
