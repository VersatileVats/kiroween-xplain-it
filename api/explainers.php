<?php
declare(strict_types=1);

/**
 * Explainers endpoint (read-only): catalog list and explainer detail.
 *
 *   GET api/explainers.php?lens=&limit=&offset=     -> { items, total, limit, offset }
 *   GET api/explainers.php?slug=...|id=...[&version=N] -> explainer detail
 *
 * GET/detail are published-only and need no login. Member actions (session required):
 *   POST api/explainers.php?action=generate  {topic, lens, request_id} -> {draft, balance, cost}
 *   POST api/explainers.php?action=publish   {id}                      -> {explainer}
 *   POST api/explainers.php?action=scene_image {id, version_number, scene_index} -> {status, image_url, scene_index, reason}
 *   POST api/explainers.php?action=set_thumbnail {id, version_number, scene_index} -> {scene_index, thumbnail_url}
 *   POST api/explainers.php?action=react {explainer_id, reaction, active} -> {counts, mine}
 *   GET  api/explainers.php?action=my_space&tab=&limit=&offset=        -> {tab, items, total, limit, offset}
 *        optional &focus=<explainer id>: offset moves to the page holding it; adds focus_found (bool)
 *   GET  api/explainers.php?action=draft&id=                           -> {draft}
 * Logic lives in explainers_handle() so tests can include this file and call it.
 */

require_once __DIR__ . '/lib/envelope.php';
require_once __DIR__ . '/lib/validation.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/request_helpers.php';
require_once __DIR__ . '/lib/reaction_service.php';
require_once __DIR__ . '/lib/access_log.php';

const EXPLAINERS_MAX_LIMIT = 50;
const EXPLAINERS_DEFAULT_LIMIT = 20;
const EXPLAINERS_MY_SPACE_DEFAULT_LIMIT = 6;


/** Session user id, or null for a guest or a stale session. */
function explainers_optional_user(PDO $pdo, ?callable $getUserId): ?int
{
    // A guest without a session cookie never starts a session.
    if ($getUserId === null && session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[session_name()])) {
        return null;
    }
    try {
        return explainers_require_user($pdo, $getUserId);
    } catch (ApiError $e) {
        if ($e->getCode() === 401) {
            return null;
        }
        throw $e;
    }
}

/**
 * Usernames keyed by user id. Never selects email.
 *
 * @param array<int,int> $ids
 * @return array<int,string>
 */
function explainers_usernames(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if ($ids === []) {
        return [];
    }
    $stmt = $pdo->prepare('SELECT id, username FROM xit_users WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r['id']] = (string) $r['username'];
    }
    return $out;
}

/**
 * Run the endpoint. Returns the envelope output (the JSON string in testable mode).
 *
 * @param array|callable|null $body decoded POST body, or a callable that returns it
 *                                  (called only after auth and Content-Type checks)
 */
function explainers_handle(
    PDO $pdo,
    string $method,
    array $query,
    $body = null,
    ?callable $getUserId = null,
    ?string $contentType = null,
    ?callable $textTransport = null,
    ?callable $ttsTransport = null,
    ?callable $embedTransport = null,
    $rawBody = null,
    ?int $contentLength = null,
    ?callable $imageTransport = null
) {
    return envelope_handle(function () use ($pdo, $method, $query, $body, $getUserId, $contentType, $textTransport, $ttsTransport, $embedTransport, $rawBody, $contentLength, $imageTransport) {
        $verb = strtoupper($method);
        $action = $query['action'] ?? null;

        if ($verb === 'POST') {
            if (!in_array($action, ['generate', 'publish', 'narrate', 'delete_draft', 'upload_video', 'scene_image', 'set_thumbnail', 'react'], true)) {
                throw new ApiError(405, 'Method not allowed');
            }
            require_once __DIR__ . '/lib/generator_service.php';
            $userId = explainers_require_user($pdo, $getUserId);
            if ($action === 'upload_video') {
                $saved = explainers_upload_video($pdo, $userId, $query, (string) $contentType, $rawBody, $contentLength);
                app_log('event', 'video_saved', [
                    'username' => access_log_user($pdo, $userId),
                    'title' => is_array($saved) ? (string) ($saved['title'] ?? '') : '',
                    'version' => is_array($saved) ? (int) ($saved['version'] ?? 0) : 0,
                ]);
                return envelope_success(['draft' => $saved]);
            }
            explainers_require_json($contentType);
            if ($body instanceof Closure) {
                $body = $body();
            }
            if (!is_array($body)) {
                throw new ApiError(400, 'Invalid request body');
            }
            if ($action === 'react') {
                return envelope_success(explainers_react($pdo, $userId, $body));
            }
            if ($action === 'generate') {
                $generated = generator_generate($pdo, $userId, $body, $textTransport, $ttsTransport);
                $name = access_log_user($pdo, $userId);
                $d = is_array($generated['draft'] ?? null) ? $generated['draft'] : [];
                app_log('event', 'video_generated', [
                    'username' => $name,
                    'title' => (string) ($d['title'] ?? ''),
                    'lens' => (string) ($d['lens'] ?? ''),
                    'version' => (int) ($d['version'] ?? 1),
                    'explainer' => (int) ($d['id'] ?? 0),
                    'cost' => (int) ($generated['cost'] ?? 0),
                    'narration' => !empty($d['has_narration']),
                ]);
                return envelope_success($generated);
            }
            if ($action === 'scene_image') {
                require_once __DIR__ . '/lib/scene_image_service.php';
                return envelope_success(scene_image_run($pdo, $userId, $body, $imageTransport));
            }
            if ($action === 'set_thumbnail') {
                return envelope_success(generator_set_thumbnail($pdo, $userId, $body));
            }
            $id = validation_strict_int($body['id'] ?? null, 'id');
            if ($action === 'narrate') {
                return envelope_success(['draft' => generator_narrate($pdo, $userId, $id, $ttsTransport)]);
            }
            if ($action === 'delete_draft') {
                generator_delete_draft($pdo, $userId, $id);
                return envelope_success(['deleted' => true]);
            }
            $published = generator_publish($pdo, $userId, $id, $embedTransport);
            $name = access_log_user($pdo, $userId);
            app_log('event', 'published', [
                'username' => $name,
                'title' => is_array($published) ? (string) ($published['title'] ?? '') : '',
                'version' => is_array($published) ? (int) ($published['version'] ?? 0) : 0,
            ]);
            return envelope_success(['explainer' => $published]);
        }

        if ($verb === 'GET' && $action === 'my_space') {
            require_once __DIR__ . '/lib/generator_service.php';
            $userId = explainers_require_user($pdo, $getUserId);
            try {
                require_once __DIR__ . '/lib/collab_service.php';
                collab_expire_overdue($pdo, $userId);
            } catch (Throwable $e) {
                // Swallowed: the next read retries.
            }
            $tab = $query['tab'] ?? null;
            if (!is_string($tab) || !in_array($tab, ['created', 'collaborated', 'drafts'], true)) {
                throw new ApiError(400, 'Invalid tab');
            }
            [$limit, $offset] = validate_limit_offset(
                $query['limit'] ?? null,
                $query['offset'] ?? null,
                EXPLAINERS_MAX_LIMIT,
                EXPLAINERS_MY_SPACE_DEFAULT_LIMIT
            );
            $focus = array_key_exists('focus', $query) ? validation_strict_int($query['focus'], 'focus') : null;
            if ($focus !== null && $focus < 1) {
                throw new ApiError(400, 'Invalid focus');
            }
            return envelope_success(generator_my_space($pdo, $userId, $tab, $limit, $offset, $focus));
        }

        if ($verb === 'GET' && $action === 'draft') {
            require_once __DIR__ . '/lib/generator_service.php';
            $userId = explainers_require_user($pdo, $getUserId);
            $id = validation_strict_int($query['id'] ?? null, 'id');
            $draft = $id < 1 ? null : generator_load_owned($pdo, $userId, $id);
            if ($draft === null) {
                throw new ApiError(404, 'Explainer not found');
            }
            return envelope_success(['draft' => $draft]);
        }

        if ($verb !== 'GET') {
            throw new ApiError(405, 'Method not allowed');
        }
        if (array_key_exists('slug', $query) || array_key_exists('id', $query)) {
            return envelope_success(explainers_detail($pdo, $query, explainers_optional_user($pdo, $getUserId)));
        }
        return envelope_success(explainers_list($pdo, $query, explainers_optional_user($pdo, $getUserId)));
    });
}

/**
 * Set one reaction on or off for the session user. Any user id in the body is ignored.
 *
 * @return array{counts: array<string,int>, mine: array<string,bool>}
 */
function explainers_react(PDO $pdo, int $userId, array $body): array
{
    require_once __DIR__ . '/lib/search_service.php';

    $explainerId = $body['explainer_id'] ?? null;
    $kind = $body['reaction'] ?? null;
    $active = $body['active'] ?? null;
    if (!is_int($explainerId) || $explainerId < 1) {
        throw new ApiError(422, 'Invalid explainer_id');
    }
    if (!is_string($kind) || !reaction_valid_kind($kind)) {
        throw new ApiError(422, 'Unknown reaction');
    }
    if (!is_bool($active)) {
        throw new ApiError(422, 'Invalid active flag');
    }
    if (!rate_limit_take($pdo, 'react:u:' . $userId, reaction_rate_limit(), REACTION_RATE_WINDOW)) {
        throw new ApiError(429, 'Too many reactions, try again shortly');
    }
    return reaction_set($pdo, $userId, $explainerId, $kind, $active);
}

const EXPLAINERS_UPLOAD_LIMIT = 10;
const EXPLAINERS_UPLOAD_WINDOW_SECONDS = 60;

/**
 * Handle a raw-body video upload for the session user's own explainer. No ledger changes.
 *
 * @param resource|null $rawBody body stream, php://input when null
 * @return array<string,mixed> draft shape
 */
function explainers_upload_video(PDO $pdo, int $userId, array $query, string $contentType, $rawBody, ?int $contentLength): array
{
    require_once __DIR__ . '/lib/config.php';
    require_once __DIR__ . '/lib/media.php';
    require_once __DIR__ . '/lib/search_service.php';

    $max = config_media_max_video_bytes();
    if ($contentLength !== null && $contentLength > $max) {
        throw new ApiError(413, 'The video file is too large');
    }
    if (!rate_limit_take($pdo, 'upload:u:' . $userId, EXPLAINERS_UPLOAD_LIMIT, EXPLAINERS_UPLOAD_WINDOW_SECONDS)) {
        throw new ApiError(429, 'Too many uploads, try again shortly');
    }
    $id = validation_strict_int($query['id'] ?? null, 'id');
    if ($id < 1) {
        throw new ApiError(404, 'Explainer not found');
    }

    $opened = false;
    if (!is_resource($rawBody)) {
        $rawBody = fopen('php://input', 'rb');
        $opened = true;
        if ($rawBody === false) {
            throw new RuntimeException('Cannot read request body');
        }
    }
    try {
        $head = (string) fread($rawBody, 16);
        $ext = media_validate_video_head($contentType, $head, $max);
        media_require_owned_uploadable($pdo, $userId, $id);
        if (!rewind($rawBody)) {
            throw new ApiError(400, 'Invalid request body');
        }
        $path = media_store_video_stream($rawBody, $ext, $max);
    } finally {
        if ($opened) {
            fclose($rawBody);
        }
    }
    return media_attach_video($pdo, $userId, $id, $path);
}

/** @return array{items:array<int,array<string,mixed>>,total:int,limit:int,offset:int} */
function explainers_list(PDO $pdo, array $query, ?int $viewerId = null): array
{
    require_once __DIR__ . '/lib/generator_service.php';
    if (array_key_exists('version', $query)) {
        throw new ApiError(400, 'Invalid version: requires slug or id');
    }
    $lens = array_key_exists('lens', $query) ? validate_lens($query['lens']) : null;
    [$limit, $offset] = validate_limit_offset($query['limit'] ?? null, $query['offset'] ?? null, EXPLAINERS_MAX_LIMIT, EXPLAINERS_DEFAULT_LIMIT);

    $from = ' FROM xit_explainers e
            JOIN xit_explainer_versions v ON v.explainer_id = e.id
              AND v.version_number = (SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id AND v2.status = \'published\')
            WHERE e.status = \'published\' AND v.status = \'published\''
        . ($lens !== null ? ' AND v.lens = :lens' : '');

    $countStmt = $pdo->prepare('SELECT COUNT(*)' . $from);
    if ($lens !== null) {
        $countStmt->bindValue(':lens', $lens, PDO::PARAM_STR);
    }
    $countStmt->execute();
    $total = (int) $countStmt->fetchColumn();

    $sql = 'SELECT e.id, e.slug, e.title, e.created_at, v.version_number, v.lens, v.summary,
                   (v.media_path IS NOT NULL) AS has_video, v.scenes_json, v.thumbnail_scene_index,
                   e.creator_user_id, v.collaborator_user_id'
        . $from
        . ' ORDER BY e.created_at DESC, e.id DESC LIMIT :lim OFFSET :off';
    $stmt = $pdo->prepare($sql);
    if ($lens !== null) {
        $stmt->bindValue(':lens', $lens, PDO::PARAM_STR);
    }
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->bindValue(':off', $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $tags = explainers_tags($pdo, array_map(static fn ($r) => (int) $r['id'], $rows));
    $userIds = [];
    foreach ($rows as $r) {
        foreach (['creator_user_id', 'collaborator_user_id'] as $col) {
            if ($r[$col] !== null) {
                $userIds[] = (int) $r[$col];
            }
        }
    }
    $names = explainers_usernames($pdo, $userIds);
    $reactions = reaction_summaries_for($pdo, array_map(static fn ($r) => (int) $r['id'], $rows), $viewerId);
    $items = [];
    foreach ($rows as $r) {
        $id = (int) $r['id'];
        $coAuthors = [];
        foreach (['creator_user_id', 'collaborator_user_id'] as $col) {
            if ($r[$col] !== null && isset($names[(int) $r[$col]])) {
                $coAuthors[] = $names[(int) $r[$col]];
            }
        }
        $items[] = [
            'id' => $id,
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'lens' => (string) $r['lens'],
            'summary' => (string) $r['summary'],
            'tags' => $tags[$id] ?? [],
            'has_video' => (bool) $r['has_video'],
            'thumbnail_url' => generator_thumbnail_url(is_string($r['scenes_json']) ? $r['scenes_json'] : null, generator_row_thumbnail_index($r)),
            'latest_version' => (int) $r['version_number'],
            'co_authors' => $coAuthors,
            'reactions' => $reactions[$id] ?? reaction_empty_summary(),
            'created_at' => (string) $r['created_at'],
        ];
    }
    return ['items' => $items, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
}

/** @return array<string,mixed> */
function explainers_detail(PDO $pdo, array $query, ?int $viewerId = null): array
{
    require_once __DIR__ . '/lib/generator_service.php';
    $hasSlug = array_key_exists('slug', $query);
    $hasId = array_key_exists('id', $query);
    if ($hasSlug && $hasId) {
        throw new ApiError(400, 'Provide either slug or id, not both');
    }

    // Validate every parameter before touching the database.
    $id = null;
    $slug = null;
    if ($hasId) {
        $id = validation_strict_int($query['id'], 'id');
        if ($id < 1) {
            throw new ApiError(400, 'Invalid id: must be 1 or greater');
        }
    } else {
        $slug = $query['slug'];
        if (!is_string($slug) || $slug === '' || strlen($slug) > 120 || !mb_check_encoding($slug, 'UTF-8')) {
            throw new ApiError(400, 'Invalid slug');
        }
    }

    $version = null;
    if (array_key_exists('version', $query)) {
        $version = validation_strict_int($query['version'], 'version');
        if ($version < 1) {
            throw new ApiError(400, 'Invalid version: must be 1 or greater');
        }
    }

    if ($id !== null) {
        $stmt = $pdo->prepare('SELECT id, slug, title, creator_user_id, created_at, updated_at FROM xit_explainers WHERE id = :id AND status = \'published\'');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
    } else {
        $stmt = $pdo->prepare('SELECT id, slug, title, creator_user_id, created_at, updated_at FROM xit_explainers WHERE slug = :slug AND status = \'published\'');
        $stmt->bindValue(':slug', $slug, PDO::PARAM_STR);
    }

    $stmt->execute();
    $e = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($e === false) {
        throw new ApiError(404, 'Explainer not found');
    }
    $eid = (int) $e['id'];

    $vs = $pdo->prepare('SELECT version_number FROM xit_explainer_versions WHERE explainer_id = :eid AND status = \'published\' ORDER BY version_number ASC');
    $vs->bindValue(':eid', $eid, PDO::PARAM_INT);
    $vs->execute();
    $numbers = array_map('intval', $vs->fetchAll(PDO::FETCH_COLUMN));
    if ($numbers === []) {
        throw new ApiError(404, 'Explainer not found');
    }

    $wanted = $version ?? max($numbers);
    if (!in_array($wanted, $numbers, true)) {
        throw new ApiError(404, 'Version not found');
    }

    $vq = $pdo->prepare('SELECT version_number, lens, summary, body, video_script, media_path, scenes_json, thumbnail_scene_index, created_at, collaborator_user_id
                         FROM xit_explainer_versions WHERE explainer_id = :eid AND version_number = :ver AND status = \'published\'');
    $vq->bindValue(':eid', $eid, PDO::PARAM_INT);
    $vq->bindValue(':ver', $wanted, PDO::PARAM_INT);
    $vq->execute();
    $v = $vq->fetch(PDO::FETCH_ASSOC);
    if ($v === false) {
        throw new ApiError(404, 'Version not found');
    }

    $tags = explainers_tags($pdo, [$eid]);
    $creatorId = $e['creator_user_id'] === null ? null : (int) $e['creator_user_id'];
    $collabId = $v['collaborator_user_id'] === null ? null : (int) $v['collaborator_user_id'];
    $names = explainers_usernames($pdo, array_values(array_filter([$creatorId, $collabId], static fn ($x) => $x !== null)));
    $creatorName = $creatorId !== null ? ($names[$creatorId] ?? null) : null;
    $collabName = $collabId !== null ? ($names[$collabId] ?? null) : null;

    $openRequest = null;
    if ($viewerId !== null) {
        $or = $pdo->prepare(
            'SELECT status FROM xit_collab_requests
             WHERE explainer_id = ? AND requester_user_id = ? AND status IN (\'pending\', \'accepted\')
             ORDER BY (status = \'pending\') DESC, id DESC LIMIT 1'
        );
        $or->execute([$eid, $viewerId]);
        $st = $or->fetchColumn();
        $openRequest = $st === false ? null : (string) $st;
    }

    return [
        'id' => $eid,
        'creator' => $creatorName !== null ? ['username' => $creatorName] : null,
        'collaborator' => $collabName !== null ? ['username' => $collabName] : null,
        'viewer' => [
            'is_creator' => $viewerId !== null && $creatorId !== null && $viewerId === $creatorId,
            'open_request' => $openRequest,
        ],
        'co_authors' => array_values(array_filter([$creatorName, $collabName], static fn ($x) => $x !== null)),
        'slug' => (string) $e['slug'],
        'title' => (string) $e['title'],
        'tags' => $tags[$eid] ?? [],
        'lens' => (string) $v['lens'],
        'summary' => (string) $v['summary'],
        'body' => (string) $v['body'],
        'video_script' => $v['video_script'] === null ? null : (string) $v['video_script'],
        'media_path' => $v['media_path'] === null ? null : (string) $v['media_path'],
        'has_video' => $v['media_path'] !== null,
        'thumbnail_url' => generator_thumbnail_url(is_string($v['scenes_json']) ? $v['scenes_json'] : null, generator_row_thumbnail_index($v)),
        'reactions' => reaction_summary($pdo, $eid, $viewerId),
        'version' => (int) $v['version_number'],
        'versions' => $numbers,
        'created_at' => (string) $e['created_at'],
        'updated_at' => (string) $e['updated_at'],
    ];
}

/**
 * Tags per explainer id, sorted ascending.
 *
 * @param array<int,int> $ids
 * @return array<int,array<int,string>>
 */
function explainers_tags(PDO $pdo, array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT explainer_id, tag FROM xit_explainer_tags WHERE explainer_id IN ({$placeholders}) ORDER BY tag ASC");
    foreach (array_values($ids) as $i => $id) {
        $stmt->bindValue($i + 1, $id, PDO::PARAM_INT);
    }
    $stmt->execute();
    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r['explainer_id']][] = (string) $r['tag'];
    }
    return $out;
}

// Run only when requested directly, not when included by tests.
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    envelope_handle(static function () {
        $length = isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string) $_SERVER['CONTENT_LENGTH'])
            ? (int) $_SERVER['CONTENT_LENGTH'] : null;
        return explainers_handle(
            db(),
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $_GET,
            static fn (): array => explainers_read_body($length),
            null,
            $_SERVER['CONTENT_TYPE'] ?? null,
            null,
            null,
            null,
            null,
            $length
        );
    });
}
