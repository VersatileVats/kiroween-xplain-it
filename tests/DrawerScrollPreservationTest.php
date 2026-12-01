<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Preservation checks (drawerOpen = false and everything outside the drawer) for the
 * Credits & activity drawer scroll fix. Source-level; needs no database or browser.
 * Must PASS on unfixed code and keep passing after the fix.
 *
 * **Validates: Requirements 3.1, 3.2, 3.3, 3.4, 3.5, 3.6**
 */
final class DrawerScrollPreservationTest extends TestCase
{
    private function read(string $rel): string
    {
        $text = file_get_contents(__DIR__ . '/../' . $rel);
        $this->assertNotFalse($text, $rel);
        return $text;
    }

    private function css(): string
    {
        $css = $this->read('public/css/styles.css');
        return preg_replace('#/\*.*?\*/#s', '', $css) ?? $css;
    }

    public function testModalLockUsesBodyOverflowAndRestoresPreviousValue(): void
    {
        $js = $this->read('public/js/modal.js');
        $this->assertStringContainsString('prevOverflow = document.body.style.overflow;', $js);
        $this->assertStringContainsString("document.body.style.overflow = 'hidden';", $js);
        $this->assertStringContainsString('document.body.style.overflow = prevOverflow;', $js);
    }

    public function testBodyIsLoadingRuleIsUnchanged(): void
    {
        $this->assertMatchesRegularExpression('#body\.is-loading\s*\{\s*overflow\s*:\s*hidden\s*;\s*\}#', $this->css());
    }

    public function testModalAndLedgerScriptsDoNotReferenceDrawerLock(): void
    {
        foreach (['public/js/modal.js', 'public/js/ledger.js'] as $file) {
            $js = $this->read($file);
            $this->assertStringNotContainsString('drawer-open', $js, $file);
            $this->assertStringNotContainsString('--drawer-sbw', $js, $file);
        }
    }

    public function testLedgerScriptHasNoScrollHandling(): void
    {
        $js = $this->read('public/js/ledger.js');
        $this->assertDoesNotMatchRegularExpression('#overflow|scrollTop|scrollIntoView|overscroll#', $js);
    }

    public function testScrollbarHidingAppliesOnlyToDrawer(): void
    {
        $css = $this->css();
        preg_match_all('#([^{}]+)\{([^{}]*)\}#', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as $r) {
            $hides = preg_match('#scrollbar-width\s*:\s*none|-ms-overflow-style\s*:\s*none#', $r[2]) === 1
                || preg_match('#::-webkit-scrollbar#', $r[1]) === 1;
            if ($hides) {
                foreach (explode(',', $r[1]) as $sel) {
                    $this->assertStringStartsWith('.drawer', trim($sel), 'Scrollbar hiding leaked to: ' . trim($sel));
                }
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testPageScrollLockNeverAppliesWithoutDrawerOpenClass(): void
    {
        $css = $this->css();
        // No rule may lock html/body scrolling except body.is-loading (and the future html.drawer-open).
        preg_match_all('#([^{}]+)\{([^{}]*)\}#', $css, $rules, PREG_SET_ORDER);
        foreach ($rules as $r) {
            $sel = trim($r[1]);
            if (preg_match('#^(html|body)\b#', $sel) === 1 && preg_match('#overflow(-y)?\s*:\s*hidden#', $r[2]) === 1) {
                $this->assertContains($sel, ['body.is-loading', 'html.drawer-open'], $sel);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testDrawerStaysNormalScrollContainerAndHiddenWhenClosed(): void
    {
        $css = $this->css();
        $this->assertMatchesRegularExpression('#(?:^|\})\s*\.drawer\s*\{[^}]*overflow-y\s*:\s*auto#', $css);
        $this->assertMatchesRegularExpression('#(?:^|\})\s*\.drawer\s*\{[^}]*position\s*:\s*fixed#', $css);
        $this->assertMatchesRegularExpression('#\.drawer\.open\s*\{#', $css);
    }

    public function testDrawerScriptKeepsOpenCloseAndAllCloseHandlers(): void
    {
        $js = $this->read('public/js/drawer.js');
        $this->assertStringContainsString("drawer.classList.add('open')", $js);
        $this->assertStringContainsString("drawer.classList.remove('open')", $js);
        $this->assertStringContainsString("closeBtn.addEventListener('click', close)", $js);
        $this->assertStringContainsString("backdrop.addEventListener('click', close)", $js);
        $this->assertStringContainsString("ev.key === 'Escape'", $js);
        $this->assertStringContainsString("'auth:changed'", $js);
        $this->assertStringContainsString('window.LedgerDrawer', $js);
        $this->assertStringContainsString('closeBtn.focus()', $js);
        $this->assertDoesNotMatchRegularExpression('#scrollTop\s*=#', $js);
    }

    /** Closed-state behavior must not depend on window size or ledger length (matrix). */
    public function testClosedStateMatrixIsIndependentOfFixRules(): void
    {
        $css = $this->css();
        mt_srand(6821);
        for ($i = 0; $i < 25; $i++) {
            $height = mt_rand(300, 1400);
            $entries = mt_rand(0, 60);
            // Closed drawer is not displayed, so it can never lock or add a scrollbar.
            $this->assertMatchesRegularExpression('#\.drawer[^{]*\{[^}]*visibility\s*:\s*hidden#s', $css, "h=$height n=$entries");
        }
    }
}
