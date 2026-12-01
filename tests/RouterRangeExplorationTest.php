<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Bug condition exploration (macos-video-playback-fix, task 1): the dev router must answer a
 * Range request for a saved video with 206. FAILS on unfixed code (200, no Accept-Ranges).
 *
 * **Validates: Requirements 1.4, 2.5**
 */
final class RouterRangeExplorationTest extends TestCase
{
    /** @var resource|null */
    private $proc = null;
    private int $port = 0;
    private string $fixture = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__);
        $dir = $root . '/public/uploads/video';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $this->fixture = $dir . '/' . bin2hex(random_bytes(16)) . '.mp4';
        file_put_contents($this->fixture, "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00" . str_repeat('A', 2000));

        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($sock, false);
        $this->port = (int) substr((string) strrchr((string) $name, ':'), 1);
        fclose($sock);

        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $root . '/public', $root . '/router.php'];
        $this->proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']], $pipes);
        for ($i = 0; $i < 50; $i++) {
            $c = @fsockopen('127.0.0.1', $this->port, $e, $s, 0.2);
            if ($c) {
                fclose($c);
                return;
            }
            usleep(100000);
        }
        $this->fail('PHP dev server did not start');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        if ($this->fixture !== '' && is_file($this->fixture)) {
            @unlink($this->fixture);
        }
    }

    public function testRangeRequestGets206WithContentRangeAndAcceptRanges(): void
    {
        $c = fsockopen('127.0.0.1', $this->port, $e, $s, 3);
        $req = 'GET /uploads/video/' . basename($this->fixture) . " HTTP/1.1\r\nHost: 127.0.0.1\r\n"
            . "Range: bytes=0-99\r\nConnection: close\r\n\r\n";
        fwrite($c, $req);
        $raw = stream_get_contents($c);
        fclose($c);
        [$head] = explode("\r\n\r\n", (string) $raw, 2);

        $this->assertStringStartsWith('HTTP/1.1 206', $head, 'status line: ' . strtok($head, "\r\n"));
        $this->assertMatchesRegularExpression('/^Content-Range:\s*bytes 0-99\/\d+$/mi', $head);
        $this->assertMatchesRegularExpression('/^Accept-Ranges:\s*bytes$/mi', $head);
    }
}
