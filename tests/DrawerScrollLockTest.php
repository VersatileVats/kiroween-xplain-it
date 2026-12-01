<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Bug condition exploration (isBugCondition: drawerOpen = true) for the Credits & activity
 * drawer. Source-level checks of styles.css and drawer.js; needs no database or browser.
 * Expected to FAIL on unfixed code (default scrollbar, no overscroll containment, no page lock).
 *
 * **Validates: Requirements 1.1, 1.2, 1.3, 2.1, 2.2, 2.3**
 */
final class DrawerScrollLockTest extends TestCase
{
    private function read(string $rel): string
    {
        $text = file_get_contents(__DIR__ . '/../' . $rel);
        $this->assertNotFalse($text, $rel);
        return $text;
    }

    /** Body of the first rule whose selector is exactly $selector. */
    private function rule(string $css, string $selector): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
        $pattern = '#(?:^|\})\s*' . preg_quote($selector, '#') . '\s*\{([^}]*)\}#';
        return preg_match($pattern, $css, $m) === 1 ? $m[1] : '';
    }

    public function testDrawerContainsOverscroll(): void
    {
        $body = $this->rule($this->read('public/css/styles.css'), '.drawer');
        $this->assertMatchesRegularExpression('#overscroll-behavior\s*:\s*contain#', $body);
    }

    public function testDrawerHidesScrollbarButStaysScrollable(): void
    {
        $css = $this->read('public/css/styles.css');
        $body = $this->rule($css, '.drawer');
        $this->assertMatchesRegularExpression('#overflow-y\s*:\s*auto#', $body);
        $this->assertMatchesRegularExpression('#scrollbar-width\s*:\s*none#', $body);
        $webkit = $this->rule($css, '.drawer::-webkit-scrollbar');
        $this->assertMatchesRegularExpression('#display\s*:\s*none#', $webkit);
    }

    public function testOpenDrawerLocksPageScrollWithoutLayoutShift(): void
    {
        $body = $this->rule($this->read('public/css/styles.css'), 'html.drawer-open');
        $this->assertMatchesRegularExpression('#overflow\s*:\s*hidden#', $body);
        $this->assertMatchesRegularExpression('#padding-right\s*:\s*var\(--drawer-sbw,\s*0px\)#', $body);
    }

    public function testDrawerScriptTogglesPageLockClassAndProperty(): void
    {
        $js = $this->read('public/js/drawer.js');
        $this->assertStringContainsString('drawer-open', $js);
        $this->assertStringContainsString('document.documentElement', $js);
        $this->assertMatchesRegularExpression('#setProperty\(\s*[\'"]--drawer-sbw[\'"]#', $js);
        $this->assertMatchesRegularExpression('#removeProperty\(\s*[\'"]--drawer-sbw[\'"]#', $js);
        $this->assertMatchesRegularExpression('#classList\.add\(\s*[\'"]drawer-open[\'"]#', $js);
        $this->assertMatchesRegularExpression('#classList\.remove\(\s*[\'"]drawer-open[\'"]#', $js);
    }

    public function testDrawerScriptDoesNotWriteBodyOverflow(): void
    {
        $js = $this->read('public/js/drawer.js');
        $this->assertDoesNotMatchRegularExpression('#body\.style\.overflow#', $js);
    }
}
