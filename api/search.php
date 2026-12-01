<?php
declare(strict_types=1);

/**
 * GET api/search.php?q=...
 * Public search: SQL first, embedding fallback (only when SQL finds nothing).
 * No user required; never touches credits.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/validation.php';
require_once __DIR__ . '/lib/search_service.php';

/**
 * Testable handler. Emits the envelope response (returns payload in test mode).
 *
 * @param array<string,mixed> $query parsed query-string parameters
 */
function search_handle(PDO $pdo, string $method, array $query, ?string $rateLimitKey, ?callable $transport = null, ?int $viewerId = null)
{
    if (strtoupper($method) !== 'GET') {
        if (!envelope_test_mode() && !headers_sent()) {
            header('Allow: GET');
        }
        return envelope_error(405, 'Method not allowed');
    }

    $q = validate_search_query($query['q'] ?? null);
    $lens = array_key_exists('lens', $query) ? validate_lens($query['lens']) : null;
    return envelope_success(search_run($pdo, $q, $rateLimitKey, $transport, $lens, $viewerId));
}

/** Rate-limit subject: user id when logged in, otherwise the session id. */
function search_rate_limit_key(): string
{
    require_once __DIR__ . '/lib/session.php';
    $userId = session_get_user_id();
    if ($userId !== null) {
        return 'u:' . $userId;
    }
    return 's:' . session_id();
}

// Run only when requested directly, not when included (e.g. by tests).
if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    envelope_handle(static function (): void {
        require_once __DIR__ . '/lib/db.php';
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        // Non-GET requests are rejected before any session or DB work.
        $key = strtoupper($method) === 'GET' ? search_rate_limit_key() : null;
        $viewerId = null;
        if ($key !== null && str_starts_with($key, 'u:')) {
            $viewerId = (int) substr($key, 2);
        }
        search_handle(db(), $method, $_GET, $key, null, $viewerId);
    });
}
