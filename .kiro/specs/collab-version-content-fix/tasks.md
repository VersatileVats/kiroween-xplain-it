# Implementation Plan: Collab Version Content Fix

## Overview

Fix the collab `v2` pipeline in PHP. First add the newline-preserving sanitizer and the rewritten collab prompt. Then add the pure helpers in `api/lib/similarity_service.php`. Then call them from `collab_accept` before the settlement transaction. Property tests use Eris (already in `require-dev`) and follow the existing `tests/` style. Integration tests drive `collab_accept` with the fake text and TTS transports, so no real Gemini call is made and no real credits are spent. No `public/` file changes, so no `?v=` bump is needed.

## Tasks

- [ ] 1. Add the newline-preserving sanitizer and rewrite the collab prompt
  - [ ] 1.1 Add `gemini_collab_sanitize_preserving_newlines()` to `api/lib/gemini_explainer_prompt.php`
    - Normalize `\r\n` and `\r` to `\n`, strip control characters except `\n`, remove `<<<` and `>>>`
    - Collapse runs of 3 or more newlines to one Paragraph_Break, collapse spaces and tabs, trim ends
    - Leave `gemini_explainer_sanitize()` and `gemini_explainer_build_prompt()` untouched
    - _Requirements: 1.1, 1.2, 1.3, 1.5_

  - [ ] 1.2 Update `gemini_collab_prompt()` to use the new sanitizer and new instructions
    - Use the new sanitizer for the V1 body only
    - Remove the "keep every sentence" and "tighten only" wording
    - Add instructions: rewrite the summary to reflect the proposal, at least one dedicated body paragraph with new content, V1 material may be cut, body returned as paragraphs separated by blank lines
    - Keep the title, lens and tags unchanged instruction, the 30-second script and scene count and timing limits, and the "at least one third of script sentences differ" instruction
    - _Requirements: 1.1, 1.4, 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7_

  - [ ]* 1.3 Write property test for paragraph break preservation
    - Extend `tests/GeminiExplainerPromptTest.php` (or add a sibling file) using Eris
    - **Property 1: Paragraph breaks survive collab sanitisation**
    - **Validates: Requirements 1.1**

  - [ ]* 1.4 Write property test for newline run collapsing
    - **Property 2: Runs of 3+ newlines collapse to exactly one Paragraph_Break**
    - **Validates: Requirements 1.3**

  - [ ]* 1.5 Write property test for control character removal
    - **Property 3: Control characters other than newline are removed**
    - **Validates: Requirements 1.2**

  - [ ]* 1.6 Write property test for the unchanged generation prompt
    - Compare `gemini_explainer_build_prompt($topic, $lens)` against a locally inlined copy of the pre-change prompt template, or fixed golden strings
    - **Property 4: Generation prompt is unaffected**
    - **Validates: Requirements 1.5**

  - [ ]* 1.7 Write unit tests for the collab prompt text
    - Assert the quoted body keeps its blank line
    - Assert the removed phrases are absent and the new required instructions are present
    - Assert the title/lens/tags, 30-second, scene limit and one-third-sentences instructions remain
    - _Requirements: 1.4, 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 5.2_

- [ ] 2. Implement the similarity helpers
  - [ ] 2.1 Create `api/lib/similarity_service.php`
    - Define constants `BODY_SIMILARITY_MAX = 0.90` and `SCRIPT_CHANGED_MIN_RATIO = 1 / 3`
    - Implement `similarity_normalize_text()`, `similarity_words()` and `similarity_sentences()` (lowercase, strip punctuation, collapse whitespace, split sentences on `.`, `!`, `?`)
    - Implement `similarity_body_score()` as Jaccard over word sets, returning 0.0 when the V1 body has no words
    - Implement `similarity_script_changed_ratio()` using exact normalized sentence matching, returning 1.0 when the V1 script has no sentences
    - Implement `similarity_check_candidate()` returning `ok`, `reason` (`summary_unchanged`, `body_too_similar`, `script_too_similar`) and `scores`; it never throws and never logs
    - Load the file from `tests/bootstrap.php` only if the bootstrap needs it, and use `require_once` from `collab_service.php`
    - _Requirements: 3.2, 3.3, 3.4, 3.9, 3.10, 3.11, 3.12_

  - [ ]* 2.2 Write property test for body similarity bounds
    - Create `tests/SimilarityServiceTest.php` using Eris
    - **Property 5: Body similarity score is bounded and symmetric under identical input**
    - **Validates: Requirements 3.3, 3.10, 3.11**

  - [ ]* 2.3 Write property test for empty V1 text
    - **Property 6: Empty V1 text is always treated as passed**
    - **Validates: Requirements 3.12**

  - [ ]* 2.4 Write property test for script changed ratio
    - **Property 7: Script changed ratio is bounded and zero for an unchanged script**
    - **Validates: Requirements 3.4, 3.10, 3.11**

  - [ ]* 2.5 Write property test for summary equality
    - **Property 8: Summary equality triggers rejection regardless of other fields**
    - **Validates: Requirements 3.2**

  - [ ]* 2.6 Write property test for the overall decision
    - **Property 9: Passing all three checks implies overall pass, and failing any implies overall rejection**
    - **Validates: Requirements 3.2, 3.3, 3.4, 3.9**

  - [ ]* 2.7 Write unit tests for the similarity helpers
    - Cover normalization and punctuation stripping, identical and disjoint text, empty V1 body and script
    - Cover one example per rejection reason and the all-pass case, including values exactly on each threshold
    - _Requirements: 3.2, 3.3, 3.4, 3.10, 3.11, 3.12, 5.1_

- [ ] 3. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [ ] 4. Wire the similarity check into `collab_accept`
  - [ ] 4.1 Update `collab_accept()` in `api/lib/collab_service.php`
    - Add `require_once __DIR__ . '/similarity_service.php'`
    - After `generator_validate_output` and before `beginTransaction()`, call `similarity_check_candidate()` with the candidate fields and the V1 `summary`, `body` and `video_script`
    - On failure, log `accept_rejected_similarity` on the `collab` channel and throw `ApiError(502, COLLAB_MSG_ACCEPT_INVALID)`
    - On pass, log `accept_similarity_passed`
    - Log context holds only the request id, rounded `body_similarity`, rounded `script_changed_ratio`, `summary_matched` and, on rejection, `failed_check`; no summary, body, script, proposal or email text
    - Do not change the settlement transaction, narration, or cost split
    - Confirm `COLLAB_MSG_ACCEPT_INVALID` states that nothing was charged and the request is still pending; adjust its wording only if it does not
    - _Requirements: 3.1, 3.5, 3.6, 3.7, 3.8, 3.9, 4.1, 4.2, 4.3_

  - [ ]* 4.2 Write integration tests for the `collab_accept` rejection path
    - Create `tests/CollabAcceptSimilarityTest.php` extending `CreditTestCase`, using the fake text transport and fake TTS transport
    - Fake text transport returns a near-duplicate of V1
    - Assert `ApiError` status 502 with `COLLAB_MSG_ACCEPT_INVALID`, no new version row, no ledger row, both wallets' `balance` and `frozen_balance` unchanged, and the request still `pending`
    - **Property 10: Rejection never starts the settlement transaction or changes wallets**
    - **Validates: Requirements 3.1, 3.5, 3.6, 3.7, 3.8**

  - [ ]* 4.3 Write integration test for the `collab_accept` acceptance path
    - Fake text transport returns a clearly different `v2`
    - Assert settlement proceeds with the existing 20-credit 50:50 split and the request is accepted
    - _Requirements: 3.9, 5.3, 5.4_

  - [ ]* 4.4 Write test for similarity log content
    - Capture `app_log` output or the log file during accept and reject cases
    - **Property 11: Similarity logs never carry free text**
    - **Validates: Requirements 4.1, 4.2, 4.3**

- [ ] 5. Final checkpoint - Ensure all tests pass
  - Run the full suite once (`composer test`, no watch mode) and confirm existing tests still pass
  - Ensure all tests pass, ask the user if questions arise.
  - _Requirements: 5.4, 5.5_

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP
- Each task references specific requirements for traceability
- All tests use the fake text and TTS transports; no real Gemini call is made
- The design lists Eris-style properties for Properties 1 to 9. Property 10 and 11 are checked with integration tests over a fixed fixture, since they need a database and a transport fake
- No `public/` files change, so Requirement 5.6 does not apply

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "2.1"] },
    { "id": 1, "tasks": ["1.2", "2.2", "2.3", "2.4", "2.5", "2.6", "2.7"] },
    { "id": 2, "tasks": ["1.3", "1.4", "1.5", "1.6", "1.7"] },
    { "id": 3, "tasks": ["3"] },
    { "id": 4, "tasks": ["4.1"] },
    { "id": 5, "tasks": ["4.2", "4.3", "4.4"] },
    { "id": 6, "tasks": ["5"] }
  ]
}
```
