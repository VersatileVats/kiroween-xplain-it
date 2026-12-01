<?php
declare(strict_types=1);

/**
 * Puzzle service: pure helpers for Puzzled Pixels (Seed-driven Tear_Map generation and JSON).
 * No database access and no I/O in this section.
 *
 * A Tear_Map describes how an image of width x height pixels is torn into gridCols x gridRows
 * regions (row-major, index 0 is top-left). Every interior grid edge is built exactly once as a
 * jagged polyline and shared by its two neighbouring regions (one uses it forward, the other
 * reversed), so the regions tile the image with no gap and no overlap. Outer border edges stay
 * straight. The same Seed and dimensions always produce the same Tear_Map.
 *
 * Tear_Map shape:
 *  - regions: list of { index: int, points: list<[x, y]> } (closed ring, first point not repeated)
 *  - edges:   list of { points: list<[x, y]> } (interior edges; vertical edges top to bottom
 *             first, row-major, then horizontal edges left to right, row-major)
 * All coordinates are floats in the image's pixel space.
 */

require_once __DIR__ . '/generator_service.php';
require_once __DIR__ . '/media.php';

/** Segments each interior edge is split into. */
const PUZZLE_EDGE_SEGMENTS = 6;
/** Maximum perpendicular displacement as a fraction of the shorter adjacent cell side. */
const PUZZLE_MAX_DISPLACEMENT = 0.12;

/**
 * Deterministic xorshift32 generator. Returns a closure producing floats in [0, 1).
 * Uses neither mt_rand nor random_bytes, so a Seed reproduces the same sequence everywhere.
 */
function puzzle_rng(int $seed): callable
{
    $mask = 0xFFFFFFFF;
    $state = ($seed & $mask) ^ 0x9E3779B9;
    if ($state === 0) {
        $state = 0x6D2B79F5;
    }
    $next = static function () use (&$state, $mask): int {
        $state ^= ($state << 13) & $mask;
        $state ^= $state >> 17;
        $state ^= ($state << 5) & $mask;
        $state &= $mask;
        return $state;
    };
    // Warm up so that nearby Seeds diverge quickly.
    for ($i = 0; $i < 8; $i++) {
        $next();
    }
    return static function () use ($next): float {
        return $next() / 4294967296.0;
    };
}

/**
 * Build the Tear_Map for a gridCols x gridRows grid over width x height pixels.
 *
 * @return array{regions: list<array{index: int, points: list<array{0: float, 1: float}>}>,
 *               edges: list<array{points: list<array{0: float, 1: float}>}>}
 */
function puzzle_tear_map(int $seed, int $gridCols, int $gridRows, int $width, int $height): array
{
    if ($gridCols < 1 || $gridRows < 1 || $width < 1 || $height < 1) {
        throw new InvalidArgumentException('Grid and image dimensions must be positive.');
    }

    $rng = puzzle_rng($seed);
    $xs = [];
    for ($c = 0; $c <= $gridCols; $c++) {
        $xs[$c] = (float) (($width * $c) / $gridCols);
    }
    $ys = [];
    for ($r = 0; $r <= $gridRows; $r++) {
        $ys[$r] = (float) (($height * $r) / $gridRows);
    }
    $maxOffset = PUZZLE_MAX_DISPLACEMENT * min($width / $gridCols, $height / $gridRows);

    $edges = [];
    $vertical = [];   // [r][c]: line x = xs[c], from ys[r] to ys[r + 1], c in 1..cols-1
    $horizontal = []; // [r][c]: line y = ys[r], from xs[c] to xs[c + 1], r in 1..rows-1

    for ($r = 0; $r < $gridRows; $r++) {
        for ($c = 1; $c < $gridCols; $c++) {
            $pts = [];
            for ($k = 0; $k <= PUZZLE_EDGE_SEGMENTS; $k++) {
                $offset = ($k === 0 || $k === PUZZLE_EDGE_SEGMENTS) ? 0.0 : ($rng() * 2.0 - 1.0) * $maxOffset;
                $y = $ys[$r] + ($ys[$r + 1] - $ys[$r]) * $k / PUZZLE_EDGE_SEGMENTS;
                $pts[] = [$xs[$c] + $offset, (float) $y];
            }
            $vertical[$r][$c] = count($edges);
            $edges[] = ['points' => $pts];
        }
    }
    for ($r = 1; $r < $gridRows; $r++) {
        for ($c = 0; $c < $gridCols; $c++) {
            $pts = [];
            for ($k = 0; $k <= PUZZLE_EDGE_SEGMENTS; $k++) {
                $offset = ($k === 0 || $k === PUZZLE_EDGE_SEGMENTS) ? 0.0 : ($rng() * 2.0 - 1.0) * $maxOffset;
                $x = $xs[$c] + ($xs[$c + 1] - $xs[$c]) * $k / PUZZLE_EDGE_SEGMENTS;
                $pts[] = [(float) $x, $ys[$r] + $offset];
            }
            $horizontal[$r][$c] = count($edges);
            $edges[] = ['points' => $pts];
        }
    }

    $regions = [];
    for ($r = 0; $r < $gridRows; $r++) {
        for ($c = 0; $c < $gridCols; $c++) {
            // Each side lists its points in walking order; the last point is dropped because
            // it is the first point of the next side.
            $top = $r === 0
                ? [[$xs[$c], $ys[0]], [$xs[$c + 1], $ys[0]]]
                : $edges[$horizontal[$r][$c]]['points'];
            $right = $c === $gridCols - 1
                ? [[$xs[$gridCols], $ys[$r]], [$xs[$gridCols], $ys[$r + 1]]]
                : $edges[$vertical[$r][$c + 1]]['points'];
            $bottom = $r === $gridRows - 1
                ? [[$xs[$c + 1], $ys[$gridRows]], [$xs[$c], $ys[$gridRows]]]
                : array_reverse($edges[$horizontal[$r + 1][$c]]['points']);
            $left = $c === 0
                ? [[$xs[0], $ys[$r + 1]], [$xs[0], $ys[$r]]]
                : array_reverse($edges[$vertical[$r][$c]]['points']);

            $ring = [];
            foreach ([$top, $right, $bottom, $left] as $side) {
                array_pop($side);
                foreach ($side as $p) {
                    $ring[] = [(float) $p[0], (float) $p[1]];
                }
            }
            $regions[] = ['index' => $r * $gridCols + $c, 'points' => $ring];
        }
    }

    return ['regions' => $regions, 'edges' => $edges];
}

/** Encode a Tear_Map as JSON. */
function puzzle_tear_map_to_json(array $tearMap): string
{
    return json_encode($tearMap, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
}

/**
 * Decode a Tear_Map from JSON. Returns null when the text is not valid JSON or does not have
 * the Tear_Map shape (regions with index and points, edges with points, numeric [x, y] pairs).
 */
function puzzle_tear_map_from_json(string $json): ?array
{
    try {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return null;
    }
    if (!is_array($data) || !isset($data['regions'], $data['edges'])
        || !is_array($data['regions']) || !is_array($data['edges'])
        || !array_is_list($data['regions']) || !array_is_list($data['edges'])) {
        return null;
    }

    $readPoints = static function (mixed $points): ?array {
        if (!is_array($points) || !array_is_list($points) || $points === []) {
            return null;
        }
        $out = [];
        foreach ($points as $p) {
            if (!is_array($p) || count($p) !== 2 || !array_is_list($p)
                || !(is_int($p[0]) || is_float($p[0])) || !(is_int($p[1]) || is_float($p[1]))) {
                return null;
            }
            $out[] = [(float) $p[0], (float) $p[1]];
        }
        return $out;
    };

    $regions = [];
    foreach ($data['regions'] as $region) {
        if (!is_array($region) || !isset($region['index']) || !is_int($region['index'])) {
            return null;
        }
        $points = $readPoints($region['points'] ?? null);
        if ($points === null) {
            return null;
        }
        $regions[] = ['index' => $region['index'], 'points' => $points];
    }
    $edges = [];
    foreach ($data['edges'] as $edge) {
        if (!is_array($edge)) {
            return null;
        }
        $points = $readPoints($edge['points'] ?? null);
        if ($points === null) {
            return null;
        }
        $edges[] = ['points' => $points];
    }

    return ['regions' => $regions, 'edges' => $edges];
}

/** Rotation_Step size in degrees. */
const PUZZLE_ROTATION_STEP = 90;
/** Number of Pieces that must be snapped for a Win_State. */
const PUZZLE_PIECE_COUNT = 12;
/** Snap_Tolerance as a fraction of the Board width. */
const PUZZLE_SNAP_TOLERANCE_RATIO = 0.08;

/**
 * Rotate by $steps clockwise quarter turns (negative steps turn counter-clockwise).
 * The result is always in 0..359.
 */
function puzzle_rotate(int $degrees, int $steps): int
{
    $result = ($degrees + $steps * PUZZLE_ROTATION_STEP) % 360;
    return $result < 0 ? $result + 360 : $result;
}

/**
 * A Piece snaps only into its own Region, within the tolerance, with rotation 0.
 */
function puzzle_snap_decision(int $pieceIndex, int $regionIndex, float $distance, int $rotation, float $tolerance): bool
{
    return $pieceIndex === $regionIndex && $distance <= $tolerance && $rotation === 0;
}

/** Snap_Tolerance: 8 percent of the Board width. */
function puzzle_snap_tolerance(float $boardWidth): float
{
    return $boardWidth * PUZZLE_SNAP_TOLERANCE_RATIO;
}

/** Win_State: true only when all 12 Pieces are placed. */
function puzzle_is_win(int $placedCount): bool
{
    return $placedCount === PUZZLE_PIECE_COUNT;
}

/** Salt XORed into the Seed so start rotations use a stream independent of the Tear_Map. */
const PUZZLE_ROTATION_SEED_SALT = 0x5BD1E995;

/** Allowed starting rotations in degrees (0 would be already upright). */
const PUZZLE_START_ROTATION_CHOICES = [90, 180, 270];

/**
 * Deterministic start rotation for each of the 12 Pieces.
 *
 * @return list<int> 12 values, each 90|180|270
 */
function puzzle_start_rotations(int $seed): array
{
    $rng = puzzle_rng(($seed ^ PUZZLE_ROTATION_SEED_SALT) & 0xFFFFFFFF);
    $count = count(PUZZLE_START_ROTATION_CHOICES);
    $rotations = [];
    for ($i = 0; $i < PUZZLE_PIECE_COUNT; $i++) {
        $rotations[] = PUZZLE_START_ROTATION_CHOICES[(int) floor($rng() * $count)];
    }
    return $rotations;
}

/**
 * Minimum quarter turns needed to upright every Piece: 0 -> 0, 90|270 -> 1, 180 -> 2.
 *
 * @param list<int> $startRotations
 * @throws InvalidArgumentException for any value outside 0, 90, 180, 270
 */
function puzzle_minimum_turns(array $startRotations): int
{
    $total = 0;
    foreach ($startRotations as $rotation) {
        if ($rotation === 0) {
            continue;
        }
        if ($rotation === 90 || $rotation === 270) {
            $total += 1;
        } elseif ($rotation === 180) {
            $total += 2;
        } else {
            throw new InvalidArgumentException('Invalid start rotation.');
        }
    }
    return $total;
}

/**
 * Pure: build the Puzzle_Pool from version rows (scenes_json, thumbnail_scene_index).
 * Keeps only URLs matching SCENE_IMAGE_URL_PATTERN, drops every row's Thumbnail_Image URL
 * (from any row), and de-duplicates.
 *
 * @param list<array<string,mixed>> $rows
 * @return list<string>
 */
function puzzle_pool_from_rows(array $rows): array
{
    $candidates = [];
    $thumbnails = [];
    foreach ($rows as $row) {
        $json = $row['scenes_json'] ?? null;
        if (!is_string($json) || $json === '') {
            continue;
        }
        $scenes = json_decode($json, true);
        if (!is_array($scenes)) {
            continue;
        }
        $thumb = generator_thumbnail_url($json, generator_row_thumbnail_index($row));
        if ($thumb !== null) {
            $thumbnails[$thumb] = true;
        }
        foreach ($scenes as $scene) {
            $url = is_array($scene) ? ($scene['image_url'] ?? null) : null;
            if (is_string($url) && preg_match(SCENE_IMAGE_URL_PATTERN, $url) === 1) {
                $candidates[$url] = true;
            }
        }
    }
    $pool = [];
    foreach (array_keys($candidates) as $url) {
        $url = (string) $url;
        if (!isset($thumbnails[$url])) {
            $pool[] = $url;
        }
    }
    return $pool;
}

/**
 * Puzzle_Pool: distinct non-thumbnail Scene_Image URLs from the latest published version of
 * every published explainer.
 *
 * @return list<string>
 */
function puzzle_pool(PDO $pdo): array
{
    $stmt = $pdo->prepare(
        'SELECT v.scenes_json, v.thumbnail_scene_index
         FROM xit_explainers e
         JOIN xit_explainer_versions v
           ON v.explainer_id = e.id
          AND v.version_number = (
                SELECT MAX(v2.version_number) FROM xit_explainer_versions v2
                WHERE v2.explainer_id = e.id AND v2.status = ?
              )
         WHERE e.status = ? AND v.status = ?'
    );
    $stmt->execute(['published', 'published', 'published']);
    return puzzle_pool_from_rows($stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Resolve a pool URL to its file path and pixel size. Returns null when the file is missing
 * or unreadable as an image.
 *
 * @return array{path:string,width:int,height:int}|null
 */
function puzzle_resolve_image(string $imageUrl, ?string $webRoot = null): ?array
{
    if (preg_match(SCENE_IMAGE_URL_PATTERN, $imageUrl) !== 1) {
        return null;
    }
    $path = ($webRoot ?? media_web_root()) . '/' . $imageUrl;
    if (!is_file($path)) {
        return null;
    }
    $size = @getimagesize($path);
    if ($size === false || ($size[0] ?? 0) < 1 || ($size[1] ?? 0) < 1) {
        return null;
    }
    return ['path' => $path, 'width' => (int) $size[0], 'height' => (int) $size[1]];
}

/**
 * Pick a Round: choose a pool image at random (skipping $exclude when an alternative exists),
 * drop unreadable candidates and retry, then build a fresh Seed and Tear_Map.
 *
 * $resolver is called as fn(string $url, ?string $webRoot): ?array and must return
 * ['width' => int, 'height' => int] (extra keys are ignored) or null when unreadable.
 * $poolOverride replaces the database pool (used by tests).
 *
 * Returns ['available' => false] when no readable candidate remains. Otherwise returns exactly
 * available, image_url, seed, grid_cols, grid_rows, width, height and tear_map.
 */
function puzzle_pick_round(
    PDO $pdo,
    ?string $exclude,
    ?string $webRoot = null,
    ?callable $resolver = null,
    ?array $poolOverride = null
): array {
    $pool = $poolOverride !== null ? $poolOverride : puzzle_pool($pdo);
    $candidates = [];
    foreach ($pool as $url) {
        if (is_string($url) && !in_array($url, $candidates, true)) {
            $candidates[] = $url;
        }
    }

    if ($exclude !== null && count($candidates) >= 2) {
        $candidates = array_values(array_filter(
            $candidates,
            static fn (string $url): bool => $url !== $exclude
        ));
    }

    $resolver ??= 'puzzle_resolve_image';
    while ($candidates !== []) {
        $pick = random_int(0, count($candidates) - 1);
        $url = $candidates[$pick];
        $image = $resolver($url, $webRoot);
        $width = is_array($image) ? (int) ($image['width'] ?? 0) : 0;
        $height = is_array($image) ? (int) ($image['height'] ?? 0) : 0;
        if ($width < 1 || $height < 1) {
            array_splice($candidates, $pick, 1);
            continue;
        }

        $seed = random_int(0, 0x7FFFFFFF);
        return [
            'available' => true,
            'image_url' => $url,
            'seed' => $seed,
            'grid_cols' => 4,
            'grid_rows' => 3,
            'width' => $width,
            'height' => $height,
            'tear_map' => puzzle_tear_map($seed, 4, 3, $width, $height),
        ];
    }

    return ['available' => false];
}
