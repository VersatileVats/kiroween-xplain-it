<?php

declare(strict_types=1);

/**
 * CLI harness for router.php tests: php router_harness.php <raw-request-uri>
 * Runs the router once for that URI and prints one JSON line:
 * {"returned": "false"|"true"|"none", "status": int, "body": base64}.
 * "false" means the router handed the request to the built-in server (static file).
 */

$uri = (string) ($argv[1] ?? '/');
$_SERVER['REQUEST_URI'] = $uri;
$_SERVER['REQUEST_METHOD'] = 'GET';

$returned = 'none';
ob_start();
register_shutdown_function(static function () use (&$returned): void {
    $body = (string) ob_get_clean();
    $status = http_response_code();
    echo json_encode([
        'returned' => $returned,
        'status' => is_int($status) ? $status : 200,
        'body' => base64_encode($body),
    ]), "\n";
});

$result = include dirname(__DIR__, 2) . '/router.php';
$returned = $result === false ? 'false' : 'true';
