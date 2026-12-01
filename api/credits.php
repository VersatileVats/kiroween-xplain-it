<?php
declare(strict_types=1);

/**
 * Identity + wallet endpoint. The user id always comes from the session.
 *
 *   GET  ?action=balance                 -> { balance }            (login required, else 401)
 *   GET  ?action=ledger&limit=&offset=   -> { entries: [...] }     (login required, else 401)
 *   GET  ?action=me                      -> { user: {id, username, balance} | null, signups_open }  (guest: 200, null)
 *   POST ?action=signup { email, username, password } -> { verify: {email (masked), resend_in} }
 *        Creates an unverified account and emails a 6-digit code. No session and no credits yet.
 *   POST ?action=login  { identifier (email or username), password }
 *        -> { user: {id, username, balance} }, or { verify: {...} } for an unverified account
 *   POST ?action=verify_email    { code }                    -> { user }   (pending account from the session)
 *   POST ?action=resend_code     {}                          -> { resend_in }
 *   POST ?action=forgot_password { email }                   -> { sent: true, resend_in } (same reply for any email)
 *   POST ?action=reset_password  { email, code, password }   -> { user }   (signs out other sessions)
 *   POST ?action=logout                  -> {}
 *
 * Only email verification (verify_email, or a reset that verifies) changes a balance:
 * the one-time 100-credit welcome grant, via credit_apply.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/session.php';
require_once __DIR__ . '/lib/validation.php';
require_once __DIR__ . '/lib/credit_service.php';
require_once __DIR__ . '/lib/auth_service.php';
require_once __DIR__ . '/lib/access_log.php';

const CREDITS_LEDGER_MAX_LIMIT = 100;
const CREDITS_LEDGER_DEFAULT_LIMIT = 20;
const CREDITS_AUTH_BODY_MAX_BYTES = 4096;
/** POST actions that take a small JSON body (content type and size are checked before reading). */
const CREDITS_AUTH_JSON_ACTIONS = ['signup', 'login', 'verify_email', 'resend_code', 'forgot_password', 'reset_password'];

/** Public user fields for responses (never email, hash or auth_version). */
function credits_public_user(array $user): array
{
    return ['id' => (int) $user['id'], 'username' => (string) $user['username'], 'balance' => (int) $user['balance']];
}

/**
 * Pending-verification store and mail transport. Defaults use the PHP session and the configured mailer;
 * tests pass in-memory callables.
 *
 * @param array<string,mixed>|null $flow
 * @return array{pending_get:callable, pending_set:callable, pending_clear:callable, mail:?callable}
 */
function credits_flow(?array $flow): array
{
    return ($flow ?? []) + [
        'pending_get' => 'session_get_pending_verify',
        'pending_set' => 'session_set_pending_verify',
        'pending_clear' => 'session_clear_pending_verify',
        'mail' => null,
    ];
}

/** The pending (unverified) account id, or 409 asking the person to sign in again. */
function credits_require_pending(array $flow): int
{
    $id = ($flow['pending_get'])();
    if (!is_int($id) || $id < 1) {
        throw new ApiError(409, AUTH_VERIFY_RESTART);
    }
    return $id;
}

/** Throw ApiError(405) unless $method matches $allowed. */
function credits_require_method(string $method, string $allowed): void
{
    if (strtoupper($method) !== $allowed) {
        throw new ApiError(405, "Method not allowed: use {$allowed}");
    }
}

/** Throw ApiError(415) unless the media type is application/json (parameters like charset are ignored). */
function credits_require_json_content_type(?string $contentType): void
{
    $mediaType = strtolower(trim(explode(';', (string) $contentType, 2)[0]));
    if ($mediaType !== 'application/json') {
        throw new ApiError(415, 'Content-Type must be application/json');
    }
}

/**
 * Throw ApiError(413) when the declared Content-Length or the actual body length
 * exceeds the limit. Call once with the header value, again with strlen() after reading.
 */
function credits_require_body_size_limit(
    ?int $contentLength,
    ?int $actualLength = null,
    int $limit = CREDITS_AUTH_BODY_MAX_BYTES
): void {
    if (($contentLength !== null && $contentLength > $limit)
        || ($actualLength !== null && $actualLength > $limit)) {
        throw new ApiError(413, 'Request body too large');
    }
}

/** Read and decode a size-limited JSON object body for signup/login. */
function credits_read_json_body(?int $contentLength): array
{
    credits_require_body_size_limit($contentLength);
    // Read at most limit+1 bytes so an absent/wrong header cannot make us buffer a huge body.
    $raw = file_get_contents('php://input', false, null, 0, CREDITS_AUTH_BODY_MAX_BYTES + 1);
    $raw = is_string($raw) ? $raw : '';
    credits_require_body_size_limit($contentLength, strlen($raw));
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new ApiError(400, 'Invalid request body');
    }
    return $decoded;
}

/** Return $body[$key] if it is a string, else throw ApiError(400) naming the field. */
function credits_body_string(array $body, string $key): string
{
    $value = $body[$key] ?? null;
    if (!is_string($value)) {
        throw new ApiError(400, "Invalid {$key}: must be a string");
    }
    return $value;
}

/**
 * Fetch one user with wallet balance, or null.
 *
 * @return array{id:int,username:string,balance:int,frozen:int}|null
 */
function credits_fetch_user(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, COALESCE(w.balance, 0) AS balance, COALESCE(w.frozen_balance, 0) AS frozen
         FROM xit_users u LEFT JOIN xit_wallets w ON w.user_id = u.id
         WHERE u.id = ?'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    return [
        'id'       => (int) $row['id'],
        'username' => (string) $row['username'],
        'balance'  => (int) $row['balance'],
        'frozen'   => (int) $row['frozen'],
    ];
}

/**
 * Resolve the active user id. A session id with no matching xit_users row is
 * cleared (via $clearUserId when given) and treated as a Guest.
 */
function credits_active_user_id(PDO $pdo, callable $getUserId, ?callable $clearUserId): ?int
{
    $userId = $getUserId();
    if ($userId === null) {
        return null;
    }
    if ($getUserId === 'session_get_user_id') {
        // Real session: also reject sessions opened before a password reset.
        $valid = session_user_is_current($pdo, $userId);
    } else {
        $stmt = $pdo->prepare('SELECT 1 FROM xit_users WHERE id = ?');
        $stmt->execute([$userId]);
        $valid = $stmt->fetchColumn() !== false;
    }
    if (!$valid) {
        if ($clearUserId !== null) {
            $clearUserId();
        }
        return null;
    }
    return $userId;
}

/** Expire this user's overdue collab requests before a wallet read. A failure never breaks the read. */
function credits_expire_overdue(PDO $pdo, int $userId): void
{
    try {
        require_once __DIR__ . '/lib/collab_service.php';
        collab_expire_overdue($pdo, $userId);
    } catch (Throwable $e) {
        // Swallowed: the next read retries.
    }
}

/** Return the active user id or throw ApiError(401) with the login prompt. */
function credits_require_login(?int $userId): int
{
    if ($userId === null) {
        throw new ApiError(401, 'Please log in to continue');
    }
    return $userId;
}

/**
 * Core logic, testable without HTTP or a real session.
 *
 * @param array<string,mixed> $query  GET parameters
 * @param array<string,mixed> $body   decoded POST body
 * @param callable():?int     $getUserId   returns the active user id
 * @param callable(int):void  $setUserId   activates a user (regenerates session id)
 * @param string              $clientIp      client address (login throttle)
 * @param ?string             $contentType   request Content-Type header
 * @param ?int                $contentLength request Content-Length header
 * @param ?callable():void    $destroySession ends the session on logout (default auth_logout)
 * @param ?callable():void    $clearUserId   drops a stale user id from the session (optional)
 * @param ?array              $flow          pending-verification store and mail transport, see credits_flow()
 * @return array<string,mixed> data for the success envelope
 */
function credits_dispatch(
    PDO $pdo,
    string $method,
    array $query,
    array $body,
    callable $getUserId,
    callable $setUserId,
    string $clientIp = '',
    ?string $contentType = null,
    ?int $contentLength = null,
    ?callable $destroySession = null,
    ?callable $clearUserId = null,
    ?array $flow = null
): array {
    $action = $query['action'] ?? null;
    if (!is_string($action) || $action === '') {
        throw new ApiError(400, 'Missing action');
    }
    if (in_array($action, CREDITS_AUTH_JSON_ACTIONS, true)) {
        credits_require_method($method, 'POST');
        credits_require_json_content_type($contentType);
        credits_require_body_size_limit($contentLength);
    }
    $flow = credits_flow($flow);

    switch ($action) {
        case 'balance':
            credits_require_method($method, 'GET');
            $userId = credits_require_login(credits_active_user_id($pdo, $getUserId, $clearUserId));
            credits_expire_overdue($pdo, $userId);
            $stmt = $pdo->prepare('SELECT balance, frozen_balance FROM xit_wallets WHERE user_id = ?');
            $stmt->execute([$userId]);
            $wallet = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($wallet)) {
                throw new ApiError(404, 'Wallet not found');
            }
            return ['balance' => (int) $wallet['balance'], 'frozen' => (int) $wallet['frozen_balance']];

        case 'ledger':
            credits_require_method($method, 'GET');
            $userId = credits_require_login(credits_active_user_id($pdo, $getUserId, $clearUserId));
            [$limit, $offset] = validate_limit_offset(
                $query['limit'] ?? null,
                $query['offset'] ?? null,
                CREDITS_LEDGER_MAX_LIMIT,
                CREDITS_LEDGER_DEFAULT_LIMIT
            );
            credits_expire_overdue($pdo, $userId);
            // The linked explainer is returned only while it exists and belongs to this user,
            // so a deleted draft shows no link and other users' titles never leak.
            $stmt = $pdo->prepare(
                'SELECT l.id, l.amount, l.entry_type, l.resulting_balance, l.reference_type, l.reference_id, l.created_at,
                        e.id AS ex_id, e.title AS ex_title, e.status AS ex_status,
                        (SELECT MAX(v.version_number) FROM xit_explainer_versions v WHERE v.explainer_id = e.id) AS ex_version
                 FROM xit_credit_ledger l
                 LEFT JOIN xit_explainers e
                   ON l.reference_type = \'explainer\' AND e.id = l.reference_id AND e.creator_user_id = l.user_id
                 WHERE l.user_id = ?
                 ORDER BY l.created_at DESC, l.id DESC
                 LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset
            );
            $stmt->execute([$userId]);
            $entries = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $entries[] = [
                    'id'                => (int) $row['id'],
                    'amount'            => (int) $row['amount'],
                    'entry_type'        => (string) $row['entry_type'],
                    'resulting_balance' => (int) $row['resulting_balance'],
                    'reference_type'    => $row['reference_type'] === null ? null : (string) $row['reference_type'],
                    'reference_id'      => $row['reference_id'] === null ? null : (int) $row['reference_id'],
                    'created_at'        => (string) $row['created_at'],
                    'explainer'         => $row['ex_id'] === null ? null : [
                        'id'      => (int) $row['ex_id'],
                        'title'   => (string) $row['ex_title'],
                        'status'  => (string) $row['ex_status'],
                        'version' => $row['ex_version'] === null ? null : (int) $row['ex_version'],
                    ],
                ];
            }
            return ['entries' => $entries];

        case 'me':
            // Guests get 200 with user = null; this is not an error.
            credits_require_method($method, 'GET');
            $userId = credits_active_user_id($pdo, $getUserId, $clearUserId);
            if ($userId !== null) {
                credits_expire_overdue($pdo, $userId);
            }
            $me = $userId === null ? null : credits_fetch_user($pdo, $userId);
            access_log_visit($me === null ? 'guest' : (string) $me['username'], $clientIp);
            return ['user' => $me, 'signups_open' => config_signups_enabled()];

        case 'signup':
            auth_require_signups_open();
            $signupName = credits_body_string($body, 'username');
            $pending = auth_signup(
                $pdo,
                credits_body_string($body, 'email'),
                $signupName,
                credits_body_string($body, 'password'),
                $clientIp,
                $flow['mail']
            );
            ($flow['pending_set'])($pending['id']);
            access_log_event('SIGNUP', $signupName, '', $clientIp);
            return ['verify' => ['email' => auth_mask_email($pending['email']), 'resend_in' => $pending['resend_in']]];

        case 'login':
            try {
                $user = auth_login(
                    $pdo,
                    credits_body_string($body, 'identifier'),
                    credits_body_string($body, 'password'),
                    $clientIp
                );
            } catch (ApiError $loginError) {
                // No identifier is logged: it may be an email, or a password typed in the wrong box.
                access_log_event('LOGIN_FAIL', 'guest', 'HTTP ' . $loginError->getCode(), $clientIp);
                throw $loginError;
            }
            if (!$user['verified']) {
                // Right password, email not confirmed: send a code (unless one was just sent) instead of a session.
                $wait = auth_send_verification(
                    $pdo, $user['id'], $user['email'], $user['username'], $clientIp, $flow['mail'], false
                );
                ($flow['pending_set'])($user['id']);
                return ['verify' => ['email' => auth_mask_email($user['email']), 'resend_in' => $wait]];
            }
            $setUserId($user['id'], $user['auth_version']);
            access_log_event('LOGIN', (string) $user['username'], '', $clientIp);
            return ['user' => credits_public_user($user)];

        case 'verify_email':
            auth_require_signups_open();
            $user = auth_verify_email($pdo, credits_require_pending($flow), $body['code'] ?? null);
            $setUserId($user['id'], $user['auth_version']);
            access_log_event('VERIFIED', (string) $user['username'], 'account created', $clientIp);
            ($flow['pending_clear'])();
            return ['user' => credits_public_user($user)];

        case 'resend_code':
            auth_require_signups_open();
            return ['resend_in' => auth_resend_verification($pdo, credits_require_pending($flow), $clientIp, $flow['mail'])];

        case 'forgot_password':
            auth_request_password_reset($pdo, credits_body_string($body, 'email'), $clientIp, $flow['mail']);
            // Same answer whether or not the email has an account.
            return ['sent' => true, 'resend_in' => 60];

        case 'reset_password':
            $user = auth_reset_password(
                $pdo,
                credits_body_string($body, 'email'),
                credits_body_string($body, 'code'),
                credits_body_string($body, 'password'),
                $clientIp
            );
            $setUserId($user['id'], $user['auth_version']);
            ($flow['pending_clear'])();
            return ['user' => credits_public_user($user)];

        case 'logout':
            credits_require_method($method, 'POST');
            credits_require_json_content_type($contentType);
            ($destroySession ?? 'auth_logout')();
            return [];

        default:
            throw new ApiError(400, 'Unknown action');
    }
}

/** Decode the POST body: JSON object if sent as such, else form fields. */
function credits_read_body(): array
{
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (json_last_error() !== JSON_ERROR_NONE && empty($_POST)) {
            throw new ApiError(400, 'Invalid request body');
        }
    }
    return $_POST;
}

/** HTTP entry point. */
function credits_main()
{
    return envelope_handle(function () {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : null;
        $lengthRaw = $_SERVER['CONTENT_LENGTH'] ?? null;
        $contentLength = is_string($lengthRaw) && ctype_digit($lengthRaw) ? (int) $lengthRaw
            : (is_int($lengthRaw) ? $lengthRaw : null);
        $action = $_GET['action'] ?? null;

        if ($method === 'POST' && is_string($action) && in_array($action, CREDITS_AUTH_JSON_ACTIONS, true)) {
            // Reject wrong content type / oversize before reading any body bytes.
            credits_require_json_content_type($contentType);
            credits_require_body_size_limit($contentLength);
            $body = credits_read_json_body($contentLength);
        } elseif ($method === 'POST' && $action === 'logout') {
            credits_require_json_content_type($contentType);
            $body = [];
        } else {
            $body = $method === 'POST' ? credits_read_body() : [];
        }

        $data = credits_dispatch(
            db(),
            $method,
            $_GET,
            $body,
            'session_get_user_id',
            'session_set_user_id',
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            $contentType,
            $contentLength,
            null,
            'session_clear_user'
        );
        return envelope_success($data);
    });
}

// Run only when requested directly, so tests can include this file safely.
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    credits_main();
}
