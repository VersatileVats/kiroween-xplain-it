<?php

declare(strict_types=1);

/**
 * Builds the production upload bundle (dist/) from deploy/bundle-manifest.json.
 *
 * Usage: php scripts/make-bundle.php [--out=<dir>]
 *
 * The planning logic (bundle_plan and helpers) is pure so tests can call it
 * with fake manifests and file lists. Requiring this file has no side effects.
 */

/** Normalizes a path to forward slashes with no leading "./" or "/". */
function bundle_normalize_path(string $path): string
{
    $path = str_replace('\\', '/', $path);
    return ltrim(preg_replace('#^\./#', '', $path) ?? $path, '/');
}

/**
 * True when $path (repo-relative, forward slashes) matches an exclude pattern.
 *  - "dir/"     matches any path with that directory as a segment sequence (at any depth).
 *  - other      is an fnmatch glob tested against the full path and, for patterns
 *               without "/", against the basename.
 */
function bundle_matches(string $path, string $pattern): bool
{
    $path = bundle_normalize_path($path);
    $pattern = bundle_normalize_path($pattern);

    if ($pattern !== '' && str_ends_with($pattern, '/')) {
        $needle = '/' . $pattern;
        return str_starts_with($path, $pattern) || str_contains('/' . $path, $needle);
    }
    if (fnmatch($pattern, $path)) {
        return true;
    }
    return !str_contains($pattern, '/') && fnmatch($pattern, basename($path));
}

/** True when the file name looks like a secret/config file that must never ship. */
function bundle_is_secret_path(string $path): bool
{
    $base = strtolower(basename(bundle_normalize_path($path)));
    if ($base === '.env.example') {
        return false;
    }
    if ($base === '.env' || str_starts_with($base, '.env.') || $base === 'config.local.php') {
        return true;
    }
    if (preg_match('/\.(pem|key|p12|pfx)$/', $base) === 1 || str_starts_with($base, 'id_rsa')) {
        return true;
    }
    return false;
}

/** True when file contents contain something that looks like a Google/Gemini API key. */
function bundle_content_has_secret(string $contents): bool
{
    return preg_match('/AIza[0-9A-Za-z_\-]{35}/', $contents) === 1;
}

/**
 * Computes what goes into the bundle. Pure: no filesystem access.
 *
 * @param array $manifest  decoded bundle-manifest.json (mappings, exclude, include_override)
 * @param string[] $allFiles repo-relative file paths
 * @return array{files: array<string,string>, secrets: string[]}
 *         files   destination (relative to dist/) => source (repo-relative), sorted by destination
 *         secrets destination paths in the plan whose names look like secrets (must be empty to proceed)
 */
function bundle_plan(array $manifest, array $allFiles): array
{
    $mappings = [];
    foreach ($manifest['mappings'] ?? [] as $m) {
        $from = bundle_normalize_path((string) ($m['from'] ?? ''));
        $to = bundle_normalize_path((string) ($m['to'] ?? ''));
        if ($from === '') {
            continue;
        }
        $mappings[] = [rtrim($from, '/') . '/', $to === '' ? '' : rtrim($to, '/') . '/'];
    }
    // Longest source prefix wins.
    usort($mappings, static fn(array $a, array $b): int => strlen($b[0]) <=> strlen($a[0]));

    $excludes = array_map('strval', $manifest['exclude'] ?? []);
    $overrides = array_map(
        static fn($p): string => bundle_normalize_path((string) $p),
        $manifest['include_override'] ?? []
    );

    $files = [];
    foreach ($allFiles as $file) {
        $src = bundle_normalize_path((string) $file);

        $dest = null;
        foreach ($mappings as [$from, $to]) {
            if (str_starts_with($src, $from)) {
                $dest = $to . substr($src, strlen($from));
                break;
            }
        }
        if ($dest === null) {
            continue; // not under any mapped directory (sql/, tests/, root files, ...)
        }

        if (!in_array($src, $overrides, true)) {
            foreach ($excludes as $pattern) {
                if (bundle_matches($src, $pattern)) {
                    continue 2;
                }
            }
        }
        $files[$dest] = $src;
    }
    ksort($files, SORT_STRING);

    $secrets = [];
    foreach (array_keys($files) as $dest) {
        if (bundle_is_secret_path($dest)) {
            $secrets[] = $dest;
        }
    }

    return ['files' => $files, 'secrets' => $secrets];
}

/** Lists all repo-relative files under $root (including dotfiles), skipping .git and vendor. */
function bundle_list_files(string $root): array
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $dir = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
    $filter = new RecursiveCallbackFilterIterator($dir, static function (SplFileInfo $f): bool {
        $name = $f->getFilename();
        return !($f->isDir() && in_array($name, ['.git', 'vendor', 'node_modules', 'dist'], true));
    });
    $out = [];
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if ($file->isFile()) {
            $out[] = bundle_normalize_path(substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1));
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

/** Removes a directory tree. */
function bundle_remove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($dir);
}

/**
 * Builds the bundle. Returns the list of destination files copied.
 *
 * @throws RuntimeException on any unsafe condition; nothing is copied in that case.
 */
function bundle_build(string $root, string $outDir, ?array $manifest = null): array
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    if ($manifest === null) {
        $raw = file_get_contents($root . '/deploy/bundle-manifest.json');
        $manifest = $raw === false ? null : json_decode($raw, true);
        if (!is_array($manifest)) {
            throw new RuntimeException('Cannot read deploy/bundle-manifest.json');
        }
    }

    $plan = bundle_plan($manifest, bundle_list_files($root));
    if ($plan['files'] === []) {
        throw new RuntimeException('Bundle plan is empty.');
    }
    if ($plan['secrets'] !== []) {
        throw new RuntimeException('Secret-looking files would be bundled: ' . implode(', ', $plan['secrets']));
    }
    foreach ($plan['files'] as $dest => $src) {
        $contents = file_get_contents($root . '/' . $src);
        if ($contents === false) {
            throw new RuntimeException("Cannot read $src");
        }
        if (bundle_content_has_secret($contents)) {
            throw new RuntimeException("Possible API key found in $src; refusing to bundle.");
        }
    }

    $out = rtrim(str_replace('\\', '/', $outDir), '/');
    $isDefault = $out === $root . '/dist';
    if (is_dir($out)) {
        $entries = array_diff(scandir($out) ?: [], ['.', '..']);
        if ($entries !== [] && !$isDefault) {
            throw new RuntimeException("Output directory $out is not empty.");
        }
        if ($isDefault) {
            bundle_remove_tree($out);
        }
    }
    foreach ($plan['files'] as $dest => $src) {
        $target = $out . '/' . $dest;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0775, true)) {
            throw new RuntimeException('Cannot create directory ' . dirname($target));
        }
        if (!copy($root . '/' . $src, $target)) {
            throw new RuntimeException("Cannot copy $src");
        }
    }
    return array_keys($plan['files']);
}

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    $root = str_replace('\\', '/', dirname(__DIR__));
    $out = $root . '/dist';
    foreach (array_slice($argv, 1) as $arg) {
        if (str_starts_with($arg, '--out=')) {
            $out = substr($arg, 6);
        }
    }
    try {
        $copied = bundle_build($root, $out);
    } catch (RuntimeException $e) {
        fwrite(STDERR, 'make-bundle FAILED: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    foreach ($copied as $dest) {
        echo $dest, PHP_EOL;
    }
    echo count($copied), ' files written to ', $out, PHP_EOL;
}
