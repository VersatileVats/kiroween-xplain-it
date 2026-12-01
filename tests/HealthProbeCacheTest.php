<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/health.php';

/**
 * Feature: 01-catalog-and-search, Property 25: Gemini probe cache respects
 * the 60-second window.
 *
 * **Validates: Requirements 21.8**
 */
final class HealthProbeCacheTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;
    private const KEY = 'SECRET-KEY-abc123XYZ';
    private const ERROR_TEXT = 'boom-internal-error-text';

    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        foreach ($this->paths as $p) {
            if (is_file($p)) {
                @unlink($p);
            }
        }
        $this->paths = [];
    }

    private function tempPath(): string
    {
        $p = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_probe_test_' . bin2hex(random_bytes(8)) . '.json';
        $this->paths[] = $p;
        return $p;
    }

    /** @return array{0:callable,1:\ArrayObject} fetcher and call counter */
    private function fetcher(int $http, ?string $error = null): array
    {
        $calls = new \ArrayObject(['n' => 0]);
        $fn = static function (string $url, array $headers, int $timeout) use ($calls, $http, $error): array {
            $calls['n'] = $calls['n'] + 1;
            return ['status' => $http, 'body' => self::ERROR_TEXT, 'error' => $error];
        };
        return [$fn, $calls];
    }

    private function outcomes(): mixed
    {
        // [http status, transport error, expected status]
        return Generator\elements(
            [200, null, 'ok'],
            [401, null, 'unauthorized'],
            [403, null, 'unauthorized'],
            [500, null, 'unreachable'],
            [0, 'timeout', 'unreachable'],
        );
    }

    public function testWithinWindowUsesCacheAtOrAfterWindowRefetches(): void
    {
        $this->limitTo(self::ITERATIONS)->forAll(
            Generator\choose(1, 2000000000),
            Generator\choose(0, 59),
            Generator\choose(60, 100000),
            $this->outcomes()
        )->then(function (int $t0, int $within, int $after, array $outcome): void {
            [$http, $err, $expected] = $outcome;
            $path = $this->tempPath();
            [$fetch, $calls] = $this->fetcher($http, $err);
            $now = $t0;
            $clock = static function () use (&$now): int {
                return $now;
            };
            $log = static function (string $line): void {
            };

            $first = health_probe_gemini($fetch, $clock, $path, self::KEY, 'm', $log);
            $this->assertSame($expected, $first);
            $this->assertSame(1, $calls['n']);

            $now = $t0 + $within;
            $second = health_probe_gemini($fetch, $clock, $path, self::KEY, 'm', $log);
            $this->assertSame($first, $second);
            $this->assertSame(1, $calls['n'], 'no fetch within the 60s window');

            $now = $t0 + $after;
            health_probe_gemini($fetch, $clock, $path, self::KEY, 'm', $log);
            $this->assertSame(2, $calls['n'], 'exactly one new fetch at >= 60s');

            $raw = (string) file_get_contents($path);
            $this->assertStringNotContainsString(self::KEY, $raw);
            $this->assertStringNotContainsString(self::ERROR_TEXT, $raw);
            $data = json_decode($raw, true);
            $this->assertSame(['status', 'ts'], array_keys($data));
            $this->assertSame($t0 + $after, $data['ts']);
        });
    }

    public function testExactlySixtySecondsRefetches(): void
    {
        $path = $this->tempPath();
        [$fetch, $calls] = $this->fetcher(200);
        $now = 1000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        health_probe_gemini($fetch, $clock, $path, self::KEY, 'm');
        $now = 1059;
        health_probe_gemini($fetch, $clock, $path, self::KEY, 'm');
        $this->assertSame(1, $calls['n']);
        $now = 1060;
        health_probe_gemini($fetch, $clock, $path, self::KEY, 'm');
        $this->assertSame(2, $calls['n']);
    }

    public function testNotConfiguredNeverFetchesOrWritesCache(): void
    {
        $this->limitTo(self::ITERATIONS)->forAll(
            Generator\choose(1, 2000000000),
            Generator\elements('', ' ', "\t", '   ')
        )->then(function (int $t0, string $blankKey): void {
            $path = $this->tempPath();
            [$fetch, $calls] = $this->fetcher(200);
            $clock = static fn (): int => $t0;
            foreach ([$blankKey, null] as $key) {
                if ($key === null) {
                    // Explicit blank only; null would fall back to the environment.
                    continue;
                }
                $res = health_probe_gemini($fetch, $clock, $path, $key, 'm');
                $this->assertSame('not_configured', $res);
            }
            $this->assertSame(0, $calls['n']);
            $this->assertFileDoesNotExist($path);
        });
    }
}
