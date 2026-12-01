<?php

declare(strict_types=1);

use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';
require_once __DIR__ . '/../api/explainers.php';

/**
 * set_thumbnail input validation and endpoint wiring. Needs no database: validation runs
 * before any query, and the guest check fails before the handler touches the connection.
 *
 * **Validates: Requirements 2.3, 3.4**
 */
final class GeneratorSetThumbnailTest extends TestCase
{
    use TestTrait;

    private function nullPdo(): PDO
    {
        return new class extends PDO {
            public function __construct()
            {
            }
        };
    }

    private function assertRejected(array $body): void
    {
        try {
            generator_set_thumbnail($this->nullPdo(), 1, $body);
            $this->fail('Expected ApiError for ' . json_encode($body));
        } catch (ApiError $e) {
            $this->assertSame(400, $e->getCode());
        }
    }

    public function testNonIntegerAndNegativeInputsAreRejected(): void
    {
        $this->assertRejected(['id' => 1, 'version_number' => 1]);
        $this->assertRejected(['id' => 1, 'version_number' => 1, 'scene_index' => '1.5']);
        $this->assertRejected(['id' => 1, 'version_number' => 1, 'scene_index' => 'abc']);
        $this->assertRejected(['id' => 1, 'version_number' => 1, 'scene_index' => -1]);
        $this->assertRejected(['id' => 1, 'version_number' => 1, 'scene_index' => 256]);
        $this->assertRejected(['id' => 0, 'version_number' => 1, 'scene_index' => 0]);
        $this->assertRejected(['id' => 1, 'version_number' => 0, 'scene_index' => 0]);
        $this->assertRejected(['id' => 'x', 'version_number' => 1, 'scene_index' => 0]);
    }

    /** Property: every invalid scene_index is rejected with 400 before any database access. */
    public function testPropertyInvalidSceneIndexAlwaysRejected(): void
    {
        $this->limitTo(60)->forAll(
            Generators::oneOf(
                Generators::neg(),
                Generators::choose(256, 1000000),
                Generators::float(),
                Generators::suchThat(
                    static fn ($s): bool => is_string($s) && preg_match('/\A-?(0|[1-9][0-9]{0,17})\z/', $s) !== 1,
                    Generators::string()
                ),
                Generators::constant(null),
                Generators::constant(true),
                Generators::constant([])
            )
        )->then(function ($value): void {
            $this->assertRejected(['id' => 1, 'version_number' => 1, 'scene_index' => $value]);
        });
    }

    public function testGuestGets401AndEndpointIsWiredThroughRequireUser(): void
    {
        envelope_test_mode(true);
        try {
            explainers_handle(
                $this->nullPdo(),
                'POST',
                ['action' => 'set_thumbnail'],
                ['id' => 1, 'version_number' => 1, 'scene_index' => 0],
                static fn () => null,
                'application/json'
            );
            $r = envelope_last_response();
            $this->assertNotNull($r);
            $this->assertSame(401, $r['status']);
            $decoded = json_decode($r['body'], true);
            $this->assertFalse($decoded['ok']);
        } finally {
            envelope_test_mode(false);
        }

        $src = (string) file_get_contents(__DIR__ . '/../api/explainers.php');
        $this->assertStringContainsString("'set_thumbnail'", $src);
        $this->assertGreaterThan(
            strpos($src, 'explainers_require_user($pdo, $getUserId)'),
            strpos($src, "\$action === 'set_thumbnail'")
        );
        $this->assertStringContainsString('generator_set_thumbnail($pdo, $userId, $body)', $src);
    }
}

/**
 * Database-backed behavior of generator_set_thumbnail.
 *
 * **Validates: Requirements 2.3, 3.2, 3.3, 3.4**
 *
 * @group db
 */
final class GeneratorSetThumbnailDbTest extends CreditTestCase
{
    private function url(int $n): string
    {
        return 'uploads/scenes/thumb-test/v1-scene-' . $n . '-' . str_pad((string) $n, 8, 'a') . '.png';
    }

    /** @param array<int,bool> $withImage scene index => has image */
    private function makeExplainer(int $uid, string $status, array $withImage, ?string $mediaPath = null): int
    {
        $scenes = [];
        for ($i = 0; $i < 5; $i++) {
            $scenes[] = [
                'start' => $i * 6.0, 'duration' => 6.0, 'heading' => 'Scene ' . ($i + 1),
                'text' => 'One short line.', 'items' => ['first'], 'theme' => 'amber',
                'image_prompt' => 'A flat illustration.',
                'image_url' => ($withImage[$i] ?? false) ? $this->url($i + 1) : null,
            ];
        }
        $slug = 'thumb-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'Thumb ' . $slug, $status, $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body, scenes_json, media_path) VALUES (?, 1, ?, ?, ?, ?, ?)'
        )->execute([$id, 'eli12', 'summary', 'body', json_encode($scenes, JSON_UNESCAPED_SLASHES), $mediaPath]);
        return $id;
    }

    private function storedIndex(int $id): ?int
    {
        $s = $this->pdo->prepare('SELECT thumbnail_scene_index FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = 1');
        $s->execute([$id]);
        $v = $s->fetchColumn();
        return $v === null || $v === false ? null : (int) $v;
    }

    private function assertApiError(int $code, callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected ApiError ' . $code);
        } catch (ApiError $e) {
            $this->assertSame($code, $e->getCode());
        }
    }

    public function testOwnerCanChooseSceneAndReadPathServesIt(): void
    {
        $uid = $this->createUser(100);
        $id = $this->makeExplainer($uid, 'draft', [0 => true, 2 => true]);
        $balance = $this->fetchBalance($uid);
        $ledger = $this->ledgerCount($uid);

        $r = generator_set_thumbnail($this->pdo, $uid, ['id' => $id, 'version_number' => 1, 'scene_index' => 2]);

        $this->assertSame(['scene_index' => 2, 'thumbnail_url' => $this->url(3)], $r);
        $this->assertSame(2, $this->storedIndex($id));
        $draft = generator_load_owned($this->pdo, $uid, $id);
        $this->assertSame(2, $draft['thumbnail_scene_index']);
        $page = generator_my_space($this->pdo, $uid, 'drafts', 10, 0);
        $this->assertSame($this->url(3), $page['items'][0]['thumbnail_url']);
        $this->assertSame($balance, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
    }

    public function testNonOwnerGets404AndNothingChanges(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        $id = $this->makeExplainer($owner, 'draft', [0 => true, 2 => true]);
        $this->assertApiError(404, fn () => generator_set_thumbnail($this->pdo, $other, ['id' => $id, 'version_number' => 1, 'scene_index' => 2]));
        $this->assertNull($this->storedIndex($id));
    }

    public function testStaleVersionGets404(): void
    {
        $uid = $this->createUser();
        $id = $this->makeExplainer($uid, 'draft', [0 => true, 2 => true]);
        $this->assertApiError(404, fn () => generator_set_thumbnail($this->pdo, $uid, ['id' => $id, 'version_number' => 2, 'scene_index' => 2]));
        $this->assertNull($this->storedIndex($id));
    }

    public function testOutOfRangeAndImagelessScenesAreRejected(): void
    {
        $uid = $this->createUser();
        $id = $this->makeExplainer($uid, 'draft', [0 => true, 2 => true]);
        $this->assertApiError(404, fn () => generator_set_thumbnail($this->pdo, $uid, ['id' => $id, 'version_number' => 1, 'scene_index' => 9]));
        $this->assertApiError(404, fn () => generator_set_thumbnail($this->pdo, $uid, ['id' => $id, 'version_number' => 1, 'scene_index' => 1]));
        $this->assertNull($this->storedIndex($id));
    }

    public function testPublishedExplainerWithVideoIsRejected(): void
    {
        $uid = $this->createUser();
        $id = $this->makeExplainer($uid, 'published', [0 => true, 2 => true], 'uploads/video/' . str_repeat('a', 32) . '.mp4');
        $this->assertApiError(404, fn () => generator_set_thumbnail($this->pdo, $uid, ['id' => $id, 'version_number' => 1, 'scene_index' => 2]));
        $this->assertNull($this->storedIndex($id));
    }

    public function testThumbnailUrlFallsBackWhenStoredIndexHasNoImage(): void
    {
        $json = json_encode([
            ['image_url' => $this->url(1)],
            ['image_url' => null],
        ], JSON_UNESCAPED_SLASHES);
        $this->assertSame($this->url(1), generator_thumbnail_url($json, 1));
        $this->assertSame($this->url(1), generator_thumbnail_url($json, 7));
        $this->assertSame($this->url(1), generator_thumbnail_url($json, null));
    }
}
