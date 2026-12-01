<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/generator_service.php';

/**
 * My Space listing and owned-draft loading (library level).
 *
 * The endpoint actions action=my_space / action=draft are added in task 10.2 and did not exist in
 * api/explainers.php when this file was written (only action=my_draft), so endpoint-level checks
 * through explainers_handle belong to tests/ExplainersGenerateEndpointTest.php (task 10.4).
 *
 * **Validates: Requirements 13.6, 13.7, 13.8, 13.14, 13.15, 17.10**
 *
 * @group db
 */
final class MySpaceEndpointTest extends CreditTestCase
{
    /** Insert an explainer with one version and one tag; returns the explainer id. */
    private function makeExplainer(int $uid, string $status): int
    {
        $slug = 'myspace-' . bin2hex(random_bytes(6));
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute([$slug, 'My Space ' . $slug, $status, $uid]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO xit_explainer_versions (explainer_id, version_number, lens, summary, body) VALUES (?, 1, ?, ?, ?)')
            ->execute([$id, 'eli12', 'summary ' . $slug, 'body']);
        $this->pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)')->execute([$id, 'myspacetag']);
        return $id;
    }

    /** @return list<int> */
    private function ids(array $page): array
    {
        return array_map(static fn(array $i): int => $i['id'], $page['items']);
    }

    public function testCreatedAndDraftsTabsReturnOnlyTheSessionUsersRowsByStatus(): void
    {
        $me = $this->createUser();
        $other = $this->createUser();
        $myPub = $this->makeExplainer($me, 'published');
        $myDraft = $this->makeExplainer($me, 'draft');
        $this->makeExplainer($other, 'published');
        $this->makeExplainer($other, 'draft');

        $created = generator_my_space($this->pdo, $me, 'created', 10, 0);
        $this->assertSame('created', $created['tab']);
        $this->assertSame([$myPub], $this->ids($created));
        $this->assertSame(1, $created['total']);
        $this->assertSame('published', $created['items'][0]['status']);
        $this->assertSame(['myspacetag'], $created['items'][0]['tags']);

        $drafts = generator_my_space($this->pdo, $me, 'drafts', 10, 0);
        $this->assertSame([$myDraft], $this->ids($drafts));
        $this->assertSame(1, $drafts['total']);
        $this->assertSame('draft', $drafts['items'][0]['status']);

        $theirs = generator_my_space($this->pdo, $this->createUser(), 'created', 10, 0);
        $this->assertSame([], $theirs['items']);
        $this->assertSame(0, $theirs['total']);
    }

    public function testCollaboratedIsAlwaysEmpty(): void
    {
        $me = $this->createUser();
        $this->makeExplainer($me, 'published');
        $this->makeExplainer($me, 'draft');

        $page = generator_my_space($this->pdo, $me, 'collaborated', 10, 0);
        $this->assertSame('collaborated', $page['tab']);
        $this->assertSame([], $page['items']);
        $this->assertSame(0, $page['total']);
    }

    public function testTotalLimitAndOffsetPageNewestFirst(): void
    {
        $me = $this->createUser();
        $made = [];
        for ($i = 0; $i < 5; $i++) {
            $made[] = $this->makeExplainer($me, 'draft');
        }
        $newestFirst = array_reverse($made);

        $p1 = generator_my_space($this->pdo, $me, 'drafts', 2, 0);
        $this->assertSame(5, $p1['total']);
        $this->assertSame(2, $p1['limit']);
        $this->assertSame(0, $p1['offset']);
        $this->assertSame(array_slice($newestFirst, 0, 2), $this->ids($p1));

        $p2 = generator_my_space($this->pdo, $me, 'drafts', 2, 2);
        $this->assertSame(5, $p2['total']);
        $this->assertSame(2, $p2['offset']);
        $this->assertSame(array_slice($newestFirst, 2, 2), $this->ids($p2));

        $p3 = generator_my_space($this->pdo, $me, 'drafts', 2, 4);
        $this->assertSame(array_slice($newestFirst, 4, 2), $this->ids($p3));

        $beyond = generator_my_space($this->pdo, $me, 'drafts', 2, 10);
        $this->assertSame([], $beyond['items']);
        $this->assertSame(5, $beyond['total']);
    }

    public function testUnknownTabThrows400(): void
    {
        $me = $this->createUser();
        try {
            generator_my_space($this->pdo, $me, 'bogus', 10, 0);
            $this->fail('Expected ApiError');
        } catch (ApiError $e) {
            $this->assertSame(400, $e->getHttpStatus());
        }
    }

    public function testLoadOwnedReturnsOwnDraftWithMediaFlags(): void
    {
        $me = $this->createUser();
        $id = $this->makeExplainer($me, 'draft');

        $draft = generator_load_owned($this->pdo, $me, $id);
        $this->assertIsArray($draft);
        $this->assertSame($id, $draft['id']);
        $this->assertSame('draft', $draft['status']);
        $this->assertFalse($draft['has_video']);
        $this->assertFalse($draft['has_scenes']);
        $this->assertFalse($draft['has_narration']);
    }

    public function testLoadOwnedReturnsNullForForeignOrMissingId(): void
    {
        $me = $this->createUser();
        $other = $this->createUser();
        $foreign = $this->makeExplainer($other, 'draft');

        $this->assertNull(generator_load_owned($this->pdo, $me, $foreign));
        $this->assertNull(generator_load_owned($this->pdo, $me, 2147483000));
    }
}
