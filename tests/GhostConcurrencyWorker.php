<?php

declare(strict_types=1);

/**
 * Worker process for GhostConcurrencyTest (not a test itself).
 *
 * Usage: php GhostConcurrencyWorker.php <userId> <sessionToken> <startFile>
 * DB settings come from TEST_DB_DSN / TEST_DB_USER / TEST_DB_PASS.
 * Opens its own PDO connection, waits until <startFile> exists (so all workers
 * fire together), calls ghost_finish() with a qualifying result and prints one
 * JSON line: {"result":"ok","reward_status":"..."} | {"result":"api_error",...} | {"result":"error",...}.
 */

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/ghost_service.php';

$userId = (int) ($argv[1] ?? 0);
$token  = (string) ($argv[2] ?? '');
$start  = (string) ($argv[3] ?? '');

try {
    $user = getenv('TEST_DB_USER');
    $pass = getenv('TEST_DB_PASS');
    $pdo = new PDO((string) getenv('TEST_DB_DSN'), $user === false ? null : $user, $pass === false ? null : $pass, [
        PDO::ATTR_ERRMODE          => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $deadline = microtime(true) + 20;
    while (!file_exists($start)) {
        if (microtime(true) > $deadline) {
            echo json_encode(['result' => 'error', 'message' => 'start timeout']), "\n";
            exit(1);
        }
        usleep(500);
    }

    try {
        // 100 points from 10 busts and no misses, valid for a session that started 60 seconds ago.
        $out = ghost_finish($pdo, $userId, $token, 100, 10, 0, 4);
        echo json_encode(['result' => 'ok', 'reward_status' => (string) ($out['reward']['status'] ?? '')]), "\n";
    } catch (ApiError $e) {
        echo json_encode(['result' => 'api_error', 'message' => $e->getMessage()]), "\n";
    }
} catch (Throwable $e) {
    echo json_encode(['result' => 'error', 'message' => $e->getMessage()]), "\n";
    exit(1);
}
