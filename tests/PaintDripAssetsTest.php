<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Static asset checks for the landing ghost and the cache-busting versions (file reads only). */
final class PaintDripAssetsTest extends TestCase
{
    private static function read(string $rel): string
    {
        $s = file_get_contents(__DIR__ . '/../public/' . $rel);
        self::assertNotFalse($s, $rel);
        return $s;
    }

    /** The #ghost-busters section markup. */
    private static function panel(): string
    {
        $html = self::read('index.html');
        self::assertSame(1, preg_match('/<section\b[^>]*\bid="ghost-busters"[^>]*>.*?<\/section>/s', $html, $m));
        return $m[0];
    }

    /** All svg elements in the #ghost-busters panel. */
    private static function panelSvgs(): array
    {
        preg_match_all('/<svg\b[^>]*>.*?<\/svg>/s', self::panel(), $m);
        return $m[0];
    }

    public function testPanelHoldsExactlyOneTriGhostSvg(): void
    {
        $svgs = self::panelSvgs();
        $this->assertCount(1, $svgs);
        preg_match('/<svg\b[^>]*>/', $svgs[0], $open);
        $this->assertStringContainsString('aria-hidden="true"', $open[0]);
        $this->assertStringContainsString('viewBox="0 0 32 32"', $open[0]);
        $this->assertStringContainsString('width="120"', $open[0]);
        $this->assertStringContainsString('height="120"', $open[0]);
    }

    public function testGhostIsPlainWhite(): void
    {
        $html = self::read('index.html');
        $this->assertSame(1, substr_count($html, 'id="lg-ghost-body"'));
        $this->assertStringNotContainsString('lg-ghost-clip', $html);
        $svg = self::panelSvgs()[0];
        $this->assertSame(0, preg_match('/<rect\b/', $svg));
        $this->assertSame(1, preg_match('/<use\b[^>]*href="#lg-ghost-body"[^>]*fill="#fff"/', $svg));
    }

    public function testPanelHasNoOldGreenOrLavender(): void
    {
        $panel = strtolower(self::panel());
        $this->assertStringNotContainsString('#7ee081', $panel);
        $this->assertStringNotContainsString('#c4b0ff', $panel);
    }

    public function testNoTrioClassesAnywhereInHtml(): void
    {
        $html = self::read('index.html');
        foreach (['lg-trio', 'lg-b1', 'lg-b2', 'lg-b3'] as $cls) {
            $this->assertStringNotContainsString($cls, $html, $cls);
        }
    }

    public function testGhostButtonIsUnchanged(): void
    {
        $this->assertSame(
            1,
            preg_match(
                '/<button\b(?=[^>]*\bclass="landing-cta landing-cta-ghost")(?=[^>]*\bdata-gb-launch\b)[^>]*>Play Ghost Busters<\/button>/',
                self::panel()
            )
        );
    }

    public function testCssHasNoTrioSelectors(): void
    {
        $css = self::read('css/styles.css');
        $this->assertDoesNotMatchRegularExpression('/\.lg-trio\b/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.lg-b2\b/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.lg-b3\b/', $css);
    }

    public function testBobUsesOnlyTransformInsideNoPreferenceBlock(): void
    {
        $css = self::read('css/styles.css');
        $this->assertSame(
            1,
            preg_match('/@media \(prefers-reduced-motion: no-preference\)\s*\{\s*\.lg-bob\s*\{([^}]*)\}\s*@keyframes lg-bob\s*\{(.*?)\n\s*\}\s*\n\}/s', $css, $m),
            'bob rule and keyframes must sit in one no-preference block'
        );
        $this->assertStringContainsString('animation: lg-bob', $m[1]);
        // Keyframe declarations: every property must be transform.
        preg_match_all('/\{([^}]*)\}/', $m[2], $blocks);
        foreach ($blocks[1] as $decls) {
            foreach (array_filter(array_map('trim', explode(';', $decls))) as $decl) {
                $this->assertStringStartsWith('transform:', $decl);
            }
        }
        $this->assertGreaterThanOrEqual(2, count($blocks[1]));
    }

    public function testAssetVersions(): void
    {
        $html = self::read('index.html');
        $this->assertStringContainsString('css/styles.css?v=14.8', $html);
        $this->assertStringContainsString('js/paintdrip.js?v=1.6', $html);
    }
}
