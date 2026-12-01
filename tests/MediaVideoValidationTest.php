<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/media.php';

/**
 * Feature: 02b-video-search-and-studio, Property 10: Video upload validation accepts exactly a well-typed, well-signed, size-bounded body
 *
 * The validator accepts if and only if the declared type is video/mp4 or video/webm
 * (case-insensitive, codec parameters ignored), the leading bytes match that type's
 * signature, and the body is non-empty within the size limit. A disallowed type gives
 * 415; an empty body or unknown bytes give 400. The extension comes from the sniffed container;
 * a mismatched or empty declared type with valid bytes is accepted.
 *
 * **Validates: Requirements 8.5, 8.6, 8.7**
 */
final class MediaVideoValidationTest extends TestCase
{
    use TestTrait;

    private const ALLOWED = ['video/mp4' => 'mp4', 'video/webm' => 'webm'];
    private const OTHER = [
        'video/ogg', 'video/quicktime', 'audio/mp4', 'audio/webm', 'application/octet-stream',
        'text/html', 'image/png', 'video/mp4x', 'video/', 'mp4', 'video/mp4/extra',
    ];
    private const BRANDS = ['isom', 'iso2', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1', 'M4V ', 'dash'];
    private const PARAMS = ['', '; codecs=avc1.42E01E', ';codecs="vp8, opus"', '  ; charset=utf-8'];

    private function flipCase(string $s, int $mask): string
    {
        $out = '';
        foreach (str_split($s) as $i => $ch) {
            $out .= (($mask >> ($i % 30)) & 1) ? strtoupper($ch) : $ch;
        }
        return $out;
    }

    /** Head bytes: the correct signature for $kind plus random tail, or arbitrary bytes. */
    private function head(string $kind, string $junk, string $tail): string
    {
        return match ($kind) {
            'mp4' => substr(str_pad($junk, 4, 'x'), 0, 4) . 'ftyp' . self::BRANDS[strlen($tail) % count(self::BRANDS)] . $tail,
            'webm' => "\x1A\x45\xDF\xA3" . $tail,
            'empty' => '',
            default => $junk . $tail,
        };
    }

    private function statusOf(callable $fn): ?int
    {
        try {
            $fn();
            return null;
        } catch (ApiError $e) {
            return $e->getHttpStatus();
        }
    }

    public function testAllowedTypeWithMatchingSignatureAccepted(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(array_keys(self::ALLOWED)),
            Generators::elements(self::PARAMS),
            Generators::choose(0, 1 << 29),
            Generators::string(),
            Generators::string(),
            Generators::choose(1, 100_000_000)
        )->then(function (string $mime, string $param, int $mask, string $junk, string $tail, int $max): void {
            $ext = self::ALLOWED[$mime];
            $declared = $this->flipCase($mime, $mask) . $param;
            $head = $this->head($ext, $junk, $tail);
            $this->assertSame($ext, media_video_mime_ext($declared));
            $this->assertSame($ext, media_sniff_video($head));
            $this->assertSame($ext, media_validate_video_head($declared, $head, $max));
        });
    }

    public function testDisallowedTypeIs415(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(self::OTHER),
            Generators::elements(self::PARAMS),
            Generators::elements(['mp4', 'webm', 'empty', 'junk']),
            Generators::string(),
            Generators::string(),
            Generators::choose(-5, 100_000_000)
        )->then(function (string $mime, string $param, string $kind, string $junk, string $tail, int $max): void {
            $head = $this->head($kind, $junk, $tail);
            $this->assertNull(media_video_mime_ext($mime . $param));
            $this->assertSame(415, $this->statusOf(fn() => media_validate_video_head($mime . $param, $head, $max)));
        });
    }

    public function testEmptyBodyOrZeroLimitIs400(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(array_keys(self::ALLOWED)),
            Generators::elements(self::PARAMS),
            Generators::string(),
            Generators::choose(-5, 0)
        )->then(function (string $mime, string $param, string $tail, int $badMax): void {
            $ext = self::ALLOWED[$mime];
            $this->assertSame(400, $this->statusOf(fn() => media_validate_video_head($mime . $param, '', 1000)));
            $this->assertSame(400, $this->statusOf(
                fn() => media_validate_video_head($mime . $param, $this->head($ext, 'abcd', $tail), $badMax)
            ));
        });
    }

    public function testMismatchedOrEmptyDeclaredTypeUsesSniffedContainer(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(['video/mp4', 'video/webm', '']),
            Generators::elements(['mp4', 'webm']),
            Generators::string(),
            Generators::string(),
            Generators::choose(1, 100_000_000)
        )->then(function (string $mime, string $kind, string $junk, string $tail, int $max): void {
            $head = $this->head($kind, $junk, $tail);
            $this->assertSame($kind, media_validate_video_head($mime, $head, $max));
        });
    }

    /** @return array<string,array{string}> */
    public static function rejectedBrands(): array
    {
        return ['quicktime' => ['qt  '], 'heic' => ['heic'], 'heix' => ['heix'], '3gp4' => ['3gp4'], '3g2a' => ['3g2a']];
    }

    /** @dataProvider rejectedBrands */
    public function testQuickTimeHeicAnd3gpBrandsAreRejected(string $brand): void
    {
        $head = "\x00\x00\x00\x18ftyp" . $brand . "\x00\x00\x00\x00";
        $this->assertNull(media_sniff_video($head));
        foreach (['video/mp4', 'video/webm', ''] as $mime) {
            $this->assertSame(400, $this->statusOf(fn() => media_validate_video_head($mime, $head, 1000)));
        }
    }

    public function testUnknownBytesAre400(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(['video/mp4', 'video/webm', '']),
            Generators::string(),
            Generators::string(),
            Generators::choose(1, 100_000_000)
        )->then(function (string $mime, string $junk, string $tail, int $max): void {
            $head = $junk . $tail;
            $status = $this->statusOf(fn() => media_validate_video_head($mime, $head, $max));
            if ($head !== '' && media_sniff_video($head) !== null) {
                $this->assertNull($status);
            } else {
                $this->assertSame(400, $status);
            }
        });
    }

    /** Property: for random heads the returned extension always equals the sniffed container. */
    public function testExtensionAlwaysEqualsSniffedContainer(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(['video/mp4', 'video/webm', '', 'video/mp4; codecs=avc1']),
            Generators::elements(['mp4', 'webm', 'junk', 'qt']),
            Generators::string(),
            Generators::string()
        )->then(function (string $mime, string $kind, string $junk, string $tail): void {
            $head = $kind === 'qt' ? "\x00\x00\x00\x18ftypqt  " . $tail : $this->head($kind, $junk, $tail);
            $sniffed = media_sniff_video($head);
            try {
                $ext = media_validate_video_head($mime, $head, 1_000_000);
            } catch (ApiError $e) {
                $this->assertNull($sniffed);
                $this->assertSame(400, $e->getHttpStatus());
                return;
            }
            $this->assertNotNull($sniffed);
            $this->assertSame($sniffed, $ext);
        });
    }
}