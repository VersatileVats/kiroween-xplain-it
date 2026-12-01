<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/db_guard.php';

/**
 * Feature: catalog-and-search, Property 27: Test-database guard accepts exactly names ending in `_test`.
 *
 * **Validates: Requirements 22.6**
 */
final class TestDbGuardTest extends TestCase
{
    use TestTrait;

    public function testAcceptsExactlyNamesEndingInTest(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::string(), Generators::elements(
                ['', '_test', '_TEST', '_Test', 'test', '_test_', '_test ', '_test_x', '_tes', 'test_', ' _test', "_test\n"]
            ))
            ->then(function (string $s, string $tail): void {
                // Random names with an arbitrary suffix: allowed iff it ends in `_test` after a non-empty prefix.
                $name = $s . $tail;
                $expected = substr($name, -5) === '_test' && strlen($name) > 5;
                $this->assertSame($expected, test_db_name_allowed($name), 'name=' . json_encode($name));
            });
    }

    public function testNamesWithSuffixAreAccepted(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::suchThat(fn (string $s) => $s !== '', Generators::string()))
            ->then(function (string $s): void {
                $this->assertTrue(test_db_name_allowed($s . '_test'));
            });
    }

    public function testEdgeCases(): void
    {
        foreach (['', 'test', '_test', 'x_test_', 'x_TEST', 'x_test ', "x_test\n", '_test_x', 'x_tes'] as $bad) {
            $this->assertFalse(test_db_name_allowed($bad), json_encode($bad));
        }
        foreach (['x_test', 'xplain_test', 'a_test_test'] as $good) {
            $this->assertTrue(test_db_name_allowed($good), $good);
        }
    }
}
