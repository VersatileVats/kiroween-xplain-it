<?php

declare(strict_types=1);

/**
 * Local development router (Dev_Tooling only; not part of the production bundle).
 *
 *   php -S localhost:8000 -t public router.php
 *
 * - /api/<name>.php        -> executed from the repo's api/ directory
 * - any other existing file under public/ -> served as-is (return false)
 * - dotfiles, api/lib/, sql/, tests/, vendor/ and everything else -> 404 / 403
 */

$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

function router_deny(int $code): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $code === 403 ? 'Forbidden' : 'Not Found';
    exit;
}

// Reject NUL bytes, backslashes and any dot-segment or dotfile in the path.
if (str_contains($path, "\0") || str_contains($path, '\\')) {
    router_deny(404);
}
foreach (explode('/', $path) as $segment) {
    if ($segment !== '' && $segment[0] === '.') {
        router_deny(403);
    }
}

// /api/<name>.php: a single file directly in api/ (api/lib/ and subdirectories are not reachable).
if (preg_match('#^/api/([A-Za-z0-9_-]+\.php)$#', $path, $m) === 1) {
    $file = __DIR__ . '/api/' . $m[1];
    if (is_file($file)) {
        $_SERVER['SCRIPT_NAME'] = '/api/' . $m[1];
        $_SERVER['SCRIPT_FILENAME'] = $file;
        chdir(__DIR__ . '/api');
        require $file;
        return true;
    }
    router_deny(404);
}
if ($path === '/api' || str_starts_with($path, '/api/')) {
    router_deny(404);
}

// Never expose repo-internal directories, even if a same-named path existed under public/.
if (preg_match('#^/(sql|tests|vendor|docker|\.kiro)(/|$)#', $path) === 1) {
    router_deny(404);
}

// Static files from public/ (and directory index): let the built-in server handle them.
// Uploaded media must never execute as PHP.
if (str_starts_with($path, '/uploads/') && str_ends_with(strtolower($path), '.php')) {
    router_deny(403);
}
return false;
