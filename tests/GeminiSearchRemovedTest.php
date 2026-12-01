<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Spec 02b task 9.2: the catalog-wide Gemini search matcher and the merge helpers are gone.
 *
 * Validates: Requirements 4.11
 */
final class GeminiSearchRemovedTest extends TestCase
{
    private const LIB = __DIR__ . '/../api/lib/';

    private const REMOVED_FUNCTIONS = [
        'gemini_search_match',
        'gemini_filter_items',
        'gemini_result',
        'gemini_log_failure',
        'search_ai_candidates',
        'search_ai',
        'search_ai_rate_limit_take',
        'merge_results',
        'combined_score',
    ];

    private const REMOVED_FILES = [
        'gemini_search_prompt.php',
        'gemini_search_schema.php',
        'merge.php',
    ];

    /** Names (case-insensitive) that must not appear in api/lib code. */
    private const FORBIDDEN_IDENTIFIERS = [
        'gemini_search_prompt',
        'gemini_search_schema',
        'gemini_search_match',
        'search_ai_candidates',
        'search_ai_rate_limit_take',
        'search_ai',
        'merge_results',
        'combined_score',
    ];

    /** @return list<string> */
    private function libFiles(): array
    {
        $files = glob(self::LIB . '*.php') ?: [];
        sort($files);
        return $files;
    }

    private function requireAllLibs(): void
    {
        foreach ($this->libFiles() as $file) {
            require_once $file;
        }
    }

    public function testRemovedFilesDoNotExist(): void
    {
        foreach (self::REMOVED_FILES as $name) {
            $this->assertFileDoesNotExist(self::LIB . $name, $name . ' must be deleted');
        }
    }

    public function testRemovedFunctionsAreNotDefined(): void
    {
        $this->requireAllLibs();
        foreach (self::REMOVED_FUNCTIONS as $fn) {
            $this->assertFalse(function_exists($fn), $fn . '() must no longer exist');
        }
    }

    public function testNoSearchPromptSchemaOrMergeFunctionsAreDefined(): void
    {
        $this->requireAllLibs();
        $user = get_defined_functions()['user'];
        foreach ($user as $fn) {
            $this->assertDoesNotMatchRegularExpression(
                '/^(gemini_search_|merge_|search_ai)/',
                $fn,
                $fn . '() belongs to the removed search/merge code'
            );
        }
    }

    public function testNoLibSourceCodeReferencesRemovedSymbolsOrFiles(): void
    {
        $pattern = '/\b(?:' . implode('|', array_map('preg_quote', self::FORBIDDEN_IDENTIFIERS)) . ')\b|\bmerge\.php\b/i';
        foreach ($this->libFiles() as $file) {
            $source = (string) file_get_contents($file);
            // Examine code only: comments are documentation, not references that load or call anything.
            $code = '';
            foreach (token_get_all($source) as $tok) {
                if (is_array($tok)) {
                    if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $code .= $tok[1];
                } else {
                    $code .= $tok;
                }
            }
            $this->assertSame(
                0,
                preg_match($pattern, $code, $m),
                basename($file) . ' still references removed code: ' . ($m[0] ?? '')
            );
        }
    }
}
