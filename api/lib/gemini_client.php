<?php
declare(strict_types=1);

/**
 * Gemini client: explainer generation, narration and embeddings.
 * Scene illustrations (spec 02c) go through gemini_generate_image(), one image per call.
 * No video generation calls are made here.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/app_log.php';

const GEMINI_TIMEOUT_SECONDS = 8;
const GEMINI_MAX_RESPONSE_BYTES = 65536;
const GEMINI_ENDPOINT_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';

/**
 * Default cURL transport. One attempt, no retry, response body capped.
 * The API key is sent only via the x-goog-api-key header, never in the URL.
 *
 * @param string[] $headers
 * @return array{status:int, body:?string, error:?string}
 *         error: null | 'transport' | 'timeout' | 'too_large'
 */
function gemini_http_post(string $url, array $headers, string $body, int $timeoutSeconds, int $maxBytes): array
{
    if (!function_exists('curl_init')) {
        return ['status' => 0, 'body' => null, 'error' => 'transport'];
    }
    $received = '';
    $tooLarge = false;
    $ch = curl_init($url);
    if ($ch === false) {
        return ['status' => 0, 'body' => null, 'error' => 'transport'];
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeoutSeconds,
        CURLOPT_CONNECTTIMEOUT => $timeoutSeconds,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$received, &$tooLarge, $maxBytes): int {
            if (strlen($received) + strlen($chunk) > $maxBytes) {
                $tooLarge = true;
                return 0; // abort transfer
            }
            $received .= $chunk;
            return strlen($chunk);
        },
    ]);
    curl_exec($ch);
    $errno = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($tooLarge) {
        return ['status' => $status, 'body' => null, 'error' => 'too_large'];
    }
    if ($errno !== 0) {
        $timeout = defined('CURLE_OPERATION_TIMEDOUT') && $errno === CURLE_OPERATION_TIMEDOUT;
        return ['status' => $status, 'body' => null, 'error' => $timeout ? 'timeout' : 'transport'];
    }
    return ['status' => $status, 'body' => $received, 'error' => null];
}

// ---------------------------------------------------------------------------
// Explainer generation and narration (spec 02).
// ---------------------------------------------------------------------------

require_once __DIR__ . '/gemini_explainer_schema.php';
require_once __DIR__ . '/gemini_explainer_prompt.php';

const GEMINI_GENERATE_TIMEOUT_SECONDS = 25;
const GEMINI_GENERATE_MAX_RESPONSE_BYTES = 65536;
const GEMINI_TTS_MAX_RESPONSE_BYTES = 8388608;
const GEMINI_TTS_VOICE = 'Kore';

/** Log a failure category and the topic truncated to 100 characters. Never the key. */
function gemini_log_generation_failure(string $operation, string $category, string $topic): void
{
    $t = mb_substr($topic, 0, 100);
    error_log($operation . ' failure: category=' . $category . ' topic=' . json_encode($t, JSON_UNESCAPED_UNICODE));
}

/**
 * Short, safe cause of a failed Gemini call, read from the HTTP status and Gemini's error JSON:
 * quota, auth, model, region_or_billing, timeout, gemini_down or unknown. The raw Gemini message
 * goes only to the server log (it never contains the API key).
 */
function gemini_error_reason(string $operation, int $httpStatus, ?string $body, ?string $transportError): string
{
    if ($transportError === 'timeout') {
        return 'timeout';
    }
    $gStatus = '';
    $gMessage = '';
    if (is_string($body) && $body !== '') {
        $j = json_decode($body, true);
        if (is_array($j) && isset($j['error']) && is_array($j['error'])) {
            $gStatus = (string) ($j['error']['status'] ?? '');
            $gMessage = (string) ($j['error']['message'] ?? '');
        }
    }
    if (function_exists('app_log') && $httpStatus !== 0) {
        app_log('gemini', 'call_failed', [
            'op' => $operation,
            'http' => $httpStatus,
            'gemini_status' => $gStatus,
            'message' => mb_substr(preg_replace('/\s+/', ' ', $gMessage) ?? '', 0, 300),
        ]);
    }
    $msg = strtolower($gMessage);
    if ($httpStatus === 429 || $gStatus === 'RESOURCE_EXHAUSTED'
        || preg_match('/quota|billing|credit|prepa(y|id)|exhausted/', $msg) === 1) {
        return 'quota';
    }
    if ($httpStatus === 401 || $httpStatus === 403 || $gStatus === 'PERMISSION_DENIED' || $gStatus === 'UNAUTHENTICATED'
        || str_contains($msg, 'api key')) {
        return 'auth';
    }
    if ($httpStatus === 404 || $gStatus === 'NOT_FOUND') {
        return 'model';
    }
    if ($gStatus === 'FAILED_PRECONDITION' || str_contains($msg, 'location')) {
        return 'region_or_billing';
    }
    if ($httpStatus >= 500) {
        return 'gemini_down';
    }
    return 'unknown';
}

/**
 * Shared single-attempt POST and status mapping for generateContent calls.
 *
 * @return array{status:string, decoded:?array, reason?:string}
 */
function gemini_post_generate(
    string $operation,
    string $model,
    string $apiKey,
    array $payloadArray,
    int $timeoutSeconds,
    int $maxBytes,
    string $topic,
    ?callable $transport,
    ?array &$diag = null
): array {
    $diag = ['http_status' => 0, 'body' => null, 'ms' => 0];
    $started = microtime(true);
    try {
        $payload = json_encode($payloadArray, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        gemini_log_generation_failure($operation, 'request_build', $topic);
        return ['status' => 'unavailable', 'decoded' => null];
    }

    $url = GEMINI_ENDPOINT_BASE . rawurlencode($model) . ':generateContent';
    $headers = [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $apiKey,
    ];
    $send = $transport ?? 'gemini_http_post';

    try {
        $resp = $send($url, $headers, $payload, $timeoutSeconds, $maxBytes);
    } catch (Throwable $e) {
        gemini_log_generation_failure($operation, 'transport_exception', $topic);
        return ['status' => 'unavailable', 'decoded' => null];
    }

    $error = is_array($resp) ? ($resp['error'] ?? null) : 'transport';
    $httpStatus = is_array($resp) ? (int) ($resp['status'] ?? 0) : 0;
    $body = is_array($resp) ? ($resp['body'] ?? null) : null;
    $diag = [
        'http_status' => $httpStatus,
        'body' => is_string($body) ? $body : null,
        'ms' => (int) round((microtime(true) - $started) * 1000),
    ];

    if ($error === 'too_large') {
        gemini_log_generation_failure($operation, 'response_too_large', $topic);
        return ['status' => 'invalid_response', 'decoded' => null];
    }
    if ($error !== null) {
        gemini_log_generation_failure($operation, (string) $error === 'timeout' ? 'timeout' : 'transport_error', $topic);
        return ['status' => 'unavailable', 'decoded' => null, 'reason' => gemini_error_reason($operation, 0, null, (string) $error)];
    }
    if ($httpStatus === 429) {
        gemini_log_generation_failure($operation, 'rate_limited', $topic);
        return ['status' => 'rate_limited', 'decoded' => null, 'reason' => gemini_error_reason($operation, 429, is_string($body) ? $body : null, null)];
    }
    if ($httpStatus < 200 || $httpStatus > 299) {
        gemini_log_generation_failure($operation, 'http_' . $httpStatus, $topic);
        return ['status' => 'unavailable', 'decoded' => null, 'reason' => gemini_error_reason($operation, $httpStatus, is_string($body) ? $body : null, null)];
    }
    if (!is_string($body) || strlen($body) > $maxBytes) {
        gemini_log_generation_failure($operation, 'invalid_body', $topic);
        return ['status' => 'invalid_response', 'decoded' => null];
    }
    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        gemini_log_generation_failure($operation, 'invalid_envelope', $topic);
        return ['status' => 'invalid_response', 'decoded' => null];
    }
    return ['status' => 'ok', 'decoded' => $decoded];
}

/**
 * Generate an explainer draft. Single attempt, 25 s timeout, 64 KB response cap.
 * The result is raw decoded JSON; callers must run generator_validate_output.
 *
 * @param callable|null $transport same signature as gemini_http_post
 * @return array{ok:bool,data:?array,status:string} status: ok|unavailable|rate_limited|invalid_response|skipped
 */
function gemini_generate_explainer(string $topic, string $lens, ?callable $transport = null): array
{
    $fail = static fn(string $status): array => ['ok' => false, 'data' => null, 'status' => $status];

    $apiKey = config_gemini_api_key();
    if ($apiKey === null || $apiKey === '') {
        return $fail('skipped');
    }

    $r = gemini_post_generate(
        'gemini_generate_explainer',
        config_gemini_text_model(),
        $apiKey,
        [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => gemini_explainer_build_prompt($topic, $lens)]],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => gemini_explainer_response_schema(),
                'temperature' => 0.7,
            ],
        ],
        GEMINI_GENERATE_TIMEOUT_SECONDS,
        GEMINI_GENERATE_MAX_RESPONSE_BYTES,
        $topic,
        $transport
    );
    if ($r['status'] !== 'ok') {
        return $fail($r['status']) + ['reason' => $r['reason'] ?? null];
    }

    $parts = $r['decoded']['candidates'][0]['content']['parts'] ?? null;
    if (!is_array($parts)) {
        gemini_log_generation_failure('gemini_generate_explainer', 'invalid_envelope', $topic);
        return $fail('invalid_response');
    }
    $text = '';
    foreach ($parts as $part) {
        if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }
    $data = json_decode($text, true);
    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        gemini_log_generation_failure('gemini_generate_explainer', 'schema_violation', $topic);
        return $fail('invalid_response');
    }
    return ['ok' => true, 'data' => $data, 'status' => 'ok'];
}

/**
 * Generate the next version of an explainer from a Requester's proposal (spec 03).
 * Same single attempt, timeout, cap and response schema as gemini_generate_explainer().
 * Failure logs carry the title only, never the proposal text.
 * The result is raw decoded JSON; callers must validate it.
 *
 * @param callable|null $transport same signature as gemini_http_post
 * @return array{ok:bool,data:?array,status:string} status: ok|unavailable|rate_limited|invalid_response|skipped
 */
function gemini_generate_collab_version(
    string $title,
    string $lens,
    string $summary,
    string $body,
    string $videoScript,
    string $proposalText,
    ?callable $transport = null
): array {
    $fail = static fn(string $status): array => ['ok' => false, 'data' => null, 'status' => $status];

    $apiKey = config_gemini_api_key();
    if ($apiKey === null || $apiKey === '') {
        return $fail('skipped');
    }

    $r = gemini_post_generate(
        'gemini_generate_collab_version',
        config_gemini_text_model(),
        $apiKey,
        [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => gemini_collab_prompt($title, $lens, $summary, $body, $videoScript, $proposalText)]],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => gemini_explainer_response_schema(),
                'temperature' => 0.7,
            ],
        ],
        GEMINI_GENERATE_TIMEOUT_SECONDS,
        GEMINI_GENERATE_MAX_RESPONSE_BYTES,
        $title,
        $transport
    );
    if ($r['status'] !== 'ok') {
        return $fail($r['status']) + ['reason' => $r['reason'] ?? null];
    }

    $parts = $r['decoded']['candidates'][0]['content']['parts'] ?? null;
    if (!is_array($parts)) {
        gemini_log_generation_failure('gemini_generate_collab_version', 'invalid_envelope', $title);
        return $fail('invalid_response');
    }
    $text = '';
    foreach ($parts as $part) {
        if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
            $text .= $part['text'];
        }
    }
    $data = json_decode($text, true);
    if (!is_array($data) || ($data !== [] && array_is_list($data))) {
        gemini_log_generation_failure('gemini_generate_collab_version', 'schema_violation', $title);
        return $fail('invalid_response');
    }
    return ['ok' => true, 'data' => $data, 'status' => 'ok'];
}

/**
 * Synthesize narration. Single attempt, caller-supplied timeout, 8 MB response cap.
 * Returns raw PCM bytes and the mime type reported by the model.
 *
 * @param callable|null $transport same signature as gemini_http_post
 * @return array{ok:bool,pcm:?string,mime:?string,status:string}
 */
function gemini_synthesize_speech(string $script, int $timeoutSeconds, ?callable $transport = null): array
{
    $fail = static fn(string $status): array => ['ok' => false, 'pcm' => null, 'mime' => null, 'status' => $status];

    $apiKey = config_gemini_api_key();
    if ($apiKey === null || $apiKey === '' || $timeoutSeconds < 1 || trim($script) === '') {
        return $fail('skipped');
    }

    $diag = null;
    $r = gemini_post_generate(
        'gemini_synthesize_speech',
        config_gemini_narration_model(),
        $apiKey,
        [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => $script]],
            ]],
            'generationConfig' => [
                'responseModalities' => ['AUDIO'],
                'speechConfig' => [
                    'voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => GEMINI_TTS_VOICE]],
                ],
            ],
        ],
        $timeoutSeconds,
        GEMINI_TTS_MAX_RESPONSE_BYTES,
        $script,
        $transport,
        $diag
    );
    if ($r['status'] !== 'ok') {
        // Failures only: a success is already recorded as narration/stored.
        app_log('narration', 'tts_result', [
            'status' => $r['status'],
            'http' => (int) ($diag['http_status'] ?? 0),
            'timeout_s' => $timeoutSeconds,
            'ms' => (int) ($diag['ms'] ?? 0),
            'body' => substr((string) ($diag['body'] ?? ''), 0, 300),
        ]);
    }
    if ($r['status'] !== 'ok') {
        return $fail($r['status']);
    }

    $inline = $r['decoded']['candidates'][0]['content']['parts'][0]['inlineData']
        ?? ($r['decoded']['candidates'][0]['content']['parts'][0]['inline_data'] ?? null);
    $b64 = is_array($inline) ? ($inline['data'] ?? null) : null;
    $mime = is_array($inline) ? ($inline['mimeType'] ?? ($inline['mime_type'] ?? null)) : null;
    $pcm = is_string($b64) ? base64_decode($b64, true) : false;
    if ($pcm === false || $pcm === '' || !is_string($mime) || $mime === '') {
        gemini_log_generation_failure('gemini_synthesize_speech', 'invalid_audio', $script);
        return $fail('invalid_response');
    }
    return ['ok' => true, 'pcm' => $pcm, 'mime' => $mime, 'status' => 'ok'];
}

// ---------------------------------------------------------------------------
// Scene images (spec 02c).
// ---------------------------------------------------------------------------

require_once __DIR__ . '/gemini_image_prompt.php';

const GEMINI_IMAGE_TIMEOUT_SECONDS = 20;

/**
 * Generate one 16:9 scene image through generateContent. Single attempt, no retry.
 * Logs use the label "scene image" instead of the prompt, and never the key.
 *
 * @param callable|null $transport same signature as gemini_http_post
 * @return array{ok:bool,bytes:?string,mime:?string,status:string} status: ok|unavailable|rate_limited|invalid_response|skipped
 */
function gemini_generate_image(string $imagePrompt, ?callable $transport = null): array
{
    $diag = null;
    $fail = static function (string $status) use (&$diag): array {
        return [
            'ok' => false, 'bytes' => null, 'mime' => null, 'status' => $status,
            'http_status' => (int) ($diag['http_status'] ?? 0),
            'ms' => (int) ($diag['ms'] ?? 0),
        ];
    };

    $apiKey = config_gemini_api_key();
    if ($apiKey === null || $apiKey === '' || trim($imagePrompt) === '') {
        return $fail('skipped');
    }

    $r = gemini_post_generate(
        'gemini_generate_image',
        config_gemini_image_model(),
        $apiKey,
        [
            'contents' => [[
                'role' => 'user',
                'parts' => [['text' => gemini_image_build_prompt($imagePrompt)]],
            ]],
            'generationConfig' => [
                'responseModalities' => ['IMAGE'],
                'imageConfig' => ['aspectRatio' => '16:9'],
            ],
        ],
        GEMINI_IMAGE_TIMEOUT_SECONDS,
        intdiv(config_scene_image_max_bytes() * 4, 3) + 65536,
        'scene image',
        $transport,
        $diag
    );
    if ($r['status'] !== 'ok') {
        app_log('gemini', 'image_failed', [
            'status' => $r['status'],
            'http' => (int) ($diag['http_status'] ?? 0),
            'body' => substr((string) ($diag['body'] ?? ''), 0, 300),
            'ms' => (int) ($diag['ms'] ?? 0),
        ]);
        return $fail($r['status']);
    }

    $parts = $r['decoded']['candidates'][0]['content']['parts'] ?? null;
    $inline = null;
    if (is_array($parts)) {
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            $candidate = $part['inlineData'] ?? ($part['inline_data'] ?? null);
            if (is_array($candidate)) {
                $inline = $candidate;
                break;
            }
        }
    }
    $b64 = is_array($inline) ? ($inline['data'] ?? null) : null;
    $mime = is_array($inline) ? ($inline['mimeType'] ?? ($inline['mime_type'] ?? null)) : null;
    $bytes = is_string($b64) ? base64_decode($b64, true) : false;
    if ($bytes === false || $bytes === '' || !is_string($mime) || $mime === '') {
        gemini_log_generation_failure('gemini_generate_image', 'invalid_image', 'scene image');
        app_log('gemini', 'image_failed', [
            'status' => 'invalid_response',
            'http' => (int) ($diag['http_status'] ?? 0),
            'body' => 'no inline image data',
            'ms' => (int) ($diag['ms'] ?? 0),
        ]);
        return $fail('invalid_response');
    }
    return [
        'ok' => true, 'bytes' => $bytes, 'mime' => $mime, 'status' => 'ok',
        'http_status' => (int) ($diag['http_status'] ?? 0),
        'ms' => (int) ($diag['ms'] ?? 0),
    ];
}

// ---------------------------------------------------------------------------
// Embeddings (spec 02b).
// ---------------------------------------------------------------------------

/**
 * Embed a short text. Single attempt, 8 s timeout, 64 KB response cap.
 * The vector is returned unvalidated (embedding.values); callers validate it.
 *
 * @param callable|null $transport same signature as gemini_http_post
 * @return array{ok:bool,vector:?array,status:string} status: ok|unavailable|rate_limited|invalid_response|skipped
 */
function gemini_embed_text(string $text, string $taskType, ?callable $transport = null): array
{
    $fail = static fn(string $status): array => ['ok' => false, 'vector' => null, 'status' => $status];

    $apiKey = config_gemini_api_key();
    if ($apiKey === null || $apiKey === '' || trim($text) === '') {
        return $fail('skipped');
    }

    try {
        $payload = json_encode([
            'content' => ['parts' => [['text' => $text]]],
            'taskType' => $taskType,
            'outputDimensionality' => config_embedding_dimensions(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        gemini_log_generation_failure('gemini_embed_text', 'request_build', $text);
        return $fail('unavailable');
    }

    $url = GEMINI_ENDPOINT_BASE . rawurlencode(config_gemini_embedding_model()) . ':embedContent';
    $headers = [
        'Content-Type: application/json',
        'x-goog-api-key: ' . $apiKey,
    ];
    $send = $transport ?? 'gemini_http_post';

    try {
        $resp = $send($url, $headers, $payload, GEMINI_TIMEOUT_SECONDS, GEMINI_MAX_RESPONSE_BYTES);
    } catch (Throwable $e) {
        gemini_log_generation_failure('gemini_embed_text', 'transport_exception', $text);
        return $fail('unavailable');
    }

    $error = is_array($resp) ? ($resp['error'] ?? null) : 'transport';
    $httpStatus = is_array($resp) ? (int) ($resp['status'] ?? 0) : 0;
    $body = is_array($resp) ? ($resp['body'] ?? null) : null;

    if ($error === 'too_large') {
        gemini_log_generation_failure('gemini_embed_text', 'response_too_large', $text);
        return $fail('invalid_response');
    }
    if ($error !== null) {
        gemini_log_generation_failure('gemini_embed_text', (string) $error === 'timeout' ? 'timeout' : 'transport_error', $text);
        return $fail('unavailable');
    }
    if ($httpStatus === 429) {
        gemini_log_generation_failure('gemini_embed_text', 'rate_limited', $text);
        return $fail('rate_limited');
    }
    if ($httpStatus < 200 || $httpStatus > 299) {
        gemini_log_generation_failure('gemini_embed_text', 'http_' . $httpStatus, $text);
        return $fail('unavailable');
    }
    if (!is_string($body) || strlen($body) > GEMINI_MAX_RESPONSE_BYTES) {
        gemini_log_generation_failure('gemini_embed_text', 'invalid_body', $text);
        return $fail('invalid_response');
    }

    $decoded = json_decode($body, true);
    $values = is_array($decoded) ? ($decoded['embedding']['values'] ?? null) : null;
    if (!is_array($values)) {
        gemini_log_generation_failure('gemini_embed_text', 'invalid_envelope', $text);
        return $fail('invalid_response');
    }
    return ['ok' => true, 'vector' => $values, 'status' => 'ok'];
}
