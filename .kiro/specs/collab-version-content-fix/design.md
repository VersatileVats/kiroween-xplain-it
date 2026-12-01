# Design Document

## Overview

This feature fixes two problems in the collab `v2` pipeline:

1. `gemini_collab_prompt` (in `api/lib/gemini_explainer_prompt.php`) flattens `v1`'s body with `gemini_explainer_sanitize`, which collapses newlines to spaces, and gives the model contradictory instructions ("keep every sentence", "tighten only") that let it return a near-copy of `v1`.
2. `collab_accept` (in `api/lib/collab_service.php`) has no server-side check that the Gemini candidate actually reflects the requester's proposal. A near-duplicate `v2` currently passes straight into the settlement transaction.

The fix adds a newline-preserving sanitizer for the collab prompt only, rewrites the collab prompt instructions, and adds a new `api/lib/similarity_service.php` with word/sentence-level similarity helpers. `collab_accept` calls these helpers right after `generator_validate_output`, before the settlement transaction starts, and rejects with HTTP 502 when the candidate is too similar to `v1`. The normal generation prompt, the frontend, the settlement logic, and the 20-credit cost split are untouched.

## Architecture

```
collab_accept()
  ... gemini_generate_collab_version()            [unchanged]
  ... generator_validate_output($gen['data'])      [unchanged - $clean]
  -> similarity_check_candidate($clean, $base)     [NEW - Requirement 3]
       -> rejects (ApiError 502) before beginTransaction()
  ... beginTransaction() / settlement               [unchanged]
```

```
gemini_explainer_prompt.php
  gemini_explainer_sanitize()                 [unchanged - used by generation prompt]
  gemini_collab_sanitize_preserving_newlines() [NEW - Requirement 1]
  gemini_collab_prompt()                      [MODIFIED - uses new sanitizer + new instructions]
  gemini_explainer_build_prompt()             [unchanged - Requirement 1.5, regression guard]
```

```
similarity_service.php (NEW)
  SIMILARITY_BODY_MAX            (= BODY_SIMILARITY_MAX, 0.90)
  SIMILARITY_SCRIPT_CHANGED_MIN_RATIO (= SCRIPT_CHANGED_MIN_RATIO, 1/3)
  similarity_normalize_text()
  similarity_words()
  similarity_sentences()
  similarity_jaccard_word_sets() / similarity_body_score()
  similarity_script_changed_ratio()
  similarity_check_candidate()   -> {ok: bool, reason: ?string, scores: array}
```

## Components and Interfaces

### 1. `gemini_collab_sanitize_preserving_newlines(string $text): string`

New function in `api/lib/gemini_explainer_prompt.php`. Mirrors `gemini_explainer_sanitize` but:

- Removes control characters **except** `\n` (so `\x00-\x09`, `\x0B-\x1F`, `\x7F` are stripped, `\x0A` is kept).
- Strips `\r` (normalizes `\r\n` and `\r` to `\n`) so Paragraph_Break detection only has to handle `\n\n`.
- Collapses 3+ consecutive newlines down to exactly `\n\n` (one Paragraph_Break), per Requirement 1.3.
- Removes delimiter look-alikes (`<<<`, `>>>`) same as the existing sanitizer.
- Trims leading/trailing whitespace (including newlines) at the ends only, not internal paragraph breaks.

```php
function gemini_collab_sanitize_preserving_newlines(string $text): string
{
    $text = str_replace("\r\n", "\n", $text);
    $text = str_replace("\r", "\n", $text);
    // Strip control chars except \n (\x0A).
    $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', $text);
    $text = str_replace(['<<<', '>>>'], '', $text);
    // Collapse 3+ newlines (with optional spaces between) to exactly one paragraph break.
    $text = (string) preg_replace('/\n[ \t]*\n(?:[ \t]*\n)+/u', "\n\n", $text);
    // Collapse runs of spaces/tabs (but not newlines) to one space.
    $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
    return trim($text, " \t\n");
}
```

Only `gemini_collab_prompt` calls this new function for the `body` field. `gemini_explainer_build_prompt` and the rest of `gemini_collab_prompt` keep calling `gemini_explainer_sanitize` exactly as before, satisfying Requirement 1.5 (generation prompt output is unchanged).

### 2. `gemini_collab_prompt()` changes

In `api/lib/gemini_explainer_prompt.php`:

- Replace `$body = gemini_explainer_sanitize($body);` with `$body = gemini_collab_sanitize_preserving_newlines($body);`.
- Rewrite the instruction block to:
  - Remove: "Keep every scene idea and sentence that the proposal does not ask to change, reusing the current wording where it still fits" and "make room by tightening wording, not by removing ideas" (Requirement 2.4).
  - Add: instruction that the summary must be rewritten to reflect what the proposal added or corrected (Requirement 2.1).
  - Add: instruction that at least one dedicated body paragraph must contain new content addressing the proposal (Requirement 2.2).
  - Add: instruction that V1 material may be cut to make room (Requirement 2.3).
  - Add: instruction that the body must be returned as paragraphs separated by a blank line (Requirement 1.4).
  - Keep unchanged: title/lens/tags-fixed instruction (Requirement 2.5), the 30-second script/scene timing and count limits (Requirement 2.6), and the "at least one third of script sentences differ" instruction (Requirement 2.7).
- The `{$cOpen} ... body: {$body} ... {$cClose}` block now contains a body with real blank lines between paragraphs instead of a single line.

### 3. `api/lib/similarity_service.php` (new file)

```php
<?php
declare(strict_types=1);

/** Highest Body_Similarity a Candidate body may have vs V1 body (Requirement 3.3, 3.10). */
const BODY_SIMILARITY_MAX = 0.90;

/** Lowest share of Candidate script sentences that must differ from every V1 script sentence (Requirement 3.4, 3.10). */
const SCRIPT_CHANGED_MIN_RATIO = 1 / 3;

/** Lowercase, strip punctuation, collapse whitespace, trim (Requirement 3.11, Normalised_Text). */
function similarity_normalize_text(string $text): string { ... }

/** @return list<string> Normalised words, punctuation stripped, empty strings dropped. */
function similarity_words(string $text): array { ... }

/** @return list<string> Normalised, punctuation-stripped sentences split on .!? boundaries. */
function similarity_sentences(string $text): array { ... }

/**
 * Word-level similarity in [0.0, 1.0] between two texts using Jaccard
 * similarity over word sets (duplicates counted once; order-independent).
 * Returns 1.0 if both texts normalize to no words (treated as identical / no signal).
 */
function similarity_body_score(string $candidateBody, string $v1Body): float { ... }

/**
 * Share of candidate sentences with no exact match (after normalisation) among
 * v1 sentences, in [0.0, 1.0]. Returns 1.0 (treated as passed) if v1 script has no words.
 */
function similarity_script_changed_ratio(string $candidateScript, string $v1Script): float { ... }

/**
 * Run all three Requirement 3 checks.
 *
 * @param array{summary:string,body:string,video_script:string} $candidate
 * @param array{summary:string,body:string,video_script:string} $v1
 * @return array{ok:bool,reason:?string,scores:array{body_similarity:float,script_changed_ratio:float,summary_matched:bool}}
 */
function similarity_check_candidate(array $candidate, array $v1): array { ... }
```

**Word-level similarity choice:** Jaccard similarity over normalized word sets (`|A ∩ B| / |A ∪ B|`). This is simple, symmetric, and directly produces a 0.0–1.0 score as required by `Body_Similarity`'s definition, satisfying Requirement 3.11 ("words after Normalised_Text conversion and after removing punctuation"). An LCS-based ratio was considered but rejected: LCS is order-sensitive and more expensive (O(n·m)) for no added value here, since the requirement only needs a word-overlap score, not an alignment.

**Script-sentence comparison:** For each candidate sentence, check whether its normalized, punctuation-stripped form exactly matches any V1 sentence (normalized the same way). The ratio of candidate sentences with **no** match is the "changed" ratio. Exact-match-per-sentence (rather than a fuzzy per-sentence score) is a direct, deterministic way to express "differ from every V1 script sentence" as stated in Requirement 3.4 and 3.11.

**Edge cases (Requirement 3.12):** if `similarity_words($v1Body)` is empty, `similarity_body_score` returns `0.0` (treated as passed, since 0.0 ≤ `BODY_SIMILARITY_MAX`). If `similarity_sentences($v1Script)` is empty, `similarity_script_changed_ratio` returns `1.0` (treated as passed, since 1.0 ≥ `SCRIPT_CHANGED_MIN_RATIO`).

### 4. `collab_accept()` changes

In `api/lib/collab_service.php`, immediately after the existing block:

```php
$clean = generator_validate_output($gen['data']);
$scenesJson = json_encode($clean['scenes'], ...);
```

and before `// 4. Optional narration`, insert the similarity check:

```php
require_once __DIR__ . '/similarity_service.php';

$check = similarity_check_candidate(
    ['summary' => $clean['summary'], 'body' => $clean['body'], 'video_script' => $clean['video_script']],
    ['summary' => (string) $base['summary'], 'body' => (string) $base['body'], 'video_script' => (string) ($base['video_script'] ?? '')]
);
$logContext = [
    'collab_request_id' => $requestId,
    'body_similarity' => round($check['scores']['body_similarity'], 4),
    'script_changed_ratio' => round($check['scores']['script_changed_ratio'], 4),
    'summary_matched' => $check['scores']['summary_matched'],
];
if (!$check['ok']) {
    app_log('collab', 'accept_rejected_similarity', $logContext + ['failed_check' => $check['reason']]);
    throw new ApiError(502, COLLAB_MSG_ACCEPT_INVALID);
}
app_log('collab', 'accept_similarity_passed', $logContext);
```

Placement rationale: this runs strictly after `generator_validate_output` (so the candidate's fields are guaranteed to be clean strings matching the expected shape) and strictly before `beginTransaction()` (so a rejection never opens a transaction, never freezes/settles credits, never touches `xit_wallets`, and leaves the request `pending` — Requirements 3.6, 3.7, 3.8). Reusing `COLLAB_MSG_ACCEPT_INVALID` and throwing `ApiError(502, ...)` matches the existing invalid-output rejection path one block above, satisfying Requirement 3.5 without introducing a new message constant.

No change to `generator_ai_failure_message`, `collab_make_narration`, the settlement transaction, or any credit/ledger code.

## Data Models

No schema changes. No new columns, tables, or migrations. `BODY_SIMILARITY_MAX` and `SCRIPT_CHANGED_MIN_RATIO` are PHP constants in `api/lib/similarity_service.php`, not configuration or database values.

## Error Handling

| Condition | Response |
|---|---|
| Gemini call fails (unchanged) | `ApiError(503, ...)` or `ApiError(502, COLLAB_MSG_ACCEPT_INVALID)` for invalid response — unchanged |
| `generator_validate_output` throws (unchanged) | `ApiError(502, COLLAB_MSG_ACCEPT_INVALID)`, logged as `accept_invalid_output` — unchanged |
| Candidate summary normalizes identically to V1 summary | `ApiError(502, COLLAB_MSG_ACCEPT_INVALID)`, logged as `accept_rejected_similarity` with `failed_check: 'summary_unchanged'` |
| Body_Similarity > `BODY_SIMILARITY_MAX` | same, `failed_check: 'body_too_similar'` |
| Script changed ratio < `SCRIPT_CHANGED_MIN_RATIO` | same, `failed_check: 'script_too_similar'` |
| All three checks pass | continue to narration + settlement transaction, unchanged |

`similarity_check_candidate` never throws; it returns a structured result so `collab_accept` controls the `ApiError`/logging. This keeps the similarity helpers pure and independently testable without needing `ApiError`/`app_log` in `tests/` for the unit-level tests.

Log calls never include `summary`, `body`, `video_script`, `proposal_text`, or email fields — only the request id, three numeric/boolean scores, and (on rejection) which named check failed — satisfying Requirement 4.3.

## Testing Strategy

- **Unit tests** (new `tests/SimilarityServiceTest.php`, mirroring `api/lib/similarity_service.php` per Requirement 5.1):
  - `similarity_normalize_text`/`similarity_words`/`similarity_sentences` on representative strings (punctuation, casing, whitespace runs).
  - `similarity_body_score`: identical text → 1.0; disjoint texts → 0.0; empty V1 body → treated as passed.
  - `similarity_script_changed_ratio`: identical script → 0.0 changed; fully distinct script → 1.0; empty V1 script → treated as passed (1.0).
  - `similarity_check_candidate`: table of example candidates covering each of the three rejection reasons and the all-pass case.
- **Unit/example tests** for the prompt builder (extend `tests/GeminiExplainerPromptTest.php` or add assertions):
  - `gemini_collab_sanitize_preserving_newlines` preserves a double newline, collapses 3+ newlines to one Paragraph_Break, strips control characters other than `\n`, and strips delimiter look-alikes.
  - `gemini_collab_prompt` output contains the quoted body with its blank line intact, and does not contain the removed "keep every sentence"/"tighten only" phrases.
  - `gemini_explainer_build_prompt` output is byte-for-byte unchanged for a fixed set of inputs (regression guard for Requirement 1.5).
- **Integration tests** for `collab_accept` (extend the existing collab test file that already drives `collab_accept` with the fake text/TTS transports, per Requirement 5.3):
  - Fake text transport returns a near-duplicate `v2` (same body/script as `v1`) → `collab_accept` throws `ApiError` with status 502 and the `COLLAB_MSG_ACCEPT_INVALID` message; no draft row, no ledger row, `xit_wallets.balance`/`frozen_balance` unchanged, request status stays `pending`.
  - Fake text transport returns a sufficiently different `v2` → accept proceeds through settlement exactly as before (existing acceptance assertions must still pass).
  - All transports stay fakes; no real Gemini call, no real credit spend, per Requirement 5.4.
- **Property-based tests:** not used. All three checks are deterministic pure-text comparisons over a small, fully enumerable rule set (Jaccard ratio and exact sentence matching); the example tables above already cover the boundary behavior (empty V1 text, identical text, disjoint text) that matters, and the checks have no serialization/round-trip shape. This keeps with the "Classification Decision Questions" — the thresholds are fixed constants, not something that benefits from 100+ randomized iterations.
- Run the full suite (`vendor/bin/phpunit --testdox` or project's existing runner, single run, no watch mode) and confirm all existing tests still pass (Requirement 5.5).
- No `public/` files are touched by this feature, so no `?v=` cache-busting bump is needed (Requirement 5.6 is conditional and does not apply).

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Paragraph breaks survive collab sanitisation

For any body text containing at least one Paragraph_Break, sanitising it with `gemini_collab_sanitize_preserving_newlines` SHALL produce text that still contains at least one Paragraph_Break.

**Validates: Requirements 1.1**

### Property 2: Runs of 3+ newlines collapse to exactly one Paragraph_Break

For any body text and for any run of three or more consecutive newline characters within it, sanitising it with `gemini_collab_sanitize_preserving_newlines` SHALL replace that run with exactly one Paragraph_Break (two newline characters) in the output.

**Validates: Requirements 1.3**

### Property 3: Control characters other than newline are removed

For any body text, the output of `gemini_collab_sanitize_preserving_newlines` SHALL contain no control characters other than `\n`.

**Validates: Requirements 1.2**

### Property 4: Generation prompt is unaffected

For any topic string and any lens string, `gemini_explainer_build_prompt($topic, $lens)` SHALL produce exactly the same output before and after this feature's changes.

**Validates: Requirements 1.5**

### Property 5: Body similarity score is bounded and symmetric under identical input

For any two body texts, `similarity_body_score` SHALL return a value in the closed interval [0.0, 1.0], and for any body text compared with itself (non-empty after normalisation) SHALL return 1.0.

**Validates: Requirements 3.3, 3.10, 3.11**

### Property 6: Empty V1 text is always treated as passed

For any candidate body or script text, if the V1 body contains no words after Normalised_Text conversion, THEN `similarity_body_score` SHALL return a value that does not trigger a Rejection (at most `BODY_SIMILARITY_MAX`); and if the V1 script contains no words after Normalised_Text conversion, THEN `similarity_script_changed_ratio` SHALL return a value that does not trigger a Rejection (at least `SCRIPT_CHANGED_MIN_RATIO`).

**Validates: Requirements 3.12**

### Property 7: Script changed ratio is bounded and zero for an unchanged script

For any candidate script and V1 script, `similarity_script_changed_ratio` SHALL return a value in the closed interval [0.0, 1.0], and when every candidate sentence (after Normalised_Text conversion) also appears among the V1 sentences, SHALL return 0.0.

**Validates: Requirements 3.4, 3.10, 3.11**

### Property 8: Summary equality triggers rejection regardless of other fields

For any candidate and V1 pair where the Normalised_Text of the candidate summary equals the Normalised_Text of the V1 summary, `similarity_check_candidate` SHALL return `ok: false` with reason indicating the summary check, independent of the body and script similarity scores.

**Validates: Requirements 3.2**

### Property 9: Passing all three checks implies overall pass, and failing any implies overall rejection

For any candidate and V1 pair, `similarity_check_candidate` SHALL return `ok: true` if and only if the summary is not an exact Normalised_Text match, the Body_Similarity is at most `BODY_SIMILARITY_MAX`, and the script changed ratio is at least `SCRIPT_CHANGED_MIN_RATIO`.

**Validates: Requirements 3.2, 3.3, 3.4, 3.9**

### Property 10: Rejection never starts the settlement transaction or changes wallets

For any pending collab request whose Gemini candidate fails the similarity check, calling `collab_accept` SHALL throw an `ApiError` with status 502 before any database transaction begins, SHALL leave `xit_wallets.balance` and `xit_wallets.frozen_balance` unchanged for both the creator and the requester, SHALL write no new row to `xit_explainer_versions` or the credit ledger, and SHALL leave the collab request's status as `pending`.

**Validates: Requirements 3.1, 3.5, 3.6, 3.7, 3.8**

### Property 11: Similarity logs never carry free text

For any call to `app_log` made from the similarity check path in `collab_accept`, the logged context SHALL NOT contain the proposal text, the candidate or V1 body, the candidate or V1 summary, the candidate or V1 script, or any email address, and SHALL contain the collab request id and the three similarity scores.

**Validates: Requirements 4.1, 4.2, 4.3**
