<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/credits.php';
require_once __DIR__ . '/../api/explainers.php';
require_once __DIR__ . '/../api/search.php';

/**
 * DB-backed endpoint tests (skipped when TEST_DB_DSN is unset).
 * No-DB paths live in EndpointsTest.php.
 *
 * Validates: Requirements 3.3, 3.4, 3.5, 4.4, 4.5, 6.7, 8.6, 13.4, 13.5
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class EndpointsDbTest extends CreditTestCase
{
    /** @var array<string,string|false> */
    private array $prevEnv = [];

    private function setEnv(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->prevEnv)) {
            $this->prevEnv[$key] = getenv($key);
        }
        putenv($key . '=' . $value);
        config_reset();
    }

    protected function setUp(): void
    {
        parent::setUp();
        envelope_test_mode(true);
    }

    protected function tearDown(): void
    {
        envelope_test_mode(false);
        foreach ($this->prevEnv as $key => $prev) {
            putenv($prev === false ? $key : $key . '=' . $prev);
        }
        $this->prevEnv = [];
        config_reset();
        parent::tearDown();
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function last(): array
    {
        $r = envelope_last_response();
        $this->assertNotNull($r);
        return [$r['status'], json_decode($r['body'], true)];
    }

    private function totalLedger(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM xit_credit_ledger')->fetchColumn();
    }

    private function totalBalance(): int
    {
        return (int) $this->pdo->query('SELECT COALESCE(SUM(balance),0) FROM xit_wallets')->fetchColumn();
    }

    private function createExplainer(string $status = 'published'): array
    {
        $uid = $this->createUser(5);
        $slug = 'ep-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'Endpoint test ' . $slug, $status, $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, 'eli12', 'summary ' . $slug, 'body']);
        $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')->execute([$id, 'endpointtag']);
        return [$id, $slug];
    }

    /** Pending (unverified) account kept by the in-memory flow instead of the PHP session. */
    private ?int $pendingId = null;
    /** @var list<array{to:string,subject:string,text:string}> emails captured by the fake transport */
    private array $mails = [];
    /** Per-test client address, so per-IP sign-up limits from earlier runs never interfere. */
    private string $ip = '';

    private function credits(string $method, array $query, array $body = [], ?int $userId = null, ?array &$set = null): void
    {
        $set = [];
        if ($this->ip === '') {
            $this->ip = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
        }
        $flow = [
            'pending_get' => fn (): ?int => $this->pendingId,
            'pending_set' => function (int $id): void {
                $this->pendingId = $id;
            },
            'pending_clear' => function (): void {
                $this->pendingId = null;
            },
            'mail' => function (string $to, string $subject, string $html, string $text): bool {
                $this->mails[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
                return true;
            },
        ];
        envelope_handle(fn () => envelope_success(credits_dispatch(
            $this->pdo,
            $method,
            $query,
            $body,
            static fn () => $userId,
            static function (int $id) use (&$set): void {
                $set[] = $id;
            },
            $this->ip,
            'application/json',
            null,
            null,
            null,
            $flow
        )));
    }

    /** The 6-digit code from the newest captured email. */
    private function lastCode(): string
    {
        $this->assertNotEmpty($this->mails, 'no email was sent');
        $this->assertSame(1, preg_match('/^\s+(\d{6})$/m', end($this->mails)['text'], $m));
        return $m[1];
    }


    private function failingTransport(): callable
    {
        return static fn (): array => ['status' => 0, 'body' => null, 'error' => 'transport'];
    }

    public function testSearchWithoutSessionSucceedsAndWritesNoLedger(): void
    {
        $this->createExplainer();
        $ledger = $this->totalLedger();
        $balance = $this->totalBalance();

        envelope_handle(fn () => search_handle($this->pdo, 'GET', ['q' => 'endpointtag'], 's:nosession', $this->failingTransport()));
        [$status, $body] = $this->last();

        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertArrayHasKey('results', $body['data']);
        $this->assertSame($ledger, $this->totalLedger());
        $this->assertSame($balance, $this->totalBalance());
    }

    public function testExplainerListAndDetailWriteNoLedgerAndNeedNoUser(): void
    {
        [$id, $slug] = $this->createExplainer();
        $ledger = $this->totalLedger();
        $balance = $this->totalBalance();

        explainers_handle($this->pdo, 'GET', []);
        [$s1, $b1] = $this->last();
        $this->assertSame(200, $s1);
        $this->assertTrue($b1['ok']);

        explainers_handle($this->pdo, 'GET', ['slug' => $slug]);
        [$s2, $b2] = $this->last();
        $this->assertSame(200, $s2);
        $this->assertSame($id, $b2['data']['id']);

        explainers_handle($this->pdo, 'GET', ['id' => (string) $id, 'version' => '1']);
        [$s3] = $this->last();
        $this->assertSame(200, $s3);

        $this->assertSame($ledger, $this->totalLedger());
        $this->assertSame($balance, $this->totalBalance());
    }

    public function testExplainerNotFoundPathsAre404(): void
    {
        [$id, $slug] = $this->createExplainer();
        [, $draftSlug] = $this->createExplainer('draft');

        foreach ([
            ['slug' => 'no-such-' . bin2hex(random_bytes(4))],
            ['id' => '2147483647'],
            ['slug' => $draftSlug],
            ['slug' => $slug, 'version' => '99'],
        ] as $q) {
            explainers_handle($this->pdo, 'GET', $q);
            [$status, $body] = $this->last();
            $this->assertSame(404, $status);
            $this->assertFalse($body['ok']);
        }
    }

    /** Moved from EndpointsTest: the active-user lookup now runs before pagination validation. */
    public function testCreditsLedgerBadPaginationIs400(): void
    {
        $uid = $this->createUser(1);
        foreach ([['limit' => '0'], ['limit' => '101'], ['limit' => 'x'], ['offset' => '-1'], ['offset' => '1.5']] as $q) {
            $this->credits('GET', ['action' => 'ledger'] + $q, [], $uid);
            [$status, $body] = $this->last();
            $this->assertSame(400, $status);
            $this->assertFalse($body['ok']);
        }
    }

    public function testBalanceWithMissingWalletIs404(): void
    {
        $this->pdo->prepare('INSERT INTO xit_users (email, username, display_name, password_hash) VALUES (?, ?, ?, ?)')
            ->execute([($n = 'nw_' . bin2hex(random_bytes(6))) . '@example.test', $n, $n, 'x']);
        $uid = (int) $this->pdo->lastInsertId();

        $this->credits('GET', ['action' => 'balance'], [], $uid);
        [$status] = $this->last();
        $this->assertSame(404, $status);
    }

    public function testSignupEmailsCodeAndVerificationGrantsWelcomeCreditsAndStartsSession(): void
    {
        $name = 'new_' . bin2hex(random_bytes(6));
        $email = $name . '@Example.test';
        $this->credits('POST', ['action' => 'signup'], ['email' => $email, 'username' => $name, 'password' => 'correct horse1'], null, $set);
        [$status, $body] = $this->last();

        $this->assertSame(200, $status);
        $this->assertArrayNotHasKey('user', $body['data']);
        $this->assertSame(60, $body['data']['verify']['resend_in']);
        $this->assertSame([], $set, 'no session before the email is confirmed');
        $this->assertStringNotContainsString(strtolower($name) . '@', strtolower((string) json_encode($body)));
        $this->assertStringNotContainsString('password', (string) json_encode($body));

        // Unverified: the account exists, but no wallet and no ledger rows yet.
        $uid = (int) $this->pendingId;
        $row = $this->pdo->query('SELECT email, email_verified_at FROM xit_users WHERE id = ' . $uid)->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(strtolower($email), $row['email']);
        $this->assertNull($row['email_verified_at']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM xit_wallets WHERE user_id = ' . $uid)->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ' . $uid)->fetchColumn());
        $this->assertCount(1, $this->mails);
        $this->assertSame(strtolower($email), $this->mails[0]['to']);
        $code = $this->lastCode();

        // A wrong code uses one attempt and grants nothing.
        $this->credits('POST', ['action' => 'verify_email'], ['code' => $code === '000000' ? '111111' : '000000'], null, $set);
        [$sBad, $bBad] = $this->last();
        $this->assertSame(400, $sBad);
        $this->assertStringContainsString('4 tries left', $bBad['error']);
        $this->assertSame([], $set);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ' . $uid)->fetchColumn());

        $this->credits('POST', ['action' => 'verify_email'], ['code' => $code], null, $set);
        [$status, $body] = $this->last();
        $this->assertSame(200, $status);
        $user = $body['data']['user'];
        $this->assertSame($uid, $user['id']);
        $this->assertSame($name, $user['username']);
        $this->assertSame(100, $user['balance']);
        $this->assertSame([$user['id']], $set);
        $this->assertNull($this->pendingId);
        $this->assertSame(100, $this->fetchBalance($user['id']));
        $this->assertStringNotContainsString('example.test', strtolower((string) json_encode($body)));

        $entries = $this->pdo->query('SELECT entry_type, amount FROM xit_credit_ledger WHERE user_id = ' . (int) $user['id'])
            ->fetchAll(PDO::FETCH_ASSOC);
        $this->assertCount(1, $entries);
        $this->assertSame('welcome_grant', $entries[0]['entry_type']);
        $this->assertSame(100, (int) $entries[0]['amount']);

        // Duplicate, case-insensitive: 409 and nothing new created.
        $users = (int) $this->pdo->query('SELECT COUNT(*) FROM xit_users')->fetchColumn();
        $this->credits('POST', ['action' => 'signup'], ['email' => 'other_' . $email, 'username' => strtoupper($name), 'password' => 'correct horse1'], null, $set);
        [$s2, $b2] = $this->last();
        $this->assertSame(409, $s2);
        $this->assertStringContainsString('Username', $b2['error']);
        $this->assertSame([], $set);

        // Duplicate email (different case) with a fresh username: 409 naming the email.
        $this->credits('POST', ['action' => 'signup'], ['email' => strtoupper($email), 'username' => 'x_' . $name, 'password' => 'correct horse1'], null, $set);
        [$s3, $b3] = $this->last();
        $this->assertSame(409, $s3);
        $this->assertStringContainsString('Email', $b3['error']);
        $this->assertSame([], $set);
        $this->assertSame($users, (int) $this->pdo->query('SELECT COUNT(*) FROM xit_users')->fetchColumn());
    }

    public function testLoginUniform401AndSuccess(): void
    {
        $name = 'log_' . bin2hex(random_bytes(6));
        $email = $name . '@example.test';
        $this->credits('POST', ['action' => 'signup'], ['email' => $email, 'username' => $name, 'password' => 'correct horse1'], null, $set);

        // Right password, email not confirmed yet: the code screen, not a session.
        $this->credits('POST', ['action' => 'login'], ['identifier' => $name, 'password' => 'correct horse1'], null, $set);
        [$sPending, $bPending] = $this->last();
        $this->assertSame(200, $sPending);
        $this->assertArrayHasKey('verify', $bPending['data']);
        $this->assertSame([], $set);
        $this->credits('POST', ['action' => 'verify_email'], ['code' => $this->lastCode()], null, $set);
        $this->assertSame(200, $this->last()[0]);

        $this->credits('POST', ['action' => 'login'], ['identifier' => $name, 'password' => 'wrong password'], null, $set);
        [$s1, $b1] = $this->last();
        $this->credits('POST', ['action' => 'login'], ['identifier' => 'nobody_' . $name, 'password' => 'wrong password'], null, $set);
        [$s2, $b2] = $this->last();
        $this->credits('POST', ['action' => 'login'], ['identifier' => 'nobody_' . $email, 'password' => 'wrong password'], null, $set);
        [$s2b, $b2b] = $this->last();
        $this->assertSame(401, $s1);
        $this->assertSame(401, $s2);
        $this->assertSame(401, $s2b);
        $this->assertSame($b1['error'], $b2['error']);
        $this->assertSame($b1['error'], $b2b['error']);
        $this->assertSame([], $set);

        $this->credits('POST', ['action' => 'login'], ['identifier' => $name, 'password' => 'correct horse1'], null, $set);
        [$s3, $b3] = $this->last();
        $this->assertSame(200, $s3);
        $this->assertSame($name, $b3['data']['user']['username']);
        $this->assertCount(1, $set);

        // Email login, case-insensitive.
        $set = [];
        $this->credits('POST', ['action' => 'login'], ['identifier' => strtoupper($email), 'password' => 'correct horse1'], null, $set);
        [$s4, $b4] = $this->last();
        $this->assertSame(200, $s4);
        $this->assertSame($name, $b4['data']['user']['username']);
        $this->assertStringNotContainsString('example.test', strtolower((string) json_encode($b4)));
        $this->assertCount(1, $set);
    }

    public function testMeReturnsGuestNullOrUser(): void
    {
        $uid = $this->createUser(4);

        $this->credits('GET', ['action' => 'me'], [], null);
        [$s0, $b0] = $this->last();
        $this->assertSame(200, $s0);
        $this->assertNull($b0['data']['user']);

        $this->credits('GET', ['action' => 'me'], [], $uid);
        [, $b1] = $this->last();
        $this->assertSame($uid, $b1['data']['user']['id']);
        $this->assertSame(4, $b1['data']['user']['balance']);
        $this->assertSame(['id', 'username', 'balance'], array_keys($b1['data']['user']));
    }
}
