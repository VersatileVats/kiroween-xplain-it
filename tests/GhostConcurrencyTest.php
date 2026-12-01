<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/credit_service.php';
require_once __DIR__ . '/../api/lib/ghost_service.php';

/**
 * Feature: leaderboard-and-ghost-busters, Property 7: Concurrent payout reconciliation.
 *
 * **Validates: Requirements 5.3, 5.12**
 *
 * One Member holds several open Ghost_Sessions, each already old enough that the same
 * qualifying result (score 100) is valid for all of them. Each ghost_finish() runs in its
 * own PHP process (tests/GhostConcurrencyWorker.php) with its own PDO connection, released
 * together by a start-file barrier. At most one quest_reward may be paid, and the wallet
 * balance must equal the sum of the Member's ledger rows. Uses committed data; rows are
 * deleted in tearDown(). Fails (never skips) when TEST_DB_DSN is unset.
 */
#[Group('db')]
final class GhostConcurrencyTest extends TestCase
{
    private const START_BALANCE = 50;

    private ?PDO $pdo = null;
    /** @var list<int> */
    private array $userIds = [];
    /** @var list<string> */
    private array $tmpFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $dsn = getenv('TEST_DB_DSN');
        if ($dsn === false || $dsn === '') {
            $this->fail('TEST_DB_DSN is not set; the concurrency test is never skipped silently (tests/bootstrap.php should have aborted the run).');
        }
        $user = getenv('TEST_DB_USER');
        $pass = getenv('TEST_DB_PASS');
        $this->pdo = new PDO($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->ensureSchema($this->pdo);
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            foreach ($this->userIds as $id) {
                $this->pdo->prepare('DELETE FROM xit_ghost_sessions WHERE user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_activity_log WHERE user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_credit_ledger WHERE user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_wallets WHERE user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$id]);
            }
        }
        $this->userIds = [];
        foreach ($this->tmpFiles as $f) {
            if (file_exists($f)) {
                @unlink($f);
            }
        }
        $this->tmpFiles = [];
        parent::tearDown();
    }

    private function ensureSchema(PDO $pdo): void
    {
        foreach ([
            ['xit_wallets', '/../sql/schema.sql'],
            ['xit_activity_log', '/../sql/schema.sql'],
            ['xit_ghost_sessions', '/../sql/migrations/006_ghost_sessions.sql'],
        ] as [$table, $file]) {
            if ($pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn() !== false) {
                continue;
            }
            $sql = (string) file_get_contents(__DIR__ . $file);
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
            foreach (explode(';', $sql) as $stmt) {
                if (trim($stmt) !== '') {
                    $pdo->exec($stmt);
                }
            }
        }
    }

    /** Insert a committed user + wallet + matching ledger row; tracked for cleanup. */
    private function createCommittedUser(int $balance): int
    {
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([($n = 'g_' . bin2hex(random_bytes(8))) . '@example.test', $n, $n, 'x']);
        $id = (int) $this->pdo->lastInsertId();
        $this->userIds[] = $id;
        $this->pdo->prepare('INSERT INTO xit_wallets (user_id, balance) VALUES (?, ?)')->execute([$id, $balance]);
        $this->pdo->prepare(
            'INSERT INTO xit_credit_ledger (user_id, amount, entry_type, resulting_balance) VALUES (?, ?, ?, ?)'
        )->execute([$id, $balance, 'welcome_grant', $balance]);
        return $id;
    }

    /** Insert an open session that started 60 seconds ago. @return string its token */
    private function createOpenSession(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, started_at)
             VALUES (?, ?, NOW() - INTERVAL 60 SECOND)'
        )->execute([$userId, $token]);
        return $token;
    }

    /**
     * Run one ghost_finish() worker per token, all released together.
     *
     * @param list<string> $tokens
     * @return list<array<string,mixed>> decoded worker results (result = ok | api_error | error)
     */
    private function runConcurrentFinishes(int $userId, array $tokens): array
    {
        $start = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_ghost_' . bin2hex(random_bytes(6));
        $this->tmpFiles[] = $start;
        $script = __DIR__ . DIRECTORY_SEPARATOR . 'GhostConcurrencyWorker.php';

        $procs = [];
        $pipes = [];
        foreach ($tokens as $i => $token) {
            $cmd = [PHP_BINARY, $script, (string) $userId, $token, $start];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
            $this->assertIsResource($p, 'Failed to spawn worker process');
            $procs[$i] = $p;
        }

        // Give workers time to connect and reach the barrier, then release them together.
        usleep(1500000);
        file_put_contents($start, '1');

        $results = [];
        foreach ($procs as $i => $p) {
            $out = trim((string) stream_get_contents($pipes[$i][1]));
            $err = trim((string) stream_get_contents($pipes[$i][2]));
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($p);
            $decoded = json_decode($out, true);
            if (!is_array($decoded) || !isset($decoded['result'])) {
                $results[] = ['result' => 'error', 'message' => $out . $err];
            } else {
                $results[] = $decoded;
            }
        }
        return $results;
    }

    /** @return array<string, array{int}> number of concurrent open sessions */
    public static function sessionCounts(): array
    {
        return [
            'two sessions'   => [2],
            'four sessions'  => [4],
            'eight sessions' => [8],
        ];
    }

    #[DataProvider('sessionCounts')]
    public function testConcurrentQualifyingFinishesPayAtMostOnce(int $sessions): void
    {
        $userId = $this->createCommittedUser(self::START_BALANCE);
        $tokens = [];
        for ($i = 0; $i < $sessions; $i++) {
            $tokens[] = $this->createOpenSession($userId);
        }

        $results = $this->runConcurrentFinishes($userId, $tokens);

        foreach ($results as $r) {
            $this->assertSame('ok', $r['result'], 'Worker failed: ' . json_encode($r));
        }
        $awarded = count(array_filter($results, static fn (array $r): bool => $r['reward_status'] === 'awarded'));
        $cooldown = count(array_filter($results, static fn (array $r): bool => $r['reward_status'] === 'cooldown'));
        $this->assertSame(1, $awarded, 'Exactly one of the qualifying finishes must be paid');
        $this->assertSame($sessions - 1, $cooldown, 'All other finishes must be refused by the cooldown');

        // At most one quest_reward ledger row, and at most one session marked as paid.
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ? AND entry_type = 'quest_reward'");
        $stmt->execute([$userId]);
        $this->assertLessThanOrEqual(1, (int) $stmt->fetchColumn());
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ? AND entry_type = \'quest_reward\'', $userId));
        $this->assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM xit_ghost_sessions WHERE user_id = ? AND credits_awarded = 10', $userId));
        $this->assertSame($sessions, (int) $this->scalar('SELECT COUNT(*) FROM xit_ghost_sessions WHERE user_id = ? AND ended_at IS NOT NULL', $userId));

        // Wallet equals the ledger sum and reflects exactly one reward.
        $balance = (int) $this->scalar('SELECT balance FROM xit_wallets WHERE user_id = ?', $userId);
        $this->assertSame(self::START_BALANCE + GHOST_REWARD_CREDITS, $balance);
        $ledgerSum = (int) $this->scalar('SELECT COALESCE(SUM(amount), 0) FROM xit_credit_ledger WHERE user_id = ?', $userId);
        $this->assertSame($balance, $ledgerSum);

        $recon = credit_reconcile($this->pdo, $userId);
        $this->assertSame($balance, $recon['balance']);
        $this->assertSame($ledgerSum, $recon['ledger_sum']);
    }

    private function scalar(string $sql, int $userId): mixed
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        return $stmt->fetchColumn();
    }
}
