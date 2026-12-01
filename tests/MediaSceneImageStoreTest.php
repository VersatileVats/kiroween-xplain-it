<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/lib/media.php';

use PHPUnit\Framework\TestCase;

final class MediaSceneImageStoreTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/xit_scene_' . bin2hex(random_bytes(6));
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        $dir = $this->root . '/uploads/scenes/my-slug';
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
        @rmdir($this->root . '/uploads/scenes');
        @rmdir($this->root . '/uploads');
        @rmdir($this->root);
    }

    public function testStoresPlainNameThenSuffixedNameWithoutOverwriting(): void
    {
        $a = media_store_scene_image('first', 'png', 'my-slug', 1, 2, $this->root);
        $this->assertSame('uploads/scenes/my-slug/v1-scene-2.png', $a);
        $b = media_store_scene_image('second', 'png', 'my-slug', 1, 2, $this->root);

        $this->assertNotSame($a, $b);
        $this->assertMatchesRegularExpression(MEDIA_SCENE_URL_PATTERN, $b);
        $this->assertSame('first', file_get_contents($this->root . '/' . $a));
        $this->assertSame('second', file_get_contents($this->root . '/' . $b));
        $this->assertSame([], glob($this->root . '/uploads/scenes/my-slug/.tmp-*') ?: []);
    }

    public function testMkdirFailureNamesStepAndStripsRoot(): void
    {
        // A file where the "scenes" directory should be makes mkdir fail.
        mkdir($this->root . '/uploads', 0755, true);
        file_put_contents($this->root . '/uploads/scenes', 'x');
        try {
            media_store_scene_image('x', 'png', 'my-slug', 1, 1, $this->root);
            $this->fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('mkdir failed: uploads/scenes/my-slug', $e->getMessage());
            $this->assertStringNotContainsString($this->root, $e->getMessage());
        } finally {
            @unlink($this->root . '/uploads/scenes');
        }
    }
}
