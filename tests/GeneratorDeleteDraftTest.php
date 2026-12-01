<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/media.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: video-search-and-studio, Property 13: Draft deletion is owner-scoped and atomic,
 * with no credit effect. Fake Gemini transports only; no network.
 *
 * generator_delete_draft opens its own transaction, so each test commits the base
 * transaction first and purges the committed rows in tearDown.
 *
 * Video-file removal is not asserted: media_delete only handles uploads/narration/*.wav
 * until the video path support lands. The narration file is asserted instead.
 *
 * **Validates: Requirements 14.2, 14.3, 14.5, 17.8**
 */
final class GeneratorDeleteDraftTest extends CreditTestCase
{
    use TestTrait;

    private const LENSES = ['eli12', 'visual_analogy', 'technical_deep_dive'];
    private const SCENARIOS = ['own', 'foreign', 'missing', 'published'];

    /** @var array<string,string|false> */
    private array $prevEnv = [];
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
        putenv('NARRATION_ENABLED=true');
        config_reset();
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

    private function fundedUser(int $balance): int
    {
        $id = $this->createUser(0);
        $this->purgeUsers[] = $id;
        credit_apply($this->pdo, $id, $balance, 'adjustment');
        return $id;
    }

    /** @return array<string,mixed> */
    private function validOutput(): array
    {
        return [
            'title' => 'Topic ' . bin2hex(random_bytes(6)),
            'summary' => 'A short summary of the topic that is long enough.',
            'body' => str_repeat('This is one sentence of the narration script. ', 8),
            'video_script' => str_repeat('This is one sentence of the narration script. ', 4),
            'scenes' => array_map(static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line of on-screen text.', 'items' => ['first', 'second'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'], range(0, 4)),
            'tags' => ['alpha', 'beta', 'gamma'],
        ];
    }

    private function textTransport(): callable
    {
        $data = $this->validOutput();
        return static function () use ($data): array {
            $env = json_encode(['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]]);
            return ['status' => 200, 'body' => $env, 'error' => null];
        };
    }

    private function ttsTransport(): callable
    {
        return static function (): array {
            $body = json_encode(['candidates' => [['content' => ['parts' => [['inlineData' => [
                'data' => base64_encode(str_repeat("\x00\x01", 1000)),
                'mimeType' => 'audio/L16;codec=pcm;rate=24000',
            ]]]]]]]);
            return ['status' => 200, 'body' => $body, 'error' => null];
        };
    }

    /** @return array<string,mixed> */
    private function makeDraft(int $userId, string $lens): array
    {
        return generator_generate(
            $this->pdo,
            $userId,
            ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => bin2hex(random_bytes(12))],
            $this->textTransport(),
            $this->ttsTransport()
        )['draft'];
    }

    private function countRows(string $sql, int $id): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0:int,1:int,2:int,3:int} explainer, version and tag rows for the id, plus total narration files */
    private function rows(int $id): array
    {
        return [
            $this->countRows('SELECT COUNT(*) FROM xit_explainers WHERE id = ?', $id),
            $this->countRows('SELECT COUNT(*) FROM xit_explainer_versions WHERE explainer_id = ?', $id),
            $this->countRows('SELECT COUNT(*) FROM xit_explainer_tags WHERE explainer_id = ?', $id),
            count($this->narrationFiles()),
        ];
    }

    /** @return list<string> */
    private function narrationFiles(): array
    {
        $files = glob(media_web_root() . '/uploads/narration/*.wav');
        return $files === false ? [] : array_values($files);
    }

    private function purgeUser(int $uid): void
    {
        $pdo = $this->pdo;
        $ids = $pdo->prepare('SELECT id FROM xit_explainers WHERE creator_user_id = ?');
        $ids->execute([$uid]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $eid) {
            $vers = $pdo->prepare('SELECT narration_path FROM xit_explainer_versions WHERE explainer_id = ?');
            $vers->execute([$eid]);
            foreach ($vers->fetchAll(PDO::FETCH_COLUMN) as $p) {
                if (is_string($p) && $p !== '') {
                    media_delete($p);
                }
            }
            $pdo->prepare('DELETE FROM xit_explainer_tags WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainer_versions WHERE explainer_id = ?')->execute([$eid]);
            $pdo->prepare('DELETE FROM xit_explainers WHERE id = ?')->execute([$eid]);
        }
        $pdo->prepare('DELETE FROM xit_credit_ledger WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_wallets WHERE user_id = ?')->execute([$uid]);
        $pdo->prepare('DELETE FROM xit_ai_search_rate_limit WHERE subject_key = ?')->execute(['gen:u:' . $uid]);
        $pdo->prepare('DELETE FROM xit_users WHERE id = ?')->execute([$uid]);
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

    // ---- Property 13 -----------------------------------------------------

    /**
     * Property 13: the owner's delete removes the draft rows and narration file; foreign,
     * missing and published ids give 404 and change nothing. Balance and ledger never change.
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testDeleteDraftIsOwnerScopedAtomicAndCreditNeutral(): void
    {
        $this->pdo->commit(); // the service runs its own transaction

        $this->limitTo(100)
            ->forAll(Generators::elements(self::SCENARIOS), Generators::elements(self::LENSES), Generators::choose(20, 300))
            ->then(function (string $scenario, string $lens, int $start): void {
                $owner = $this->fundedUser($start);
                $other = $this->fundedUser($start);
                $draft = $this->makeDraft($owner, $lens);
                $id = (int) $draft['id'];
                $narration = media_web_root() . '/' . $draft['narration_path'];

                $this->assertSame([1, 1, 3], array_slice($this->rows($id), 0, 3));
                $this->assertFileExists($narration);

                $target = $id;
                $caller = $owner;
                if ($scenario === 'foreign') {
                    $caller = $other;
                } elseif ($scenario === 'missing') {
                    $target = $id + 1000000;
                } elseif ($scenario === 'published') {
                    $this->pdo->prepare('UPDATE xit_explainers SET status = \'published\' WHERE id = ?')->execute([$id]);
                }

                $balances = [$this->fetchBalance($owner), $this->fetchBalance($other)];
                $ledgers = [$this->ledgerCount($owner), $this->ledgerCount($other)];
                $before = $this->rows($id);

                if ($scenario === 'own') {
                    generator_delete_draft($this->pdo, $caller, $target);
                    $this->assertSame([0, 0, 0], array_slice($this->rows($id), 0, 3));
                    $this->assertFileDoesNotExist($narration);
                    $this->assertSame($before[3] - 1, count($this->narrationFiles()));
                } else {
                    $status = $this->httpStatusOf(fn () => generator_delete_draft($this->pdo, $caller, $target));
                    $this->assertSame(404, $status, $scenario);
                    $this->assertSame($before, $this->rows($id), $scenario);
                    $this->assertFileExists($narration);
                }

                $this->assertFalse($this->pdo->inTransaction());
                $this->assertSame($balances, [$this->fetchBalance($owner), $this->fetchBalance($other)], 'balances');
                $this->assertSame($ledgers, [$this->ledgerCount($owner), $this->ledgerCount($other)], 'ledger rows');
                $this->assertSame($start - GENERATION_COST, $this->fetchBalance($owner));
            });
    }
}
