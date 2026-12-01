# Design Document

## Overview

Generated explainers currently return a Body as one long block and a Summary that can run past two sentences. This feature does two things:

1. Rewrites the Body/Summary format instructions in both `gemini_explainer_build_prompt` and `gemini_collab_prompt` (`api/lib/gemini_explainer_prompt.php`) to ask for 3 to 4 short paragraphs (blank-line separated) and a summary of at most 2 sentences.
2. Adds a new, pure, server-side `api/lib/paragraph_helper.php` that repairs the Body into paragraphs (when the model ignores the instruction) and trims the Summary to 2 sentences, so the saved result does not depend on the model following the prompt.

`generator_generate` (`api/lib/generator_service.php`) and `collab_accept` (`api/lib/collab_service.php`) both call one shared wrapper, `paragraph_helper_apply`, right after `generator_validate_output`, on the validated `summary`/`body` strings and before anything else that depends on their content (narration, transaction, and in `collab_accept` any similarity check). The wrapper catches helper errors and returns the unformatted validated text, so a helper failure never fails generation or acceptance. The helper makes no Gemini call, no network call, and no database call.

No schema change, no `public/` change, no change to title/lens/tag/scene validation.

**State of the `collab-version-content-fix` spec.** At the time of writing, the repository contains no `api/lib/similarity_service.php`, no similarity check in `collab_accept`, no `gemini_collab_sanitize_preserving_newlines`, and no `tests/CollabAcceptSimilarityTest.php`. This design therefore does not depend on them. It inserts the formatting step directly after `generator_validate_output` in `collab_accept`. If the similarity check from that spec is added later, it sits after the formatting step and receives the formatted text (Requirement 6.2).

## Architecture

```
gemini_explainer_prompt.php
  gemini_explainer_build_prompt()   [MODIFIED - Requirement 1: new body/summary instructions]
  gemini_collab_prompt()            [MODIFIED - Requirement 2: same new instructions]

paragraph_helper.php (NEW)
  paragraph_helper_split_sentences(string): list<string>                 [Requirements 3.8, 4.4]
  paragraph_helper_format_body(string, ?int $maxLength = null): string   [Requirement 3]
  paragraph_helper_format_summary(string, ?int $minLength = null): string [Requirement 4]
  paragraph_helper_apply(array $clean, ?callable $formatter = null): array [Requirements 5.6, 6.5]

generator_generate(..., ?callable $paragraphFormatter = null)   [MODIFIED - Requirement 5]
  ... $clean = generator_validate_output($gen['data'])          [unchanged]
  -> $clean = paragraph_helper_apply($clean, $paragraphFormatter) [NEW, never throws]
  ... narration, transaction, save draft                        [unchanged, now sees formatted text]

collab_accept(..., ?callable $paragraphFormatter = null)        [MODIFIED - Requirement 6]
  ... $clean = generator_validate_output($gen['data'])          [unchanged]
  -> $clean = paragraph_helper_apply($clean, $paragraphFormatter) [NEW, never throws]
  ... narration, settlement transaction                         [unchanged]
```

The optional trailing `$paragraphFormatter` parameter follows the existing test-override convention (`$textTransport`, `$ttsTransport`, `$mailTransport`). Production code never passes it. It is the seam that lets tests make the formatting step throw (Requirements 5.6, 6.5, 8.7).

## Components and Interfaces

### 1. Prompt instruction changes (Requirements 1, 2)

In `api/lib/gemini_explainer_prompt.php` the two prompts currently contain these lines.

In `gemini_explainer_build_prompt` (around lines 57 and 58):

```
- title is a short descriptive title. summary is one or two sentences. tags are 3 to 6 short lowercase keywords.
- body is a readable explanation of {$bodyMin} to {$bodyMax} words, in plain paragraphs, that makes sense without the video.
```

In `gemini_collab_prompt` (around lines 117 and 118; there is no title in this line because the explainer keeps its own):

```
- summary is one or two sentences. tags are 3 to 6 short lowercase keywords.
- body is a readable explanation of {$bodyMin} to {$bodyMax} words, in plain paragraphs, that makes sense without the video.
```

Replace only the summary sentence and the body line in each, keeping the title and tags wording as is:

```
- title is a short descriptive title. summary is at most 2 sentences. tags are 3 to 6 short lowercase keywords.   (build_prompt)
- summary is at most 2 sentences. tags are 3 to 6 short lowercase keywords.                                       (collab_prompt)
- body is a readable explanation of {$bodyMin} to {$bodyMax} words, written as 3 to 4 short paragraphs separated by a blank line. One paragraph says what the topic is, one explains how it works, and one gives a concrete example or explains why it matters. It must make sense without the video.   (both)
```

Nothing else in either prompt changes: lens style, delimiters, the quoted current version and proposal in `gemini_collab_prompt`, scene count/timing/theme, and the collab "scenes must match the new video_script" instructions (Requirements 1.3, 2.3, 2.4, 2.5).

### 2. `api/lib/paragraph_helper.php` (new file)

Pure functions, no I/O. The file does not `require` any other file at load time. It reads `GENERATION_SUMMARY_MIN`, `GENERATION_SUMMARY_MAX` and `GENERATION_BODY_MAX` (all defined in `api/lib/generator_service.php`) only when a function runs, through nullable parameters that default to `null`. A non-null value overrides the constant. This avoids a load-order dependency and avoids a default-parameter expression that would fatal if the constant were undefined. **Any test that calls the format functions with the default `null` must load `api/lib/generator_service.php` first** (for example `require_once __DIR__ . '/../api/lib/generator_service.php';`), or pass explicit values.

```php
<?php
declare(strict_types=1);

/** A Body with this many sentences or fewer is a Short_Body (Requirement 3.4). */
const PARAGRAPH_HELPER_SHORT_BODY_MAX_SENTENCES = 3;

/** Sentences kept in a trimmed Summary (Requirement 4.2). */
const PARAGRAPH_HELPER_SUMMARY_MAX_SENTENCES = 2;

/** Protected_Token abbreviations, lowercase; a period inside one never ends a sentence. */
const PARAGRAPH_HELPER_PROTECTED_ABBREVIATIONS = [
    'e.g.', 'i.e.', 'etc.', 'vs.', 'mr.', 'mrs.', 'ms.', 'dr.', 'prof.', 'st.', 'approx.', 'u.s.',
];

/**
 * Split text at Sentence_Boundary positions. Each element is an exact substring of the input
 * (trimmed of the whitespace between sentences). Pure. (Requirements 3.8, 4.4)
 *
 * @return list<string>
 */
function paragraph_helper_split_sentences(string $text): array { ... }

/**
 * Format a cleaned Body. Returns it unchanged when it already has a Paragraph_Break or is a
 * Short_Body. Otherwise groups the sentences into paragraphs of 2 to 3 sentences (a remainder
 * of 1 becomes 2+2), replacing the whitespace run at each break with one blank line.
 * Returns the input unchanged if the result would be longer than $maxLength
 * (default GENERATION_BODY_MAX). Pure: no Gemini, network or database call. (Requirement 3)
 */
function paragraph_helper_format_body(string $body, ?int $maxLength = null): string { ... }

/**
 * Trim a cleaned Summary to its first 2 sentences. Returns the input unchanged when it has
 * 2 sentences or fewer, or when the trimmed text is shorter than $minLength
 * (default GENERATION_SUMMARY_MIN). Pure. (Requirement 4)
 */
function paragraph_helper_format_summary(string $summary, ?int $minLength = null): string { ... }

/**
 * Apply both formatters to $clean['body'] and $clean['summary'] and return $clean.
 * $formatter (test seam) is callable(array $clean): array and defaults to the two functions
 * above. Any Throwable from the formatter is caught, logged by exception class only, and
 * $clean is returned unchanged. This function never throws. (Requirements 5.6, 6.5)
 *
 * @param array<string,mixed> $clean
 * @return array<string,mixed>
 */
function paragraph_helper_apply(array $clean, ?callable $formatter = null): array { ... }
```

**Sentence splitting** (`paragraph_helper_split_sentences`). This implements the Glossary `Sentence_Boundary` exactly. Scan left to right. At each `.`, `!` or `?` (part 1):

1. Skip it if it is a Protected_Token period: the text ending at that period matches an entry of `PARAGRAPH_HELPER_PROTECTED_ABBREVIATIONS` case-insensitively and starts at a word start (start of text, or preceded by whitespace or an opening bracket/quote), or it sits between two digits (a decimal such as `3.5`). `U.S.` is protected as a whole, including its inner period.
2. Consume at most one closing quote or bracket (`"`, `'`, `”`, `’`, `)`, `]`) (part 2).
3. Require one or more whitespace characters (part 3), then a following character that is an uppercase letter (`\p{Lu}`), a digit (`\p{Nd}`), or an opening quote (`"`, `'`, `“`, `‘`) (part 4). If any part is missing, it is not a boundary: a lowercase letter after the period, a period at the very end of the text, or no whitespace after the period all mean no split.
4. At a boundary, the sentence ends after part 2 and the next sentence starts at part 4.

Rules are applied with offsets into the original string, so each sentence is an exact substring and the whitespace run between two sentences is known. This keeps every non-whitespace character in order (Requirement 3.6). The text after the last boundary (including a final sentence with no terminating punctuation) is the last sentence. Examples: `"Dr. Smith measured 3.5 units. It worked."` has 2 sentences. `"It works, e.g. in the U.S. today."` has 1. `"He said \"Stop.\" Then he left."` has 2.

**Body formatting algorithm** (`paragraph_helper_format_body`):

1. If the body matches the Paragraph_Break pattern `/\n[ \t]*\n/`, return it unchanged (Requirement 3.3).
2. Split into sentences. Let `n` be the count. If `n <= PARAGRAPH_HELPER_SHORT_BODY_MAX_SENTENCES`, return the body unchanged. A body without a Paragraph_Break is already a single paragraph (Requirement 3.4).
3. Choose paragraph sizes from `n mod 3`:
   - `n mod 3 = 0`: `n/3` paragraphs of 3.
   - `n mod 3 = 2`: `(n-2)/3` paragraphs of 3, then one of 2.
   - `n mod 3 = 1` (and `n >= 4`): `(n-4)/3` paragraphs of 3, then two of 2.

   Examples: 4 gives 2+2, 5 gives 3+2, 6 gives 3+3, 7 gives 3+2+2, 10 gives 3+3+2+2. Every paragraph has 2 or 3 sentences, and a lone last sentence is never merged into a 4-sentence paragraph (Requirements 3.2, 3.5).
4. Build the output from the original text. Inside a paragraph, sentences keep their original separating whitespace. At each paragraph break, the **whole original whitespace run** between the two sentences is replaced by `"\n\n"`. The original run has at least 1 character, so each break grows the text by at most 1 character (1 char becomes 2) and never shrinks it below the non-whitespace content.
5. Length guard: let `$max = $maxLength ?? GENERATION_BODY_MAX`. If `mb_strlen(result) > $max`, return the original body unchanged. Because growth is at most 1 character per break and a body has at most `ceil(n/2) - 1` breaks, this only triggers for a body within 1 to a few characters of the limit. The helper owns this check, so callers need no length logic and the saved Body never exceeds `GENERATION_BODY_MAX` when the validated input was within it (Requirement 3.10). `generator_validate_output` caps the Body at `GENERATION_BODY_MAX` before the helper runs, so the formatted Body always stays inside the cap.
6. The output contains a Paragraph_Break whenever step 4 ran, so a second application returns it unchanged at step 1 (Requirement 3.7). If step 5 returned the original, the second application repeats the same decision and returns the same value.

**Summary formatting algorithm** (`paragraph_helper_format_summary`):

1. Split into sentences.
2. If there are 2 or fewer, return the summary unchanged (Requirement 4.3).
3. Otherwise the candidate is the text from the start of sentence 1 to the end of sentence 2, taken as a prefix of the original string (so internal whitespace is preserved).
4. If `mb_strlen(candidate) < ($minLength ?? GENERATION_SUMMARY_MIN)`, return the original (Requirement 4.5).
5. Otherwise return the candidate. It is a prefix of the input, so it is never longer, and when the input is within `GENERATION_SUMMARY_MAX` the output is too (Requirement 4.6). The candidate has exactly 2 sentences, so a second application returns it unchanged.

**`paragraph_helper_apply`**:

```php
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
        error_log('paragraph_helper failure: ' . get_class($e));   // class only, never the text
    }
    return $clean;   // unchanged on failure
}
```

Both fields are assigned only after the formatter succeeds, so a failure never leaves a half-formatted pair.

### 3. `generator_generate()` changes (Requirement 5)

Add a trailing parameter `?callable $paragraphFormatter = null` to `generator_generate` (it follows `$ttsTransport`) and, in `api/lib/generator_service.php`, right after the successful `generator_validate_output` block, add:

```php
require_once __DIR__ . '/paragraph_helper.php';
$clean = paragraph_helper_apply($clean, $paragraphFormatter);
```

`api/explainers.php` keeps calling `generator_generate` with its existing arguments, so production never passes a formatter. The wrapper runs after `generator_validate_output` succeeds (Requirement 5.2), so validation still operates on the model's raw cleaned text. Narration, the draft insert, the 20-credit debit and the ledger row are unchanged code that now sees the formatted Body and Summary (Requirements 5.3, 5.4). No Gemini call is added (Requirement 5.5).

### 4. `collab_accept()` changes (Requirement 6)

Add a trailing parameter `?callable $paragraphFormatter = null` to `collab_accept` (after `$mailTransport`). In `api/lib/collab_service.php`, immediately after the existing `try { $clean = generator_validate_output(...); $scenesJson = ...; } catch (Throwable) { ... }` block and before `collab_make_narration`, add:

```php
require_once __DIR__ . '/paragraph_helper.php';
$clean = paragraph_helper_apply($clean, $paragraphFormatter);
```

`$scenesJson` is computed from `$clean['scenes']` only, which the helper does not touch. The step runs before narration, before `beginTransaction()`, before any wallet change and before any ledger write (Requirement 6.3). The settlement transaction inserts `$clean['summary']` and `$clean['body']`, so the saved `v2` is formatted (Requirement 6.1). If a similarity check is added by `collab-version-content-fix`, it must be placed after this step so it compares the formatted text that is saved (Requirement 6.2). No Gemini call is added (Requirement 6.4). Title and tags handling, generated-mode scene validation, the 50:50 settlement and the rest of the function are unchanged (Requirement 6.6). `api/collabs.php` keeps its existing call.

## Data Models

No schema changes, no migrations (Requirement 7.2). The constants in `paragraph_helper.php` are plain PHP constants. Rows written before this feature are never read back and reformatted: the helper only runs on freshly generated text in `generator_generate` and `collab_accept` (Requirement 7.1).

## Error Handling

| Condition | Response |
|---|---|
| `generator_validate_output` throws (unchanged) | `ApiError(502, ...)`, happens before the helper runs |
| Formatter throws any `Throwable`, or returns a non-array or non-string fields | `paragraph_helper_apply` catches it, logs the exception class only (no body or summary text), and returns `$clean` unchanged. Generation or accept continues with the unformatted validated text and the same credits and ledger rows |
| Formatted Body would exceed `GENERATION_BODY_MAX` | `paragraph_helper_format_body` returns the unformatted Body; no error |
| Helper succeeds | `$clean['body']` and `$clean['summary']` are replaced with the formatted strings before any later step reads them |

The built-in formatter is total over valid UTF-8 strings, so the catch is a defensive backstop. The `$paragraphFormatter` seam exists so that backstop is tested instead of left to code review.

## Testing Strategy

Test files, checked against the repository:

| File | Status | Use |
|---|---|---|
| `tests/ParagraphHelperTest.php` | new | Helper unit and property tests (Requirement 8.1). Requires `api/lib/generator_service.php` for `GENERATION_SUMMARY_MIN`, `GENERATION_SUMMARY_MAX` and `GENERATION_BODY_MAX` |
| `tests/GeminiExplainerPromptTest.php` | exists | Add assertions for `gemini_explainer_build_prompt` and `gemini_collab_prompt` wording. It currently has no test for `gemini_collab_prompt`, so add one |
| `tests/ExplainersGenerateEndpointTest.php` | exists | Generate-flow tests (it already has `funded()`, `okTransport()` and `geminiOutput()` helpers) |
| `tests/CollabAcceptParagraphsTest.php` | new | Collab-flow tests. There is no existing collab accept test, and `tests/CollabAcceptSimilarityTest.php` does not exist yet (it belongs to the unimplemented `collab-version-content-fix` spec), so this feature creates its own file |

- **Helper tests** (`tests/ParagraphHelperTest.php`):
  - Property: a Body with an injected Paragraph_Break is returned unchanged.
  - Property: for any generated unbroken Body of `n >= 4` sentences, every paragraph has 2 or 3 sentences and the sizes follow the rule in the algorithm (example table: 4 gives 2+2, 5 gives 3+2, 6 gives 3+3, 7 gives 3+2+2).
  - Property: a Short_Body (1 to 3 sentences) is returned unchanged with no blank line.
  - Property: removing all whitespace from input and output gives the same string. Idempotence for both format functions.
  - Property: for a Body within `GENERATION_BODY_MAX`, the output length is at most `GENERATION_BODY_MAX` and at most input length plus the number of breaks. Example: a Body of exactly `GENERATION_BODY_MAX` characters with single-space separators and enough sentences to need a break is returned unformatted.
  - Sentence boundary examples: lowercase after a period gives no split; closing quote then space then uppercase splits; a digit or opening quote after the space splits; `Dr.`, `e.g.`, `U.S.`, `3.5` never split; a period at the end of the text gives no extra empty sentence.
  - Summary examples: more than 2 sentences trims to exactly 2; 2 or fewer unchanged; a trim below `GENERATION_SUMMARY_MIN` returns the untrimmed summary.
  - Helper-failure seam (Requirements 5.6, 6.5): `paragraph_helper_apply($clean, fn () => throw new RuntimeException('boom'))` returns `$clean` unchanged. Also: a formatter that returns a bad shape returns `$clean` unchanged, and a formatter that succeeds replaces both fields.
- **Prompt tests** (`tests/GeminiExplainerPromptTest.php`, Requirement 8.2): both prompt outputs contain the "3 to 4 short paragraphs separated by a blank line" wording and "summary is at most 2 sentences", and the Body word range in `gemini_collab_prompt` equals the one in `gemini_explainer_build_prompt`. No existing test in `tests/` quotes the old wording ("in plain paragraphs", "one or two sentences"), so no existing assertion needs updating. Re-check with a search before finishing.
- **Generate-flow tests** (`tests/ExplainersGenerateEndpointTest.php`, Requirements 8.5, 8.7):
  - A fake text transport returns a long single-block Body and a 3-sentence Summary. Assert the saved draft's `body` has a Paragraph_Break, the saved `summary` has at most 2 sentences, the 20-credit debit and ledger row match the pre-feature baseline, and the text-transport call count is unchanged.
  - Same request through `generator_generate` with `$paragraphFormatter` set to a callable that throws. Assert the draft is saved with the unformatted Body and Summary, the response succeeds, 20 credits are charged, and the ledger row count is unchanged.
- **Collab-flow tests** (`tests/CollabAcceptParagraphsTest.php`, Requirements 8.5, 8.7): set up a pending request as the existing DB test traits allow, call `collab_accept` with a fake text transport returning an unformatted long Body. Assert the saved `v2` Body is paragraph-formatted, the Summary has at most 2 sentences, settlement amounts and ledger rows match the pre-feature behavior, and the Gemini call count is unchanged. A second test passes a throwing `$paragraphFormatter` and asserts `v2` is saved with the unformatted text and settlement is unchanged.
- All tests use a Fake_Transport; none call the real Gemini API or spend real credits (Requirement 8.6). Run the full suite once (`composer test`, no watch mode) at the end (Requirement 8.8).
- No `public/` files are touched, so no `?v=` bump is needed (Requirement 7.3).

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Splitting a long, unbroken Body produces paragraphs of exactly 2 or 3 sentences

For any Body string with no Paragraph_Break and `n >= 4` sentences, `paragraph_helper_format_body` SHALL return text (when it does not hit the length guard) whose paragraphs, split on Paragraph_Break, each contain 2 or 3 sentences. The paragraph sizes SHALL be: `n mod 3 = 0` gives all 3s; `n mod 3 = 2` gives 3s then one 2; `n mod 3 = 1` gives 3s then two 2s (so 4 gives 2+2, 5 gives 3+2, 6 gives 3+3, 7 gives 3+2+2). No paragraph has 1 or 4 sentences. The sentences of the output, in order, equal the sentences of the input.

**Validates: Requirements 3.2, 3.5**

### Property 2: A Body that already has a Paragraph_Break is returned unchanged

For any Body string containing at least one Paragraph_Break, `paragraph_helper_format_body` SHALL return that Body unchanged.

**Validates: Requirements 3.3**

### Property 3: A Short_Body is returned unchanged as a single Paragraph

For any Body string with fewer than 4 sentences and no Paragraph_Break, `paragraph_helper_format_body` SHALL return the Body unchanged, and the result SHALL contain no Paragraph_Break.

**Validates: Requirements 3.4**

### Property 4: Non-whitespace characters are preserved in order

For any Body string, removing all whitespace from the output of `paragraph_helper_format_body` SHALL equal removing all whitespace from the input.

**Validates: Requirements 3.6**

### Property 5: Paragraph formatting is idempotent

For any Body string, applying `paragraph_helper_format_body` to its own output SHALL return that same output unchanged.

**Validates: Requirements 3.7**

### Property 6: Only Sentence_Boundary positions split text

For any text, `paragraph_helper_split_sentences` SHALL split only at positions where a `.`, `!` or `?` (optionally followed by one closing quote or bracket) is followed by whitespace and then an uppercase letter, a digit or an opening quote. For any text containing a Protected_Token (a listed abbreviation or a decimal number) followed by whitespace and an uppercase letter, the split SHALL NOT occur at that token's period.

**Validates: Requirements 3.8, 4.4**

### Property 7: Summary trimming keeps exactly the first two sentences when it trims at all

For any Summary string with more than 2 sentences, `paragraph_helper_format_summary` SHALL return either the first 2 sentences or the untrimmed Summary (when the trimmed candidate is shorter than the minimum Summary length).

**Validates: Requirements 4.2, 4.5**

### Property 8: A Summary with at most two sentences is returned unchanged

For any Summary string with 2 or fewer sentences, `paragraph_helper_format_summary` SHALL return that Summary unchanged.

**Validates: Requirements 4.3**

### Property 9: Summary formatting never lengthens the input

For any Summary string, `paragraph_helper_format_summary` SHALL return a string whose length is less than or equal to the input's length.

**Validates: Requirements 4.6**

### Property 10: Summary formatting is idempotent

For any Summary string, applying `paragraph_helper_format_summary` to its own output (with the same minimum length) SHALL return that same output unchanged.

**Validates: Requirements 4.3, 4.5**

### Property 11: Body formatting stays within the maximum Body length

For any Body string of length at most `GENERATION_BODY_MAX`, `paragraph_helper_format_body` SHALL return a string of length at most `GENERATION_BODY_MAX`, and its length SHALL exceed the input length by at most the number of Paragraph_Breaks it added.

**Validates: Requirements 3.10**

### Property 12: A failing formatter leaves the validated text unchanged

For any validated `$clean` array and any formatter that throws or returns an invalid shape, `paragraph_helper_apply` SHALL NOT throw and SHALL return an array equal to `$clean`.

**Validates: Requirements 5.6, 6.5**
