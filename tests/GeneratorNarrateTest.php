<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/media.php';
require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/lib/search_service.php';

/**
 * Unit tests for generator_narrate(). Fake TTS transport only; no network.
 * Each test runs inside CreditTestCase's rolled-back transaction, so rows and
 * rate-limit counters never persist. Narration files are deleted in tearDown.
 *
 * **Validates: Requirements 6.7, 6.8**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class GeneratorNarrateTest extends CreditTestCase
{
    /** @var array<string,string|false> */
    private array $prevEnv = [];
    /** @var list<string> relative narration paths to delete in tearDown */
    private array $createdPaths = [];
    private int $ttsCalls = 0;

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
        $this->ttsCalls = 0;
        $this->createdPaths = [];
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->createdPaths as $path) {
            media_delete($path);
        }
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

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

    /**
     * Insert an explainer with one version.
     *
     * @param string|null $scenesJson     null for "no scenes"
     * @param string|null $narrationPath
     */
    private function createExplainer(int $ownerId, ?string $scenesJson, ?string $narrationPath = null, ?string $script = 'A short narration script for the video.'): int
    {
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'draft\', ?)')
            ->execute(['narrate-' . bin2hex(random_bytes(8)), 'Narrate test ' . bin2hex(random_bytes(4)), $ownerId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions
                (explainer_id, version_number, lens, summary, body, video_script, scenes_json, narration_path, media_path)
             VALUES (?, 1, \'eli12\', ?, ?, ?, ?, ?, NULL)'
        )->execute([
            $id,
            'A short summary of the topic that is long enough.',
            str_repeat('This is one sentence of the body. ', 8),
            $script,
            $scenesJson,
            $narrationPath,
        ]);
        return $id;
    }

    private function scenesJson(): string
    {
        $scenes = array_map(
            static fn (int $i): array => ['start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1), 'text' => 'One short line.', 'items' => ['a', 'b'], 'theme' => 'amber', 'image_prompt' => 'A bright flat illustration of a simple idea.'],
            range(0, 4)
        );
        return json_encode($scenes, JSON_THROW_ON_ERROR);
    }

    private function fundedUser(int $balance): int
    {
        $id = $this->createUser(0);
        credit_apply($this->pdo, $id, $balance, 'adjustment');
        return $id;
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

    // ---- tests -----------------------------------------------------------

    public function testMissingExplainerIs404(): void
    {
        $user = $this->fundedUser(100);
        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $user, 999999999, $this->ttsTransport()));
        $this->assertSame(404, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testNotOwnedExplainerIs404(): void
    {
        $owner = $this->fundedUser(100);
        $other = $this->fundedUser(100);
        $id = $this->createExplainer($owner, $this->scenesJson());

        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $other, $id, $this->ttsTransport()));
        $this->assertSame(404, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testNarrationDisabledIs503(): void
    {
        putenv('NARRATION_ENABLED=false');
        config_reset();
        $user = $this->fundedUser(100);
        $id = $this->createExplainer($user, $this->scenesJson());

        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $user, $id, $this->ttsTransport()));
        $this->assertSame(503, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testNoScenesIs409(): void
    {
        $user = $this->fundedUser(100);
        $id = $this->createExplainer($user, null);

        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $user, $id, $this->ttsTransport()));
        $this->assertSame(409, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testAlreadyNarratedIs409(): void
    {
        $user = $this->fundedUser(100);
        $id = $this->createExplainer($user, $this->scenesJson(), 'uploads/narration/existing_voice.wav');

        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $user, $id, $this->ttsTransport()));
        $this->assertSame(409, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testFourthRequestInWindowIs429(): void
    {
        $user = $this->fundedUser(100);
        // Pre-fill the limiter (3 hits in the current window) so no real TTS is needed.
        for ($i = 0; $i < GENERATION_RATE_LIMIT; $i++) {
            $this->assertTrue(rate_limit_take($this->pdo, 'narrate:u:' . $user, GENERATION_RATE_LIMIT, GENERATION_RATE_WINDOW));
        }
        $id = $this->createExplainer($user, $this->scenesJson());

        $status = $this->httpStatusOf(fn () => generator_narrate($this->pdo, $user, $id, $this->ttsTransport()));
        $this->assertSame(429, $status);
        $this->assertSame(0, $this->ttsCalls);
    }

    public function testSuccessStoresNarrationWithoutChargingCredits(): void
    {
        $user = $this->fundedUser(100);
        $id = $this->createExplainer($user, $this->scenesJson());
        $balanceBefore = $this->fetchBalance($user);
        $ledgerBefore = $this->ledgerCount($user);

        $out = generator_narrate($this->pdo, $user, $id, $this->ttsTransport());

        $path = $out['narration_path'];
        $this->assertIsString($path);
        $this->createdPaths[] = $path;
        $this->assertSame(1, $this->ttsCalls);
        $this->assertTrue($out['has_narration']);
        $this->assertMatchesRegularExpression('#\Auploads/narration/[A-Za-z0-9_-]+\.wav\z#', $path);
        $this->assertFileExists(media_web_root() . '/' . $path);

        $stmt = $this->pdo->prepare('SELECT narration_path FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = 1');
        $stmt->execute([$id]);
        $this->assertSame($path, $stmt->fetchColumn());

        $this->assertSame($balanceBefore, $this->fetchBalance($user));
        $this->assertSame($ledgerBefore, $this->ledgerCount($user));
    }
}
