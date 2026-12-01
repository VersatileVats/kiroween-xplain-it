<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/extensions.php';

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

final class ExtensionCheckTest extends TestCase
{
    use TestTrait;

    /**
     * Feature: catalog-and-search, Property 26: Missing-extension report is exact
     * **Validates: Requirements 22.3**
     */
    public function testMissingExtensionsIsExactForRandomLoadedLists(): void
    {
        $required = required_extensions();
        $this->limitTo(100)
            ->forAll(
                Generator\subset($required),
                Generator\vector(3, Generator\suchThat(
                    static fn(string $s): bool => !in_array(strtolower($s), $required, true),
                    Generator\string()
                )),
                Generator\vector(4, Generator\bool()),
                Generator\bool()
            )
            ->then(function (array $subset, array $extras, array $upper, bool $shuffle) use ($required): void {
                $loaded = [];
                foreach ($subset as $i => $name) {
                    $loaded[] = ($upper[$i % 4] ?? false) ? strtoupper($name) : $name;
                }
                $loaded = array_merge($loaded, $extras);
                if ($shuffle) {
                    $loaded = array_reverse($loaded);
                }

                $expected = array_values(array_filter(
                    $required,
                    static fn(string $e): bool => !in_array($e, array_map('strtolower', $subset), true)
                ));

                $this->assertSame($expected, missing_extensions($loaded));
            });
    }

    public function testFullListReportsNoneAndEmptyReportsAll(): void
    {
        $required = required_extensions();
        $this->assertSame([], missing_extensions($required));
        $this->assertSame($required, missing_extensions([]));
        $this->assertSame(['curl', 'mbstring'], missing_extensions(['PDO_MySQL', 'Json', 'zlib']));
    }

    public function testCheckScriptOutputFormat(): void
    {
        $script = __DIR__ . '/../scripts/check-extensions.php';
        $proc = proc_open(
            [PHP_BINARY, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proc);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        $missing = missing_extensions(get_loaded_extensions());
        if ($missing === []) {
            $this->assertSame(0, $code);
            $this->assertSame('', $stdout);
            $this->assertStringContainsString('OK', $stderr);
        } else {
            $this->assertNotSame(0, $code);
            $this->assertSame(implode(PHP_EOL, $missing) . PHP_EOL, $stdout);
        }
    }
}
