<?php

declare(strict_types=1);

/**
 * Worker process for CreditConcurrencyTest (not a test itself).
 *
 * Usage: php CreditConcurrencyWorker.php <userId> <debitAmount> <startFile>
 * DB settings come from TEST_DB_DSN / TEST_DB_USER / TEST_DB_PASS.
 * Opens its own PDO connection, waits until <startFile> exists (so all workers
 * fire together), attempts one debit through credit_apply(), prints one JSON line.
 */

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/credit_service.php';

$userId = (int) ($argv[1] ?? 0);
$amount = (int) ($argv[2] ?? 0);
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
        credit_apply($pdo, $userId, -$amount, 'adjustment', 'concurrency_test', null, null);
        echo json_encode(['result' => 'committed']), "\n";
    } catch (InsufficientCreditsError $e) {
        echo json_encode(['result' => 'insufficient']), "\n";
    }
} catch (Throwable $e) {
    echo json_encode(['result' => 'error', 'message' => $e->getMessage()]), "\n";
    exit(1);
}
