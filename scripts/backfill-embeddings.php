<?php

declare(strict_types=1);

/**
 * Embeds published explainers that have no stored embedding.
 *
 * Usage: php scripts/backfill-embeddings.php [--force] [--limit=N] [--pause-ms=N]
 *   --force        re-embed explainers that already have an embedding
 *   --limit=N      process at most N explainers
 *   --pause-ms=N   delay between Gemini calls in milliseconds (default 300)
 *
 * CLI only. Prints processed/failed/skipped counts and never the API key.
 * Requiring this file has no side effects; run it directly to execute.
 */

// Never run (or touch the DB / Gemini) outside the command line.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/lib/db.php';
require_once __DIR__ . '/../api/lib/gemini_client.php';
require_once __DIR__ . '/../api/lib/embedding_service.php';

/**
 * Parses CLI arguments (without the script name).
 *
 * @param list<string> $args
 * @return array{force:bool,limit:?int,pause_ms:int}|array{error:string}
 */
function backfill_parse_args(array $args): array
{
    $opts = ['force' => false, 'limit' => null, 'pause_ms' => 300];
    foreach ($args as $arg) {
        if ($arg === '--force') {
            $opts['force'] = true;
        } elseif (preg_match('/^--limit=(\d+)$/', $arg, $m) === 1) {
            $opts['limit'] = (int) $m[1];
        } elseif (preg_match('/^--pause-ms=(\d+)$/', $arg, $m) === 1) {
            $opts['pause_ms'] = min((int) $m[1], 60000);
        } else {
            return ['error' => 'Unknown or invalid option: ' . $arg];
        }
    }
    return $opts;
}

/**
 * Script entry point, injectable for tests.
 *
 * @param list<string> $argv        full argv including the script name
 * @param ?callable    $pdoFactory  fn(): PDO; defaults to db()
 * @param ?callable    $transport   Gemini transport override
 * @param ?callable    $out         fn(string $line): void; defaults to STDOUT
 * @param ?string      $sapi        defaults to PHP_SAPI
 * @param ?callable    $sleep       fn(int $ms): void; defaults to usleep
 * @return int exit code
 */
function backfill_embeddings_main(
    array $argv,
    ?callable $pdoFactory = null,
    ?callable $transport = null,
    ?callable $out = null,
    ?string $sapi = null,
    ?callable $sleep = null
): int {
    if (($sapi ?? PHP_SAPI) !== 'cli') {
        return 1; // before any DB or Gemini access
    }
    $out ??= static function (string $line): void {
        fwrite(STDOUT, $line . PHP_EOL);
    };
    $sleep ??= static function (int $ms): void {
        usleep($ms * 1000);
    };

    $opts = backfill_parse_args(array_slice($argv, 1));
    if (isset($opts['error'])) {
        $out($opts['error']);
        $out('Usage: php scripts/backfill-embeddings.php [--force] [--limit=N] [--pause-ms=N]');
        return 2;
    }

    try {
        $pdo = $pdoFactory !== null ? $pdoFactory() : db();
        $pause = $opts['pause_ms'];
        $progress = static function (int $id, bool $ok) use ($pause, $sleep): void {
            if ($pause > 0) {
                $sleep($pause);
            }
        };
        $r = embedding_backfill($pdo, $opts['force'], $opts['limit'], $transport, $progress);
    } catch (Throwable $e) {
        $out('Backfill aborted: ' . get_class($e));
        return 1;
    }

    $out(sprintf('processed=%d failed=%d skipped=%d', $r['processed'], $r['failed'], $r['skipped']));
    return $r['failed'] > 0 ? 1 : 0;
}

// Run only when invoked directly (not when required by tests).
if (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    exit(backfill_embeddings_main($_SERVER['argv'] ?? []));
}
