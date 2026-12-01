<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/credit_service.php';

/**
 * Feature: catalog-and-search, Property 5: No double spend under concurrent debits.
 *
 * **Validates: Requirements 15.5**
 *
 * Unlike CreditTestCase subclasses, this test uses committed data and several real
 * connections: each debit runs in its own PHP process (tests/CreditConcurrencyWorker.php)
 * with its own PDO connection, released together by a start-file barrier.
 * Fails (never skips) when TEST_DB_DSN is unset. Test rows are deleted in tearDown().
 */
#[Group('db')]
final class CreditConcurrencyTest extends TestCase
{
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
        if ($pdo->query("SHOW TABLES LIKE 'xit_wallets'")->fetchColumn() !== false) {
            return;
        }
        $sql = (string) file_get_contents(__DIR__ . '/../sql/schema.sql');
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        foreach (explode(';', $sql) as $stmt) {
            if (trim($stmt) !== '') {
                $pdo->exec($stmt);
            }
        }
    }

    /** Insert a committed user + wallet; tracked for cleanup. */
    private function createCommittedUser(int $balance): int
    {
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([($n = 'c_' . bin2hex(random_bytes(8))) . '@example.test', $n, $n, 'x']);
        $id = (int) $this->pdo->lastInsertId();
        $this->userIds[] = $id;
        $this->pdo->prepare('INSERT INTO xit_wallets (user_id, balance) VALUES (?, ?)')->execute([$id, $balance]);
        return $id;
    }

    /**
     * Run $workers concurrent debits of $amount against one wallet.
     *
     * @return list<string> result strings: committed | insufficient | error:<msg>
     */
    private function runConcurrentDebits(int $userId, int $amount, int $workers): array
    {
        $start = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_conc_' . bin2hex(random_bytes(6));
        $this->tmpFiles[] = $start;
        $script = __DIR__ . DIRECTORY_SEPARATOR . 'CreditConcurrencyWorker.php';

        $procs = [];
        $pipes = [];
        for ($i = 0; $i < $workers; $i++) {
            $cmd = [PHP_BINARY, $script, (string) $userId, (string) $amount, $start];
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
                $results[] = 'error:' . $out . $err;
            } elseif ($decoded['result'] === 'error') {
                $results[] = 'error:' . (string) ($decoded['message'] ?? '');
            } else {
                $results[] = (string) $decoded['result'];
            }
        }
        return $results;
    }

    /** @return array<string, array{int,int,int}> balance, debit amount, workers */
    public static function scenarios(): array
    {
        return [
            'pair exceeding balance'        => [100, 60, 2],
            'many workers, partial funding' => [100, 30, 8],
            'exact fit'                     => [90, 30, 5],
            'single credit left over'       => [59, 20, 6],
            'balance below one debit'       => [10, 25, 4],
        ];
    }

    /**
     * @dataProvider scenarios
     */
    public function testConcurrentDebitsNeverOverspend(int $balance, int $amount, int $workers): void
    {
        $userId = $this->createCommittedUser($balance);

        $results = $this->runConcurrentDebits($userId, $amount, $workers);

        foreach ($results as $r) {
            $this->assertStringStartsNotWith('error:', $r, 'Worker failed: ' . $r);
        }
        $committed = count(array_filter($results, static fn (string $r): bool => $r === 'committed'));
        $rejected = count(array_filter($results, static fn (string $r): bool => $r === 'insufficient'));
        $this->assertSame($workers, $committed + $rejected);

        // Committed debits never exceed the starting balance.
        $this->assertLessThanOrEqual($balance, $committed * $amount);
        // Exactly as many debits succeed as the balance can fund (no lost capacity either).
        $this->assertSame(min($workers, intdiv($balance, $amount)), $committed);

        $stmt = $this->pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
        $stmt->execute([$userId]);
        $final = (int) $stmt->fetchColumn();
        $this->assertGreaterThanOrEqual(0, $final);
        $this->assertSame($balance - $committed * $amount, $final);

        // Ledger agrees: one row per committed debit, summing to the wallet change.
        $recon = credit_reconcile($this->pdo, $userId);
        $this->assertSame($final, $recon['balance']);
        $this->assertSame(-$committed * $amount, $recon['ledger_sum']);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ?');
        $stmt->execute([$userId]);
        $this->assertSame($committed, (int) $stmt->fetchColumn());
    }
}
