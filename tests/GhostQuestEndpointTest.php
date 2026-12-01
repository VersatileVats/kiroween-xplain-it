<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/ghost-quest.php';

/**
 * Endpoint checks for api/ghost-quest.php that need no database: wrong verbs (405),
 * missing session (401), Guest start shape and leaderboard parameter validation (422).
 * An uninitialized PDO throws on any use, so a pass proves no query ran.
 *
 * **Validates: Requirements 3.1, 4.1, 12.1, 12.2, 12.4, 14.1**
 */
final class GhostQuestEndpointTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        envelope_test_mode(true);
    }

    protected function tearDown(): void
    {
        envelope_test_mode(false);
        parent::tearDown();
    }

    private function pdo(): PDO
    {
        return new class extends PDO {
            public function __construct()
            {
            }
        };
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function call(string $method, array $query, $body = null, ?int $userId = null, ?string $ct = 'application/json'): array
    {
        ghost_quest_handle($this->pdo(), $method, $query, $body, static fn () => $userId, $ct);
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        return [$r['status'], $decoded];
    }

    public function testWrongMethodOrUnknownActionReturns405(): void
    {
        foreach ([
            ['GET', ['action' => 'start']],
            ['GET', ['action' => 'finish']],
            ['POST', ['action' => 'leaderboard', 'board' => 'ghosts']],
            ['PUT', ['action' => 'start']],
            ['DELETE', ['action' => 'leaderboard', 'board' => 'ghosts']],
            ['POST', ['action' => 'nope']],
            ['GET', []],
        ] as [$method, $query]) {
            [$status, $body] = $this->call($method, $query);
            $this->assertSame(405, $status, $method . ' ' . json_encode($query));
            $this->assertFalse($body['ok']);
            $this->assertIsString($body['error']);
        }
    }

    public function testFinishWithoutSessionReturns401(): void
    {
        [$status, $body] = $this->call('POST', ['action' => 'finish'], ['session_token' => str_repeat('a', 64)], null);
        $this->assertSame(401, $status);
        $this->assertFalse($body['ok']);
    }

    public function testGuestStartReturnsPlayOnlyShapeAndWritesNothing(): void
    {
        [$status, $body] = $this->call('POST', ['action' => 'start'], [], null);
        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $data = $body['data'];
        $this->assertTrue($data['guest']);
        $this->assertNull($data['session_token']);
        $this->assertFalse($data['reward_eligible']);
        $this->assertSame(0, $data['cooldown_remaining_seconds']);
        $this->assertSame(100, $data['reward_score']);
        $this->assertSame(10, $data['reward_credits']);
        $this->assertNull($data['personal_best']);
        $this->assertArrayHasKey('next_eligible_at_unix', $data);
        $this->assertNull($data['next_eligible_at_unix']);
    }

    public function testStatusRequiresGet(): void
    {
        [$status, $body] = $this->call('POST', ['action' => 'status'], []);
        $this->assertSame(405, $status);
        $this->assertFalse($body['ok']);
    }

    public function testGuestStatusReturnsGuestShapeWithoutQueries(): void
    {
        [$status, $body] = $this->call('GET', ['action' => 'status', 'user_id' => '1'], null, null);
        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertSame(['guest' => true], $body['data']);
    }

    public function testLeaderboardRejectsBadBoardAndLimitWith422(): void
    {
        foreach ([
            ['action' => 'leaderboard'],
            ['action' => 'leaderboard', 'board' => 'nope'],
            ['action' => 'leaderboard', 'board' => ['ghosts']],
            ['action' => 'leaderboard', 'board' => 'ghosts', 'limit' => '0'],
            ['action' => 'leaderboard', 'board' => 'ghosts', 'limit' => '51'],
            ['action' => 'leaderboard', 'board' => 'ghosts', 'limit' => '-1'],
            ['action' => 'leaderboard', 'board' => 'ghosts', 'limit' => 'abc'],
            ['action' => 'leaderboard', 'board' => 'contributors', 'limit' => '1.5'],
        ] as $query) {
            [$status, $body] = $this->call('GET', $query);
            $this->assertSame(422, $status, json_encode($query));
            $this->assertFalse($body['ok']);
        }
    }
}

/**
 * Endpoint checks for api/ghost-quest.php against the test database: 415, 413, 422, 401,
 * 404, 409, 429, the no-login leaderboard and its read-only behavior.
 *
 * Runs inside the base class's rolled-back transaction. Finish failures all happen before
 * ghost_finish() opens its own transaction, so no commit is needed.
 *
 * **Validates: Requirements 3.1, 3.6, 4.1, 4.2, 4.3, 12.1, 12.2, 12.4, 12.15, 14.1**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class GhostQuestEndpointDbTest extends CreditTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        envelope_test_mode(true);
    }

    protected function tearDown(): void
    {
        envelope_test_mode(false);
        parent::tearDown();
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function call(string $method, array $query, $body = null, ?int $userId = null, ?string $ct = 'application/json'): array
    {
        ghost_quest_handle($this->pdo, $method, $query, $body, static fn () => $userId, $ct);
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        return [$r['status'], $decoded];
    }

    private function finishBody(string $token, array $over = []): array
    {
        return $over + ['session_token' => $token, 'score' => 0, 'ghosts_busted' => 0, 'misses' => 0, 'max_wave' => 1];
    }

    private function insertSession(int $userId, bool $ended): string
    {
        $token = bin2hex(random_bytes(32));
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, started_at, ended_at)
             VALUES (?, ?, NOW() - INTERVAL 30 SECOND, ' . ($ended ? 'NOW()' : 'NULL') . ')'
        )->execute([$userId, $token]);
        return $token;
    }

    public function testFinishWithUnknownUserIdReturns401(): void
    {
        [$status] = $this->call('POST', ['action' => 'finish'], $this->finishBody(str_repeat('a', 64)), 2147483000);
        $this->assertSame(401, $status);
    }

    public function testFinishWithWrongContentTypeReturns415(): void
    {
        $uid = $this->createUser();
        foreach (['text/plain', 'application/x-www-form-urlencoded', null] as $ct) {
            [$status, $body] = $this->call('POST', ['action' => 'finish'], $this->finishBody(str_repeat('a', 64)), $uid, $ct);
            $this->assertSame(415, $status);
            $this->assertFalse($body['ok']);
        }
    }

    public function testFinishWithOversizedBodyReturns413(): void
    {
        $uid = $this->createUser();
        $reader = static fn (): array => explainers_read_body(EXPLAINERS_POST_BODY_MAX_BYTES + 1);
        [$status, $body] = $this->call('POST', ['action' => 'finish'], $reader, $uid);
        $this->assertSame(413, $status);
        $this->assertFalse($body['ok']);
    }

    public function testFinishWithInvalidFieldsReturns422(): void
    {
        $uid = $this->createUser();
        $good = str_repeat('a', 64);
        foreach ([
            $this->finishBody('short'),
            $this->finishBody(str_repeat('g', 64)),
            $this->finishBody($good, ['score' => -5]),
            $this->finishBody($good, ['score' => '10']),
            $this->finishBody($good, ['ghosts_busted' => 1.5]),
            $this->finishBody($good, ['misses' => null]),
            ['session_token' => $good, 'score' => 0],
        ] as $body) {
            [$status] = $this->call('POST', ['action' => 'finish'], $body, $uid);
            $this->assertSame(422, $status, json_encode($body));
        }
    }

    public function testFinishWithUnknownOrForeignTokenReturns404(): void
    {
        $uid = $this->createUser();
        $other = $this->createUser();
        $foreign = $this->insertSession($other, false);

        [$s1] = $this->call('POST', ['action' => 'finish'], $this->finishBody(bin2hex(random_bytes(32))), $uid);
        [$s2] = $this->call('POST', ['action' => 'finish'], $this->finishBody($foreign), $uid);
        $this->assertSame(404, $s1);
        $this->assertSame(404, $s2);
    }

    public function testFinishOnClosedSessionReturns409(): void
    {
        $uid = $this->createUser();
        $token = $this->insertSession($uid, true);
        [$status, $body] = $this->call('POST', ['action' => 'finish'], $this->finishBody($token), $uid);
        $this->assertSame(409, $status);
        $this->assertFalse($body['ok']);
    }

    public function testFinishWithImpossibleResultReturns422(): void
    {
        // Session is 30 s old: human-speed ceiling is 3 * 30 + 2 = 92, so 100 busted is rejected.
        $uid = $this->createUser();
        $token = $this->insertSession($uid, false);
        [$status] = $this->call('POST', ['action' => 'finish'], $this->finishBody($token, ['score' => 1000, 'ghosts_busted' => 100]), $uid);
        $this->assertSame(422, $status);
    }

    public function testMemberStartReturnsTokenAndTwentyFirstStartIn60SecondsReturns429(): void
    {
        $uid = $this->createUser();
        [$status, $body] = $this->call('POST', ['action' => 'start'], [], $uid);
        $this->assertSame(200, $status);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $body['data']['session_token']);
        $this->assertArrayNotHasKey('guest', $body['data']);

        for ($i = 2; $i <= 20; $i++) {
            [$status] = $this->call('POST', ['action' => 'start'], [], $uid);
            $this->assertSame(200, $status, 'start #' . $i);
        }
        [$status, $body] = $this->call('POST', ['action' => 'start'], [], $uid);
        $this->assertSame(429, $status);
        $this->assertFalse($body['ok']);
    }

    private function insertPaidSession(int $userId, int $ageSeconds, int $score = 120): void
    {
        $this->pdo->prepare(
            'INSERT INTO xit_ghost_sessions (user_id, session_token, score, credits_awarded, started_at, ended_at)
             VALUES (?, ?, ?, 10, NOW() - INTERVAL ' . ($ageSeconds + 60) . ' SECOND, NOW() - INTERVAL ' . $ageSeconds . ' SECOND)'
        )->execute([$userId, bin2hex(random_bytes(32)), $score]);
    }

    public function testMemberStatusShapeForEligibleMember(): void
    {
        $uid = $this->createUser(0);
        [$status, $body] = $this->call('GET', ['action' => 'status'], null, $uid);
        $this->assertSame(200, $status);
        $this->assertSame(
            [
                'reward_eligible' => true,
                'cooldown_remaining_seconds' => 0,
                'next_eligible_at_unix' => null,
                'reward_score' => 100,
                'reward_credits' => 10,
                'personal_best' => null,
            ],
            $body['data']
        );
    }

    public function testMemberStatusInCooldownReportsNextEligibleTime(): void
    {
        $uid = $this->createUser(0);
        $this->insertPaidSession($uid, 3600, 140);
        $endedUnix = (int) $this->pdo->query(
            'SELECT UNIX_TIMESTAMP(ended_at) FROM xit_ghost_sessions WHERE user_id = ' . $uid
        )->fetchColumn();

        [$status, $body] = $this->call('GET', ['action' => 'status'], null, $uid);
        $this->assertSame(200, $status);
        $data = $body['data'];
        $this->assertFalse($data['reward_eligible']);
        $this->assertEqualsWithDelta(86400 - 3600, $data['cooldown_remaining_seconds'], 2);
        $this->assertSame($endedUnix + 86400, $data['next_eligible_at_unix']);
        $this->assertSame(140, $data['personal_best']);
        $this->assertSame(100, $data['reward_score']);
        $this->assertSame(10, $data['reward_credits']);
    }

    public function testStatusWritesNothingAndIgnoresClientUserId(): void
    {
        $uid = $this->createUser(40);
        $other = $this->createUser(0);
        $this->insertPaidSession($other, 600);
        $sessions = (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn();
        $balance = $this->fetchBalance($uid);
        $ledger = $this->ledgerCount($uid);
        $otherBalance = $this->fetchBalance($other);
        $otherLedger = $this->ledgerCount($other);

        [$status, $body] = $this->call('GET', ['action' => 'status', 'user_id' => (string) $other], null, $uid);

        $this->assertSame(200, $status);
        $this->assertTrue($body['data']['reward_eligible'], 'session user, not the client-supplied id, decides');
        $this->assertNull($body['data']['next_eligible_at_unix']);
        $this->assertSame(
            $sessions,
            (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn()
        );
        $this->assertSame($balance, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertSame($otherBalance, $this->fetchBalance($other));
        $this->assertSame($otherLedger, $this->ledgerCount($other));
    }

    public function testMemberStartReturnsNextEligibleTimeDuringCooldown(): void
    {
        $uid = $this->createUser(0);
        $this->insertPaidSession($uid, 7200);
        $endedUnix = (int) $this->pdo->query(
            'SELECT UNIX_TIMESTAMP(MAX(ended_at)) FROM xit_ghost_sessions WHERE user_id = ' . $uid
        )->fetchColumn();

        [$status, $body] = $this->call('POST', ['action' => 'start'], [], $uid);
        $this->assertSame(200, $status);
        $this->assertFalse($body['data']['reward_eligible']);
        $this->assertSame($endedUnix + 86400, $body['data']['next_eligible_at_unix']);

        $fresh = $this->createUser(0);
        [, $body] = $this->call('POST', ['action' => 'start'], [], $fresh);
        $this->assertArrayHasKey('next_eligible_at_unix', $body['data']);
        $this->assertNull($body['data']['next_eligible_at_unix']);
    }

    public function testLeaderboardNeedsNoLoginAndReturnsRowsForBothBoards(): void
    {
        foreach (['contributors', 'ghosts'] as $board) {
            [$status, $body] = $this->call('GET', ['action' => 'leaderboard', 'board' => $board, 'limit' => '5'], null, null);
            $this->assertSame(200, $status);
            $this->assertTrue($body['ok']);
            $this->assertSame($board, $body['data']['board']);
            $this->assertIsArray($body['data']['rows']);
            $this->assertLessThanOrEqual(5, count($body['data']['rows']));
            $this->assertArrayNotHasKey('me', $body['data']);
            foreach ($body['data']['rows'] as $row) {
                $this->assertFalse($row['is_me']);
            }
        }
        // Default limit when none is given.
        [$status, $body] = $this->call('GET', ['action' => 'leaderboard', 'board' => 'ghosts'], null, null);
        $this->assertSame(200, $status);
        $this->assertLessThanOrEqual(20, count($body['data']['rows']));
    }

    public function testLeaderboardMakesNoWalletOrLedgerChange(): void
    {
        $uid = $this->createUser(40);
        $balance = $this->fetchBalance($uid);
        $ledger = $this->ledgerCount($uid);
        $sessions = (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn();

        foreach (['contributors', 'ghosts'] as $board) {
            foreach ([null, $uid] as $viewer) {
                [$status] = $this->call('GET', ['action' => 'leaderboard', 'board' => $board, 'limit' => '50'], null, $viewer);
                $this->assertSame(200, $status);
            }
        }

        $this->assertSame($balance, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertSame(
            $sessions,
            (int) $this->pdo->query('SELECT COUNT(*) FROM xit_ghost_sessions')->fetchColumn()
        );
    }
}
