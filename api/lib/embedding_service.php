<?php
declare(strict_types=1);

/**
 * Embedding helpers: vector validation and JSON (de)serialisation.
 * Pure functions, no database or network access.
 */

/**
 * Validate an embedding vector: a list of exactly $dims finite numbers.
 *
 * @return list<float>
 * @throws InvalidArgumentException
 */
function embedding_validate_vector(mixed $v, int $dims): array
{
    if (!is_array($v) || !array_is_list($v)) {
        throw new InvalidArgumentException('Embedding must be a list');
    }
    if (count($v) !== $dims) {
        throw new InvalidArgumentException("Embedding must have exactly {$dims} entries");
    }
    $out = [];
    foreach ($v as $x) {
        if (!is_int($x) && !is_float($x)) {
            throw new InvalidArgumentException('Embedding entries must be numbers');
        }
        $f = (float) $x;
        if (!is_finite($f)) {
            throw new InvalidArgumentException('Embedding entries must be finite');
        }
        $out[] = $f;
    }
    return $out;
}

/**
 * Encode a vector as JSON with each float rounded to 6 decimals.
 *
 * @param list<float|int> $vector
 */
function embedding_encode(array $vector): string
{
    $rounded = [];
    foreach ($vector as $x) {
        $rounded[] = round((float) $x, 6);
    }
    return json_encode($rounded, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
}

/**
 * Decode a stored embedding. Returns null when absent or invalid.
 *
 * @return list<float>|null
 */
function embedding_decode(?string $json, int $dims): ?array
{
    if ($json === null || $json === '') {
        return null;
    }
    $data = json_decode($json, true);
    if (!is_array($data)) {
        return null;
    }
    try {
        return embedding_validate_vector($data, $dims);
    } catch (InvalidArgumentException) {
        return null;
    }
}

/**
 * Cosine similarity of two vectors, clamped to [-1, 1].
 * Returns null for empty vectors, length mismatch, or a zero norm.
 *
 * @param array<int,float|int> $a
 * @param array<int,float|int> $b
 */
function embedding_cosine(array $a, array $b): ?float
{
    $n = count($a);
    if ($n === 0 || $n !== count($b)) {
        return null;
    }
    $a = array_values($a);
    $b = array_values($b);
    $dot = 0.0;
    $na = 0.0;
    $nb = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $x = (float) $a[$i];
        $y = (float) $b[$i];
        $dot += $x * $y;
        $na += $x * $x;
        $nb += $y * $y;
    }
    if ($na <= 0.0 || $nb <= 0.0) {
        return null;
    }
    $cos = $dot / (sqrt($na) * sqrt($nb));
    if (!is_finite($cos)) {
        return null;
    }
    return max(-1.0, min(1.0, $cos));
}

/**
 * Rank candidates by cosine similarity to the query vector.
 * Candidates: ['id'=>..., 'title'=>..., 'vector'=>list<float>, ...rest].
 * Drops null or below-threshold scores, sorts by [-score, title, id],
 * slices to $limit, and returns candidate metadata (no vector) plus 'score'.
 *
 * @param list<float|int> $queryVector
 * @param list<array<string,mixed>> $candidates
 * @return list<array<string,mixed>>
 */
function embedding_rank(array $queryVector, array $candidates, float $threshold, int $limit): array
{
    if ($limit <= 0) {
        return [];
    }
    $scored = [];
    foreach ($candidates as $c) {
        $vec = $c['vector'] ?? null;
        if (!is_array($vec)) {
            continue;
        }
        $score = embedding_cosine($queryVector, $vec);
        if ($score === null || $score < $threshold) {
            continue;
        }
        unset($c['vector']);
        $c['score'] = $score;
        $scored[] = $c;
    }
    usort($scored, static function (array $x, array $y): int {
        return [$y['score'], (string) ($x['title'] ?? ''), $x['id'] ?? 0]
            <=> [$x['score'], (string) ($y['title'] ?? ''), $y['id'] ?? 0];
    });
    return array_slice($scored, 0, $limit);
}

/**
 * Build the text that represents an explainer for document embeddings.
 * Truncated to 2000 characters (multibyte safe).
 *
 * @param list<string> $tags
 */
function embedding_document_text(string $title, array $tags, string $summary, string $body): string
{
    $parts = [trim($title)];
    $tagList = [];
    foreach ($tags as $t) {
        if (is_string($t) && trim($t) !== '') {
            $tagList[] = trim($t);
        }
    }
    if ($tagList !== []) {
        $parts[] = 'Tags: ' . implode(', ', $tagList);
    }
    if (trim($summary) !== '') {
        $parts[] = trim($summary);
    }
    if (trim($body) !== '') {
        $parts[] = trim($body);
    }
    $text = implode("\n", $parts);
    if (mb_strlen($text, 'UTF-8') > 2000) {
        $text = mb_substr($text, 0, 2000, 'UTF-8');
    }
    return $text;
}

/**
 * Compute and store the embedding of a published explainer.
 * Returns false on any failure (never throws, never logs the text or key).
 */
function embedding_for_explainer(PDO $pdo, int $explainerId, ?callable $transport = null): bool
{
    try {
        if (!function_exists('gemini_embed_text')) {
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT e.title, v.summary, v.body
               FROM xit_explainers e
               JOIN xit_explainer_versions v ON v.explainer_id = e.id
              WHERE e.id = ? AND e.status = 'published' AND v.status = 'published'
              ORDER BY v.version_number DESC
              LIMIT 1"
        );
        $stmt->execute([$explainerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return false;
        }
        $tagStmt = $pdo->prepare('SELECT tag FROM xit_explainer_tags WHERE explainer_id = ? ORDER BY tag');
        $tagStmt->execute([$explainerId]);
        $tags = array_map('strval', $tagStmt->fetchAll(PDO::FETCH_COLUMN));

        $text = embedding_document_text((string) $row['title'], $tags, (string) $row['summary'], (string) $row['body']);
        $vector = gemini_embed_text($text, 'RETRIEVAL_DOCUMENT', $transport);
        if (!is_array($vector) || ($vector['ok'] ?? false) !== true) {
            return false;
        }
        $vector = embedding_validate_vector($vector['vector'] ?? null, config_embedding_dimensions());

        $upd = $pdo->prepare('UPDATE xit_explainers SET embedding_json = ? WHERE id = ?');
        $upd->execute([embedding_encode($vector), $explainerId]);
        return true;
    } catch (Throwable $e) {
        error_log('embedding_for_explainer failed: ' . get_class($e));
        return false;
    }
}

/**
 * Embed published explainers lacking an embedding (all of them when $force).
 * Processes one at a time in id order. $progress, when given, is called as
 * $progress(int $explainerId, bool $ok) after each attempt.
 *
 * @return array{processed:int,failed:int,skipped:int}
 */
function embedding_backfill(PDO $pdo, bool $force, ?int $limit, ?callable $transport, ?callable $progress): array
{
    $result = ['processed' => 0, 'failed' => 0, 'skipped' => 0];

    $sql = "SELECT id FROM xit_explainers WHERE status = 'published'"
        . ($force ? '' : ' AND embedding_json IS NULL')
        . ' ORDER BY id ASC';
    $ids = array_map('intval', $pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));

    if (!$force) {
        $total = (int) $pdo->query("SELECT COUNT(*) FROM xit_explainers WHERE status = 'published'")->fetchColumn();
        $result['skipped'] = max(0, $total - count($ids));
    }
    if ($limit !== null) {
        $ids = array_slice($ids, 0, max(0, $limit));
    }

    foreach ($ids as $id) {
        $ok = embedding_for_explainer($pdo, $id, $transport);
        $ok ? $result['processed']++ : $result['failed']++;
        if ($progress !== null) {
            try {
                $progress($id, $ok);
            } catch (Throwable $e) {
                error_log('embedding_backfill progress failed: ' . get_class($e));
            }
        }
    }
    return $result;
}
