<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/entry_types.php';
require_once __DIR__ . '/../api/lib/credit_service.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: landing-and-generator, Property 5: Parallel generations on a balance below
 * 40 commit at most one debit, and the balance never goes negative.
 *
 * **Validates: Requirements 9.8, 16.5**
 *
 * Follows CreditConcurrencyTest: committed data, one PHP process and PDO connection per
 * generation (tests/GeneratorConcurrencyWorker.php, fake Gemini transport, no network),
 * released together by a start-file barrier. The worker count stays at the per-user
 * generation rate limit (3 per minute) so every worker reaches the debit.
 * Fails (never skips) when TEST_DB_DSN is unset. Test rows are deleted in tearDown().
 */
#[Group('db')]
final class GeneratorConcurrencyTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            foreach ($this->userIds as $id) {
                $this->pdo->prepare('DELETE t FROM xit_explainer_tags t JOIN xit_explainers e ON e.id = t.explainer_id WHERE e.creator_user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE v FROM xit_explainer_versions v JOIN xit_explainers e ON e.id = v.explainer_id WHERE e.creator_user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_explainers WHERE creator_user_id = ?')->execute([$id]);
                $this->pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key = ?')->execute(['gen:u:' . $id]);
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

    /** Insert a committed user with a wallet funded through the ledger; tracked for cleanup. */
    private function createCommittedUser(int $balance): int
    {
        $name = 'g_' . bin2hex(random_bytes(8));
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([$name . '@example.test', $name, $name, 'x']);
        $id = (int) $this->pdo->lastInsertId();
        $this->userIds[] = $id;
        $this->pdo->prepare('INSERT INTO xit_wallets (user_id, balance) VALUES (?, 0)')->execute([$id]);
        if ($balance > 0) {
            credit_apply($this->pdo, $id, $balance, 'adjustment', 'concurrency_test_seed');
        }
        return $id;
    }

    /**
     * Run $workers parallel generations for one user.
     *
     * @return list<string> committed | insufficient | error:<msg>
     */
    private function runConcurrentGenerations(int $userId, int $workers): array
    {
        $start = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xplain_gen_conc_' . bin2hex(random_bytes(6));
        $this->tmpFiles[] = $start;
        $script = __DIR__ . DIRECTORY_SEPARATOR . 'GeneratorConcurrencyWorker.php';

        $procs = [];
        $pipes = [];
        for ($i = 0; $i < $workers; $i++) {
            $cmd = [PHP_BINARY, $script, (string) $userId, $start, (string) $i];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
            $this->assertIsResource($p, 'Failed to spawn worker process');
            $procs[$i] = $p;
        }

        // Let workers connect and reach the barrier, then release them together.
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

    /** @return array<string, array{int,int,int}> starting balance, workers, expected committed */
    public static function scenarios(): array
    {
        return [
            'balance 39, three parallel'  => [39, 3, 1],
            'balance 20, three parallel'  => [20, 3, 1],
            'balance 25, two parallel'    => [25, 2, 1],
            'balance 19, three parallel'  => [19, 3, 0],
            'balance 40, three parallel'  => [40, 3, 2],
        ];
    }

    #[DataProvider('scenarios')]
    public function testParallelGenerationsNeverOverspend(int $balance, int $workers, int $expectedCommitted): void
    {
        $userId = $this->createCommittedUser($balance);

        $results = $this->runConcurrentGenerations($userId, $workers);

        foreach ($results as $r) {
            $this->assertStringStartsNotWith('error:', $r, 'Worker failed: ' . $r);
        }
        $committed = count(array_filter($results, static fn (string $r): bool => $r === 'committed'));
        $rejected = count(array_filter($results, static fn (string $r): bool => $r === 'insufficient'));
        $this->assertSame($workers, $committed + $rejected);

        // Property 5: balance below 40 allows at most one debit; never more than the balance can fund.
        if ($balance < 2 * GENERATION_COST) {
            $this->assertLessThanOrEqual(1, $committed);
        }
        $this->assertLessThanOrEqual(intdiv($balance, GENERATION_COST), $committed);
        $this->assertSame($expectedCommitted, $committed);

        $stmt = $this->pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
        $stmt->execute([$userId]);
        $final = (int) $stmt->fetchColumn();
        $this->assertGreaterThanOrEqual(0, $final);
        $this->assertSame($balance - $committed * GENERATION_COST, $final);

        // Ledger agrees: seed entry plus exactly one explainer_generation debit per commit.
        $recon = credit_reconcile($this->pdo, $userId);
        $this->assertSame($final, $recon['balance']);
        $this->assertSame($balance - $committed * GENERATION_COST, $recon['ledger_sum']);
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ? AND entry_type = 'explainer_generation'");
        $stmt->execute([$userId]);
        $this->assertSame($committed, (int) $stmt->fetchColumn());

        // Drafts exist only for committed generations (rejected ones rolled back).
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_explainers WHERE creator_user_id = ?');
        $stmt->execute([$userId]);
        $this->assertSame($committed, (int) $stmt->fetchColumn());
    }
}
