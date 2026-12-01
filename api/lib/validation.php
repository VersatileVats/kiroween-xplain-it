<?php
declare(strict_types=1);

/**
 * Input validation helpers. Every failure throws ApiError(400).
 */

require_once __DIR__ . '/envelope.php';

const VALIDATION_LENSES = ['visual_analogy', 'eli12', 'technical_deep_dive'];
const VALIDATION_MAX_QUERY_LENGTH = 200;

/**
 * Strict integer parsing. Accepts a PHP int or a string of an optional '-'
 * followed by decimal digits. Rejects floats, booleans, arrays, empty or
 * padded strings, exponent/decimal notation, and out-of-range values.
 */
function validation_strict_int(mixed $value, string $name): int
{
    if (is_int($value)) {
        return $value;
    }
    if (is_string($value) && preg_match('/\A-?(0|[1-9][0-9]{0,17})\z/', $value) === 1) {
        return (int) $value;
    }
    throw new ApiError(400, "Invalid {$name}: must be an integer");
}

/**
 * Validate pagination. A null value means "absent": limit falls back to
 * $defaultLimit and offset to 0. Any other non-integer value is rejected.
 *
 * @return array{0:int,1:int} [limit, offset]
 */
function validate_limit_offset(mixed $limit, mixed $offset, int $maxLimit, int $defaultLimit): array
{
    $l = $limit === null ? $defaultLimit : validation_strict_int($limit, 'limit');
    $o = $offset === null ? 0 : validation_strict_int($offset, 'offset');

    if ($l < 1 || $l > $maxLimit) {
        throw new ApiError(400, "Invalid limit: must be between 1 and {$maxLimit}");
    }
    if ($o < 0) {
        throw new ApiError(400, 'Invalid offset: must be 0 or greater');
    }
    return [$l, $o];
}

/** Return the lens if it is one of the allowed values, else throw ApiError(400). */
function validate_lens(mixed $lens): string
{
    if (!is_string($lens) || !in_array($lens, VALIDATION_LENSES, true)) {
        throw new ApiError(400, 'Invalid lens: must be one of ' . implode(', ', VALIDATION_LENSES));
    }
    return $lens;
}

/** Trim, collapse runs of whitespace to one space, and lowercase (multibyte-safe). */
function normalize_query(string $q): string
{
    $q = preg_replace('/\s+/u', ' ', $q);
    if ($q === null) {
        throw new ApiError(400, 'Invalid query: not valid UTF-8 text');
    }
    return mb_strtolower(trim($q), 'UTF-8');
}

/**
 * Validate and normalize a search query. Rejects missing/non-string values,
 * invalid UTF-8, control characters (checked on the raw input, so tabs and
 * newlines are rejected rather than silently collapsed), empty-after-
 * normalization, and more than 200 characters after normalization.
 */
function validate_search_query(mixed $q): string
{
    if (!is_string($q)) {
        throw new ApiError(400, 'Query is required');
    }
    if (!mb_check_encoding($q, 'UTF-8')) {
        throw new ApiError(400, 'Invalid query: not valid UTF-8 text');
    }
    if (preg_match('/[\p{Cc}]/u', $q) === 1) {
        throw new ApiError(400, 'Invalid query: control characters are not allowed');
    }

    $normalized = normalize_query($q);
    if ($normalized === '') {
        throw new ApiError(400, 'Query is required');
    }
    if (mb_strlen($normalized, 'UTF-8') > VALIDATION_MAX_QUERY_LENGTH) {
        throw new ApiError(400, 'Query is too long: maximum is ' . VALIDATION_MAX_QUERY_LENGTH . ' characters');
    }
    return $normalized;
}

/** Escape the SQL LIKE wildcards % and _ and the escape character \ itself. */
function like_escape(string $s): string
{
    return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
}
