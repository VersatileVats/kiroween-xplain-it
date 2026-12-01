<?php

declare(strict_types=1);

use Eris\Generator;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../scripts/make-bundle.php';

/**
 * Deployment bundle checks against the real repo layout.
 *
 * **Validates: Requirements 19.1, 19.2, 19.3, 19.4, 19.6, 19.9, 19.10, 19.11**
 */
final class DeploymentBundleTest extends TestCase
{
    use TestTrait;

    private const ITERATIONS = 100;

    private string $root;
    /** @var array<string,mixed> */
    private array $manifest;
    /** @var string[] */
    private array $tmpDirs = [];

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', dirname(__DIR__));
        $decoded = json_decode((string) file_get_contents($this->root . '/deploy/bundle-manifest.json'), true);
        $this->assertIsArray($decoded);
        $this->manifest = $decoded;
    }

    protected function tearDown(): void
    {
        foreach ($this->tmpDirs as $dir) {
            bundle_remove_tree($dir);
        }
        $this->tmpDirs = [];
    }

    /** @return array{files: array<string,string>, secrets: string[]} */
    private function realPlan(): array
    {
        return bundle_plan($this->manifest, bundle_list_files($this->root));
    }

    private function read(string $rel): string
    {
        $path = $this->root . '/' . $rel;
        $this->assertFileExists($path);
        return (string) file_get_contents($path);
    }

    public function testPlanContainsPublicAtRootAndApiUnderApi(): void
    {
        $dests = array_keys($this->realPlan()['files']);

        $this->assertContains('index.html', $dests);
        $this->assertContains('.htaccess', $dests);
        $this->assertContains('uploads/.htaccess', $dests);
        $this->assertContains('api/search.php', $dests);
        $this->assertContains('api/explainers.php', $dests);
        $this->assertContains('api/credits.php', $dests);
        $this->assertContains('api/lib/envelope.php', $dests);
        $this->assertContains('api/lib/.htaccess', $dests);
        foreach (['api/lib/generator_service.php', 'api/lib/media.php', 'js/generator.js'] as $new) {
            $this->assertContains($new, $dests);
        }
        foreach ($dests as $d) {
            $this->assertStringStartsNotWith('public/', $d);
        }
    }

    public function testPlanExcludesDevAndSecretPaths(): void
    {
        $plan = $this->realPlan();
        $this->assertSame([], $plan['secrets']);

        foreach ($plan['files'] as $dest => $src) {
            $this->assertDoesNotMatchRegularExpression(
                '#(^|/)(sql|tests|\.kiro|vendor|docker|scripts)/#',
                $src,
                "Excluded directory leaked: $src"
            );
            $base = basename($dest);
            $this->assertNotSame('DEPLOY.md', $base);
            $this->assertNotSame('.env', $base);
            $this->assertNotSame('config.local.php', $base);
            $this->assertNotSame('router.php', $base);
            $this->assertNotSame('.dockerignore', $base);
            $this->assertStringStartsNotWith('composer.', $base);
            $this->assertStringStartsNotWith('Dockerfile', $base);
            $this->assertStringStartsNotWith('docker-compose', $base);
            $this->assertStringStartsNotWith('.env.', $base);
        }
    }

    public function testNoSecretOrPhpFilesUnderPublic(): void
    {
        foreach ($this->realPlan()['files'] as $dest => $src) {
            if (!str_starts_with($src, 'public/')) {
                continue;
            }
            $this->assertFalse(bundle_is_secret_path($src), "Secret-like file in public: $src");
            $this->assertDoesNotMatchRegularExpression('/\.(php[0-9]*|phtml|phar)$/i', $src, "PHP file in public: $src");
        }
        foreach (bundle_list_files($this->root) as $file) {
            if (str_starts_with($file, 'public/')) {
                $this->assertFalse(bundle_is_secret_path($file), "Secret-like file in public tree: $file");
                $this->assertDoesNotMatchRegularExpression('/\.php[0-9]*$/i', $file, "PHP file in public tree: $file");
            }
        }
    }

    public function testUploadsContainsOnlyHtaccessInBundle(): void
    {
        foreach (array_keys($this->realPlan()['files']) as $dest) {
            if (str_starts_with($dest, 'uploads/')) {
                $this->assertSame('uploads/.htaccess', $dest);
            }
        }
    }

    public function testLogsContainsOnlyDenyAllHtaccessInBundle(): void
    {
        $this->assertMatchesRegularExpression('/^\s*Require all denied\s*$/mi', $this->read('logs/.htaccess'));

        $plan = bundle_plan($this->manifest, ['logs/.htaccess', 'logs/log.txt', 'logs/index.html', 'logs/old.log']);
        $this->assertSame(['logs/.htaccess'], array_keys($plan['files']));

        foreach (array_keys($this->realPlan()['files']) as $dest) {
            if (str_starts_with($dest, 'logs/')) {
                $this->assertSame('logs/.htaccess', $dest);
            }
        }
        $this->assertContains('logs/.htaccess', array_keys($this->realPlan()['files']));
    }

    public function testEndpointsLoadHelpersWithPlainRequire(): void
    {
        $endpoints = glob($this->root . '/api/*.php') ?: [];
        $this->assertNotEmpty($endpoints);
        foreach ($endpoints as $file) {
            $code = '';
            foreach (token_get_all((string) file_get_contents($file)) as $tok) {
                if (is_array($tok)) {
                    if ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) {
                        continue;
                    }
                    $code .= $tok[1];
                } else {
                    $code .= $tok;
                }
            }
            $this->assertStringNotContainsString('vendor/autoload', $code, basename($file));
            $this->assertStringNotContainsString('vendor\\autoload', $code, basename($file));

            preg_match_all('/\b(require|require_once|include|include_once)\b\s*\(?\s*([^;]+);/', $code, $m, PREG_SET_ORDER);
            foreach ($m as $match) {
                $this->assertContains($match[1], ['require', 'require_once'], basename($file) . ': ' . $match[0]);
                $this->assertMatchesRegularExpression(
                    "#^__DIR__\\s*\\.\\s*'/lib/[A-Za-z0-9_]+\\.php'\\s*\\)?$#",
                    trim($match[2]),
                    basename($file) . ': ' . $match[0]
                );
                preg_match("#'/lib/([A-Za-z0-9_]+\\.php)'#", $match[2], $f);
                $this->assertFileExists($this->root . '/api/lib/' . $f[1]);
            }
        }
    }

    public function testHtaccessFilesHaveExpectedDenyRules(): void
    {
        $lib = $this->read('api/lib/.htaccess');
        $this->assertMatchesRegularExpression('/^\s*Require all denied\s*$/mi', $lib);

        $pub = $this->read('public/.htaccess');
        foreach (['\\.(?!well-known', 'config\\.local\\.php', 'sql', 'md', 'composer\\.json', 'composer\\.lock',
                  'vendor', 'tests'] as $needle) {
            $this->assertStringContainsString($needle, $pub, "public/.htaccess should mention $needle");
        }
        $this->assertStringContainsString('Require all denied', $pub);

        $up = $this->read('public/uploads/.htaccess');
        $this->assertStringContainsString('php', $up);
        $this->assertMatchesRegularExpression('/RemoveHandler\s+.*\.php/', $up);
        $this->assertMatchesRegularExpression('/<FilesMatch[^>]*php[^>]*>\s*Require all denied/is', $up);
        $this->assertMatchesRegularExpression('/^\s*AddType\s+video\/mp4\s+\.mp4\s*$/mi', $up);
        $this->assertMatchesRegularExpression('/^\s*AddType\s+video\/webm\s+\.webm\s*$/mi', $up);
        $this->assertMatchesRegularExpression('/^\s*AddType\s+image\/png\s+\.png\s*$/mi', $up);
        $this->assertMatchesRegularExpression('/^\s*AddType\s+image\/jpeg\s+\.jpg\s+\.jpeg\s*$/mi', $up);
        $this->assertMatchesRegularExpression('/^\s*AddType\s+image\/webp\s+\.webp\s*$/mi', $up);
        $this->assertMatchesRegularExpression('/^\s*Options\s+.*-Indexes/mi', $up);
    }

    public function testHtaccessFilesUseNoApache22Syntax(): void
    {
        foreach (['api/lib/.htaccess', 'public/.htaccess', 'public/uploads/.htaccess', 'logs/.htaccess'] as $rel) {
            $lines = preg_split('/\R/', $this->read($rel)) ?: [];
            foreach ($lines as $line) {
                if (str_starts_with(ltrim($line), '#')) {
                    continue;
                }
                $this->assertDoesNotMatchRegularExpression('/^\s*Order\s+(allow|deny)/i', $line, $rel);
                $this->assertDoesNotMatchRegularExpression('/^\s*(Deny|Allow)\s+from\b/i', $line, $rel);
                $this->assertDoesNotMatchRegularExpression('/^\s*Satisfy\b/i', $line, $rel);
            }
        }
    }

    public function testPlanFlagsInjectedSecretFiles(): void
    {
        $fake = [
            'public/index.html',
            'public/config.local.php',
            'public/.env',
            'public/uploads/.htaccess',
            'public/uploads/.env',
            'api/search.php',
            'api/server.pem',
            'api/lib/id_rsa',
            'public/private.key',
        ];
        $plan = bundle_plan($this->manifest, $fake);

        // .env / config.local.php are excluded by the manifest; key-like files are flagged.
        $this->assertArrayNotHasKey('.env', $plan['files']);
        $this->assertArrayNotHasKey('config.local.php', $plan['files']);
        $this->assertEqualsCanonicalizing(
            ['api/server.pem', 'api/lib/id_rsa', 'private.key'],
            $plan['secrets']
        );

        // With an empty exclude list, every secret-looking name is flagged.
        $open = bundle_plan(['mappings' => $this->manifest['mappings'], 'exclude' => []], $fake);
        $this->assertEqualsCanonicalizing(
            ['config.local.php', '.env', 'uploads/.env', 'api/server.pem', 'api/lib/id_rsa', 'private.key'],
            $open['secrets']
        );
    }

    public function testBuildWritesExpectedTree(): void
    {
        $out = sys_get_temp_dir() . '/xplain_bundle_' . bin2hex(random_bytes(6));
        $this->tmpDirs[] = $out;

        $copied = bundle_build($this->root, $out, $this->manifest);
        $this->assertNotEmpty($copied);

        $this->assertFileExists($out . '/index.html');
        $this->assertFileExists($out . '/.htaccess');
        $this->assertFileExists($out . '/uploads/.htaccess');
        $this->assertFileExists($out . '/api/search.php');
        $this->assertFileExists($out . '/api/lib/.htaccess');
        $this->assertFileExists($out . '/api/lib/envelope.php');

        foreach (['sql', 'tests', '.kiro', 'vendor', 'scripts', 'DEPLOY.md', '.env', 'config.local.php',
                  'composer.json', 'composer.lock', 'router.php', 'public', 'deploy'] as $absent) {
            $this->assertFileDoesNotExist($out . '/' . $absent, "$absent must not be bundled");
        }
        $this->assertSame([], glob($out . '/uploads/*') ?: []);

        $written = bundle_list_files($out);
        $this->assertEqualsCanonicalizing($copied, $written);
    }

    public function testBuildRefusesPlanWithSecrets(): void
    {
        $root = sys_get_temp_dir() . '/xplain_root_' . bin2hex(random_bytes(6));
        $this->tmpDirs[] = $root;
        mkdir($root . '/public', 0775, true);
        file_put_contents($root . '/public/index.html', 'hi');
        file_put_contents($root . '/public/server.pem', 'x');

        $this->expectException(RuntimeException::class);
        bundle_build($root, $root . '/out', ['mappings' => [['from' => 'public/', 'to' => '']], 'exclude' => []]);
    }

    /**
     * Property: for random fake file lists plus the real manifest, no excluded
     * path appears in the plan and secret-looking names always land in `secrets`.
     */
    public function testPlanNeverContainsExcludedPathsAndAlwaysFlagsSecrets(): void
    {
        $dirs = ['public', 'public/uploads', 'public/css', 'api', 'api/lib', 'sql', 'tests', '.kiro/specs',
                 'vendor/x', 'scripts', 'docker', 'deploy', 'src'];
        $names = ['index.html', 'a.php', 'app.js', 'style.css', 'x.sql', 'README.md', '.env', '.env.local',
                  '.env.example', 'config.local.php', 'composer.json', 'composer.lock', 'Dockerfile',
                  'Dockerfile.prod', 'docker-compose.yml', '.dockerignore', 'router.php', 'DEPLOY.md',
                  '.gitkeep', '.htaccess', 'server.pem', 'api.key', 'id_rsa', 'cert.p12', 'img.png'];
        $excludes = $this->manifest['exclude'];
        $overrides = $this->manifest['include_override'];

        $this->limitTo(self::ITERATIONS)->forAll(
            Generator\seq(Generator\tuple(Generator\elements($dirs), Generator\elements($names)))
        )->then(function (array $pairs) use ($excludes, $overrides): void {
            $files = array_map(static fn(array $p): string => $p[0] . '/' . $p[1], $pairs);
            // Always include one injected key-like file under a mapped directory.
            $files[] = 'public/css/leak.pem';
            $plan = bundle_plan($this->manifest, $files);

            foreach ($plan['files'] as $dest => $src) {
                if (in_array($src, $overrides, true)) {
                    continue;
                }
                foreach ($excludes as $pattern) {
                    $this->assertFalse(bundle_matches($src, $pattern), "$src matches excluded $pattern");
                }
                $this->assertSame(
                    bundle_is_secret_path($dest),
                    in_array($dest, $plan['secrets'], true),
                    "secret classification mismatch for $dest"
                );
            }
            $this->assertContains('css/leak.pem', $plan['secrets']);
            foreach ($plan['secrets'] as $s) {
                $this->assertArrayHasKey($s, $plan['files']);
            }
        });
    }
}
