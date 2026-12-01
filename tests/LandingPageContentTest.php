<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Static content, structure and style checks for the #landing section (no database). */
final class LandingPageContentTest extends TestCase
{
    private static function read(string $rel): string
    {
        $s = file_get_contents(__DIR__ . '/../public/' . $rel);
        self::assertNotFalse($s, $rel);
        return $s;
    }

    private static function doc(): DOMDocument
    {
        $prev = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . self::read('index.html'));
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $doc;
    }

    private static function landing(DOMDocument $doc): DOMElement
    {
        $el = $doc->getElementById('landing');
        self::assertInstanceOf(DOMElement::class, $el, '#landing missing');
        return $el;
    }

    /** @return DOMElement[] */
    private static function query(DOMElement $ctx, string $xpath): array
    {
        $x = new DOMXPath($ctx->ownerDocument);
        $out = [];
        foreach ($x->query($xpath, $ctx) as $n) {
            $out[] = $n;
        }
        return $out;
    }

    private static function text(DOMElement $el): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $el->textContent));
    }

    public function testSingleH1(): void
    {
        $landing = self::landing(self::doc());
        $this->assertCount(1, $landing->getElementsByTagName('h1'));
    }

    public function testEverySectionHasIdAndLabelledHeadingInside(): void
    {
        $landing = self::landing(self::doc());
        $sections = self::query($landing, './/section');
        $this->assertNotEmpty($sections);
        foreach ($sections as $sec) {
            $id = $sec->getAttribute('id');
            $this->assertNotSame('', $id, 'section without id');
            $label = $sec->getAttribute('aria-labelledby');
            $this->assertNotSame('', $label, "section #$id has no aria-labelledby");
            $heads = self::query($sec, './/*[@id="' . $label . '" and (self::h1 or self::h2 or self::h3)]');
            $this->assertCount(1, $heads, "section #$id label $label is not a heading inside it");
        }
    }

    public function testHeadingLevelsDoNotSkip(): void
    {
        $landing = self::landing(self::doc());
        $prev = 0;
        foreach (self::query($landing, './/*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6]') as $h) {
            $level = (int) substr($h->nodeName, 1);
            $this->assertLessThanOrEqual(3, $level, 'unexpected heading level ' . $h->nodeName);
            $this->assertLessThanOrEqual($prev + 1, $level, 'heading skips level before: ' . self::text($h));
            $prev = $level;
        }
        $this->assertGreaterThan(0, $prev);
    }

    public function testForbiddenTextAbsent(): void
    {
        $text = self::text(self::landing(self::doc()));
        $forbidden = ['Explain It Back', 'CRON', 'coming soon', '5 credits', 'eli12', 'visual_analogy', 'technical_deep_dive', 'Gemini'];
        foreach ($forbidden as $f) {
            $this->assertStringNotContainsStringIgnoringCase($f, $text, $f);
        }
    }

    public function testRequiredFiguresPresentAndCreditNumbersAllowed(): void
    {
        $text = self::text(self::landing(self::doc()));
        foreach (['100', '20', '10', '24 hours'] as $needle) {
            $this->assertStringContainsString($needle, $text, $needle);
        }
        $count = preg_match_all('/(\d+)\s+(?:free\s+)?credits/i', $text, $m);
        $this->assertGreaterThan(0, $count);
        foreach ($m[1] as $n) {
            $this->assertContains((int) $n, [100, 20, 10, 3], "unexpected credit amount $n");
        }
    }

    public function testNoEmailPasswordOrApiKeyText(): void
    {
        $text = self::text(self::landing(self::doc()));
        $this->assertDoesNotMatchRegularExpression('/[\w.+-]+@[\w-]+\.\w+/', $text);
        $this->assertStringNotContainsStringIgnoringCase('password', $text);
        $this->assertStringNotContainsStringIgnoringCase('api key', $text);
    }

    public function testCallsToActionPresent(): void
    {
        $landing = self::landing(self::doc());
        $this->assertNotEmpty(self::query($landing, './/a[@href="#catalog"]'));
        $this->assertNotEmpty(self::query($landing, './/button[@data-gb-launch]'));
        $this->assertNotEmpty(self::query($landing, './/button[@data-leaderboard-open]'));
        $this->assertNotEmpty(self::query($landing, './/*[@id="landing-hero"]//a[@href="#how-it-works"]'));
        $this->assertNotEmpty(self::query($landing, './/*[@id="how-it-works"]'));
    }

    public function testHowItWorksHasFourStepsInOrder(): void
    {
        $landing = self::landing(self::doc());
        $steps = self::query($landing, './/*[@id="how-it-works"]//*[contains(concat(" ", normalize-space(@class), " "), " step-card ")]');
        $this->assertCount(4, $steps);
        foreach (['Search', 'Generate', 'Collaborate', 'Earn'] as $i => $name) {
            $h3 = self::query($steps[$i], './/h3');
            $this->assertCount(1, $h3);
            $this->assertStringContainsString($name, self::text($h3[0]), "step " . ($i + 1));
        }
    }

    public function testCreditsTableHasSixBodyRows(): void
    {
        $landing = self::landing(self::doc());
        $rows = self::query($landing, './/table[contains(@class,"credits-table")]//tbody/tr');
        $this->assertCount(6, $rows);
    }

    public function testRetainedHeadings(): void
    {
        $text = self::text(self::landing(self::doc()));
        $this->assertStringContainsString('Why I built it', $text);
        $this->assertStringContainsString('Made entirely with Kiro', $text);
        $landing = self::landing(self::doc());
        $this->assertNotEmpty(self::query($landing, './/h2[@id="why-title"]'));
        $this->assertNotEmpty(self::query($landing, './/h2[@id="kiro-title"]'));
    }

    public function testNoScriptImgOrLinkInsideLanding(): void
    {
        $landing = self::landing(self::doc());
        foreach (['script', 'img', 'link'] as $tag) {
            $this->assertCount(0, $landing->getElementsByTagName($tag), $tag);
        }
    }

    public function testSvgsAreDecorative(): void
    {
        $landing = self::landing(self::doc());
        foreach ($landing->getElementsByTagName('svg') as $svg) {
            $this->assertSame('true', $svg->getAttribute('aria-hidden'));
        }
    }

    public function testPreservedIdsExistInFullPage(): void
    {
        $doc = self::doc();
        $ids = ['landing', 'catalog-view', 'search-section', 'generator', 'results', 'my-space', 'ghost-sign',
            'ledger-drawer', 'ledger-panel', 'auth-bar', 'modal-root', 'app-loader'];
        foreach ($ids as $id) {
            $this->assertNotNull($doc->getElementById($id), "#$id missing");
        }
    }

    public function testAssetVersionsAreMajorMinor(): void
    {
        $html = self::read('index.html');
        // The favicon uses a plain integer version and is not a stylesheet or script.
        $count = preg_match_all('/(?:href|src)="(?:css|js)\/[^"?]+\?v=([^"]*)"/', $html, $m);
        $this->assertGreaterThan(0, $count);
        foreach ($m[1] as $v) {
            $this->assertMatchesRegularExpression('/^\d+\.\d+$/', $v);
        }
    }

    public function testStylesheetRules(): void
    {
        $css = self::read('css/styles.css');
        $this->assertStringContainsString('.landing[hidden]', $css);
        $this->assertStringContainsString('.feature-card', $css);
        // overscroll-behavior is allowed; only the smooth-scroll property is banned.
        $this->assertDoesNotMatchRegularExpression('/(?<![\w-])scroll-behavior/', $css);
        $this->assertTrue($this->mediaBlockHasCards($css, 880, 3), 'repeat(3 for .landing-cards under min-width: 880px');
        $this->assertTrue($this->mediaBlockHasCards($css, 560, 2), 'repeat(2 for .landing-cards under min-width: 560px');
    }

    private function mediaBlockHasCards(string $css, int $width, int $cols): bool
    {
        $offset = 0;
        while (preg_match('/@media[^{]*min-width:\s*' . $width . 'px[^{]*\{/', $css, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $open = $m[0][1] + strlen($m[0][0]) - 1;
            $depth = 0;
            $len = strlen($css);
            for ($i = $open; $i < $len; $i++) {
                if ($css[$i] === '{') {
                    $depth++;
                } elseif ($css[$i] === '}' && --$depth === 0) {
                    break;
                }
            }
            $block = substr($css, $open, $i - $open + 1);
            if (preg_match('/\.landing-cards\b[^{}]*\{[^}]*repeat\(\s*' . $cols . '\b/', $block)) {
                return true;
            }
            $offset = $i;
        }
        return false;
    }
}
