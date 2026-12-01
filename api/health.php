<?php
declare(strict_types=1);

/**
 * Health_Endpoint (operational, self-contained): deployment diagnostics.
 *
 *   GET api/health.php[?probe=gemini]   header X-Health-Token (when HEALTH_TOKEN is set)
 *
 * Check order: HEALTH_ENABLED (404) -> method GET (405) -> token (403) -> checks.
 * When disabled, the response is the same Envelope an unknown endpoint produces
 * here: envelope_error(404, 'Not found'), and no check is run.
 * Creates no Ledger_Entry and opens no write transaction. Only requires
 * lib/envelope.php, lib/config.php, lib/extensions.php and lib/health.php, so
 * deleting this file affects no other endpoint.
 * Requirements 21.1, 21.2, 21.4, 21.7, 21.9, 21.10, 21.12, 21.13, 21.14.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/config.php';
require_once __DIR__ . '/lib/extensions.php';
require_once __DIR__ . '/lib/health.php';

/** 'true', '1', 'yes', 'on' (case-insensitive, trimmed) enable; anything else, including null, disables. */
function health_parse_enabled(?string $value): bool
{
    if ($value === null) {
        return false;
    }
    return in_array(strtolower(trim($value)), ['true', '1', 'yes', 'on'], true);
}

/** Case-insensitive header lookup; returns null when absent or not a string. */
function health_header(array $headers, string $name): ?string
{
    foreach ($headers as $k => $v) {
        if (is_string($k) && strcasecmp($k, $name) === 0) {
            return is_string($v) ? $v : null;
        }
    }
    return null;
}

/**
 * Run the endpoint. Returns the envelope output (the JSON string in testable mode).
 *
 * $deps overrides (all optional):
 *   enabled          ?string   raw HEALTH_ENABLED value
 *   token            ?string   configured HEALTH_TOKEN
 *   php_version      string
 *   loaded_extensions array
 *   db               callable(): mixed          (see health_check_db $probe)
 *   uploads_dir      ?string
 *   uploads_writable callable(string): bool
 *   gemini_key       ?string   API key used for gemini_configured and the probe
 *   fetcher, clock, cache_path                  (see health_probe_gemini)
 *   logger           callable(string): void
 */
function health_handle(string $method, array $query, array $headers, array $deps = [])
{
    return envelope_handle(function () use ($method, $query, $headers, $deps) {
        $enabledRaw = array_key_exists('enabled', $deps) ? $deps['enabled'] : config_get('HEALTH_ENABLED');
        if (!health_parse_enabled($enabledRaw)) {
            return envelope_error(404, 'Not found');
        }
        if (strtoupper($method) !== 'GET') {
            return envelope_error(405, 'Method not allowed');
        }

        $token = array_key_exists('token', $deps) ? $deps['token'] : config_get('HEALTH_TOKEN');
        if ($token !== null && $token !== '') {
            $supplied = health_header($headers, 'X-Health-Token') ?? '';
            if (!health_token_matches($token, $supplied)) {
                return envelope_error(403, 'Forbidden');
            }
        }

        $logger = $deps['logger'] ?? null;
        $phpVersion = (string) ($deps['php_version'] ?? PHP_VERSION);
        $loaded = $deps['loaded_extensions'] ?? get_loaded_extensions();

        $loadedLower = array_map(static fn ($n) => strtolower((string) $n), $loaded);
        $extensions = [];
        foreach (required_extensions() as $ext) {
            $extensions[$ext] = in_array(strtolower($ext), $loadedLower, true);
        }

        $phpOk = health_check_php($phpVersion);
        $extOk = health_check_extensions($loaded, $logger);
        $dbOk = health_check_db($deps['db'] ?? null, $logger);
        $uploadsOk = health_check_uploads_writable($deps['uploads_dir'] ?? null, $deps['uploads_writable'] ?? null, $logger);

        $apiKey = array_key_exists('gemini_key', $deps) ? $deps['gemini_key'] : config_gemini_api_key();
        $configured = $apiKey !== null && trim((string) $apiKey) !== '';

        $reachable = 'skipped';
        if (isset($query['probe']) && $query['probe'] === 'gemini') {
            $reachable = health_probe_gemini(
                $deps['fetcher'] ?? null,
                $deps['clock'] ?? null,
                $deps['cache_path'] ?? null,
                $configured ? (string) $apiKey : '',
                null,
                $logger
            );
        }

        return envelope_success([
            'ready' => health_compute_ready($phpOk, $extOk, $dbOk, $uploadsOk),
            'php_version' => $phpVersion,
            'extensions' => $extensions,
            'db_ok' => $dbOk,
            'uploads_writable' => $uploadsOk,
            'gemini_configured' => $configured,
            'gemini_reachable' => $reachable,
        ]);
    });
}

/** @return array<string,string> request headers on any SAPI */
function health_request_headers(): array
{
    if (function_exists('getallheaders')) {
        $h = getallheaders();
        if (is_array($h)) {
            return $h;
        }
    }
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (is_string($k) && strncmp($k, 'HTTP_', 5) === 0 && is_string($v)) {
            $out[str_replace('_', '-', substr($k, 5))] = $v;
        }
    }
    return $out;
}

// Run only when requested directly, not when included by tests.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    health_handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $_GET, health_request_headers());
}
