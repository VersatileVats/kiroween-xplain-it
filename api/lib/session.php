<?php
declare(strict_types=1);

/**
 * Session helpers for logged-in users.
 * The session stores only the active user id; it never changes a wallet.
 */

const SESSION_USER_KEY = 'user_id';

/** Start the session with HttpOnly, SameSite=Lax cookies. Safe to call repeatedly. */
function session_start_safe(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443');

    if (!headers_sent()) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    session_start();
}

function session_get_user_id(): ?int
{
    session_start_safe();
    $id = $_SESSION[SESSION_USER_KEY] ?? null;
    if (is_int($id)) {
        return $id > 0 ? $id : null;
    }
    if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
        return (int) $id;
    }
    return null;
}

/**
 * Store the active user id and its auth_version, and regenerate the session id (fixation defence).
 * A password reset bumps the user's auth_version, which signs out sessions holding the old value.
 */
function session_set_user_id(int $userId, int $authVersion = 0): void
{
    session_start_safe();
    session_regenerate_id(true);
    $_SESSION[SESSION_USER_KEY] = $userId;
    $_SESSION[SESSION_AUTH_VERSION_KEY] = $authVersion;
    unset($_SESSION[SESSION_PENDING_VERIFY_KEY]);
}

function session_clear_user(): void
{
    session_start_safe();
    unset($_SESSION[SESSION_USER_KEY], $_SESSION[SESSION_AUTH_VERSION_KEY]);
}

const SESSION_AUTH_VERSION_KEY = 'auth_version';
/** Account that signed up (or signed in) but has not confirmed its email yet. Not a login. */
const SESSION_PENDING_VERIFY_KEY = 'pending_verify_user_id';

/** auth_version stored at login; sessions from before this field existed count as 0. */
function session_get_auth_version(): int
{
    session_start_safe();
    $v = $_SESSION[SESSION_AUTH_VERSION_KEY] ?? 0;
    return is_int($v) && $v >= 0 ? $v : 0;
}

/**
 * True when the session user still exists and its auth_version matches the session's,
 * so sessions opened before a password reset stop working.
 */
function session_user_is_current(PDO $pdo, int $userId): bool
{
    $stmt = $pdo->prepare('SELECT auth_version FROM xit_users WHERE id = ?');
    $stmt->execute([$userId]);
    $v = $stmt->fetchColumn();
    $stmt->closeCursor();
    return $v !== false && (int) $v === session_get_auth_version();
}

function session_set_pending_verify(int $userId): void
{
    session_start_safe();
    unset($_SESSION[SESSION_USER_KEY], $_SESSION[SESSION_AUTH_VERSION_KEY]);
    $_SESSION[SESSION_PENDING_VERIFY_KEY] = $userId;
}

function session_get_pending_verify(): ?int
{
    session_start_safe();
    $id = $_SESSION[SESSION_PENDING_VERIFY_KEY] ?? null;
    return is_int($id) && $id > 0 ? $id : null;
}

function session_clear_pending_verify(): void
{
    session_start_safe();
    unset($_SESSION[SESSION_PENDING_VERIFY_KEY]);
}

/**
 * Fully end the session: clear data, destroy server-side state, and expire the cookie.
 * Safe to call when no session exists (Guest).
 */
function session_destroy_safe(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        if (headers_sent()) {
            return;
        }
        session_start_safe();
    }

    $_SESSION = [];

    if (!headers_sent() && ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
