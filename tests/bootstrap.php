<?php

declare(strict_types=1);

/*
 * TEST COMMANDS (run from the repo root)
 *   composer test        Full default suite. Needs a MySQL test database (see below);
 *                        the run aborts with a message naming the missing setting if it
 *                        is not configured. The `live` group is excluded.
 *   composer test:nodb   Everything that needs no database (--exclude-group db,live).
 *                        Explicit opt-out: DB tests are never skipped silently.
 *   composer test:live   Optional live Gemini call (--group live). Needs GEMINI_API_KEY,
 *                        no database. Without a key the live test is skipped.
 *
 * TEST DATABASE ENVIRONMENT VARIABLES
 *   TEST_DB_DSN   PDO DSN, e.g. mysql:host=127.0.0.1;dbname=xplain_test;charset=utf8mb4
 *   TEST_DB_USER  Database user (optional if the DSN needs none)
 *   TEST_DB_PASS  Database password (optional)
 *
 * THE `_test` RULE
 *   The database name in TEST_DB_DSN (and the connected DATABASE()) must end in `_test`.
 *   Anything else aborts the run, so tests can never touch a real database.
 *   This file imports sql/schema.sql and sql/seed.sql into the test database on each run
 *   (both are idempotent). Requires the pdo_mysql PHP extension.
 *
 * GEMINI IN TESTS
 *   Unless `--group live` is selected, GEMINI_API_KEY and local config files are ignored,
 *   so the default run makes no network calls.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/support/db_guard.php';

// Shared helpers under api/lib/ are plain function files; tests require them
// explicitly (e.g. require_once __DIR__ . '/../api/lib/validation.php').

// Spec 03 (collab + activity) files may not exist yet while earlier tasks run, so
// load them only when present. require_once keeps tests' own requires harmless.
// Eris (giorgiosironi/eris, require-dev) is loaded by vendor/autoload.php above.
foreach (['activity_service.php', 'collab_service.php', 'email_templates.php', 'reaction_service.php'] as $__lib) {
    $__path = __DIR__ . '/../api/lib/' . $__lib;
    if (is_file($__path)) {
        require_once $__path;
    }
}
unset($__lib, $__path);

/** Print a clear failure message and abort the whole PHPUnit run (exit code 1). */
function test_bootstrap_fail(string $message): void
{
    fwrite(STDERR, "\n[tests/bootstrap.php] TEST RUN ABORTED: " . $message . "\n"
        . "  Database tests are never skipped silently (Requirement 22.5).\n"
        . "  To run only the tests that need no database: composer test:nodb\n\n");
    exit(1);
}

// Keep test runs out of the real logs/ folder (log.txt and access.log).
putenv('APP_LOG_PATH=' . sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_it_test_logs' . DIRECTORY_SEPARATOR . 'log.txt');
$argv = isset($_SERVER['argv']) && is_array($_SERVER['argv']) ? $_SERVER['argv'] : [];

// ---------------------------------------------------------------------------
// Gemini: no network in the default run (Requirements 18.5, 22.8).
// Unless the optional `live` group is explicitly selected, drop any real key so
// every Gemini-dependent path takes the "no key => skipped" branch or the
// stubbed transport that each test supplies itself.
// ---------------------------------------------------------------------------
if (!test_run_selects_live($argv)) {
    putenv('GEMINI_API_KEY');
    unset($_ENV['GEMINI_API_KEY'], $_SERVER['GEMINI_API_KEY']);
    $GLOBALS['__config_paths'] = []; // ignore .env / config.local.php during tests
}

// ---------------------------------------------------------------------------
// Test database: guard, connect, import schema.sql + seed.sql (Requirements 22.4-22.6).
// ---------------------------------------------------------------------------
if (test_run_needs_database($argv)) {
    $dsn = getenv('TEST_DB_DSN');
    if ($dsn === false || trim($dsn) === '') {
        test_bootstrap_fail(
            "connection setting TEST_DB_DSN is missing. Set it to the test database, e.g.\n"
            . "    TEST_DB_DSN=\"mysql:host=127.0.0.1;dbname=xplain_test;charset=utf8mb4\"\n"
            . "  (plus TEST_DB_USER and TEST_DB_PASS if needed)."
        );
    }

    $dbName = test_db_dsn_dbname($dsn);
    if ($dbName === null || !test_db_name_allowed($dbName)) {
        test_bootstrap_fail(
            'refusing to run database tests: the database name in TEST_DB_DSN ('
            . ($dbName ?? '<none>') . ") must end in '_test'."
        );
    }

    if (!extension_loaded('pdo_mysql')) {
        test_bootstrap_fail(
            'the PHP extension pdo_mysql is not loaded, so the test database configured in TEST_DB_DSN cannot be reached.'
        );
    }

    $user = getenv('TEST_DB_USER');
    $pass = getenv('TEST_DB_PASS');
    try {
        $pdo = new PDO($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } catch (Throwable $e) {
        test_bootstrap_fail(
            'test database is unreachable. Check the connection settings TEST_DB_DSN, TEST_DB_USER and TEST_DB_PASS. '
            . 'Driver message: ' . $e->getMessage()
        );
    }

    // Defence in depth: confirm the server really is on a *_test database.
    $actual = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    if (!test_db_name_allowed($actual)) {
        test_bootstrap_fail("connected database '" . $actual . "' does not end in '_test'.");
    }

    // schema.sql is IF NOT EXISTS and seed.sql is idempotent (Requirements 20.4, 20.6),
    // so importing on every run is safe and keeps the DB in the documented state.
    foreach (['schema.sql', 'seed.sql'] as $file) {
        $path = __DIR__ . '/../sql/' . $file;
        $sql = is_file($path) ? file_get_contents($path) : false;
        if ($sql === false) {
            test_bootstrap_fail('cannot read sql/' . $file . ' for import into the test database.');
        }
        try {
            foreach (test_sql_split($sql) as $stmt) {
                $pdo->exec($stmt);
            }
        } catch (Throwable $e) {
            test_bootstrap_fail('importing sql/' . $file . ' into the test database failed: ' . $e->getMessage());
        }
    }
    unset($pdo);
}
