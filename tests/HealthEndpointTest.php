<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/health.php';

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the health endpoint (api/health.php) using injected DB,
 * filesystem and Gemini transport.
 * **Validates: Requirements 21.7, 21.9, 21.10, 21.12, 21.13**
 */
final class HealthEndpointTest extends TestCase
{
    private const KEY = 'AIzaSECRETKEY_abc123XYZ';
    private const TOKEN = 'tok_SECRET_987';

    /** @var array<string,int> */
    private array $calls;
    /** @var list<string> */
    private array $cacheFiles = [];
    private bool $prevMode;

    protected function setUp(): void
    {
        $this->prevMode = envelope_test_mode();
        envelope_test_mode(true);
        $this->calls = ['db' => 0, 'fs' => 0, 'fetch' => 0];
    }

    protected function tearDown(): void
    {
        envelope_test_mode($this->prevMode);
        foreach ($this->cacheFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    /** @param array<string,mixed> $over */
    private function deps(array $over = [], array $fetchResp = ['status' => 200, 'body' => '{}', 'error' => null]): array
    {
        $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_hep_' . bin2hex(random_bytes(6)) . '.json';
        $this->cacheFiles[] = $cache;
        return $over + [
            'enabled' => 'true',
            'token' => null,
            'php_version' => '8.2.0',
            'loaded_extensions' => required_extensions(),
            'db' => function () {
                $this->calls['db']++;
                return true;
            },
            'uploads_dir' => '/fake/uploads',
            'uploads_writable' => function (string $d): bool {
                $this->calls['fs']++;
                return true;
            },
            'gemini_key' => self::KEY,
            'fetcher' => function () use ($fetchResp): array {
                $this->calls['fetch']++;
                return $fetchResp;
            },
            'clock' => static fn (): int => 5000,
            'cache_path' => $cache,
            'logger' => static function (string $l): void {
            },
        ];
    }

    /** @return array{0:int,1:array} */
    private function call(string $method, array $query, array $headers, array $deps): array
    {
        $out = health_handle($method, $query, $headers, $deps);
        $this->assertIsString($out);
        $decoded = json_decode($out, true);
        $this->assertIsArray($decoded);
        return [envelope_last_response()['status'], $decoded];
    }

    private function assertNoChecksRan(): void
    {
        $this->assertSame(['db' => 0, 'fs' => 0, 'fetch' => 0], $this->calls);
    }

    public function testDisabledReturns404AndRunsNoCheck(): void
    {
        foreach ([null, '', 'false', '0', 'no'] as $raw) {
            $d = $this->deps(['enabled' => $raw]);
            [$status, $body] = $this->call('GET', ['probe' => 'gemini'], [], $d);
            $this->assertSame(404, $status);
            $this->assertSame(['ok' => false, 'error' => 'Not found'], $body);
        }
        $this->assertNoChecksRan();
    }

    public function testDisabledBeatsMethodAndToken(): void
    {
        $d = $this->deps(['enabled' => 'false', 'token' => self::TOKEN]);
        [$status] = $this->call('POST', [], ['X-Health-Token' => 'wrong'], $d);
        $this->assertSame(404, $status);
        $this->assertNoChecksRan();
    }

    public function testTokenMismatchAndMissingReturn403WithNoChecks(): void
    {
        $d = $this->deps(['token' => self::TOKEN]);
        [$status, $body] = $this->call('GET', [], ['X-Health-Token' => 'nope'], $d);
        $this->assertSame(403, $status);
        $this->assertFalse($body['ok']);

        [$status] = $this->call('GET', [], [], $d);
        $this->assertSame(403, $status);

        [$status] = $this->call('GET', ['probe' => 'gemini'], ['X-Health-Token' => ''], $d);
        $this->assertSame(403, $status);
        $this->assertNoChecksRan();
    }

    public function testCorrectTokenReturns200CaseInsensitiveHeader(): void
    {
        $d = $this->deps(['token' => self::TOKEN]);
        [$status, $body] = $this->call('GET', [], ['x-health-token' => self::TOKEN], $d);
        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertTrue($body['data']['ready']);
    }

    public function testNoTokenConfiguredNeedsNoHeader(): void
    {
        [$status] = $this->call('GET', [], [], $this->deps());
        $this->assertSame(200, $status);
    }

    public function testNonGetReturns405WithNoChecks(): void
    {
        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $m) {
            [$status, $body] = $this->call($m, [], ['X-Health-Token' => self::TOKEN], $this->deps(['token' => self::TOKEN]));
            $this->assertSame(405, $status, $m);
            $this->assertFalse($body['ok']);
        }
        $this->assertNoChecksRan();
    }

    public function testMethodBeatsToken(): void
    {
        [$status] = $this->call('POST', [], ['X-Health-Token' => 'wrong'], $this->deps(['token' => self::TOKEN]));
        $this->assertSame(405, $status);
        $this->assertNoChecksRan();
    }

    public function testGeminiSkippedWithoutProbeAndFetcherNotCalled(): void
    {
        foreach ([[], ['probe' => 'other'], ['probe' => '']] as $q) {
            [$status, $body] = $this->call('GET', $q, [], $this->deps());
            $this->assertSame(200, $status);
            $this->assertSame('skipped', $body['data']['gemini_reachable']);
            $this->assertTrue($body['data']['gemini_configured']);
        }
        $this->assertSame(0, $this->calls['fetch']);
    }

    /** @return array<string,array{0:array,1:string}> */
    public static function probeProvider(): array
    {
        return [
            'ok' => [['status' => 200, 'body' => '{}', 'error' => null], 'ok'],
            'unauthorized' => [['status' => 403, 'body' => '', 'error' => null], 'unauthorized'],
            'unreachable status' => [['status' => 500, 'body' => '', 'error' => null], 'unreachable'],
            'unreachable transport' => [['status' => 0, 'body' => null, 'error' => 'transport'], 'unreachable'],
        ];
    }

    /** @dataProvider probeProvider */
    public function testProbeReportsStatus(array $resp, string $expected): void
    {
        [$status, $body] = $this->call('GET', ['probe' => 'gemini'], [], $this->deps([], $resp));
        $this->assertSame(200, $status);
        $this->assertSame($expected, $body['data']['gemini_reachable']);
        $this->assertSame(1, $this->calls['fetch']);
    }

    public function testProbeNotConfigured(): void
    {
        foreach ([null, '', '   '] as $key) {
            [, $body] = $this->call('GET', ['probe' => 'gemini'], [], $this->deps(['gemini_key' => $key]));
            $this->assertSame('not_configured', $body['data']['gemini_reachable']);
            $this->assertFalse($body['data']['gemini_configured']);
        }
        $this->assertSame(0, $this->calls['fetch']);
    }

    public function testResponseHasExactlyDocumentedKeys(): void
    {
        [, $body] = $this->call('GET', ['probe' => 'gemini'], [], $this->deps());
        $this->assertSame(['ok', 'data'], array_keys($body));
        $keys = array_keys($body['data']);
        sort($keys);
        $expected = ['db_ok', 'extensions', 'gemini_configured', 'gemini_reachable', 'php_version', 'ready', 'uploads_writable'];
        $this->assertSame($expected, $keys);
        $this->assertSame(required_extensions(), array_keys($body['data']['extensions']));
        foreach ($body['data']['extensions'] as $v) {
            $this->assertIsBool($v);
        }
        $this->assertSame(1, $this->calls['db']);
        $this->assertSame(1, $this->calls['fs']);
    }

    public function testFailedChecksReportNotReady(): void
    {
        $d = $this->deps(['db' => static fn () => throw new PDOException('x')]);
        [, $body] = $this->call('GET', [], [], $d);
        $this->assertFalse($body['data']['db_ok']);
        $this->assertFalse($body['data']['ready']);

        $d = $this->deps(['uploads_writable' => static fn (string $p): bool => false]);
        [, $body] = $this->call('GET', [], [], $d);
        $this->assertFalse($body['data']['uploads_writable']);
        $this->assertFalse($body['data']['ready']);
    }

    public function testNoSecretValuesInResponse(): void
    {
        $dbSecret = 'DBPASSWORD_s3cret';
        $d = $this->deps([
            'token' => self::TOKEN,
            'db' => static fn () => throw new PDOException("mysql:host=h;password=$dbSecret"),
        ]);
        foreach ([[], ['probe' => 'gemini']] as $q) {
            $out = health_handle('GET', $q, ['X-Health-Token' => self::TOKEN], $d);
            $this->assertStringNotContainsString(self::KEY, $out);
            $this->assertStringNotContainsString(self::TOKEN, $out);
            $this->assertStringNotContainsString($dbSecret, $out);
        }
        // Error responses also leak nothing.
        $out = health_handle('GET', [], ['X-Health-Token' => 'bad'], $d);
        $this->assertStringNotContainsString(self::TOKEN, $out);
        $this->assertStringNotContainsString(self::KEY, $out);
    }

    public function testNoLedgerRowsOrPdoUse(): void
    {
        $pdo = $this->getMockBuilder(PDO::class)->disableOriginalConstructor()->getMock();
        $pdo->expects($this->never())->method($this->anything());

        // The injected probe holds the throwing PDO but never uses it; the
        // endpoint has no other path to the database or to credit_apply.
        $d = $this->deps(['db' => static fn () => $pdo instanceof PDO]);
        [$status, $body] = $this->call('GET', ['probe' => 'gemini'], [], $d);
        $this->assertSame(200, $status);
        $this->assertTrue($body['data']['db_ok']);
    }
}
