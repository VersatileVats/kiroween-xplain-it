<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/health.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Feature: catalog-and-search, Property 24: Health response and logs never contain configured secret values
 * **Validates: Requirements 21.3**
 */
final class HealthSecretLeakTest extends TestCase
{
    use TestTrait;

    /** Secret generator: always long and distinctive so substring hits are meaningful. */
    private static function secretGen(string $tag): \Eris\Generator
    {
        return Generator\map(
            static fn (string $s): string => $tag . '_' . bin2hex($s) . '_Zq9',
            Generator\string()
        );
    }

    /** @param list<string> $secrets */
    private function assertNoSecret(string $haystack, array $secrets, string $where): void
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $haystack, "secret leaked in $where");
        }
    }

    public function testNoSecretReachesReturnValuesLogsOrCache(): void
    {
        $this->limitTo(100)
            ->forAll(
                self::secretGen('KEY'),
                self::secretGen('DBPW'),
                self::secretGen('TOKEN'),
                self::secretGen('PATH'),
                Generator\elements([0, 200, 401, 403, 500])
            )
            ->then(function (string $apiKey, string $dbPassword, string $token, string $pathPart, int $httpStatus): void {
                $dsn = "mysql:host=db.internal;dbname=prod;user=root;password=$dbPassword";
                $path = '/var/www/' . $pathPart . '/uploads';
                $secrets = [$apiKey, $dbPassword, $token, $dsn, $path, $pathPart];
                $message = "boom $dsn at $path key=$apiKey token=$token";

                $logs = [];
                $logger = static function (string $line) use (&$logs): void {
                    $logs[] = $line;
                };
                $results = [];

                // DB probe: throws with secrets in message.
                $results['db_throw'] = health_check_db(
                    static function () use ($message): never {
                        throw new PDOException($message);
                    },
                    $logger
                );
                // DB probe: returns false.
                $results['db_false'] = health_check_db(static fn () => false, $logger);

                // Filesystem checks: throwing and false-returning.
                $results['fs_throw'] = health_check_uploads_writable(
                    $path,
                    static function (string $d) use ($message): bool {
                        throw new RuntimeException($message);
                    },
                    $logger
                );
                $results['fs_false'] = health_check_uploads_writable($path, static fn (string $d): bool => false, $logger);

                // Extensions and PHP version checks with secret-ish inputs.
                $results['ext'] = health_check_extensions([$apiKey, $token], $logger);
                $results['php'] = health_check_php();

                // Gemini probe: throwing fetcher, and error responses embedding secrets.
                $cache = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_leak_' . bin2hex(random_bytes(6)) . '.json';
                $cache2 = $cache . '.2';
                $cache3 = $cache . '.3';
                try {
                    $results['gemini_throw'] = health_probe_gemini(
                        static function () use ($message): never {
                            throw new RuntimeException($message);
                        },
                        static fn (): int => 1000,
                        $cache,
                        $apiKey,
                        'model-x',
                        $logger
                    );
                    // Cached re-read within TTL.
                    $results['gemini_cached'] = health_probe_gemini(
                        static fn (): array => ['status' => 200, 'body' => null, 'error' => null],
                        static fn (): int => 1010,
                        $cache,
                        $apiKey,
                        'model-x',
                        $logger
                    );
                    $results['gemini_resp'] = health_probe_gemini(
                        static fn (): array => [
                            'status' => $httpStatus,
                            'body' => $message . ' API_KEY_INVALID',
                            'error' => $httpStatus === 0 ? 'transport' : null,
                        ],
                        static fn (): int => 2000,
                        $cache2,
                        $apiKey,
                        'model-x',
                        $logger
                    );
                    $results['gemini_timeout'] = health_probe_gemini(
                        static fn (): array => ['status' => 0, 'body' => $message, 'error' => 'timeout'],
                        static fn (): int => 3000,
                        $cache3,
                        $apiKey,
                        'model-x',
                        $logger
                    );

                    $json = json_encode($results);
                    $this->assertIsString($json);
                    $this->assertNoSecret($json, $secrets, 'json_encode(results)');
                    $this->assertNoSecret(var_export($results, true), $secrets, 'results');
                    $this->assertNoSecret(implode("\n", $logs), $secrets, 'logger output');
                    $this->assertNotEmpty($logs, 'failures should still be logged generically');

                    foreach ([$cache, $cache2, $cache3] as $file) {
                        if (is_file($file)) {
                            $this->assertNoSecret((string) file_get_contents($file), $secrets, 'cache file');
                        }
                    }
                } finally {
                    foreach ([$cache, $cache2, $cache3] as $file) {
                        if (is_file($file)) {
                            @unlink($file);
                        }
                    }
                }
            });
    }
}
