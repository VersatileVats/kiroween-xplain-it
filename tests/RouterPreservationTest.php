<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Preservation (macos-video-playback-fix, task 2): router.php keeps refusing dot segments, NUL
 * bytes and backslashes, keeps returning false (served by the built-in server) for non-video
 * static files, and serves a video without a Range header as a full 200 body.
 *
 * **Validates: Requirements 3.4, 3.6, 3.7**
 */
final class RouterPreservationTest extends TestCase
{
    use TestTrait;

    /** @var resource|null */
    private static $proc = null;
    private static int $port = 0;
    /** @var list<string> */
    private static array $fixtures = [];
    private static string $root = '';

    public static function setUpBeforeClass(): void
    {
        self::$root = dirname(__DIR__);
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($sock, false);
        self::$port = (int) substr((string) strrchr((string) $name, ':'), 1);
        fclose($sock);

        foreach (['uploads/video', 'uploads/scenes', 'uploads/narration'] as $d) {
            if (!is_dir(self::$root . '/public/' . $d)) {
                mkdir(self::$root . '/public/' . $d, 0755, true);
            }
        }

        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$root . '/public', self::$root . '/router.php'];
        self::$proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', self::$port, $e, $s, 0.2);
            if ($c) {
                fclose($c);
                return;
            }
            usleep(100000);
        }
        self::fail('PHP dev server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$proc)) {
            proc_terminate(self::$proc);
            proc_close(self::$proc);
        }
        foreach (self::$fixtures as $f) {
            @unlink($f);
        }
    }

    private static function fixture(string $relDir, string $ext, string $bytes): string
    {
        $name = bin2hex(random_bytes(16)) . '.' . $ext;
        $path = self::$root . '/public/' . $relDir . '/' . $name;
        file_put_contents($path, $bytes);
        self::$fixtures[] = $path;
        return '/' . $relDir . '/' . $name;
    }

    /** @return array{status:int,headers:string,body:string} */
    private function get(string $rawPath): array
    {
        $c = fsockopen('127.0.0.1', self::$port, $e, $s, 3);
        fwrite($c, 'GET ' . $rawPath . " HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $raw = (string) stream_get_contents($c);
        fclose($c);
        $parts = explode("\r\n\r\n", $raw, 2);
        preg_match('#^HTTP/1\.[01] (\d{3})#', $parts[0], $m);
        return ['status' => (int) ($m[1] ?? 0), 'headers' => $parts[0], 'body' => $parts[1] ?? ''];
    }

    public function testDotSegmentsNulAndBackslashesAreRefused(): void
    {
        $bases = ['/uploads/video/', '/uploads/', '/', '/css/', '/api/'];
        $tails = ['x.mp4', 'styles.css', 'a.png', 'index.html'];
        $bad = ['../', '%2e%2e/', '.%2e/', './', '%2e/', '.env', '.git/config', '..%2f', '..%5c', 'a%5cb', 'a%00b'];
        $this->limitTo(80)->forAll(
            Generators::elements($bases),
            Generators::elements($bad),
            Generators::elements($tails)
        )->then(function (string $base, string $bad, string $tail): void {
            $res = $this->get($base . $bad . $tail);
            $decoded = rawurldecode($base . $bad . $tail);
            $this->assertContains($res['status'], [403, 404], 'path ' . $base . $bad . $tail);
            if (str_contains($decoded, "\0") || str_contains($decoded, '\\')) {
                $this->assertSame(404, $res['status'], 'NUL/backslash: ' . $base . $bad . $tail);
            }
            $this->assertStringNotContainsString('<?php', $res['body']);
        });
    }

    public function testScriptNamesUnderUploadsAreForbidden(): void
    {
        foreach (['/uploads/shell.php', '/uploads/video/x.PHP', '/uploads/scenes/a.php'] as $p) {
            $this->assertSame(403, $this->get($p)['status'], $p);
        }
    }

    public function testInternalDirectoriesAndApiLibStayHidden(): void
    {
        foreach (['/sql/schema.sql', '/tests/bootstrap.php', '/vendor/autoload.php', '/api/lib/db.php', '/api/nope.php'] as $p) {
            $this->assertSame(404, $this->get($p)['status'], $p);
        }
    }

    public function testNonVideoStaticFilesAreServedAsBefore(): void
    {
        $png = "\x89PNG\r\n\x1a\n" . random_bytes(64);
        $wav = 'RIFF' . random_bytes(4) . 'WAVEfmt ' . random_bytes(32);
        $cases = [
            [self::fixture('uploads/scenes', 'png', $png), 'image/png', $png],
            [self::fixture('uploads/narration', 'wav', $wav), null, $wav],
        ];
        foreach ($cases as [$url, $type, $bytes]) {
            $res = $this->get($url);
            $this->assertSame(200, $res['status'], $url);
            $this->assertSame($bytes, $res['body'], $url);
            if ($type !== null) {
                $this->assertMatchesRegularExpression('/^Content-Type:\s*' . preg_quote($type, '/') . '/mi', $res['headers']);
            }
        }
        $css = $this->get('/css/styles.css');
        $this->assertSame(200, $css['status']);
        $this->assertSame((string) file_get_contents(self::$root . '/public/css/styles.css'), $css['body']);
    }

    public function testVideoWithoutRangeIsServedWhole(): void
    {
        $this->limitTo(10)->forAll(
            Generators::elements(['mp4', 'webm']),
            Generators::choose(20, 3000)
        )->then(function (string $ext, int $len): void {
            $bytes = ($ext === 'mp4' ? "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00" : "\x1A\x45\xDF\xA3") . random_bytes($len);
            $url = self::fixture('uploads/video', $ext, $bytes);
            $res = $this->get($url);
            $this->assertSame(200, $res['status']);
            $this->assertSame($bytes, $res['body']);
            $this->assertMatchesRegularExpression(
                '/^Content-Type:\s*video\/' . ($ext === 'mp4' ? 'mp4' : 'webm') . '/mi',
                $res['headers']
            );
        });
    }
}
