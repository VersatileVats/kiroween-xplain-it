<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';

final class EnvelopeTest extends TestCase
{
    use TestTrait;

    private string $logPath = '';
    /** @var string|false */
    private $prevLogPath = false;
    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        envelope_test_mode(true);
        envelope_last_response(['status' => 0, 'body' => '']);
        // Write out anything earlier tests left in the per-request log buffer, before switching files.
        if (function_exists('app_log_flush')) {
            app_log_flush();
        }
        $this->prevLogPath = getenv('APP_LOG_PATH');
        $this->logPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'envelope_test_app_' . uniqid() . '.log';
        $this->tempFiles = [$this->logPath];
        putenv('APP_LOG_PATH=' . $this->logPath);
    }

    protected function tearDown(): void
    {
        if ($this->prevLogPath === false) {
            putenv('APP_LOG_PATH');
        } else {
            putenv('APP_LOG_PATH=' . $this->prevLogPath);
        }
        foreach ($this->tempFiles as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }

    /**
     * Feature: catalog-and-search, Property 19: Envelope success round trip
     *
     * **Validates: Requirements 16.11**
     */
    public function testSuccessEnvelopeRoundTrip(): void
    {
        $scalar = Generators::oneOf(
            Generators::int(),
            Generators::float(),
            Generators::string(),
            Generators::bool(),
            Generators::constant(null)
        );
        $map = Generators::map(
            static function (array $pairs): array {
                $out = [];
                foreach ($pairs as [$k, $v]) {
                    $out['k_' . $k] = $v;
                }
                return $out;
            },
            Generators::seq(Generators::tuple(Generators::string(), $scalar))
        );
        $data = Generators::oneOf(
            $scalar,
            Generators::seq($scalar),
            $map,
            Generators::seq($map)
        );

        $this->limitTo(100)->forAll($data)->then(function ($value): void {
            $json = envelope_success($value);
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            $this->assertTrue($decoded['ok']);
            $this->assertSame(200, envelope_last_response()['status']);
            $this->assertEquals($value, $decoded['data']);
        });
    }

    /** @return array<string, array{int, int}> */
    public static function statusProvider(): array
    {
        return [
            '400' => [400, 400],
            '401' => [401, 401],
            '404' => [404, 404],
            '405' => [405, 405],
            '409' => [409, 409],
            '500' => [500, 500],
        ];
    }

    /**
     * @dataProvider statusProvider
     * Validates: Requirements 3.1-3.7
     */
    public function testErrorStatusMapping(int $status, int $expected): void
    {
        $json = envelope_error($status, 'boom');
        $decoded = json_decode($json, true);

        $this->assertFalse($decoded['ok']);
        $this->assertSame('boom', $decoded['error']);
        $this->assertSame($expected, envelope_last_response()['status']);
    }

    public function testApiErrorMapsThroughHandler(): void
    {
        foreach ([400, 401, 404, 405, 409] as $status) {
            $json = envelope_handle(static function () use ($status): void {
                throw new ApiError($status, 'msg ' . $status);
            });
            $decoded = json_decode($json, true);
            $this->assertFalse($decoded['ok']);
            $this->assertSame('msg ' . $status, $decoded['error']);
            $this->assertSame($status, envelope_last_response()['status']);
        }
    }

    public function testUnexpectedThrowableBecomesGeneric500(): void
    {
        $phpLog = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'envelope_test_php_' . uniqid() . '.log';
        $this->tempFiles[] = $phpLog;
        $prev = ini_set('error_log', $phpLog);
        $apiKey = 'AIza' . str_repeat('a1B2c3D4', 5);
        $message = 'secret SQL detail for jane.doe@example.com ' . $apiKey . ' ' . str_repeat('x', 800);
        try {
            $json = envelope_handle(static function () use ($message): void {
                throw new RuntimeException($message);
            });
        } finally {
            ini_set('error_log', $prev === false ? '' : $prev);
        }

        $this->assertStringNotContainsString('secret', $json);
        $this->assertSame(500, envelope_last_response()['status']);
        $this->assertSame('Internal server error', json_decode($json, true)['error']);

        // Application log: exactly one unhandled_exception line, scrubbed.
        $this->assertFileExists($this->logPath);
        $raw = (string) file_get_contents($this->logPath);
        $lines = array_values(array_filter(explode("\n", $raw), static fn ($l) => trim($l) !== ''));
        $this->assertCount(1, $lines);
        // "YYYY-MM-DD HH:MM:SS UTC | ERROR | <user> | Unhandled RuntimeException: ... at tests/EnvelopeTest.php:<line>"
        $cols = explode(' | ', $lines[0]);
        $this->assertCount(4, $cols);
        $this->assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\d \d\d:\d\d:\d\d UTC\z/', $cols[0]);
        $this->assertSame('ERROR', trim($cols[1]));
        $this->assertStringStartsWith('Unhandled RuntimeException: ', $cols[3]);
        $this->assertMatchesRegularExpression('#at tests/EnvelopeTest\.php:\d+#', $cols[3]);
        $this->assertLessThanOrEqual(APP_LOG_LINE_MAX, mb_strlen($cols[3]));
        $this->assertStringNotContainsString('@', $raw);
        $this->assertStringNotContainsString('AIza', $raw);
        $this->assertStringNotContainsString($apiKey, $raw);

        // PHP error log: scrubbed too.
        $phpLogText = is_file($phpLog) ? (string) file_get_contents($phpLog) : '';
        $this->assertStringContainsString('Unhandled RuntimeException', $phpLogText);
        $this->assertStringNotContainsString('jane.doe@example.com', $phpLogText);
        $this->assertStringNotContainsString($apiKey, $phpLogText);
    }

    public function testRequireUserThrows401WhenMissing(): void
    {
        $this->assertSame(7, envelope_require_user(7));
        $json = envelope_handle(static fn () => envelope_require_user(null));
        $this->assertSame(401, envelope_last_response()['status']);
        $this->assertFalse(json_decode($json, true)['ok']);
    }

    public function testOutOfRangeStatusFallsBackTo500(): void
    {
        envelope_error(200, 'x');
        $this->assertSame(500, envelope_last_response()['status']);
    }
}
