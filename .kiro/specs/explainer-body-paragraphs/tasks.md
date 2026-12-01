# Implementation Plan: Explainer Body Paragraphs

## Overview

Implementation language: PHP 8.x. First update the two prompt builders, then add the pure `api/lib/paragraph_helper.php` with its `paragraph_helper_apply` wrapper, then wire the wrapper into `generator_generate` and `collab_accept` through an optional trailing `$paragraphFormatter` parameter. The repository has no `collab-version-content-fix` code or tests (no `similarity_service.php`, no similarity check in `collab_accept`, no `tests/CollabAcceptSimilarityTest.php`), so no task depends on them. All tests use fake transports, so no real Gemini call is made and no real credits are spent. No `public/` change, no migration, no `?v=` bump.

## Tasks

- [x] 1. Update the Body and Summary prompt instructions
  - [x] 1.1 Edit `gemini_explainer_build_prompt` and `gemini_collab_prompt` in `api/lib/gemini_explainer_prompt.php`
    - In both functions replace the body line with: body is a readable explanation of `{$bodyMin}` to `{$bodyMax}` words, written as 3 to 4 short paragraphs separated by a blank line (one says what the topic is, one explains how it works, one gives a concrete example or explains why it matters), and it must make sense without the video
    - In both functions replace the summary wording with "summary is at most 2 sentences", keeping the tags instruction on the same line (and the title wording in `gemini_explainer_build_prompt`)
    - Keep the body word range identical in both prompts, and leave title, lens, tags, scene count, scene timing, scene theme, delimiters and data-only handling of the quoted current version and proposal untouched
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 2.1, 2.2, 2.3, 2.4, 2.5_

  - [x]* 1.2 Update and add prompt tests in `tests/GeminiExplainerPromptTest.php`
    - Assert `gemini_explainer_build_prompt` contains the "3 to 4 short paragraphs separated by a blank line" wording and "summary is at most 2 sentences"
    - Add a new `gemini_collab_prompt` test (none exists today) asserting the same two instructions, that the body word range equals the one in `gemini_explainer_build_prompt`, and that the existing delimiters around the current version and proposal are still present
    - Search `tests/` for the old wording ("in plain paragraphs", "one or two sentences") and update any assertion that still quotes it
    - _Requirements: 8.2, 8.8_

- [x] 2. Create the paragraph helper
  - [x] 2.1 Create `api/lib/paragraph_helper.php` with constants and `paragraph_helper_split_sentences`
    - Do not `require` other files at load time; read `GENERATION_SUMMARY_MIN`, `GENERATION_SUMMARY_MAX` and `GENERATION_BODY_MAX` only inside function bodies, through nullable parameters that default to `null`
    - Define `PARAGRAPH_HELPER_SHORT_BODY_MAX_SENTENCES` (3), `PARAGRAPH_HELPER_SUMMARY_MAX_SENTENCES` (2) and `PARAGRAPH_HELPER_PROTECTED_ABBREVIATIONS` (`e.g.`, `i.e.`, `etc.`, `vs.`, `mr.`, `mrs.`, `ms.`, `dr.`, `prof.`, `st.`, `approx.`, `u.s.`)
    - Implement the Sentence_Boundary rule exactly: (1) `.`, `!` or `?`; (2) optionally one closing quote or bracket (`"`, `'`, `”`, `’`, `)`, `]`); (3) one or more whitespace characters; (4) an uppercase letter (`\p{Lu}`), a digit (`\p{Nd}`) or an opening quote (`"`, `'`, `“`, `‘`). The sentence ends after part 2 and the next one starts at part 4. No boundary when a lowercase letter follows, the period is at the end of the text, or no whitespace follows
    - Skip a period that belongs to a Protected_Token: an abbreviation matched case-insensitively at a word start (`U.S.` protected as a whole, including its inner period), or a period between two digits (a decimal such as `3.5`)
    - Use offsets into the original string so each sentence is an exact substring and the whitespace run between sentences is known; the text after the last boundary is the last sentence
    - Pure: no Gemini, network or database call
    - _Requirements: 3.8, 3.9, 4.4_

  - [x] 2.2 Implement `paragraph_helper_format_body($body, ?int $maxLength = null)`
    - Return the body unchanged when it matches the Paragraph_Break pattern `/\n[ \t]*\n/`
    - Return the body unchanged (a single Paragraph) when it is a Short_Body, meaning 3 sentences or fewer
    - Otherwise group sentences by `n mod 3`: 0 gives all 3s, 2 gives 3s then one 2, 1 gives 3s then two 2s (4 gives 2+2, 5 gives 3+2, 6 gives 3+3, 7 gives 3+2+2); never leave a paragraph of 1 or 4 sentences
    - At each paragraph break replace the whole original whitespace run between two sentences with `"\n\n"`; inside a paragraph keep the original separators
    - Length guard: if `mb_strlen(result) > ($maxLength ?? GENERATION_BODY_MAX)`, return the original body unformatted
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.9, 3.10_

  - [x] 2.3 Implement `paragraph_helper_format_summary($summary, ?int $minLength = null)`
    - Return the summary unchanged when it has 2 sentences or fewer
    - Otherwise take the prefix of the original string that ends at the end of sentence 2 (internal whitespace preserved) using the same Sentence_Boundary and Protected_Token rules as the body
    - If the prefix is shorter than `$minLength ?? GENERATION_SUMMARY_MIN`, return the untrimmed summary
    - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5, 4.6_

  - [x] 2.4 Implement the wrapper `paragraph_helper_apply(array $clean, ?callable $formatter = null): array`
    - Default `$formatter` runs `paragraph_helper_format_body` on `$clean['body']` and `paragraph_helper_format_summary` on `$clean['summary']` and returns both
    - Validate the formatter result is an array with string `body` and `summary`; otherwise treat it as a failure
    - Assign both fields only after the formatter succeeds, so a failure never leaves a half-formatted pair
    - Catch any `Throwable`, log the exception class only (never the text) with `error_log`, and return `$clean` unchanged; the function never throws
    - _Requirements: 5.6, 6.5_

  - [x]* 2.5 Write property test for Sentence_Boundary and Protected_Token rules in `tests/ParagraphHelperTest.php`
    - Require `api/lib/generator_service.php` (for the `GENERATION_*` constants) and `api/lib/paragraph_helper.php`
    - **Property 6: Only Sentence_Boundary positions split text**
    - Cover split after a closing quote, bracket, digit and opening quote; no split before a lowercase letter, at the end of the text or without whitespace; no split inside `Dr.`, `e.g.`, `U.S.` or `3.5`; no extra empty sentence for a final period
    - **Validates: Requirements 3.8, 4.4**

  - [x]* 2.6 Write property test for paragraph grouping
    - **Property 1: Splitting a long, unbroken Body produces paragraphs of exactly 2 or 3 sentences**
    - Generate unbroken bodies with `n >= 4` sentences and assert the sizes follow the 2+2 grouping rule (4 gives 2+2, 5 gives 3+2, 6 gives 3+3, 7 gives 3+2+2) and the output sentences equal the input sentences in order
    - **Validates: Requirements 3.2, 3.5**

  - [x]* 2.7 Write property test for bodies that already have a break
    - **Property 2: A Body that already has a Paragraph_Break is returned unchanged**
    - **Validates: Requirements 3.3**

  - [x]* 2.8 Write property test for short bodies
    - **Property 3: A Short_Body is returned unchanged as a single Paragraph**
    - **Validates: Requirements 3.4**

  - [x]* 2.9 Write property test for character preservation
    - **Property 4: Non-whitespace characters are preserved in order**
    - **Validates: Requirements 3.6**

  - [x]* 2.10 Write property test for body idempotence
    - **Property 5: Paragraph formatting is idempotent**
    - **Validates: Requirements 3.7**

  - [x]* 2.11 Write property test for summary trimming
    - **Property 7: Summary trimming keeps exactly the first two sentences when it trims at all**
    - **Validates: Requirements 4.2, 4.5**

  - [x]* 2.12 Write property test for short summaries
    - **Property 8: A Summary with at most two sentences is returned unchanged**
    - **Validates: Requirements 4.3**

  - [x]* 2.13 Write property test for summary length
    - **Property 9: Summary formatting never lengthens the input**
    - **Validates: Requirements 4.6**

  - [x]* 2.14 Write property test for summary idempotence
    - **Property 10: Summary formatting is idempotent**
    - **Validates: Requirements 4.3, 4.5**

  - [x]* 2.15 Write property test for the body-length fallback
    - **Property 11: Body formatting stays within the maximum Body length**
    - For bodies of length at most `GENERATION_BODY_MAX`, assert the output length is at most `GENERATION_BODY_MAX` and exceeds the input by at most the number of breaks added
    - Add an example: a body of exactly `GENERATION_BODY_MAX` characters with single-space separators and enough sentences to need a break is returned unformatted
    - **Validates: Requirements 3.10**

  - [x]* 2.16 Write property test for the formatter-throws fallback
    - **Property 12: A failing formatter leaves the validated text unchanged**
    - Assert `paragraph_helper_apply($clean, fn () => throw new RuntimeException('boom'))` does not throw and returns `$clean` unchanged; repeat for a formatter returning a non-array or non-string fields; assert a succeeding formatter replaces both fields
    - **Validates: Requirements 5.6, 6.5**

  - [x]* 2.17 Write example unit tests in `tests/ParagraphHelperTest.php`
    - Cover: body with a break (unchanged), long unbroken body (paragraphs of 2 to 3 sentences), Short_Body (single paragraph), abbreviations and decimals (no split inside them), summary over 2 sentences (trimmed to 2), summary of 2 or fewer (unchanged), and a trim that would fall below `GENERATION_SUMMARY_MIN` (unchanged)
    - _Requirements: 8.1, 8.3, 8.4_

- [x] 3. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 4. Wire the helper into normal generation
  - [x] 4.1 Update `generator_generate` in `api/lib/generator_service.php`
    - Add a trailing optional parameter `?callable $paragraphFormatter = null` after `$ttsTransport`
    - Right after `generator_validate_output` succeeds, `require_once __DIR__ . '/paragraph_helper.php'` and set `$clean = paragraph_helper_apply($clean, $paragraphFormatter);` before narration, the transaction and the draft insert
    - Leave `api/explainers.php` calling `generator_generate` with its existing arguments; leave the 20-credit cost, ledger rows and Gemini call count unchanged
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6_

  - [x]* 4.2 Add generate-flow tests in `tests/ExplainersGenerateEndpointTest.php`
    - Reuse `funded()`, `okTransport()` and `geminiOutput()`; the fake text transport returns a long single-block body and a 3-sentence summary
    - Assert the saved draft body has a Paragraph_Break, the saved summary has at most 2 sentences, the 20-credit debit and ledger row match the pre-feature baseline, and the text-transport call count is unchanged
    - Add a second test that passes a throwing `$paragraphFormatter` to `generator_generate` and asserts the draft is saved with the unformatted validated body and summary, the request still succeeds, 20 credits are charged, and the ledger rows match the baseline
    - _Requirements: 5.1, 5.3, 5.4, 5.5, 5.6, 8.5, 8.6, 8.7_

- [x] 5. Wire the helper into the collab flow
  - [x] 5.1 Update `collab_accept` in `api/lib/collab_service.php`
    - Add a trailing optional parameter `?callable $paragraphFormatter = null` after `$mailTransport`
    - Immediately after the `generator_validate_output` try/catch block and before `collab_make_narration`, `require_once __DIR__ . '/paragraph_helper.php'` and set `$clean = paragraph_helper_apply($clean, $paragraphFormatter);`
    - Do not touch `$scenesJson`, title and tag handling, generated-mode scene validation, the 50:50 settlement amounts or ledger rows; leave `api/collabs.php` calling `collab_accept` with its existing arguments
    - Do not add a similarity check (it does not exist in the repository); the formatting step simply runs before any later content use
    - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.5, 6.6_

  - [x]* 5.2 Create `tests/CollabAcceptParagraphsTest.php`
    - Set up a pending collab request using the existing DB test helpers; use a fake text transport (and fake TTS and mail transports) returning an unformatted long body and a 3-sentence summary
    - Assert the saved `v2` body is paragraph-formatted, the summary has at most 2 sentences, settlement amounts and ledger rows match the pre-feature behavior, and the Gemini call count is unchanged
    - Add a second test that passes a throwing `$paragraphFormatter` and asserts `v2` is saved with the unformatted validated body and summary, `collab_accept` still succeeds, and settlement amounts and ledger rows are unchanged
    - _Requirements: 6.1, 6.3, 6.4, 6.5, 8.5, 8.6, 8.7_

- [x] 6. Final checkpoint - Ensure all tests pass
  - Run the full suite once (`composer test`, no watch mode) and confirm all existing tests pass; confirm no file under `public/` and no migration was changed.
  - _Requirements: 7.1, 7.2, 7.3, 7.4, 8.8_

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Property tests validate the universal correctness properties in the design
- Every test uses a fake transport; none calls the real Gemini API or spends real credits
- Tests that call the format functions with default `null` arguments must first load `api/lib/generator_service.php`

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "2.1"] },
    { "id": 1, "tasks": ["1.2", "2.2"] },
    { "id": 2, "tasks": ["2.3"] },
    { "id": 3, "tasks": ["2.4"] },
    { "id": 4, "tasks": ["2.5"] },
    { "id": 5, "tasks": ["2.6"] },
    { "id": 6, "tasks": ["2.7"] },
    { "id": 7, "tasks": ["2.8"] },
    { "id": 8, "tasks": ["2.9"] },
    { "id": 9, "tasks": ["2.10"] },
    { "id": 10, "tasks": ["2.11"] },
    { "id": 11, "tasks": ["2.12"] },
    { "id": 12, "tasks": ["2.13"] },
    { "id": 13, "tasks": ["2.14"] },
    { "id": 14, "tasks": ["2.15"] },
    { "id": 15, "tasks": ["2.16"] },
    { "id": 16, "tasks": ["2.17"] },
    { "id": 17, "tasks": ["3"] },
    { "id": 18, "tasks": ["4.1", "5.1"] },
    { "id": 19, "tasks": ["4.2", "5.2"] },
    { "id": 20, "tasks": ["6"] }
  ]
}
```
