<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/media.php';

/** Validates: Requirements 8.14 */
final class MediaDeleteVideoTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/xit_mdv_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/uploads/video', 0755, true);
        mkdir($this->root . '/uploads/narration', 0755, true);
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

    public function testDeletesValidVideoPaths(): void
    {
        foreach (['mp4', 'webm'] as $ext) {
            $rel = 'uploads/video/' . bin2hex(random_bytes(16)) . '.' . $ext;
            file_put_contents($this->root . '/' . $rel, 'x');
            media_delete($rel, $this->root);
            $this->assertFileDoesNotExist($this->root . '/' . $rel);
        }
    }

    public function testIgnoresUnsafeShapes(): void
    {
        $hex = str_repeat('a', 32);
        $keep = $this->root . '/uploads/video/' . $hex . '.mp4';
        file_put_contents($keep, 'x');
        $outside = $this->root . '/secret.mp4';
        file_put_contents($outside, 'x');

        $bad = [
            'uploads/video/../../secret.mp4',
            'uploads/video/../' . 'video/' . $hex . '.mp4',
            '/uploads/video/' . $hex . '.mp4',
            $keep,
            'uploads\\video\\' . $hex . '.mp4',
            'uploads/video/' . $hex . '.mp4' . "\0.txt",
            'uploads/video/' . $hex . '.mp4' . "\n",
            'uploads/video/' . $hex . '.mov',
            'uploads/video/' . strtoupper($hex) . '.mp4',
            'uploads/video/short.mp4',
            'uploads/video/sub/' . $hex . '.mp4',
            'uploads/other/' . $hex . '.mp4',
            'uploads/video/' . $hex . '.mp4/',
            '',
        ];
        foreach ($bad as $path) {
            media_delete($path, $this->root);
        }
        $this->assertFileExists($keep);
        $this->assertFileExists($outside);
    }
}
