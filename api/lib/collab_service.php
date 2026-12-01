<?php
declare(strict_types=1);

/**
 * Collab service: request, list, decline, accept and expiry of collaboration requests.
 * Credit moves go through credit_service.php, events through activity_service.php.
 * No function here reads the session; the caller passes the user id.
 */

require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/credit_service.php';
require_once __DIR__ . '/activity_service.php';
require_once __DIR__ . '/search_service.php';
require_once __DIR__ . '/generator_service.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/email_templates.php';

const COLLAB_RESPONSE_WINDOW_SECONDS = 86400;
const COLLAB_PROPOSAL_MIN = 20;
const COLLAB_PROPOSAL_MAX = 500;
const COLLAB_REQUEST_RATE_LIMIT = 5;
const COLLAB_REQUEST_RATE_WINDOW = 3600;
const COLLAB_MSG_REQUESTER_NEEDS_CREDITS = 'You need 10 credits to request a collaboration';
const COLLAB_MSG_CREATOR_NEEDS_CREDITS =
    'You need 10 credits to accept this request. Earn more credits before the 24 hours end, or decline the request.';

/**
 * Validate and normalize a Proposal_Text: UTF-8 string, whitespace collapsed and trimmed,
 * 20 to 500 characters, no control characters, no HTML tags.
 *
 * @throws ApiError 400
 */
function collab_clean_proposal(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new ApiError(400, 'proposal_text must be text');
    }
    $collapsed = preg_replace('/\s+/u', ' ', $value);
    if (!is_string($collapsed)) {
        throw new ApiError(400, 'proposal_text must be valid text');
    }
    $text = trim($collapsed);
    $len = mb_strlen($text, 'UTF-8');
    if ($len < COLLAB_PROPOSAL_MIN || $len > COLLAB_PROPOSAL_MAX) {
        throw new ApiError(400, 'proposal_text must be between ' . COLLAB_PROPOSAL_MIN . ' and ' . COLLAB_PROPOSAL_MAX . ' characters');
    }
    if (preg_match('/\p{Cc}/u', $text) === 1) {
        throw new ApiError(400, 'proposal_text contains invalid characters');
    }
    if (preg_match('/<\s*\/?\s*[a-zA-Z!?]/', $text) === 1) {
        throw new ApiError(400, 'proposal_text must not contain HTML');
    }
    return $text;
}

/** @internal True when the exception is a MySQL duplicate-key violation (1062 / SQLSTATE 23000). */
function collab_is_duplicate_key(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    return ($e->errorInfo[1] ?? null) === 1062 || (string) $e->getCode() === '23000';
}

/** @internal Wallet balance and frozen balance for the response (plain read). */
function collab_wallet(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare('SELECT balance, frozen_balance FROM xit_wallets WHERE user_id = ?');
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    return [
        'balance' => is_array($row) ? (int) $row['balance'] : 0,
        'frozen' => is_array($row) ? (int) $row['frozen_balance'] : 0,
    ];
}

/**
 * @internal One request as returned to the Requester (no email, no foreign user ids).
 *
 * @return array<string,mixed>|null
 */
function collab_request_view(PDO $pdo, int $requestId, int $requesterId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT r.id, r.explainer_id, e.title AS explainer_title, e.slug AS explainer_slug, r.status,
                r.proposal_text, r.frozen_credits, r.created_at, r.expires_at, r.resulting_version_number,
                GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), r.expires_at)) AS seconds_left,
                u.username AS counterpart_username
         FROM xit_collab_requests r
         JOIN xit_explainers e ON e.id = r.explainer_id
         JOIN xit_users u ON u.id = r.creator_user_id
         WHERE r.id = ? AND r.requester_user_id = ?'
    );
    $stmt->execute([$requestId, $requesterId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($row)) {
        return null;
    }
    return [
        'id' => (int) $row['id'],
        'explainer_id' => (int) $row['explainer_id'],
        'explainer_title' => (string) $row['explainer_title'],
        'explainer_slug' => (string) $row['explainer_slug'],
        'status' => (string) $row['status'],
        'proposal_text' => (string) $row['proposal_text'],
        'frozen_credits' => (int) $row['frozen_credits'],
        'created_at' => (string) $row['created_at'],
        'expires_at' => (string) $row['expires_at'],
        'seconds_left' => (int) $row['seconds_left'],
        'resulting_version_number' => $row['resulting_version_number'] === null ? null : (int) $row['resulting_version_number'],
        'username' => (string) $row['counterpart_username'],
    ];
}

/**
 * Replay by the freeze key: find the request the earlier call created. The freeze ledger row is
 * written in the same transaction as the request, so the request created closest to that row
 * (same requester, within a few seconds) is the one.
 *
 * @return array<string,mixed>|null
 */
function collab_replay(PDO $pdo, int $userId, string $key, int $explainerId): ?array
{
    $entry = credit_find_by_key($pdo, $userId, $key);
    if ($entry === null) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT r.id
         FROM xit_collab_requests r
         JOIN xit_credit_ledger l ON l.user_id = r.requester_user_id AND l.id = ?
         WHERE r.requester_user_id = ?
           AND ABS(TIMESTAMPDIFF(SECOND, r.created_at, l.created_at)) <= 5
         ORDER BY (r.explainer_id = ?) DESC, ABS(TIMESTAMPDIFF(SECOND, r.created_at, l.created_at)) ASC, r.id DESC
         LIMIT 1'
    );
    $stmt->execute([$entry->id, $userId, $explainerId]);
    $requestId = $stmt->fetchColumn();
    $stmt->closeCursor();
    if ($requestId === false) {
        return null;
    }
    $view = collab_request_view($pdo, (int) $requestId, $userId);
    if ($view === null) {
        return null;
    }
    return ['request' => $view] + collab_wallet($pdo, $userId) + ['replayed' => true];
}

/**
 * Submit a collab request: freeze 10 credits, store the request, record events, email the Creator.
 *
 * @param array<string,mixed> $body {id, proposal_text, request_id}
 * @param callable(string,string,string,string):bool|null $mailTransport test override for mail_send()
 * @return array{request:array<string,mixed>,balance:int,frozen:int,replayed?:bool}
 * @throws ApiError 400, 403, 404, 409, 429
 */
function collab_request(PDO $pdo, int $userId, array $body, ?callable $mailTransport = null): array
{
    // 1. Validate input.
    $idRaw = $body['id'] ?? null;
    if (!is_int($idRaw) && !(is_string($idRaw) && preg_match('/\A[1-9][0-9]{0,9}\z/', $idRaw) === 1)) {
        throw new ApiError(400, 'id must be a positive integer');
    }
    $explainerId = (int) $idRaw;
    if ($explainerId < 1) {
        throw new ApiError(400, 'id must be a positive integer');
    }
    $proposal = collab_clean_proposal($body['proposal_text'] ?? null);
    $requestId = $body['request_id'] ?? null;
    if (!is_string($requestId) || preg_match(GENERATION_REQUEST_ID_PATTERN, $requestId) !== 1) {
        throw new ApiError(400, 'request_id is invalid');
    }

    // 2. Rate limit: 5 per rolling 60 minutes.
    if (!rate_limit_take($pdo, 'collab_req:u:' . $userId, COLLAB_REQUEST_RATE_LIMIT, COLLAB_REQUEST_RATE_WINDOW)) {
        throw new ApiError(429, 'Too many collab requests. Try again later.');
    }

    // 3. Published explainer, not the Creator's own.
    $stmt = $pdo->prepare('SELECT id, title, status, creator_user_id FROM xit_explainers WHERE id = ?');
    $stmt->execute([$explainerId]);
    $explainer = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($explainer) || (string) $explainer['status'] !== 'published') {
        throw new ApiError(404, 'Explainer not found');
    }
    if ($explainer['creator_user_id'] === null || (int) $explainer['creator_user_id'] === $userId) {
        throw new ApiError(403, 'You cannot request a collaboration on this explainer');
    }
    $creatorId = (int) $explainer['creator_user_id'];
    $title = (string) $explainer['title'];

    // 4. Replay by the freeze key: same request, no second freeze, no second email.
    $key = 'collab_freeze:' . $requestId;
    $replay = collab_replay($pdo, $userId, $key, $explainerId);
    if ($replay !== null) {
        return $replay;
    }

    // 5. Duplicate pending request.
    $dup = $pdo->prepare(
        'SELECT 1 FROM xit_collab_requests WHERE explainer_id = ? AND requester_user_id = ? AND status = \'pending\' LIMIT 1'
    );
    $dup->execute([$explainerId, $userId]);
    $hasPending = $dup->fetchColumn() !== false;
    $dup->closeCursor();
    if ($hasPending) {
        throw new ApiError(409, 'You already have a pending collab request on this explainer');
    }

    // 6. Balance pre-check.
    if (generator_balance($pdo, $userId) < COLLAB_FREEZE_CREDITS) {
        throw new ApiError(409, COLLAB_MSG_REQUESTER_NEEDS_CREDITS);
    }

    // 7. One transaction.
    $newId = 0;
    try {
        $pdo->beginTransaction();

        $lock = $pdo->prepare('SELECT status FROM xit_explainers WHERE id = ? FOR UPDATE');
        $lock->execute([$explainerId]);
        $lockedStatus = $lock->fetchColumn();
        $lock->closeCursor();
        if ($lockedStatus === false || (string) $lockedStatus !== 'published') {
            throw new ApiError(404, 'Explainer not found');
        }

        $dup->execute([$explainerId, $userId]);
        $hasPending = $dup->fetchColumn() !== false;
        $dup->closeCursor();
        if ($hasPending) {
            throw new ApiError(409, 'You already have a pending collab request on this explainer');
        }

        credit_freeze($pdo, $userId, COLLAB_FREEZE_CREDITS, $key);

        $ins = $pdo->prepare(
            'INSERT INTO xit_collab_requests
                (explainer_id, requester_user_id, creator_user_id, proposal_text, frozen_credits, status, expires_at)
             VALUES (?, ?, ?, ?, ?, \'pending\', DATE_ADD(NOW(), INTERVAL ' . COLLAB_RESPONSE_WINDOW_SECONDS . ' SECOND))'
        );
        $ins->execute([$explainerId, $userId, $creatorId, $proposal, COLLAB_FREEZE_CREDITS]);
        $newId = (int) $pdo->lastInsertId();

        activity_record($pdo, $userId, 'collab_requested', $explainerId, $title, $newId, $creatorId, null);
        activity_record($pdo, $userId, 'credits_frozen', $explainerId, $title, $newId, $creatorId, COLLAB_FREEZE_CREDITS);
        activity_record($pdo, $creatorId, 'collab_received', $explainerId, $title, $newId, $userId, null);

        $pdo->commit();
    } catch (InsufficientCreditsError $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new ApiError(409, COLLAB_MSG_REQUESTER_NEEDS_CREDITS);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (collab_is_duplicate_key($e)) {
            // A concurrent call with the same request_id may have won: return its result.
            $replay = collab_replay($pdo, $userId, $key, $explainerId);
            if ($replay !== null) {
                return $replay;
            }
            throw new ApiError(409, 'You already have a pending collab request on this explainer');
        }
        if ($e instanceof ApiError) {
            throw $e;
        }
        app_log('collab', 'request_failed', ['error' => get_class($e)]);
        throw new ApiError(503, 'Could not send the collab request. No credits were frozen.');
    }

    // 8. Email the Creator after commit. A mail failure never fails the request.
    collab_notify_creator($pdo, $newId, $mailTransport);

    $view = collab_request_view($pdo, $newId, $userId);
    if ($view === null) {
        throw new ApiError(503, 'Could not load the collab request');
    }
    return ['request' => $view] + collab_wallet($pdo, $userId);
}

/**
 * @internal Send the new-request email to the Creator. Reads the address from the database
 * only for sending. Logs failures without the recipient address or the Proposal_Text.
 */
function collab_notify_creator(PDO $pdo, int $collabRequestId, ?callable $mailTransport): void
{
    try {
        $stmt = $pdo->prepare(
            'SELECT r.id, r.proposal_text, r.expires_at, e.title,
                    c.email AS creator_email, c.username AS creator_username, q.username AS requester_username
             FROM xit_collab_requests r
             JOIN xit_explainers e ON e.id = r.explainer_id
             JOIN xit_users c ON c.id = r.creator_user_id
             JOIN xit_users q ON q.id = r.requester_user_id
             WHERE r.id = ?'
        );
        $stmt->execute([$collabRequestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return;
        }

        $base = config_app_base_url();
        if ($base === null) {
            app_log('collab', 'app_base_url_missing', ['collab_request_id' => $collabRequestId, 'level' => 'warning']);
        }
        $url = $base === null ? null : $base . '/?collab=' . $collabRequestId;

        $msg = email_collab_request_message(
            (string) $row['creator_username'],
            (string) $row['requester_username'],
            (string) $row['title'],
            mb_substr((string) $row['proposal_text'], 0, 200, 'UTF-8'),
            (string) $row['expires_at'] . ' UTC',
            $url
        );
        $sent = mail_send((string) $row['creator_email'], $msg['subject'], $msg['html'], $msg['text'], 'collab_request', $mailTransport);
        if (!$sent) {
            app_log('collab', 'mail_failed', ['collab_request_id' => $collabRequestId, 'level' => 'warning']);
        }
    } catch (Throwable $e) {
        app_log('collab', 'mail_failed', ['collab_request_id' => $collabRequestId, 'level' => 'warning', 'error' => get_class($e)]);
    }
}

/**
 * @internal Map one joined request row to the list item shape (no email, no foreign user ids).
 *
 * @param array<string,mixed> $row
 * @return array<string,mixed>
 */
function collab_item_from_row(array $row, bool $incoming, int $creatorBalance): array
{
    $status = (string) $row['status'];
    return [
        'id' => (int) $row['id'],
        'explainer_id' => (int) $row['explainer_id'],
        'explainer_title' => (string) $row['explainer_title'],
        'explainer_slug' => (string) $row['explainer_slug'],
        'status' => $status,
        'proposal_text' => (string) $row['proposal_text'],
        'frozen_credits' => (int) $row['frozen_credits'],
        'created_at' => (string) $row['created_at'],
        'expires_at' => (string) $row['expires_at'],
        'seconds_left' => max(0, (int) $row['seconds_left']),
        'resulting_version_number' => $row['resulting_version_number'] === null ? null : (int) $row['resulting_version_number'],
        'username' => (string) $row['counterpart_username'],
        'can_afford' => ($incoming && $status === 'pending') ? $creatorBalance >= COLLAB_CREATOR_SHARE : null,
        'draft_explainer_id' => ($status === 'accepted' && $row['has_draft'] !== null && (int) $row['has_draft'] > 0)
            ? (int) $row['explainer_id'] : null,
    ];
}

/** @internal Select list shared by collab_list() and the decline response. */
function collab_item_select(string $counterpartJoinColumn): string
{
    return 'SELECT r.id, r.explainer_id, e.title AS explainer_title, e.slug AS explainer_slug, r.status,
                   r.proposal_text, r.frozen_credits, r.created_at, r.expires_at, r.resulting_version_number,
                   GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), r.expires_at)) AS seconds_left,
                   u.username AS counterpart_username,
                   (SELECT COUNT(*) FROM xit_explainer_versions v
                     WHERE v.collab_request_id = r.id AND v.status = \'draft\') AS has_draft
            FROM xit_collab_requests r
            JOIN xit_explainers e ON e.id = r.explainer_id
            JOIN xit_users u ON u.id = r.' . $counterpartJoinColumn;
}

/**
 * The session user's incoming (Creator) or outgoing (Requester) requests, newest first.
 *
 * @return array{items:list<array<string,mixed>>, total:int, limit:int, offset:int, pending_incoming:int}
 * @throws ApiError 400 for an invalid direction
 */
function collab_list(PDO $pdo, int $userId, string $direction, int $limit, int $offset): array
{
    if ($direction !== 'incoming' && $direction !== 'outgoing') {
        throw new ApiError(400, 'direction must be incoming or outgoing');
    }
    $incoming = $direction === 'incoming';
    $limit = max(1, $limit);
    $offset = max(0, $offset);
    $ownColumn = $incoming ? 'creator_user_id' : 'requester_user_id';
    $otherColumn = $incoming ? 'requester_user_id' : 'creator_user_id';

    try {
        $count = $pdo->prepare('SELECT COUNT(*) FROM xit_collab_requests WHERE ' . $ownColumn . ' = ?');
        $count->execute([$userId]);
        $total = (int) $count->fetchColumn();
        $count->closeCursor();

        $pendingStmt = $pdo->prepare(
            'SELECT COUNT(*) FROM xit_collab_requests WHERE creator_user_id = ? AND status = \'pending\''
        );
        $pendingStmt->execute([$userId]);
        $pendingIncoming = (int) $pendingStmt->fetchColumn();
        $pendingStmt->closeCursor();

        $stmt = $pdo->prepare(
            collab_item_select($otherColumn)
            . ' WHERE r.' . $ownColumn . ' = ? ORDER BY r.created_at DESC, r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        $balance = $incoming ? generator_balance($pdo, $userId) : 0;
    } catch (Throwable $e) {
        app_log('collab', 'list_failed', ['error' => get_class($e)]);
        throw new ApiError(503, 'Could not load collab requests');
    }

    $items = [];
    foreach ($rows as $row) {
        $items[] = collab_item_from_row($row, $incoming, $balance);
    }
    return [
        'items' => $items,
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'pending_incoming' => $pendingIncoming,
    ];
}

/**
 * The session user's own Activity_Events, newest first.
 *
 * @return array{items:list<array<string,mixed>>, total:int, limit:int, offset:int}
 */
function collab_activity(PDO $pdo, int $userId, int $limit, int $offset): array
{
    try {
        return activity_list($pdo, $userId, $limit, $offset);
    } catch (Throwable $e) {
        app_log('collab', 'activity_failed', ['error' => get_class($e)]);
        throw new ApiError(503, 'Could not load activity');
    }
}

/**
 * @internal Expire one overdue pending request in its own transaction: set `expired`, release the
 * Requester's frozen credits (key collab_refund:<id>) and record events. Scoped to one request id,
 * so decline/accept can reuse it and collab_expire_overdue() can loop over it.
 * Returns true when this call expired the request, false when it was no longer pending/overdue.
 * The expiry email is not sent here; the caller sends it after commit.
 *
 * @throws Throwable on database failure (transaction rolled back)
 */
function collab_expire_one(PDO $pdo, int $requestId): bool
{
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'SELECT r.id, r.explainer_id, r.requester_user_id, r.creator_user_id, r.frozen_credits, r.status,
                    (r.expires_at <= NOW()) AS overdue, e.title
             FROM xit_collab_requests r
             JOIN xit_explainers e ON e.id = r.explainer_id
             WHERE r.id = ? FOR UPDATE'
        );
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row) || (string) $row['status'] !== 'pending' || (int) $row['overdue'] !== 1) {
            $pdo->rollBack();
            return false;
        }
        $requesterId = (int) $row['requester_user_id'];
        $creatorId = (int) $row['creator_user_id'];
        $explainerId = (int) $row['explainer_id'];
        $title = (string) $row['title'];
        $amount = (int) $row['frozen_credits'];

        $upd = $pdo->prepare(
            'UPDATE xit_collab_requests SET status = \'expired\', responded_at = NOW() WHERE id = ? AND status = \'pending\''
        );
        $upd->execute([$requestId]);

        credit_release_frozen($pdo, $requesterId, $amount, 'collab_refund:' . $requestId);

        activity_record($pdo, $creatorId, 'collab_expired', $explainerId, $title, $requestId, $requesterId, null);
        activity_record($pdo, $requesterId, 'collab_expired', $explainerId, $title, $requestId, $creatorId, null);
        activity_record($pdo, $requesterId, 'credits_refunded', $explainerId, $title, $requestId, $creatorId, $amount);

        $pdo->commit();
        return true;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Decline a pending request as its Creator and refund the Requester's frozen credits.
 *
 * @return array{request:array<string,mixed>,balance:int,frozen:int}
 * @throws ApiError 404 (missing or not yours), 409 (not pending, with the current status), 503
 */
function collab_decline(PDO $pdo, int $userId, int $requestId): array
{
    $notFound = new ApiError(404, 'Collab request not found');

    $find = $pdo->prepare(
        'SELECT status, (expires_at <= NOW()) AS overdue FROM xit_collab_requests WHERE id = ? AND creator_user_id = ?'
    );
    $find->execute([$requestId, $userId]);
    $row = $find->fetch(PDO::FETCH_ASSOC);
    $find->closeCursor();
    if (!is_array($row)) {
        throw $notFound;
    }
    $status = (string) $row['status'];
    if ($status !== 'pending') {
        throw new ApiError(409, 'This request is already ' . $status);
    }
    if ((int) $row['overdue'] === 1) {
        return collab_decline_expired($pdo, $requestId);
    }

    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare(
            'SELECT r.explainer_id, r.requester_user_id, r.frozen_credits, r.status,
                    (r.expires_at <= NOW()) AS overdue, e.title
             FROM xit_collab_requests r
             JOIN xit_explainers e ON e.id = r.explainer_id
             WHERE r.id = ? AND r.creator_user_id = ? FOR UPDATE'
        );
        $lock->execute([$requestId, $userId]);
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        $lock->closeCursor();
        if (!is_array($locked)) {
            throw $notFound;
        }
        if ((string) $locked['status'] !== 'pending') {
            throw new ApiError(409, 'This request is already ' . (string) $locked['status']);
        }
        if ((int) $locked['overdue'] === 1) {
            $pdo->rollBack();
            return collab_decline_expired($pdo, $requestId);
        }

        $requesterId = (int) $locked['requester_user_id'];
        $explainerId = (int) $locked['explainer_id'];
        $title = (string) $locked['title'];
        $amount = (int) $locked['frozen_credits'];

        $upd = $pdo->prepare(
            'UPDATE xit_collab_requests SET status = \'declined\', responded_at = NOW() WHERE id = ? AND status = \'pending\''
        );
        $upd->execute([$requestId]);

        credit_release_frozen($pdo, $requesterId, $amount, 'collab_refund:' . $requestId);

        activity_record($pdo, $userId, 'collab_declined', $explainerId, $title, $requestId, $requesterId, null);
        activity_record($pdo, $requesterId, 'collab_declined', $explainerId, $title, $requestId, $userId, null);
        activity_record($pdo, $requesterId, 'credits_refunded', $explainerId, $title, $requestId, $userId, $amount);

        $pdo->commit();
    } catch (ApiError $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('collab', 'decline_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(503, 'Could not decline the request. Nothing was changed.');
    }

    try {
        $stmt = $pdo->prepare(collab_item_select('requester_user_id') . ' WHERE r.id = ? AND r.creator_user_id = ?');
        $stmt->execute([$requestId, $userId]);
        $view = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $wallet = collab_wallet($pdo, $userId);
    } catch (Throwable $e) {
        app_log('collab', 'decline_view_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(503, 'The request was declined, but it could not be loaded. Reload the list.');
    }
    if (!is_array($view)) {
        throw new ApiError(503, 'The request was declined, but it could not be loaded. Reload the list.');
    }
    return ['request' => collab_item_from_row($view, true, $wallet['balance'])] + $wallet;
}

/** @internal Run scoped expiry for an overdue request, then answer 409 expired. Always throws. */
function collab_decline_expired(PDO $pdo, int $requestId): never
{
    try {
        collab_expire_one($pdo, $requestId);
    } catch (Throwable $e) {
        app_log('collab', 'expire_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(503, 'Could not update the request. Nothing was changed.');
    }
    throw new ApiError(409, 'This request is already expired');
}

/**
 * @internal Email the Requester that a request expired. Runs after commit; failures are logged
 * without the recipient address or the Proposal_Text and never propagate.
 */
function collab_notify_requester_expired(PDO $pdo, int $requestId, ?callable $mailTransport): void
{
    try {
        $stmt = $pdo->prepare(
            'SELECT r.expires_at, e.title, q.email AS requester_email, q.username AS requester_username
             FROM xit_collab_requests r
             JOIN xit_explainers e ON e.id = r.explainer_id
             JOIN xit_users q ON q.id = r.requester_user_id
             WHERE r.id = ?'
        );
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return;
        }
        $msg = email_collab_expired_message(
            (string) $row['requester_username'],
            (string) $row['title'],
            (string) $row['expires_at'] . ' UTC'
        );
        $sent = mail_send((string) $row['requester_email'], $msg['subject'], $msg['html'], $msg['text'], 'collab_expired', $mailTransport);
        if (!$sent) {
            app_log('collab', 'mail_failed', ['collab_request_id' => $requestId, 'level' => 'warning']);
        }
    } catch (Throwable $e) {
        app_log('collab', 'mail_failed', ['collab_request_id' => $requestId, 'level' => 'warning', 'error' => get_class($e)]);
    }
}

/**
 * Expire overdue pending requests (oldest first, at most $batchSize per call). Each request runs in
 * its own transaction through collab_expire_one(); a failure on one row is logged and the loop
 * continues. Accepted rows are never selected. When $userId is given, only requests where that user
 * is the Creator or the Requester are considered. Reads no session.
 *
 * @return int number of requests this call expired
 */
function collab_expire_overdue(PDO $pdo, ?int $userId = null, int $batchSize = 50, ?callable $mailTransport = null): int
{
    $batchSize = max(1, min($batchSize, 500));
    try {
        $sql = 'SELECT id FROM xit_collab_requests WHERE status = \'pending\' AND expires_at <= NOW()';
        $params = [];
        if ($userId !== null) {
            $sql .= ' AND (creator_user_id = ? OR requester_user_id = ?)';
            $params = [$userId, $userId];
        }
        $sql .= ' ORDER BY expires_at ASC, id ASC LIMIT ' . $batchSize;
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
    } catch (Throwable $e) {
        app_log('collab', 'expire_select_failed', ['error' => get_class($e)]);
        return 0;
    }

    $expired = 0;
    foreach ($ids as $id) {
        $requestId = (int) $id;
        try {
            if (!collab_expire_one($pdo, $requestId)) {
                continue;
            }
        } catch (Throwable $e) {
            app_log('collab', 'expire_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
            continue;
        }
        $expired++;
        app_log('event', 'collab_expired', ['collab_request_id' => $requestId]);
        collab_notify_requester_expired($pdo, $requestId, $mailTransport);
    }
    return $expired;
}

if (!class_exists('CollabNeedsCreditsError')) {
    /** HTTP 409 with the stable code `creator_needs_credits` (Requirement 8.4). */
    class CollabNeedsCreditsError extends ApiError
    {
        public const ERROR_CODE = 'creator_needs_credits';

        public function __construct()
        {
            parent::__construct(409, COLLAB_MSG_CREATOR_NEEDS_CREDITS);
        }

        public function getErrorCode(): string
        {
            return self::ERROR_CODE;
        }
    }
}

const COLLAB_MSG_ACCEPT_UNAVAILABLE = 'Could not build the new version right now. Nothing was charged and the request is still pending.';
const COLLAB_MSG_ACCEPT_INVALID = 'Could not build a valid new version. Nothing was charged and the request is still pending.';
const COLLAB_MSG_ACCEPT_FAILED = 'Could not accept the request. Nothing was changed.';

/**
 * @internal Build the accept response for a Creator: the Collab_Draft (Draft object shape), the
 * request item and the Creator's balance. Plain reads, no locks.
 *
 * @return array{draft:array<string,mixed>,request:array<string,mixed>,balance:int}
 * @throws ApiError 503 when the rows cannot be loaded
 */
function collab_accept_result(PDO $pdo, int $userId, int $requestId, int $explainerId): array
{
    try {
        $draft = generator_load_owned($pdo, $userId, $explainerId);
        $stmt = $pdo->prepare(collab_item_select('requester_user_id') . ' WHERE r.id = ? AND r.creator_user_id = ?');
        $stmt->execute([$requestId, $userId]);
        $view = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        $wallet = collab_wallet($pdo, $userId);
    } catch (Throwable $e) {
        app_log('collab', 'accept_view_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(503, 'The request was accepted, but it could not be loaded. Reload My Space.');
    }
    if ($draft === null || !is_array($view)) {
        throw new ApiError(503, 'The request was accepted, but it could not be loaded. Reload My Space.');
    }
    return [
        'draft' => $draft,
        'request' => collab_item_from_row($view, true, $wallet['balance']),
        'balance' => $wallet['balance'],
    ];
}

/**
 * @internal Best-effort narration for the new version. Returns the stored relative path or null.
 * Never throws; the Creator can use the free `narrate` action later.
 */
function collab_make_narration(string $script, float $startedAt, ?callable $ttsTransport): ?string
{
    if (!config_narration_enabled()) {
        app_log('narration', 'skipped', ['reason' => 'disabled']);
        return null;
    }
    $remaining = (int) floor(GENERATION_TIME_BUDGET_SECONDS - (microtime(true) - $startedAt));
    if ($remaining < GENERATION_NARRATION_MIN_SECONDS) {
        app_log('narration', 'skipped', ['reason' => 'time_budget', 'remaining_s' => $remaining]);
        return null;
    }
    try {
        $tts = gemini_synthesize_speech($script, min($remaining, GEMINI_GENERATE_TIMEOUT_SECONDS), $ttsTransport);
        if ($tts['ok'] && is_string($tts['pcm'])) {
            $wav = media_pcm_to_wav($tts['pcm'], generator_pcm_rate((string) $tts['mime']));
            return media_store_narration($wav);
        }
    } catch (Throwable $e) {
        app_log('narration', 'failed', ['error' => get_class($e), 'message' => $e->getMessage()]);
    }
    return null;
}

/**
 * Accept a pending request as its Creator: 50:50 settlement and a v(N+1) Collab_Draft.
 * Replaying an already accepted request returns the existing draft and charges nothing.
 * The Gemini text and TTS calls run before any transaction; no image call is made.
 *
 * @return array{draft:array<string,mixed>,request:array<string,mixed>,balance:int}
 * @throws ApiError 404 (missing or not yours), 409 (not pending, expired, another accepted,
 *         or CollabNeedsCreditsError), 429, 502, 503
 */
function collab_accept(
    PDO $pdo,
    int $userId,
    int $requestId,
    ?callable $textTransport = null,
    ?callable $ttsTransport = null,
    ?callable $mailTransport = null,
    ?callable $paragraphFormatter = null
): array {
    $startedAt = microtime(true);
    $notFound = new ApiError(404, 'Collab request not found');

    // 1. Pre-checks, all plain reads.
    $find = $pdo->prepare(
        'SELECT r.explainer_id, r.requester_user_id, r.proposal_text, r.frozen_credits, r.status,
                (r.expires_at <= NOW()) AS overdue, e.title
         FROM xit_collab_requests r
         JOIN xit_explainers e ON e.id = r.explainer_id
         WHERE r.id = ? AND r.creator_user_id = ?'
    );
    $find->execute([$requestId, $userId]);
    $row = $find->fetch(PDO::FETCH_ASSOC);
    $find->closeCursor();
    if (!is_array($row)) {
        throw $notFound;
    }
    $explainerId = (int) $row['explainer_id'];
    $requesterId = (int) $row['requester_user_id'];
    $title = (string) $row['title'];
    $frozen = (int) $row['frozen_credits'];

    $status = (string) $row['status'];
    if ($status === 'accepted') {
        return collab_accept_result($pdo, $userId, $requestId, $explainerId);
    }
    if ($status !== 'pending') {
        throw new ApiError(409, 'This request is already ' . $status);
    }
    if ((int) $row['overdue'] === 1) {
        collab_decline_expired($pdo, $requestId);
    }
    if (generator_balance($pdo, $userId) < COLLAB_CREATOR_SHARE) {
        throw new CollabNeedsCreditsError();
    }
    $other = $pdo->prepare(
        'SELECT 1 FROM xit_collab_requests WHERE explainer_id = ? AND status = \'accepted\' AND id <> ? LIMIT 1'
    );
    $other->execute([$explainerId, $requestId]);
    $hasOther = $other->fetchColumn() !== false;
    $other->closeCursor();
    if ($hasOther) {
        throw new ApiError(409, 'Another collaboration on this explainer was already accepted');
    }

    // 2. Latest published version is the base for the upgrade.
    $baseStmt = $pdo->prepare(
        'SELECT lens, summary, body, video_script FROM xit_explainer_versions
         WHERE explainer_id = ? AND status = \'published\' ORDER BY version_number DESC LIMIT 1'
    );
    $baseStmt->execute([$explainerId]);
    $base = $baseStmt->fetch(PDO::FETCH_ASSOC);
    $baseStmt->closeCursor();
    if (!is_array($base)) {
        throw new ApiError(409, 'This explainer has no published version to upgrade');
    }
    $lens = (string) $base['lens'];

    // 3. Rate limit shared with generation, then Gemini text before any transaction.
    if (!rate_limit_take($pdo, 'gen:u:' . $userId, GENERATION_RATE_LIMIT, GENERATION_RATE_WINDOW)) {
        throw new ApiError(429, 'Too many requests. Try again in a minute.');
    }
    $gen = gemini_generate_collab_version(
        $title,
        $lens,
        (string) $base['summary'],
        (string) $base['body'],
        (string) ($base['video_script'] ?? ''),
        (string) $row['proposal_text'],
        $textTransport
    );
    if (!$gen['ok']) {
        if ($gen['status'] === 'invalid_response') {
            throw new ApiError(502, COLLAB_MSG_ACCEPT_INVALID);
        }
        throw new ApiError(503, generator_ai_failure_message((string) $gen['status'], COLLAB_MSG_ACCEPT_UNAVAILABLE,
            'Nothing was charged and the request is still pending.', $gen['reason'] ?? null));
    }
    try {
        // Title and tags are validated but discarded: the explainer keeps its own.
        // Scenes are validated in generated mode, which discards any image_url.
        $clean = generator_validate_output($gen['data']);
        $scenesJson = json_encode($clean['scenes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        app_log('collab', 'accept_invalid_output', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(502, COLLAB_MSG_ACCEPT_INVALID);
    }

    // Paragraph formatting of body and summary; never throws, falls back to the validated text.
    require_once __DIR__ . '/paragraph_helper.php';
    $clean = paragraph_helper_apply($clean, $paragraphFormatter);

    // 4. Optional narration; failure never fails the accept.
    $narrationPath = collab_make_narration($clean['video_script'], $startedAt, $ttsTransport);

    // 5. One settlement transaction.
    $replay = false;
    try {
        $pdo->beginTransaction();

        $lock = $pdo->prepare('SELECT status, (expires_at <= NOW()) AS overdue FROM xit_collab_requests WHERE id = ? AND creator_user_id = ? FOR UPDATE');
        $lock->execute([$requestId, $userId]);
        $locked = $lock->fetch(PDO::FETCH_ASSOC);
        $lock->closeCursor();
        if (!is_array($locked)) {
            throw $notFound;
        }

        $lockedStatus = (string) $locked['status'];
        if ($lockedStatus === 'accepted') {
            // A concurrent accept won: settle nothing, answer with its draft.
            $replay = true;
            $pdo->rollBack();
        } elseif ($lockedStatus !== 'pending') {
            throw new ApiError(409, 'This request is already ' . $lockedStatus);
        } elseif ((int) $locked['overdue'] === 1) {
            // Expire in its own transaction after this one rolls back (below).
            throw new ApiError(409, 'This request is already expired');
        }

        if (!$replay) {
            // Wallets in ascending user id order.
            $walletLock = $pdo->prepare('SELECT user_id FROM xit_wallets WHERE user_id IN (?, ?) ORDER BY user_id ASC FOR UPDATE');
            $walletLock->execute([$userId, $requesterId]);
            $walletLock->closeCursor();

            $otherLocked = $pdo->prepare(
                'SELECT 1 FROM xit_collab_requests WHERE explainer_id = ? AND status = \'accepted\' AND id <> ? LIMIT 1'
            );
            $otherLocked->execute([$explainerId, $requestId]);
            $hasOtherLocked = $otherLocked->fetchColumn() !== false;
            $otherLocked->closeCursor();
            if ($hasOtherLocked) {
                throw new ApiError(409, 'Another collaboration on this explainer was already accepted');
            }

            credit_settle_frozen($pdo, $requesterId, $frozen);
            credit_apply($pdo, $userId, -COLLAB_CREATOR_SHARE, 'collab_share', 'collab_request', $requestId, 'collab_share:' . $requestId);

            $maxStmt = $pdo->prepare('SELECT MAX(version_number) FROM xit_explainer_versions WHERE explainer_id = ?');
            $maxStmt->execute([$explainerId]);
            $newVersion = (int) $maxStmt->fetchColumn() + 1;
            $maxStmt->closeCursor();

            $pdo->prepare(
                'INSERT INTO xit_explainer_versions
                    (explainer_id, version_number, lens, summary, body, video_script, scenes_json, narration_path,
                     media_path, status, collab_request_id, collaborator_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, \'draft\', ?, ?)'
            )->execute([
                $explainerId,
                $newVersion,
                $lens,
                $clean['summary'],
                $clean['body'],
                $clean['video_script'],
                $scenesJson,
                $narrationPath,
                $requestId,
                $requesterId,
            ]);

            $upd = $pdo->prepare(
                'UPDATE xit_collab_requests
                 SET status = \'accepted\', responded_at = NOW(), resulting_version_number = ?
                 WHERE id = ? AND status = \'pending\''
            );
            $upd->execute([$newVersion, $requestId]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('Collab request was not pending');
            }

            activity_record($pdo, $userId, 'collab_accepted', $explainerId, $title, $requestId, $requesterId, null);
            activity_record($pdo, $userId, 'credits_settled', $explainerId, $title, $requestId, $requesterId, COLLAB_CREATOR_SHARE);
            activity_record($pdo, $requesterId, 'collab_accepted', $explainerId, $title, $requestId, $userId, null);
            activity_record($pdo, $requesterId, 'credits_settled', $explainerId, $title, $requestId, $userId, $frozen);

            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($narrationPath !== null) {
            try {
                media_delete($narrationPath);
            } catch (Throwable $cleanup) {
                app_log('collab', 'narration_cleanup_failed', ['error' => get_class($cleanup)]);
            }
        }
        if ($e instanceof InsufficientCreditsError) {
            throw new CollabNeedsCreditsError();
        }
        if ($e instanceof ApiError) {
            if ($e->getMessage() === 'This request is already expired') {
                collab_decline_expired($pdo, $requestId);
            }
            throw $e;
        }
        if (collab_is_duplicate_key($e)) {
            throw new ApiError(409, 'Another collaboration on this explainer was already accepted');
        }
        app_log('collab', 'accept_failed', ['collab_request_id' => $requestId, 'error' => get_class($e)]);
        throw new ApiError(503, COLLAB_MSG_ACCEPT_FAILED);
    }

    if ($replay && $narrationPath !== null) {
        try {
            media_delete($narrationPath);
        } catch (Throwable $cleanup) {
            app_log('collab', 'narration_cleanup_failed', ['error' => get_class($cleanup)]);
        }
    }

    if (!$replay) {
        collab_notify_requester_accepted($pdo, $requestId, $mailTransport);
    }

    return collab_accept_result($pdo, $userId, $requestId, $explainerId);
}

/**
 * @internal Email the Requester that the Creator accepted. Runs after commit; failures are logged
 * without the recipient address or the Proposal_Text and never propagate.
 */
function collab_notify_requester_accepted(PDO $pdo, int $requestId, ?callable $mailTransport): void
{
    try {
        $stmt = $pdo->prepare(
            'SELECT e.title, q.email AS requester_email, q.username AS requester_username, c.username AS creator_username
             FROM xit_collab_requests r
             JOIN xit_explainers e ON e.id = r.explainer_id
             JOIN xit_users q ON q.id = r.requester_user_id
             JOIN xit_users c ON c.id = r.creator_user_id
             WHERE r.id = ?'
        );
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($row)) {
            return;
        }
        $base = config_app_base_url();
        $url = $base === null ? null : $base . '/?collab=' . $requestId;
        $msg = email_collab_accepted_message(
            (string) $row['requester_username'],
            (string) $row['creator_username'],
            (string) $row['title'],
            $url
        );
        $sent = mail_send((string) $row['requester_email'], $msg['subject'], $msg['html'], $msg['text'], 'collab_accepted', $mailTransport);
        if (!$sent) {
            app_log('collab', 'mail_failed', ['collab_request_id' => $requestId, 'level' => 'warning']);
        }
    } catch (Throwable $e) {
        app_log('collab', 'mail_failed', ['collab_request_id' => $requestId, 'level' => 'warning', 'error' => get_class($e)]);
    }
}
/**
 * Complete the Collab_Request behind a just-published Collab_Draft (Requirements 9.7, 9.8):
 * set the request `completed` and record `collab_completed` for both Co_Authors.
 *
 * Called inside the publish transaction (the normal path), it does only the database work and
 * the caller runs generator_publish_cleanup() after commit. Called with no open transaction, it
 * runs its own transaction and then deletes the narration file and refreshes the embedding.
 * Scene images and the media of earlier versions are never touched. A request that is not
 * `accepted` (for example already completed) changes nothing and records no event.
 *
 * @param array{explainer_id:int,version_number:int,collab_request_id:int,title:string,narration_path?:?string} $version
 * @return bool true when this call completed the request
 */
function collab_complete(PDO $pdo, array $version, ?callable $embedTransport = null): bool
{
    $requestId = (int) $version['collab_request_id'];
    $explainerId = (int) $version['explainer_id'];
    $title = (string) $version['title'];
    $ownsTx = !$pdo->inTransaction();
    $completed = false;
    try {
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        $stmt = $pdo->prepare(
            'SELECT requester_user_id, creator_user_id FROM xit_collab_requests
             WHERE id = ? AND status = \'accepted\' FOR UPDATE'
        );
        $stmt->execute([$requestId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (is_array($row)) {
            $requesterId = (int) $row['requester_user_id'];
            $creatorId = (int) $row['creator_user_id'];
            $upd = $pdo->prepare('UPDATE xit_collab_requests SET status = \'completed\' WHERE id = ? AND status = \'accepted\'');
            $upd->execute([$requestId]);
            if ($upd->rowCount() === 1) {
                $completed = true;
                activity_record($pdo, $creatorId, 'collab_completed', $explainerId, $title, $requestId, $requesterId, null);
                activity_record($pdo, $requesterId, 'collab_completed', $explainerId, $title, $requestId, $creatorId, null);
            }
        }
        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if ($ownsTx && $completed) {
        $narration = $version['narration_path'] ?? null;
        generator_publish_cleanup(
            $pdo,
            $explainerId,
            (int) $version['version_number'],
            is_string($narration) ? $narration : null,
            $embedTransport
        );
    }
    return $completed;
}
