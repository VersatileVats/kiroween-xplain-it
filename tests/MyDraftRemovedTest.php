<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/explainers.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * The single-draft resume action (GET api/explainers.php?action=my_draft) was replaced by
 * action=my_space and action=draft. It must no longer return a draft payload.
 *
 * A GET with the removed action falls through to the public catalog list (the router has no
 * branch for it), and a POST gets 405. generator_my_draft() no longer exists.
 *
 * **Validates: Requirements 13.13, 17.10**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class MyDraftRemovedTest extends CreditTestCase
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
    private function call(string $method, array $query, ?int $userId): array
    {
        explainers_handle($this->pdo, $method, $query, [], static fn () => $userId);
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        return [$r['status'], $decoded];
    }

    public function testGeneratorMyDraftFunctionIsGone(): void
    {
        $this->assertFalse(function_exists('generator_my_draft'));
        $this->assertTrue(function_exists('generator_my_space'), 'replacement exists');
    }

    public function testGetMyDraftReturnsCatalogListNotADraftPayload(): void
    {
        $uid = $this->createUser(0);
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'draft\', ?)')
            ->execute(['md-' . bin2hex(random_bytes(8)), 'Removed action draft ' . bin2hex(random_bytes(4)), $uid]);
        $draftId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body, scenes_json)
             VALUES (?, 1, \'eli12\', ?, ?, ?)'
        )->execute([$draftId, 'A short summary of the topic that is long enough.', str_repeat('Body sentence. ', 30), '[{"start":0}]']);

        foreach ([null, $uid] as $session) {
            [$status, $body] = $this->call('GET', ['action' => 'my_draft'], $session);
            $this->assertSame(200, $status);
            $this->assertTrue($body['ok']);
            $this->assertArrayNotHasKey('draft', $body['data']);
            $this->assertArrayHasKey('items', $body['data'], 'falls through to the catalog list');
            $this->assertArrayHasKey('total', $body['data']);
            $ids = array_column($body['data']['items'], 'id');
            $this->assertNotContains($draftId, $ids, 'the catalog is published-only');
        }
    }

    public function testPostMyDraftReturns405(): void
    {
        $uid = $this->createUser(0);
        foreach ([null, $uid] as $session) {
            [$status, $body] = $this->call('POST', ['action' => 'my_draft'], $session);
            $this->assertSame(405, $status);
            $this->assertFalse($body['ok']);
            $this->assertArrayNotHasKey('data', $body);
        }
    }
}
