<?php
declare(strict_types=1);

require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/entry_types.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigNarrationTest extends TestCase
{
    /** @return array<string, array{0: array<string,string>, 1: bool}> */
    public static function cases(): array
    {
        $key = ['GEMINI_API_KEY' => 'k'];
        return [
            'flag unset'          => [$key, true],
            'flag unset, no key'  => [[], false],
            'flag false'          => [$key + ['NARRATION_ENABLED' => 'false'], false],
            'flag 0'              => [$key + ['NARRATION_ENABLED' => '0'], false],
            'flag off'            => [$key + ['NARRATION_ENABLED' => 'off'], false],
            'flag no'             => [$key + ['NARRATION_ENABLED' => 'no'], false],
            'flag empty'          => [$key + ['NARRATION_ENABLED' => ''], true],
            'flag blank spaces'   => [$key + ['NARRATION_ENABLED' => '  '], true],
            'flag yes (invalid)'  => [$key + ['NARRATION_ENABLED' => 'yes'], false],
            'flag true'           => [$key + ['NARRATION_ENABLED' => 'true'], true],
            'flag TRUE padded'    => [$key + ['NARRATION_ENABLED' => ' TRUE '], true],
            'flag 1'              => [$key + ['NARRATION_ENABLED' => '1'], true],
            'flag true, no key'   => [['NARRATION_ENABLED' => 'true'], false],
            'flag true, blank key' => [['NARRATION_ENABLED' => 'true', 'GEMINI_API_KEY' => '  '], false],
        ];
    }

    /** @param array<string,string> $source */
    #[DataProvider('cases')]
    public function testNarrationEnabled(array $source, bool $expected): void
    {
        $this->assertSame($expected, config_narration_enabled([$source]));
    }

    public function testExistingEntryTypesAreStillRegistered(): void
    {
        foreach (['seed_grant', 'adjustment', 'welcome_grant', 'explainer_generation'] as $type) {
            $this->assertTrue(entry_type_is_registered($type), $type);
        }
    }

    public function testRegistrationIsIdempotent(): void
    {
        $before = entry_type_all();
        entry_type_register('explainer_generation');
        $this->assertSame($before, entry_type_all());
    }
}
