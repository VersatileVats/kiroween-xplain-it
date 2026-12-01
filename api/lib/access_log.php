<?php
declare(strict_types=1);

/**
 * Access log: who connected, in logs/access.log (next to log.txt). Only VISIT, SIGNUP, VERIFIED,
 * LOGIN and LOGIN_FAIL belong here; everything the app does (generate, publish, collabs, errors)
 * goes to log.txt through app_log(). One line per event, timestamp first, newest at the bottom:
 *
 *   2026-11-29 18:18:23 UTC | VISIT     | guest    | 203.0.113.9     | Chrome/Windows
 *   2026-11-29 18:20:41 UTC | LOGIN     | Vats     | 203.0.113.9     | Chrome/Windows
 *
 * Page visits are written once per visitor (IP + browser) per 30 minutes, so reloads and
 * bots do not fill the file. No emails, passwords, codes or request bodies are written.
 * Logging never throws and never prints.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app_log.php';

const ACCESS_LOG_MAX_BYTES = 524288;
const ACCESS_LOG_VISIT_WINDOW = 1800;
const ACCESS_LOG_SEEN_MAX = 500;
const ACCESS_LOG_DETAIL_MAX = 80;

/** logs/access.log, in the same folder as the application log. */
function access_log_path(): string
{
    return dirname(config_app_log_path()) . DIRECTORY_SEPARATOR . 'access.log';
}

/** Client IP from REMOTE_ADDR only (forwarded headers can be spoofed). Empty or invalid becomes "-". */
function access_log_ip(?string $ip = null): string
{
    $ip = $ip ?? (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '-';
}

/** Short "Browser/OS" label from a User-Agent string, or "bot" / "-". */
function access_log_agent(?string $ua = null): string
{
    $ua = $ua ?? (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if ($ua === '') {
        return '-';
    }
    if (preg_match('/bot|crawl|spider|curl|wget|python|java|go-http|scrapy|headless/i', $ua) === 1) {
        return 'bot';
    }
    $browser = 'Other';
    foreach (['Edg' => 'Edge', 'OPR' => 'Opera', 'Firefox' => 'Firefox', 'Chrome' => 'Chrome', 'Safari' => 'Safari'] as $needle => $label) {
        if (str_contains($ua, $needle)) {
            $browser = $label;
            break;
        }
    }
    $os = 'Other';
    foreach (['Android' => 'Android', 'iPhone' => 'iOS', 'iPad' => 'iOS', 'Windows' => 'Windows', 'Mac OS' => 'macOS', 'Linux' => 'Linux'] as $needle => $label) {
        if (str_contains($ua, $needle)) {
            $os = $label;
            break;
        }
    }
    return $browser . '/' . $os;
}

/** Keep a value on one line, printable, and short, so a visitor cannot forge log lines. */
function access_log_clean(string $s, int $max): string
{
    $s = preg_replace('/[\x00-\x1F\x7F|]+/u', ' ', $s) ?? '';
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? '');
    $s = app_log_scrub_string($s);
    return mb_strlen($s, 'UTF-8') > $max ? mb_substr($s, 0, $max, 'UTF-8') : $s;
}

/** Pure formatter for one line (no newline). */
function access_log_format(string $event, string $user, string $ip, string $agent, string $detail = '', ?int $now = null): string
{
    $parts = [
        gmdate('Y-m-d H:i:s', $now ?? time()) . ' UTC',
        str_pad(access_log_clean($event, 14), 14),
        str_pad(access_log_clean($user, 20) ?: '-', 20),
        str_pad($ip, 15),
        $agent,
    ];
    $detail = access_log_clean($detail, ACCESS_LOG_DETAIL_MAX);
    if ($detail !== '') {
        $parts[] = $detail;
    }
    return implode(' | ', $parts);
}

/** Append one event line. Never throws, never prints. */
function access_log_event(string $event, string $user = 'guest', string $detail = '', ?string $ip = null): void
{
    try {
        if (!config_app_log_enabled()) {
            return;
        }
        $line = access_log_format($event, $user, access_log_ip($ip), access_log_agent(), $detail);
        $path = access_log_path();
        $dir = dirname($path);
        app_log_prepare_dir($dir);

        clearstatcache(true, $path);
        $size = @filesize($path);
        if ($size !== false && $size > ACCESS_LOG_MAX_BYTES) {
            $rotated = $dir . DIRECTORY_SEPARATOR . 'access.1.log';
            if (is_file($rotated)) {
                @unlink($rotated);
            }
            @rename($path, $rotated);
        }
        if (@file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            @file_put_contents($path, $line . "\n", FILE_APPEND);
        }
    } catch (Throwable) {
        // a diagnostic must never break a request
    }
}

/**
 * Decide whether this visitor (IP + browser) gets a new VISIT line. Remembers visitors in
 * logs/access_seen.json for ACCESS_LOG_VISIT_WINDOW seconds. Returns true if it cannot decide.
 */
function access_log_visit_is_new(string $ip, string $agent, ?int $now = null, ?string $statePath = null): bool
{
    try {
        $now = $now ?? time();
        $statePath = $statePath ?? dirname(access_log_path()) . DIRECTORY_SEPARATOR . 'access_seen.json';
        app_log_prepare_dir(dirname($statePath));
        $fh = @fopen($statePath, 'c+');
        if ($fh === false) {
            return true;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return true;
            }
            $raw = stream_get_contents($fh);
            $seen = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
            $seen = is_array($seen) ? $seen : [];
            foreach ($seen as $k => $ts) {
                if (!is_int($ts) || $now - $ts >= ACCESS_LOG_VISIT_WINDOW) {
                    unset($seen[$k]);
                }
            }
            $key = substr(sha1($ip . '|' . $agent), 0, 16);
            $isNew = !isset($seen[$key]);
            if ($isNew) {
                $seen[$key] = $now;
                if (count($seen) > ACCESS_LOG_SEEN_MAX) {
                    asort($seen);
                    $seen = array_slice($seen, -ACCESS_LOG_SEEN_MAX, null, true);
                }
                ftruncate($fh, 0);
                rewind($fh);
                fwrite($fh, (string) json_encode($seen));
            }
            flock($fh, LOCK_UN);
            return $isNew;
        } finally {
            fclose($fh);
        }
    } catch (Throwable) {
        return true;
    }
}

/** Log a page visit once per visitor per 30 minutes. */
function access_log_visit(string $user = 'guest', ?string $ip = null): void
{
    try {
        if (!config_app_log_enabled()) {
            return;
        }
        if (access_log_visit_is_new(access_log_ip($ip), access_log_agent())) {
            access_log_event('VISIT', $user, '', $ip);
        }
    } catch (Throwable) {
        // silenced by design
    }
}

/** Username for a user id, or "user#<id>" if it cannot be read. Never throws. */
function access_log_user(PDO $pdo, int $userId): string
{
    try {
        $stmt = $pdo->prepare('SELECT username FROM xit_users WHERE id = :id');
        $stmt->execute([':id' => $userId]);
        $name = $stmt->fetchColumn();
        return is_string($name) && $name !== '' ? $name : 'user#' . $userId;
    } catch (Throwable) {
        return 'user#' . $userId;
    }
}
