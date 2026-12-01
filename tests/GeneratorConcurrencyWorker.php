<?php

declare(strict_types=1);

/**
 * Worker process for GeneratorConcurrencyTest (not a test itself).
 *
 * Usage: php GeneratorConcurrencyWorker.php <userId> <startFile> <workerIndex>
 * DB settings come from TEST_DB_DSN / TEST_DB_USER / TEST_DB_PASS.
 * Opens its own PDO connection, waits for <startFile>, then calls generator_generate()
 * once with a fake Gemini text transport (no network) and prints one JSON line:
 * {"result":"committed"|"insufficient"|"error", ...}
 */

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

$userId = (int) ($argv[1] ?? 0);
$start  = (string) ($argv[2] ?? '');
$index  = (int) ($argv[3] ?? 0);

try {
    $GLOBALS['__config_paths'] = [];
    putenv('GEMINI_API_KEY=TEST-KEY-not-real');
    putenv('NARRATION_ENABLED=false');
    config_reset();

    $user = getenv('TEST_DB_USER');
    $pass = getenv('TEST_DB_PASS');
    $pdo = new PDO((string) getenv('TEST_DB_DSN'), $user === false ? null : $user, $pass === false ? null : $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Unique title and request id per worker so only the debit is contended.
    $title = 'Concurrent topic ' . bin2hex(random_bytes(6));
    $output = [
        'title'   => $title,
        'summary' => 'A short summary of the topic that is long enough.',
        'body'  => str_repeat('This is one sentence of the narration script. ', 8),
        'video_script' => str_repeat('This is one sentence of the narration script. ', 4),
        'scenes' => array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line of on-screen text.', 'items' => ['first', 'second'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'], range(0, 4)),
        'tags'    => ['alpha', 'beta', 'gamma'],
    ];
    $transport = static function () use ($output): array {
        // Small delay so every worker passes the balance pre-check before any debit commits.
        usleep(300000);
        $envelope = ['candidates' => [['content' => ['parts' => [['text' => json_encode($output)]]]]]];
        return ['status' => 200, 'body' => json_encode($envelope), 'error' => null];
    };

    $deadline = microtime(true) + 20;
    while (!file_exists($start)) {
        if (microtime(true) > $deadline) {
            echo json_encode(['result' => 'error', 'message' => 'start timeout']), "\n";
            exit(1);
        }
        usleep(500);
    }

    try {
        generator_generate($pdo, $userId, [
            'topic'      => $title,
            'lens'       => 'visual_analogy',
            'request_id' => bin2hex(random_bytes(12)) . $index,
        ], $transport);
        echo json_encode(['result' => 'committed']), "\n";
    } catch (ApiError $e) {
        if ($e->getCode() === 409 || $e->getMessage() === GENERATION_MSG_INSUFFICIENT) {
            echo json_encode(['result' => 'insufficient']), "\n";
        } else {
            echo json_encode(['result' => 'error', 'message' => $e->getMessage()]), "\n";
        }
    }
} catch (Throwable $e) {
    echo json_encode(['result' => 'error', 'message' => $e->getMessage()]), "\n";
    exit(1);
}
