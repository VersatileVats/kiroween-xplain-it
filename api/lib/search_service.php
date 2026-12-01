<?php
declare(strict_types=1);

/**
 * Search service. Direct (string/tag) SQL matching, the semantic embedding fallback,
 * and the search_run orchestrator live here.
 *
 * Direct item shape:
 *   ['id','slug','title','lens','summary','tags','has_video','thumbnail_url'(?string),'source'('direct'),
 *    'category'(int 1..5),'score'(category/5)]
 */

require_once __DIR__ . '/validation.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/embedding_service.php';
require_once __DIR__ . '/gemini_client.php';
require_once __DIR__ . '/generator_service.php';

const SEARCH_DIRECT_MAX_RESULTS = 20;
const SEARCH_DIRECT_MIN_WORD_LENGTH = 2;

/**
 * Words of the normalized query usable for exact-tag matching. Empty unless
 * the query has more than one word; only words of at least 2 characters are
 * kept, de-duplicated, order preserved.
 *
 * @return array<int,string>
 */
function search_direct_words(string $normalizedQuery): array
{
    $parts = explode(' ', $normalizedQuery);
    if (count($parts) < 2) {
        return [];
    }
    $words = [];
    foreach ($parts as $w) {
        if (mb_strlen($w, 'UTF-8') >= SEARCH_DIRECT_MIN_WORD_LENGTH) {
            $words[$w] = $w;
        }
    }
    return array_values($words);
}

/**
 * Pure scoring helper (no DB). Comparisons are case-insensitive.
 * Returns 5 exact title, 4 title prefix, 3 title substring, 2 exact tag
 * (the whole query, or any >=2-char word of a multi-word query, equals a tag),
 * 1 summary substring or partial tag substring, or null when nothing matches.
 *
 * @param array<int,string> $tags
 */
function search_direct_category(string $title, array $tags, string $summary, string $normalizedQuery): ?int
{
    $q = mb_strtolower($normalizedQuery, 'UTF-8');
    if ($q === '') {
        return null;
    }
    $t = mb_strtolower($title, 'UTF-8');

    if ($t === $q) {
        return 5;
    }
    if (str_starts_with($t, $q)) {
        return 4;
    }
    if (str_contains($t, $q)) {
        return 3;
    }

    $lowerTags = array_map(static fn($x): string => mb_strtolower((string) $x, 'UTF-8'), $tags);
    $words = search_direct_words($q);
    foreach ($lowerTags as $tag) {
        if ($tag === $q || in_array($tag, $words, true)) {
            return 2;
        }
    }

    if (str_contains(mb_strtolower($summary, 'UTF-8'), $q)) {
        return 1;
    }
    foreach ($lowerTags as $tag) {
        if (str_contains($tag, $q)) {
            return 1;
        }
    }
    return null;
}

/**
 * Direct matches over published explainers' latest version and tags.
 * One prepared statement (positional bound parameters); returns at most 20
 * items sorted by (category desc, title asc, id asc).
 *
 * @return array<int,array<string,mixed>>
 */
function search_direct(PDO $pdo, string $normalizedQuery, int $limit = SEARCH_DIRECT_MAX_RESULTS): array
{
    $q = normalize_query($normalizedQuery);
    if ($q === '') {
        return [];
    }

    $like = '%' . like_escape($q) . '%';
    $words = search_direct_words($q);

    $tagMatch = 'EXISTS (SELECT 1 FROM xit_explainer_tags m WHERE m.explainer_id = e.id AND m.tag LIKE ? ESCAPE \'\\\\\')';
    $params = [$like, $like, $like];
    $where = 'e.title LIKE ? ESCAPE \'\\\\\' OR v.summary LIKE ? ESCAPE \'\\\\\' OR ' . $tagMatch;

    if ($words !== []) {
        $placeholders = implode(', ', array_fill(0, count($words), '?'));
        $where .= ' OR EXISTS (SELECT 1 FROM xit_explainer_tags w WHERE w.explainer_id = e.id AND w.tag IN (' . $placeholders . '))';
        foreach ($words as $w) {
            $params[] = $w;
        }
    }

    $sql = 'SELECT e.id, e.slug, e.title, v.lens, v.summary, t.tag,
                   (v.media_path IS NOT NULL AND v.media_path <> \'\') AS has_video,
                   v.scenes_json, v.thumbnail_scene_index
            FROM xit_explainers e
            JOIN xit_explainer_versions v
              ON v.explainer_id = e.id
             AND v.version_number = (
                   SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id AND v2.status = \'published\'
                 )
            LEFT JOIN xit_explainer_tags t ON t.explainer_id = e.id
            WHERE e.status = \'published\' AND (' . $where . ')
            ORDER BY e.id ASC, t.tag ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    /** @var array<int,array<string,mixed>> $byId */
    $byId = [];
    while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
        $id = (int) $row['id'];
        if (!isset($byId[$id])) {
            $byId[$id] = [
                'id' => $id,
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'lens' => (string) $row['lens'],
                'summary' => (string) $row['summary'],
                'tags' => [],
                'has_video' => (bool) $row['has_video'],
                'thumbnail_url' => generator_thumbnail_url(is_string($row['scenes_json']) ? $row['scenes_json'] : null, generator_row_thumbnail_index($row)),
                'source' => 'direct',
            ];
        }
        if ($row['tag'] !== null) {
            $byId[$id]['tags'][] = (string) $row['tag'];
        }
    }

    $items = [];
    foreach ($byId as $item) {
        // SQL collation may match more loosely than PHP (e.g. accents); keep those at the lowest category.
        $item['category'] = search_direct_category($item['title'], $item['tags'], $item['summary'], $q) ?? 1;
        $item['score'] = $item['category'] / 5;
        $items[] = $item;
    }

    usort($items, static function (array $a, array $b): int {
        return [$b['category'], $a['title'], $a['id']]
            <=> [$a['category'], $b['title'], $b['id']];
    });

    return array_slice($items, 0, $limit);
}

/**
 * Generic fixed-window limiter over xit_ai_search_rate_limit: allows $limit hits per
 * $windowSeconds for $subjectKey (e.g. 'gen:u:<id>'). Returns true when allowed.
 */
function rate_limit_take(PDO $pdo, string $subjectKey, int $limit, int $windowSeconds): bool
{
    $key = mb_substr($subjectKey, 0, 80, 'UTF-8');
    $ownsTx = !$pdo->inTransaction();
    if ($ownsTx) {
        $pdo->beginTransaction();
    }
    try {
        $pdo->prepare(
            'INSERT IGNORE INTO xit_ai_search_rate_limit (subject_key, window_start, request_count) VALUES (?, NOW(), 0)'
        )->execute([$key]);

        $sel = $pdo->prepare(
            'SELECT request_count, TIMESTAMPDIFF(SECOND, window_start, NOW()) AS age
             FROM xit_ai_search_rate_limit WHERE subject_key = ? FOR UPDATE'
        );
        $sel->execute([$key]);
        $row = $sel->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new RuntimeException('rate limit row missing');
        }

        $count = (int) $row['request_count'];
        $age = (int) $row['age'];
        $allowed = true;
        if ($age < 0 || $age >= $windowSeconds) {
            $pdo->prepare('UPDATE xit_ai_search_rate_limit SET window_start = NOW(), request_count = 1 WHERE subject_key = ?')
                ->execute([$key]);
        } elseif ($count >= $limit) {
            $allowed = false;
        } else {
            $pdo->prepare('UPDATE xit_ai_search_rate_limit SET request_count = request_count + 1 WHERE subject_key = ?')
                ->execute([$key]);
        }

        if ($ownsTx) {
            $pdo->commit();
        }
        return $allowed;
    } catch (Throwable $e) {
        if ($ownsTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Semantic fallback: embeds only the query text and ranks stored explainer embeddings by cosine
 * similarity in PHP. Never writes the ledger; every failure yields an empty result with a status.
 *
 * @return array{items:array<int,array<string,mixed>>,status:string}
 */
function search_semantic(PDO $pdo, string $query, ?string $rateLimitKey = null, ?callable $transport = null): array
{
    $empty = static fn(string $status): array => ['items' => [], 'status' => $status];

    try {
        $exists = $pdo->query(
            "SELECT 1 FROM xit_explainers WHERE status = 'published' AND embedding_json IS NOT NULL LIMIT 1"
        )->fetchColumn();
        if ($exists === false) {
            return $empty('skipped');
        }

        if (!rate_limit_take($pdo, 'emb:' . ($rateLimitKey ?? 'anon'), 10, 60)) {
            return $empty('rate_limited');
        }

        $embed = gemini_embed_text($query, 'RETRIEVAL_QUERY', $transport);
        if (empty($embed['ok'])) {
            $status = (string) ($embed['status'] ?? 'unavailable');
            return $empty(in_array($status, ['unavailable', 'invalid_response', 'rate_limited'], true) ? $status : 'unavailable');
        }

        $dims = config_embedding_dimensions();
        try {
            $queryVector = embedding_validate_vector($embed['vector'] ?? null, $dims);
        } catch (InvalidArgumentException) {
            return $empty('invalid_response');
        }

        $stmt = $pdo->query(
            "SELECT e.id, e.slug, e.title, e.embedding_json, v.lens, v.summary,
                    (v.media_path IS NOT NULL AND v.media_path <> '') AS has_video,
                    v.scenes_json, v.thumbnail_scene_index
             FROM xit_explainers e
             JOIN xit_explainer_versions v
               ON v.explainer_id = e.id
              AND v.version_number = (
                    SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id AND v2.status = 'published'
                  )
             WHERE e.status = 'published' AND e.embedding_json IS NOT NULL
             ORDER BY e.id DESC
             LIMIT 500"
        );
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $tagsById = [];
        if ($rows !== []) {
            $ids = array_map(static fn(array $r): int => (int) $r['id'], $rows);
            $ph = implode(', ', array_fill(0, count($ids), '?'));
            $tagStmt = $pdo->prepare(
                "SELECT explainer_id, tag FROM xit_explainer_tags WHERE explainer_id IN ($ph) ORDER BY tag ASC"
            );
            $tagStmt->execute($ids);
            while (($t = $tagStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                $tagsById[(int) $t['explainer_id']][] = (string) $t['tag'];
            }
        }

        $candidates = [];
        foreach ($rows as $r) {
            $vector = embedding_decode($r['embedding_json'] === null ? null : (string) $r['embedding_json'], $dims);
            if ($vector === null) {
                continue;
            }
            $id = (int) $r['id'];
            $candidates[] = [
                'id' => $id,
                'slug' => (string) $r['slug'],
                'title' => (string) $r['title'],
                'lens' => (string) $r['lens'],
                'summary' => (string) $r['summary'],
                'tags' => $tagsById[$id] ?? [],
                'has_video' => (bool) $r['has_video'],
                'thumbnail_url' => generator_thumbnail_url(is_string($r['scenes_json']) ? $r['scenes_json'] : null, generator_row_thumbnail_index($r)),
                'source' => 'semantic',
                'vector' => $vector,
            ];
        }

        $items = embedding_rank($queryVector, $candidates, config_search_similarity_threshold(), SEARCH_DIRECT_MAX_RESULTS);
        return ['items' => $items, 'status' => 'ok'];
    } catch (Throwable) {
        return $empty('unavailable');
    }
}

/**
 * Orchestrates the search: SQL direct search first (no Gemini call). Only when it returns
 * zero rows does it fall back to search_semantic (embeddings); ai_status reports that step.
 *
 * When $lens is given (validated with validate_lens, invalid throws ApiError 400),
 * results are filtered by latest-version lens before the 20-item cap.
 * has_existing_match and total_matches always describe the unfiltered list.
 *
 * @return array{query:string,results:array<int,array<string,mixed>>,ai_status:string,has_existing_match:bool,total_matches:int}
 */
function search_run(PDO $pdo, string $rawQuery, ?string $rateLimitKey = null, ?callable $transport = null, ?string $lens = null, ?int $viewerId = null): array
{
    if ($lens !== null) {
        $lens = validate_lens($lens);
    }

    $query = normalize_query($rawQuery);
    $matches = search_direct($pdo, $query, PHP_INT_MAX);
    $aiStatus = 'skipped';
    if ($matches === [] && $query !== '') {
        $semantic = search_semantic($pdo, $query, $rateLimitKey, $transport);
        $matches = $semantic['items'];
        $aiStatus = $semantic['status'];
    }
    $total = count($matches);

    if ($lens !== null) {
        $matches = array_values(array_filter(
            $matches,
            static fn(array $item): bool => $item['lens'] === $lens
        ));
    }
    $results = array_slice($matches, 0, SEARCH_DIRECT_MAX_RESULTS);

    require_once __DIR__ . '/reaction_service.php';
    $reactions = reaction_summaries_for($pdo, array_map(static fn(array $item): int => (int) $item['id'], $results), $viewerId);
    foreach ($results as $i => $item) {
        $results[$i]['reactions'] = $reactions[(int) $item['id']] ?? reaction_empty_summary();
    }

    return [
        'query' => $query,
        'results' => $results,
        'ai_status' => $aiStatus,
        'has_existing_match' => $total > 0,
        'total_matches' => $total,
    ];
}
