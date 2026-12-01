<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/media.php';

/**
 * Feature: 02b-video-search-and-studio, Property 12: Media deletion only ever
 * touches the two safe path shapes.
 *
 * **Validates: Requirements 8.14**
 */
final class MediaDeletePathShapesTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    private string $root;
    /** @var array<string,string> absolute path => relative label of sentinel files */
    private array $sentinels = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/xit_mdps_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/uploads/video', 0755, true);
        mkdir($this->root . '/uploads/narration', 0755, true);
        $this->sentinels = [
            $this->root . '/secret.mp4',
            $this->root . '/secret.wav',
            $this->root . '/uploads/keep.mp4',
            $this->root . '/uploads/video/' . str_repeat('a', 32) . '.mp4',
            $this->root . '/uploads/video/' . str_repeat('b', 32) . '.webm',
            $this->root . '/uploads/narration/keepme.wav',
        ];
        foreach ($this->sentinels as $f) {
            file_put_contents($f, 'x');
        }
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->root . '/{uploads/video,uploads/narration,uploads,.}/*', GLOB_BRACE) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($this->root . '/uploads/video');
        @rmdir($this->root . '/uploads/narration');
        @rmdir($this->root . '/uploads');
        @rmdir($this->root);
    }

    /** Exact oracle: the two allowed shapes, hex lowercase, no extras. */
    private static function isSafe(string $p): bool
    {
        return preg_match('#\Auploads/narration/[A-Za-z0-9_-]+\.wav\z#', $p) === 1
            || preg_match('#\Auploads/video/[0-9a-f]{32}\.(?:mp4|webm)\z#', $p) === 1;
    }

    private function assertSentinelsIntact(string $path): void
    {
        foreach ($this->sentinels as $f) {
            $this->assertFileExists($f, 'sentinel removed by media_delete(' . json_encode($path) . ')');
        }
    }

    /** Random hostile / malformed candidate strings built from fragments. */
    private function hostileGen(): mixed
    {
        $frag = Generator\elements(
            'uploads', 'video', 'narration', 'other', '..', '.', '/', '\\', "\0", "\n", ' ',
            'uploads/video/', 'uploads/narration/', '../', '..\\', '/uploads/video/',
            str_repeat('a', 32), strtoupper(str_repeat('a', 32)), str_repeat('b', 31), str_repeat('b', 33),
            '.mp4', '.webm', '.wav', '.mov', '.MP4', '.php', 'secret', 'keepme', 'keep', '%2e%2e', 'C:'
        );
        return Generator\map(
            fn(array $parts): string => implode('', $parts),
            Generator\seq($frag)
        );
    }

    public function testRandomStringsOutsideSafeShapesNeverDelete(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll($this->hostileGen())
            ->then(function (string $p): void {
                if (self::isSafe($p)) {
                    return; // covered by the valid-shape property
                }
                media_delete($p, $this->root);
                $this->assertSentinelsIntact($p);
            });
    }

    public function testMutatedSafeShapesNeverDelete(): void
    {
        $hex = str_repeat('c', 32);
        $valid = ['uploads/video/' . $hex . '.mp4', 'uploads/video/' . $hex . '.webm', 'uploads/narration/keepme.wav'];
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\elements(...$valid),
                Generator\elements(
                    '/', '\\', "\0", "\n", '..', './', '../', 'x', '.txt', '/x', ' ', '%00'
                ),
                Generator\choose(0, 2),
                Generator\choose(0, 40)
            )
            ->then(function (string $base, string $junk, int $mode, int $pos): void {
                $pos = min($pos, strlen($base));
                $mut = match ($mode) {
                    0 => $junk . $base,
                    1 => $base . $junk,
                    default => substr($base, 0, $pos) . $junk . substr($base, $pos),
                };
                if (self::isSafe($mut)) {
                    return;
                }
                media_delete($mut, $this->root);
                $this->assertSentinelsIntact($mut);
                // The abs-path form of a real file must also be ignored.
                media_delete($this->root . '/' . $base, $this->root);
                $this->assertSentinelsIntact($base);
            });
    }

    public function testValidShapesAreDeleted(): void
    {
        $this->limitTo(self::ITERATIONS)
            ->forAll(
                Generator\map(fn(array $b): string => bin2hex(implode('', array_map('chr', $b))), Generator\vector(16, Generator\choose(0, 255))),
                Generator\elements('mp4', 'webm'),
                Generator\suchThat(
                    fn(string $s): bool => $s !== '',
                    Generator\map(
                        fn(array $cs): string => implode('', $cs),
                        Generator\seq(Generator\elements('a', 'Z', '0', '9', '_', '-'))
                    )
                )
            )
            ->then(function (string $hex, string $ext, string $name): void {
                $video = 'uploads/video/' . $hex . '.' . $ext;
                $wav = 'uploads/narration/' . $name . '.wav';
                foreach ([$video, $wav] as $rel) {
                    file_put_contents($this->root . '/' . $rel, 'x');
                    media_delete($rel, $this->root);
                    $this->assertFileDoesNotExist($this->root . '/' . $rel);
                }
                // Sentinels with other names survive (unless name collides with keepme).
                $this->assertFileExists($this->root . '/secret.mp4');
                $this->assertFileExists($this->root . '/uploads/keep.mp4');
                if ($name !== 'keepme') {
                    $this->assertFileExists($this->root . '/uploads/narration/keepme.wav');
                }
                file_put_contents($this->root . '/uploads/narration/keepme.wav', 'x');
            });
    }
}
