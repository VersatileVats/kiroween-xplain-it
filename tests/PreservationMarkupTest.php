<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Preservation checks (Task 2) that read frontend files as text and need no database.
 * They must pass on unfixed code and keep passing after the fix.
 *
 * **Validates: Requirements 3.1, 3.5, 3.6**
 */
final class PreservationMarkupTest extends TestCase
{
    private function read(string $rel): string
    {
        $text = file_get_contents(__DIR__ . '/../' . $rel);
        $this->assertNotFalse($text, $rel);
        return $text;
    }

    /** Body of the first `function name(...) { ... }` or `window.name = function (...) { ... }`. */
    private function braceBody(string $src, int $openPos): string
    {
        $depth = 0;
        $len = strlen($src);
        for ($i = $openPos; $i < $len; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, $openPos, $i - $openPos + 1);
                }
            }
        }
        $this->fail('unbalanced braces');
    }

    private function bodyAfter(string $src, string $pattern): string
    {
        $this->assertSame(1, preg_match($pattern, $src, $m, PREG_OFFSET_CAPTURE), $pattern);
        $pos = strpos($src, '{', $m[0][1]);
        $this->assertNotFalse($pos);
        return $this->braceBody($src, $pos);
    }

    public function testLoaderMarkupKeepsMessageAndAriaHidden(): void
    {
        $html = $this->read('public/index.html');
        $this->assertMatchesRegularExpression('/<div id="app-loader"[^>]*\baria-hidden="true"[^>]*\bhidden\b/', $html);
        $this->assertMatchesRegularExpression('/<p id="app-loader-msg"[^>]*>/', $html);
        $this->assertStringContainsString('role="status"', $html);
    }

    public function testBodyIsLoadingLocksScroll(): void
    {
        $css = $this->read('public/css/styles.css');
        $this->assertMatchesRegularExpression('/body\.is-loading\s*\{[^}]*overflow:\s*hidden/', $css);
    }

    public function testShowLoaderSetsMessageLockAndAriaHidden(): void
    {
        $js = $this->read('public/js/loader.js');
        $show = $this->bodyAfter($js, '/window\.showLoader\s*=\s*function/');
        $this->assertStringContainsString('app-loader-msg', $js);
        $this->assertMatchesRegularExpression('/\.msg\.textContent\s*=/', $show);
        $this->assertMatchesRegularExpression('/\.hidden\s*=\s*false/', $show);
        $this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]aria-hidden[\'"]\s*,\s*[\'"]false[\'"]\s*\)/', $show);
        $this->assertMatchesRegularExpression('/classList\.add\(\s*[\'"]is-loading[\'"]\s*\)/', $show);
    }

    public function testHideLoaderReversesMessageLockAndAriaHidden(): void
    {
        $js = $this->read('public/js/loader.js');
        $hide = $this->bodyAfter($js, '/window\.hideLoader\s*=\s*function/');
        $this->assertMatchesRegularExpression('/\.hidden\s*=\s*true/', $hide);
        $this->assertMatchesRegularExpression('/setAttribute\(\s*[\'"]aria-hidden[\'"]\s*,\s*[\'"]true[\'"]\s*\)/', $hide);
        $this->assertMatchesRegularExpression('/classList\.remove\(\s*[\'"]is-loading[\'"]\s*\)/', $hide);
    }

    public function testSearchSubmitHandlerStillExistsAndRunsSearch(): void
    {
        $js = $this->read('public/js/search.js');
        $submit = $this->bodyAfter($js, '/form\.addEventListener\(\s*[\'"]submit[\'"]\s*,\s*function/');
        $this->assertStringContainsString('preventDefault', $submit);
        $this->assertStringContainsString('runSearch(q)', $submit);
        $this->assertStringContainsString('loadCatalog(1)', $submit);
        $this->assertStringContainsString("window.Api.get('search'", $js);
    }

    public function testNoPerKeystrokeSearchListeners(): void
    {
        $js = $this->read('public/js/search.js');

        // Key events on the input must never exist.
        $this->assertDoesNotMatchRegularExpression(
            '/input\.addEventListener\(\s*[\'"](keyup|keydown|keypress)[\'"]/',
            $js
        );

        // Any input/search listener must not call runSearch (inline or through a named handler).
        $count = preg_match_all(
            '/input\.addEventListener\(\s*[\'"](?:input|search|change)[\'"]\s*,\s*(function\b[^{]*|[A-Za-z_$][\w$]*)/',
            $js,
            $matches,
            PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        );
        $this->assertNotFalse($count);
        foreach ($matches as $m) {
            $handler = $m[1][0];
            if (str_starts_with($handler, 'function')) {
                $body = $this->braceBody($js, strpos($js, '{', $m[1][1]));
            } else {
                $this->assertSame(
                    1,
                    preg_match('/function\s+' . preg_quote($handler, '/') . '\s*\(/', $js, $fm, PREG_OFFSET_CAPTURE),
                    'handler ' . $handler
                );
                $body = $this->braceBody($js, strpos($js, '{', $fm[0][1]));
            }
            $this->assertStringNotContainsString('runSearch', $body, 'per-keystroke search in ' . $handler);
            $this->assertStringNotContainsString("Api.get('search'", $body);
        }
    }
}
