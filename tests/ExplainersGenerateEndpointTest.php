<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/media.php';
require_once __DIR__ . '/../api/explainers.php';

/**
 * Endpoint-level checks for POST api/explainers.php?action=generate and publish.
 * Calls explainers_handle() with injected user id, content type and fake Gemini
 * transports. No network. Requires the test database.
 *
 * Covers status codes 200, 400, 401, 404, 409, 415, 429, 502, 503 and checks that
 * no response contains the API key or any email address.
 *
 * **Validates: Requirements 8.7, 14.4, 14.6**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class ExplainersGenerateEndpointTest extends CreditTestCase
{
    private const KEY = 'TEST-KEY-not-real-9f3a';

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $textCalls = 0;
    private int $ttsCalls = 0;
    /** @var list<string> relative media paths to delete in tearDown */
    private array $createdMedia = [];
    /** @var list<int> users committed mid-test (delete_draft runs its own transaction) */
    private array $purgeUsers = [];
    /** @var list<string> every response body seen, for the leak scan */
    private array $bodies = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['GEMINI_API_KEY', 'NARRATION_ENABLED'] as $k) {
            $this->prevEnv[$k] = getenv($k);
        }
        $GLOBALS['__config_paths'] = [];
        putenv('GEMINI_API_KEY=' . self::KEY);
        putenv('NARRATION_ENABLED=false');
        config_reset();
        envelope_test_mode(true);
        $this->textCalls = 0;
        $this->ttsCalls = 0;
        $this->createdMedia = [];
        $this->purgeUsers = [];
        $this->bodies = [];
    }

    protected function tearDown(): void
    {
        envelope_test_mode(false);
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->createdMedia as $path) {
            media_delete($path);
        }
        $this->createdMedia = [];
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

    private function funded(int $balance): int
    {
        $id = $this->createUser(0);
        if ($balance > 0) {
            credit_apply($this->pdo, $id, $balance, 'adjustment');
        }
        return $id;
    }

    private function requestId(): string
    {
        return bin2hex(random_bytes(12));
    }

    private function geminiOutput(string $title): array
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

    private function okTransport(array $data): callable
    {
        return function () use ($data): array {
            $this->textCalls++;
            $env = json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]]);
            return ['status' => 200, 'body' => $env, 'error' => null];
        };
    }

    private function rawTransport(array $resp): callable
    {
        return function () use ($resp): array {
            $this->textCalls++;
            return $resp;
        };
    }

    /**
     * Call the handler and return [httpStatus, decoded body].
     *
     * @param array|callable|null $body
     * @return array{0:int,1:array<string,mixed>}
     */
    private function call(
        string $method,
        array $query,
        $body,
        ?int $userId,
        ?string $contentType = 'application/json',
        ?callable $text = null,
        ?callable $tts = null
    ): array {
        explainers_handle($this->pdo, $method, $query, $body, static fn () => $userId, $contentType, $text, $tts);
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $this->bodies[] = $r['body'];
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        return [$r['status'], $decoded];
    }

    private function generate(?int $userId, array $body, ?callable $text = null, ?string $contentType = 'application/json'): array
    {
        return $this->call('POST', ['action' => 'generate'], $body, $userId, $contentType, $text);
    }

    private function validBody(string $topic = 'Rainbows', string $lens = 'eli12'): array
    {
        return ['topic' => $topic, 'lens' => $lens, 'request_id' => $this->requestId()];
    }

    private function assertError(int $expected, array $result): void
    {
        $this->assertSame($expected, $result[0]);
        $this->assertFalse($result[1]['ok']);
        $this->assertIsString($result[1]['error']);
        $this->assertArrayNotHasKey('data', $result[1]);
    }

    private function assertNoLeaks(string $email = ''): void
    {
        $this->assertNotSame([], $this->bodies);
        foreach ($this->bodies as $body) {
            $this->assertStringNotContainsString(self::KEY, $body);
            $this->assertStringNotContainsString('GEMINI_API_KEY', $body);
            $this->assertStringNotContainsString('key=', $body);
            $this->assertSame(0, preg_match('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', $body), 'email in response');
            if ($email !== '') {
                $this->assertStringNotContainsString($email, $body);
            }
        }
    }

    private function emailOf(int $userId): string
    {
        $stmt = $this->pdo->prepare('SELECT email FROM xit_users WHERE id = ?');
        $stmt->execute([$userId]);
        return (string) $stmt->fetchColumn();
    }

    // ---- 200 -------------------------------------------------------------

    public function testGenerateSucceedsAndReturnsDraftBalanceAndCost(): void
    {
        $uid = $this->funded(100);
        $title = 'Topic ' . bin2hex(random_bytes(6));
        [$status, $body] = $this->generate($uid, $this->validBody(), $this->okTransport($this->geminiOutput($title)));

        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertSame(80, $body['data']['balance']);
        $this->assertSame(20, $body['data']['cost']);
        $this->assertSame('draft', $body['data']['draft']['status']);
        $this->assertSame($title, $body['data']['draft']['title']);
        $this->assertSame(80, $this->fetchBalance($uid));

        $this->assertNoLeaks($this->emailOf($uid));
    }

    /** @return array{0:string,1:string} body and summary of the first version of a draft */
    private function storedBodyAndSummary(int $explainerId): array
    {
        $stmt = $this->pdo->prepare('SELECT body, summary FROM xit_explainer_versions WHERE explainer_id = ? ORDER BY version_number ASC LIMIT 1');
        $stmt->execute([$explainerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return [(string) $row['body'], (string) $row['summary']];
    }

    /** Gemini output with a long single-block body (8 sentences) and a 3-sentence summary. */
    private function unformattedOutput(string $title): array
    {
        $out = $this->geminiOutput($title);
        $out['summary'] = 'Rainbows are made of light and water. Each color bends by a different amount. People often see them after rain.';
        $out['body'] = implode(' ', [
            'A rainbow is an arc of colors in the sky.',
            'It shows up when sunlight meets drops of water.',
            'Light enters each drop and slows down a little.',
            'The drop bends the light and splits it into colors.',
            'Red bends the least and violet bends the most.',
            'The light bounces off the back of the drop.',
            'It then leaves the drop at a slightly different angle.',
            'You see the colors when the sun is behind you.',
        ]);
        return $out;
    }

    public function testGenerateFormatsBodyIntoParagraphsAndTrimsSummary(): void
    {
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);
        $title = 'Topic ' . bin2hex(random_bytes(6));
        [$status, $body] = $this->generate($uid, $this->validBody(), $this->okTransport($this->unformattedOutput($title)));

        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertSame(20, $body['data']['cost']);
        $this->assertSame(80, $body['data']['balance']);
        $this->assertSame(80, $this->fetchBalance($uid));
        $this->assertSame($ledger + 1, $this->ledgerCount($uid), 'one debit row, as before the feature');
        $this->assertSame(1, $this->textCalls, 'formatting adds no Gemini call');

        [$savedBody, $savedSummary] = $this->storedBodyAndSummary((int) $body['data']['draft']['id']);
        $this->assertSame(1, preg_match('/\n[ \t]*\n/', $savedBody), 'body has a paragraph break');
        $this->assertSame('Rainbows are made of light and water. Each color bends by a different amount.', $savedSummary);

        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testThrowingParagraphFormatterSavesUnformattedTextAndStillCharges(): void
    {
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);
        $title = 'Topic ' . bin2hex(random_bytes(6));
        $data = $this->unformattedOutput($title);

        $result = generator_generate(
            $this->pdo,
            $uid,
            $this->validBody(),
            $this->okTransport($data),
            null,
            static function (array $clean): array {
                throw new RuntimeException('boom');
            }
        );

        $this->assertSame(20, $result['cost']);
        $this->assertSame(80, $result['balance']);
        $this->assertSame(80, $this->fetchBalance($uid));
        $this->assertSame($ledger + 1, $this->ledgerCount($uid));
        $this->assertSame(1, $this->textCalls);

        [$savedBody, $savedSummary] = $this->storedBodyAndSummary((int) $result['draft']['id']);
        $this->assertSame(0, preg_match('/\n[ \t]*\n/', $savedBody), 'body left unformatted');
        $this->assertSame($data['body'], $savedBody);
        $this->assertSame($data['summary'], $savedSummary);
    }

    public function testPublishAndMyDraftReturn200ForOwner(): void
    {
        $uid = $this->funded(100);
        $title = 'Topic ' . bin2hex(random_bytes(6));
        [, $gen] = $this->generate($uid, $this->validBody(), $this->okTransport($this->geminiOutput($title)));
        $id = $gen['data']['draft']['id'];

        [$s1, $b1] = $this->call('GET', ['action' => 'draft', 'id' => $id], null, $uid);
        $this->assertSame(200, $s1);
        $this->assertSame($id, $b1['data']['draft']['id']);

        [$s1b, $b1b] = $this->call('GET', ['action' => 'my_space', 'tab' => 'drafts'], null, $uid);
        $this->assertSame(200, $s1b);
        $this->assertSame(6, $b1b['data']['limit']);
        $this->assertSame($id, $b1b['data']['items'][0]['id']);

        [$s2, $b2] = $this->call('POST', ['action' => 'publish'], ['id' => $id], $uid);
        $this->assertSame(200, $s2);
        $this->assertSame('published', $b2['data']['explainer']['status']);

        [$s3, $b3] = $this->call('GET', ['action' => 'my_space', 'tab' => 'drafts'], null, $uid);
        $this->assertSame(200, $s3);
        $this->assertSame(0, $b3['data']['total']);

        [$s4] = $this->call('GET', ['action' => 'draft', 'id' => $id + 1000000], null, $uid);
        $this->assertSame(404, $s4);
        [$s5] = $this->call('GET', ['action' => 'my_space', 'tab' => 'bogus'], null, $uid);
        $this->assertSame(400, $s5);

        $this->assertNoLeaks($this->emailOf($uid));
    }

    // ---- 400 -------------------------------------------------------------

    public function testInvalidInputReturns400WithoutGeminiCallOrCharge(): void
    {
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);
        $transport = $this->okTransport($this->geminiOutput('Never used'));

        $good = $this->validBody();
        $cases = [
            'blank topic' => ['topic' => '   '] + $good,
            'missing topic' => array_diff_key($good, ['topic' => 1]),
            'long topic' => ['topic' => str_repeat('a', 121)] + $good,
            'bad lens' => ['lens' => 'nope'] + $good,
            'bad request_id' => ['request_id' => 'short'] + $good,
        ];
        foreach ($cases as $name => $body) {
            $this->assertError(400, $this->generate($uid, $body, $transport));
        }
        $this->assertSame(0, $this->textCalls);
        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));

        // Body that is not a JSON object.
        $this->assertError(400, $this->call('POST', ['action' => 'generate'], static fn () => 'text', $uid));
        // Publish with a non-integer id.
        $this->assertError(400, $this->call('POST', ['action' => 'publish'], ['id' => 'abc'], $uid));

        $this->assertNoLeaks();
    }

    // ---- 401 -------------------------------------------------------------

    public function testGuestAndUnknownUserGet401(): void
    {
        $transport = $this->okTransport($this->geminiOutput('Never used'));

        $this->assertError(401, $this->generate(null, $this->validBody(), $transport));
        $this->assertError(401, $this->call('POST', ['action' => 'publish'], ['id' => 1], null));
        $this->assertError(401, $this->call('GET', ['action' => 'my_space', 'tab' => 'drafts'], null, null));
        $this->assertError(401, $this->call('GET', ['action' => 'draft', 'id' => 1], null, null));
        // A session id that has no user row counts as a guest.
        $this->assertError(401, $this->generate(2147483000, $this->validBody(), $transport));

        $this->assertSame(0, $this->textCalls);
        $this->assertNoLeaks();
    }

    // ---- 404 -------------------------------------------------------------

    public function testPublishUnknownOrForeignDraftReturns404(): void
    {
        $owner = $this->funded(100);
        $other = $this->funded(100);
        [, $gen] = $this->generate($owner, $this->validBody(), $this->okTransport($this->geminiOutput('Topic ' . bin2hex(random_bytes(6)))));
        $id = $gen['data']['draft']['id'];

        $this->assertError(404, $this->call('POST', ['action' => 'publish'], ['id' => $id], $other));
        $this->assertError(404, $this->call('POST', ['action' => 'publish'], ['id' => $id + 1000000], $owner));

        $stmt = $this->pdo->prepare('SELECT status FROM xit_explainers WHERE id = ?');
        $stmt->execute([$id]);
        $this->assertSame('draft', $stmt->fetchColumn());

        $this->assertNoLeaks($this->emailOf($owner));
    }

    // ---- 409 -------------------------------------------------------------

    public function testInsufficientCreditsReturns409WithoutGeminiCall(): void
    {
        $uid = $this->funded(19);
        $result = $this->generate($uid, $this->validBody(), $this->okTransport($this->geminiOutput('Never used')));

        $this->assertError(409, $result);
        $this->assertSame(0, $this->textCalls);
        $this->assertSame(19, $this->fetchBalance($uid));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testDuplicatePublishedTitleReturns409(): void
    {
        $creator = $this->createUser(0);
        $uid = $this->funded(100);
        $topic = 'Dup ' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'published\', ?)')
            ->execute(['dup-' . bin2hex(random_bytes(6)), $topic, $creator]);

        $result = $this->generate($uid, $this->validBody($topic), $this->okTransport($this->geminiOutput('Never used')));

        $this->assertError(409, $result);
        $this->assertSame(0, $this->textCalls);
        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertNoLeaks($this->emailOf($creator));
    }

    // ---- 415 -------------------------------------------------------------

    public function testNonJsonContentTypeReturns415(): void
    {
        $uid = $this->funded(100);
        $transport = $this->okTransport($this->geminiOutput('Never used'));

        foreach (['text/plain', 'application/x-www-form-urlencoded', null] as $type) {
            $this->assertError(415, $this->generate($uid, $this->validBody(), $transport, $type));
        }
        $this->assertError(415, $this->call('POST', ['action' => 'publish'], ['id' => 1], $uid, 'text/plain'));

        // A charset parameter is accepted.
        $title = 'Topic ' . bin2hex(random_bytes(6));
        $ok = $this->generate($uid, $this->validBody(), $this->okTransport($this->geminiOutput($title)), 'application/json; charset=utf-8');
        $this->assertSame(200, $ok[0]);

        $this->assertSame(1, $this->textCalls);
        $this->assertNoLeaks();
    }

    // ---- 429 -------------------------------------------------------------

    public function testFourthRequestInAWindowReturns429(): void
    {
        $uid = $this->funded(200);
        $transport = $this->rawTransport(['status' => 0, 'body' => null, 'error' => 'timeout']);

        for ($i = 0; $i < GENERATION_RATE_LIMIT; $i++) {
            $this->assertError(503, $this->generate($uid, $this->validBody(), $transport));
        }
        $calls = $this->textCalls;
        $this->assertError(429, $this->generate($uid, $this->validBody(), $transport));
        $this->assertSame($calls, $this->textCalls, 'no Gemini call when rate limited');
        $this->assertSame(200, $this->fetchBalance($uid));

        $this->assertNoLeaks($this->emailOf($uid));
    }

    // ---- 502 / 503 -------------------------------------------------------

    public function testInvalidGeminiOutputReturns502AndDoesNotCharge(): void
    {
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);

        $malformed = $this->rawTransport(['status' => 200, 'body' => '{not json', 'error' => null]);
        $this->assertError(502, $this->generate($uid, $this->validBody(), $malformed));

        $fewTags = $this->okTransport(['tags' => ['one']] + $this->geminiOutput('Topic ' . bin2hex(random_bytes(6))));
        $this->assertError(502, $this->generate($uid, $this->validBody(), $fewTags));

        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testGeminiUnavailableReturns503AndDoesNotCharge(): void
    {
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);

        $responses = [
            'timeout' => ['status' => 0, 'body' => null, 'error' => 'timeout'],
            'upstream 429' => ['status' => 429, 'body' => '{}', 'error' => null],
            'upstream 500' => ['status' => 500, 'body' => '{}', 'error' => null],
        ];
        // Stay under the rate limit: one request per case.
        foreach ($responses as $resp) {
            $this->assertError(503, $this->generate($uid, $this->validBody(), $this->rawTransport($resp)));
        }

        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testUpstreamErrorBodyContainingKeyIsNotEchoed(): void
    {
        $uid = $this->funded(100);
        $leaky = $this->rawTransport([
            'status' => 500,
            'body' => json_encode(['error' => ['message' => 'bad key=' . self::KEY . ' owner leak@example.com']]),
            'error' => 'curl error key=' . self::KEY,
        ]);

        $this->assertError(503, $this->generate($uid, $this->validBody(), $leaky));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    // ---- narrate / delete_draft / draft ownership -------------------------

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

    /** Insert a draft (or published) explainer with one version, two tags, optional narration file. */
    private function insertExplainer(int $ownerId, string $status = 'draft', ?string $narrationPath = null): int
    {
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute(['ep-' . bin2hex(random_bytes(8)), 'Endpoint test ' . bin2hex(random_bytes(4)), $status, $ownerId]);
        $id = (int) $this->pdo->lastInsertId();
        $scenes = array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene', 'text' => 'Line.', 'items' => ['a'], 'theme' => 'amber'], range(0, 4));
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions
                (explainer_id, version_number, lens, summary, body, video_script, scenes_json, narration_path, media_path)
             VALUES (?, 1, \'eli12\', ?, ?, ?, ?, ?, NULL)'
        )->execute([
            $id,
            'A short summary of the topic that is long enough.',
            str_repeat('This is one sentence of the body. ', 8),
            'A short narration script for the video.',
            json_encode($scenes),
            $narrationPath,
        ]);
        foreach (['alpha', 'beta'] as $tag) {
            $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')->execute([$id, $tag]);
        }
        return $id;
    }

    private function countWhere(string $sql, int $id): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0:int,1:int,2:int} explainer, version and tag rows */
    private function rowCounts(int $id): array
    {
        return [
            $this->countWhere('SELECT COUNT(*) FROM xit_explainers WHERE id = ?', $id),
            $this->countWhere('SELECT COUNT(*) FROM xit_explainer_versions WHERE explainer_id = ?', $id),
            $this->countWhere('SELECT COUNT(*) FROM xit_explainer_tags WHERE explainer_id = ?', $id),
        ];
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
        $pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key LIKE ?')->execute(['%:u:' . $uid]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$uid]);
    }

    public function testNarrateReturnsDraftWithNarrationForOwnerAndChargesNothing(): void
    {
        $this->enableNarration();
        $uid = $this->funded(100);
        $ledger = $this->ledgerCount($uid);
        $id = $this->insertExplainer($uid);

        [$status, $body] = $this->call('POST', ['action' => 'narrate'], ['id' => $id], $uid, 'application/json', null, $this->ttsTransport());
        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $draft = $body['data']['draft'];
        $this->assertSame($id, $draft['id']);
        $this->assertTrue($draft['has_narration']);
        $this->assertMatchesRegularExpression('#\Auploads/narration/[A-Za-z0-9_-]+\.wav\z#', $draft['narration_path']);
        $this->createdMedia[] = $draft['narration_path'];
        $this->assertFileExists(media_web_root() . '/' . $draft['narration_path']);
        $this->assertSame(1, $this->ttsCalls);

        // A second narrate is refused and makes no TTS call.
        $this->assertError(409, $this->call('POST', ['action' => 'narrate'], ['id' => $id], $uid, 'application/json', null, $this->ttsTransport()));
        $this->assertSame(1, $this->ttsCalls);

        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testNarrateErrorEnvelopes(): void
    {
        $uid = $this->funded(100);
        $other = $this->funded(100);
        $id = $this->insertExplainer($uid);
        $tts = $this->ttsTransport();

        // Narration switched off (setUp default): 503, no TTS call.
        $this->assertError(503, $this->call('POST', ['action' => 'narrate'], ['id' => $id], $uid, 'application/json', null, $tts));

        $this->enableNarration();
        $this->assertError(401, $this->call('POST', ['action' => 'narrate'], ['id' => $id], null, 'application/json', null, $tts));
        $this->assertError(404, $this->call('POST', ['action' => 'narrate'], ['id' => $id], $other, 'application/json', null, $tts));
        $this->assertError(404, $this->call('POST', ['action' => 'narrate'], ['id' => $id + 1000000], $uid, 'application/json', null, $tts));
        $this->assertError(400, $this->call('POST', ['action' => 'narrate'], ['id' => 'abc'], $uid, 'application/json', null, $tts));
        $this->assertError(415, $this->call('POST', ['action' => 'narrate'], ['id' => $id], $uid, 'text/plain', null, $tts));

        $this->assertSame(0, $this->ttsCalls);
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testDeleteDraftRemovesOwnDraftAndFilesWithoutCreditChange(): void
    {
        $uid = $this->funded(100);
        $this->purgeUsers[] = $uid;
        $wav = media_store_narration(media_pcm_to_wav(str_repeat("\x00\x01", 100)));
        $this->createdMedia[] = $wav;
        $id = $this->insertExplainer($uid, 'draft', $wav);
        $ledger = $this->ledgerCount($uid);
        $this->pdo->commit(); // delete_draft runs its own transaction

        [$status, $body] = $this->call('POST', ['action' => 'delete_draft'], ['id' => $id], $uid);
        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $this->assertSame(['deleted' => true], $body['data']);
        $this->assertSame([0, 0, 0], $this->rowCounts($id));
        $this->assertFileDoesNotExist(media_web_root() . '/' . $wav);
        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));

        // Gone now: a repeat is a 404.
        $this->assertError(404, $this->call('POST', ['action' => 'delete_draft'], ['id' => $id], $uid));
        $this->assertNoLeaks($this->emailOf($uid));
    }

    public function testDeleteDraftForeignMissingPublishedAndGuestChangeNothing(): void
    {
        $owner = $this->funded(100);
        $other = $this->funded(50);
        $this->purgeUsers[] = $owner;
        $this->purgeUsers[] = $other;
        $draft = $this->insertExplainer($owner, 'draft');
        $published = $this->insertExplainer($owner, 'published');
        $ledgers = [$this->ledgerCount($owner), $this->ledgerCount($other)];
        $this->pdo->commit();

        $this->assertError(404, $this->call('POST', ['action' => 'delete_draft'], ['id' => $draft], $other));
        $this->assertError(404, $this->call('POST', ['action' => 'delete_draft'], ['id' => $draft + 1000000], $owner));
        $this->assertError(404, $this->call('POST', ['action' => 'delete_draft'], ['id' => $published], $owner));
        $this->assertError(401, $this->call('POST', ['action' => 'delete_draft'], ['id' => $draft], null));
        $this->assertError(400, $this->call('POST', ['action' => 'delete_draft'], ['id' => 'abc'], $owner));

        $this->assertSame([1, 1, 2], $this->rowCounts($draft));
        $this->assertSame([1, 1, 2], $this->rowCounts($published));
        $this->assertSame([100, 50], [$this->fetchBalance($owner), $this->fetchBalance($other)]);
        $this->assertSame($ledgers, [$this->ledgerCount($owner), $this->ledgerCount($other)]);
    }

    public function testDraftAndMySpaceNeverExposeAnotherMembersDrafts(): void
    {
        $owner = $this->funded(100);
        $other = $this->funded(100);
        $id = $this->insertExplainer($owner, 'draft');

        $this->assertError(404, $this->call('GET', ['action' => 'draft', 'id' => $id], null, $other));
        $this->assertError(404, $this->call('GET', ['action' => 'draft', 'id' => 0], null, $owner));

        [$status, $body] = $this->call('GET', ['action' => 'my_space', 'tab' => 'drafts'], null, $other);
        $this->assertSame(200, $status);
        $this->assertSame(0, $body['data']['total']);
        $this->assertSame([], $body['data']['items']);

        [, $mine] = $this->call('GET', ['action' => 'my_space', 'tab' => 'drafts'], null, $owner);
        $this->assertSame($id, $mine['data']['items'][0]['id']);
        $this->assertNoLeaks($this->emailOf($owner));
    }

    // ---- method handling -------------------------------------------------

    public function testUnknownPostActionReturns405(): void
    {
        $uid = $this->funded(100);
        $this->assertError(405, $this->call('POST', ['action' => 'nope'], [], $uid));
        $this->assertError(405, $this->call('POST', [], [], $uid));
    }
}
