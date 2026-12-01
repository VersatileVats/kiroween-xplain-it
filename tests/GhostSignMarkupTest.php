<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Static markup, style and cache-busting checks for the Ghost_Sign launcher (no database). */
final class GhostSignMarkupTest extends TestCase
{
    private static function read(string $rel): string
    {
        $s = file_get_contents(__DIR__ . '/../public/' . $rel);
        self::assertNotFalse($s, $rel);
        return $s;
    }

    private static function version(string $html, string $asset): float
    {
        self::assertSame(1, preg_match('/' . preg_quote($asset, '/') . '\?v=([0-9]+(?:\.[0-9]+)?)/', $html, $m), "no ?v= for $asset");
        return (float) $m[1];
    }

    public function testGhostSignIsAButtonOutsideViewContainers(): void
    {
        $html = self::read('index.html');
        $this->assertSame(1, preg_match('/<button\b[^>]*\bid="ghost-sign"[^>]*>/', $html, $m));
        $this->assertMatchesRegularExpression('/\bclass="[^"]*\bghost-sign\b/', $m[0]);
        $this->assertStringContainsString('data-gb-launch', $m[0]);
        $this->assertStringContainsString('aria-label=', $m[0]);

        $signPos = strpos($html, 'id="ghost-sign"');
        $mainEnd = strpos($html, '</main>');
        $this->assertNotFalse($mainEnd);
        $this->assertGreaterThan($mainEnd, $signPos, 'Ghost_Sign must sit after </main>');

        // Every other data-gb-launch element must sit inside #landing.
        $landingStart = strpos($html, 'id="landing"');
        $catalogStart = strpos($html, 'id="catalog-view"');
        $this->assertNotFalse($landingStart);
        $this->assertNotFalse($catalogStart);
        $landingEnd = strrpos(substr($html, 0, $catalogStart), '</section>');
        $this->assertNotFalse($landingEnd, '#landing closing tag');
        $this->assertGreaterThan($landingStart, $landingEnd);

        $offset = 0;
        $others = 0;
        while (($pos = strpos($html, 'data-gb-launch', $offset)) !== false) {
            $offset = $pos + 1;
            if ($pos >= $signPos && $pos < $signPos + strlen($m[0])) {
                continue; // the #ghost-sign button itself
            }
            $others++;
            $this->assertGreaterThan($landingStart, $pos, 'data-gb-launch before #landing');
            $this->assertLessThan($landingEnd, $pos, 'data-gb-launch outside #landing');
        }
        $this->assertGreaterThanOrEqual(1, $others, 'landing has its own launch button');
    }

    public function testOldCatalogLaunchMarkupIsGone(): void
    {
        $html = self::read('index.html');
        $this->assertStringNotContainsString('catalog-actions', $html);
        $this->assertDoesNotMatchRegularExpression('/(?<!data-)gb-launch/', $html);
    }

    public function testStylesDefineGameClasses(): void
    {
        $css = self::read('css/styles.css');
        foreach (['.ghost-sign', '.gb-countdown', '.gb-score-tracker'] as $sel) {
            $this->assertStringContainsString($sel, $css, $sel);
        }
    }

    public function testGameScriptReferencesClasses(): void
    {
        $js = self::read('js/ghostbusters.js');
        foreach (['ghost-sign', 'gb-countdown', 'gb-score-tracker'] as $name) {
            $this->assertStringContainsString($name, $js, $name);
        }
    }

    public function testSignIsBottomRightAndTrackerHasNoLabel(): void
    {
        $css = self::read('css/styles.css');
        $this->assertSame(1, preg_match('/(?<![\w-])\.ghost-sign\s*\{([^}]*position\s*:\s*fixed[^}]*)\}/', $css, $m), 'own fixed rule');
        $this->assertMatchesRegularExpression('/\bright\s*:/', $m[1]);
        $this->assertMatchesRegularExpression('/\bbottom\s*:/', $m[1]);
        $this->assertDoesNotMatchRegularExpression('/\bleft\s*:/', $m[1]);
        $this->assertDoesNotMatchRegularExpression('/\.ghost-sign,\s*\.gb-score-tracker\s*\{[^}]*position\s*:\s*fixed/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.ghost-sign[^{]*\{[^}]*\bleft\s*:/', $css);
        $this->assertStringNotContainsString('gb-score-tracker-label', $css);
        $this->assertStringNotContainsString('gb-score-tracker-label', self::read('js/ghostbusters.js'));
    }

    public function testCornerStackHoldsSoundToggleAboveTracker(): void
    {
        $css = self::read('css/styles.css');
        $this->assertSame(1, preg_match('/(?<![\w-])\.gb-corner\s*\{([^}]*)\}/', $css, $m), '.gb-corner rule');
        $this->assertMatchesRegularExpression('/\bposition\s*:\s*fixed\b/', $m[1]);
        $this->assertMatchesRegularExpression('/\bright\s*:/', $m[1]);
        $this->assertMatchesRegularExpression('/\bbottom\s*:/', $m[1]);
        $this->assertMatchesRegularExpression('/\bflex-direction\s*:\s*column\b/', $m[1]);

        $js = self::read('js/ghostbusters.js');
        $this->assertStringContainsString('gb-corner', $js);
        $this->assertStringContainsString('document.body.appendChild(corner)', $js);
        $this->assertDoesNotMatchRegularExpression('/insertBefore\(\s*toggle\s*,\s*hud\.firstChild/', $js);
        $this->assertDoesNotMatchRegularExpression('/hud\.appendChild\(\s*toggle\b/', $js);
    }

    public function testGhostSignAnimationRespectsReducedMotion(): void
    {
        $css = self::read('css/styles.css');
        $this->assertSame(1, preg_match('/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{(.*)\z/s', $css, $m));
        $this->assertMatchesRegularExpression('/\.ghost-sign\s*\{[^}]*animation:\s*none/', $m[1]);
    }

    public function testHudIsFixedVerticalPanelOnTheRight(): void
    {
        $css = self::read('css/styles.css');
        $this->assertSame(1, preg_match('/(?<![\w-])\.gb-hud\s*\{([^}]*)\}/', $css, $m), '.gb-hud rule');
        $this->assertMatchesRegularExpression('/\bposition\s*:\s*fixed\b/', $m[1]);
        $this->assertMatchesRegularExpression('/\bright\s*:/', $m[1]);
        $this->assertMatchesRegularExpression('/\bflex-direction\s*:\s*column\b/', $m[1]);
        $this->assertStringNotContainsString('sticky', $m[1]);
        $this->assertMatchesRegularExpression('/\.gb-hud\s+\.gb-stop\s*\{[^}]*pointer-events\s*:\s*auto/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.hud\s+\.gb-stop/', $css);
        $this->assertMatchesRegularExpression('/@media\s*\(max-width:\s*900px\)\s*\{[^@]*\.gb-hud\s*\{/', $css);

        $js = self::read('js/ghostbusters.js');
        $this->assertStringContainsString('document.body.appendChild(hud)', $js);
    }

    public function testCacheBustingVersionsWereBumped(): void
    {
        $html = self::read('index.html');
        $this->assertGreaterThanOrEqual(11.7, self::version($html, 'css/styles.css'));
        $this->assertGreaterThanOrEqual(1.6, self::version($html, 'js/views.js'));
        $this->assertGreaterThanOrEqual(2.6, self::version($html, 'js/ghostbusters.js'));
        $this->assertGreaterThanOrEqual(1.2, self::version($html, 'js/modal.js'));
        $this->assertGreaterThanOrEqual(1.2, self::version($html, 'js/ghostsound.js'));
        $this->assertGreaterThanOrEqual(1.3, self::version($html, 'js/leaderboard.js'));
        $this->assertStringContainsString('nextWaveAt', self::read('js/ghostbusters.js'));
    }

    public function testArenaBlocksNativeDragAndSelection(): void
    {
        $css = self::read('css/styles.css');
        $found = false;
        if (preg_match_all('/([^{}]*)\{([^}]*)\}/', $css, $rules, PREG_SET_ORDER)) {
            foreach ($rules as $r) {
                if (
                    preg_match('/html\.gb-running\s+\.gb-arena\b/', $r[1])
                    && preg_match('/-webkit-user-drag\s*:\s*none/', $r[2])
                    && preg_match('/(?<![-\w])user-select\s*:\s*none/', $r[2])
                ) {
                    $found = true;
                    break;
                }
            }
        }
        $this->assertTrue($found, 'html.gb-running .gb-arena rule needs -webkit-user-drag and user-select: none');

        $js = self::read('js/ghostbusters.js');
        foreach (['dragstart', 'selectstart'] as $evt) {
            $this->assertMatchesRegularExpression('/\bon\(\s*r\s*,\s*document\s*,\s*[\'"]' . $evt . '[\'"]/', $js, $evt);
        }
    }

    public function testRevision11HitLinesAndDelayedSpeech(): void
    {
        $js = self::read('js/ghostbusters.js');
        foreach (['Gotcha!', 'Busted!', 'Begone, spirit!', 'Back to the grave!'] as $line) {
            $this->assertStringContainsString($line, $js, $line);
        }
        foreach (['One less haunting.', 'Boo to you!'] as $gone) {
            $this->assertStringNotContainsString($gone, $js, $gone);
        }
        $this->assertStringContainsString('delayMs', self::read('js/ghostsound.js'));
    }

    public function testGhostSoundScriptLoadsBeforeGameScript(): void
    {
        $html = self::read('index.html');
        $sound = strpos($html, 'js/ghostsound.js');
        $game = strpos($html, 'js/ghostbusters.js');
        $this->assertNotFalse($sound);
        $this->assertNotFalse($game);
        $this->assertLessThan($game, $sound);
    }

    public function testGameOverAndSoundToggleStylesAndScriptWiring(): void
    {
        $css = self::read('css/styles.css');
        $js = self::read('js/ghostbusters.js');
        foreach (['.gb-gameover', '.gb-sound-toggle'] as $sel) {
            $this->assertStringContainsString($sel, $css, $sel);
        }
        foreach (['gb-gameover', 'gb-sound-toggle'] as $name) {
            $this->assertStringContainsString($name, $js, $name);
        }
        $this->assertMatchesRegularExpression('/dismissOnBackdrop\s*:\s*false/', $js);
        $this->assertStringContainsString('dismissOnBackdrop', self::read('js/modal.js'));
        $this->assertStringNotContainsString('Turn sound on for spooky effects.', $js);
    }

    public function testGhostSoundIsSynthesizedOnly(): void
    {
        $js = self::read('js/ghostsound.js');
        $this->assertDoesNotMatchRegularExpression('/\bfetch\s*\(/', $js);
        $this->assertStringNotContainsString('XMLHttpRequest', $js);
        $this->assertDoesNotMatchRegularExpression('/new\s+Audio\s*\(/', $js);
        $this->assertStringContainsString('xit_gb_sound', $js);
    }

    public function testArenaScrollClearsStickyHeader(): void
    {
        $js = self::read('js/ghostbusters.js');
        $this->assertStringContainsString('function scrollArenaIntoView', $js);
        $this->assertStringContainsString('site-header', $js);
        $this->assertDoesNotMatchRegularExpression('/scrollIntoView\s*\([^)]*block\s*:\s*[\'"]start[\'"]/', $js);

        $css = self::read('css/styles.css');
        $this->assertMatchesRegularExpression('/\.card-grid\s*\{[^}]*scroll-margin-top\s*:/', $css);
    }

    public function testInfoBoxBulletsAreInAscendingLength(): void
    {
        $js = self::read('js/ghostbusters.js');
        $this->assertSame(1, preg_match("/list = el\\('ul', 'gb-info-list'\\);.*?\\n\\s*\\[\\s*\\n(.*?)\\n\\s*\\]\\.forEach/s", $js, $m), 'bullet array');
        $this->assertGreaterThan(0, preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $m[1], $s));
        $lengths = array_map(static fn (string $t): int => strlen(stripslashes($t)), $s[1]);
        $this->assertGreaterThanOrEqual(2, count($lengths));
        $sorted = $lengths;
        sort($sorted);
        $this->assertSame($sorted, $lengths, 'bullets must be shortest first: ' . implode(',', $lengths));
    }

    public function testGuestNoteIsShortAndCalloutClassIsShared(): void
    {
        $js = self::read('js/ghostbusters.js');
        $note = 'Guests can play. Log in to win credits.';
        $this->assertStringContainsString("'" . $note . "'", $js);
        $this->assertLessThanOrEqual(40, strlen($note));
        $this->assertStringContainsString('gb-info-callout', $js);
        $this->assertStringContainsString('.gb-info-callout', self::read('css/styles.css'));
    }

    public function testNoDateStyleWithTimeZoneNameInDateTimeFormatOptions(): void
    {
        foreach (['js/leaderboard.js', 'js/ghostbusters.js'] as $file) {
            $js = self::read($file);
            $n = preg_match_all('/Intl\.DateTimeFormat\s*\(\s*[^,()]+,\s*(\{[^{}]*\})/s', $js, $m);
            $this->assertGreaterThan(0, $n, "$file has DateTimeFormat options");
            foreach ($m[1] as $opts) {
                $hasStyle = preg_match('/\b(dateStyle|timeStyle)\b/', $opts) === 1;
                $hasZone = preg_match('/\btimeZoneName\b/', $opts) === 1;
                $this->assertFalse($hasStyle && $hasZone, "$file combines style with timeZoneName: $opts");
            }
        }
    }

    public function testTravelFadeAndApproachDashAreDefined(): void
    {
        $css = self::read('css/styles.css');
        $js = self::read('js/ghostbusters.js');
        foreach (['gb-ghost-faded', 'gb-ghost-dashing'] as $name) {
            $this->assertStringContainsString('.' . $name, $css, $name);
            $this->assertStringContainsString($name, $js, $name);
        }
        $this->assertStringContainsString('APPROACH_RADIUS_PX', $js);
    }

    public function testInfoBoxAndCardEatingStyles(): void
    {
        $css = self::read('css/styles.css');
        foreach (['.gb-info', '.gb-eaten', '.gb-restoring', '.gb-restore-fx', '.gb-bite-1', '.gb-bite-2', '.gb-bite-3', '.gb-bite-4', '.gb-ghost-eating', '.gb-ghost-fleeing'] as $sel) {
            $this->assertStringContainsString($sel, $css, $sel);
        }
        $this->assertMatchesRegularExpression('/\.gb-eaten[^{]*\{[^}]*pointer-events\s*:\s*none/', $css);
        $this->assertMatchesRegularExpression('/\.gb-meter-text\s*\{[^}]*max-width\s*:\s*100%/', $css);
        $this->assertMatchesRegularExpression('/\.gb-meter-text\s*\{[^}]*overflow-wrap\s*:\s*anywhere/', $css);
    }

    public function testGameScriptHasInfoBoxEatingAndShortGuestLabel(): void
    {
        $js = self::read('js/ghostbusters.js');
        foreach (['gb-info', 'gb-eaten', 'sessionStorage', 'setBites', 'cleanupCards', 'data-bites'] as $name) {
            $this->assertStringContainsString($name, $js, $name);
        }
        foreach (['pickHidingCard', 'gb-ghost--hidden', 'gb-ghost--peek', 'eatInterval'] as $gone) {
            $this->assertStringNotContainsString($gone, $js, $gone);
        }
        $this->assertStringNotContainsString('gb-ghost--hidden', self::read('css/styles.css'));
        $this->assertStringNotContainsString('gb-ghost--peek', self::read('css/styles.css'));
        $this->assertSame(1, preg_match('/function meterLabel\(r\)\s*\{(.*?)\n  \}/s', $js, $m), 'meterLabel()');
        $this->assertSame(1, preg_match("/r\.userId === null\) return '([^']*)'/", $m[1], $g), 'guest label');
        $this->assertSame('Log in to earn', $g[1]);
        $this->assertLessThanOrEqual(16, strlen($g[1]));
        $this->assertStringNotContainsString('Log in to earn credits', $m[1]);
    }

    public function testRevision9WaveLineInfoBoxAndEndScreenDismissal(): void
    {
        $js = self::read('js/ghostbusters.js');
        $css = self::read('css/styles.css');
        foreach (['gb-info-sound', 'gb-info-skip', "Don't show again"] as $gone) {
            $this->assertStringNotContainsString($gone, $js, $gone);
        }
        $this->assertStringNotContainsString('.gb-info-sound', $css);
        $this->assertStringNotContainsString('.gb-info-skip', $css);
        // Only the cleanup of the old flag may remain.
        $this->assertStringContainsString("removeItem('xit_gb_skip_info')", $js);
        $this->assertDoesNotMatchRegularExpression('/(getItem|setItem)\(\s*[\'"]xit_gb_skip_info/', $js);

        $this->assertMatchesRegularExpression('/dismissOnEscape\s*:\s*false/', $js);
        $this->assertMatchesRegularExpression('/dismissOnBackdrop\s*:\s*false/', $js);
        $this->assertMatchesRegularExpression('/opts\.dismissOnEscape/', self::read('js/modal.js'));

        $this->assertSame(1, substr_count($js, 'they are hungry'));
        $this->assertMatchesRegularExpression('/===\s*1\b[^;]{0,40}\)\s*\{[^}]{0,120}they are hungry/s', $js, 'hungry line must sit in the first-wave branch');
    }
}
