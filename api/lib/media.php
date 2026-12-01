<?php
declare(strict_types=1);

/**
 * Narration media helpers: PCM -> WAV and storage under uploads/narration/.
 * Files get random, unguessable names. Deletion is confined to the narration directory.
 */

const MEDIA_NARRATION_SUBDIR = 'uploads/narration';

/**
 * The one shared shape of a stored scene image URL:
 * uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>. The lookahead caps the slug at 120 characters.
 */
const MEDIA_SCENE_URL_PATTERN = '#\Auploads/scenes/(?=[^/]{1,120}/)[a-z0-9]+(?:-[a-z0-9]+)*/v[1-9][0-9]{0,2}-scene-[1-9][0-9]?(?:-[0-9a-f]{8})?\.(?:png|jpg|webp)\z#';

/**
 * Wrap raw little-endian 16-bit mono PCM in a 44-byte RIFF/WAVE header.
 *
 * $rateOrMime is a sample rate, or the TTS mimeType (for example
 * 'audio/L16;codec=pcm;rate=24000'); anything else falls back to 24000.
 * Pipeline: unwrap RIFF input, align to 2 bytes, trim a trailing noise burst
 * (the 350 ms tail window), fade out, append 100 ms of silence, add the header.
 */
function media_pcm_to_wav(string $pcm, int|string|null $rateOrMime = 24000): string
{
    $sampleRate = 24000;
    if (is_int($rateOrMime) && $rateOrMime > 0) {
        $sampleRate = $rateOrMime;
    } elseif (is_string($rateOrMime) && preg_match('/rate=(\d+)/i', $rateOrMime, $m) === 1 && (int) $m[1] > 0) {
        $sampleRate = (int) $m[1];
    }

    // 1. Never double-wrap: use the data chunk payload of RIFF/WAVE input.
    if (substr($pcm, 0, 4) === 'RIFF' && substr($pcm, 8, 4) === 'WAVE') {
        $len = strlen($pcm);
        $off = 12;
        $found = null;
        while ($off + 8 <= $len) {
            $id = substr($pcm, $off, 4);
            $size = unpack('V', substr($pcm, $off + 4, 4))[1];
            if ($id === 'data') {
                $found = substr($pcm, $off + 8, min($size, $len - $off - 8));
                break;
            }
            $off += 8 + $size + ($size & 1);
        }
        $pcm = $found ?? (string) substr($pcm, 44);
    }

    // 2. Whole 16-bit samples only.
    if (strlen($pcm) % 2 !== 0) {
        $pcm = substr($pcm, 0, -1);
    }

    if ($pcm !== '') {
        // 3-4. Signed samples.
        $samples = array_values(unpack('v*', $pcm));
        foreach ($samples as $i => $v) {
            if ($v >= 32768) {
                $samples[$i] = $v - 65536;
            }
        }
        $count = count($samples);

        // 5. Tail burst removal.
        $frame = intval($sampleRate * 0.02);
        if ($frame > 0) {
            $window = min($count, intval($sampleRate * 0.40));
            $frames = intdiv($window, $frame);
            $inspect = min($frames, intval(0.35 / 0.02));
            $loudAfter = false;
            $cut = null;
            for ($k = $frames - 1; $k >= $frames - $inspect; $k--) {
                $startIdx = $count - ($frames - $k) * $frame;
                $sum = 0.0;
                for ($j = $startIdx, $e = $startIdx + $frame; $j < $e; $j++) {
                    $sum += $samples[$j] * $samples[$j];
                }
                if (sqrt($sum / $frame) < 350.0) {
                    if ($loudAfter) {
                        $cut = $startIdx;
                    }
                } else {
                    $loudAfter = true;
                }
            }
            if ($cut !== null) {
                $samples = array_slice($samples, 0, $cut);
                $count = count($samples);
            }
        }

        // 6. Linear fade to exactly zero on the last sample.
        $fadeLen = min(intval($sampleRate * 0.05), $count);
        for ($i = 0; $i < $fadeLen; $i++) {
            $idx = $count - $fadeLen + $i;
            $gain = $fadeLen > 1 ? ($fadeLen - 1 - $i) / ($fadeLen - 1) : 0.0;
            $samples[$idx] = max(-32768, min(32767, (int) round($samples[$idx] * $gain)));
        }

        // 7. Repack.
        foreach ($samples as $i => $v) {
            if ($v < 0) {
                $samples[$i] = $v + 65536;
            }
        }
        $pcm = '';
        foreach (array_chunk($samples, 10000) as $chunk) {
            $pcm .= pack('v*', ...$chunk);
        }
    }
    $pcm .= str_repeat("\x00", intval($sampleRate * 0.10) * 2);

    // 8. Header.
    $dataSize = strlen($pcm);
    $header = 'RIFF' . pack('V', 36 + $dataSize) . 'WAVE' . 'fmt ' . pack('V', 16) . pack('v', 1) . pack('v', 1)
        . pack('V', $sampleRate) . pack('V', $sampleRate * 2) . pack('v', 2) . pack('v', 16)
        . 'data' . pack('V', $dataSize);
    return $header . $pcm;
}
/**
 * Site root that holds the uploads folder: <Web_Root> when deployed (api/ and uploads/
 * are siblings), <repo>/public in the dev layout.
 */
function media_web_root(): string
{
    $root = dirname(__DIR__, 2);
    return is_dir($root . '/uploads') ? $root : $root . '/public';
}

/**
 * Store WAV bytes as uploads/narration/<32 hex>.wav and return the relative path.
 *
 * @param string|null $webRoot override for tests
 * @throws RuntimeException when the file cannot be written
 */
function media_store_narration(string $wav, ?string $webRoot = null): string
{
    $root = $webRoot ?? media_web_root();
    $dir = $root . '/' . MEDIA_NARRATION_SUBDIR;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create narration directory');
    }
    $relative = MEDIA_NARRATION_SUBDIR . '/' . bin2hex(random_bytes(16)) . '.wav';
    if (@file_put_contents($root . '/' . $relative, $wav) === false) {
        throw new RuntimeException('Cannot write narration file');
    }
    return $relative;
}

/**
 * Delete a stored media file. Only the exact shapes `uploads/narration/<name>.wav` and
 * `uploads/video/<32 hex>.(mp4|webm)` and MEDIA_SCENE_URL_PATTERN
 * (`uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>`) are honored. Anything else (traversal, absolute
 * paths, backslashes, NUL bytes, trailing newline, the old flat scenes shape) is silently ignored.
 *
 * @param string|null $webRoot override for tests
 */
function media_delete(string $relativePath, ?string $webRoot = null): void
{
    if (
        preg_match('#\Auploads/narration/[A-Za-z0-9_-]+\.wav\z#', $relativePath) !== 1
        && preg_match('#\Auploads/video/[0-9a-f]{32}\.(?:mp4|webm)\z#', $relativePath) !== 1
        && preg_match(MEDIA_SCENE_URL_PATTERN, $relativePath) !== 1
    ) {
        return;
    }
    $root = $webRoot ?? media_web_root();
    $file = $root . '/' . $relativePath;
    if (is_file($file)) {
        @unlink($file);
    }
}

const MEDIA_VIDEO_SUBDIR = 'uploads/video';
const MEDIA_SCENE_SUBDIR = 'uploads/scenes';

/**
 * Identify an image from its leading bytes: 'png', 'jpg', 'webp' or null.
 */
function media_sniff_image(string $head): ?string
{
    if (strlen($head) >= 8 && substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") {
        return 'png';
    }
    if (strlen($head) >= 3 && substr($head, 0, 3) === "\xFF\xD8\xFF") {
        return 'jpg';
    }
    if (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        return 'webp';
    }
    return null;
}

/**
 * Map a declared Content-Type (parameters allowed, case-insensitive) to 'png', 'jpg' or 'webp'.
 */
function media_image_mime_ext(string $declared): ?string
{
    $base = strtolower(trim(explode(';', $declared, 2)[0]));
    return match ($base) {
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/webp' => 'webp',
        default => null,
    };
}

/**
 * Accept an image only when the declared MIME, the sniffed signature and the extension
 * agree and 0 < length <= $maxBytes. Returns the extension.
 *
 * @throws InvalidArgumentException when any check fails
 */
function media_validate_scene_image(string $declaredMime, string $bytes, int $maxBytes): string
{
    $ext = media_image_mime_ext($declaredMime);
    if ($ext === null) {
        throw new InvalidArgumentException('Image type is not allowed');
    }
    $len = strlen($bytes);
    if ($len < 1 || $len > $maxBytes) {
        throw new InvalidArgumentException('Image size is not allowed');
    }
    if (media_sniff_image($bytes) !== $ext) {
        throw new InvalidArgumentException('Image content does not match its type');
    }
    return $ext;
}

/**
 * A scene folder name: lowercase letters and digits in hyphen-separated groups, 1 to 120 characters.
 */
function media_scene_slug_valid(string $slug): bool
{
    $len = strlen($slug);
    return $len >= 1 && $len <= 120 && preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', $slug) === 1;
}

/**
 * Remove the (empty) scene folder uploads/scenes/<slug>. Valid slug only, must be a real directory
 * (not a symlink) directly under uploads/scenes. Non-recursive: a non-empty or missing folder is ignored.
 *
 * @param string|null $webRoot override for tests
 */
function media_remove_scene_folder(string $slug, ?string $webRoot = null): void
{
    if (!media_scene_slug_valid($slug)) {
        return;
    }
    $root = $webRoot ?? media_web_root();
    $dir = $root . '/' . MEDIA_SCENE_SUBDIR . '/' . $slug;
    if (is_dir($dir) && !is_link($dir)) {
        @rmdir($dir);
    }
}

/**
 * Message text for a storage failure: the last PHP warning (if any) with the absolute web root removed.
 */
function media_last_error_detail(string $root): string
{
    $err = error_get_last();
    if ($err === null || !isset($err['message']) || $err['message'] === '') {
        return '';
    }
    $msg = (string) $err['message'];
    foreach ([$root, str_replace('\\', '/', $root), str_replace('/', '\\', $root)] as $r) {
        if ($r !== '') {
            $msg = str_replace(rtrim($r, '/\\') . '/', '', str_replace(rtrim($r, '/\\') . '\\', '', $msg));
        }
    }
    return ' (' . substr($msg, 0, 200) . ')';
}

/**
 * Store image bytes as uploads/scenes/<slug>/v<version>-scene-<n>[-<8 hex>].<ext>.
 * The bytes go to a uniquely named temp file first. The plain name is claimed with link() when the
 * host allows it (link() fails on an existing target), otherwise with rename() after an existence check.
 * When the plain name exists or cannot be claimed, the "-<8 hex>" name is used, so an existing file is never overwritten.
 *
 * @param string|null $webRoot override for tests
 * @return string relative path
 * @throws InvalidArgumentException on a bad extension, slug, version or scene number
 * @throws RuntimeException when the file cannot be written; the message names the failing step
 */
function media_store_scene_image(string $bytes, string $ext, string $slug, int $version, int $sceneNumber, ?string $webRoot = null): string
{
    if (!in_array($ext, ['png', 'jpg', 'webp'], true)) {
        throw new InvalidArgumentException('Unsupported image extension');
    }
    if (!media_scene_slug_valid($slug)) {
        throw new InvalidArgumentException('Invalid scene folder name');
    }
    if ($version < 1 || $version > 999) {
        throw new InvalidArgumentException('Invalid version number');
    }
    if ($sceneNumber < 1 || $sceneNumber > 99) {
        throw new InvalidArgumentException('Invalid scene number');
    }
    $root = $webRoot ?? media_web_root();
    $folder = MEDIA_SCENE_SUBDIR . '/' . $slug;
    $dir = $root . '/' . $folder;
    if (!is_dir($dir)) {
        error_clear_last();
        if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('mkdir failed: ' . $folder . media_last_error_detail($root));
        }
    }
    $base = 'v' . $version . '-scene-' . $sceneNumber;
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(8));
    $tmpExists = false;
    try {
        // No LOCK_EX: the temp name is unique and some shared filesystems reject locks.
        error_clear_last();
        $wrote = @file_put_contents($tmp, $bytes);
        $tmpExists = true;
        if ($wrote !== strlen($bytes)) {
            throw new RuntimeException(
                'temp write failed (wrote ' . ($wrote === false ? 0 : $wrote) . ' of ' . strlen($bytes) . ' bytes)'
                . media_last_error_detail($root)
            );
        }

        $relative = $folder . '/' . $base . '.' . $ext;
        $target = $root . '/' . $relative;
        $placed = false;

        if (!file_exists($target)) {
            // link() fails when the target exists. It may be disabled on shared hosting, where calling it is an Error.
            if (function_exists('link') && is_callable('link')) {
                try {
                    $placed = @link($tmp, $target);
                } catch (Throwable) {
                    $placed = false;
                }
            }
            if (!$placed && !file_exists($target)) {
                // Tiny race accepted: the scene row lock and the 'existing' check handle duplicates.
                $placed = @rename($tmp, $target);
                if ($placed) {
                    $tmpExists = false;
                }
            }
        }

        if (!$placed) {
            $relative = $folder . '/' . $base . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
            $target = $root . '/' . $relative;
            if (file_exists($target)) {
                throw new RuntimeException('suffixed name already exists');
            }
            error_clear_last();
            if (@rename($tmp, $target)) {
                $tmpExists = false;
            } else {
                $renameDetail = media_last_error_detail($root);
                error_clear_last();
                if (!@copy($tmp, $target)) {
                    throw new RuntimeException('rename failed' . $renameDetail . '; copy failed' . media_last_error_detail($root));
                }
            }
        }

        if ($tmpExists) {
            @unlink($tmp);
            $tmpExists = false;
        }
        if (preg_match(MEDIA_SCENE_URL_PATTERN, $relative) !== 1) {
            @unlink($root . '/' . $relative);
            throw new RuntimeException('Stored scene image path is invalid');
        }
        return $relative;
    } catch (Throwable $e) {
        if ($tmpExists) {
            @unlink($tmp);
        }
        throw $e;
    }
}

/**
 * Map a declared Content-Type (parameters allowed, case-insensitive) to 'mp4' or 'webm'.
 * Returns null for any other type.
 */
function media_video_mime_ext(string $declared): ?string
{
    $base = strtolower(trim(explode(';', $declared, 2)[0]));
    return match ($base) {
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        default => null,
    };
}

/**
 * Identify a video container from its leading bytes: 'mp4' when 'ftyp' sits at offset 4,
 * 'webm' for the EBML magic 1A 45 DF A3 at offset 0, otherwise null.
 */
function media_sniff_video(string $head): ?string
{
    if (strlen($head) >= 8 && substr($head, 4, 4) === 'ftyp') {
        return 'mp4';
    }
    if (strlen($head) >= 4 && substr($head, 0, 4) === "\x1A\x45\xDF\xA3") {
        return 'webm';
    }
    return null;
}

/**
 * Validate the declared type and leading bytes of an uploaded video. Returns the extension.
 *
 * @throws ApiError 415 for a disallowed type, 400 for an empty body or a signature mismatch
 */
function media_validate_video_head(string $declaredMime, string $head, int $maxBytes): string
{
    $ext = media_video_mime_ext($declaredMime);
    if ($ext === null) {
        throw new ApiError(415, 'Only MP4 or WebM video is allowed');
    }
    if ($head === '' || $maxBytes < 1) {
        throw new ApiError(400, 'The video file is empty');
    }
    if (media_sniff_video($head) !== $ext) {
        throw new ApiError(400, 'The file is not a valid video of the declared type');
    }
    return $ext;
}

/**
 * Load the explainer's latest version when the user owns it, it carries scenes, and it may
 * still receive a video (draft explainer, collab draft version, or no video yet). Every failure gives the same 404.
 *
 * @return array<string,mixed> explainer_id, version_number, status, media_path
 * @throws ApiError 404
 */
function media_require_owned_uploadable(PDO $pdo, int $userId, int $explainerId): array
{
    $stmt = $pdo->prepare(
        'SELECT e.id AS explainer_id, e.status, v.version_number, v.media_path, v.scenes_json,
                v.status AS version_status
         FROM xit_explainers e
         JOIN xit_explainer_versions v
           ON v.explainer_id = e.id
          AND v.version_number = (SELECT MAX(v2.version_number) FROM xit_explainer_versions v2 WHERE v2.explainer_id = e.id)
         WHERE e.id = ? AND e.creator_user_id = ?'
    );
    $stmt->execute([$explainerId, $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();

    // Editable: an unpublished explainer, a collab v2 draft on a published explainer (its
    // version row is still 'draft', even after its video is saved), or a version without a video.
    $ok = is_array($row)
        && is_string($row['scenes_json']) && trim($row['scenes_json']) !== ''
        && ((string) $row['status'] === 'draft'
            || (string) ($row['version_status'] ?? '') === 'draft'
            || $row['media_path'] === null);
    if (!$ok) {
        throw new ApiError(404, 'Explainer not found');
    }
    return [
        'explainer_id' => (int) $row['explainer_id'],
        'version_number' => (int) $row['version_number'],
        'status' => (string) $row['status'],
        'media_path' => $row['media_path'] === null ? null : (string) $row['media_path'],
    ];
}

/**
 * Stream a video body into uploads/video/ under a random server-generated name.
 * Reads at most $maxBytes + 1 bytes in 64 KB chunks via a temp file, then renames.
 *
 * @param resource    $in
 * @param string|null $webRoot override for tests
 * @return string relative path, e.g. uploads/video/<32 hex>.mp4
 * @throws ApiError 413 over the cap, 400 when empty
 */
function media_store_video_stream($in, string $ext, int $maxBytes, ?string $webRoot = null): string
{
    if ($ext !== 'mp4' && $ext !== 'webm') {
        throw new InvalidArgumentException('Unsupported video extension');
    }
    $root = $webRoot ?? media_web_root();
    $dir = $root . '/' . MEDIA_VIDEO_SUBDIR;
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create video directory');
    }
    $tmp = $dir . '/.tmp-' . bin2hex(random_bytes(8));
    $out = @fopen($tmp, 'wb');
    if ($out === false) {
        throw new RuntimeException('Cannot write video file');
    }
    $final = null;
    try {
        $limit = $maxBytes + 1;
        $total = 0;
        while ($total < $limit && !feof($in)) {
            $chunk = fread($in, min(65536, $limit - $total));
            if ($chunk === false || $chunk === '') {
                if ($chunk === false) {
                    break;
                }
                continue;
            }
            if (fwrite($out, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('Cannot write video file');
            }
            $total += strlen($chunk);
        }
        fclose($out);
        $out = null;
        if ($total > $maxBytes) {
            throw new ApiError(413, 'The video file is too large');
        }
        if ($total === 0) {
            throw new ApiError(400, 'The video file is empty');
        }
        $relative = MEDIA_VIDEO_SUBDIR . '/' . bin2hex(random_bytes(16)) . '.' . $ext;
        $final = $root . '/' . $relative;
        if (!@rename($tmp, $final)) {
            $final = null;
            throw new RuntimeException('Cannot store video file');
        }
        return $relative;
    } catch (Throwable $e) {
        if (is_resource($out)) {
            fclose($out);
        }
        @unlink($tmp);
        throw $e;
    }
}

/**
 * Point the latest version at a stored video, then delete the previous video file.
 * If the update fails, the new file is deleted and the error rethrown.
 *
 * @param string|null $webRoot override for tests
 * @return array<string,mixed> Draft shape (generator_load_owned)
 */
function media_attach_video(PDO $pdo, int $userId, int $explainerId, string $relativePath, ?string $webRoot = null): array
{
    try {
        $info = media_require_owned_uploadable($pdo, $userId, $explainerId);
        $stmt = $pdo->prepare('UPDATE xit_explainer_versions SET media_path = ? WHERE explainer_id = ? AND version_number = ?');
        $stmt->execute([$relativePath, $explainerId, $info['version_number']]);
    } catch (Throwable $e) {
        media_delete($relativePath, $webRoot);
        throw $e;
    }
    $previous = $info['media_path'];
    if ($previous !== null && $previous !== $relativePath) {
        media_delete($previous, $webRoot);
    }
    if (!function_exists('generator_load_owned')) {
        require_once __DIR__ . '/generator_service.php';
    }
    $draft = generator_load_owned($pdo, $userId, $explainerId);
    if ($draft === null) {
        throw new ApiError(404, 'Explainer not found');
    }
    return $draft;
}

/**
 * Find the newest valid stored image for one scene (Recovery). Lists only the validated slug folder
 * (no glob, no user input in a pattern). A file qualifies when its relative path matches
 * MEDIA_SCENE_URL_PATTERN for this version and scene number, it is a regular non-link file, and its
 * leading bytes sniff to the same extension as its name. Newest modification time wins.
 *
 * @param string|null $webRoot override for tests
 * @return string|null relative path (uploads/scenes/<slug>/...) or null when none is valid
 */
function media_find_scene_image(string $slug, int $version, int $sceneNumber, ?string $webRoot = null): ?string
{
    if (!media_scene_slug_valid($slug) || $version < 1 || $version > 999 || $sceneNumber < 1 || $sceneNumber > 99) {
        return null;
    }
    $root = $webRoot ?? media_web_root();
    $folder = MEDIA_SCENE_SUBDIR . '/' . $slug;
    $dir = $root . '/' . $folder;
    if (!is_dir($dir) || is_link($dir)) {
        return null;
    }
    $names = @scandir($dir);
    if (!is_array($names)) {
        return null;
    }
    $own = '/\Av' . $version . '-scene-' . $sceneNumber . '(?:-[0-9a-f]{8})?\.(png|jpg|webp)\z/';
    $best = null;
    $bestTime = -1;
    foreach ($names as $name) {
        if (preg_match($own, $name, $m) !== 1) {
            continue;
        }
        $relative = $folder . '/' . $name;
        $full = $root . '/' . $relative;
        if (preg_match(MEDIA_SCENE_URL_PATTERN, $relative) !== 1 || is_link($full) || !is_file($full)) {
            continue;
        }
        $head = @file_get_contents($full, false, null, 0, 16);
        if (!is_string($head) || media_sniff_image($head) !== $m[1]) {
            continue;
        }
        $mtime = (int) @filemtime($full);
        if ($mtime > $bestTime) {
            $bestTime = $mtime;
            $best = $relative;
        }
    }
    return $best;
}
