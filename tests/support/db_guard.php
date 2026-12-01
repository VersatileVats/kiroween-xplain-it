<?php

declare(strict_types=1);

/**
 * Pure helpers for the test bootstrap (no I/O, no database, no globals).
 * Covered by tests/DbGuardTest.php.
 */

/** True only when the database name ends in `_test` (and has something before it). */
function test_db_name_allowed(string $name): bool
{
    return strlen($name) > 5 && substr($name, -5) === '_test';
}

/** Extract `dbname` from a PDO DSN such as `mysql:host=x;dbname=y;charset=utf8mb4`. Null when absent. */
function test_db_dsn_dbname(string $dsn): ?string
{
    $pos = strpos($dsn, ':');
    $params = $pos === false ? $dsn : substr($dsn, $pos + 1);
    foreach (explode(';', $params) as $pair) {
        $eq = strpos($pair, '=');
        if ($eq === false) {
            continue;
        }
        if (strtolower(trim(substr($pair, 0, $eq))) === 'dbname') {
            $v = trim(substr($pair, $eq + 1));
            return $v === '' ? null : $v;
        }
    }
    return null;
}

/**
 * Group names given to a PHPUnit CLI option (`--group a,b`, `--group=a`, `--exclude-group db`).
 *
 * @param string[] $argv
 * @return string[]
 */
function test_cli_group_option(array $argv, string $option): array
{
    $groups = [];
    $n = count($argv);
    for ($i = 0; $i < $n; $i++) {
        $arg = (string) $argv[$i];
        $value = null;
        if ($arg === $option) {
            $value = (string) ($argv[$i + 1] ?? '');
        } elseif (strncmp($arg, $option . '=', strlen($option) + 1) === 0) {
            $value = substr($arg, strlen($option) + 1);
        }
        if ($value !== null) {
            foreach (explode(',', $value) as $g) {
                $g = trim($g);
                if ($g !== '') {
                    $groups[] = $g;
                }
            }
        }
    }
    return $groups;
}

/**
 * Whether this run needs the test database: yes unless the `db` group is excluded
 * (`--exclude-group db`) or a `--group` selection is made that does not include `db`.
 *
 * @param string[] $argv
 */
function test_run_needs_database(array $argv): bool
{
    if (in_array('db', test_cli_group_option($argv, '--exclude-group'), true)) {
        return false;
    }
    $selected = test_cli_group_option($argv, '--group');
    return $selected === [] || in_array('db', $selected, true);
}

/** Whether the optional live-call group was explicitly selected. @param string[] $argv */
function test_run_selects_live(array $argv): bool
{
    return in_array('live', test_cli_group_option($argv, '--group'), true);
}

/**
 * Split a SQL script into statements on top-level `;`, honouring '...', "...", `...`
 * quoting, `-- ` / `#` line comments and block comments. Comments are dropped.
 *
 * @return string[]
 */
function test_sql_split(string $sql): array
{
    $stmts = [];
    $cur = '';
    $len = strlen($sql);
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        $next = $i + 1 < $len ? $sql[$i + 1] : '';
        if ($c === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
            $e = strpos($sql, "\n", $i);
            $i = $e === false ? $len : $e;
            $cur .= "\n";
            continue;
        }
        if ($c === '#') {
            $e = strpos($sql, "\n", $i);
            $i = $e === false ? $len : $e;
            $cur .= "\n";
            continue;
        }
        if ($c === '/' && $next === '*') {
            $e = strpos($sql, '*/', $i + 2);
            $i = $e === false ? $len : $e + 1;
            $cur .= ' ';
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $cur .= $c;
            for ($i++; $i < $len; $i++) {
                $d = $sql[$i];
                $cur .= $d;
                if ($d === '\\' && $c !== '`' && $i + 1 < $len) {
                    $cur .= $sql[++$i];
                } elseif ($d === $c) {
                    if ($i + 1 < $len && $sql[$i + 1] === $c) {
                        $cur .= $sql[++$i]; // doubled quote
                    } else {
                        break;
                    }
                }
            }
            continue;
        }
        if ($c === ';') {
            if (trim($cur) !== '') {
                $stmts[] = trim($cur);
            }
            $cur = '';
            continue;
        }
        $cur .= $c;
    }
    if (trim($cur) !== '') {
        $stmts[] = trim($cur);
    }
    return $stmts;
}
