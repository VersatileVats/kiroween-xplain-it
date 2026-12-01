<?php
declare(strict_types=1);

/**
 * Paragraph helper: pure text functions that repair a generated Body into paragraphs and trim a
 * Summary to 2 sentences. No Gemini, network or database call.
 *
 * This file requires no other file at load time. GENERATION_SUMMARY_MIN, GENERATION_SUMMARY_MAX
 * and GENERATION_BODY_MAX (api/lib/generator_service.php) are read only inside function bodies.
 */

/** A Body with this many sentences or fewer is a Short_Body. */
const PARAGRAPH_HELPER_SHORT_BODY_MAX_SENTENCES = 3;

/** Sentences kept in a trimmed Summary. */
const PARAGRAPH_HELPER_SUMMARY_MAX_SENTENCES = 2;

/** Protected_Token abbreviations, lowercase; a period inside one never ends a sentence. */
const PARAGRAPH_HELPER_PROTECTED_ABBREVIATIONS = [
    'e.g.', 'i.e.', 'etc.', 'vs.', 'mr.', 'mrs.', 'ms.', 'dr.', 'prof.', 'st.', 'approx.', 'u.s.',
];

/**
 * Locate sentences as byte offsets into the original string.
 *
 * Sentence_Boundary: (1) '.', '!' or '?'; (2) optionally one closing quote or bracket;
 * (3) one or more whitespace characters; (4) an uppercase letter, a digit or an opening quote.
 * A sentence ends after part 2, and the next one starts at part 4. A period that belongs to a
 * Protected_Token (listed abbreviation at a word start, or a decimal point) is not a boundary.
 *
 * @return list<array{0:int,1:int}> [start, endExclusive] per sentence
 */
function paragraph_helper_sentence_spans(string $text): array
{
    if (!preg_match('/\S/u', $text, $first, PREG_OFFSET_CAPTURE)) {
        return [];
    }
    $start = (int) $first[0][1];
    $textEnd = strlen(rtrim($text));
    if ($textEnd <= $start) {
        return [];
    }

    $pattern = '/([.!?])(["\'\x{201D}\x{2019})\]]?)(\s+)(?=[\p{Lu}\p{Nd}"\'\x{201C}\x{2018}])/u';
    $found = preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $spans = [];
    if ($found) {
        foreach ($matches as $m) {
            $punctPos = (int) $m[1][1];
            if (paragraph_helper_is_protected_period($text, $punctPos)) {
                continue;
            }
            $sentenceEnd = (int) $m[3][1];                 // start of the whitespace run
            $nextStart = (int) $m[0][1] + strlen($m[0][0]); // part 4
            if ($sentenceEnd > $start) {
                $spans[] = [$start, $sentenceEnd];
            }
            $start = $nextStart;
        }
    }
    if ($textEnd > $start) {
        $spans[] = [$start, $textEnd];
    }
    return $spans;
}

/** True when the '.', '!' or '?' at byte offset $pos belongs to a Protected_Token. */
function paragraph_helper_is_protected_period(string $text, int $pos): bool
{
    if ($text[$pos] !== '.') {
        return false;
    }
    // Decimal point between two digits.
    if ($pos > 0 && $pos + 1 < strlen($text)
        && ctype_digit($text[$pos - 1]) && ctype_digit($text[$pos + 1])) {
        return true;
    }
    foreach (PARAGRAPH_HELPER_PROTECTED_ABBREVIATIONS as $abbr) {
        $len = strlen($abbr);
        for ($k = strpos($abbr, '.'); $k !== false; $k = strpos($abbr, '.', $k + 1)) {
            $s = $pos - $k;
            if ($s < 0 || $s + $len > strlen($text)) {
                continue;
            }
            if (strcasecmp(substr($text, $s, $len), $abbr) !== 0) {
                continue;
            }
            if ($s === 0 || preg_match('/[\s(\[{"\'\x{201C}\x{2018}]$/u', substr($text, 0, $s)) === 1) {
                return true;
            }
        }
    }
    return false;
}

/**
 * Split text at Sentence_Boundary positions. Each element is an exact substring of the input
 * (trimmed of the whitespace between sentences). Pure.
 *
 * @return list<string>
 */
function paragraph_helper_split_sentences(string $text): array
{
    $out = [];
    foreach (paragraph_helper_sentence_spans($text) as [$from, $to]) {
        $out[] = substr($text, $from, $to - $from);
    }
    return $out;
}

/**
 * Format a cleaned Body. Returns it unchanged when it already has a Paragraph_Break or is a
 * Short_Body. Otherwise groups the sentences into paragraphs of 2 to 3 sentences (a remainder
 * of 1 becomes 2+2), replacing the whitespace run at each break with one blank line.
 * Returns the input unchanged if the result would be longer than $maxLength
 * (default GENERATION_BODY_MAX). Pure: no Gemini, network or database call.
 */
function paragraph_helper_format_body(string $body, ?int $maxLength = null): string
{
    if (preg_match('/\n[ \t]*\n/', $body) === 1) {
        return $body;
    }
    $spans = paragraph_helper_sentence_spans($body);
    $n = count($spans);
    if ($n <= PARAGRAPH_HELPER_SHORT_BODY_MAX_SENTENCES) {
        return $body;
    }

    // Paragraph sizes: 3s, with a remainder of 2 as one paragraph, or a remainder of 1 as 2+2.
    $sizes = [];
    $rest = $n;
    while ($rest > 0) {
        if ($rest === 4) {
            $sizes[] = 2;
            $sizes[] = 2;
            break;
        }
        $take = $rest >= 3 ? 3 : $rest;
        $sizes[] = $take;
        $rest -= $take;
    }

    $starts = [];
    $idx = 0;
    foreach ($sizes as $size) {
        $starts[$idx] = true;
        $idx += $size;
    }

    $out = substr($body, 0, $spans[0][0]);
    for ($i = 0; $i < $n; $i++) {
        [$from, $to] = $spans[$i];
        if ($i > 0) {
            $out .= isset($starts[$i])
                ? "\n\n"
                : substr($body, $spans[$i - 1][1], $from - $spans[$i - 1][1]);
        }
        $out .= substr($body, $from, $to - $from);
    }
    $out .= substr($body, $spans[$n - 1][1]);

    $max = $maxLength ?? GENERATION_BODY_MAX;
    if (mb_strlen($out) > $max) {
        return $body;
    }
    return $out;
}

/**
 * Trim a cleaned Summary to its first 2 sentences. Returns the input unchanged when it has
 * 2 sentences or fewer, or when the trimmed text is shorter than $minLength
 * (default GENERATION_SUMMARY_MIN). Pure.
 */
function paragraph_helper_format_summary(string $summary, ?int $minLength = null): string
{
    $spans = paragraph_helper_sentence_spans($summary);
    if (count($spans) <= PARAGRAPH_HELPER_SUMMARY_MAX_SENTENCES) {
        return $summary;
    }
    $candidate = substr($summary, 0, $spans[PARAGRAPH_HELPER_SUMMARY_MAX_SENTENCES - 1][1]);
    $min = $minLength ?? GENERATION_SUMMARY_MIN;
    if (mb_strlen($candidate) < $min) {
        return $summary;
    }
    return $candidate;
}

/**
 * Apply both formatters to $clean['body'] and $clean['summary'] and return $clean.
 * $formatter (test seam) is callable(array $clean): array and defaults to the two format
 * functions. Any Throwable from the formatter is caught, logged by exception class only,
 * and $clean is returned unchanged. This function never throws.
 *
 * @param array<string,mixed> $clean
 * @return array<string,mixed>
 */
function paragraph_helper_apply(array $clean, ?callable $formatter = null): array
{
    $formatter ??= static fn (array $c): array => [
        'body' => paragraph_helper_format_body((string) $c['body']),
        'summary' => paragraph_helper_format_summary((string) $c['summary']),
    ];
    try {
        $out = $formatter($clean);
        if (!is_array($out) || !is_string($out['body'] ?? null) || !is_string($out['summary'] ?? null)) {
            throw new UnexpectedValueException('formatter returned an invalid shape');
        }
        $clean['body'] = $out['body'];
        $clean['summary'] = $out['summary'];
    } catch (Throwable $e) {
        error_log('paragraph_helper failure: ' . get_class($e));
    }
    return $clean;
}
