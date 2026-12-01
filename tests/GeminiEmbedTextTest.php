<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/gemini_client.php';

/**
 * Validates: Requirements 3.1, 3.2, 3.3, 15.1
 */
final class GeminiEmbedTextTest extends TestCase
{
    private const KEY = 'SECRET-EMBED-KEY-abc123XYZ';

    private string $logFile = '';
    private $prevLog = false;
    private $prevEnv = false;
    /** @var array<int,array{url:string,headers:array,payload:string}> */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->logFile = tempnam(sys_get_temp_dir(), 'emblog');
        $this->prevLog = ini_set('error_log', $this->logFile);
        $this->prevEnv = getenv('GEMINI_API_KEY');
        unset($_ENV['GEMINI_API_KEY']);
        $GLOBALS['__config_paths'] = [];
        config_reset();
        putenv('GEMINI_API_KEY=' . self::KEY);
        $this->seen = [];
    }

    protected function tearDown(): void
    {
        if ($this->prevEnv === false) {
            putenv('GEMINI_API_KEY');
        } else {
            putenv('GEMINI_API_KEY=' . $this->prevEnv);
        }
        unset($GLOBALS['__config_paths']);
        config_reset();
        if ($this->prevLog !== false) {
            ini_set('error_log', $this->prevLog);
        }
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    private function transport(array $resp): callable
    {
        return function (string $url, array $headers, string $payload) use ($resp): array {
            $this->seen[] = ['url' => $url, 'headers' => $headers, 'payload' => $payload];
            return $resp;
        };
    }

    private function embed(array $resp, string $task = 'RETRIEVAL_QUERY'): array
    {
        $r = gemini_embed_text('what is gravity', $task, $this->transport($resp));
        $this->assertCount(1, $this->seen);
        $this->assertStringNotContainsString(self::KEY, json_encode($r));
        $this->assertStringNotContainsString(self::KEY, (string) file_get_contents($this->logFile));
        return $r;
    }

    public function testSuccessReturnsVector(): void
    {
        $r = $this->embed(['status' => 200, 'error' => null, 'body' => json_encode(['embedding' => ['values' => [0.1, 0.2, 0.3]]])]);
        $this->assertTrue($r['ok']);
        $this->assertSame('ok', $r['status']);
        $this->assertSame([0.1, 0.2, 0.3], $r['vector']);
    }

    public function testTimeoutIsUnavailable(): void
    {
        $r = $this->embed(['status' => 0, 'error' => 'timeout', 'body' => null]);
        $this->assertFalse($r['ok']);
        $this->assertSame('unavailable', $r['status']);
        $this->assertNull($r['vector']);
    }

    public function testHttp429IsRateLimited(): void
    {
        $r = $this->embed(['status' => 429, 'error' => null, 'body' => '{}']);
        $this->assertFalse($r['ok']);
        $this->assertSame('rate_limited', $r['status']);
    }

    public function testHttp5xxIsUnavailable(): void
    {
        foreach ([500, 503] as $code) {
            $this->seen = [];
            $r = $this->embed(['status' => $code, 'error' => null, 'body' => '{}']);
            $this->assertFalse($r['ok']);
            $this->assertSame('unavailable', $r['status']);
        }
    }

    public function testMalformedJsonIsInvalidResponse(): void
    {
        $r = $this->embed(['status' => 200, 'error' => null, 'body' => '{not json']);
        $this->assertFalse($r['ok']);
        $this->assertSame('invalid_response', $r['status']);
    }

    public function testMissingValuesIsInvalidResponse(): void
    {
        $r = $this->embed(['status' => 200, 'error' => null, 'body' => json_encode(['embedding' => []])]);
        $this->assertSame('invalid_response', $r['status']);
    }

    public function testApiKeyOnlyInHeader(): void
    {
        $this->embed(['status' => 200, 'error' => null, 'body' => json_encode(['embedding' => ['values' => [1.0]]])]);
        $call = $this->seen[0];
        $this->assertStringNotContainsString(self::KEY, $call['url']);
        $this->assertStringNotContainsString('key=', $call['url']);
        $this->assertStringNotContainsString(self::KEY, $call['payload']);
        $this->assertContains('x-goog-api-key: ' . self::KEY, $call['headers']);
        $this->assertStringEndsWith(':embedContent', $call['url']);
    }

    public function testTaskTypeAndDimensionalitySent(): void
    {
        $ok = ['status' => 200, 'error' => null, 'body' => json_encode(['embedding' => ['values' => [1.0]]])];
        foreach (['RETRIEVAL_QUERY', 'RETRIEVAL_DOCUMENT'] as $task) {
            $this->seen = [];
            $this->embed($ok, $task);
            $payload = json_decode($this->seen[0]['payload'], true);
            $this->assertSame($task, $payload['taskType']);
            $this->assertSame(config_embedding_dimensions(), $payload['outputDimensionality']);
            $this->assertSame('what is gravity', $payload['content']['parts'][0]['text']);
        }
    }
}
