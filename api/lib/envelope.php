<?php
declare(strict_types=1);

/**
 * Shared JSON envelope, status mapping, and top-level handler.
 *
 * Success: { "ok": true,  "data": ... }
 * Failure: { "ok": false, "error": "..." }
 *
 * Every endpoint builds its response through these helpers (Requirement 3.8).
 */

if (!class_exists('ApiError')) {
    /** Exception carrying an HTTP status and a message safe to show to clients. */
    class ApiError extends RuntimeException
    {
        private int $httpStatus;

        public function __construct(int $httpStatus, string $publicMessage)
        {
            parent::__construct($publicMessage, $httpStatus);
            $this->httpStatus = $httpStatus;
        }

        public function getHttpStatus(): int
        {
            return $this->httpStatus;
        }
    }
}

/**
 * Enable or read testable mode. In testable mode the envelope functions
 * return the encoded payload instead of echoing and exiting, and send no headers.
 */
function envelope_test_mode(?bool $enable = null): bool
{
    static $mode = false;
    if ($enable !== null) {
        $mode = $enable;
    }
    return $mode;
}

/** State of the most recent response: ['status' => int, 'body' => string]. */
function envelope_last_response(?array $set = null): ?array
{
    static $last = null;
    if ($set !== null) {
        $last = $set;
    }
    return $last;
}

/** Encode, set headers/status, then echo+exit (or return the payload in testable mode). */
function envelope_emit(int $httpStatus, array $body)
{
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
    $json = json_encode($body, $flags);
    if ($json === false) {
        // Unencodable data (e.g. invalid UTF-8): log detail, answer generically.
        error_log('envelope: json_encode failed: ' . json_last_error_msg());
        $httpStatus = 500;
        $json = '{"ok":false,"error":"Internal server error"}';
    }

    envelope_last_response(['status' => $httpStatus, 'body' => $json]);

    if (envelope_test_mode()) {
        return $json;
    }

    if (!headers_sent()) {
        http_response_code($httpStatus);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo $json;
    exit;
}

/** Respond 200 with { ok: true, data }. Exits unless in testable mode. */
function envelope_success($data)
{
    return envelope_emit(200, ['ok' => true, 'data' => $data]);
}

/** Respond with { ok: false, error } and the given 4xx/5xx status. Exits unless in testable mode. */
function envelope_error(int $httpStatus, string $message, ?string $code = null)
{
    if ($httpStatus < 400 || $httpStatus > 599) {
        $httpStatus = 500;
    }
    $body = ['ok' => false, 'error' => $message];
    if ($code !== null) {
        $body['code'] = $code; // optional stable machine-readable code
    }
    return envelope_emit($httpStatus, $body);
}

/** Return the active user id or throw ApiError(401). */
function envelope_require_user(?int $userId): int
{
    if ($userId === null) {
        throw new ApiError(401, 'Please log in to continue');
    }
    return $userId;
}

/**
 * Run an endpoint body under the shared top-level handler.
 * ApiError maps to its status and message; any other Throwable is logged
 * server-side and answered with a generic 500.
 *
 * In testable mode, returns the encoded payload of the response produced.
 */
function envelope_handle(callable $endpoint)
{
    envelope_last_response(['status' => 0, 'body' => '']);
    try {
        $result = $endpoint();
        if (envelope_test_mode()) {
            $last = envelope_last_response();
            return $last !== null && $last['status'] !== 0 ? $last['body'] : $result;
        }
        return $result;
    } catch (ApiError $e) {
        $code = method_exists($e, 'getErrorCode') ? $e->getErrorCode() : null;
        return envelope_error($e->getHttpStatus(), $e->getMessage(), is_string($code) ? $code : null);
    } catch (Throwable $e) {
        require_once __DIR__ . '/app_log.php';
        error_log(sprintf(
            'Unhandled %s: %s in %s:%d',
            get_class($e),
            app_log_scrub_string(mb_substr($e->getMessage(), 0, 500, 'UTF-8')),
            envelope_relative_path($e->getFile()),
            $e->getLine()
        ));
        envelope_log_unhandled($e);
        return envelope_error(500, 'Internal server error');
    } finally {
        // Everything this request logged becomes one line in logs/log.txt.
        if (function_exists('app_log_flush')) {
            app_log_flush();
        }
    }
}

/** Path relative to the project root, forward slashes. */
function envelope_relative_path(string $path): string
{
    $root = str_replace('\\', '/', dirname(__DIR__, 2)) . '/';
    $p = str_replace('\\', '/', $path);
    return str_starts_with($p, $root) ? substr($p, strlen($root)) : basename($p);
}

/**
 * Write an unexpected exception to the application log (logs/log.txt).
 * Logs class, message (max 500 chars), file, line, action and a 5-frame trace.
 * Never logs request bodies, cookies, session data or config. Never throws.
 */
function envelope_log_unhandled(Throwable $e): void
{
    try {
        if (!function_exists('app_log')) {
            require_once __DIR__ . '/app_log.php';
        }
        $action = isset($_GET['action']) && is_string($_GET['action'])
            ? mb_substr($_GET['action'], 0, 40, 'UTF-8')
            : null;
        $trace = [];
        foreach (array_slice($e->getTrace(), 0, 5) as $frame) {
            $trace[] = (isset($frame['file']) ? envelope_relative_path((string) $frame['file']) : '[internal]')
                . ':' . (int) ($frame['line'] ?? 0);
        }
        app_log('api', 'unhandled_exception', [
            'class' => get_class($e),
            'message' => mb_substr($e->getMessage(), 0, 500, 'UTF-8'),
            'file' => envelope_relative_path($e->getFile()),
            'line' => $e->getLine(),
            'action' => $action,
            'trace' => $trace,
        ]);
    } catch (Throwable) {
        // logging must never break the response
    }
}
