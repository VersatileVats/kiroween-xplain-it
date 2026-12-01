<?php
declare(strict_types=1);

/**
 * Generator service: pure validation and slug helpers (task 3.1).
 * DB-backed parts (generate, publish, my_space) are added in task 4.1.
 */

require_once __DIR__ . '/envelope.php';
require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/credit_service.php';
require_once __DIR__ . '/gemini_client.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/search_service.php';
require_once __DIR__ . '/embedding_service.php';
require_once __DIR__ . '/activity_service.php';
require_once __DIR__ . '/config.php';

const GENERATION_COST = 20;
const GENERATION_TOPIC_MAX = 120;
const GENERATION_RATE_LIMIT = 3;
const GENERATION_RATE_WINDOW = 60;

const GENERATION_REQUEST_ID_PATTERN = '/\A[A-Za-z0-9_-]{16,64}\z/';

const GENERATION_TITLE_MIN = 3;
const GENERATION_TITLE_MAX = 120;
const GENERATION_SUMMARY_MIN = 20;
const GENERATION_SUMMARY_MAX = 300;
const GENERATION_BODY_MIN = 300;
const GENERATION_BODY_MAX = 1800;
const GENERATION_VIDEO_SCRIPT_MIN = 150;
const GENERATION_VIDEO_SCRIPT_MAX = 700;
const GENERATION_TAGS_MIN = 3;
const GENERATION_TAGS_MAX = 6;
const GENERATION_TAG_PATTERN = '/\A[a-z0-9][a-z0-9 -]{0,29}\z/';

const GENERATION_SLUG_MAX = 100;
const GENERATION_SLUG_FALLBACK = 'explainer';

if (!class_exists('GeneratorOutputError')) {
    /** Thrown when a Gemini response fails validation (Requirement 10.5). */
    class GeneratorOutputError extends RuntimeException
    {
    }
}

/**
 * Validate a generate request body (Requirement 8.6). Runs before any
 * Gemini call or database write.
 *
 * @param array<string,mixed> $body
 * @return array{0:string,1:string,2:string} [topic, lens, requestId]
 */
function generator_validate_input(array $body): array
{
    $topic = $body['topic'] ?? null;
    if (!is_string($topic)) {
        throw new ApiError(400, 'Topic is required');
    }
    if (!mb_check_encoding($topic, 'UTF-8')) {
        throw new ApiError(400, 'Invalid topic: not valid UTF-8 text');
    }
    if (preg_match('/[\p{Cc}]/u', $topic) === 1) {
        throw new ApiError(400, 'Invalid topic: control characters are not allowed');
    }
    $collapsed = preg_replace('/\s+/u', ' ', $topic);
    if ($collapsed === null) {
        throw new ApiError(400, 'Invalid topic: not valid UTF-8 text');
    }
    $topic = trim($collapsed);
    if ($topic === '') {
        throw new ApiError(400, 'Topic is required');
    }
    if (mb_strlen($topic, 'UTF-8') > GENERATION_TOPIC_MAX) {
        throw new ApiError(400, 'Topic is too long: maximum is ' . GENERATION_TOPIC_MAX . ' characters');
    }

    $lens = validate_lens($body['lens'] ?? null);

    $requestId = $body['request_id'] ?? null;
    if (!is_string($requestId) || preg_match(GENERATION_REQUEST_ID_PATTERN, $requestId) !== 1) {
        throw new ApiError(400, 'Invalid request_id');
    }

    return [$topic, $lens, $requestId];
}

/**
 * Validate and clean a decoded Gemini response (Requirement 10.5).
 * Pure. Returns trimmed strings and normalized, unique, lowercase tags.
 *
 * @return array{title:string,summary:string,body:string,video_script:string,tags:list<string>,scenes:list<array<string,mixed>>}
 * @throws GeneratorOutputError
 */
function generator_validate_output(mixed $raw): array
{
    if (!is_array($raw)) {
        throw new GeneratorOutputError('response is not an object');
    }

    $title = generator_clean_text($raw['title'] ?? null, 'title', GENERATION_TITLE_MIN, GENERATION_TITLE_MAX, false);
    $summary = generator_clean_text($raw['summary'] ?? null, 'summary', GENERATION_SUMMARY_MIN, GENERATION_SUMMARY_MAX, false);
    $body = generator_clean_text($raw['body'] ?? null, 'body', GENERATION_BODY_MIN, GENERATION_BODY_MAX, true);
    $videoScript = generator_clean_text($raw['video_script'] ?? null, 'video_script', GENERATION_VIDEO_SCRIPT_MIN, GENERATION_VIDEO_SCRIPT_MAX, true);

    $rawTags = $raw['tags'] ?? null;
    if (!is_array($rawTags) || !array_is_list($rawTags)) {
        throw new GeneratorOutputError('tags is not a list');
    }
    $count = count($rawTags);
    if ($count < GENERATION_TAGS_MIN || $count > GENERATION_TAGS_MAX) {
        throw new GeneratorOutputError('tags count out of range');
    }

    $tags = [];
    foreach ($rawTags as $tag) {
        if (!is_string($tag) || !mb_check_encoding($tag, 'UTF-8')) {
            throw new GeneratorOutputError('tag is not a string');
        }
        $tag = mb_strtolower(trim($tag), 'UTF-8');
        if (preg_match(GENERATION_TAG_PATTERN, $tag) !== 1) {
            throw new GeneratorOutputError('tag has invalid format');
        }
        if (in_array($tag, $tags, true)) {
            throw new GeneratorOutputError('tags are not unique');
        }
        $tags[] = $tag;
    }

    $scenes = generator_validate_scenes($raw['scenes'] ?? null, SCENES_MODE_GENERATED);

    return [
        'title' => $title,
        'summary' => $summary,
        'body' => $body,
        'video_script' => $videoScript,
        'tags' => $tags,
        'scenes' => $scenes,
    ];
}

/** Trim and check one text field: string, UTF-8, length bounds, no HTML tags, no control chars. */
function generator_clean_text(mixed $value, string $field, int $min, int $max, bool $allowNewlines): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new GeneratorOutputError("{$field} is not a string");
    }
    $value = trim($value);
    $len = mb_strlen($value, 'UTF-8');
    if ($len < $min || $len > $max) {
        throw new GeneratorOutputError("{$field} length out of range");
    }
    $controlPattern = $allowNewlines ? '/[^\P{Cc}\n\r\t]/u' : '/\p{Cc}/u';
    if (preg_match($controlPattern, $value) === 1) {
        throw new GeneratorOutputError("{$field} contains control characters");
    }
    if (preg_match('/<\s*\/?\s*[a-zA-Z!?]/', $value) === 1) {
        throw new GeneratorOutputError("{$field} contains HTML");
    }
    return $value;
}

const SCENES_MIN = 4;
const SCENES_MAX = 8;
const SCENE_DURATION_MIN = 2.0;
const SCENE_DURATION_MAX = 10.0;
const SCENES_TOTAL_MIN = 27.0;
const SCENES_TOTAL_MAX = 33.0;
const SCENE_START_TOLERANCE = 0.2;
const SCENE_THEMES = ['amber', 'lime', 'coral', 'cyan'];
const SCENE_HEADING_MAX = 50;
const SCENE_TEXT_MAX = 140;
const SCENE_ITEMS_MAX = 4;
const SCENE_ITEM_MAX = 40;
const SCENE_IMAGE_PROMPT_MIN = 1;
const SCENE_IMAGE_PROMPT_MAX = 300;
const SCENE_IMAGE_URL_PATTERN = MEDIA_SCENE_URL_PATTERN;
const SCENES_MODE_GENERATED = 'generated';
const SCENES_MODE_STORED = 'stored';

/**
 * Validate decoded video scenes (Requirements 5.4-5.7, 2.6-2.9, 3.x). Pure.
 * Returns the canonical form: starts recomputed as running sums of durations,
 * numbers rounded to one decimal, only the eight known keys.
 *
 * Mode 'generated' (model output): image_prompt is required, image_url is discarded (null).
 * Mode 'stored' (database, seed, legacy): image_prompt is optional (absent or null gives null),
 * image_url is optional and must match SCENE_IMAGE_URL_PATTERN, otherwise the scenes are rejected.
 *
 * @return list<array{start:float,duration:float,heading:string,text:string,items:list<string>,theme:string,image_prompt:?string,image_url:?string}>
 * @throws GeneratorOutputError
 */
function generator_validate_scenes(mixed $raw, string $mode = SCENES_MODE_STORED): array
{
    if ($mode !== SCENES_MODE_GENERATED && $mode !== SCENES_MODE_STORED) {
        throw new InvalidArgumentException('Unknown scenes mode');
    }
    if (!is_array($raw) || !array_is_list($raw)) {
        throw new GeneratorOutputError('scenes is not a list');
    }
    $count = count($raw);
    if ($count < SCENES_MIN || $count > SCENES_MAX) {
        throw new GeneratorOutputError('scenes count out of range');
    }

    $out = [];
    $expectedStart = 0.0;
    $runningStart = 0.0;
    $total = 0.0;
    foreach ($raw as $i => $scene) {
        if (!is_array($scene)) {
            throw new GeneratorOutputError("scene {$i} is not an object");
        }
        $start = $scene['start'] ?? null;
        $duration = $scene['duration'] ?? null;
        foreach (['start' => $start, 'duration' => $duration] as $name => $num) {
            if ((!is_int($num) && !is_float($num)) || !is_finite((float) $num)) {
                throw new GeneratorOutputError("scene {$i} {$name} is not a number");
            }
        }
        $start = (float) $start;
        $duration = (float) $duration;
        if ($duration < SCENE_DURATION_MIN || $duration > SCENE_DURATION_MAX) {
            throw new GeneratorOutputError("scene {$i} duration out of range");
        }
        // Small epsilon keeps boundary values (e.g. exactly 0.2 off) from failing on float error.
        if (abs($start - $expectedStart) > SCENE_START_TOLERANCE + 1e-9) {
            throw new GeneratorOutputError("scene {$i} start is not contiguous");
        }

        $heading = generator_clean_text($scene['heading'] ?? null, "scene {$i} heading", 1, SCENE_HEADING_MAX, false);
        $text = generator_clean_text($scene['text'] ?? null, "scene {$i} text", 1, SCENE_TEXT_MAX, false);

        $rawItems = $scene['items'] ?? null;
        if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) > SCENE_ITEMS_MAX) {
            throw new GeneratorOutputError("scene {$i} items invalid");
        }
        $items = [];
        foreach ($rawItems as $j => $item) {
            $items[] = generator_clean_text($item, "scene {$i} item {$j}", 1, SCENE_ITEM_MAX, false);
        }

        $theme = $scene['theme'] ?? null;
        if (!is_string($theme) || !in_array($theme, SCENE_THEMES, true)) {
            throw new GeneratorOutputError("scene {$i} theme invalid");
        }

        $imagePrompt = $scene['image_prompt'] ?? null;
        $imageUrl = null;
        if ($mode === SCENES_MODE_GENERATED) {
            $imagePrompt = generator_clean_text($imagePrompt, "scene {$i} image_prompt", SCENE_IMAGE_PROMPT_MIN, SCENE_IMAGE_PROMPT_MAX, false);
        } else {
            if ($imagePrompt !== null) {
                $imagePrompt = generator_clean_text($imagePrompt, "scene {$i} image_prompt", SCENE_IMAGE_PROMPT_MIN, SCENE_IMAGE_PROMPT_MAX, false);
            }
            $imageUrl = $scene['image_url'] ?? null;
            if ($imageUrl !== null
                && (!is_string($imageUrl) || preg_match(SCENE_IMAGE_URL_PATTERN, $imageUrl) !== 1)) {
                throw new GeneratorOutputError("scene {$i} image_url invalid");
            }
        }

        $roundedDuration = round($duration, 1);
        $out[] = [
            'start' => round($runningStart, 1),
            'duration' => $roundedDuration,
            'heading' => $heading,
            'text' => $text,
            'items' => $items,
            'theme' => $theme,
            'image_prompt' => $imagePrompt,
            'image_url' => $imageUrl,
        ];
        $expectedStart = $start + $duration;
        $runningStart += $roundedDuration;
        $total += $duration;
    }

    if ($total < SCENES_TOTAL_MIN - 1e-9 || $total > SCENES_TOTAL_MAX + 1e-9) {
        throw new GeneratorOutputError('scenes total duration out of range');
    }
    return $out;
}

/**
 * Thumbnail for lists, search and detail. When the creator chose a scene
 * ($thumbnailSceneIndex) and that scene's image_url matches SCENE_IMAGE_URL_PATTERN,
 * that URL is returned. Otherwise the first scene's image_url when it matches the
 * pattern, else null. Never throws.
 */
function generator_thumbnail_url(?string $scenesJson, ?int $thumbnailSceneIndex = null): ?string
{
    if ($scenesJson === null || $scenesJson === '') {
        return null;
    }
    $scenes = json_decode($scenesJson, true);
    if (
        $thumbnailSceneIndex !== null
        && is_array($scenes)
        && isset($scenes[$thumbnailSceneIndex])
        && is_array($scenes[$thumbnailSceneIndex])
    ) {
        $chosen = $scenes[$thumbnailSceneIndex]['image_url'] ?? null;
        if (is_string($chosen) && preg_match(SCENE_IMAGE_URL_PATTERN, $chosen) === 1) {
            return $chosen;
        }
    }
    if (!is_array($scenes) || !isset($scenes[0]) || !is_array($scenes[0])) {
        return null;
    }
    $url = $scenes[0]['image_url'] ?? null;
    if (!is_string($url) || preg_match(SCENE_IMAGE_URL_PATTERN, $url) !== 1) {
        return null;
    }
    return $url;
}

/** Row value of thumbnail_scene_index as ?int (NULL or missing column gives null). */
function generator_row_thumbnail_index(array $row): ?int
{
    $v = $row['thumbnail_scene_index'] ?? null;
    return $v === null || $v === '' ? null : (int) $v;
}

/**
 * Store the creator's chosen thumbnail scene for the latest version of an own draft
 * (or own explainer without a video). Spends no credits, calls no Gemini endpoint and
 * writes no ledger row.
 *
 * @param array<string,mixed> $body id, version_number, scene_index
 * @return array{scene_index:int, thumbnail_url:string}
 * @throws ApiError 400 invalid input, 404 not found / not allowed / stale version / no image
 */
function generator_set_thumbnail(PDO $pdo, int $userId, array $body): array
{
    $id = validation_strict_int($body['id'] ?? null, 'id');
    $version = validation_strict_int($body['version_number'] ?? null, 'version_number');
    $index = validation_strict_int($body['scene_index'] ?? null, 'scene_index');
    if ($id < 1 || $version < 1 || $index < 0 || $index > 255) {
        throw new ApiError(400, 'Invalid id, version_number or scene_index');
    }

    $info = media_require_owned_uploadable($pdo, $userId, $id);
    if ($info['version_number'] !== $version) {
        throw new ApiError(404, 'Explainer not found');
    }

    $ownsTx = !$pdo->inTransaction(); // join a caller's transaction, like credit_apply
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $sel = $pdo->prepare(
            'SELECT scenes_json FROM xit_explainer_versions WHERE explainer_id = ? AND version_number = ? FOR UPDATE'
        );
        $sel->execute([$id, $version]);
        $raw = $sel->fetchColumn();
        $sel->closeCursor();

        $scenes = null;
        if (is_string($raw) && $raw !== '') {
            try {
                $scenes = generator_validate_scenes(json_decode($raw, true), SCENES_MODE_STORED);
            } catch (Throwable $e) {
                $scenes = null;
            }
        }
        if ($scenes === null || $index >= count($scenes)) {
            throw new ApiError(404, 'Scene not found');
        }
        $url = $scenes[$index]['image_url'] ?? null;
        if (!is_string($url) || preg_match(SCENE_IMAGE_URL_PATTERN, $url) !== 1) {
            throw new ApiError(404, 'Scene not found');
        }

        $pdo->prepare('UPDATE xit_explainer_versions SET thumbnail_scene_index = ? WHERE explainer_id = ? AND version_number = ?')
            ->execute([$index, $id, $version]);
        if ($ownsTx) {
            $pdo->commit();
        }
        return ['scene_index' => $index, 'thumbnail_url' => $url];
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Derive a URL slug from a title (Requirement 10.11): lowercase ASCII,
 * hyphen separated, at most 100 characters. Falls back to "explainer".
 */
function generator_slugify(string $title): string
{
    // Portable transliteration of common Latin letters; iconv TRANSLIT differs by platform.
    $s = strtr($title, [
        'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ã' => 'A', 'Ä' => 'A', 'Å' => 'A', 'Æ' => 'AE', 'Ç' => 'C',
        'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E', 'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
        'Ñ' => 'N', 'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Õ' => 'O', 'Ö' => 'O', 'Ø' => 'O',
        'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ý' => 'Y', 'ß' => 'ss',
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'å' => 'a', 'æ' => 'ae', 'ç' => 'c',
        'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
        'ñ' => 'n', 'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ø' => 'o',
        'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y',
    ]);
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    if (strlen($s) > GENERATION_SLUG_MAX) {
        $s = rtrim(substr($s, 0, GENERATION_SLUG_MAX), '-');
    }
    return $s === '' ? GENERATION_SLUG_FALLBACK : $s;
}

// ---------------------------------------------------------------------------
// Database-backed parts (task 4.1)
// ---------------------------------------------------------------------------

/** Total time budget for text plus narration (shared hosting often caps PHP at 30 s). */
const GENERATION_TIME_BUDGET_SECONDS = 30;
/** Narration is skipped when less than this many seconds remain. */
const GENERATION_NARRATION_MIN_SECONDS = 5;

const GENERATION_MSG_INSUFFICIENT = 'You need 20 credits to generate an explainer';
const GENERATION_MSG_INVALID = 'Could not generate a valid explainer. You were not charged.';
const GENERATION_MSG_UNAVAILABLE = 'Generation is not available right now. You were not charged.';
const GENERATION_MSG_AI_LIMIT = 'The AI service (Gemini) has reached its usage limit or run out of API credits. Try again later.';
const GENERATION_MSG_AI_OFF = 'AI generation is switched off on this server (no Gemini API key is set).';

/**
 * Specific user-facing reason for a failed Gemini call, so a quota or setup problem is not hidden
 * behind a generic message. $suffix says what happened to credits (for example "You were not charged.").
 */
function generator_ai_failure_message(string $status, string $fallback, string $suffix, ?string $reason = null): string
{
    if ($status === 'skipped') {
        return GENERATION_MSG_AI_OFF . ' ' . $suffix;
    }
    $text = match ($reason ?? ($status === 'rate_limited' ? 'quota' : '')) {
        'quota' => GENERATION_MSG_AI_LIMIT,
        'auth' => 'The server\'s Gemini API key was rejected (it may be invalid, expired or missing access).',
        'model' => 'The Gemini model configured on this server is not available.',
        'region_or_billing' => 'Gemini refused this request for the server\'s account or region (billing or location setup).',
        'timeout' => 'The AI service (Gemini) took too long to answer. Try again.',
        'gemini_down' => 'The AI service (Gemini) is having problems right now. Try again in a few minutes.',
        default => null,
    };
    return $text === null ? $fallback : $text . ' ' . $suffix;
}

/**
 * Return a slug for the title that does not exist in xit_explainers, appending
 * -2, -3, ... on collision.
 */
function generator_unique_slug(PDO $pdo, string $title): string
{
    $base = generator_slugify($title);
    $stmt = $pdo->prepare('SELECT 1 FROM xit_explainers WHERE slug = ? LIMIT 1');
    $candidate = $base;
    $n = 1;
    while (true) {
        $stmt->execute([$candidate]);
        $exists = $stmt->fetchColumn() !== false;
        $stmt->closeCursor();
        if (!$exists) {
            return $candidate;
        }
        $n++;
        $candidate = $base . '-' . $n;
    }
}

/** Current wallet balance (plain read, no lock). */
function generator_balance(PDO $pdo, int $userId): int
{
    $stmt = $pdo->prepare('SELECT balance FROM xit_wallets WHERE user_id = ?');
    $stmt->execute([$userId]);
    $v = $stmt->fetchColumn();
    if ($v === false) {
        throw new ApiError(404, 'Wallet not found');
    }
    return (int) $v;
}

/**
 * Load an explainer owned by $userId in the Draft object shape (latest version).
 *
 * @return array<string,mixed>|null
 */
function generator_load_owned(PDO $pdo, int $userId, int $explainerId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT e.id, e.slug, e.title, e.status, v.version_number, v.lens, v.summary, v.body, v.media_path,
                v.video_script, v.scenes_json, v.narration_path, v.thumbnail_scene_index
         FROM xit_explainers e
         JOIN xit_explainer_versions v
           ON v.explainer_id = e.id
          AND v.version_number = (SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id)
         WHERE e.id = ? AND e.creator_user_id = ?'
    );
    $stmt->execute([$explainerId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($row)) {
        return null;
    }
    $tagStmt = $pdo->prepare('SELECT tag FROM xit_explainer_tags WHERE explainer_id = ? ORDER BY id ASC');
    $tagStmt->execute([$explainerId]);
    $tags = array_map('strval', $tagStmt->fetchAll(PDO::FETCH_COLUMN));

    $scenes = null;
    if (is_string($row['scenes_json']) && $row['scenes_json'] !== '') {
        $decoded = json_decode($row['scenes_json'], true);
        if (is_array($decoded) && array_is_list($decoded) && $decoded !== []) {
            $scenes = $decoded;
        }
    }
    $videoScript = $row['video_script'] === null ? null : (string) $row['video_script'];
    $narrationPath = $row['narration_path'] === null ? null : (string) $row['narration_path'];
    $mediaPath = $row['media_path'] === null ? null : (string) $row['media_path'];

    return [
        'id' => (int) $row['id'],
        'slug' => (string) $row['slug'],
        'title' => (string) $row['title'],
        'lens' => (string) $row['lens'],
        'version' => (int) $row['version_number'],
        'summary' => (string) $row['summary'],
        'body' => (string) $row['body'],
        'tags' => $tags,
        'video_script' => $videoScript,
        'scenes' => $scenes,
        'narration_path' => $narrationPath,
        'media_path' => $mediaPath,
        'has_video' => $mediaPath !== null,
        'has_scenes' => $scenes !== null,
        'has_narration' => $narrationPath !== null,
        'thumbnail_scene_index' => generator_row_thumbnail_index($row),
        'scene_images_enabled' => config_scene_images_enabled() && config_gemini_api_key() !== null,
        'status' => (string) $row['status'],
    ];
}

/** @return array{draft:array<string,mixed>,balance:int,cost:int} */
function generator_result(PDO $pdo, int $userId, array $draft): array
{
    return ['draft' => $draft, 'balance' => generator_balance($pdo, $userId), 'cost' => GENERATION_COST];
}

/** Sample rate from a mime like "audio/L16;codec=pcm;rate=24000"; default 24000. */
function generator_pcm_rate(string $mime): int
{
    if (preg_match('/rate=(\d{4,6})/i', $mime, $m) === 1) {
        $rate = (int) $m[1];
        if ($rate >= 8000 && $rate <= 96000) {
            return $rate;
        }
    }
    return 24000;
}

/**
 * Generate a Draft explainer and charge GENERATION_COST in one transaction.
 * Step order follows the design; the charge happens only after a valid Gemini result.
 *
 * @param array<string,mixed> $body
 * @return array{draft:array<string,mixed>,balance:int,cost:int}
 * @throws ApiError 400, 409, 429, 502, 503
 */
function generator_generate(PDO $pdo, int $userId, array $body, ?callable $textTransport = null, ?callable $ttsTransport = null, ?callable $paragraphFormatter = null): array
{
    $startedAt = microtime(true);

    // 1. Validate.
    [$topic, $lens, $requestId] = generator_validate_input($body);

    // 2. Rate limit.
    if (!rate_limit_take($pdo, 'gen:u:' . $userId, GENERATION_RATE_LIMIT, GENERATION_RATE_WINDOW)) {
        throw new ApiError(429, 'Too many requests. Try again in a minute.');
    }

    // 3. Replay.
    $key = 'generate:' . $requestId;
    $replay = generator_replay($pdo, $userId, $key);
    if ($replay !== null) {
        return $replay;
    }

    // 4. Duplicate title.
    $dup = $pdo->prepare('SELECT slug FROM xit_explainers WHERE status = \'published\' AND LOWER(title) = ? LIMIT 1');
    $dup->execute([mb_strtolower($topic, 'UTF-8')]);
    $dupSlug = $dup->fetchColumn();
    $dup->closeCursor();
    if ($dupSlug !== false) {
        throw new ApiError(409, 'That explainer already exists (' . $dupSlug . ')');
    }

    // 5. Balance pre-check.
    if (generator_balance($pdo, $userId) < GENERATION_COST) {
        throw new ApiError(409, GENERATION_MSG_INSUFFICIENT);
    }

    // 6. Gemini text.
    $gen = gemini_generate_explainer($topic, $lens, $textTransport);
    if (!$gen['ok']) {
        if ($gen['status'] === 'invalid_response') {
            throw new ApiError(502, GENERATION_MSG_INVALID);
        }
        throw new ApiError(503, generator_ai_failure_message((string) $gen['status'], GENERATION_MSG_UNAVAILABLE, 'You were not charged.', $gen['reason'] ?? null));
    }
    try {
        $clean = generator_validate_output($gen['data']);
    } catch (GeneratorOutputError $e) {
        error_log('generator_validate_output failure: ' . $e->getMessage());
        throw new ApiError(502, GENERATION_MSG_INVALID);
    }

    // Paragraph formatting of body and summary. Never throws; no Gemini call.
    require_once __DIR__ . '/paragraph_helper.php';
    $clean = paragraph_helper_apply($clean, $paragraphFormatter);

    // 7. Optional narration. Failure never fails the request.
    $narrationPath = null;
    if (!config_narration_enabled()) {
        app_log('narration', 'skipped', ['reason' => 'disabled']);
    } else {
        $remaining = (int) floor(GENERATION_TIME_BUDGET_SECONDS - (microtime(true) - $startedAt));
        if ($remaining < GENERATION_NARRATION_MIN_SECONDS) {
            app_log('narration', 'skipped', ['reason' => 'time_budget', 'remaining_s' => $remaining]);
        } else {
            try {
                $tts = gemini_synthesize_speech($clean['video_script'], min($remaining, GEMINI_GENERATE_TIMEOUT_SECONDS), $ttsTransport);
                if ($tts['ok'] && is_string($tts['pcm'])) {
                    $pcmRate = generator_pcm_rate((string) $tts['mime']);
                    $wav = media_pcm_to_wav($tts['pcm'], $pcmRate);
                    $narrationPath = media_store_narration($wav);
                    app_log('narration', 'stored', ['path' => $narrationPath, 'wav_len' => strlen($wav)]);
                }
            } catch (Throwable $e) {
                error_log('generator narration failure: ' . get_class($e));
                app_log('narration', 'failed', ['error' => get_class($e), 'message' => $e->getMessage()]);
                $narrationPath = null;
            }
        }
    }

    // 8. Transaction: draft, v1, tags, debit.
    $ownsTx = !$pdo->inTransaction();
    try {
        if ($ownsTx) {
            $pdo->beginTransaction();
        }

        $slug = generator_unique_slug($pdo, $clean['title']);
        $pdo->prepare('INSERT INTO xit_explainers (slug, title, status, creator_user_id) VALUES (?, ?, \'draft\', ?)')
            ->execute([$slug, $clean['title'], $userId]);
        $draftId = (int) $pdo->lastInsertId();

        $pdo->prepare(
            'INSERT INTO xit_explainer_versions
                (explainer_id, version_number, lens, summary, body, video_script, scenes_json, narration_path, media_path)
             VALUES (?, 1, ?, ?, ?, ?, ?, ?, NULL)'
        )->execute([
            $draftId,
            $lens,
            $clean['summary'],
            $clean['body'],
            $clean['video_script'],
            json_encode($clean['scenes'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $narrationPath,
        ]);

        $tagIns = $pdo->prepare('INSERT INTO xit_explainer_tags (explainer_id, tag) VALUES (?, ?)');
        foreach ($clean['tags'] as $tag) {
            $tagIns->execute([$draftId, $tag]);
        }

        try {
            $entry = credit_apply($pdo, $userId, -GENERATION_COST, 'explainer_generation', 'explainer', $draftId, $key);
        } catch (InsufficientCreditsError $e) {
            throw new ApiError(409, GENERATION_MSG_INSUFFICIENT);
        }

        if ($entry->referenceId !== $draftId) {
            // A concurrent request with the same Request_Id already charged: discard ours.
            if ($ownsTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($narrationPath !== null) {
                media_delete($narrationPath);
            }
            $replay = generator_replay($pdo, $userId, $key);
            if ($replay === null) {
                throw new ApiError(503, GENERATION_MSG_UNAVAILABLE);
            }
            return $replay;
        }

        activity_record($pdo, $userId, 'explainer_generated', $draftId, $clean['title'], null, null, null);

        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($narrationPath !== null) {
            media_delete($narrationPath);
        }
        if ($e instanceof ApiError) {
            throw $e;
        }
        error_log('generator_generate transaction failure: ' . get_class($e));
        throw new ApiError(503, GENERATION_MSG_UNAVAILABLE);
    }

    // 9. Return.
    $draft = generator_load_owned($pdo, $userId, $draftId);
    if ($draft === null) {
        throw new ApiError(503, GENERATION_MSG_UNAVAILABLE);
    }
    return generator_result($pdo, $userId, $draft);
}

/**
 * If the ledger already holds this key, return the original Draft without calling Gemini.
 *
 * @return array{draft:array<string,mixed>,balance:int,cost:int}|null
 */
function generator_replay(PDO $pdo, int $userId, string $key): ?array
{
    $entry = credit_find_by_key($pdo, $userId, $key);
    if ($entry === null || $entry->referenceId === null) {
        return null;
    }
    $draft = generator_load_owned($pdo, $userId, $entry->referenceId);
    return $draft === null ? null : generator_result($pdo, $userId, $draft);
}

const NARRATE_MSG_DISABLED = 'Voiceover is turned off right now. Your explainer was not changed.';
const NARRATE_MSG_FAILED = 'Could not create the voiceover. You were not charged.';

/**
 * Synthesize the voiceover once for an own explainer (draft or published) that
 * has scenes and a video script but no narration yet. Charges no credits.
 *
 * @return array<string,mixed> the explainer in Draft object shape
 * @throws ApiError 404 not found or not owned, 409 missing scenes or already narrated,
 *                  429 rate limited, 502 invalid TTS response, 503 narration off or unavailable
 */
function generator_narrate(PDO $pdo, int $userId, int $explainerId, ?callable $ttsTransport = null): array
{
    $draft = $explainerId < 1 ? null : generator_load_owned($pdo, $userId, $explainerId);
    if ($draft === null) {
        throw new ApiError(404, 'Explainer not found');
    }
    if (!config_narration_enabled()) {
        throw new ApiError(503, NARRATE_MSG_DISABLED);
    }
    if ($draft['scenes'] === null || !is_string($draft['video_script']) || $draft['video_script'] === '') {
        throw new ApiError(409, 'This explainer has no video script to narrate');
    }
    if ($draft['narration_path'] !== null) {
        throw new ApiError(409, 'This explainer already has a voiceover');
    }
    if (!rate_limit_take($pdo, 'narrate:u:' . $userId, GENERATION_RATE_LIMIT, GENERATION_RATE_WINDOW)) {
        throw new ApiError(429, 'Too many requests. Try again in a minute.');
    }

    $tts = gemini_synthesize_speech($draft['video_script'], GEMINI_GENERATE_TIMEOUT_SECONDS, $ttsTransport);
    if (!$tts['ok'] || !is_string($tts['pcm'])) {
        $invalid = $tts['status'] === 'invalid_response';
        throw new ApiError($invalid ? 502 : 503, NARRATE_MSG_FAILED);
    }

    $path = null;
    try {
        $pcmRate = generator_pcm_rate((string) $tts['mime']);
        $wav = media_pcm_to_wav($tts['pcm'], $pcmRate);
        $path = media_store_narration($wav);
        // Only fill an empty slot so a concurrent narrate cannot overwrite or leak a file.
        $stmt = $pdo->prepare(
            'UPDATE xit_explainer_versions SET narration_path = ?
             WHERE explainer_id = ? AND version_number = ? AND narration_path IS NULL'
        );
        $stmt->execute([$path, $explainerId, $draft['version']]);
        if ($stmt->rowCount() !== 1) {
            media_delete($path);
            throw new ApiError(409, 'This explainer already has a voiceover');
        }
    } catch (ApiError $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('generator_narrate failure: ' . get_class($e));
        app_log('narration', 'failed', ['error' => get_class($e), 'message' => $e->getMessage()]);
        if ($path !== null) {
            media_delete($path);
        }
        throw new ApiError(503, NARRATE_MSG_FAILED);
    }

    $updated = generator_load_owned($pdo, $userId, $explainerId);
    if ($updated === null) {
        throw new ApiError(404, 'Explainer not found');
    }
    return $updated;
}

/**
 * Publish the member's own Draft. Idempotent for an already published own explainer.
 *
 * @return array<string,mixed> the explainer in Draft object shape
 * @throws ApiError 404 when not found or not owned
 */
function generator_publish(PDO $pdo, int $userId, int $draftId, ?callable $embedTransport = null): array
{
    if ($draftId < 1) {
        throw new ApiError(404, 'Explainer not found');
    }
    $current = generator_load_owned($pdo, $userId, $draftId);
    if ($current === null) {
        throw new ApiError(404, 'Explainer not found');
    }
    if ($current['status'] === 'published') {
        // An already published explainer: publish its Draft_Version if it has one, else change nothing.
        return generator_publish_draft_version($pdo, $userId, $current, $embedTransport);
    }
    if ($current['scenes'] !== null && $current['media_path'] === null) {
        throw new ApiError(409, 'Render and save the video before publishing');
    }

    $ownsTx = !$pdo->inTransaction();
    $transitioned = false;
    try {
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        $stmt = $pdo->prepare('UPDATE xit_explainers SET status = \'published\' WHERE id = ? AND creator_user_id = ? AND status = \'draft\'');
        $stmt->execute([$draftId, $userId]);
        $transitioned = $stmt->rowCount() === 1;
        if ($transitioned) {
            activity_record($pdo, $userId, 'explainer_published', $draftId, (string) $current['title'], null, null, null);
        }
        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('generator_publish transaction failure: ' . get_class($e));
        throw new ApiError(503, 'Could not publish right now. Nothing was changed.');
    }

    if ($transitioned) {
        generator_publish_cleanup(
            $pdo,
            $draftId,
            (int) $current['version'],
            is_string($current['narration_path']) ? $current['narration_path'] : null,
            $embedTransport
        );
    }

    $explainer = generator_load_owned($pdo, $userId, $draftId);
    if ($explainer === null || $explainer['status'] !== 'published') {
        throw new ApiError(404, 'Explainer not found');
    }
    return $explainer;
}

/**
 * @internal After a publish commits: delete the version's narration file (scene images and the
 * media of other versions stay) and refresh the explainer embedding. Never throws.
 */
function generator_publish_cleanup(PDO $pdo, int $explainerId, int $versionNumber, ?string $narrationPath, ?callable $embedTransport = null): void
{
    if ($narrationPath !== null && $narrationPath !== '') {
        try {
            media_delete($narrationPath);
            $pdo->prepare(
                'UPDATE xit_explainer_versions SET narration_path = NULL WHERE explainer_id = ? AND version_number = ?'
            )->execute([$explainerId, $versionNumber]);
        } catch (Throwable $e) {
            error_log('generator_publish narration cleanup failure: ' . get_class($e));
        }
    }
    try {
        embedding_for_explainer($pdo, $explainerId, $embedTransport);
    } catch (Throwable $e) {
        error_log('generator_publish embedding failure: ' . get_class($e));
    }
}

/**
 * @internal Publish the Creator's newest Draft_Version of an already published explainer in one
 * transaction (Requirement 9.5-9.9). Returns the explainer unchanged when no Draft_Version exists,
 * so a repeat changes nothing and records no second event.
 *
 * @param array<string,mixed> $current explainer in Draft object shape
 * @return array<string,mixed>
 * @throws ApiError 409 when the version has scenes but no saved video, 503 on failure
 */
function generator_publish_draft_version(PDO $pdo, int $userId, array $current, ?callable $embedTransport = null): array
{
    require_once __DIR__ . '/collab_service.php'; // lazy: collab_service.php requires this file
    $explainerId = (int) $current['id'];
    $ownsTx = !$pdo->inTransaction();
    $published = false;
    $versionNumber = 0;
    $narrationPath = null;
    try {
        if ($ownsTx) {
            $pdo->beginTransaction();
        }
        $lock = $pdo->prepare(
            'SELECT title FROM xit_explainers WHERE id = ? AND creator_user_id = ? AND status = \'published\' FOR UPDATE'
        );
        $lock->execute([$explainerId, $userId]);
        $title = $lock->fetchColumn();
        $lock->closeCursor();

        $row = false;
        if ($title !== false) {
            $sel = $pdo->prepare(
                'SELECT version_number, media_path, narration_path, scenes_json, collab_request_id, collaborator_user_id
                 FROM xit_explainer_versions
                 WHERE explainer_id = ? AND status = \'draft\'
                 ORDER BY version_number DESC LIMIT 1 FOR UPDATE'
            );
            $sel->execute([$explainerId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);
            $sel->closeCursor();
        }

        if (is_array($row)) {
            $scenes = is_string($row['scenes_json']) && $row['scenes_json'] !== '' ? json_decode($row['scenes_json'], true) : null;
            $hasScenes = is_array($scenes) && $scenes !== [];
            if ($hasScenes && ($row['media_path'] === null || $row['media_path'] === '')) {
                throw new ApiError(409, 'Render and save the video before publishing');
            }
            $versionNumber = (int) $row['version_number'];
            $upd = $pdo->prepare(
                'UPDATE xit_explainer_versions SET status = \'published\'
                 WHERE explainer_id = ? AND version_number = ? AND status = \'draft\''
            );
            $upd->execute([$explainerId, $versionNumber]);
            if ($upd->rowCount() === 1) {
                $published = true;
                $narrationPath = is_string($row['narration_path']) ? $row['narration_path'] : null;
                activity_record($pdo, $userId, 'explainer_published', $explainerId, (string) $title, null, null, null);
                if ($row['collab_request_id'] !== null) {
                    collab_complete($pdo, [
                        'explainer_id' => $explainerId,
                        'version_number' => $versionNumber,
                        'collab_request_id' => (int) $row['collab_request_id'],
                        'title' => (string) $title,
                    ]);
                }
            }
        }
        if ($ownsTx) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof ApiError) {
            throw $e;
        }
        error_log('generator_publish draft version failure: ' . get_class($e));
        throw new ApiError(503, 'Could not publish right now. Nothing was changed.');
    }

    if ($published) {
        generator_publish_cleanup($pdo, $explainerId, $versionNumber, $narrationPath, $embedTransport);
    }
    $explainer = generator_load_owned($pdo, $userId, $explainerId);
    if ($explainer === null) {
        throw new ApiError(404, 'Explainer not found');
    }
    return $explainer;
}

/**
 * One page of the member's My Space list, newest first. 'created' = published explainers they own
 * (Published_Versions only), 'drafts' = their unpublished explainers plus published explainers with a
 * Collab_Draft ('draft_kind' => 'v2_draft' with 'requester_username'), 'collaborated' = published
 * explainers with a Published_Version by them ('collab_version', 'creator_username').
 *
 * @return array{tab:string,items:list<array<string,mixed>>,total:int,limit:int,offset:int}
 * @throws ApiError 400 for an unknown tab
 */
function generator_my_space(PDO $pdo, int $userId, string $tab, int $limit, int $offset, ?int $focusId = null): array
{
    $limit = max(1, $limit);
    $offset = max(0, $offset);
    $page = ['tab' => $tab, 'items' => [], 'total' => 0, 'limit' => $limit, 'offset' => $offset];

    if ($tab !== 'created' && $tab !== 'drafts' && $tab !== 'collaborated') {
        throw new ApiError(400, 'Unknown tab');
    }

    // Per tab: which version row represents the explainer, and which explainers qualify.
    $fromParams = [];
    if ($tab === 'created') {
        // Published explainers the member created, shown with their latest Published_Version.
        $versionPick = "SELECT MAX(v2.version_number) FROM xit_explainer_versions v2
                        WHERE v2.explainer_id = e.id AND v2.status = 'published'";
        $where = "e.creator_user_id = ? AND e.status = 'published'";
        $whereParams = [$userId];
    } elseif ($tab === 'drafts') {
        // Unpublished explainers, plus published explainers whose newest version is a Collab_Draft.
        $versionPick = 'SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id';
        $where = "e.creator_user_id = ? AND (e.status = 'draft'
                  OR (e.status = 'published' AND v.status = 'draft' AND v.collaborator_user_id IS NOT NULL))";
        $whereParams = [$userId];
    } else {
        // Published explainers with a collaborated Published_Version: the member is its collaborator,
        // or the member is the Creator who accepted and published it.
        $versionPick = "SELECT MAX(v2.version_number) FROM xit_explainer_versions v2
                        WHERE v2.explainer_id = e.id AND v2.status = 'published'
                          AND v2.collaborator_user_id IS NOT NULL
                          AND (v2.collaborator_user_id = ? OR e.creator_user_id = ?)";
        $fromParams = [$userId, $userId];
        $where = "e.status = 'published'";
        $whereParams = [];
    }
    $from = "FROM xit_explainers e
             JOIN xit_explainer_versions v
               ON v.explainer_id = e.id AND v.version_number = ($versionPick)
             JOIN xit_users cu ON cu.id = e.creator_user_id
             LEFT JOIN xit_users rq ON rq.id = v.collaborator_user_id";

    $count = $pdo->prepare("SELECT COUNT(*) $from WHERE $where");
    $count->execute(array_merge($fromParams, $whereParams));
    $page['total'] = (int) $count->fetchColumn();
    $count->closeCursor();

    if ($focusId !== null) {
        // Jump to the page holding the focused explainer (same order as the list below).
        $page['focus_found'] = false;
        $f = $pdo->prepare("SELECT e.created_at $from WHERE $where AND e.id = ?");
        $f->execute(array_merge($fromParams, $whereParams, [$focusId]));
        $focusCreated = $f->fetchColumn();
        $f->closeCursor();
        if ($focusCreated !== false) {
            $before = $pdo->prepare(
                "SELECT COUNT(*) $from
                 WHERE $where AND (e.created_at > ? OR (e.created_at = ? AND e.id > ?))"
            );
            $before->execute(array_merge($fromParams, $whereParams, [$focusCreated, $focusCreated, $focusId]));
            $position = (int) $before->fetchColumn();
            $before->closeCursor();
            $offset = intdiv($position, $limit) * $limit;
            $page['offset'] = $offset;
            $page['focus_found'] = true;
        }
    }

    if ($page['total'] === 0) {
        return $page;
    }

    $stmt = $pdo->prepare(
        "SELECT e.id, e.slug, e.title, e.status, e.creator_user_id, e.created_at, v.version_number, v.status AS version_status,
                v.lens, v.summary, v.media_path, v.scenes_json, v.narration_path, v.thumbnail_scene_index,
                v.collaborator_user_id, cu.username AS creator_username, rq.username AS collaborator_username
         $from
         WHERE $where
         ORDER BY e.created_at DESC, e.id DESC
         LIMIT ? OFFSET ?"
    );
    $bind = array_merge($fromParams, $whereParams);
    foreach ($bind as $i => $value) {
        $stmt->bindValue($i + 1, $value, PDO::PARAM_INT);
    }
    $stmt->bindValue(count($bind) + 1, $limit, PDO::PARAM_INT);
    $stmt->bindValue(count($bind) + 2, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if ($rows === []) {
        return $page;
    }

    $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
    $tagStmt = $pdo->prepare(
        'SELECT explainer_id, tag FROM xit_explainer_tags WHERE explainer_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id ASC'
    );
    $tagStmt->execute($ids);
    $tagsById = [];
    foreach ($tagStmt->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $tagsById[(int) $t['explainer_id']][] = (string) $t['tag'];
    }

    require_once __DIR__ . '/reaction_service.php';
    $reactions = reaction_summaries_for($pdo, $ids, $userId);

    foreach ($rows as $r) {
        $scenes = is_string($r['scenes_json']) && $r['scenes_json'] !== '' ? json_decode($r['scenes_json'], true) : null;
        $page['items'][] = [
            'reactions' => $reactions[(int) $r['id']] ?? reaction_empty_summary(),
            'id' => (int) $r['id'],
            'slug' => (string) $r['slug'],
            'title' => (string) $r['title'],
            'lens' => (string) $r['lens'],
            'summary' => (string) $r['summary'],
            'tags' => $tagsById[(int) $r['id']] ?? [],
            'status' => (string) $r['status'],
            'has_video' => $r['media_path'] !== null,
            'has_scenes' => is_array($scenes) && $scenes !== [],
            'thumbnail_url' => generator_thumbnail_url(is_string($r['scenes_json']) ? $r['scenes_json'] : null, generator_row_thumbnail_index($r)),
            'thumbnail_scene_index' => generator_row_thumbnail_index($r),
            'has_narration' => $r['narration_path'] !== null,
            'version' => (int) $r['version_number'],
            'created_at' => (string) $r['created_at'],
        ];
        $item = &$page['items'][array_key_last($page['items'])];
        if ($tab === 'drafts' && $r['status'] === 'published') {
            $item['draft_kind'] = 'v2_draft';
            $item['requester_username'] = (string) $r['collaborator_username'];
        } elseif ($tab === 'drafts') {
            $item['draft_kind'] = 'new';
        } elseif ($tab === 'collaborated') {
            $item['collab_version'] = (int) $r['version_number'];
            $item['creator_username'] = (string) $r['creator_username'];
            $item['collaborator_username'] = (string) $r['collaborator_username'];
            $item['is_creator'] = (int) $r['creator_user_id'] === $userId;
        }
        unset($item);
    }
    return $page;
}

/**
 * Delete the member's own Draft: tags, versions and the explainer row go in one transaction,
 * then the stored media files are removed. Never touches wallets or the ledger.
 *
 * @throws ApiError 404 when the explainer does not exist, is not a draft, or is not owned
 */
function generator_delete_draft(PDO $pdo, int $userId, int $draftId, ?string $webRoot = null): void
{
    if ($draftId < 1) {
        throw new ApiError(404, 'Explainer not found');
    }

    $paths = [];
    $slug = null;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'SELECT id, slug FROM xit_explainers WHERE id = ? AND creator_user_id = ? AND status = \'draft\' FOR UPDATE'
        );
        $stmt->execute([$draftId, $userId]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if ($found !== false) {
            $slug = is_string($found['slug'] ?? null) ? $found['slug'] : null;
        }
        if ($found === false) {
            $pdo->rollBack();
            throw new ApiError(404, 'Explainer not found');
        }

        $stmt = $pdo->prepare(
            'SELECT media_path, narration_path, scenes_json FROM xit_explainer_versions WHERE explainer_id = ?'
        );
        $stmt->execute([$draftId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach (['media_path', 'narration_path'] as $col) {
                if (is_string($row[$col]) && $row[$col] !== '') {
                    $paths[] = $row[$col];
                }
            }
            $scenes = is_string($row['scenes_json'] ?? null) ? json_decode($row['scenes_json'], true) : null;
            if (is_array($scenes)) {
                foreach ($scenes as $scene) {
                    $url = is_array($scene) ? ($scene['image_url'] ?? null) : null;
                    if (
                        is_string($url)
                        && preg_match(SCENE_IMAGE_URL_PATTERN, $url) === 1
                    ) {
                        $paths[] = $url;
                    }
                }
            }
        }

        $pdo->prepare('DELETE FROM xit_explainer_tags WHERE explainer_id = ?')->execute([$draftId]);
        $pdo->prepare('DELETE FROM xit_explainer_versions WHERE explainer_id = ?')->execute([$draftId]);
        $pdo->prepare('DELETE FROM xit_explainers WHERE id = ? AND creator_user_id = ? AND status = \'draft\'')
            ->execute([$draftId, $userId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    foreach ($paths as $path) {
        try {
            media_delete($path, $webRoot);
        } catch (Throwable $e) {
            error_log('generator_delete_draft media cleanup failure: ' . get_class($e));
        }
    }

    if ($slug !== null) {
        try {
            media_remove_scene_folder($slug, $webRoot);
        } catch (Throwable $e) {
            error_log('generator_delete_draft folder cleanup failure: ' . get_class($e));
        }
    }
}
