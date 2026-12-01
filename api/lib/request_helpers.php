<?php
declare(strict_types=1);

/**
 * Request helpers shared by the member endpoints (explainers.php, collabs.php):
 * JSON content-type check, size-limited JSON body reader, and the session user lookup.
 * Endpoints load this from api/lib/ instead of including each other.
 */

require_once __DIR__ . '/envelope.php';

const EXPLAINERS_POST_BODY_MAX_BYTES = 4096;

/** Throw ApiError(415) unless the media type is application/json. */
function explainers_require_json(?string $contentType): void
{
    $mediaType = strtolower(trim(explode(';', (string) $contentType, 2)[0]));
    if ($mediaType !== 'application/json') {
        throw new ApiError(415, 'Content-Type must be application/json');
    }
}

/** Read a size-limited JSON object body from php://input. */
function explainers_read_body(?int $contentLength): array
{
    if ($contentLength !== null && $contentLength > EXPLAINERS_POST_BODY_MAX_BYTES) {
        throw new ApiError(413, 'Request body too large');
    }
    $raw = file_get_contents('php://input', false, null, 0, EXPLAINERS_POST_BODY_MAX_BYTES + 1);
    $raw = is_string($raw) ? $raw : '';
    if (strlen($raw) > EXPLAINERS_POST_BODY_MAX_BYTES) {
        throw new ApiError(413, 'Request body too large');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiError(400, 'Invalid request body');
    }
    return $decoded;
}

/** Session user id, or throw 401. A session id without a user row counts as a guest. */
function explainers_require_user(PDO $pdo, ?callable $getUserId): int
{
    $realSession = $getUserId === null;
    if ($realSession) {
        require_once __DIR__ . '/session.php';
        $getUserId = 'session_get_user_id';
    }
    $userId = $getUserId();
    if ($userId !== null) {
        if ($realSession) {
            // Sessions opened before a password reset no longer count.
            if (!session_user_is_current($pdo, $userId)) {
                $userId = null;
            }
        } else {
            $stmt = $pdo->prepare('SELECT 1 FROM xit_users WHERE id = ?');
            $stmt->execute([$userId]);
            if ($stmt->fetchColumn() === false) {
                $userId = null;
            }
        }
    }
    if ($userId === null) {
        throw new ApiError(401, 'Sign in required');
    }
    return $userId;
}
