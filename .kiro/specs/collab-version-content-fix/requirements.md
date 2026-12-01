# Requirements Document

## Introduction

When a creator accepts a collaboration request, `collab_accept` asks Gemini to build `v2` from `v1` and the requester's proposal. Today the collab prompt flattens `v1`'s body, contains contradictory wording ("keep every sentence", "tighten only") and has no server check, so `v2` can come back nearly identical to `v1`. This feature fixes the collab prompt and adds a server-side similarity check so that a `v2` which does not reflect the proposal is rejected before any credit moves. The normal generation prompt, the frontend, the settlement logic and the 20-credit cost split stay unchanged.

## Glossary

- **Collab_Prompt_Builder**: The code in `api/lib/gemini_explainer_prompt.php` that builds the Gemini prompt for a collab `v2`.
- **Generation_Prompt_Builder**: The code in `api/lib/gemini_explainer_prompt.php` that builds the prompt for a normal (non-collab) explainer generation.
- **Collab_Service**: The code in `api/lib/collab_service.php`, including `collab_accept`.
- **Similarity_Checker**: The helpers in a new file in `api/lib/` that compare a candidate `v2` with `v1`.
- **V1**: The current published version of the explainer that the collab upgrades.
- **Candidate**: The validated structured output Gemini returns for the proposed `v2`, before settlement.
- **Proposal**: The requester's "why" and "what should be expanded or corrected" text.
- **Paragraph_Break**: A blank line (two consecutive newline characters) between two paragraphs of text.
- **Body_Similarity**: The word-level similarity score between the Candidate body and the V1 body, from 0.0 (no shared words) to 1.0 (identical word sequence).
- **BODY_SIMILARITY_MAX**: The named constant for the highest Body_Similarity a Candidate may have. Its value is 0.90.
- **SCRIPT_CHANGED_MIN_RATIO**: The named constant for the lowest share of Candidate script sentences that must differ from V1 script sentences. Its value is one third.
- **Rejection**: The outcome in which `collab_accept` refuses the Candidate, saves no draft, charges, freezes and settles no credits, leaves the request pending, and returns HTTP 502.
- **Normalised_Text**: Text with letters lowercased and every run of whitespace collapsed to one space, with leading and trailing whitespace removed.
- **App_Log**: The `app_log` function in `api/lib/app_log.php`.

## Requirements

### Requirement 1: Preserve paragraphs in the collab prompt

**User Story:** As a creator accepting a collab, I want the collab prompt to show v1's paragraphs intact, so that the model keeps and extends the paragraph structure.

#### Acceptance Criteria

1. WHEN the Collab_Prompt_Builder quotes the V1 body, THE Collab_Prompt_Builder SHALL preserve each Paragraph_Break in the quoted text.
2. WHEN the Collab_Prompt_Builder quotes the V1 body, THE Collab_Prompt_Builder SHALL remove control characters other than newline characters.
3. WHEN the Collab_Prompt_Builder quotes the V1 body containing three or more consecutive newline characters, THE Collab_Prompt_Builder SHALL reduce the run to one Paragraph_Break.
4. THE Collab_Prompt_Builder SHALL instruct the model to return the body as paragraphs separated by Paragraph_Breaks.
5. THE Generation_Prompt_Builder SHALL produce the same prompt text as before this feature for every input.

### Requirement 2: Require new content in the collab prompt

**User Story:** As a requester, I want the collab prompt to demand real new content, so that v2 reflects what I proposed.

#### Acceptance Criteria

1. THE Collab_Prompt_Builder SHALL instruct the model to rewrite the summary so that it reflects what the Proposal added or corrected.
2. THE Collab_Prompt_Builder SHALL instruct the model to include new content addressing the Proposal in at least one dedicated body paragraph.
3. THE Collab_Prompt_Builder SHALL instruct the model that V1 material may be cut to make room for the new content.
4. THE Collab_Prompt_Builder SHALL omit the instructions to keep every sentence of V1 and to only tighten wording.
5. THE Collab_Prompt_Builder SHALL instruct the model to keep the V1 title, lens and tags unchanged.
6. THE Collab_Prompt_Builder SHALL retain the existing 30-second script length limit and the existing scene count and timing limits.
7. THE Collab_Prompt_Builder SHALL retain the instruction that at least one third of the script sentences differ from the V1 script.

### Requirement 3: Reject near-duplicate versions

**User Story:** As a requester, I want the server to reject a v2 that barely differs from v1, so that the shared credits are not spent on a useless result.

#### Acceptance Criteria

1. WHEN Gemini output for a collab passes output validation, THE Collab_Service SHALL run the Similarity_Checker on the Candidate before starting the settlement transaction.
2. IF the Normalised_Text of the Candidate summary equals the Normalised_Text of the V1 summary, THEN THE Collab_Service SHALL perform a Rejection.
3. IF the Body_Similarity is greater than BODY_SIMILARITY_MAX, THEN THE Collab_Service SHALL perform a Rejection.
4. IF the share of Candidate script sentences that differ from every V1 script sentence is less than SCRIPT_CHANGED_MIN_RATIO, THEN THE Collab_Service SHALL perform a Rejection.
5. WHEN a Rejection occurs, THE Collab_Service SHALL return HTTP 502 with a message in the style of `COLLAB_MSG_ACCEPT_INVALID` that states nothing was charged and the request is still pending.
6. WHEN a Rejection occurs, THE Collab_Service SHALL save no draft and SHALL write no ledger row.
7. WHEN a Rejection occurs, THE Collab_Service SHALL leave `xit_wallets.balance` and `xit_wallets.frozen_balance` unchanged for the creator and the requester.
8. WHEN a Rejection occurs, THE Collab_Service SHALL leave the collab request in the pending state so that the creator can accept again.
9. WHEN the Candidate passes all three checks, THE Collab_Service SHALL continue with the existing settlement transaction.
10. THE Similarity_Checker SHALL define BODY_SIMILARITY_MAX and SCRIPT_CHANGED_MIN_RATIO as named constants.
11. THE Similarity_Checker SHALL compare sentences and words after Normalised_Text conversion and after removing punctuation.
12. IF the V1 body or the V1 script contains no words, THEN THE Similarity_Checker SHALL treat the corresponding check as passed.

### Requirement 4: Log similarity scores

**User Story:** As an operator, I want accepts and rejections logged with scores only, so that I can tune the thresholds without storing private text.

#### Acceptance Criteria

1. WHEN a Candidate passes the similarity checks, THE Collab_Service SHALL call App_Log on the `collab` channel with the collab request id, the Body_Similarity, the share of changed script sentences and whether the summary matched.
2. WHEN a Rejection occurs, THE Collab_Service SHALL call App_Log on the `collab` channel with the same fields and the check that failed.
3. THE Collab_Service SHALL exclude the Proposal text, the body text, the summary text, the script text and email addresses from every similarity App_Log call.

### Requirement 5: Offline tests and narrow scope

**User Story:** As a maintainer, I want the change verified offline and scoped narrowly, so that tests are free and existing behaviour stays intact.

#### Acceptance Criteria

1. THE test suite SHALL cover the Similarity_Checker in a file under `tests/` that mirrors the new `api/lib/` file name.
2. THE test suite SHALL cover the Collab_Prompt_Builder changes and the unchanged Generation_Prompt_Builder output.
3. THE test suite SHALL cover the `collab_accept` Rejection and acceptance paths using the fake text transport and the fake TTS transport.
4. THE test suite SHALL make no real Gemini call and SHALL spend no real credits.
5. WHEN the full test suite runs, THE existing tests SHALL pass.
6. IF a file under `public/` changes, THEN THE change SHALL bump the `?v=` query string of that file in `public/index.html` by 0.1.
