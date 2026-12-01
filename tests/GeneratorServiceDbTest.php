<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/lib/search_service.php';
require_once __DIR__ . '/../api/explainers.php';

/**
 * PDO that fails on the ledger INSERT, to inject a database error after the
 * draft rows were written (inside the generator's own transaction).
 */
final class GeneratorFailingLedgerPdo extends PDO
{
    #[\ReturnTypeWillChange]
    public function prepare(string $query, array $options = [])
    {
        if (str_contains($query, 'INSERT INTO xit_credit_ledger')) {
            throw new PDOException('injected ledger failure');
        }
        return parent::prepare($query, $options);
    }
}

/**
 * Feature: landing-and-generator, DB properties 1, 2, 3, 4, 6, 7.
 * Uses fake Gemini transports only; no network.
 *
 * **Validates: Requirements 16.1, 16.2, 16.3, 16.4, 16.6, 16.7**
 */
final class GeneratorServiceDbTest extends CreditTestCase
{
    use TestTrait;

    private const LENSES = ['eli12', 'visual_analogy', 'technical_deep_dive'];

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    /** @var list<int> committed users to purge in tearDown */
    private array $purgeUsers = [];
    private int $textCalls = 0;
    private int $ttsCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'NARRATION_ENABLED'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=TEST-KEY-not-real');
        putenv('NARRATION_ENABLED=false');
        config_reset();
        $this->textCalls = 0;
        $this->ttsCalls = 0;
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->purgeUsers as $uid) {
            $this->purgeUser($uid);
        }
        $this->purgeUsers = [];
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    /** Member with a starting balance recorded through the ledger. */
    private function createFundedUser(int $balance): int
    {
        $id = $this->createUser(0);
        if ($balance > 0) {
            credit_apply($this->pdo, $id, $balance, 'adjustment');
        }
        return $id;
    }

    /** @return array{title:string,summary:string,body:string,video_script:string,scenes:list<array<string,mixed>>,tags:list<string>} */
    private function validOutput(string $title): array
    {
        return [
            'title' => $title,
            'summary' => 'A short summary of the topic that is long enough.',
            'body' => str_repeat('This is one sentence of the narration script. ', 8),
            'video_script' => str_repeat('This is one sentence of the narration script. ', 4),
            'scenes' => array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line of on-screen text.', 'items' => ['first', 'second'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'], range(0, 4)),
            'tags' => ['alpha', 'beta', 'gamma'],
        ];
    }

    private function uniqueTitle(): string
    {
        return 'Topic ' . bin2hex(random_bytes(6));
    }

    private function requestId(): string
    {
        return bin2hex(random_bytes(12));
    }

    private function envelope(string $text): string
    {
        return json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]);
    }

    /** Text transport returning $data; counts calls. */
    private function textTransport(array $data): callable
    {
        return function () use ($data): array {
            $this->textCalls++;
            return ['status' => 200, 'body' => $this->envelope(json_encode($data)), 'error' => null];
        };
    }

    /** Text transport returning a raw transport result; counts calls. */
    private function rawTransport(array $resp): callable
    {
        return function () use ($resp): array {
            $this->textCalls++;
            return $resp;
        };
    }

    private function ttsTransport(): callable
    {
        return function (): array {
            $this->ttsCalls++;
            $body = json_encode(['candidates' => [['content' => ['parts' => [['inlineData' => [
                'data' => base64_encode(str_repeat("\x00\x01", 1000)),
                'mimeType' => 'audio/L16;codec=pcm;rate=24000',
            ]]]]]]]);
            return ['status' => 200, 'body' => $body, 'error' => null];
        };
    }

    private function enableNarration(): void
    {
        putenv('NARRATION_ENABLED=true');
        config_reset();
    }

    /** @return list<string> */
    private function narrationFiles(): array
    {
        $files = glob(media_web_root() . '/uploads/narration/*.wav');
        return $files === false ? [] : array_values($files);
    }

    private function explainerCount(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_explainers WHERE creator_user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0:int,1:int,2:int,3:int} balance, ledger rows, explainers, narration files */
    private function snapshot(int $userId): array
    {
        return [
            $this->fetchBalance($userId),
            $this->ledgerCount($userId),
            $this->explainerCount($userId),
            count($this->narrationFiles()),
        ];
    }

    private function httpStatusOf(callable $fn): int
    {
        try {
            $fn();
        } catch (ApiError $e) {
            return $e->getHttpStatus();
        }
        $this->fail('Expected ApiError');
    }

    private function purgeUser(int $uid): void
    {
        $pdo = $this->pdo;
        $ids = $pdo->prepare('SELECT id FROM xit_explainers WHERE creator_user_id = ?');
        $ids->execute([$uid]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $pdo->prepare('DELETE FROM xit_explainer_tags WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainer_versions WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainers WHERE id = ?')->execute([$eid]);
        }
        $pdo->prepare('DELETE FROM xit_credit_ledger WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_wallets WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key = ?')->execute(['gen:u:' . $uid]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$uid]);
    }

    // ---- Property 1 ------------------------------------------------------

    /**
     * Property 1: a successful generation writes exactly one -20 explainer_generation
     * entry that references the new Draft, and balance equals the ledger sum.
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testSuccessDebitsExactlyOnceAndLedgerReconciles(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(20, 500), Generators::elements(self::LENSES))
            ->then(function (int $start, string $lens): void {
                $userId = $this->createFundedUser($start);
                $title = $this->uniqueTitle();
                $out = generator_generate(
                    $this->pdo,
                    $userId,
                    ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()],
                    $this->textTransport($this->validOutput($title))
                );

                $this->assertSame($start - GENERATION_COST, $out['balance']);
                $this->assertSame($start - GENERATION_COST, $this->fetchBalance($userId));
                $this->assertSame(GENERATION_COST, $out['cost']);

                $stmt = $this->pdo->prepare(
                    "SELECT amount, reference_type, reference_id FROM xit_credit_ledger
                     WHERE user_id = ? AND entry_type = 'explainer_generation'"
                );
                $stmt->execute([$userId]);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $this->assertCount(1, $rows);
                $this->assertSame(-GENERATION_COST, (int) $rows[0]['amount']);
                $this->assertSame('explainer', $rows[0]['reference_type']);
                $this->assertSame($out['draft']['id'], (int) $rows[0]['reference_id']);

                $rec = credit_reconcile($this->pdo, $userId);
                $this->assertSame($rec['balance'], $rec['ledger_sum']);

                $this->assertSame('draft', $out['draft']['status']);
                $this->assertSame(1, $out['draft']['version']);
                $this->assertSame($lens, $out['draft']['lens']);
                $this->assertSame($title, $out['draft']['title']);
                $this->assertSame(['alpha', 'beta', 'gamma'], $out['draft']['tags']);
                $this->assertSame(1, $this->explainerCount($userId));

                // generate makes no image call: every stored scene keeps its image_prompt and a null image_url.
                $stmt = $this->pdo->prepare('SELECT scenes_json FROM xit_explainer_versions WHERE explainer_id = ?');
                $stmt->execute([$out['draft']['id']]);
                $stored = json_decode((string) $stmt->fetchColumn(), true);
                $this->assertCount(5, $stored);
                foreach ($stored as $scene) {
                    $this->assertSame(['start', 'duration', 'heading', 'text', 'items', 'theme', 'image_prompt', 'image_url'], array_keys($scene));
                    $this->assertNotSame('', $scene['image_prompt']);
                    $this->assertNull($scene['image_url']);
                }
            });
    }

    // ---- Property 2 ------------------------------------------------------

    /**
     * Property 2: any failure before the transaction (validation, transport,
     * invalid output, duplicate title) leaves balance, ledger, drafts and files unchanged.
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testFailuresChangeNothing(): void
    {
        $this->enableNarration();
        $cases = ['bad_input', 'timeout', 'upstream_429', 'http_500', 'malformed', 'short_script', 'few_tags', 'duplicate_title'];

        $this->limitTo(100)
            ->forAll(Generators::choose(20, 300), Generators::elements($cases), Generators::elements(self::LENSES))
            ->then(function (int $start, string $case, string $lens): void {
                $userId = $this->createFundedUser($start);
                $topic = $this->uniqueTitle();
                $body = ['topic' => $topic, 'lens' => $lens, 'request_id' => $this->requestId()];
                $good = $this->validOutput($this->uniqueTitle());

                switch ($case) {
                    case 'bad_input':
                        $body['topic'] = '   ';
                        $transport = $this->textTransport($good);
                        $expected = 400;
                        break;
                    case 'timeout':
                        $transport = $this->rawTransport(['status' => 0, 'body' => null, 'error' => 'timeout']);
                        $expected = 503;
                        break;
                    case 'upstream_429':
                        $transport = $this->rawTransport(['status' => 429, 'body' => '{}', 'error' => null]);
                        $expected = 503;
                        break;
                    case 'http_500':
                        $transport = $this->rawTransport(['status' => 500, 'body' => '{}', 'error' => null]);
                        $expected = 503;
                        break;
                    case 'malformed':
                        $transport = $this->rawTransport(['status' => 200, 'body' => '{not json', 'error' => null]);
                        $expected = 502;
                        break;
                    case 'short_script':
                        $transport = $this->textTransport(['video_script' => 'too short'] + $good);
                        $expected = 502;
                        break;
                    case 'few_tags':
                        $transport = $this->textTransport(['tags' => ['one', 'two']] + $good);
                        $expected = 502;
                        break;
                    default: // duplicate_title: a published explainer already has this title
                        $other = $this->createUser(0);
                        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'published\', ?)')
                            ->execute(['dup-' . bin2hex(random_bytes(6)), $topic, $other]);
                        $transport = $this->textTransport($good);
                        $expected = 409;
                        break;
                }

                $before = $this->snapshot($userId);
                $status = $this->httpStatusOf(fn () => generator_generate($this->pdo, $userId, $body, $transport, $this->ttsTransport()));
                $this->assertSame($expected, $status, $case);
                $this->assertSame($before, $this->snapshot($userId), $case);
                if ($case === 'bad_input' || $case === 'duplicate_title') {
                    $this->assertSame(0, $this->textCalls, $case);
                }
                $this->assertSame(0, $this->ttsCalls, $case);
            });
    }

    /**
     * Property 2: a database error after the draft, version and tag inserts rolls
     * back everything and deletes the narration file written for the attempt.
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testDatabaseErrorAfterDraftInsertRollsBackAndRemovesAudio(): void
    {
        $this->enableNarration();
        $userId = $this->createFundedUser(100);
        $this->purgeUsers[] = $userId;
        $this->pdo->commit(); // the generator must run its own real transaction

        $dsn = (string) getenv('TEST_DB_DSN');
        $user = getenv('TEST_DB_USER');
        $pass = getenv('TEST_DB_PASS');
        $failing = new GeneratorFailingLedgerPdo($dsn, $user === false ? null : $user, $pass === false ? null : $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $before = $this->snapshot($userId);
        $this->assertSame(1, $before[1]);

        $status = $this->httpStatusOf(fn () => generator_generate(
            $failing,
            $userId,
            ['topic' => 'Rainbows', 'lens' => 'eli12', 'request_id' => $this->requestId()],
            $this->textTransport($this->validOutput($this->uniqueTitle())),
            $this->ttsTransport()
        ));

        $this->assertSame(503, $status);
        $this->assertSame(1, $this->ttsCalls, 'narration was written before the failure');
        $this->assertFalse($failing->inTransaction());
        $this->assertSame($before, $this->snapshot($userId));
        $this->assertSame(100, $this->fetchBalance($userId));
    }

    // ---- Property 3 ------------------------------------------------------

    /** Property 3: a balance below 20 makes no Gemini call and writes nothing. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testBalanceBelowCostMakesNoCallAndWritesNothing(): void
    {
        $this->enableNarration();
        $this->limitTo(100)
            ->forAll(Generators::choose(0, GENERATION_COST - 1), Generators::elements(self::LENSES))
            ->then(function (int $start, string $lens): void {
                $userId = $this->createFundedUser($start);
                $before = $this->snapshot($userId);
                $calls = $this->textCalls;

                $status = $this->httpStatusOf(fn () => generator_generate(
                    $this->pdo,
                    $userId,
                    ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()],
                    $this->textTransport($this->validOutput($this->uniqueTitle())),
                    $this->ttsTransport()
                ));

                $this->assertSame(409, $status);
                $this->assertSame($calls, $this->textCalls, 'no text call');
                $this->assertSame(0, $this->ttsCalls, 'no narration call');
                $this->assertSame($before, $this->snapshot($userId));
            });
    }

    // ---- Property 4 ------------------------------------------------------

    /** Property 4: repeating a Request_Id gives one debit, one Draft and one Gemini call. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testRequestIdIsIdempotent(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(20, 300), Generators::elements(self::LENSES))
            ->then(function (int $start, string $lens): void {
                $userId = $this->createFundedUser($start);
                $body = ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()];
                $transport = $this->textTransport($this->validOutput($this->uniqueTitle()));
                $callsBefore = $this->textCalls;

                $first = generator_generate($this->pdo, $userId, $body, $transport);
                $second = generator_generate($this->pdo, $userId, $body, $transport);

                $this->assertSame($callsBefore + 1, $this->textCalls);
                $this->assertSame($first['draft']['id'], $second['draft']['id']);
                $this->assertSame($start - GENERATION_COST, $second['balance']);
                $this->assertSame($start - GENERATION_COST, $this->fetchBalance($userId));
                $this->assertSame(1, $this->explainerCount($userId));

                $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM xit_credit_ledger WHERE user_id = ? AND idempotency_key = ?');
                $stmt->execute([$userId, 'generate:' . $body['request_id']]);
                $this->assertSame(1, (int) $stmt->fetchColumn());
            });
    }

    // ---- Property 6 ------------------------------------------------------

    /** Property 6: a Draft is invisible to list, detail and search until published. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testDraftsAreInvisibleUntilPublished(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::elements(self::LENSES))
            ->then(function (string $lens): void {
                $userId = $this->createFundedUser(100);
                $title = $this->uniqueTitle();
                $out = generator_generate(
                    $this->pdo,
                    $userId,
                    ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()],
                    $this->textTransport($this->validOutput($title))
                );
                $id = $out['draft']['id'];
                $slug = $out['draft']['slug'];

                $listIds = fn (): array => array_column(explainers_list($this->pdo, ['limit' => '50'])['items'], 'id');
                $searchIds = fn (): array => array_column(search_direct($this->pdo, mb_strtolower($title, 'UTF-8')), 'id');

                // Hidden while a draft.
                $this->assertNotContains($id, $listIds());
                $this->assertNotContains($id, $searchIds());
                $this->assertSame(404, $this->httpStatusOf(fn () => explainers_detail($this->pdo, ['id' => (string) $id])));
                $this->assertSame(404, $this->httpStatusOf(fn () => explainers_detail($this->pdo, ['slug' => $slug])));

                // Visible after publish.
                generator_publish($this->pdo, $userId, $id);
                $this->assertContains($id, $listIds());
                $this->assertContains($id, $searchIds());
                $this->assertSame($id, explainers_detail($this->pdo, ['id' => (string) $id])['id']);
                $this->assertSame($id, explainers_detail($this->pdo, ['slug' => $slug])['id']);
            });
    }

    // ---- Property 7 ------------------------------------------------------

    /** Property 7: only the creator can publish; publishing again is idempotent. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testPublishOwnershipAndIdempotence(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::elements(self::LENSES))
            ->then(function (string $lens): void {
                $owner = $this->createFundedUser(100);
                $other = $this->createFundedUser(100);
                $out = generator_generate(
                    $this->pdo,
                    $owner,
                    ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()],
                    $this->textTransport($this->validOutput($this->uniqueTitle()))
                );
                $id = $out['draft']['id'];
                $statusOf = function () use ($id): string {
                    $stmt = $this->pdo->prepare('SELECT status FROM xit_explainers WHERE id = ?');
                    $stmt->execute([$id]);
                    return (string) $stmt->fetchColumn();
                };

                // Non-creator: 404, nothing changes.
                $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $other, $id)));
                $this->assertSame('draft', $statusOf());
                $this->assertSame($id, generator_load_owned($this->pdo, $owner, $id)['id']);
                $this->assertNull(generator_load_owned($this->pdo, $other, $id));

                // Unknown id: 404.
                $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $owner, $id + 1000000)));

                // Creator: published, and a repeat returns the same result.
                $first = generator_publish($this->pdo, $owner, $id);
                $second = generator_publish($this->pdo, $owner, $id);
                $this->assertSame('published', $first['status']);
                $this->assertSame($first, $second);
                $this->assertSame('published', $statusOf());
                $this->assertSame(0, generator_my_space($this->pdo, $owner, 'drafts', 6, 0)['total']);

                // Non-creator still gets 404 once published.
                $this->assertSame(404, $this->httpStatusOf(fn () => generator_publish($this->pdo, $other, $id)));
            });
    }
}
