<?php
declare(strict_types=1);

/**
 * One-time email codes for sign-up verification and password reset.
 *
 * - 6 digits from random_int(); only a password_hash() of the code is stored.
 * - Valid for EMAIL_CODE_TTL_MINUTES, at most EMAIL_CODE_MAX_ATTEMPTS wrong tries.
 * - A new code retires the previous unused code of the same purpose.
 * - At most one new code per EMAIL_CODE_RESEND_SECONDS and EMAIL_CODE_MAX_PER_HOUR per hour.
 * Times use the database clock (NOW()) so PHP and MySQL time zones cannot disagree.
 */

const EMAIL_CODE_PURPOSE_VERIFY = 'verify_email';
const EMAIL_CODE_PURPOSE_RESET = 'reset_password';
const EMAIL_CODE_TTL_MINUTES = 10;
const EMAIL_CODE_MAX_ATTEMPTS = 5;
const EMAIL_CODE_RESEND_SECONDS = 60;
const EMAIL_CODE_MAX_PER_HOUR = 5;

/** A code typed by the user, with spaces and dashes removed; null unless exactly 6 digits. */
function email_code_normalize(mixed $code): ?string
{
    if (!is_string($code)) {
        return null;
    }
    $c = (string) preg_replace('/[\s\-]+/', '', $code);
    return preg_match('/\A[0-9]{6}\z/', $c) === 1 ? $c : null;
}

/**
 * Seconds until a new code may be issued for this user and purpose; 0 means now.
 * Covers both the resend cooldown and the hourly cap.
 */
function email_code_wait_seconds(PDO $pdo, int $userId, string $purpose): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) AS n,
                TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) AS newest_age,
                TIMESTAMPDIFF(SECOND, MIN(created_at), NOW()) AS oldest_age
         FROM xit_email_codes
         WHERE user_id = ? AND purpose = ? AND created_at >= (NOW() - INTERVAL 1 HOUR)'
    );
    $stmt->execute([$userId, $purpose]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $stmt->closeCursor();
    $n = (int) ($row['n'] ?? 0);
    if ($n === 0) {
        return 0;
    }
    if ($n >= EMAIL_CODE_MAX_PER_HOUR) {
        return max(1, 3600 - (int) ($row['oldest_age'] ?? 0));
    }
    return max(0, EMAIL_CODE_RESEND_SECONDS - (int) ($row['newest_age'] ?? EMAIL_CODE_RESEND_SECONDS));
}

/**
 * Store a new code and retire older unused ones. Returns the row id and the plain code,
 * which the caller emails and then forgets.
 *
 * @return array{id:int, code:string}
 */
function email_code_create(PDO $pdo, int $userId, string $purpose, string $ip): array
{
    $code = sprintf('%06d', random_int(0, 999999));
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare(
            'UPDATE xit_email_codes SET consumed_at = NOW() WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL'
        )->execute([$userId, $purpose]);
        $pdo->prepare(
            'INSERT INTO xit_email_codes (user_id, purpose, code_hash, expires_at, ip_address)
             VALUES (?, ?, ?, NOW() + INTERVAL ' . EMAIL_CODE_TTL_MINUTES . ' MINUTE, ?)'
        )->execute([$userId, $purpose, password_hash($code, PASSWORD_DEFAULT), mb_substr($ip, 0, 45)]);
        $id = (int) $pdo->lastInsertId();
        if ($ownsTx) {
            $pdo->commit();
        }
        return ['id' => $id, 'code' => $code];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/** Remove a code that could not be emailed, so the cooldown does not block a retry. */
function email_code_discard(PDO $pdo, int $codeId): void
{
    $pdo->prepare('DELETE FROM xit_email_codes WHERE id = ?')->execute([$codeId]);
}

/**
 * Check a code. Must run inside the caller's transaction; it locks the newest unused code row.
 * A correct code is consumed. A wrong code adds one attempt: the caller must COMMIT (not roll back)
 * before reporting the error, so the attempt count sticks.
 *
 * @return array{status:string, remaining:int} status: ok | invalid | locked | expired | none
 */
function email_code_check(PDO $pdo, int $userId, string $purpose, string $code): array
{
    if (!$pdo->inTransaction()) {
        throw new LogicException('email_code_check needs an active transaction');
    }
    $stmt = $pdo->prepare(
        'SELECT id, code_hash, attempts, (expires_at <= NOW()) AS expired
         FROM xit_email_codes
         WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL
         ORDER BY id DESC LIMIT 1 FOR UPDATE'
    );
    $stmt->execute([$userId, $purpose]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    if (!is_array($row)) {
        return ['status' => 'none', 'remaining' => 0];
    }
    if ((int) $row['expired'] === 1) {
        return ['status' => 'expired', 'remaining' => 0];
    }
    $attempts = (int) $row['attempts'];
    if ($attempts >= EMAIL_CODE_MAX_ATTEMPTS) {
        return ['status' => 'locked', 'remaining' => 0];
    }
    if (password_verify($code, (string) $row['code_hash'])) {
        $pdo->prepare('UPDATE xit_email_codes SET consumed_at = NOW() WHERE id = ?')->execute([(int) $row['id']]);
        return ['status' => 'ok', 'remaining' => EMAIL_CODE_MAX_ATTEMPTS - $attempts];
    }
    $pdo->prepare('UPDATE xit_email_codes SET attempts = attempts + 1 WHERE id = ?')->execute([(int) $row['id']]);
    $remaining = EMAIL_CODE_MAX_ATTEMPTS - ($attempts + 1);
    return ['status' => $remaining > 0 ? 'invalid' : 'locked', 'remaining' => max(0, $remaining)];
}

/** Retire every unused code of this purpose (after a successful reset). */
function email_code_retire_all(PDO $pdo, int $userId, string $purpose): void
{
    $pdo->prepare(
        'UPDATE xit_email_codes SET consumed_at = NOW() WHERE user_id = ? AND purpose = ? AND consumed_at IS NULL'
    )->execute([$userId, $purpose]);
}
