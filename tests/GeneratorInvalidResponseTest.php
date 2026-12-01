<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * Feature: 02b-video-search-and-studio, Property 9: An invalid generation
 * response never creates a draft or a ledger row.
 * Uses fake Gemini transports only; no network.
 *
 * **Validates: Requirements 5.9, 6.2, 6.3, 6.4**
 */
final class GeneratorInvalidResponseTest extends CreditTestCase
{
    use TestTrait;

    private const LENSES = ['eli12', 'visual_analogy', 'technical_deep_dive'];

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    private int $textCalls = 0;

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
    }

    protected function tearDown(): void
    {
        if ($this->pdo !== null && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        foreach ($this->prevEnv as $k => $v) {
            putenv($v === false ? $k : $k . '=' . $v);
        }
        config_reset();
        parent::tearDown();
    }

    // ---- helpers ---------------------------------------------------------

    private function createFundedUser(int $balance): int
    {
        $id = $this->createUser(0);
        if ($balance > 0) {
            credit_apply($this->pdo, $id, $balance, 'adjustment');
        }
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

    private function requestId(): string
    {
        return bin2hex(random_bytes(12));
    }

    private function envelope(string $text): string
    {
        return json_encode(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]]);
    }

    private function textTransport(array $data): callable
    {
        return function () use ($data): array {
            $this->textCalls++;
            return ['status' => 200, 'body' => $this->envelope(json_encode($data)), 'error' => null];
        };
    }

    private function rawTransport(array $resp): callable
    {
        return function () use ($resp): array {
            $this->textCalls++;
            return $resp;
        };
    }

    private function scalarCount(string $sql, int $userId): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$userId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{0:int,1:int,2:int,3:int,4:int} balance, ledger rows, explainers, versions, tags */
    private function snapshot(int $userId): array
    {
        return [
            $this->fetchBalance($userId),
            $this->ledgerCount($userId),
            $this->scalarCount('SELECT COUNT(*) FROM xit_explainers WHERE creator_user_id = ?', $userId),
            $this->scalarCount('SELECT COUNT(*) FROM xit_explainer_versions v JOIN xit_explainers e ON e.id = v.explainer_id WHERE e.creator_user_id = ?', $userId),
            $this->scalarCount('SELECT COUNT(*) FROM xit_explainer_tags t JOIN xit_explainers e ON e.id = t.explainer_id WHERE e.creator_user_id = ?', $userId),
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

    /**
     * Apply one named invalidity to a valid output.
     *
     * @param array<string,mixed> $o
     * @return array<string,mixed>
     */
    private function invalidate(array $o, string $case): array
    {
        $scene = static function (array $o, array $over): array {
            $o['scenes'][1] = $over + $o['scenes'][1];
            return $o;
        };
        switch ($case) {
            case 'missing_title':
            case 'missing_summary':
            case 'missing_body':
            case 'missing_video_script':
            case 'missing_tags':
            case 'missing_scenes':
                unset($o[substr($case, 8)]);
                return $o;
            case 'summary_too_short':
                $o['summary'] = 'tiny';
                return $o;
            case 'body_too_long':
                $o['body'] = str_repeat('word ', 400);
                return $o;
            case 'script_too_short':
                $o['video_script'] = 'too short';
                return $o;
            case 'script_too_long':
                $o['video_script'] = str_repeat('word ', 200);
                return $o;
            case 'too_few_tags':
                $o['tags'] = ['one', 'two'];
                return $o;
            case 'too_few_scenes':
                $o['scenes'] = array_slice($o['scenes'], 0, 2);
                return $o;
            case 'too_many_scenes':
                $o['scenes'] = array_merge($o['scenes'], $o['scenes']);
                return $o;
            case 'scene_duration_out_of_range':
                return $scene($o, ['duration' => 25.0]);
            case 'scene_bad_theme':
                return $scene($o, ['theme' => 'pink']);
            case 'scene_missing_image_prompt':
                unset($o['scenes'][1]['image_prompt']);
                return $o;
            case 'scene_empty_image_prompt':
                return $scene($o, ['image_prompt' => '   ']);
            case 'scene_not_contiguous':
                return $scene($o, ['start' => 20.0]);
            case 'scene_heading_too_long':
                return $scene($o, ['heading' => str_repeat('H', 80)]);
            case 'scene_total_too_long':
                foreach ($o['scenes'] as $i => $_) {
                    $o['scenes'][$i]['start'] = $i * 9.0;
                    $o['scenes'][$i]['duration'] = 9.0;
                }
                return $o;
            case 'html_title':
                $o['title'] = 'Topic <b>bold</b>';
                return $o;
            case 'html_summary':
                $o['summary'] = 'A summary with <script>alert(1)</script> inside it.';
                return $o;
            case 'html_body':
                $o['body'] = str_repeat('Text <img src=x> here. ', 20);
                return $o;
            default: // html_scene_text
                return $scene($o, ['text' => 'Line <i>italic</i>']);
        }
    }

    // ---- Property 9 ------------------------------------------------------

    /**
     * Feature: 02b-video-search-and-studio, Property 9: An invalid generation
     * response never creates a draft or a ledger row.
     */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testInvalidResponseCreatesNothing(): void
    {
        $cases = [
            'missing_title', 'missing_summary', 'missing_body', 'missing_video_script', 'missing_tags', 'missing_scenes',
            'summary_too_short', 'body_too_long', 'script_too_short', 'script_too_long',
            'too_few_tags', 'too_few_scenes', 'too_many_scenes',
            'scene_duration_out_of_range', 'scene_bad_theme', 'scene_missing_image_prompt', 'scene_empty_image_prompt', 'scene_not_contiguous', 'scene_heading_too_long', 'scene_total_too_long',
            'html_title', 'html_summary', 'html_body', 'html_scene_text',
        ];

        $this->limitTo(100)
            ->forAll(Generators::choose(20, 300), Generators::elements($cases), Generators::elements(self::LENSES))
            ->then(function (int $start, string $case, string $lens): void {
                $userId = $this->createFundedUser($start);
                $body = ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()];
                $before = $this->snapshot($userId);

                $status = $this->httpStatusOf(fn () => generator_generate(
                    $this->pdo,
                    $userId,
                    $body,
                    $this->textTransport($this->invalidate($this->validOutput(), $case))
                ));

                $this->assertSame(502, $status, $case);
                $this->assertSame($before, $this->snapshot($userId), $case);
                $this->assertSame($start, $this->fetchBalance($userId), $case);
            });
    }

    /** Property 9: transport failures (timeout, 429, 5xx, malformed JSON) create nothing. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testTransportFailureCreatesNothing(): void
    {
        $cases = ['timeout', 'upstream_429', 'http_500', 'http_503', 'malformed', 'empty_candidates'];

        $this->limitTo(100)
            ->forAll(Generators::choose(20, 300), Generators::elements($cases), Generators::elements(self::LENSES))
            ->then(function (int $start, string $case, string $lens): void {
                $userId = $this->createFundedUser($start);
                $body = ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()];
                $resp = match ($case) {
                    'timeout' => ['status' => 0, 'body' => null, 'error' => 'timeout'],
                    'upstream_429' => ['status' => 429, 'body' => '{}', 'error' => null],
                    'http_500' => ['status' => 500, 'body' => '{}', 'error' => null],
                    'http_503' => ['status' => 503, 'body' => '{}', 'error' => null],
                    'malformed' => ['status' => 200, 'body' => '{not json', 'error' => null],
                    default => ['status' => 200, 'body' => json_encode(['candidates' => []]), 'error' => null],
                };
                $before = $this->snapshot($userId);

                $status = $this->httpStatusOf(fn () => generator_generate($this->pdo, $userId, $body, $this->rawTransport($resp)));

                $this->assertContains($status, [502, 503], $case);
                $this->assertSame($before, $this->snapshot($userId), $case);
                $this->assertSame($start, $this->fetchBalance($userId), $case);
            });
    }

    /** Property 9: a valid response charges exactly 20 once, even when replayed with the same request_id. */
    #[\PHPUnit\Framework\Attributes\Group('db')]
    public function testValidResponseChargesOnceEvenWhenReplayed(): void
    {
        $this->limitTo(100)
            ->forAll(Generators::choose(20, 300), Generators::elements(self::LENSES))
            ->then(function (int $start, string $lens): void {
                $userId = $this->createFundedUser($start);
                $body = ['topic' => 'Rainbows', 'lens' => $lens, 'request_id' => $this->requestId()];
                $transport = $this->textTransport($this->validOutput());
                $before = $this->snapshot($userId);

                $first = generator_generate($this->pdo, $userId, $body, $transport);
                $second = generator_generate($this->pdo, $userId, $body, $transport);

                $after = $this->snapshot($userId);
                $this->assertSame($first['draft']['id'], $second['draft']['id']);
                $this->assertSame($start - GENERATION_COST, $after[0]);
                $this->assertSame($before[1] + 1, $after[1], 'exactly one new ledger row');
                $this->assertSame($before[2] + 1, $after[2], 'exactly one new explainer');
                $this->assertSame($before[3] + 1, $after[3], 'exactly one new version');
                $this->assertSame($before[4] + 3, $after[4], 'three tags');
            });
    }
}
