<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Preservation (macos-video-playback-fix, task 2): the uploads guard keeps refusing other-site
 * requests and address-bar navigation, and keeps its image and narration behavior.
 *
 * The rules in public/uploads/.htaccess are evaluated by a small Apache mod_rewrite model
 * (RewriteCond with !, [NC], [OR]; RewriteRule with [F]), so the same property runs on the
 * unfixed and the fixed file. Inputs that are the bug condition (Referer-less media request
 * with Sec-Fetch-Dest: video or a bytes= Range) are deliberately excluded.
 *
 * **Validates: Requirements 3.4, 3.6**
 */
final class UploadsHtaccessPreservationTest extends TestCase
{
    use TestTrait;

    private const HOST = 'xplain.test';
    private const NAV = ['document', 'iframe', 'frame', 'embed', 'object'];

    /** @return list<array{conds:list<array{test:string,pattern:string,neg:bool,nc:bool,or:bool}>,rule:string,flags:string}> */
    private function parseRules(): array
    {
        $text = (string) file_get_contents(__DIR__ . '/../public/uploads/.htaccess');
        $rules = [];
        $conds = [];
        foreach (preg_split('/\R/', $text) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/^RewriteCond\s+(\S+)\s+(\S+)(?:\s+\[([^\]]*)\])?$/', $line, $m) === 1) {
                $flags = strtoupper($m[3] ?? '');
                $pattern = $m[2];
                $neg = $pattern[0] === '!';
                $conds[] = [
                    'test' => $m[1],
                    'pattern' => $neg ? substr($pattern, 1) : $pattern,
                    'neg' => $neg,
                    'nc' => str_contains($flags, 'NC'),
                    'or' => str_contains($flags, 'OR'),
                ];
            } elseif (preg_match('/^RewriteRule\s+(\S+)\s+(\S+)(?:\s+\[([^\]]*)\])?$/', $line, $m) === 1) {
                $rules[] = ['conds' => $conds, 'rule' => $m[1], 'flags' => strtoupper($m[3] ?? '')];
                $conds = [];
            }
        }
        return $rules;
    }

    /** @param array<string,string> $req keys: referer, dest, range */
    private function isForbidden(string $filename, array $req): bool
    {
        foreach ($this->parseRules() as $r) {
            if (!str_contains($r['flags'], 'F')) {
                continue;
            }
            if (preg_match('~' . str_replace('~', '\~', $r['rule']) . '~i', $filename) !== 1) {
                continue;
            }
            // AND of OR-groups, as Apache evaluates [OR].
            $all = true;
            $group = false;
            foreach ($r['conds'] as $c) {
                $subject = strtr($c['test'], [
                    '%{HTTP_REFERER}' => $req['referer'],
                    '%{HTTP_HOST}' => self::HOST,
                    '%{HTTP:Sec-Fetch-Dest}' => $req['dest'],
                    '%{HTTP:Range}' => $req['range'],
                ]);
                $re = '~' . str_replace('~', '\~', $c['pattern']) . '~' . ($c['nc'] ? 'i' : '');
                $hit = preg_match($re, $subject) === 1;
                $val = $c['neg'] ? !$hit : $hit;
                $group = $group || $val;
                if (!$c['or']) {
                    $all = $all && $group;
                    $group = false;
                }
            }
            if ($all) {
                return true;
            }
        }
        return false;
    }

    private function sameHost(string $referer): bool
    {
        return $referer !== '' && preg_match('~^https?://' . preg_quote(self::HOST, '~') . '(:\d+)?/~i', $referer) === 1;
    }

    private const REFERERS = [
        '',
        'https://xplain.test/',
        'http://xplain.test/index.html',
        'https://evil.example/',
        'https://xplain.test.evil.example/page',
        'http://other.test/xplain.test/',
    ];
    private const DESTS = ['', 'document', 'iframe', 'frame', 'embed', 'object', 'image', 'video', 'audio', 'script', 'empty', 'DOCUMENT'];
    private const RANGES = ['', 'bytes=0-1', 'bytes=100-'];
    private const ASSETS = ['a.wav', 'a.png', 'a.jpg', 'a.jpeg', 'a.webp', 'A.PNG'];
    private const VIDEOS = ['a.mp4', 'a.webm', 'A.MP4'];

    public function testImagesAndNarrationKeepTheOriginalGuard(): void
    {
        $this->limitTo(150)->forAll(
            Generators::elements(self::ASSETS),
            Generators::elements(self::REFERERS),
            Generators::elements(self::DESTS),
            Generators::elements(self::RANGES)
        )->then(function (string $file, string $referer, string $dest, string $range): void {
            // Original rule: other-site or missing Referer, or navigation, is refused.
            $expected = !$this->sameHost($referer) || in_array(strtolower($dest), self::NAV, true);
            $this->assertSame(
                $expected,
                $this->isForbidden($file, ['referer' => $referer, 'dest' => $dest, 'range' => $range]),
                "file=$file referer=$referer dest=$dest range=$range"
            );
        });
    }

    public function testVideoStillRefusesOtherSitesAndNavigation(): void
    {
        $this->limitTo(150)->forAll(
            Generators::elements(self::VIDEOS),
            Generators::elements(self::REFERERS),
            Generators::elements(self::DESTS),
            Generators::elements(self::RANGES)
        )->when(function (string $file, string $referer, string $dest, string $range): bool {
            // Exclude the bug condition: a Referer-less media request (video dest or bytes= Range).
            return !($referer === '' && (strtolower($dest) === 'video' || $range !== ''));
        })->then(function (string $file, string $referer, string $dest, string $range): void {
            $nav = in_array(strtolower($dest), self::NAV, true);
            $expected = $referer === '' || !$this->sameHost($referer) || $nav;
            $this->assertSame(
                $expected,
                $this->isForbidden($file, ['referer' => $referer, 'dest' => $dest, 'range' => $range]),
                "file=$file referer=$referer dest=$dest range=$range"
            );
        });
    }

    public function testAddressBarNavigationIsRefusedForEveryMediaType(): void
    {
        foreach (array_merge(self::VIDEOS, self::ASSETS) as $file) {
            $this->assertTrue(
                $this->isForbidden($file, ['referer' => '', 'dest' => 'document', 'range' => '']),
                $file . ' must be refused on address-bar navigation'
            );
            $this->assertTrue(
                $this->isForbidden($file, ['referer' => 'https://evil.example/', 'dest' => 'video', 'range' => 'bytes=0-1']),
                $file . ' must be refused for another site'
            );
            $this->assertFalse(
                $this->isForbidden($file, ['referer' => 'https://xplain.test/', 'dest' => 'video', 'range' => 'bytes=0-1']),
                $file . ' must load from a same-host page'
            );
        }
    }

    public function testSecurityDirectivesAndTypesStayInPlace(): void
    {
        $t = (string) file_get_contents(__DIR__ . '/../public/uploads/.htaccess');
        foreach (['Options -Indexes -ExecCGI', 'RemoveHandler .php', 'AddType video/mp4 .mp4', 'AddType video/webm .webm',
                  'AddType audio/wav .wav', 'AddType image/png .png', 'AddType image/jpeg .jpg .jpeg',
                  'AddType image/webp .webp', 'Header set X-Content-Type-Options "nosniff"', 'Header append Vary Referer',
                  'Require all denied'] as $needle) {
            $this->assertStringContainsString($needle, $t);
        }
        $this->assertMatchesRegularExpression('/FilesMatch "\^\\\\\."/', $t, 'dotfile denial');
    }
}
