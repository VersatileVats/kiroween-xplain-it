<?php
declare(strict_types=1);

/**
 * Scene illustration service: generates, stores and records ONE scene image per call.
 * Never touches credits, wallets or the ledger. Gemini is called before any row lock.
 */

require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/gemini_client.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/search_service.php';
require_once __DIR__ . '/generator_service.php';
require_once __DIR__ . '/db.php';

const SCENE_IMAGE_USER_LIMIT = 12;
const SCENE_IMAGE_USER_WINDOW = 60;
const SCENE_IMAGE_VERSION_WINDOW = 2592000; // 30 days
const SCENE_IMAGE_VERSION_EXTRA = 2;
const SCENE_IMAGE_STATUSES = ['ok', 'existing', 'recovered', 'disabled', 'unavailable', 'rate_limited', 'invalid_response', 'no_prompt', 'limit_reached'];

/** True when illustrations are switched on and a Gemini key is configured. */
function scene_image_available(): bool
{
    return config_scene_images_enabled() && config_gemini_api_key() !== null;
}

/**
 * A paid image is never deleted once Gemini returned it (this file has no delete call).
 *
 * @param ?callable $pdoFactory returns a NEW PDO connection (default db_connect_new); tests inject their own
 * @return array{status:string, image_url:?string, scene_index:int, reason:?string}
 * @throws ApiError 400 invalid input, 404 not found / not allowed, 429 Member rate limit
 */
function scene_image_run(PDO $pdo, int $userId, array $body, ?callable $transport = null, ?string $webRoot = null, ?callable $pdoFactory = null): array
{
    $started = microtime(true);
    $ctx = ['user' => $userId];
    $log = static function (string $event, array $extra = []) use (&$ctx): void {
        app_log('scene_image', $event, $ctx + $extra);
    };

    // 1. Input
    try {
        $id = validation_strict_int($body['id'] ?? null, 'id');
        $version = validation_strict_int($body['version_number'] ?? null, 'version_number');
        $index = validation_strict_int($body['scene_index'] ?? null, 'scene_index');
        if ($id < 1 || $version < 1 || $index < 0) {
            throw new ApiError(400, 'Invalid id, version_number or scene_index');
        }
    } catch (Throwable $e) {
        $log('rejected', ['http' => $e instanceof ApiError ? $e->getCode() : 0, 'reason' => 'invalid_input']);
        throw $e;
    }
    $ctx += ['explainer' => $id, 'version' => $version, 'scene' => $index];
    $log('request', []);

    // 2. Ownership and latest version (uniform 404)
    $notFound = static fn(): ApiError => new ApiError(404, 'Explainer not found');
    try {
        $info = media_require_owned_uploadable($pdo, $userId, $id);
    } catch (Throwable $e) {
        $log('rejected', ['http' => $e instanceof ApiError ? $e->getCode() : 0, 'reason' => 'not_owned_or_not_uploadable']);
        throw $e;
    }
    if ($info['version_number'] !== $version) {
        $log('rejected', ['http' => 404, 'reason' => 'stale_version', 'latest' => $info['version_number']]);
        throw $notFound();
    }

    // 3. Stored scenes
    $result = static function (string $status, ?string $url = null, ?string $reason = null) use ($index, $log, $started): array {
        $log('final', [
            'status' => $status,
            'image_url' => $url,
            'reason' => $reason,
            'ms' => (int) round((microtime(true) - $started) * 1000),
        ]);
        return [
            'status' => $status,
            'image_url' => $url,
            'scene_index' => $index,
            'reason' => $reason,
        ];
    };

    $stmt = $pdo->prepare('SELECT scenes_json FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = ?');
    $stmt->execute([$id, $version]);
    $raw = $stmt->fetchColumn();
    $stmt->closeCursor();

    $scenes = null;
    if (is_string($raw) && $raw !== '') {
        try {
            $scenes = generator_validate_scenes(json_decode($raw, true), SCENES_MODE_STORED);
        } catch (Throwable $e) {
            $scenes = null;
        }
    }
    if ($scenes === null) {
        return $result('unavailable', null, scene_image_reason('scenes_invalid'));
    }
    $count = count($scenes);
    if ($index >= $count) {
        $log('rejected', ['http' => 404, 'reason' => 'scene_out_of_range', 'scene_count' => $count]);
        throw $notFound();
    }
    $scene = $scenes[$index];

    // 4. existing
    if (is_string($scene['image_url'] ?? null) && $scene['image_url'] !== '') {
        return $result('existing', $scene['image_url']);
    }
    // 5. Slug from the database row (never client input); must be a valid folder name
    $slugStmt = $pdo->prepare('SELECT slug FROM xit_explainers WHERE id = ? AND creator_user_id = ?');
    $slugStmt->execute([$id, $userId]);
    $slug = $slugStmt->fetchColumn();
    $slugStmt->closeCursor();
    if (!is_string($slug) || !media_scene_slug_valid($slug)) {
        return $result('unavailable', null, scene_image_reason('slug_invalid'));
    }
    // 6. Recovery: attach an existing valid file before disabled/no_prompt checks, rate limits or Gemini.
    $found = media_find_scene_image($slug, $version, $index + 1, $webRoot);
    if ($found !== null) {
        $log('recovery_found', ['path' => $found]);
        $factory = $pdoFactory ?? 'db_connect_new';
        $conn = $pdo;
        $failure = null;
        $retried = false;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $r = scene_image_persist($conn, $id, $version, $index, $found);
                $log('recovery_persist', ['attempt' => $attempt, 'commit' => true, 'persist_status' => $r['status']]);
                return $result($r['status'] === 'ok' ? 'recovered' : 'existing', $r['url']);
            } catch (Throwable $e) {
                $failure = $e;
                $log('recovery_persist', [
                    'attempt' => $attempt,
                    'error' => get_class($e),
                    'code' => (string) $e->getCode(),
                    'message' => $e->getMessage(),
                ]);
                if ($attempt === 1 && scene_image_is_connection_error($e)) {
                    $retried = true;
                    try {
                        $conn = $factory();
                        $log('db_reconnect', ['phase' => 'recovery']);
                    } catch (Throwable $e2) {
                        $failure = $e2;
                        $log('db_reconnect_failed', ['phase' => 'recovery', 'error' => get_class($e2), 'message' => $e2->getMessage()]);
                        break;
                    }
                    continue;
                }
                break;
            }
        }
        if ($failure !== null && ($retried || scene_image_is_connection_error($failure))) {
            return $result('unavailable', null, scene_image_reason('db_write_failed', $failure));
        }
        $log('recovery_fallthrough', []);
        // otherwise continue to the normal path
    }
    // 6b. disabled
    if (!scene_image_available()) {
        return $result('disabled', null, scene_image_reason('disabled'));
    }
    // 6c. no_prompt
    $prompt = $scene['image_prompt'] ?? null;
    if (!is_string($prompt) || trim($prompt) === '') {
        return $result('no_prompt', null, scene_image_reason('no_prompt'));
    }    // 7. Member rate limit
    if (!rate_limit_take($pdo, 'img:u:' . $userId, SCENE_IMAGE_USER_LIMIT, SCENE_IMAGE_USER_WINDOW)) {
        $log('rate_limit', ['scope' => 'user', 'http' => 429]);
        throw new ApiError(429, 'Too many illustration requests, try again shortly');
    }
    // 8. Per-version cap
    if (!rate_limit_take($pdo, 'img:v:' . $id . ':' . $version, $count + SCENE_IMAGE_VERSION_EXTRA, SCENE_IMAGE_VERSION_WINDOW)) {
        $log('rate_limit', ['scope' => 'version', 'cap' => $count + SCENE_IMAGE_VERSION_EXTRA]);
        return $result('limit_reached', null, scene_image_reason('limit_reached'));
    }

    // 9. Gemini call (no lock held)
    $log('gemini_call', ['prompt' => $prompt]);
    $geminiStart = microtime(true);
    $img = gemini_generate_image($prompt, $transport);
    $log('gemini_result', [
        'ok' => (bool) $img['ok'],
        'status' => (string) $img['status'],
        'http' => (int) ($img['http_status'] ?? 0),
        'mime' => $img['mime'] ?? null,
        'size' => is_string($img['bytes'] ?? null) ? strlen($img['bytes']) : 0,
        'ms' => (int) ($img['ms'] ?? round((microtime(true) - $geminiStart) * 1000)),
    ]);
    if (!$img['ok'] || !is_string($img['bytes'])) {
        $status = (string) $img['status'];
        if ($status === 'skipped') {
            $status = 'disabled';
        } elseif (!in_array($status, SCENE_IMAGE_STATUSES, true) || $status === 'ok') {
            $status = 'unavailable';
        }
        return $result($status, null, scene_image_reason('gemini_' . $status));
    }

    // 10. Validate
    try {
        $ext = media_validate_scene_image((string) $img['mime'], $img['bytes'], config_scene_image_max_bytes());
        $log('validation', ['ok' => true, 'ext' => $ext]);
    } catch (InvalidArgumentException $e) {
        $log('validation', ['ok' => false, 'mime' => (string) $img['mime'], 'size' => strlen($img['bytes']), 'message' => $e->getMessage()]);
        return $result('invalid_response', null, scene_image_reason('invalid_image'));
    }

    // 11. Store
    try {
        $path = media_store_scene_image($img['bytes'], $ext, $slug, $version, $index + 1, $webRoot);
        $log('stored', ['path' => $path]);
    } catch (Throwable $e) {
        $log('store_failed', ['error' => get_class($e), 'message' => $e->getMessage()]);
        // The message is already path-stripped by media_store_scene_image; cap the detail so the reason stays short.
        $detail = trim(substr(preg_replace('/[\r\n\t]+/', ' ', $e->getMessage()) ?? '', 0, 100));
        $reason = scene_image_reason('store_failed') . ($detail !== '' ? ': ' . $detail : '');
        return $result('unavailable', null, substr($reason, 0, 160));
    }

    // 12. Persist. The paid file at $path is NEVER deleted from here on.
    $factory = $pdoFactory ?? 'db_connect_new';

    // 12a. Connection check: the link may have died during the Gemini wait.
    $conn = $pdo;
    try {
        $conn->query('SELECT 1')->closeCursor();
        $log('db_check', ['ok' => true]);
    } catch (Throwable $e) {
        $log('db_check', ['ok' => false, 'error' => get_class($e), 'code' => (string) $e->getCode(), 'message' => $e->getMessage()]);
        try {
            $conn = $factory();
            $log('db_reconnect', ['ok' => true]);
        } catch (Throwable $e2) {
            $log('db_reconnect', ['ok' => false, 'error' => get_class($e2), 'code' => (string) $e2->getCode(), 'message' => $e2->getMessage()]);
            return $result('unavailable', null, scene_image_reason('db_write_failed', $e2));
        }
    }

    // 12b. At most two attempts; the second only after a connection-class error, on a new connection.
    $last = null;
    for ($attempt = 1; $attempt <= 2; $attempt++) {
        try {
            $r = scene_image_persist($conn, $id, $version, $index, $path);
            $log('db_write_attempt', ['attempt' => $attempt, 'commit' => $r['status'] === 'ok', 'persist_status' => $r['status']]);
            return $result($r['status'], $r['url']); // 'existing' = lost race: winner's URL, our file stays
        } catch (Throwable $e) {
            $last = $e;
            $log('db_write_attempt', [
                'attempt' => $attempt,
                'commit' => false,
                'error' => get_class($e),
                'code' => (string) $e->getCode(),
                'message' => $e->getMessage(),
                'connection_error' => scene_image_is_connection_error($e),
            ]);
            if ($attempt === 1 && scene_image_is_connection_error($e)) {
                try {
                    $conn = $factory();
                    $log('db_reconnect', ['ok' => true, 'phase' => 'write_retry']);
                } catch (Throwable $e2) {
                    $log('db_reconnect', ['ok' => false, 'phase' => 'write_retry', 'error' => get_class($e2), 'message' => $e2->getMessage()]);
                    $last = $e2;
                    break;
                }
                continue;
            }
            break;
        }
    }
    return $result('unavailable', null, scene_image_reason('db_write_failed', $last));
}

/**
 * Write image_url into one scene under a row lock. Never deletes files.
 * @return array{status:string, url:string} status 'ok', or 'existing' when the scene already has an image (url = winner's)
 * @throws Throwable on any failure (transaction rolled back)
 */
function scene_image_persist(PDO $pdo, int $id, int $version, int $index, string $path): array
{
    $pdo->beginTransaction();
    try {
        $sel = $pdo->prepare(
            'SELECT scenes_json FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = ? FOR UPDATE'
        );
        $sel->execute([$id, $version]);
        $current = $sel->fetchColumn();
        $sel->closeCursor();

        $fresh = is_string($current) && $current !== ''
            ? generator_validate_scenes(json_decode($current, true), SCENES_MODE_STORED)
            : null;
        if ($fresh === null || !isset($fresh[$index])) {
            throw new RuntimeException('scenes_invalid');
        }
        $already = $fresh[$index]['image_url'] ?? null;
        if (is_string($already) && $already !== '') {
            $pdo->rollBack();
            return ['status' => 'existing', 'url' => $already];
        }

        $fresh[$index]['image_url'] = $path;
        $fresh = generator_validate_scenes($fresh, SCENES_MODE_STORED);
        $pdo->prepare('UPDATE xit_explainer_versions SET scenes_json = ? WHERE explainer_id = ? AND version_number = ?')
            ->execute([
                json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $id,
                $version,
            ]);
        $pdo->commit();
        return ['status' => 'ok', 'url' => $path];
    } catch (Throwable $e) {
        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (Throwable $ignored) {
            // a dead connection cannot roll back; the original error matters
        }
        throw $e;
    }
}

/** True for MySQL "server has gone away" / "lost connection" class failures. */
function scene_image_is_connection_error(Throwable $e): bool
{
    if (!$e instanceof PDOException) {
        return false;
    }
    $driver = isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : 0;
    if (in_array($driver, [2006, 2013, 2055], true)) {
        return true;
    }
    if (in_array($driver === 0 ? (string) $e->getCode() : '', ['2006', '2013', '2055'], true)) {
        return true;
    }
    if ((string) ($e->errorInfo[0] ?? $e->getCode()) === '08S01') {
        return true;
    }
    return stripos($e->getMessage(), 'server has gone away') !== false
        || stripos($e->getMessage(), 'Lost connection') !== false;
}

/**
 * Short, safe reason string: a category, plus for exceptions only the class and
 * SQLSTATE/driver code (never the message, which may hold paths or SQL). Max 160 chars.
 */
function scene_image_reason(string $category, ?Throwable $e = null): string
{
    $reason = $category;
    if ($e !== null) {
        $parts = [get_class($e)];
        if ($e instanceof PDOException) {
            if (isset($e->errorInfo[0]) && is_string($e->errorInfo[0]) && $e->errorInfo[0] !== '') {
                $parts[] = $e->errorInfo[0];
            }
            if (isset($e->errorInfo[1])) {
                $parts[] = (string) $e->errorInfo[1];
            } elseif ((string) $e->getCode() !== '' && (string) $e->getCode() !== '0') {
                $parts[] = (string) $e->getCode();
            }
        } elseif ($e->getCode() !== 0) {
            $parts[] = (string) $e->getCode();
        }
        $reason .= ': ' . implode(' ', $parts);
    }
    return substr($reason, 0, 160);
}
