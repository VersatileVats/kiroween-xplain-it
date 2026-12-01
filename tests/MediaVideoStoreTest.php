<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/media.php';

/**
 * Feature: 02b-video-search-and-studio, Property 11: Stored upload file names never depend on client input
 *
 * For any accepted upload and any client-supplied name or path, the stored relative path
 * is uploads/video/<32 lowercase hex>.<mp4|webm>, with the extension from the validated
 * signature. Stored bytes equal the body; empty gives 400; over the cap gives 413 and
 * leaves no final or temporary file behind.
 *
 * **Validates: Requirements 8.8**
 */
final class MediaVideoStoreTest extends TestCase
{
    use TestTrait;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/xit-video-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->rmTree($this->root);
    }

    private function rmTree(string $p): void
    {
        if (is_file($p) || is_link($p)) {
            @unlink($p);
            return;
        }
        if (!is_dir($p)) {
            return;
        }
        foreach (scandir($p) ?: [] as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->rmTree($p . '/' . $e);
            }
        }
        @rmdir($p);
    }

    /** @return list<string> entries (including dotfiles) in the video directory */
    private function videoDirEntries(): array
    {
        $dir = $this->root . '/uploads/video';
        if (!is_dir($dir)) {
            return [];
        }
        return array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
    }

    /** @return resource */
    private function stream(string $body, bool $memory)
    {
        $h = fopen($memory ? 'php://memory' : 'php://temp', 'w+b');
        fwrite($h, $body);
        rewind($h);
        return $h;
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

    public function testStoredPathIgnoresClientInputAndKeepsBytes(): void
    {
        $this->limitTo(100)->forAll(
            Generators::elements(['mp4', 'webm']),
            Generators::string(),
            Generators::elements(['../../evil.php', '..\\x.exe', '/etc/passwd', 'a.php.mp4', 'video.webm', 'C:\\x\\y.php', "x\0.php"]),
            Generators::string(),
            Generators::bool()
        )->then(function (string $ext, string $randomName, string $nastyName, string $bytes, bool $memory): void {
            // Client-like names exist only as inputs the helper never receives.
            unset($randomName, $nastyName);
            $body = 'seed' . $bytes;
            $rel = media_store_video_stream($this->stream($body, $memory), $ext, strlen($body) + 10, $this->root);

            $this->assertMatchesRegularExpression('#\Auploads/video/[0-9a-f]{32}\.(mp4|webm)\z#', $rel);
            $this->assertStringEndsWith('.' . $ext, $rel);
            $this->assertFileExists($this->root . '/' . $rel);
            $this->assertSame($body, file_get_contents($this->root . '/' . $rel));
            foreach ($this->videoDirEntries() as $name) {
                $this->assertStringStartsNotWith('.tmp-', $name);
            }
            media_delete($rel, $this->root);
        });
    }

    public function testEmptyBodyGives400AndLeavesNothing(): void
    {
        $this->limitTo(30)->forAll(Generators::elements(['mp4', 'webm']), Generators::bool())
            ->then(function (string $ext, bool $memory): void {
                $status = $this->statusOf(fn() => media_store_video_stream($this->stream('', $memory), $ext, 1000, $this->root));
                $this->assertSame(400, $status);
                $this->assertSame([], $this->videoDirEntries());
            });
    }

    public function testOverCapGives413AndLeavesNothing(): void
    {
        $this->limitTo(50)->forAll(
            Generators::elements(['mp4', 'webm']),
            Generators::choose(1, 200),
            Generators::choose(1, 300),
            Generators::bool()
        )->then(function (string $ext, int $cap, int $extra, bool $memory): void {
            $body = str_repeat('a', $cap + $extra);
            $status = $this->statusOf(fn() => media_store_video_stream($this->stream($body, $memory), $ext, $cap, $this->root));
            $this->assertSame(413, $status);
            $this->assertSame([], $this->videoDirEntries());
        });
    }

    public function testBodyExactlyAtCapIsStored(): void
    {
        $body = str_repeat('b', 70000); // spans more than one 64 KB chunk
        $rel = media_store_video_stream($this->stream($body, false), 'webm', 70000, $this->root);
        $this->assertSame($body, file_get_contents($this->root . '/' . $rel));
        $this->assertSame([basename($rel)], $this->videoDirEntries());
    }
}
