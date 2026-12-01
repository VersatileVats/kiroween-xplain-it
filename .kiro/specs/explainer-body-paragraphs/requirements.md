# Requirements Document

## Introduction

Generated explainers currently tend to arrive with a body written as one long block of text and a summary that can run past two sentences. This feature makes new explainers easier to read. The generation prompts ask for a body of 3 to 4 short paragraphs and a summary of at most 2 sentences. A server-side helper then repairs a body that still comes back without paragraph breaks, and trims a summary that is longer than 2 sentences. The helper runs for both normal generation and the collab `v2` flow, adds no Gemini call, and charges no credits.

Out of scope: existing saved explainers (no migration, no viewer fallback), any change under `public/` (so no `?v=` bump), and any change to title, lens, tags, or scene rules. This feature supersedes the earlier "normal prompt stays unchanged" requirement, for the body and summary format instruction only.

## Glossary

- **Prompt_Builder**: The functions `gemini_explainer_build_prompt` (normal generation) and `gemini_collab_prompt` (collab `v2` generation) in `api/lib/gemini_explainer_prompt.php`.
- **Paragraph_Helper**: The new server-side helper in `api/lib/` that formats the body and the summary of a validated generation result.
- **Generator**: The generation flow in `api/lib/generator_service.php` (`generator_generate`) that validates the model output with `generator_validate_output` and saves a draft.
- **Collab_Flow**: The `collab_accept` flow in `api/lib/collab_service.php` that generates the `v2` content and then runs the similarity check and credit settlement.
- **Body**: The `body` text of an explainer version.
- **Summary**: The `summary` text of an explainer version.
- **Paragraph_Break**: A blank line in the Body, meaning two consecutive newline characters, optionally with spaces or tabs between them.
- **Paragraph**: A block of Body text separated from other blocks by a Paragraph_Break.
- **Sentence_Boundary**: A position made of four parts in order: (1) a `.`, `!`, or `?`; (2) optionally one closing quote or bracket (`"`, `'`, `”`, `’`, `)`, `]`); (3) one or more whitespace characters; (4) an uppercase letter, a digit, or an opening quote (`"`, `'`, `“`, `‘`). The sentence ends after part 2 and the next sentence starts at part 4. A period that belongs to a Protected_Token is never part 1 of a Sentence_Boundary.
- **Protected_Token**: A common abbreviation (`e.g.`, `i.e.`, `etc.`, `vs.`, `Mr.`, `Mrs.`, `Ms.`, `Dr.`, `Prof.`, `St.`, `approx.`, `U.S.`, matched case-insensitively) or a decimal number such as `3.5` (a digit, a period, then a digit). Its periods never end a sentence.
- **Short_Body**: A Body with fewer than 4 sentences after sentence detection.
- **Fake_Transport**: A test double passed in place of the real Gemini HTTP transport, so tests use no network and no credits.

## Requirements

### Requirement 1: Paragraphed body in the normal prompt

**User Story:** As a learner, I want the written body of a new explainer to be broken into short paragraphs, so that I can read it easily without the video.

#### Acceptance Criteria

1. THE Prompt_Builder SHALL instruct the model, in `gemini_explainer_build_prompt`, to write the Body as 3 to 4 short paragraphs separated by a blank line.
2. THE Prompt_Builder SHALL instruct the model, in `gemini_explainer_build_prompt`, that the paragraphs cover what the topic is, how it works, and a concrete example or why it matters.
3. THE Prompt_Builder SHALL keep the existing Body length instruction of 150 to 250 words in `gemini_explainer_build_prompt`.
4. THE Prompt_Builder SHALL instruct the model, in `gemini_explainer_build_prompt`, to write the Summary as at most 2 sentences.

### Requirement 2: Matching collab prompt

**User Story:** As a creator upgrading an explainer through a collab, I want the `v2` body and summary to follow the same format as a new explainer, so that both versions read consistently.

#### Acceptance Criteria

1. THE Prompt_Builder SHALL give `gemini_collab_prompt` the same Body instruction as `gemini_explainer_build_prompt`: 3 to 4 short paragraphs separated by a blank line, covering what the topic is, how it works, and a concrete example or why it matters.
2. THE Prompt_Builder SHALL give `gemini_collab_prompt` the same Summary instruction as `gemini_explainer_build_prompt`: at most 2 sentences.
3. THE Prompt_Builder SHALL keep the Body word range in `gemini_collab_prompt` equal to the Body word range in `gemini_explainer_build_prompt`.
4. WHEN `gemini_collab_prompt` quotes the current version, THE Prompt_Builder SHALL keep the existing delimiters and data-only treatment of the current version and the proposal.
5. THE Prompt_Builder SHALL leave the title, lens style, tags, scene count, scene timing, and scene theme instructions in both prompts unchanged.

### Requirement 3: Paragraph repair helper

**User Story:** As a learner, I want a body that the model returned as one block to still be shown in paragraphs, so that the format does not depend on the model following the prompt.

#### Acceptance Criteria

1. THE Paragraph_Helper SHALL accept the cleaned Body string and return the formatted Body string.
2. WHEN the cleaned Body contains no Paragraph_Break and is not a Short_Body, THE Paragraph_Helper SHALL split the Body at Sentence_Boundary positions into Paragraphs of 2 to 3 sentences each, joined by a single blank line.
3. WHEN the cleaned Body already contains at least one Paragraph_Break, THE Paragraph_Helper SHALL return the Body unchanged.
4. WHEN the cleaned Body is a Short_Body, THE Paragraph_Helper SHALL return the Body as a single Paragraph.
5. WHEN grouping the sentences of a Body in Paragraphs of 3 would leave a final Paragraph of one sentence (a remainder of 1), THE Paragraph_Helper SHALL instead make the last two Paragraphs 2 sentences each, so that every Paragraph has 2 or 3 sentences. For example, 4 sentences give 2+2, 5 give 3+2, 6 give 3+3, and 7 give 3+2+2.
6. THE Paragraph_Helper SHALL preserve every non-whitespace character of the Body in its original order.
7. THE Paragraph_Helper SHALL return the same output when applied to its own output.
8. IF a period belongs to a Protected_Token, THEN THE Paragraph_Helper SHALL NOT treat that period as a Sentence_Boundary.
9. THE Paragraph_Helper SHALL make no Gemini call, no network call, and no database call.
10. THE Paragraph_Helper SHALL return a Body no longer than the maximum Body length (`GENERATION_BODY_MAX`) whenever the input is within that length, and SHALL return the unformatted Body if formatting would exceed it.

### Requirement 4: Two-sentence summary cap

**User Story:** As a learner, I want the summary on a card and in the modal to stay short, so that I can scan it quickly.

#### Acceptance Criteria

1. THE Paragraph_Helper SHALL accept the cleaned Summary string and return the formatted Summary string.
2. WHEN the cleaned Summary contains more than 2 sentences, THE Paragraph_Helper SHALL return only the first 2 sentences, detected with the same Sentence_Boundary rules as the Body.
3. WHEN the cleaned Summary contains 2 sentences or fewer, THE Paragraph_Helper SHALL return the Summary unchanged.
4. IF a period in the Summary belongs to a Protected_Token, THEN THE Paragraph_Helper SHALL NOT treat that period as a Sentence_Boundary.
5. IF trimming leaves a Summary shorter than the minimum Summary length (`GENERATION_SUMMARY_MIN`), THEN THE Paragraph_Helper SHALL return the untrimmed Summary.
6. THE Paragraph_Helper SHALL return a Summary no longer than the maximum Summary length (`GENERATION_SUMMARY_MAX`) whenever the input is within that length.

### Requirement 5: Formatting in normal generation

**User Story:** As a learner, I want a new explainer's body to be formatted before it is saved, so that the saved draft is already readable.

#### Acceptance Criteria

1. WHEN the Generator has validated the model output, THE Generator SHALL apply the Paragraph_Helper to the Body and the Summary before saving the draft.
2. THE Generator SHALL apply the Paragraph_Helper after `generator_validate_output` succeeds, so that validation rules operate on the model's raw cleaned text.
3. WHEN the Paragraph_Helper changes the Body, THE Generator SHALL save the formatted Body in the `body` column of the draft version.
4. THE Generator SHALL charge the same 20-credit generation cost as before this feature and SHALL write the same ledger rows as before this feature.
5. THE Generator SHALL make the same number of Gemini calls as before this feature.
6. IF the Paragraph_Helper fails with an unexpected error, THEN THE Generator SHALL save the unformatted validated Body and Summary and continue the generation.

### Requirement 6: Formatting in the collab flow

**User Story:** As a creator accepting a collab, I want the `v2` body to be formatted the same way, so that upgraded explainers read like new ones.

#### Acceptance Criteria

1. WHEN the Collab_Flow has validated the generated `v2` content, THE Collab_Flow SHALL apply the Paragraph_Helper to the Body and the Summary before the similarity check.
2. THE Collab_Flow SHALL run the similarity check against the Body and Summary that the Paragraph_Helper returned.
3. THE Collab_Flow SHALL run credit settlement only after the Paragraph_Helper has run, with the same amounts and ledger rows as before this feature.
4. THE Collab_Flow SHALL make the same number of Gemini calls as before this feature.
5. IF the Paragraph_Helper fails with an unexpected error, THEN THE Collab_Flow SHALL continue with the unformatted validated Body and Summary.
6. THE Collab_Flow SHALL keep the existing behavior from the `collab-version-content-fix` spec, including that the explainer keeps its own title and tags and that scenes are validated in generated mode.

### Requirement 7: Existing data and frontend untouched

**User Story:** As a maintainer, I want existing data and the frontend left untouched, so that this change stays small and safe.

#### Acceptance Criteria

1. THE System SHALL leave the Body and Summary of explainers saved before this feature unchanged.
2. THE System SHALL add no database migration for this feature.
3. THE System SHALL add no file change under `public/` for this feature, so no `?v=` query string is bumped.
4. THE System SHALL leave title, lens, tag, and scene validation rules unchanged.

### Requirement 8: Cost-free automated tests

**User Story:** As a maintainer, I want automated tests for the new behavior that cost nothing to run, so that regressions are caught safely.

#### Acceptance Criteria

1. THE System SHALL provide a test file in `tests/` that mirrors the file name of the Paragraph_Helper file in `api/lib/`.
2. THE System SHALL provide tests for the Prompt_Builder that assert both `gemini_explainer_build_prompt` and `gemini_collab_prompt` contain the 3 to 4 paragraph Body instruction and the at-most-2-sentence Summary instruction.
3. THE System SHALL provide Paragraph_Helper tests for: a Body with a Paragraph_Break (unchanged), a long Body without a Paragraph_Break (split into Paragraphs of 2 to 3 sentences), a Short_Body (single Paragraph), a Body with abbreviations and decimals (no split inside them), idempotence, and preservation of non-whitespace characters.
4. THE System SHALL provide Summary tests for: more than 2 sentences (trimmed to 2), 2 sentences or fewer (unchanged), and a trim that would fall below the minimum length (unchanged).
5. THE System SHALL provide Generator and Collab_Flow tests that use a Fake_Transport and assert the saved Body is paragraph-formatted, the Summary has at most 2 sentences, the credit and ledger results match the results before this feature, and the Gemini call count is unchanged.
6. THE System SHALL run the tests using a Fake_Transport only, so no test calls the real Gemini API or spends real credits.
7. THE System SHALL provide tests in which the formatting step throws an error, for both the Generator and the Collab_Flow, and assert that the unformatted validated Body and Summary are saved, the request still succeeds, and credits and ledger rows match the results before this feature.
8. WHEN the full test suite runs, THE System SHALL pass all existing tests, including the `collab-version-content-fix` tests, after any assertions that depended on the old body and summary prompt wording are updated to the new wording.
