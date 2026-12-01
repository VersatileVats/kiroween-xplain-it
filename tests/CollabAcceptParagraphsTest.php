<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/media.php';
require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/lib/paragraph_helper.php';
require_once __DIR__ . '/../api/lib/collab_service.php';

/**
 * collab_accept saves a paragraph-formatted v2 body and a trimmed summary, and falls back to the
 * validated text when the formatting step throws. Fake text, TTS and mail transports only:
 * no Gemini call, no real mail. Requires the test database.
 *
 * collab_accept opens its own transaction, so each test commits the setup first and purges the
 * committed rows in tearDown.
 *
 * **Validates: Requirements 6.1, 6.3, 6.4, 6.5, 8.5, 8.6, 8.7**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class CollabAcceptParagraphsTest extends CreditTestCase
{
    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $textCalls = 0;
    private int $ttsCalls = 0;
    private int $mailCalls = 0;
    /** @var list<int> */
    private array $purgeUsers = [];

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
        $this->mailCalls = 0;
        $this->purgeUsers = [];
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

    private function rawBody(): string
    {
        $sentences = [];
        for ($i = 1; $i <= 8; $i++) {
            $sentences[] = 'Sentence number ' . $i . ' explains one more small part of the topic.';
        }
        return implode(' ', $sentences);
    }

    private function rawSummary(): string
    {
        return 'This topic is explained in plain words. It has a few simple parts. Each part builds on the last one.';
    }

    /** @return array<string,mixed> */
    private function geminiOutput(): array
    {
        return [
            'title' => 'Ignored title',
            'summary' => $this->rawSummary(),
            'body' => $this->rawBody(),
            'video_script' => str_repeat('This is one sentence of the narration script. ', 4),
            'scenes' => array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line of on-screen text.', 'items' => ['first', 'second'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'], range(0, 4)),
            'tags' => ['alpha', 'beta', 'gamma'],
        ];
    }

    private function textTransport(): callable
    {
        $data = $this->geminiOutput();
        return function () use ($data): array {
            $this->textCalls++;
            $env = json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]]);
            return ['status' => 200, 'body' => $env, 'error' => null];
        };
    }

    private function ttsTransport(): callable
    {
        return function (): array {
            $this->ttsCalls++;
            return ['status' => 500, 'body' => '', 'error' => 'fake tts must not be needed'];
        };
    }

    private function mailTransport(): callable
    {
        return function (...$args): bool {
            $this->mailCalls++;
            return true;
        };
    }

    /**
     * Committed fixture: funded creator and requester (10 credits frozen), a published v1 and a
     * pending request.
     *
     * @return array{creator:int, requester:int, explainer:int, request:int}
     */
    private function pendingRequest(): array
    {
        $creator = $this->createUser(0);
        $requester = $this->createUser(0);
        $this->purgeUsers[] = $creator;
        $this->purgeUsers[] = $requester;
        credit_apply($this->pdo, $creator, 50, 'adjustment');
        credit_apply($this->pdo, $requester, 50, 'adjustment');
        credit_freeze($this->pdo, $requester, COLLAB_FREEZE_CREDITS);

        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'published\', ?)')
            ->execute(['cp-' . bin2hex(random_bytes(8)), 'Collab paragraphs ' . bin2hex(random_bytes(4)), $creator]);
        $explainer = (int) $this->pdo->lastInsertId();
        $scenes = array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene', 'text' => 'Line.', 'items' => ['a'], 'theme' => 'amber'], range(0, 4));
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions
                (explainer_id, version_number, lens, summary, body, video_script, scenes_json, status)
             VALUES (?, 1, \'eli12\', ?, ?, ?, ?, \'published\')'
        )->execute([
            $explainer,
            'A short summary of the topic that is long enough.',
            str_repeat('This is one sentence of the body. ', 8),
            'A short narration script for the video.',
            json_encode($scenes),
        ]);
        $this->pdo->prepare(
            'INSERT INTO xit_collab_requests
                (explainer_id, requester_user_id, creator_user_id, proposal_text, frozen_credits, status, expires_at)
             VALUES (?, ?, ?, ?, ?, \'pending\', DATE_ADD(NOW(), INTERVAL 1 DAY))'
        )->execute([$explainer, $requester, $creator, 'Please add a worked example and a clearer ending.', COLLAB_FREEZE_CREDITS]);
        $request = (int) $this->pdo->lastInsertId();

        $this->pdo->commit();
        return ['creator' => $creator, 'requester' => $requester, 'explainer' => $explainer, 'request' => $request];
    }

    /** @return array<string,mixed> */
    private function newestVersion(int $explainerId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM xit_explainer_versions WHERE explainer_id = ? ORDER BY version_number DESC LIMIT 1');
        $stmt->execute([$explainerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        return $row;
    }

    private function frozenOf(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT frozen_balance FROM xit_wallets WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return list<array{amount:int,entry_type:string}> */
    private function ledgerRows(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT amount, entry_type FROM xit_credit_ledger WHERE user_id = ? ORDER BY id');
        $stmt->execute([$userId]);
        return array_map(static fn (array $r): array => ['amount' => (int) $r['amount'], 'entry_type' => (string) $r['entry_type']], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Settlement is unchanged: creator pays 10 through collab_share, requester's 10 frozen are spent. */
    private function assertSettlement(array $fx, int $creatorLedgerBefore): void
    {
        $this->assertSame(40, $this->fetchBalance($fx['creator']));
        $this->assertSame(0, $this->frozenOf($fx['requester']));
        $creatorRows = $this->ledgerRows($fx['creator']);
        $this->assertCount($creatorLedgerBefore + 1, $creatorRows);
        $this->assertSame(['amount' => -COLLAB_CREATOR_SHARE, 'entry_type' => 'collab_share'], end($creatorRows));
        $status = $this->pdo->prepare('SELECT status, resulting_version_number FROM xit_collab_requests WHERE id = ?');
        $status->execute([$fx['request']]);
        $req = $status->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('accepted', $req['status']);
        $this->assertSame(2, (int) $req['resulting_version_number']);
    }

    private function purgeUser(int $uid): void
    {
        $pdo = $this->pdo;
        $ids = $pdo->prepare('SELECT id FROM xit_explainers WHERE creator_user_id = ?');
        $ids->execute([$uid]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $pdo->prepare('DELETE FROM xit_activity_log WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_collab_requests WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainer_tags WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainer_versions WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainers WHERE id = ?')->execute([$eid]);
        }
        $pdo->prepare('DELETE FROM xit_activity_log WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_credit_ledger WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_wallets WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key = ?')->execute(['gen:u:' . $uid]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$uid]);
    }

    // ---- tests -----------------------------------------------------------

    public function testAcceptSavesParagraphFormattedBodyAndTrimmedSummary(): void
    {
        $fx = $this->pendingRequest();
        $creatorLedgerBefore = count($this->ledgerRows($fx['creator']));

        $result = collab_accept($this->pdo, $fx['creator'], $fx['request'], $this->textTransport(), $this->ttsTransport(), $this->mailTransport());
        $this->assertIsArray($result['draft']);

        $v2 = $this->newestVersion($fx['explainer']);
        $this->assertSame(2, (int) $v2['version_number']);
        $this->assertSame('draft', $v2['status']);

        $body = (string) $v2['body'];
        $this->assertSame(1, preg_match('/\n[ \t]*\n/', $body), 'body has a paragraph break');
        $paragraphs = preg_split('/\n[ \t]*\n/', $body);
        $this->assertSame([3, 3, 2], array_map(static fn (string $p): int => count(paragraph_helper_split_sentences($p)), $paragraphs));
        $this->assertSame(
            preg_replace('/\s+/', '', $this->rawBody()),
            preg_replace('/\s+/', '', $body),
            'no characters lost'
        );

        $summary = (string) $v2['summary'];
        $this->assertLessThanOrEqual(2, count(paragraph_helper_split_sentences($summary)));
        $this->assertSame('This topic is explained in plain words. It has a few simple parts.', $summary);

        $this->assertSettlement($fx, $creatorLedgerBefore);
        $this->assertSame(1, $this->textCalls, 'one Gemini text call, no extra call for formatting');
        $this->assertSame(0, $this->ttsCalls);
        $this->assertSame(1, $this->mailCalls);
    }

    public function testThrowingFormatterSavesValidatedTextAndSettlesUnchanged(): void
    {
        $fx = $this->pendingRequest();
        $creatorLedgerBefore = count($this->ledgerRows($fx['creator']));
        $formatterCalls = 0;
        $throwing = function (array $clean) use (&$formatterCalls): array {
            $formatterCalls++;
            throw new RuntimeException('boom');
        };

        $result = collab_accept(
            $this->pdo,
            $fx['creator'],
            $fx['request'],
            $this->textTransport(),
            $this->ttsTransport(),
            $this->mailTransport(),
            $throwing
        );
        $this->assertIsArray($result['draft']);
        $this->assertSame(1, $formatterCalls);

        $v2 = $this->newestVersion($fx['explainer']);
        $this->assertSame(2, (int) $v2['version_number']);
        $this->assertSame($this->rawBody(), (string) $v2['body'], 'body saved unformatted');
        $this->assertSame($this->rawSummary(), (string) $v2['summary'], 'summary saved untrimmed');
        $this->assertSame(0, preg_match('/\n[ \t]*\n/', (string) $v2['body']));

        $this->assertSettlement($fx, $creatorLedgerBefore);
        $this->assertSame(1, $this->textCalls);
        $this->assertSame(0, $this->ttsCalls);
        $this->assertSame(1, $this->mailCalls);
    }
}
