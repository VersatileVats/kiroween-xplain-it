<?php
declare(strict_types=1);

/**
 * Auth helpers: username + password sign-up and login, login throttle, logout.
 * Validation failures throw ApiError(400) naming the offending field.
 */

require_once __DIR__ . '/envelope.php';

const AUTH_SIGNUPS_PAUSED = 'New sign-ups are paused during the hackathon judging period. '
    . 'Onboarding is built and working. Judges can sign in with the demo credentials.';

/**
 * Kill switch for onboarding (SIGNUPS_ENABLED=false). Called by every function that creates an
 * account, sends a sign-up code, confirms an email or writes the starter grant, so no route
 * (sign-up, verify, resend, sign-in to an unconfirmed account, password reset) can add a member.
 *
 * @throws ApiError 403 when sign-ups are paused
 */
function auth_require_signups_open(): void
{
    if (!config_signups_enabled()) {
        throw new ApiError(403, AUTH_SIGNUPS_PAUSED);
    }
}

/** Credits every new account receives, written through the credit ledger. */
const AUTH_STARTER_CREDITS = 100;
const AUTH_WELCOME_ENTRY_TYPE = 'welcome_grant';
const AUTH_WELCOME_IDEMPOTENCY_KEY = 'welcome_grant';
const AUTH_EMAIL_TAKEN = 'Email already registered';
const AUTH_USERNAME_TAKEN = 'Username already taken';

/** Trim and validate a username (3-30 chars: letters, digits, underscore). Returns it unchanged in case. */
function auth_validate_username(string $username): string
{
    $username = trim($username);
    if (preg_match('/\A[A-Za-z0-9_]{3,30}\z/', $username) !== 1) {
        throw new ApiError(400, 'Invalid username: use 3 to 30 letters, digits or underscores');
    }
    return $username;
}

/** Trim, lowercase and validate an email address (max 254 chars). */
function auth_validate_email(string $email): string
{
    $email = mb_strtolower(trim($email), 'UTF-8');
    if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new ApiError(400, 'Invalid email: enter a valid email address');
    }
    return $email;
}

/**
 * Very common passwords that still satisfy the letter + digit rule (lowercase).
 * Mirrored in public/js/auth.js (COMMON_PASSWORDS); keep both lists identical.
 */
const AUTH_COMMON_PASSWORDS = [
    'password1', 'password12', 'password123', 'password1234', 'password01',
    'passw0rd', 'p@ssw0rd1', 'qwerty123', 'qwerty1234', 'qwerty12345',
    'qwertyuiop1', 'abc12345', 'abcd1234', 'abcde12345', '12345678a',
    'a12345678', 'a1234567', 'iloveyou1', 'iloveyou123', 'welcome1',
    'welcome123', 'letmein123', 'admin123', 'admin1234', 'monkey123',
    'dragon123', 'football1', 'baseball1', 'sunshine1', 'princess1',
    'changeme1', 'test1234',
];

/**
 * Validate a password for sign-up (never used for login): 8-72 bytes (bcrypt limit),
 * at least one letter and one digit, not a very common password, and not equal
 * (case-insensitive) to the username or the email local part. Returned unchanged.
 */
function auth_validate_password(string $password, string $username = '', string $email = ''): string
{
    $bytes = strlen($password);
    if ($bytes < 8 || $bytes > 72) {
        throw new ApiError(400, 'Invalid password: must be between 8 and 72 bytes');
    }
    if (!mb_check_encoding($password, 'UTF-8')
        || preg_match('/\p{L}/u', $password) !== 1
        || preg_match('/\p{Nd}/u', $password) !== 1) {
        throw new ApiError(400, 'Invalid password: include at least one letter and one number');
    }
    $lower = mb_strtolower($password, 'UTF-8');
    $at = strrpos($email, '@');
    $local = $at === false ? $email : substr($email, 0, $at);
    foreach ([$username, $local] as $name) {
        $name = mb_strtolower(trim($name), 'UTF-8');
        if ($name !== '' && $lower === $name) {
            throw new ApiError(400, 'Invalid password: must not be your username or email name');
        }
    }
    if (in_array($lower, AUTH_COMMON_PASSWORDS, true)) {
        throw new ApiError(400, 'Invalid password: too common, choose something less guessable');
    }
    return $password;
}

const AUTH_MAIL_FAILED = 'We could not send the email right now. Please try again in a few minutes.';
const AUTH_SIGNUPS_PER_IP_HOUR = 10;
/** Unverified accounts older than this free their email and username for a new sign-up. */
const AUTH_UNVERIFIED_PURGE_HOURS = 24;

/** Rate limit helper shared with search and generation (xit_ai_search_rate_limit). */
function auth_rate_take(PDO $pdo, string $key, int $limit, int $windowSeconds): bool
{
    if (!function_exists('rate_limit_take')) {
        require_once __DIR__ . '/search_service.php';
    }
    return rate_limit_take($pdo, $key, $limit, $windowSeconds);
}

/**
 * Delete unverified accounts older than AUTH_UNVERIFIED_PURGE_HOURS that hold this email or
 * username, so an abandoned sign-up cannot block it forever. Only accounts with no wallet,
 * no ledger rows and no explainers qualify (an unverified account never gets any of them).
 */
function auth_purge_stale_unverified(PDO $pdo, string $email, string $username): void
{
    $stmt = $pdo->prepare(
        'SELECT u.id FROM xit_users u
         WHERE (u.email = ? OR u.username = ? OR u.display_name = ?)
           AND u.email_verified_at IS NULL
           AND u.created_at < (NOW() - INTERVAL ' . AUTH_UNVERIFIED_PURGE_HOURS . ' HOUR)
           AND NOT EXISTS (SELECT 1 FROM xit_wallets w WHERE w.user_id = u.id)
           AND NOT EXISTS (SELECT 1 FROM xit_credit_ledger l WHERE l.user_id = u.id)
           AND NOT EXISTS (SELECT 1 FROM xit_explainers e WHERE e.creator_user_id = u.id)'
    );
    $stmt->execute([$email, $username, $username]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $pdo->prepare('DELETE FROM xit_email_codes WHERE user_id = ?')->execute([(int) $id]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ? AND email_verified_at IS NULL')->execute([(int) $id]);
    }
}

/** "v***@example.com": enough for the owner to recognise, without echoing the full address. */
function auth_mask_email(string $email): string
{
    $at = strrpos($email, '@');
    if ($at === false || $at === 0) {
        return '***';
    }
    return mb_substr($email, 0, 1, 'UTF-8') . '***' . substr($email, $at);
}

/**
 * Email a fresh verification code. With $strict, a cooldown or hourly cap throws 429;
 * without it (login), no new email is sent and the remaining wait is returned.
 *
 * @return int seconds until another code may be requested
 * @throws ApiError 429 (strict only), 503 when the email cannot be sent
 */
function auth_send_verification(PDO $pdo, int $userId, string $email, string $username, string $ip, ?callable $mailTransport, bool $strict): int
{
    auth_require_signups_open();
    require_once __DIR__ . '/email_code_service.php';
    $wait = email_code_wait_seconds($pdo, $userId, EMAIL_CODE_PURPOSE_VERIFY);
    if ($wait > 0) {
        if ($strict) {
            throw new ApiError(429, 'Please wait ' . $wait . ' seconds before asking for another code.');
        }
        return $wait;
    }
    $issued = email_code_create($pdo, $userId, EMAIL_CODE_PURPOSE_VERIFY, $ip);
    if (!auth_mail_code($email, EMAIL_CODE_PURPOSE_VERIFY, $username, $issued['code'], $mailTransport)) {
        email_code_discard($pdo, $issued['id']);
        throw new ApiError(503, AUTH_MAIL_FAILED);
    }
    return EMAIL_CODE_RESEND_SECONDS;
}

/** Build and send one code email. */
function auth_mail_code(string $email, string $purpose, string $username, string $code, ?callable $mailTransport): bool
{
    require_once __DIR__ . '/email_templates.php';
    require_once __DIR__ . '/mailer.php';
    require_once __DIR__ . '/email_code_service.php';
    $msg = email_code_message($purpose, $username, $code, EMAIL_CODE_TTL_MINUTES);
    return mail_send($email, $msg['subject'], $msg['html'], $msg['text'], $purpose, $mailTransport);
}

/** Create the wallet if needed and write the one-time 100-credit welcome grant (idempotent). Joins the caller's transaction. */
function auth_grant_welcome(PDO $pdo, int $userId): void
{
    // Last line of defense: every path that activates an account ends here, so none can pay out while paused.
    auth_require_signups_open();
    require_once __DIR__ . '/credit_service.php';
    $pdo->prepare('INSERT IGNORE INTO xit_wallets (user_id, balance) VALUES (?, 0)')->execute([$userId]);
    credit_apply(
        $pdo,
        $userId,
        AUTH_STARTER_CREDITS,
        AUTH_WELCOME_ENTRY_TYPE,
        'user',
        $userId,
        AUTH_WELCOME_IDEMPOTENCY_KEY
    );
}

/**
 * Create an unverified account and email it a 6-digit code. No session, wallet or credits yet:
 * auth_verify_email() grants the 100 starter credits once the code is confirmed.
 * If the email cannot be sent, the new account is removed again.
 *
 * @return array{id:int, username:string, email:string, resend_in:int}
 * @throws ApiError 400 invalid input, 409 duplicate email or username, 429 too many sign-ups, 503 email failed
 */
function auth_signup(PDO $pdo, string $email, string $username, string $password, string $ip = '', ?callable $mailTransport = null): array
{
    auth_require_signups_open();
    require_once __DIR__ . '/email_code_service.php';
    $email = auth_validate_email($email);
    $username = auth_validate_username($username);
    $password = auth_validate_password($password, $username, $email);

    auth_purge_stale_unverified($pdo, $email, $username);

    $stmt = $pdo->prepare('SELECT 1 FROM xit_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetchColumn() !== false) {
        throw new ApiError(409, AUTH_EMAIL_TAKEN);
    }
    $stmt = $pdo->prepare('SELECT 1 FROM xit_users WHERE username = ? OR display_name = ? LIMIT 1');
    $stmt->execute([$username, $username]);
    if ($stmt->fetchColumn() !== false) {
        throw new ApiError(409, AUTH_USERNAME_TAKEN);
    }

    // Each sign-up sends an email, so cap them per address to stop the form being used as a mail cannon.
    if ($ip !== '' && !auth_rate_take($pdo, 'signup:ip:' . $ip, AUTH_SIGNUPS_PER_IP_HOUR, 3600)) {
        throw new ApiError(429, 'Too many sign-ups from this network. Try again later.');
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        try {
            $pdo->prepare(
                "INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)"
            )->execute([$email, $username, $username, $hash]);
            $userId = (int) $pdo->lastInsertId();
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                $which = str_contains((string) ($e->errorInfo[2] ?? ''), 'uq_users_email')
                    ? AUTH_EMAIL_TAKEN : AUTH_USERNAME_TAKEN;
                throw new ApiError(409, $which);
            }
            throw $e;
        }
        $issued = email_code_create($pdo, $userId, EMAIL_CODE_PURPOSE_VERIFY, $ip);

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    if (!auth_mail_code($email, EMAIL_CODE_PURPOSE_VERIFY, $username, $issued['code'], $mailTransport)) {
        // Undo the sign-up so the person can simply try again.
        $pdo->prepare('DELETE FROM xit_email_codes WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ? AND email_verified_at IS NULL')->execute([$userId]);
        throw new ApiError(503, AUTH_MAIL_FAILED);
    }

    return ['id' => $userId, 'username' => $username, 'email' => $email, 'resend_in' => EMAIL_CODE_RESEND_SECONDS];
}

const AUTH_CODE_FORMAT = 'Enter the 6-digit code from the email.';
const AUTH_CODE_EXPIRED = 'This code has expired. Ask for a new one.';
const AUTH_CODE_LOCKED = 'Too many wrong tries. Ask for a new code.';
const AUTH_VERIFY_RESTART = 'Your sign-up session ended. Sign in again to get a new code.';
const AUTH_RESET_BAD_CODE = 'That code is not valid for this email. Check it, or ask for a new one.';
const AUTH_RESET_REQUESTS_PER_IP_HOUR = 10;
const AUTH_RESET_TRIES_PER_IP_15MIN = 20;

/**
 * Confirm the email of a pending (unverified) account with its code, then grant the
 * 100 starter credits through the ledger. Verification and grant commit together.
 * A wrong code is committed as one used attempt before the error is thrown.
 *
 * @return array{id:int, username:string, balance:int, auth_version:int}
 * @throws ApiError 400 bad or expired code, 409 no pending account, 429 locked
 */
function auth_verify_email(PDO $pdo, int $userId, mixed $code): array
{
    auth_require_signups_open();
    require_once __DIR__ . '/email_code_service.php';
    $code = email_code_normalize($code);
    if ($code === null) {
        throw new ApiError(400, AUTH_CODE_FORMAT);
    }

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    $error = null;
    try {
        $stmt = $pdo->prepare('SELECT id, username, email_verified_at, auth_version FROM xit_users WHERE id = ? FOR UPDATE');
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($user)) {
            $error = new ApiError(409, AUTH_VERIFY_RESTART);
        } elseif ($user['email_verified_at'] === null) {
            $check = email_code_check($pdo, $userId, EMAIL_CODE_PURPOSE_VERIFY, $code);
            if ($check['status'] === 'ok') {
                $pdo->prepare('UPDATE xit_users SET email_verified_at = NOW() WHERE id = ?')->execute([$userId]);
                auth_grant_welcome($pdo, $userId);
            } else {
                $error = auth_code_error($check);
            }
        }
        // Already verified (for example a double submit): nothing to change.
        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($error !== null) {
        throw $error;
    }
    return auth_user_summary($pdo, $userId);
}

/** Map a failed email_code_check() result to the error shown in the verify dialog. */
function auth_code_error(array $check): ApiError
{
    return match ($check['status']) {
        'invalid' => new ApiError(400, 'That code is not right. ' . $check['remaining']
            . ($check['remaining'] === 1 ? ' try left.' : ' tries left.')),
        'locked' => new ApiError(429, AUTH_CODE_LOCKED),
        default => new ApiError(400, AUTH_CODE_EXPIRED),
    };
}

/** @return array{id:int, username:string, balance:int, auth_version:int} */
function auth_user_summary(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, u.auth_version, COALESCE(w.balance, 0) AS balance
         FROM xit_users u LEFT JOIN xit_wallets w ON w.user_id = u.id WHERE u.id = ?'
    );
    $stmt->execute([$userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        throw new ApiError(409, AUTH_VERIFY_RESTART);
    }
    return [
        'id' => (int) $row['id'],
        'username' => (string) $row['username'],
        'balance' => (int) $row['balance'],
        'auth_version' => (int) $row['auth_version'],
    ];
}

/**
 * Resend the verification code for the pending account.
 *
 * @return int seconds until the next resend is allowed
 * @throws ApiError 409 no pending account or already verified, 429 cooldown, 503 email failed
 */
function auth_resend_verification(PDO $pdo, int $userId, string $ip, ?callable $mailTransport = null): int
{
    auth_require_signups_open();
    $stmt = $pdo->prepare('SELECT email, username, email_verified_at FROM xit_users WHERE id = ?');
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!is_array($user) || $user['email_verified_at'] !== null) {
        throw new ApiError(409, AUTH_VERIFY_RESTART);
    }
    return auth_send_verification($pdo, $userId, (string) $user['email'], (string) $user['username'], $ip, $mailTransport, true);
}

/**
 * Email a password reset code when the address belongs to an account. The caller always
 * answers the same way, so the response never reveals whether an account exists.
 * Cooldowns and email failures are silent for the same reason (failures are logged).
 *
 * @throws ApiError 400 malformed email, 429 too many requests from this network
 */
function auth_request_password_reset(PDO $pdo, string $email, string $ip, ?callable $mailTransport = null): void
{
    require_once __DIR__ . '/email_code_service.php';
    $email = auth_validate_email($email);
    if ($ip !== '' && !auth_rate_take($pdo, 'pwreset:ip:' . $ip, AUTH_RESET_REQUESTS_PER_IP_HOUR, 3600)) {
        throw new ApiError(429, 'Too many reset requests. Try again later.');
    }
    $stmt = $pdo->prepare('SELECT id, username FROM xit_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($user)) {
        return;
    }
    $userId = (int) $user['id'];
    if (email_code_wait_seconds($pdo, $userId, EMAIL_CODE_PURPOSE_RESET) > 0) {
        return;
    }
    $issued = email_code_create($pdo, $userId, EMAIL_CODE_PURPOSE_RESET, $ip);
    if (!auth_mail_code($email, EMAIL_CODE_PURPOSE_RESET, (string) $user['username'], $issued['code'], $mailTransport)) {
        email_code_discard($pdo, $issued['id']);
    }
}

/**
 * Set a new password with an emailed reset code. Signs out every other session (auth_version + 1).
 * The code proves the person controls the inbox, so an unverified account is verified here too
 * and receives its welcome grant. Every failure for a bad email or code gives the same message.
 *
 * @return array{id:int, username:string, balance:int, auth_version:int}
 * @throws ApiError 400 invalid input or code, 429 too many tries
 */
function auth_reset_password(PDO $pdo, string $email, mixed $code, string $password, string $ip): array
{
    require_once __DIR__ . '/email_code_service.php';
    $email = auth_validate_email($email);
    $code = email_code_normalize($code);
    if ($code === null) {
        throw new ApiError(400, AUTH_CODE_FORMAT);
    }
    if ($ip !== '' && !auth_rate_take($pdo, 'pwreset_try:ip:' . $ip, AUTH_RESET_TRIES_PER_IP_15MIN, 900)) {
        throw new ApiError(429, 'Too many attempts. Try again later.');
    }

    $stmt = $pdo->prepare('SELECT id, username FROM xit_users WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    $found = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($found)) {
        password_verify($code, AUTH_DUMMY_HASH); // same cost as a real check
        throw new ApiError(400, AUTH_RESET_BAD_CODE);
    }
    $userId = (int) $found['id'];
    // Validate before checking the code so a weak password does not use up an attempt.
    $password = auth_validate_password($password, (string) $found['username'], $email);
    $hash = password_hash($password, PASSWORD_DEFAULT);

    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    $error = null;
    try {
        $lock = $pdo->prepare('SELECT email_verified_at FROM xit_users WHERE id = ? FOR UPDATE');
        $lock->execute([$userId]);
        $verifiedAt = $lock->fetchColumn();
        $lock->closeCursor();

        $check = email_code_check($pdo, $userId, EMAIL_CODE_PURPOSE_RESET, $code);
        if ($check['status'] === 'ok') {
            $pdo->prepare(
                'UPDATE xit_users
                 SET password_hash = ?, auth_version = auth_version + 1,
                     email_verified_at = COALESCE(email_verified_at, NOW())
                 WHERE id = ?'
            )->execute([$hash, $userId]);
            email_code_retire_all($pdo, $userId, EMAIL_CODE_PURPOSE_RESET);
            if ($verifiedAt === null) {
                email_code_retire_all($pdo, $userId, EMAIL_CODE_PURPOSE_VERIFY);
                auth_grant_welcome($pdo, $userId);
            }
        } else {
            $error = new ApiError($check['status'] === 'locked' ? 429 : 400,
                $check['status'] === 'locked' ? AUTH_CODE_LOCKED : AUTH_RESET_BAD_CODE);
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
    if ($error !== null) {
        throw $error;
    }

    auth_throttle_clear($pdo, $email);
    auth_throttle_clear($pdo, (string) $found['username']);
    return auth_user_summary($pdo, $userId);
}

const AUTH_THROTTLE_MAX_FAILURES = 5;
const AUTH_THROTTLE_WINDOW_MINUTES = 15;
const AUTH_LOGIN_ERROR = 'Invalid email/username or password';

/** Fixed bcrypt hash verified for unknown usernames so response time does not reveal them. */
const AUTH_DUMMY_HASH = '$2y$10$iI7vSfzQRlduC5JAp8cXSuGZsa.XVAHayEhSfP.K2xx9smSQdhw2W';

/**
 * Lenient normalisation for login lookups: never throws, bounded to the column size.
 * The result is stored in xit_auth_attempts.identifier (VARCHAR(254)).
 */
function auth_normalize_login_identifier(string $identifier): string
{
    if (!mb_check_encoding($identifier, 'UTF-8')) {
        return '';
    }
    return mb_substr(mb_strtolower(trim($identifier), 'UTF-8'), 0, 254, 'UTF-8');
}

/**
 * Throw ApiError(429) when 5 or more failures were recorded in the last 15 minutes
 * for this username or this IP. Must run before any password verification.
 */
function auth_throttle_check(PDO $pdo, string $identifier, string $ip): void
{
    $username = auth_normalize_login_identifier($identifier);
    $stmt = $pdo->prepare(
        "SELECT
            SUM(identifier = ?) AS by_name,
            SUM(ip_address = ?) AS by_ip
         FROM xit_auth_attempts
         WHERE attempt_type = 'login_failure'
           AND (identifier = ? OR ip_address = ?)
           AND created_at >= (NOW() - INTERVAL " . AUTH_THROTTLE_WINDOW_MINUTES . ' MINUTE)'
    );
    $stmt->execute([$username, $ip, $username, $ip]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    if ((int) ($row['by_name'] ?? 0) >= AUTH_THROTTLE_MAX_FAILURES
        || (int) ($row['by_ip'] ?? 0) >= AUTH_THROTTLE_MAX_FAILURES) {
        throw new ApiError(429, 'Too many attempts. Try again later.');
    }
}

/** Record a failed login. Failures to record are logged and swallowed. */
function auth_throttle_record_failure(PDO $pdo, string $identifier, string $ip): void
{
    try {
        $pdo->prepare(
            "INSERT INTO xit_auth_attempts (attempt_type, identifier, ip_address) VALUES ('login_failure', ?, ?)"
        )->execute([auth_normalize_login_identifier($identifier), mb_substr($ip, 0, 45)]);
    } catch (Throwable $e) {
        error_log('auth_throttle_record_failure: ' . get_class($e));
    }
}

/** Delete failed-attempt records for this identifier (called after a successful login). */
function auth_throttle_clear(PDO $pdo, string $identifier): void
{
    $pdo->prepare('DELETE FROM xit_auth_attempts WHERE identifier = ?')
        ->execute([auth_normalize_login_identifier($identifier)]);
}

/**
 * Verify credentials. The caller starts the Session with the returned id only when
 * `verified` is true; an unverified account goes to the email code step instead.
 * `email` is for the server only (sending the code) and must never be returned to the client.
 *
 * @return array{id:int, username:string, balance:int, verified:bool, email:string, auth_version:int}
 * @throws ApiError 401 uniform error for unknown username or wrong password; 429 when throttled
 */
function auth_login(PDO $pdo, string $identifier, string $password, string $ip): array
{
    $username = auth_normalize_login_identifier($identifier);

    auth_throttle_check($pdo, $username, $ip);

    // Usernames cannot contain '@', so '@' means an email lookup.
    $column = str_contains($username, '@') ? 'email' : 'username';
    $stmt = $pdo->prepare(
        "SELECT id, username, email, password_hash, email_verified_at, auth_version FROM xit_users WHERE {$column} = ? LIMIT 1"
    );
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    $storedHash = is_array($user) && $user['password_hash'] !== null ? (string) $user['password_hash'] : '';
    $canLogin = $storedHash !== '';

    // Always run one verification so unknown usernames cost the same as wrong passwords.
    $verified = password_verify($password, $canLogin ? $storedHash : AUTH_DUMMY_HASH);

    if (!$canLogin || !$verified) {
        auth_throttle_record_failure($pdo, $username, $ip);
        throw new ApiError(401, AUTH_LOGIN_ERROR);
    }

    $userId = (int) $user['id'];

    if (password_needs_rehash($storedHash, PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE xit_users SET password_hash = ? WHERE id = ?')
            ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    }

    auth_throttle_clear($pdo, $username);

    $stmt = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
    $stmt->execute([$userId]);
    $balance = (int) $stmt->fetchColumn();

    return [
        'id' => $userId,
        'username' => (string) $user['username'],
        'balance' => $balance,
        'verified' => $user['email_verified_at'] !== null,
        'email' => (string) $user['email'],
        'auth_version' => (int) $user['auth_version'],
    ];
}

/** End the session (safe for Guests). */
function auth_logout(): void
{
    require_once __DIR__ . '/session.php';
    session_destroy_safe();
}
