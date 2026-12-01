<?php
declare(strict_types=1);

/**
 * Application log (logs/log.txt, or APP_LOG_PATH): one short, readable line per request.
 *
 *   2026-11-30 06:59:42 UTC | INFO  | Vats             | Explainer generated: "The Story of McDonald's" (Simple, v1, #12, -20 credits)
 *   2026-11-30 07:02:10 UTC | ERROR | Vats             | Gemini synthesize speech failed: HTTP 429 RESOURCE_EXHAUSTED x3 · Voiceover skipped: time_budget [explainers.php?action=narrate]
 *
 * Every app_log() call made during a request is collected and written as ONE line when the request
 * ends (envelope_handle, or PHP shutdown for scripts such as the CRON). Routine progress steps
 * (scene image sub-steps, stored files, successful images) are not written at all.
 * Columns: time (UTC) | level (INFO, WARN, ERROR) | username (guest, system for CLI) | what happened.
 * Secrets and emails are scrubbed, values are kept on one line and capped. Never throws, never prints.
 */

require_once __DIR__ . '/config.php';

const APP_LOG_MAX_BYTES = 1048576;
const APP_LOG_REDACTED = '[redacted]';
const APP_LOG_MAX_STRING = 500;
const APP_LOG_MAX_ITEMS = 40;
const APP_LOG_MAX_DEPTH = 4;
const APP_LOG_PROMPT_MAX = 80;
const APP_LOG_FRAGMENT_MAX = 300;
const APP_LOG_LINE_MAX = 700;
const APP_LOG_BUFFER_MAX = 50;

/** Create the log directory with a deny-all .htaccess and an empty index.html. Never throws. */
function app_log_prepare_dir(string $dir): void
{
    try {
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!is_dir($dir)) {
            return;
        }
        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n");
        }
        $index = $dir . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
    } catch (Throwable) {
        // silenced by design
    }
}

/** Redact secret-looking substrings inside a string. */
function app_log_scrub_string(string $s): string
{
    $s = preg_replace('/AIza[0-9A-Za-z_\-]{20,}/', APP_LOG_REDACTED, $s) ?? APP_LOG_REDACTED;
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', APP_LOG_REDACTED, $s) ?? APP_LOG_REDACTED;
    return $s;
}

/**
 * Pure sanitizer: redaction, truncation and byte sizes, recursive.
 *
 * @param array<mixed> $context
 * @return array<mixed>
 */
function app_log_sanitize(array $context, int $depth = 1): array
{
    $out = [];
    $count = 0;
    foreach ($context as $k => $v) {
        if (++$count > APP_LOG_MAX_ITEMS) {
            $out['_truncated'] = true;
            break;
        }
        $name = is_string($k) ? strtolower($k) : '';
        $outKey = is_string($k) && !mb_check_encoding($k, 'UTF-8') ? '[binary-key]' : $k;

        if ($name !== '') {
            foreach (['key', 'secret', 'token', 'password', 'cookie', 'session', 'authorization', 'email'] as $bad) {
                if (str_contains($name, $bad)) {
                    $out[$outKey] = APP_LOG_REDACTED;
                    continue 2;
                }
            }
        }

        if (is_array($v)) {
            $out[$outKey] = $depth >= APP_LOG_MAX_DEPTH ? '[max depth]' : app_log_sanitize($v, $depth + 1);
        } elseif (is_string($v)) {
            if ($name === 'bytes' || !mb_check_encoding($v, 'UTF-8')) {
                $out[$outKey] = ['bytes_len' => strlen($v)];
                continue;
            }
            if ($name === 'sid' && preg_match('/\A[A-Za-z0-9,\-]{26,128}\z/', $v) === 1) {
                $out[$outKey] = APP_LOG_REDACTED;
                continue;
            }
            $v = app_log_scrub_string($v);
            $limit = $name === 'prompt' ? APP_LOG_PROMPT_MAX : APP_LOG_MAX_STRING;
            if (mb_strlen($v, 'UTF-8') > $limit) {
                $v = mb_substr($v, 0, $limit, 'UTF-8');
            }
            $out[$outKey] = $v;
        } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
            $out[$outKey] = $v;
        } else {
            $out[$outKey] = '[' . get_debug_type($v) . ']';
        }
    }
    return $out;
}

/** One printable line: no line breaks or "|" (the column separator), scrubbed, capped. */
function app_log_one_line(string $s, int $max): string
{
    $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    $s = str_replace('|', '/', $s);
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    $s = app_log_scrub_string($s);
    return mb_strlen($s, 'UTF-8') > $max ? rtrim(mb_substr($s, 0, $max - 3, 'UTF-8')) . '...' : $s;
}

/** True for routine progress steps that are never written. */
function app_log_quiet(string $channel, string $event, array $ctx): bool
{
    if ($channel === 'scene_image') {
        if ($event === 'rejected' || $event === 'rate_limit') {
            return false;
        }
        if ($event === 'final') {
            return in_array((string) ($ctx['status'] ?? ''), ['ok', 'existing', 'recovered'], true);
        }
        return true; // request, gemini_call, gemini_result, validation, stored, db_* and recovery steps
    }
    return $channel === 'narration' && $event === 'stored';
}

/** INFO, WARN or ERROR for one entry. */
function app_log_level(string $channel, string $event, array $ctx): string
{
    $e = strtolower($event);
    if (($ctx['level'] ?? null) === 'warning') {
        return 'WARN';
    }
    if ($channel === 'api' || preg_match('/unhandled|fail|error/', $e) === 1) {
        return 'ERROR';
    }
    if (preg_match('/rejected|skipped|rate_limit|not_configured|missing|tts_result|final/', $e) === 1) {
        return 'WARN';
    }
    return 'INFO';
}

/** Display name of a stored lens value. */
function app_log_lens_label(string $lens): string
{
    return ['eli12' => 'Simple', 'visual_analogy' => 'Analogy', 'technical_deep_dive' => 'Deep Dive'][$lens] ?? $lens;
}

/** Short human sentence for one entry (sanitized context). */
function app_log_message(string $channel, string $event, array $c): string
{
    $s = static fn(string $k): string => isset($c[$k]) && is_scalar($c[$k]) ? (string) $c[$k] : '';
    $quoted = static fn(string $k): string => $s($k) !== '' ? ' "' . $s($k) . '"' : '';
    $version = static fn(): string => $s('version') !== '' ? ' v' . $s('version') : '';

    switch ($channel . '/' . $event) {
        case 'event/video_generated':
            $bits = array_filter([
                app_log_lens_label($s('lens')),
                ltrim($version()),
                $s('explainer') !== '' ? '#' . $s('explainer') : '',
                $s('cost') !== '' ? '-' . $s('cost') . ' credits' : '',
                ($c['narration'] ?? true) === false ? 'no voiceover yet' : '',
            ], static fn($b) => $b !== '');
            return 'Explainer generated:' . $quoted('title') . ($bits ? ' (' . implode(', ', $bits) . ')' : '');
        case 'event/video_saved':
            return 'Video saved:' . $quoted('title') . $version();
        case 'event/published':
            return 'Published:' . $quoted('title') . $version() . ((int) $s('version') > 1 ? ' (collab completed)' : '');
        case 'event/collab_requested':
            return 'Collab requested' . ($s('title') !== '' ? ' on "' . $s('title') . '"' : '') . ' (10 credits frozen)';
        case 'event/collab_accepted':
            return 'Collab accepted:' . $quoted('title') . $version() . ' draft created';
        case 'event/collab_declined':
            return 'Collab declined: request #' . $s('collab_request_id') . ', frozen credits refunded';
        case 'event/collab_expired':
            return 'Collab request #' . $s('collab_request_id') . ' expired, frozen credits refunded';
        case 'api/unhandled_exception':
            $msg = mb_substr($s('message'), 0, 160, 'UTF-8');
            return 'Unhandled ' . $s('class') . ': ' . $msg . ' at ' . $s('file') . ':' . $s('line');
        case 'gemini/call_failed':
            $op = str_replace('_', ' ', (string) preg_replace('/^gemini_/', '', $s('op')));
            return 'Gemini ' . $op . ' failed: HTTP ' . $s('http')
                . ($s('gemini_status') !== '' ? ' ' . $s('gemini_status') : '')
                . ($s('message') !== '' ? ' (' . mb_substr($s('message'), 0, 120, 'UTF-8') . ')' : '');
        case 'gemini/image_failed':
            return 'Gemini image failed: ' . $s('status') . ' (HTTP ' . $s('http') . ')';
        case 'narration/tts_result':
            return 'Voiceover ' . $s('status') . ' (HTTP ' . $s('http') . ', ' . $s('ms') . ' ms)';
        case 'narration/skipped':
            return 'Voiceover skipped: ' . $s('reason');
        case 'narration/failed':
            return 'Voiceover failed: ' . $s('error') . ($s('message') !== '' ? ' ' . $s('message') : '');
        case 'scene_image/final':
            return 'Scene ' . ((int) $s('scene') + 1) . ' image ' . $s('status')
                . ($s('reason') !== '' ? ': ' . $s('reason') : '')
                . ' (#' . $s('explainer') . $version() . ')';
        case 'scene_image/rejected':
            return 'Scene image request rejected: ' . $s('reason');
        case 'scene_image/rate_limit':
            return 'Scene images rate limited (' . $s('scope') . ')';
        case 'mail/sent':
            return 'Email sent: ' . $s('purpose');
        case 'mail/failed':
            return 'Email failed: ' . $s('purpose') . ' via ' . $s('transport');
        case 'mail/rejected':
            return 'Email not sent (invalid address or header): ' . $s('purpose');
        case 'mail/not_configured':
            return 'Email not configured: missing ' . $s('missing');
    }

    // Anything else: "Channel event words: key=value, ..."
    $pairs = [];
    foreach ($c as $k => $v) {
        if (in_array($k, ['level', 'user', 'username'], true) || !is_scalar($v)) {
            continue;
        }
        $pairs[] = $k . '=' . (is_bool($v) ? ($v ? 'true' : 'false') : (string) $v);
    }
    return ucfirst($channel) . ' ' . str_replace('_', ' ', $event) . ($pairs ? ': ' . implode(', ', $pairs) : '');
}

/**
 * Collect one entry for this request's log line. Never throws, never prints.
 * Context keys "username" (string) or "user" (int id) name the Member; otherwise the session user is used.
 */
function app_log(string $channel, string $event, array $context = []): void
{
    try {
        if (!config_app_log_enabled()) {
            return;
        }
        $ctx = app_log_sanitize($context);
        if (app_log_quiet($channel, $event, $ctx)) {
            return;
        }
        if (!isset($GLOBALS['__app_log_buffer']) || !is_array($GLOBALS['__app_log_buffer'])) {
            $GLOBALS['__app_log_buffer'] = [];
        }
        if (empty($GLOBALS['__app_log_shutdown'])) {
            $GLOBALS['__app_log_shutdown'] = true;
            register_shutdown_function('app_log_flush');
        }
        if (count($GLOBALS['__app_log_buffer']) >= APP_LOG_BUFFER_MAX) {
            return;
        }
        $GLOBALS['__app_log_buffer'][] = [
            'level' => app_log_level($channel, $event, $ctx),
            'msg' => app_log_one_line(app_log_message($channel, $event, $ctx), APP_LOG_FRAGMENT_MAX),
            'first' => $channel === 'event',
            'username' => is_string($context['username'] ?? null) && $context['username'] !== '' ? $context['username'] : null,
            'user_id' => is_int($context['user'] ?? null) ? $context['user'] : null,
        ];
    } catch (Throwable) {
        // a diagnostic must never break a request
    }
}

/** Write everything collected for this request as one line, then empty the buffer. Never throws. */
function app_log_flush(): void
{
    try {
        $entries = $GLOBALS['__app_log_buffer'] ?? [];
        $GLOBALS['__app_log_buffer'] = [];
        if (!is_array($entries) || $entries === []) {
            return;
        }
        $rank = ['INFO' => 0, 'WARN' => 1, 'ERROR' => 2];
        $level = 'INFO';
        $username = null;
        $userId = null;
        $counts = [];
        $headline = [];
        $rest = [];
        foreach ($entries as $e) {
            if ($rank[$e['level']] > $rank[$level]) {
                $level = $e['level'];
            }
            $username ??= $e['username'];
            $userId ??= $e['user_id'];
            $m = $e['msg'];
            if (!isset($counts[$m])) {
                $counts[$m] = 0;
                if ($e['first']) {
                    $headline[] = $m;
                } else {
                    $rest[] = $m;
                }
            }
            $counts[$m]++;
        }
        $parts = [];
        foreach (array_merge($headline, $rest) as $m) {
            $parts[] = $counts[$m] > 1 ? $m . ' x' . $counts[$m] : $m;
        }
        $message = implode(' · ', $parts);
        if ($level !== 'INFO') {
            $where = app_log_where();
            if ($where !== '') {
                $message .= ' [' . $where . ']';
            }
        }
        $line = gmdate('Y-m-d H:i:s') . ' UTC | ' . str_pad($level, 5) . ' | '
            . str_pad(app_log_one_line(app_log_user_label($username, $userId), 30), 16) . ' | '
            . app_log_one_line($message, APP_LOG_LINE_MAX);
        app_log_write($line);
    } catch (Throwable) {
        // silenced by design
    }
}

/** "explainers.php?action=generate" for web requests, the script name for CLI. */
function app_log_where(): string
{
    $script = basename((string) ($_SERVER['SCRIPT_NAME'] ?? ''));
    if (PHP_SAPI === 'cli') {
        return $script;
    }
    $action = $_GET['action'] ?? null;
    if (is_string($action) && preg_match('/\A[a-z_]{1,40}\z/', $action) === 1) {
        return $script . '?action=' . $action;
    }
    return $script;
}

/** Username for the line: explicit name, else the given or session user id looked up, else guest/system. */
function app_log_user_label(?string $username, ?int $userId): string
{
    if ($username !== null && $username !== '') {
        return $username;
    }
    if ($userId === null && session_status() === PHP_SESSION_ACTIVE) {
        $sid = $_SESSION['user_id'] ?? null;
        if (is_int($sid) || (is_string($sid) && ctype_digit($sid))) {
            $userId = (int) $sid > 0 ? (int) $sid : null;
        }
    }
    if ($userId === null) {
        return PHP_SAPI === 'cli' ? 'system' : 'guest';
    }
    static $cache = [];
    if (isset($cache[$userId])) {
        return $cache[$userId];
    }
    $label = 'user#' . $userId;
    try {
        if (function_exists('db')) {
            $stmt = db()->prepare('SELECT username FROM xit_users WHERE id = ?');
            $stmt->execute([$userId]);
            $name = $stmt->fetchColumn();
            $stmt->closeCursor();
            if (is_string($name) && $name !== '') {
                $label = $name;
            }
        }
    } catch (Throwable) {
        // keep user#id
    }
    return $cache[$userId] = $label;
}

/** Append one line, moving an old JSON-format log aside once and rotating at 1 MB. Never throws. */
function app_log_write(string $line): void
{
    try {
        $path = config_app_log_path();
        $dir = dirname($path);
        app_log_prepare_dir($dir);

        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size !== false && $size > 0) {
            $fh = @fopen($path, 'rb');
            $firstByte = $fh !== false ? (string) fread($fh, 1) : '';
            if ($fh !== false) {
                fclose($fh);
            }
            $target = null;
            if ($firstByte === '{') {
                $target = $dir . DIRECTORY_SEPARATOR . 'log.old.txt'; // previous JSON format, kept once
            } elseif ($size > APP_LOG_MAX_BYTES) {
                $target = $dir . DIRECTORY_SEPARATOR . 'log.1.txt';
            }
            if ($target !== null) {
                if (is_file($target)) {
                    @unlink($target);
                }
                @rename($path, $target);
            }
        }

        // LOCK_EX fails on some shared filesystems; retry once without the lock.
        if (@file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            @file_put_contents($path, $line . "\n", FILE_APPEND);
        }
    } catch (Throwable) {
        // a diagnostic must never break a request
    }
}
