<?php
declare(strict_types=1);

/**
 * SQL lint for phpMyAdmin-compatible import files (Requirements 20.1-20.4, 20.9).
 * Pure: no I/O. Comments and string/identifier literals are ignored.
 */

/**
 * Replace comments with a space and the contents of '...', "..." and `...`
 * literals with nothing (quotes kept), so keyword scans cannot false-positive.
 */
function sql_lint_strip(string $sql): string
{
    $out = '';
    $len = strlen($sql);
    $i = 0;
    while ($i < $len) {
        $c = $sql[$i];
        $n = $i + 1 < $len ? $sql[$i + 1] : '';

        if ($c === '/' && $n === '*') {
            $end = strpos($sql, '*/', $i + 2);
            $i = $end === false ? $len : $end + 2;
            $out .= ' ';
            continue;
        }
        if ($c === '#' || ($c === '-' && $n === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]) || ord($sql[$i + 2]) < 32))) {
            while ($i < $len && $sql[$i] !== "\n") {
                $i++;
            }
            $out .= ' ';
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $i++;
            while ($i < $len) {
                if ($sql[$i] === '\\' && $c !== '`') {
                    $i += 2;
                    continue;
                }
                if ($sql[$i] === $c) {
                    if ($i + 1 < $len && $sql[$i + 1] === $c) {
                        $i += 2; // doubled quote escape
                        continue;
                    }
                    break;
                }
                $i++;
            }
            $i++; // closing quote
            $out .= $c . $c;
            continue;
        }
        $out .= $c;
        $i++;
    }
    return $out;
}

/**
 * @return list<string> violation messages; empty when the SQL is clean
 */
function sql_lint(string $sqlText): array
{
    $clean = sql_lint_strip($sqlText);
    $violations = [];

    if (preg_match('/\bCREATE\s+DATABASE\b/i', $clean) === 1) {
        $violations[] = 'CREATE DATABASE is not allowed';
    }
    if (preg_match('/(?:\A|;)\s*USE\s/i', $clean) === 1) {
        $violations[] = 'USE statement is not allowed';
    }
    if (preg_match('/^[ \t]*DELIMITER\b/im', $clean) === 1) {
        $violations[] = 'DELIMITER is not allowed';
    }
    if (preg_match_all('/\bCREATE\s+(?:OR\s+REPLACE\s+)?(PROCEDURE|TRIGGER|EVENT)\b/i', $clean, $m) > 0) {
        foreach (array_unique(array_map('strtoupper', $m[1])) as $kind) {
            $violations[] = "CREATE $kind is not allowed";
        }
    }

    foreach (explode(';', $clean) as $stmt) {
        if (preg_match('/\bCREATE\s+(?:TEMPORARY\s+)?TABLE\b(.*)/is', $stmt, $t) !== 1) {
            continue;
        }
        $body = $t[1];
        $name = 'unknown';
        if (preg_match('/\A\s*(?:IF\s+NOT\s+EXISTS\s+)?(`{2}|[A-Za-z0-9_$.]+)/i', $body, $nm) === 1) {
            $name = $nm[1] === '``' ? '(quoted)' : $nm[1];
        }
        if (preg_match('/\A\s*IF\s+NOT\s+EXISTS\b/i', $body) !== 1) {
            $violations[] = "CREATE TABLE $name lacks IF NOT EXISTS";
        }
        if (preg_match('/\bENGINE\s*=\s*InnoDB\b/i', $body) !== 1) {
            $violations[] = "CREATE TABLE $name lacks ENGINE=InnoDB";
        }
        if (preg_match('/utf8mb4/i', $body) !== 1) {
            $violations[] = "CREATE TABLE $name lacks utf8mb4";
        }
    }

    return $violations;
}
