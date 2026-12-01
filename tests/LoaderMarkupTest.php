<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Bug condition exploration (isBugCondition_a): the loader markup must use no SMIL,
 * a 660px logo cap and a reduced-motion rule. Reads files as text, needs no database.
 * Expected to FAIL on unfixed code (SMIL elements, 440px cap).
 *
 * **Validates: Requirements 1.1, 1.2, 2.1, 2.2**
 */
final class LoaderMarkupTest extends TestCase
{
    private function read(string $rel): string
    {
        $text = file_get_contents(__DIR__ . '/../' . $rel);
        $this->assertNotFalse($text, $rel);
        return $text;
    }

    private function loaderMarkup(): string
    {
        $html = $this->read('public/index.html');
        $this->assertSame(1, preg_match('#<div id="app-loader".*?<p id="app-loader-msg"#s', $html, $m));
        return $m[0];
    }

    public function testLoaderMarkupHasNoSmilAnimation(): void
    {
        $markup = $this->loaderMarkup();
        $this->assertStringNotContainsString('animateTransform', $markup);
        $this->assertDoesNotMatchRegularExpression('/<animate\b/i', $markup);
    }

    public function testLoaderLogoWidthIsCappedAt660(): void
    {
        $css = $this->read('public/css/styles.css');
        $this->assertSame(1, preg_match('/\.app-loader-logo\s*\{[^}]*\}/', $css, $m));
        $this->assertMatchesRegularExpression('/width:\s*min\(660px,\s*86vw\)/', $m[0]);
    }

    public function testReducedMotionDisablesLoaderAnimations(): void
    {
        $css = $this->read('public/css/styles.css');
        $found = preg_match_all(
            '/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{[^@]*?app-loader[^@]*?animation:\s*none/s',
            $css
        );
        $this->assertGreaterThan(0, $found, 'no reduced-motion block turns loader animations off');
    }
}
