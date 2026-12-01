<?php

declare(strict_types=1);

require_once __DIR__ . '/CreditTestCase.php';
require_once __DIR__ . '/../api/lib/config.php';
require_once __DIR__ . '/../api/lib/media.php';
require_once __DIR__ . '/../api/explainers.php';

/**
 * Endpoint-level checks for POST api/explainers.php?action=upload_video.
 * Calls explainers_handle() with an injected user id and injectable php://temp body
 * streams. No network. Each test runs inside CreditTestCase's rolled-back transaction;
 * uploaded files are deleted in tearDown.
 *
 * Covers 200, 400, 401, 404, 413, 415, 429 and checks that uploads never touch the ledger.
 *
 * **Validates: Requirements 8.2, 8.4, 8.5, 8.6, 8.7, 8.11**
 */
#[\PHPUnit\Framework\Attributes\Group('db')]
final class ExplainersUploadEndpointTest extends CreditTestCase
{
    private const CAP = 1048576; // smallest value config_media_max_video_bytes() allows

    /** @var array<string,string|false> */
    private array $prevEnv = [];
    /** @var list<string> relative media paths to delete in tearDown */
    private array $createdPaths = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->prevEnv['MEDIA_MAX_VIDEO_BYTES'] = getenv('MEDIA_MAX_VIDEO_BYTES');
        $GLOBALS['__config_paths'] = [];
        putenv('MEDIA_MAX_VIDEO_BYTES=' . self::CAP);
        config_reset();
        envelope_test_mode(true);
        $this->createdPaths = [];
    }

    protected function tearDown(): void
    {
        envelope_test_mode(false);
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

    private function mp4(int $extra = 64): string
    {
        return "\x00\x00\x00\x18ftypmp42" . str_repeat("\x00", 4) . str_repeat('a', $extra);
    }

    private function webm(int $extra = 64): string
    {
        return "\x1A\x45\xDF\xA3" . str_repeat('b', $extra);
    }

    /** @return resource */
    private function stream(string $bytes)
    {
        $h = fopen('php://temp', 'w+b');
        $this->assertNotFalse($h);
        fwrite($h, $bytes);
        rewind($h);
        return $h;
    }

    /**
     * Insert a one-version explainer.
     *
     * @param string|null $scenesJson null for a legacy explainer with no scenes
     */
    private function createExplainer(int $ownerId, string $status = 'draft', ?string $scenesJson = '[{"start":0}]', ?string $mediaPath = null): int
    {
        $this->pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, ?, ?)')
            ->execute(['upload-' . bin2hex(random_bytes(8)), 'Upload test ' . bin2hex(random_bytes(4)), $status, $ownerId]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO xit_explainer_versions
                (explainer_id, version_number, lens, summary, body, video_script, scenes_json, media_path)
             VALUES (?, 1, \'eli12\', ?, ?, ?, ?, ?)'
        )->execute([
            $id,
            'A short summary of the topic that is long enough.',
            str_repeat('This is one sentence of the body. ', 8),
            'A short narration script for the video.',
            $scenesJson,
            $mediaPath,
        ]);
        return $id;
    }

    /**
     * POST an upload and return [httpStatus, decoded body].
     *
     * @param string|null $bytes body bytes; null passes no stream
     * @return array{0:int,1:array<string,mixed>}
     */
    private function upload(?int $userId, int $id, ?string $type, ?string $bytes, ?int $length = null): array
    {
        explainers_handle(
            $this->pdo,
            'POST',
            ['action' => 'upload_video', 'id' => $id],
            null,
            static fn () => $userId,
            $type,
            null,
            null,
            null,
            $bytes === null ? null : $this->stream($bytes),
            $length ?? ($bytes === null ? null : strlen($bytes))
        );
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $decoded = json_decode($r['body'], true);
        $this->assertIsArray($decoded);
        if (($decoded['ok'] ?? false) === true && is_string($decoded['data']['draft']['media_path'] ?? null)) {
            $this->createdPaths[] = $decoded['data']['draft']['media_path'];
        }
        return [$r['status'], $decoded];
    }

    private function assertError(int $expected, array $result): void
    {
        $this->assertSame($expected, $result[0]);
        $this->assertFalse($result[1]['ok']);
        $this->assertIsString($result[1]['error']);
        $this->assertArrayNotHasKey('data', $result[1]);
    }

    /** @return list<string> */
    private function videoDirEntries(): array
    {
        $dir = media_web_root() . '/' . MEDIA_VIDEO_SUBDIR;
        if (!is_dir($dir)) {
            return [];
        }
        $all = scandir($dir);
        $entries = array_values(array_diff($all === false ? [] : $all, ['.', '..']));
        sort($entries);
        return $entries;
    }

    private function storedMediaPath(int $explainerId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT media_path FROM xit_explainer_versions WHERE explainer_id = ?');
        $stmt->execute([$explainerId]);
        $v = $stmt->fetchColumn();
        return is_string($v) ? $v : null;
    }

    private function fundedUser(int $balance): int
    {
        $id = $this->createUser(0);
        credit_apply($this->pdo, $id, $balance, 'adjustment');
        return $id;
    }

    // ---- 200 -------------------------------------------------------------

    public function testMp4UploadStoresFileSetsMediaPathAndLeavesLedgerAlone(): void
    {
        $uid = $this->fundedUser(100);
        $ledger = $this->ledgerCount($uid);
        $id = $this->createExplainer($uid);
        $bytes = $this->mp4();

        [$status, $body] = $this->upload($uid, $id, 'video/mp4', $bytes);

        $this->assertSame(200, $status);
        $this->assertTrue($body['ok']);
        $draft = $body['data']['draft'];
        $this->assertSame($id, $draft['id']);
        $this->assertTrue($draft['has_video']);
        $this->assertMatchesRegularExpression('#\Auploads/video/[0-9a-f]{32}\.mp4\z#', $draft['media_path']);
        $this->assertSame($draft['media_path'], $this->storedMediaPath($id));
        $file = media_web_root() . '/' . $draft['media_path'];
        $this->assertFileExists($file);
        $this->assertSame($bytes, file_get_contents($file));

        $this->assertSame(100, $this->fetchBalance($uid));
        $this->assertSame($ledger, $this->ledgerCount($uid));
    }

    public function testWebmUploadWithMimeParametersIsStoredAsWebmAndReplacesPreviousFile(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);

        [, $first] = $this->upload($uid, $id, 'video/mp4', $this->mp4());
        $old = $first['data']['draft']['media_path'];
        $this->assertFileExists(media_web_root() . '/' . $old);

        [$status, $body] = $this->upload($uid, $id, 'Video/WebM; codecs=vp9,opus', $this->webm());
        $this->assertSame(200, $status);
        $new = $body['data']['draft']['media_path'];
        $this->assertMatchesRegularExpression('#\Auploads/video/[0-9a-f]{32}\.webm\z#', $new);
        $this->assertFileExists(media_web_root() . '/' . $new);
        $this->assertFileDoesNotExist(media_web_root() . '/' . $old, 'previous video is removed');
        $this->assertSame($new, $this->storedMediaPath($id));
    }

    public function testPublishedExplainerWithoutVideoAcceptsUpload(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid, 'published');

        [$status, $body] = $this->upload($uid, $id, 'video/webm', $this->webm());
        $this->assertSame(200, $status);
        $this->assertSame('published', $body['data']['draft']['status']);
    }

    // ---- 401 -------------------------------------------------------------

    public function testGuestGets401AndNothingIsStored(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $before = $this->videoDirEntries();

        $this->assertError(401, $this->upload(null, $id, 'video/mp4', $this->mp4()));
        $this->assertError(401, $this->upload(2147483000, $id, 'video/mp4', $this->mp4()));

        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($id));
    }

    // ---- 404 -------------------------------------------------------------

    public function testForeignMissingLegacyAndAlreadyPublishedVideoGive404(): void
    {
        $owner = $this->createUser(0);
        $other = $this->createUser(0);
        $own = $this->createExplainer($owner);
        $legacy = $this->createExplainer($owner, 'draft', null);
        $done = $this->createExplainer($owner, 'published', '[{"start":0}]', 'uploads/video/' . str_repeat('a', 32) . '.mp4');
        $before = $this->videoDirEntries();

        $this->assertError(404, $this->upload($other, $own, 'video/mp4', $this->mp4()));
        $this->assertError(404, $this->upload($owner, $own + 1000000, 'video/mp4', $this->mp4()));
        $this->assertError(404, $this->upload($owner, 0, 'video/mp4', $this->mp4()));
        $this->assertError(404, $this->upload($owner, $legacy, 'video/mp4', $this->mp4()));
        $this->assertError(404, $this->upload($owner, $done, 'video/mp4', $this->mp4()));

        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($own));
    }

    // ---- 415 / 400 -------------------------------------------------------

    public function testDisallowedContentTypeReturns415(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $before = $this->videoDirEntries();

        foreach (['application/json', 'video/quicktime', 'image/png', '', null] as $type) {
            $this->assertError(415, $this->upload($uid, $id, $type, $this->mp4()));
        }
        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($id));
    }

    public function testSignatureMismatchAndEmptyBodyReturn400(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $before = $this->videoDirEntries();

        $this->assertError(400, $this->upload($uid, $id, 'video/mp4', $this->webm()));
        $this->assertError(400, $this->upload($uid, $id, 'video/webm', $this->mp4()));
        $this->assertError(400, $this->upload($uid, $id, 'video/mp4', str_repeat('x', 200)));
        $this->assertError(400, $this->upload($uid, $id, 'video/mp4', ''));
        $this->assertError(400, $this->upload($uid, $id, 'video/webm', ''));

        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($id));
    }

    // ---- 413 -------------------------------------------------------------

    public function testOverCapByContentLengthReturns413WithoutReadingBody(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $before = $this->videoDirEntries();

        $this->assertError(413, $this->upload($uid, $id, 'video/mp4', $this->mp4(), self::CAP + 1));
        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($id));
    }

    public function testOverCapWhileStreamingReturns413AndLeavesNoTempFile(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $before = $this->videoDirEntries();

        // No Content-Length is known (chunked), so the cap is enforced while reading.
        $body = $this->mp4(self::CAP); // header bytes + CAP filler, so over the cap
        explainers_handle(
            $this->pdo,
            'POST',
            ['action' => 'upload_video', 'id' => $id],
            null,
            static fn () => $uid,
            'video/mp4',
            null,
            null,
            null,
            $this->stream($body),
            null
        );
        $r = envelope_last_response();
        $this->assertNotNull($r);
        $this->assertSame(413, $r['status']);

        $this->assertSame($before, $this->videoDirEntries(), 'no stored or temp file remains');
        $this->assertNull($this->storedMediaPath($id));
    }

    public function testBodyExactlyAtCapIsAccepted(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);
        $head = $this->mp4(0);
        $body = $head . str_repeat('c', self::CAP - strlen($head));
        $this->assertSame(self::CAP, strlen($body));

        [$status] = $this->upload($uid, $id, 'video/mp4', $body);
        $this->assertSame(200, $status);
    }

    // ---- 429 -------------------------------------------------------------

    public function testRequestAfterTenUploadsInAWindowReturns429(): void
    {
        $uid = $this->createUser(0);
        $id = $this->createExplainer($uid);

        for ($i = 0; $i < EXPLAINERS_UPLOAD_LIMIT; $i++) {
            $this->assertError(415, $this->upload($uid, $id, 'text/plain', $this->mp4()));
        }
        $before = $this->videoDirEntries();
        $this->assertError(429, $this->upload($uid, $id, 'video/mp4', $this->mp4()));
        $this->assertSame($before, $this->videoDirEntries());
        $this->assertNull($this->storedMediaPath($id));

        // The limit is per user.
        $other = $this->createUser(0);
        $otherId = $this->createExplainer($other);
        [$status] = $this->upload($other, $otherId, 'video/mp4', $this->mp4());
        $this->assertSame(200, $status);
    }
}
