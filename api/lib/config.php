<?php

declare(strict_types=1);

/**
 * Config accessor. Resolution order per key (first source that defines it wins):
 *   1. real environment variables (getenv / $_ENV)
 *   2. config.local.php or .env in the Private_Root (one level above the Web_Root)
 *   3. config.local.php fallback inside api/
 * Local files are loaded at most once per request.
 */

if (!class_exists('ConfigError')) {
    /** Thrown when a required config key is missing. Message never contains a value. */
    class ConfigError extends RuntimeException
    {
    }
}

/**
 * Candidate config.local.php locations, in priority order.
 * Tests may override via $GLOBALS['__config_paths'] before the first lookup.
 *
 * @return string[]
 */
function config_local_paths(): array
{
    if (isset($GLOBALS['__config_paths']) && is_array($GLOBALS['__config_paths'])) {
        return $GLOBALS['__config_paths'];
    }
    return [
        dirname(__DIR__, 3) . '/config.local.php', // Private_Root
        dirname(__DIR__, 3) . '/.env',             // Private_Root
        dirname(__DIR__) . '/config.local.php',    // api/ fallback
    ];
}

/**
 * Load local config files once. Returns one array per existing file, in priority order.
 *
 * @return array<int, array<string, mixed>>
 */
function config_local_sources(): array
{
    static $sources = null;
    if ($sources !== null && !isset($GLOBALS['__config_reload'])) {
        return $sources;
    }
    unset($GLOBALS['__config_reload']);

    $sources = [];
    foreach (config_local_paths() as $path) {
        if (!is_file($path)) {
            continue;
        }
        if (substr($path, -4) === '.env') {
            $data = config_parse_env((string) file_get_contents($path));
        } else {
            $data = (static function (string $file) {
                return include $file;
            })($path);
        }
        if (is_array($data)) {
            $sources[] = $data;
        }
    }
    return $sources;
}

/**
 * Parse KEY=VALUE .env content (comments, blank lines, optional quotes).
 *
 * @return array<string, string>
 */
function config_parse_env(string $text): array
{
    $out = [];
    foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
            $v = substr($v, 1, -1);
        }
        if ($k !== '') {
            $out[$k] = $v;
        }
    }
    return $out;
}

/** Force the next lookup to reload local files (for tests). */
function config_reset(): void
{
    $GLOBALS['__config_reload'] = true;
}

/**
 * Resolve a key. When $sources is given it replaces ALL sources (environment
 * included): key=>value arrays in priority order, first definer wins.
 */
function config_resolve(string $key, ?array $sources = null): ?string
{
    if ($sources === null) {
        $env = getenv($key);
        if ($env !== false) {
            return $env;
        }
        if (isset($_ENV[$key]) && is_scalar($_ENV[$key])) {
            return (string) $_ENV[$key];
        }
        $sources = config_local_sources();
    }
    foreach ($sources as $source) {
        if (array_key_exists($key, $source) && $source[$key] !== null && is_scalar($source[$key])) {
            return (string) $source[$key];
        }
    }
    return null;
}

function config_get(string $key, ?string $default = null, ?array $sources = null): ?string
{
    $value = config_resolve($key, $sources);
    return $value ?? $default;
}

/** @throws ConfigError if the key is missing or empty. The message names the key, never its value. */
function config_require(string $key, ?array $sources = null): string
{
    $value = config_resolve($key, $sources);
    if ($value === null || $value === '') {
        throw new ConfigError('Missing required configuration key: ' . $key);
    }
    return $value;
}

function config_gemini_text_model(): string
{
    $v = config_get('GEMINI_TEXT_MODEL');
    return ($v === null || trim($v) === '') ? 'gemini-3.5-flash-lite' : trim($v);
}

function config_gemini_narration_model(): string
{
    $v = config_get('GEMINI_NARRATION_MODEL');
    return ($v === null || trim($v) === '') ? 'gemini-3.8-flash-lite-tts' : trim($v);
}

/**
 * Narration defaults to on: an unset or blank NARRATION_ENABLED means true.
 * Any non-blank value must be true/1 (case-insensitive) to enable, so
 * false/0/off/no disable it. A Gemini API key is always required.
 *
 * @param array<int, array<string, mixed>>|null $sources test override, see config_resolve()
 */
function config_narration_enabled(?array $sources = null): bool
{
    $flag = config_get('NARRATION_ENABLED', null, $sources);
    if ($flag !== null && trim($flag) !== ''
        && !in_array(strtolower(trim($flag)), ['true', '1'], true)) {
        return false;
    }
    $key = config_get('GEMINI_API_KEY', null, $sources);
    return $key !== null && trim($key) !== '';
}

function config_gemini_embedding_model(): string
{
    $v = config_get('GEMINI_EMBEDDING_MODEL');
    return ($v === null || trim($v) === '') ? 'gemini-embedding-001' : trim($v);
}

/** Embedding vector size (GEMINI_EMBEDDING_DIMENSIONS), default 768, clamped to 128..3072. */
function config_embedding_dimensions(): int
{
    $v = config_get('GEMINI_EMBEDDING_DIMENSIONS');
    if ($v === null || !is_numeric(trim($v))) {
        return 768;
    }
    return max(128, min(3072, (int) round((float) trim($v))));
}

/** Minimum cosine similarity for semantic search hits (SEARCH_SIMILARITY_THRESHOLD), default 0.60, clamped to 0..1. */
function config_search_similarity_threshold(): float
{
    $v = config_get('SEARCH_SIMILARITY_THRESHOLD');
    if ($v === null || !is_numeric(trim($v))) {
        return 0.60;
    }
    return max(0.0, min(1.0, (float) trim($v)));
}

/** Max uploaded video size in bytes (MEDIA_MAX_VIDEO_BYTES), default 15 MB, clamped to 1 MB..64 MB. */
function config_media_max_video_bytes(): int
{
    $v = config_get('MEDIA_MAX_VIDEO_BYTES');
    if ($v === null || !is_numeric(trim($v))) {
        return 15728640;
    }
    return max(1048576, min(67108864, (int) round((float) trim($v))));
}

/** Scene image model (GEMINI_IMAGE_MODEL), default gemini-3.1-flash-lite-image. */
function config_gemini_image_model(): string
{
    $v = config_get('GEMINI_IMAGE_MODEL');
    return ($v === null || trim($v) === '') ? 'gemini-3.1-flash-lite-image' : trim($v);
}

/**
 * Scene images default to on: an unset or blank SCENE_IMAGES_ENABLED means true.
 * false/0/off/no (case-insensitive, trimmed) disable; any other value enables.
 *
 * @param array<int, array<string, mixed>>|null $sources test override, see config_resolve()
 */
function config_scene_images_enabled(?array $sources = null): bool
{
    $flag = config_get('SCENE_IMAGES_ENABLED', null, $sources);
    if ($flag === null || trim($flag) === '') {
        return true;
    }
    return !in_array(strtolower(trim($flag)), ['false', '0', 'off', 'no'], true);
}

/**
 * Application log switch: an unset or blank APP_LOG_ENABLED means true.
 * false/0/off/no (case-insensitive, trimmed) disable; any other value enables.
 *
 * @param array<int, array<string, mixed>>|null $sources test override, see config_resolve()
 */
function config_app_log_enabled(?array $sources = null): bool
{
    $flag = config_get('APP_LOG_ENABLED', null, $sources);
    if ($flag === null || trim($flag) === '') {
        return true;
    }
    return !in_array(strtolower(trim($flag)), ['false', '0', 'off', 'no'], true);
}

/** Application log file (APP_LOG_PATH), default <project root>/logs/log.txt. */
function config_app_log_path(): string
{
    $v = config_get('APP_LOG_PATH');
    return ($v === null || trim($v) === '') ? dirname(__DIR__, 2) . '/logs/log.txt' : trim($v);
}

/**
 * New-account onboarding switch: an unset or blank SIGNUPS_ENABLED means true.
 * false/0/off/no (case-insensitive, trimmed) pause sign-up and email confirmation;
 * existing accounts can still sign in.
 *
 * @param array<int, array<string, mixed>>|null $sources test override, see config_resolve()
 */
function config_signups_enabled(?array $sources = null): bool
{
    $flag = config_get('SIGNUPS_ENABLED', null, $sources);
    if ($flag === null || trim($flag) === '') {
        return true;
    }
    return !in_array(strtolower(trim($flag)), ['false', '0', 'off', 'no'], true);
}

/** Max scene image size in bytes (SCENE_IMAGE_MAX_BYTES), default 4 MB, clamped to 256 KB..8 MB. */
function config_scene_image_max_bytes(): int
{
    $v = config_get('SCENE_IMAGE_MAX_BYTES');
    if ($v === null || !is_numeric(trim($v))) {
        return 4194304;
    }
    return max(262144, min(8388608, (int) round((float) trim($v))));
}

/**
 * Mail transport (MAIL_TRANSPORT): 'mail' (PHP mail(), the default) or 'file'
 * (local development: messages are written under logs/mail/ instead of being sent).
 */
function config_mail_transport(): string
{
    $v = config_get('MAIL_TRANSPORT');
    return ($v !== null && strtolower(trim($v)) === 'file') ? 'file' : 'mail';
}

/** Sender address (MAIL_FROM), or null when unset or not a valid email. */
function config_mail_from(): ?string
{
    $v = config_get('MAIL_FROM');
    if ($v === null) {
        return null;
    }
    $v = trim($v);
    return ($v !== '' && preg_match('/[\r\n\0]/', $v) !== 1 && filter_var($v, FILTER_VALIDATE_EMAIL) !== false) ? $v : null;
}

/** Sender display name (MAIL_FROM_NAME), default "xplain it!", single line, at most 60 characters. */
function config_mail_from_name(): string
{
    $v = config_get('MAIL_FROM_NAME');
    $v = $v === null ? '' : trim((string) preg_replace('/[\r\n\0]+/', ' ', $v));
    return $v === '' ? 'xplain it!' : mb_substr($v, 0, 60, 'UTF-8');
}

/**
 * Public site address used in email links (APP_BASE_URL), trimmed and without a trailing slash.
 * Null when unset or not an http(s) URL.
 */
function config_app_base_url(?array $sources = null): ?string
{
    $v = config_get('APP_BASE_URL', null, $sources);
    if ($v === null) {
        return null;
    }
    $v = rtrim(trim($v), '/');
    if ($v === '' || preg_match('/[\s\x00-\x1f]/', $v) === 1) {
        return null;
    }
    if (preg_match('#^https?://[^/?\#]+#i', $v) !== 1) {
        return null;
    }
    return $v;
}

/** Reactions allowed per Member per minute (REACTION_RATE_LIMIT), default 60, clamped to 1..1000. */
function config_reaction_rate_limit(): int
{
    $v = config_get('REACTION_RATE_LIMIT');
    if ($v === null || !is_numeric(trim($v))) {
        return 60;
    }
    return max(1, min(1000, (int) round((float) trim($v))));
}

function config_gemini_api_key(): ?string
{
    $v = config_get('GEMINI_API_KEY');
    return ($v === null || trim($v) === '') ? null : $v;
}

/** DB host, defaulting to localhost when unset or blank. */
function config_db_host(): string
{
    $v = config_get('DB_HOST');
    return ($v === null || trim($v) === '') ? 'localhost' : trim($v);
}
