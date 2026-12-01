<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

/**
 * Opens a new PDO connection on every call and never returns the shared one.
 *
 * Missing DB config keys raise ConfigError (key name only, never a value).
 * Connection failures are logged server-side and rethrown as a generic
 * RuntimeException so no DSN or credentials reach a client.
 */
function db_connect_new(): PDO
{
    $host = config_db_host();
    $name = config_require('DB_NAME');
    $user = config_require('DB_USER');
    $pass = config_get('DB_PASS', '') ?? '';
    $port = config_get('DB_PORT');

    $dsn = 'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4';
    if ($port !== null && trim($port) !== '') {
        $dsn .= ';port=' . (int) $port;
    }

    try {
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    } catch (PDOException $e) {
        error_log('db: connection failed: ' . $e->getMessage());
        throw new RuntimeException('Database connection failed');
    }
}

/**
 * Lazily constructed shared PDO connection (one db_connect_new() call, cached).
 */
function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $pdo = db_connect_new();

    return $pdo;
}
