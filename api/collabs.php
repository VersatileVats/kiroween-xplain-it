<?php
declare(strict_types=1);

/**
 * Collabs endpoint: collaboration requests, responses and the activity history.
 *
 *   POST api/collabs.php?action=request  {id, proposal_text, request_id} -> 201 {request, balance, frozen}
 *   GET  api/collabs.php?action=list&direction=incoming|outgoing&limit=&offset=
 *   POST api/collabs.php?action=accept   {id}
 *   POST api/collabs.php?action=decline  {id}
 *   GET  api/collabs.php?action=activity&limit=&offset=
 *
 * Every action needs a session; the user id always comes from the session.
 * Logic lives in collabs_handle() so tests can include this file and call it.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/validation.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/request_helpers.php'; // shared JSON body and session helpers
require_once __DIR__ . '/lib/access_log.php';

const COLLABS_MAX_LIMIT = 50;
const COLLABS_DEFAULT_LIMIT = 20;

/**
 * Run the endpoint. Returns the envelope output (the JSON string in testable mode).
 *
 * @param array|callable|null $body decoded POST body, or a callable that returns it
 */
function collabs_handle(
    PDO $pdo,
    string $method,
    array $query,
    $body = null,
    ?callable $getUserId = null,
    ?string $contentType = null,
    ?callable $textTransport = null,
    ?callable $ttsTransport = null,
    ?callable $mailTransport = null
) {
    return envelope_handle(function () use ($pdo, $method, $query, $body, $getUserId, $contentType, $textTransport, $ttsTransport, $mailTransport) {
        $verb = strtoupper($method);
        $action = $query['action'] ?? null;
        $allowed = ['request' => 'POST', 'accept' => 'POST', 'decline' => 'POST', 'list' => 'GET', 'activity' => 'GET'];
        if (!is_string($action) || !isset($allowed[$action]) || $allowed[$action] !== $verb) {
            throw new ApiError(405, 'Method not allowed');
        }

        $userId = explainers_require_user($pdo, $getUserId);
        require_once __DIR__ . '/lib/collab_service.php';

        try {
            collab_expire_overdue($pdo, $userId);
        } catch (Throwable $e) {
            // Swallowed: the next call retries.
        }

        if ($verb === 'POST') {
            explainers_require_json($contentType);
            if ($body instanceof Closure) {
                $body = $body();
            }
            if (!is_array($body)) {
                throw new ApiError(400, 'Invalid request body');
            }
            if ($action === 'request') {
                // Created: 201, so the envelope helper's fixed 200 is bypassed.
                $requested = collab_request($pdo, $userId, $body, $mailTransport);
                $name = access_log_user($pdo, $userId);
                $view = is_array($requested['request'] ?? null) ? $requested['request'] : [];
                app_log('event', 'collab_requested', [
                    'username' => $name,
                    'title' => (string) ($view['explainer_title'] ?? $view['title'] ?? ''),
                ]);
                return envelope_emit(201, ['ok' => true, 'data' => $requested]);
            }
            $id = validation_strict_int($body['id'] ?? null, 'id');
            if ($id < 1) {
                throw new ApiError(404, 'Collab request not found');
            }
            if ($action === 'accept') {
                $accepted = collab_accept($pdo, $userId, $id, $textTransport, $ttsTransport, $mailTransport);
                $draft = is_array($accepted['draft'] ?? null) ? $accepted['draft'] : [];
                app_log('event', 'collab_accepted', [
                    'username' => access_log_user($pdo, $userId),
                    'title' => (string) ($draft['title'] ?? ''),
                    'version' => (int) ($draft['version'] ?? 0),
                ]);
                return envelope_success($accepted);
            }
            $declined = collab_decline($pdo, $userId, $id);
            app_log('event', 'collab_declined', ['username' => access_log_user($pdo, $userId), 'collab_request_id' => $id]);
            return envelope_success($declined);
        }

        [$limit, $offset] = validate_limit_offset(
            $query['limit'] ?? null,
            $query['offset'] ?? null,
            COLLABS_MAX_LIMIT,
            COLLABS_DEFAULT_LIMIT
        );
        if ($action === 'activity') {
            return envelope_success(collab_activity($pdo, $userId, $limit, $offset));
        }
        $direction = $query['direction'] ?? null;
        if (!is_string($direction) || !in_array($direction, ['incoming', 'outgoing'], true)) {
            throw new ApiError(400, 'direction must be incoming or outgoing');
        }
        return envelope_success(collab_list($pdo, $userId, $direction, $limit, $offset));
    });
}

// Run only when requested directly, not when included by tests.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    envelope_handle(static function () {
        $length = isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string) $_SERVER['CONTENT_LENGTH'])
            ? (int) $_SERVER['CONTENT_LENGTH'] : null;
        return collabs_handle(
            db(),
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $_GET,
            static fn (): array => explainers_read_body($length),
            null,
            $_SERVER['CONTENT_TYPE'] ?? null
        );
    });
}
