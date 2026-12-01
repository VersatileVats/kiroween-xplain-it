<?php

declare(strict_types=1);

require_once __DIR__ . '/../api/lib/envelope.php';
require_once __DIR__ . '/../api/lib/validation.php';
require_once __DIR__ . '/../api/credits.php';
require_once __DIR__ . '/../api/explainers.php';
require_once __DIR__ . '/../api/search.php';

use PHPUnit\Framework\TestCase;

/**
 * Endpoint tests that need no database: every path here is rejected
 * (405 / 400 / 401) before any query runs. The PDO is an uninitialized stub
 * that throws on use, so a pass proves the DB was never touched.
 * DB-backed paths live in EndpointsDbTest.php.
 *
 * Validates: Requirements 3.3, 3.4, 3.5, 4.4, 4.5, 6.7, 8.6, 13.4, 13.5
 */
final class EndpointsTest extends TestCase
{
    private PDO $pdo;

    /** @var array<string,string|false> */
    private array $prevEnv = [];

    private function setEnv(string $key, ?string $value): void
    {
        if (!array_key_exists($key, $this->prevEnv)) {
            $this->prevEnv[$key] = getenv($key);
        }
        putenv($value === null ? $key : $key . '=' . $value);
        config_reset();
    }

    protected function setUp(): void
    {
        parent::setUp();
        envelope_test_mode(true);
        $this->pdo = new class extends PDO {
            public function __construct()
            {
            }
        };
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

    public function testRemovedUsersAndSwitchActionsAreUnknown(): void
    {
        $this->credits('GET', ['action' => 'users']);
        $this->assertError(400);
        $this->credits('POST', ['action' => 'switch'], ['user_id' => 1]);
        $this->assertError(400);
    }

    public function testSignupLoginLogoutRejectWrongMethodContentTypeAndBadFields(): void
    {
        foreach (['signup', 'login', 'logout'] as $action) {
            $this->credits('GET', ['action' => $action]);
            $this->assertError(405);
            $this->credits('POST', ['action' => $action], [], null, 'text/plain');
            $this->assertError(415);
        }

        $this->credits('POST', ['action' => 'login'], ['identifier' => 'bob'], null, 'application/json');
        $this->assertError(400);
        $this->credits('POST', ['action' => 'login'], ['identifier' => ['x'], 'password' => 'abcdefgh'], null, 'application/json');
        $this->assertError(400);
        $this->credits('POST', ['action' => 'login'], ['username' => 'bob', 'password' => 'abcdefgh'], null, 'application/json');
        $this->assertError(400);

        $this->credits('POST', ['action' => 'signup'], ['email' => 'bob@example.com', 'username' => 'bob', 'password' => 'abcdefgh'], null, 'application/json', 5000);
        $this->assertError(413);
    }

    public function testSignupValidationRejectsBadInputBeforeAnyQuery(): void
    {
        $ok = 'good@example.com';
        $bad = [
            [$ok, 'ab', 'abcdefgh'],
            [$ok, str_repeat('a', 31), 'abcdefgh'],
            [$ok, 'bad name', 'abcdefgh'],
            [$ok, 'bad-name', 'abcdefgh'],
            [$ok, 'a@b.com', 'abcdefgh'],
            [$ok, 'good_name', 'short'],
            [$ok, 'good_name', str_repeat('p', 73)],
            ['', 'good_name', 'abcdefgh'],
            ['not-an-email', 'good_name', 'abcdefgh'],
            ['a@b', 'good_name', 'abcdefgh'],
            [str_repeat('a', 250) . '@b.com', 'good_name', 'abcdefgh'],
        ];
        foreach ($bad as [$e, $u, $p]) {
            $this->credits('POST', ['action' => 'signup'], ['email' => $e, 'username' => $u, 'password' => $p], null, 'application/json');
            $this->assertError(400);
        }
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function last(): array
    {
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        return [$r['status'], $decoded];
    }

    private function assertError(int $status): void
    {
        [$s, $body] = $this->last();
        $this->assertSame($status, $s);
        $this->assertFalse($body['ok']);
        $this->assertIsString($body['error']);
    }

    /** @param array<string,mixed> $query @param array<string,mixed> $body */
    private function credits(
        string $method,
        array $query,
        array $body = [],
        ?int $userId = null,
        ?string $contentType = null,
        ?int $contentLength = null
    ): void {
        $set = static function (int $id): void {
        };
        envelope_handle(fn () => envelope_success(
            credits_dispatch(
                $this->pdo,
                $method,
                $query,
                $body,
                static fn () => $userId,
                $set,
                '',
                $contentType,
                $contentLength
            )
        ));
    }

    /** @param array<string,mixed> $query */
    private function explainers(string $method, array $query): void
    {
        explainers_handle($this->pdo, $method, $query);
    }

    /** @param array<string,mixed> $query */
    private function search(string $method, array $query): void
    {
        envelope_handle(fn () => search_handle($this->pdo, $method, $query, 's:test'));
    }

    // ---- 405 method dispatch ----

    public function testCreditsWrongMethodIs405(): void
    {
        foreach (['balance', 'ledger', 'me'] as $action) {
            $this->credits('POST', ['action' => $action], [], 1);
            $this->assertError(405);
        }
    }

    /**
     * Spec 02 supersedes spec-01 8.10 ("no write operation on explainers"):
     * POST is allowed only for action=generate|publish. Everything else stays 405.
     */
    public function testExplainersUnsupportedMethodOrActionIs405(): void
    {
        foreach (['PUT', 'DELETE', 'PATCH'] as $m) {
            $this->explainers($m, []);
            $this->assertError(405);
            $this->explainers($m, ['action' => 'generate']);
            $this->assertError(405);
        }
        foreach ([[], ['action' => 'bogus'], ['action' => 'my_draft']] as $q) {
            $this->explainers('POST', $q);
            $this->assertError(405);
        }
    }

    public function testExplainersWriteActionsRequireSignIn(): void
    {
        $noUser = static fn () => null;
        foreach ([['POST', 'generate'], ['POST', 'publish'], ['POST', 'scene_image'], ['GET', 'my_space'], ['GET', 'draft']] as [$m, $action]) {
            explainers_handle($this->pdo, $m, ['action' => $action], [], $noUser, 'application/json');
            $this->assertError(401);
        }
    }

    public function testSearchNonGetIs405(): void
    {
        foreach (['POST', 'PUT', 'DELETE'] as $m) {
            $this->search($m, ['q' => 'gravity']);
            $this->assertError(405);
        }
    }

    // ---- 400 validation ----

    public function testCreditsMissingOrUnknownActionIs400(): void
    {
        $this->credits('GET', []);
        $this->assertError(400);
        $this->credits('GET', ['action' => 'nope']);
        $this->assertError(400);
    }

    public function testExplainersInvalidParamsAre400(): void
    {
        $cases = [
            ['lens' => 'bogus'],
            ['limit' => '0'],
            ['limit' => '51'],
            ['offset' => '-1'],
            ['version' => '1'],
            ['slug' => 'a', 'id' => '1'],
            ['id' => '0'],
            ['id' => 'abc'],
            ['slug' => ''],
            ['slug' => str_repeat('a', 121)],
            ['slug' => "\xC3\x28"],
            ['slug' => 'x', 'version' => '0'],
            ['slug' => 'x', 'version' => 'abc'],
        ];
        foreach ($cases as $q) {
            $this->explainers('GET', $q);
            $this->assertError(400);
        }
    }

    public function testSearchInvalidQueryIs400(): void
    {
        foreach ([[], ['q' => ''], ['q' => '   '], ['q' => ['a']], ['q' => "a\tb"], ['q' => "\xC3\x28"], ['q' => str_repeat('a', 201)]] as $q) {
            $this->search('GET', $q);
            $this->assertError(400);
        }
    }

    // ---- 401 without active user ----

    public function testCreditsBalanceAndLedgerWithoutUserAre401(): void
    {
        $this->credits('GET', ['action' => 'balance']);
        $this->assertError(401);
        $this->credits('GET', ['action' => 'ledger']);
        $this->assertError(401);
    }

    public function testErrorEnvelopeShape(): void
    {
        $this->credits('GET', ['action' => 'balance']);
        [, $body] = $this->last();
        $this->assertSame(['ok', 'error'], array_keys($body));
    }
}
