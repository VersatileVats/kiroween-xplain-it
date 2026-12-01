<?php
declare(strict_types=1);

/**
 * Helpers for the operational health endpoint (api/health.php).
 * Requirements 21.1, 21.2, 21.3, 21.5, 21.6, 21.8, 21.12.
 *
 * Every check returns a plain value. Exception messages, DSNs, paths and
 * secrets are never returned and never passed to the logger; only a short
 * generic category string is logged.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/extensions.php';

const HEALTH_MIN_PHP_VERSION = '8.1.0';
const HEALTH_GEMINI_TIMEOUT_SECONDS = 5;
const HEALTH_GEMINI_CACHE_TTL_SECONDS = 60;
const HEALTH_GEMINI_MODELS_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

/** Readiness is the logical AND of exactly the four checks (21.2). */
function health_compute_ready(bool $phpOk, bool $extensionsOk, bool $dbOk, bool $uploadsWritable): bool
{
    return $phpOk && $extensionsOk && $dbOk && $uploadsWritable;
}

/**
 * Exact string equality, constant time (21.12).
 * An empty configured token means "no token required"; the caller handles that.
 */
function health_token_matches(string $configured, string $supplied): bool
{
    return hash_equals($configured, $supplied);
}

/**
 * Log a generic failure category only. No message, path, DSN or secret.
 *
 * @param callable|null $logger fn(string $line): void
 */
function health_log(string $category, ?callable $logger = null): void
{
    $line = 'health: check failed category=' . preg_replace('/[^a-z0-9_]/', '', strtolower($category));
    if ($logger !== null) {
        $logger($line);
        return;
    }
    error_log($line);
}

/** PHP version satisfies the minimum (19.8). */
function health_check_php(?string $version = null): bool
{
    return version_compare($version ?? PHP_VERSION, HEALTH_MIN_PHP_VERSION, '>=');
}

/**
 * All required extensions are loaded.
 *
 * @param array<int|string,string>|null $loaded defaults to get_loaded_extensions()
 */
function health_check_extensions(?array $loaded = null, ?callable $logger = null): bool
{
    try {
        return missing_extensions($loaded ?? get_loaded_extensions()) === [];
    } catch (Throwable $e) {
        health_log('extensions', $logger);
        return false;
    }
}

/**
 * Database connectivity. $probe runs the connection attempt and may throw;
 * a throw or a `false` return means not ok. Default opens db() and runs SELECT 1.
 *
 * @param callable|null $probe fn(): mixed
 * @param callable|null $logger fn(string $line): void
 */
function health_check_db(?callable $probe = null, ?callable $logger = null): bool
{
    $probe = $probe ?? static function () {
        require_once __DIR__ . '/db.php';
        return db()->query('SELECT 1') !== false;
    };
    try {
        if ($probe() === false) {
            health_log('db', $logger);
            return false;
        }
        return true;
    } catch (Throwable $e) {
        health_log('db', $logger);
        return false;
    }
}

/**
 * Uploads directory candidates: <Web_Root>/uploads (deployed layout) then
 * <repo>/public/uploads (dev layout). api/lib is two levels below either root.
 *
 * @return list<string>
 */
function health_uploads_dir_candidates(): array
{
    $root = dirname(__DIR__, 2);
    return [$root . '/uploads', $root . '/public/uploads'];
}

/**
 * Uploads directory exists and is writable.
 *
 * @param string|null   $dir    defaults to the first existing candidate
 * @param callable|null $isWritable fn(string $dir): bool
 * @param callable|null $logger fn(string $line): void
 */
function health_check_uploads_writable(?string $dir = null, ?callable $isWritable = null, ?callable $logger = null): bool
{
    try {
        if ($dir === null) {
            $dir = health_uploads_dir_candidates()[0];
            foreach (health_uploads_dir_candidates() as $candidate) {
                if (is_dir($candidate)) {
                    $dir = $candidate;
                    break;
                }
            }
        }
        $check = $isWritable ?? static fn (string $d): bool => is_dir($d) && is_writable($d);
        $ok = $check($dir) === true;
        if (!$ok) {
            health_log('uploads', $logger);
        }
        return $ok;
    } catch (Throwable $e) {
        health_log('uploads', $logger);
        return false;
    }
}

/**
 * Default HTTP GET transport. One attempt, no redirects, HTTPS only, body capped.
 *
 * @param string[] $headers
 * @return array{status:int, body:?string, error:?string} error: null|'transport'|'timeout'
 */
function health_http_get(string $url, array $headers, int $timeoutSeconds): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => null, 'error' => 'transport'];
    }
    $ch = curl_init($url);
    if ($ch === false) {
        return ['status' => 0, 'body' => null, 'error' => 'transport'];
    }
    $received = '';
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$received): int {
            if (strlen($received) + strlen($chunk) > 16384) {
                return 0;
            }
            $received .= $chunk;
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($errno !== 0 && $status === 0) {
        $timeout = defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT;
        return ['status' => 0, 'body' => null, 'error' => $timeout ? 'timeout' : 'transport'];
    }
    return ['status' => $status, 'body' => $received, 'error' => null];
}

/** Default cache file, outside the web root. */
function health_gemini_cache_path(): string
{
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'xplain_health_gemini_' . md5(__DIR__) . '.json';
}

/**
 * Read a fresh cached status, or null. The cache holds only status + timestamp.
 *
 * @return string|null one of ok|unreachable|unauthorized
 */
function health_gemini_cache_read(string $path, int $now): ?string
{
    $raw = is_file($path) ? @file_get_contents($path) : false;
    if (!is_string($raw)) {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['status'], $data['ts']) || !is_string($data['status']) || !is_int($data['ts'])) {
        return null;
    }
    if (!in_array($data['status'], ['ok', 'unreachable', 'unauthorized'], true)) {
        return null;
    }
    $age = $now - $data['ts'];
    if ($age < 0 || $age >= HEALTH_GEMINI_CACHE_TTL_SECONDS) {
        return null;
    }
    return $data['status'];
}

function health_gemini_cache_write(string $path, string $status, int $now): void
{
    $json = json_encode(['status' => $status, 'ts' => $now]);
    if ($json !== false) {
        @file_put_contents($path, $json, LOCK_EX);
    }
}

/**
 * Probe Gemini reachability with one non-generative model-get call (21.5, 21.6).
 * Result is one of: ok | unreachable | unauthorized | not_configured.
 * A cached result younger than 60 seconds is returned without a request (21.8).
 *
 * @param callable|null $fetcher   fn(string $url, array $headers, int $timeout): array{status:int,body:?string,error:?string}
 * @param callable|null $clock     fn(): int  unix seconds
 * @param string|null   $cachePath defaults to health_gemini_cache_path()
 * @param string|null   $apiKey    defaults to config_gemini_api_key()
 * @param string|null   $model     defaults to config_gemini_text_model()
 * @param callable|null $logger    fn(string $line): void
 */
function health_probe_gemini(
    ?callable $fetcher = null,
    ?callable $clock = null,
    ?string $cachePath = null,
    ?string $apiKey = null,
    ?string $model = null,
    ?callable $logger = null
): string {
    $apiKey = $apiKey ?? config_gemini_api_key();
    if ($apiKey === null || trim($apiKey) === '') {
        return 'not_configured';
    }

    $now = $clock !== null ? (int) $clock() : time();
    $cachePath = $cachePath ?? health_gemini_cache_path();

    $cached = health_gemini_cache_read($cachePath, $now);
    if ($cached !== null) {
        return $cached;
    }

    $url = HEALTH_GEMINI_MODELS_BASE . rawurlencode($model ?? config_gemini_text_model());
    $headers = ['x-goog-api-key: ' . $apiKey];
    $send = $fetcher ?? 'health_http_get';

    try {
        $resp = $send($url, $headers, HEALTH_GEMINI_TIMEOUT_SECONDS);
    } catch (Throwable $e) {
        $resp = null;
    }

    $status = 'unreachable';
    if (is_array($resp) && ($resp['error'] ?? null) === null) {
        $http = (int) ($resp['status'] ?? 0);
        if ($http >= 200 && $http <= 299) {
            $status = 'ok';
        } elseif ($http === 401 || $http === 403) {
            $status = 'unauthorized';
        } elseif ($http === 400 && is_string($resp['body'] ?? null) && strpos($resp['body'], 'API_KEY_INVALID') !== false) {
            $status = 'unauthorized';
        }
    }

    if ($status !== 'ok') {
        health_log('gemini_' . $status, $logger);
    }
    health_gemini_cache_write($cachePath, $status, $now);
    return $status;
}
