# Requirements Document

## Introduction

This is the second spec for **xplain it!**. It builds on `01-catalog-and-search` (catalog, search, wallet, ledger, sign-up and login) and delivers three things:

1. A scrolling landing intro above the catalog that explains what xplain it! is, how the credit and collaboration loop works, and why it was built.
2. A catalog that is never empty on first load, with one-click lens filters next to the "Try" keywords, and no "Smart matching unavailable" banner.
3. The 20-credit explainer generator: when a search finds nothing, a signed-in member can pick a lens, have the backend generate a `v1` explainer (script, summary, tags, optional narration audio), preview it, and publish it to the catalog. The 20 credits are debited atomically through the existing Credit_Service.

Out of scope, handled by later specs: collaboration requests and frozen credits, email, the collab panel, `v2` upgrades, the activity panel, the leaderboard and daily CRON, "Explain It Back", and the Side Quest. The landing page describes the collaboration loop in text only and offers no collaboration controls.

This spec supersedes these spec-01 items: 8.10 (no write operation on explainers), 14.6 (smart-matching notice), and 14.9 only where it conflicts with the new landing layout. All other spec-01 requirements stay in force.

## Glossary

- **System**: The xplain it! web application (Frontend, API, Database).
- **Guest**: A visitor with no active Session user.
- **Member**: A signed-in user with a Wallet.
- **Landing_Intro**: The static scrolling section above the catalog in `public/index.html`.
- **Catalog_Section**: The search box, Try keywords, Lens_Filter, and results area.
- **Lens**: One of the stored values `visual_analogy`, `eli12`, `technical_deep_dive`. Display labels in the Frontend are **Analogy** (`visual_analogy`), **Simple** (`eli12`), and **Deep Dive** (`technical_deep_dive`). Stored values do not change.
- **Lens_Filter**: The three toggle buttons that restrict listed explainers to one Lens.
- **Generation_Offer**: The call-to-action card shown when a search has no existing match.
- **Generation_Cost**: 20 credits, defined once as a constant in `api/lib/`.
- **Generator_Service**: The helper in `api/lib/` that validates a request, calls Gemini, and creates the draft and ledger debit.
- **Draft**: An Explainer with status `draft` and one Explainer_Version (`v1`), visible only to its creator.
- **Preview**: The Frontend view of a Draft before the creator approves it.
- **Publish**: Setting a Draft's status to `published` so it appears in the catalog and search.
- **Request_Id**: A client-generated random string identifying one generation click, used as the idempotency basis.
- **Narration**: A WAV audio file of the script, stored under `public/uploads/narration/` and referenced by the version's `media_path`.
- **Narration_Enabled**: The Config flag `NARRATION_ENABLED` is `true` and `GEMINI_API_KEY` is set.
- **Loader**: The full-page SVG overlay controlled by `showLoader(message)` and `hideLoader()` in `public/js/loader.js`.
- **Credit_Service, Ledger, Wallet, Envelope, Gemini_Client, Config**: As defined in spec 01.

## Requirements

### Requirement 1: Landing Intro

**User Story:** As a first-time visitor, I want a short, friendly intro, so that I understand what xplain it! is and how credits and collaboration work before I search.

#### Acceptance Criteria

1. THE Frontend SHALL render the Landing_Intro above the Catalog_Section on `public/index.html`.
2. THE Landing_Intro SHALL contain a headline and one-sentence description of what xplain it! is (community-owned 1-minute visual explainers).
3. THE Landing_Intro SHALL contain a "How it works" sequence covering, in order: search the catalog first for free; generate a new `v1` explainer for 20 credits when nothing matches; request collaboration on someone else's explainer by freezing 10 credits, with the 20-credit `v2` cost split 50:50 if the creator accepts; earn credits by contributing.
4. THE Landing_Intro SHALL state that new accounts receive 100 starter credits.
5. THE Landing_Intro SHALL contain a short "Why we built it" paragraph.
6. THE Landing_Intro SHALL label the collaboration step as coming soon and SHALL contain no collaboration, leaderboard, or side-quest controls.
7. THE Landing_Intro SHALL contain one call-to-action control that scrolls smoothly to the Catalog_Section search box and moves keyboard focus to the search input.
8. WHEN the user's system setting is `prefers-reduced-motion: reduce`, THE Frontend SHALL scroll without animation.
9. THE Landing_Intro SHALL use the existing Tactile Study-Zine styles (paper background, ink borders, hard shadows, amber/lime/coral/cyan accents, Bricolage Grotesque and JetBrains Mono) and SHALL stay readable at 360 px viewport width.
10. THE Landing_Intro SHALL be static HTML text with no API call, so it renders for Guests and when the API is down.

### Requirement 2: Default Catalog Load

**User Story:** As a visitor, I want to see explainers as soon as the page opens, so that the site never looks empty.

#### Acceptance Criteria

1. WHEN the page loads, THE Frontend SHALL request the catalog list from `api/explainers.php` (limit 20, newest first) and render it in the results area without any search.
2. THE Frontend SHALL render each catalog item with title, Lens label, summary, and Tags, using the same item layout as search results and without a source indicator.
3. WHEN the catalog request is pending, THE Frontend SHALL show a loading indicator in the results area.
4. IF the catalog request fails, THEN THE Frontend SHALL show the error message text and a "Try again" control.
5. WHEN the user submits a search, THE Frontend SHALL replace the catalog list with search results and SHALL label the area with the searched text.
6. WHEN the user clears the search input and submits, or selects a "Show all explainers" control, THE Frontend SHALL return to the default catalog list.
7. THE catalog load SHALL work for Guests and SHALL create no Ledger_Entry.

### Requirement 3: Lens Filter Next to Try Keywords

**User Story:** As a learner, I want to filter by explanation style in one click, so that I get the style I prefer.

#### Acceptance Criteria

1. THE Frontend SHALL show three Lens_Filter buttons labeled Simple, Analogy, and Deep Dive on the same row group as the "Try" keyword chips, directly under the search box.
2. WHEN a Lens_Filter button is selected, THE Frontend SHALL set `aria-pressed="true"` on it and `false` on the others, and SHALL show the selection visually.
3. WHEN the user selects the already-selected Lens_Filter button, THE Frontend SHALL clear the filter.
4. WHEN a Lens_Filter is selected and no search is active, THE Frontend SHALL request `api/explainers.php?lens=<value>` and render the result.
5. WHEN a Lens_Filter is selected and a search is active, THE Frontend SHALL request `api/search.php` with the same query and a `lens` parameter, and render the result.
6. THE `api/search.php` endpoint SHALL accept an optional `lens` parameter validated with the existing lens validator, and IF the value is invalid THEN THE API SHALL respond with HTTP 400.
7. WHEN `lens` is supplied, THE Search_Service SHALL return only merged results whose latest version has that Lens.
8. THE `api/search.php` response SHALL set `has_existing_match` from the unfiltered merged results, and SHALL include `total_matches` (the unfiltered count), so that a Lens_Filter never triggers a Generation_Offer by itself.
9. WHEN a filter leaves zero results but `total_matches` is above zero, THE Frontend SHALL show "No <lens label> explainer for this search. N in other styles." with a control to clear the filter.
10. WHEN a Try keyword is selected, THE Frontend SHALL keep the current Lens_Filter selection.
11. WHILE a request is pending, THE Frontend SHALL ignore responses from superseded requests, so the last user action wins.

### Requirement 4: Remove the Smart-Matching Banner

**User Story:** As a learner, I want direct search to feel clean and intentional, so that I am not shown a warning about optional AI matching.

#### Acceptance Criteria

1. THE Frontend SHALL NOT render the "Smart matching unavailable" notice or any equivalent notice for any `ai_status` value.
2. THE API SHALL keep returning `ai_status` in the search response, unchanged from spec 01.
3. THE Frontend SHALL keep rendering the existing source badge on search results.

### Requirement 5: Generation Offer When Nothing Matches

**User Story:** As a learner who found nothing, I want a clear option to create the explainer, so that I can fill the gap.

#### Acceptance Criteria

1. WHEN a search completes with `has_existing_match` equal to `false`, THE Frontend SHALL show the Generation_Offer below the "No existing explainer matched" message.
2. THE Generation_Offer SHALL show the searched topic, the text "Generate it for 20 credits", and one primary button.
3. THE Frontend SHALL NOT show the Generation_Offer on the default catalog list, on Lens_Filter results, or when `has_existing_match` is `true`.
4. WHILE the user is a Guest, THE Generation_Offer button SHALL be enabled and SHALL show a hint that signing in is required.
5. WHILE the user is a Member with a balance below 20, THE Generation_Offer button SHALL be disabled and SHALL show "You need 20 credits. You have N." where N is the current balance.
6. WHEN the Member's balance changes (event `auth:changed`), THE Frontend SHALL update the Generation_Offer state without a new search.
7. WHEN the search request failed (Envelope error), THE Frontend SHALL NOT show the Generation_Offer.

### Requirement 6: Guest Gate

**User Story:** As a guest, I want to be asked to sign in only when I try to spend credits, so that browsing stays frictionless.

#### Acceptance Criteria

1. WHEN a Guest selects the Generation_Offer button, THE Frontend SHALL open the existing Sign In / Join dialog via `Auth.requireMember`.
2. WHEN sign-in or sign-up succeeds from that dialog, THE Frontend SHALL continue to the generator panel for the same topic without a page reload and without a new search.
3. IF the Guest closes the dialog, THEN THE Frontend SHALL leave the page state unchanged.
4. THE API SHALL respond with HTTP 401 to any generate or publish request without an active Session user, regardless of what the Frontend does.

### Requirement 7: Generator Panel and Lens Choice

**User Story:** As a member, I want to choose the explanation style before I spend credits, so that I get what I want.

#### Acceptance Criteria

1. WHEN a Member with at least 20 credits selects the Generation_Offer button, THE Frontend SHALL open the generator panel in the results area.
2. THE generator panel SHALL show an editable topic field prefilled with the searched text (maximum 120 characters), three Lens options (Simple, Analogy, Deep Dive), the cost line "Costs 20 credits. Your balance: N.", and a "Generate" button.
3. THE generator panel SHALL preselect the active Lens_Filter, or Analogy when none is active.
4. THE Frontend SHALL validate the topic (non-empty after trimming, at most 120 characters) before sending, and SHALL show validation errors inline.
5. THE Frontend SHALL create one new Request_Id (at least 128 bits of randomness) per panel open and reuse it for retries of the same submission.
6. THE generator panel SHALL offer a "Cancel" control that closes the panel without any API call.

### Requirement 8: Generation Request and Loader

**User Story:** As a member, I want clear feedback while the explainer is being made, so that I know it is working.

#### Acceptance Criteria

1. WHEN the Member selects "Generate", THE Frontend SHALL call `showLoader` with a generating message, disable the Generate button, and send `POST api/explainers.php?action=generate` with `topic`, `lens`, and `request_id` as a JSON body.
2. WHEN the request finishes with success or error, THE Frontend SHALL call `hideLoader` in a `finally` path so the overlay never stays open.
3. IF the request fails, THEN THE Frontend SHALL show the Envelope error text in the generator panel, keep the topic and Lens, and re-enable the Generate button.
4. WHEN the request succeeds, THE Frontend SHALL refresh the Member's balance (`Auth.refresh()`) and show the Preview.
5. THE API SHALL read the user id only from the Session and SHALL accept only POST with a JSON body.
6. THE API SHALL validate before any Gemini call or Database write: `topic` is a string of 1 to 120 characters after trimming and whitespace collapsing with no control characters; `lens` is an allowed value; `request_id` matches `[A-Za-z0-9_-]{16,64}`.
7. IF validation fails, THEN THE API SHALL respond with HTTP 400 and an Envelope error.

### Requirement 9: Eligibility and Atomic 20-Credit Debit

**User Story:** As a member, I want my credits deducted exactly once and only for a successful result, so that I can trust my balance.

#### Acceptance Criteria

1. THE Generator_Service SHALL read the Wallet balance before calling Gemini, and IF the balance is below 20 THEN THE API SHALL respond with HTTP 409 and the message "You need 20 credits to generate an explainer", and SHALL make no Gemini call and no Database write.
2. WHEN Gemini returns a valid explainer, THE Generator_Service SHALL, inside one Database transaction, insert the Draft explainer, its `v1` Explainer_Version, and its Tags, and call `credit_apply` with amount -20, Entry_Type `explainer_generation`, reference type `explainer`, reference id equal to the Draft id, and idempotency key `generate:<request_id>`.
3. IF `credit_apply` reports insufficient credits at that point (the balance changed since the pre-check), THEN THE Generator_Service SHALL roll back the whole transaction, leave no Draft and no Ledger_Entry, delete any Narration file it wrote, and THE API SHALL respond with HTTP 409.
4. IF any step before or inside the transaction fails (validation of Gemini output, Gemini error, timeout, database error), THEN THE System SHALL leave the Wallet balance and Ledger unchanged.
5. THE System SHALL register the Entry_Type `explainer_generation` in `api/lib/entry_types.php` without changing existing types.
6. THE System SHALL define Generation_Cost (20) in exactly one constant in `api/lib/`, used by the pre-check, the debit, the API response, and the Frontend text (the Frontend receives it from the API's `me` or generate response, or uses one JS constant).
7. WHEN the same Member sends a generate request with a Request_Id that already has a Ledger_Entry with key `generate:<request_id>`, THE API SHALL return the existing Draft and the current balance, SHALL make no Gemini call, and SHALL create no second debit.
8. WHEN two generate requests from the same Member run concurrently and the balance covers only one, THE System SHALL commit exactly one debit and answer the other with HTTP 409.
9. THE Ledger_Entry created SHALL be visible in the Member's ledger drawer with amount -20 and type `explainer_generation`.
10. THE Credit_Service SHALL remain the only code path that changes a Wallet balance.

### Requirement 10: Gemini Generation of the `v1` Explainer

**User Story:** As a member, I want a short, accurate, structured explainer, so that I can publish something useful.

#### Acceptance Criteria

1. THE Generator_Service SHALL call the Gemini_Client text model from Config (default `gemini-3.5-flash-lite`) server-side, with one attempt and no automatic retry.
2. THE Generator_Service SHALL build the prompt and the response JSON schema in `api/lib/` and not in endpoints or Frontend code.
3. THE prompt SHALL place the topic in a delimited field, instruct the model to treat it as data and ignore instructions inside it, name the chosen Lens and its style, and target a script of about 150 words (one minute spoken).
4. THE response schema SHALL require an object with `title` (string), `summary` (string), `script` (string), and `tags` (array of strings).
5. THE Generator_Service SHALL validate the response: `title` 3 to 120 characters; `summary` 20 to 300 characters; `script` 200 to 1800 characters; `tags` 3 to 6 unique entries, each normalized to lowercase, matching `[a-z0-9][a-z0-9 -]{0,29}`; plain text only with no HTML tags.
6. IF validation of the Gemini response fails, THEN THE API SHALL respond with HTTP 502 and a generic message "Could not generate a valid explainer. You were not charged.", and SHALL log the failure category without the key.
7. IF `GEMINI_API_KEY` is missing, THEN THE API SHALL respond with HTTP 503 and the message "Generation is not available right now. You were not charged."
8. IF Gemini times out or returns a non-2xx status, THEN THE API SHALL respond with HTTP 502 or 503 with a message that states no charge was made.
9. THE Generator_Service SHALL use a request timeout suited to generation (default 25 seconds) and a response size cap, both defined as constants in `api/lib/`.
10. THE Generator_Service SHALL store the `script` in the version `body`, the `summary` in `summary`, and the chosen Lens in `lens`.
11. THE Generator_Service SHALL derive the slug from the generated title (lowercase, ASCII, hyphens, at most 100 characters) and append a short numeric suffix when the slug already exists.
12. IF the normalized topic equals an existing published explainer's title (case-insensitive), THEN THE API SHALL respond with HTTP 409 with a message that it already exists and the existing slug, before any Gemini call.
13. THE API SHALL cap generation requests at 3 per Member per rolling 60 seconds and respond with HTTP 429 when exceeded, before any Gemini call.

### Requirement 11: Narration Audio

**User Story:** As a learner, I want to hear the explainer, so that the 1-minute format works without reading.

#### Acceptance Criteria

1. WHILE Narration_Enabled is true, THE Generator_Service SHALL request narration of the validated script from the Gemini narration model in Config (default `gemini-3.8-flash-lite-tts`) in the same request, one attempt, no retry.
2. THE Generator_Service SHALL convert the returned PCM audio to a WAV file and store it under `public/uploads/narration/` with a random, unguessable filename, and set the version `media_path` to the relative path.
3. IF Narration_Enabled is false, or narration fails for any reason, THEN THE Generator_Service SHALL continue, set `media_path` to NULL, charge the same 20 credits, and the Preview SHALL show "No audio for this one".
4. THE Generator_Service SHALL reject narration output larger than 8 MB.
5. THE Frontend SHALL render an `<audio controls>` element in the Preview and in the explainer detail view when `media_path` is not null and starts with `uploads/`.
6. THE System SHALL serve narration files as static files with the correct audio type and SHALL NOT execute any file in `public/uploads/`.
7. THE `.env.example` SHALL include `NARRATION_ENABLED=false`.

### Requirement 12: Preview and Publish

**User Story:** As a member, I want to review the result and approve it before it goes public, so that I control what I publish.

#### Acceptance Criteria

1. WHEN generation succeeds, THE Frontend SHALL show the Preview with title, Lens label, `v1` tag, summary, Tags, script, optional audio player, the line "Spent 20 credits. Balance: N.", a "Publish to catalog" button, and a "Not now" control.
2. THE Frontend SHALL render all Preview text with `textContent`.
3. WHEN the Member selects "Publish to catalog", THE Frontend SHALL send `POST api/explainers.php?action=publish` with the Draft id and disable the button until the response arrives.
4. WHEN publish succeeds, THE Frontend SHALL show a success message, reload the catalog so the new explainer appears first, and open the published explainer in the detail view.
5. THE API SHALL publish only a Draft whose `creator_user_id` equals the Session user, set its status to `published`, and write no Ledger_Entry.
6. IF the id does not exist, is not a Draft owned by the Session user, THEN THE API SHALL respond with HTTP 404 without revealing whether another user owns it.
7. IF the Draft is already published and owned by the Session user, THEN THE API SHALL respond with HTTP 200 and the published explainer (idempotent).
8. WHEN a Draft is published, THE System SHALL make it appear in catalog list, search, and detail endpoints, and not before.
9. WHEN the Member selects "Not now", THE Frontend SHALL close the Preview, keep the Draft, and tell the Member it was saved and can be reviewed later.
10. THE API SHALL never expose a Draft through the public list, search, or detail endpoints, or to any Member other than its creator.

### Requirement 13: Resume an Unpublished Draft

**User Story:** As a member who closed the tab after paying, I want to find my draft again, so that I do not lose 20 credits.

#### Acceptance Criteria

1. WHEN a Member is signed in, THE Frontend SHALL request `GET api/explainers.php?action=my_draft` and, IF a Draft exists, show a notice "You have an unpublished draft: <title>" with a "Review" control that opens the Preview.
2. THE `my_draft` action SHALL return the Session user's most recently created Draft in full (title, lens, summary, body, tags, `media_path`, id), or `null`.
3. THE `my_draft` action SHALL return only the Session user's own Draft and SHALL respond with HTTP 401 without a Session user.
4. WHEN a Draft is published, THE Frontend SHALL remove the notice.

### Requirement 14: Security and Cost Guardrails

**User Story:** As the project owner, I want generation to be safe and cost-bounded, so that credits and API spend cannot be abused.

#### Acceptance Criteria

1. THE Frontend SHALL contain no Gemini key and SHALL call only `api/*.php`.
2. THE System SHALL NOT call Gemini for generation from any unauthenticated request, from any loop, or from any automatic retry.
3. THE API SHALL make at most one text call and one narration call per accepted generate request.
4. THE API SHALL write the Gemini key to no response, log line, or error message, and SHALL log topic text truncated to 100 characters.
5. THE API SHALL require `Content-Type: application/json` on generate and publish requests, and SHALL respond with HTTP 415 or 400 otherwise.
6. THE API SHALL return only the Member's own Wallet data and SHALL return no email address of any user.
7. THE Frontend SHALL render every API-supplied string with `textContent` or escaped output.

### Requirement 15: Schema, Config, Files, and Cache Busting

**User Story:** As a developer, I want the changes to fit the existing structure, so that deployment and later specs stay simple.

#### Acceptance Criteria

1. THE System SHALL make no change to `sql/schema.sql` table definitions unless a task proves one is needed, and SHALL put any schema change in a new numbered file under `sql/`.
2. THE System SHALL put generation logic, prompts, schemas, and narration/WAV helpers in `api/lib/` and extend `api/explainers.php` and `api/search.php` as thin endpoints, with no new endpoint file.
3. THE System SHALL add new Frontend scripts under `public/js/` (`landing.js`, `generator.js`) and styles to `public/css/styles.css`.
4. THE System SHALL bump the `?v=` query string by 0.1 in `public/index.html` for each changed stylesheet and script, and set new scripts to `?v=1`.
5. THE `scripts/make-bundle.php` and `deploy/bundle-manifest.json` SHALL include the new files, and `public/uploads/narration/` SHALL be created at runtime with permissions that do not allow execution.
6. THE `.env.example` SHALL document `NARRATION_ENABLED`, and no real secret SHALL be committed.

### Requirement 16: Correctness Properties

**User Story:** As a maintainer, I want testable invariants for generation, so that credit math and visibility rules hold under any input.

#### Acceptance Criteria

1. FOR ALL successful generations, THE System SHALL debit exactly 20 credits and create exactly one `explainer_generation` Ledger_Entry referencing the new Draft, and the Wallet balance SHALL equal the sum of Ledger_Entry amounts afterward.
2. FOR ALL failed generations (validation, Gemini failure, invalid output, narration failure is excluded because it does not fail generation), THE Wallet balance and Ledger row count SHALL be unchanged and no Draft SHALL exist.
3. FOR ALL Wallets with balance below 20, THE Generator_Service SHALL make no Gemini call and write no row.
4. FOR ALL Request_Ids applied twice by one Member, THE System SHALL produce the same balance, ledger row count, and Draft as applying once.
5. FOR ALL pairs of concurrent generate requests on one Wallet with a balance below 40, THE System SHALL commit at most one debit, and the balance SHALL never go negative.
6. FOR ALL Drafts, THE public list, search, and detail endpoints SHALL NOT return them until published.
7. FOR ALL publish calls by a user who is not the Draft's creator, THE System SHALL change nothing and respond with HTTP 404.
8. FOR ALL Gemini responses, THE validator SHALL accept a response only if it meets every rule in Requirement 10.5, and the accepted tags SHALL be unique, lowercase, and within length limits.
9. FOR ALL titles, THE slug function SHALL return a valid slug (`[a-z0-9-]`, at most 120 characters, not starting or ending with a hyphen) that does not collide with an existing slug.
10. FOR ALL lens values and queries, THE search `lens` filter SHALL return a subset of the unfiltered results, in the same relative order, all with that Lens, and `has_existing_match` SHALL be equal with and without the filter.
