# Requirements Document

## Introduction

This spec covers the first slice of **xplain it!**: the explainer catalog, search-first discovery, and the foundations that later specs build on. These foundations are demo users with a Creator and Collaborator persona switcher, a credit wallet, and an append-only credit ledger with transactional credit math.

Search combines direct string and tag matching in MySQL with AI relational matching through Gemini. Viewing existing explainers is free. Search never spends credits, and AI matching degrades to direct matching when Gemini is unavailable.

Out of scope, handled by later specs: explainer generation, Explain It Back grading, 50:50 collab escrow, and the Ghost Side Quest. The wallet and ledger are designed so those specs plug in without schema changes to existing tables.

MVP rules reserved for later specs and not implemented here:
- An open collab request can be accepted and fulfilled by a user acting as the Collaborator persona.
- The Ghost Side Quest awards bonus credits through a deterministic score-to-threshold rule inside a database transaction.

## Glossary

- **System**: The xplain it! web application, comprising the Frontend, the API, and the Database.
- **API**: The PHP 8.x JSON endpoints under `api/` (`search.php`, `explainers.php`, `credits.php`, and the operational `health.php`). Persona get and switch actions are hosted in `credits.php` as the identity and wallet domain.
- **Frontend**: The HTML, CSS, and JavaScript pages served from `public/`.
- **Database**: The MySQL database accessed through PDO prepared statements.
- **Explainer**: A catalog entry for one concept, identified by a title and a slug, owning one or more Explainer_Versions.
- **Explainer_Version**: One numbered, immutable version (`v1`, `v2`) of an Explainer, with a Lens, a summary, and body content.
- **Lens**: The explanation style of an Explainer_Version. Allowed values: `visual_analogy` (Visual Analogy), `eli12` (ELI12), `technical_deep_dive` (Technical Deep-Dive).
- **Tag**: A lowercase keyword label attached to an Explainer.
- **Published_Explainer**: An Explainer with status `published`. Only Published_Explainers appear in search and viewing.
- **User**: A demo account stored as a row in the `xit_users` table. There is no registration or OAuth.
- **Persona**: The role of a User. Allowed values: `creator`, `collaborator`.
- **Session**: A server-side PHP session that identifies the currently active User.
- **Persona_Switcher**: The Frontend control and API operation that changes the active User of the Session.
- **Wallet**: The per-User record holding the current credit balance as a non-negative integer.
- **Ledger**: The append-only `xit_credit_ledger` table recording every balance change as a signed integer amount with an entry type.
- **Ledger_Entry**: One row of the Ledger with user, signed amount, entry type, resulting balance, reference, and timestamp.
- **Entry_Type**: A string value classifying a Ledger_Entry, drawn from a registry in `api/lib/` that later specs extend. Initial values: `seed_grant`, `adjustment`.
- **Credit_Service**: The helper in `api/lib/` that performs all balance changes inside Database transactions.
- **Idempotency_Key**: A caller-supplied string unique per Wallet operation, used to reject duplicate application of the same operation.
- **Direct_Match**: A search result found by case-insensitive string matching of the query against Explainer titles, summaries, and Tags.
- **AI_Match**: A search result found by Gemini relational matching of the query against a bounded candidate list of Published_Explainers.
- **Gemini_Client**: The helper in `api/lib/` that calls the Gemini API server-side.
- **Search_Service**: The helper in `api/lib/` that runs Direct_Match, AI_Match, and merging.
- **Envelope**: The standard JSON response shape: `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`.
- **Hostinger_Host**: The Hostinger shared PHP and MySQL hosting target, where files are uploaded manually and SQL is imported through phpMyAdmin.
- **Web_Root**: The `public_html` directory of the Hostinger_Host, the only directory served over HTTP.
- **Private_Root**: The directory one level above the Web_Root on the Hostinger_Host, not served over HTTP.
- **Deny_Rules**: Apache `.htaccess` directives that return HTTP 403 for requests to a protected path.
- **Production_Bundle**: The set of files uploaded to the Hostinger_Host, containing no `vendor/` directory, no `tests/` directory, and no dev-only tooling.
- **Dev_Tooling**: Composer, Eris, PHPUnit, and Docker files used only for local development and testing.
- **Health_Endpoint**: The diagnostic endpoint `api/health.php`, an operational exception to the one-endpoint-per-domain placement rule in `structure.md`, because it serves deployment verification and belongs to no product domain.
- **Local_Dev_Environment**: A developer machine running PHP's built-in server (`php -S`) with a MySQL or MariaDB test database in Docker.
- **Config**: Server-side settings loaded from environment variables or an untracked local config file, including `GEMINI_API_KEY`, the text model ID, the narration model ID, and database credentials.

## Requirements

### Requirement 1: Database Schema and Seed Data

**User Story:** As a developer, I want an additive MySQL schema and seed data, so that later specs can extend the data model without rewriting it.

#### Acceptance Criteria

1. THE System SHALL provide `sql/schema.sql` defining the tables `xit_users`, `xit_wallets`, `xit_credit_ledger`, `xit_explainers`, `xit_explainer_versions`, and `xit_explainer_tags`.
2. THE System SHALL provide `sql/seed.sql` that inserts at least two demo Users (one with Persona `creator`, one with Persona `collaborator`), one Wallet per demo User, and at least eight Published_Explainers covering all three Lenses.
3. THE System SHALL express every schema change after the initial `schema.sql` as a new numbered migration file under `sql/` and not as SQL inside API endpoint files.
4. THE `xit_credit_ledger` table SHALL store Entry_Type as a string column and not as a database ENUM, so that later specs add Entry_Types without altering the table.
5. THE `xit_explainer_versions` table SHALL enforce a unique pair of explainer identifier and version number.
6. THE `xit_wallets` table SHALL enforce a CHECK constraint that the balance is greater than or equal to zero.
7. WHEN `seed.sql` is executed more than once against the same Database, THE System SHALL leave exactly one copy of each seeded row.
8. WHEN `seed.sql` seeds a demo Wallet, THE System SHALL also insert a matching `seed_grant` Ledger_Entry whose amount equals the seeded balance.

### Requirement 2: Configuration and Secret Handling

**User Story:** As a project owner, I want secrets and model IDs loaded only from server configuration, so that no credential leaks to the browser or to Git.

#### Acceptance Criteria

1. THE System SHALL load `GEMINI_API_KEY`, the text model ID, the narration model ID, and the Database credentials from Config.
2. THE System SHALL read each Gemini model ID from a single Config accessor in `api/lib/`, with defaults `gemini-3.5-flash-lite` for text and JSON generation and `gemini-3.8-flash-lite-tts` for narration.
3. THE System SHALL provide `.env.example` containing every Config key with placeholder values and no real secrets.
4. THE System SHALL list `.env` and `config.local.php` in `.gitignore`.
5. THE System SHALL keep `/.kiro/` tracked in Git and not list it in `.gitignore`.
6. THE Frontend SHALL contain no Gemini API key, no Database credential, and no direct call to the Gemini API or the Database.
7. IF a required Config key for the Database is missing, THEN THE API SHALL return HTTP 500 with an Envelope error that does not reveal the key value.

### Requirement 3: Standard JSON Envelope and HTTP Status Codes

**User Story:** As a frontend developer, I want every endpoint to answer in one consistent shape, so that client code handles responses uniformly.

#### Acceptance Criteria

1. WHEN an API endpoint succeeds, THE API SHALL respond with the Envelope `{ "ok": true, "data": ... }`, the header `Content-Type: application/json; charset=utf-8`, and HTTP status 200.
2. IF a request fails input validation, THEN THE API SHALL respond with HTTP 400 and the Envelope `{ "ok": false, "error": "<message>" }`.
3. IF a request requires an active User and the Session has none, THEN THE API SHALL respond with HTTP 401 and an Envelope error.
4. IF a requested resource does not exist, THEN THE API SHALL respond with HTTP 404 and an Envelope error.
5. IF a request uses an HTTP method not supported by the endpoint, THEN THE API SHALL respond with HTTP 405 and an Envelope error.
6. IF an operation would make a Wallet balance negative, THEN THE API SHALL respond with HTTP 409 and an Envelope error.
7. IF an unexpected server error occurs, THEN THE API SHALL respond with HTTP 500 and an Envelope error containing a generic message, and THE API SHALL record the detail in the server error log without including stack traces, SQL text, or secrets in the response.
8. THE API SHALL implement the Envelope and status mapping in one shared helper in `api/lib/` used by every endpoint.

### Requirement 4: Demo Users, Personas, and Persona Switcher

**User Story:** As a single tester, I want to switch between a Creator and a Collaborator in one click, so that I can verify multi-user flows without registration.

#### Acceptance Criteria

1. THE System SHALL store each User with an identifier, a display name, a Persona, and a creation timestamp in the `xit_users` table.
2. WHEN a request arrives with no active User in the Session, THE API SHALL treat the Session as unauthenticated for operations that require a User, and SHALL allow search and explainer viewing without a User.
3. WHEN a client sends a switch request to `api/credits.php` (HTTP POST, `action=switch`) naming an existing User identifier, THE API SHALL set that User as the active User of the Session and return the User's identifier, display name, Persona, and Wallet balance in the Envelope.
4. IF a switch request names a User identifier that does not exist, THEN THE API SHALL respond with HTTP 404 and an Envelope error and SHALL leave the active User unchanged.
5. IF a switch request has a missing or non-integer User identifier, THEN THE API SHALL respond with HTTP 400 and an Envelope error and SHALL leave the active User unchanged.
6. WHEN a client requests the list of demo Users from `api/credits.php` (HTTP GET, `action=users`), THE API SHALL return each User's identifier, display name, and Persona.
7. WHEN a client requests the current identity from `api/credits.php` (HTTP GET, `action=me`), THE API SHALL return the active User's identifier, display name, Persona, and Wallet balance, or `null` for the user when the Session has none.
8. WHEN a switch request succeeds, THE API SHALL regenerate the PHP session identifier.
9. THE API SHALL set the Session cookie with the HttpOnly and SameSite=Lax attributes.
10. THE Frontend SHALL show a Persona_Switcher on every page that lists the demo Users and switches the active User with one click.

### Requirement 5: Credit Wallet and Append-Only Ledger

**User Story:** As a learner, I want my credits tracked accurately and transparently, so that I can trust my balance and see where each credit came from.

#### Acceptance Criteria

1. THE Credit_Service SHALL provide an operation that applies a signed integer amount to one User's Wallet and appends one Ledger_Entry in the same Database transaction.
2. WHEN the Credit_Service applies an amount, THE Credit_Service SHALL lock the User's Wallet row with `SELECT ... FOR UPDATE` before reading the balance.
3. WHEN the Credit_Service applies an amount, THE Credit_Service SHALL store the resulting balance on the Ledger_Entry.
4. IF applying an amount would make the Wallet balance less than zero, THEN THE Credit_Service SHALL roll back the transaction, append no Ledger_Entry, leave the balance unchanged, and report an insufficient-credits error.
5. IF an amount is not a non-zero integer within the range -1,000,000 to 1,000,000, THEN THE Credit_Service SHALL reject the operation before opening a transaction.
6. IF an Entry_Type is not in the Entry_Type registry, THEN THE Credit_Service SHALL reject the operation before opening a transaction.
7. THE Credit_Service SHALL provide a registration function so that later specs add Entry_Types to the registry without modifying existing Entry_Types.
8. WHEN the Credit_Service receives an Idempotency_Key already recorded in the Ledger, THE Credit_Service SHALL return the original Ledger_Entry and leave the balance unchanged.
9. THE `xit_credit_ledger` table SHALL enforce uniqueness of the Idempotency_Key per User.
10. THE Credit_Service SHALL provide no operation that updates or deletes a Ledger_Entry.
11. THE Credit_Service SHALL provide a reconciliation function that returns, for a User, the Wallet balance and the sum of all Ledger_Entry amounts.
12. WHEN the Credit_Service rolls back a transaction for any reason, THE Credit_Service SHALL release the Wallet lock by ending the transaction and then rethrow or report the error.
13. THE Credit_Service SHALL perform all Wallet balance changes and no other code path SHALL modify the Wallet balance.

### Requirement 6: Credits Endpoint

**User Story:** As a learner, I want to see my balance and credit history, so that I know what I can spend and earn.

#### Acceptance Criteria

1. WHEN an authenticated client requests the balance from `api/credits.php`, THE API SHALL return the active User's current balance as an integer.
2. WHEN an authenticated client requests the ledger from `api/credits.php`, THE API SHALL return that User's Ledger_Entries ordered from newest to oldest, each with amount, Entry_Type, resulting balance, reference, and timestamp.
3. WHEN a ledger request includes `limit` and `offset` parameters, THE API SHALL return at most `limit` entries starting at `offset`, where `limit` is an integer from 1 to 100 and `offset` is an integer of at least 0.
4. WHEN a ledger request omits `limit`, THE API SHALL use a limit of 20.
5. IF `limit` or `offset` is not an integer within its allowed range, THEN THE API SHALL respond with HTTP 400 and an Envelope error.
6. IF the Session has no active User, THEN THE API SHALL respond with HTTP 401 on balance and ledger requests. The `xit_users` and `me` actions of Requirement 4 do not require an active User.
7. THE `api/credits.php` endpoint SHALL expose no operation that changes a balance in this spec. Its only state-changing action is the persona switch, which changes the Session and no Wallet.
8. THE API SHALL return only the active User's own Wallet and Ledger data.

### Requirement 7: Catalog Data Model and Versioning

**User Story:** As a learner, I want a catalog of versioned explainers in different styles, so that I can find an explanation that suits me and see earlier versions.

#### Acceptance Criteria

1. THE Database SHALL store each Explainer with an identifier, a unique slug, a title, a status, a creator User identifier, and timestamps.
2. THE Database SHALL store each Explainer_Version with an explainer identifier, a version number, a Lens, a summary, body content, an optional media path, and a creation timestamp.
3. THE Database SHALL restrict Lens values to `visual_analogy`, `eli12`, and `technical_deep_dive` through validation in `api/lib/` and a CHECK constraint.
4. THE Database SHALL store Tags as lowercase strings, each associated to one Explainer, with uniqueness per pair of Explainer and Tag.
5. WHEN a later version of an Explainer is added, THE System SHALL keep every earlier Explainer_Version unchanged and retrievable.
6. THE System SHALL define the latest version of an Explainer as the Explainer_Version with the highest version number.
7. THE System SHALL support Explainer status values `draft` and `published`, and SHALL expose only `published` Explainers through search and viewing.

### Requirement 8: Free Viewing of Explainers

**User Story:** As a learner, I want to open existing explainers without spending credits, so that I can learn for free before generating anything.

#### Acceptance Criteria

1. WHEN a client requests a Published_Explainer by slug or identifier from `api/explainers.php`, THE API SHALL return the title, Tags, Lens, summary, body content, and version number of its latest Explainer_Version, plus the list of all version numbers available.
2. WHEN a client requests a specific version number of a Published_Explainer, THE API SHALL return that Explainer_Version.
3. WHEN a client requests the catalog list from `api/explainers.php`, THE API SHALL return Published_Explainers with title, slug, Lens of the latest version, summary, and Tags, ordered by most recent creation first.
4. WHEN a catalog list request includes `lens`, THE API SHALL return only Published_Explainers whose latest version has that Lens.
5. WHEN a catalog list request includes `limit` and `offset`, THE API SHALL return at most `limit` items starting at `offset`, where `limit` is an integer from 1 to 50 (default 20) and `offset` is an integer of at least 0.
6. THE API SHALL serve explainer viewing requests without an active User and without any Ledger_Entry being created.
7. IF the requested Explainer does not exist or has status `draft`, THEN THE API SHALL respond with HTTP 404 and an Envelope error.
8. IF the requested version number does not exist for the Explainer, THEN THE API SHALL respond with HTTP 404 and an Envelope error.
9. IF `lens`, `limit`, `offset`, or the version number is invalid, THEN THE API SHALL respond with HTTP 400 and an Envelope error.
10. THE API SHALL expose no write operation on explainers in this spec.
11. THE Frontend SHALL render explainer body content as escaped text and SHALL NOT insert it as raw HTML.

### Requirement 9: Direct String and Tag Search

**User Story:** As a learner, I want fast keyword search over titles, summaries, and tags, so that I find existing explainers without spending credits.

#### Acceptance Criteria

1. WHEN a client sends a query to `api/search.php`, THE Search_Service SHALL normalize the query by trimming whitespace, collapsing internal whitespace runs to one space, and lowercasing.
2. WHEN the normalized query is valid, THE Search_Service SHALL return every Published_Explainer whose title, latest-version summary, or Tag contains the normalized query as a substring, compared case-insensitively.
3. WHEN the normalized query contains several words, THE Search_Service SHALL also return Published_Explainers where at least one word of at least 2 characters matches a Tag exactly.
4. THE Search_Service SHALL escape the SQL LIKE wildcard characters `%`, `_`, and `\` in the query before matching.
5. THE Search_Service SHALL execute all search SQL as PDO prepared statements with bound parameters.
6. THE Search_Service SHALL assign each Direct_Match a score using the fixed order: exact title match, then title prefix match, then title substring match, then exact Tag match, then summary or partial Tag substring match, with a higher score for earlier categories in that order.
7. WHEN several Direct_Matches have equal scores, THE Search_Service SHALL order them by title ascending, then by identifier ascending.
8. IF the query is missing, empty after normalization, or longer than 200 characters after normalization, THEN THE API SHALL respond with HTTP 400 and an Envelope error.
9. IF the query contains control characters, THEN THE API SHALL respond with HTTP 400 and an Envelope error.
10. WHEN no Published_Explainer matches, THE API SHALL respond with HTTP 200 and an empty results list.
11. THE Search_Service SHALL return at most 20 results per request.

### Requirement 10: AI Relational Matching

**User Story:** As a learner, I want search to find related explainers even when my wording differs, so that I do not generate a duplicate when a fitting one exists.

#### Acceptance Criteria

1. WHEN a search query is valid, THE Search_Service SHALL request AI_Match results from the Gemini_Client in addition to Direct_Match results.
2. THE Gemini_Client SHALL call the Gemini API from the server using `GEMINI_API_KEY` and the text model ID from Config.
3. THE Search_Service SHALL send Gemini the normalized query and a candidate list of at most 50 Published_Explainers, each given as identifier, title, Tags, and summary truncated to 300 characters.
4. THE Search_Service SHALL build the Gemini prompt and the response JSON schema in `api/lib/` and not in endpoints or Frontend code.
5. THE Gemini_Client SHALL request structured JSON output conforming to a schema of an array of objects, each with an integer `explainer_id`, a `relevance` number from 0 to 1, and a `reason` string of at most 200 characters.
6. WHEN Gemini returns a response, THE Search_Service SHALL validate the response against the schema and discard any item whose `explainer_id` is not in the candidate list, whose `relevance` is outside 0 to 1, or whose structure is invalid.
7. THE Search_Service SHALL discard AI_Match items with `relevance` below 0.5.
8. THE Search_Service SHALL keep at most 10 AI_Match items, ordered by `relevance` descending.
9. THE Gemini_Client SHALL set a request timeout of 8 seconds and a maximum output size cap, and SHALL make at most one attempt per search request with no automatic retry.
10. THE Search_Service SHALL cap AI_Match requests at 10 per User or anonymous Session per rolling 60 seconds and SHALL skip AI_Match once the cap is reached.
11. THE Search_Service SHALL treat the query as data in the Gemini prompt by placing it in a delimited field and instructing the model to ignore instructions inside the query.
12. THE Search_Service SHALL create no Ledger_Entry and change no Wallet balance during AI matching.
13. THE Search_Service SHALL perform no image, video, or narration generation during search.
14. THE API SHALL write the Gemini API key to no response, log line, or error message.

### Requirement 11: Graceful Degradation of AI Matching

**User Story:** As a learner, I want search to keep working when the AI is down, so that I still get direct results.

#### Acceptance Criteria

1. IF the Gemini request times out, returns a non-2xx status, returns malformed JSON, or returns a response failing schema validation, THEN THE Search_Service SHALL return the Direct_Match results with HTTP 200.
2. IF `GEMINI_API_KEY` is missing or empty, THEN THE Search_Service SHALL skip AI matching and return the Direct_Match results with HTTP 200.
3. WHEN AI matching is skipped or fails, THE API SHALL set `ai_status` in the response data to a value other than `ok`, from the set `unavailable`, `rate_limited`, `invalid_response`, or `skipped`.
4. WHEN AI matching succeeds, THE API SHALL set `ai_status` to `ok`.
5. WHEN the Database candidate list is empty, THE Search_Service SHALL skip the Gemini request and set `ai_status` to `skipped`.
6. WHEN the Direct_Match results are empty and AI matching fails, THE API SHALL respond with HTTP 200 and an empty results list with `ai_status` indicating the failure.
7. THE Search_Service SHALL log AI failures server-side with a failure category and no query text beyond 100 characters and no secrets.

### Requirement 12: Merging and Ranking of Direct and AI Results

**User Story:** As a learner, I want one clean ranked list, so that the best existing explainer appears first with no duplicates.

#### Acceptance Criteria

1. THE Search_Service SHALL merge Direct_Match and AI_Match results into one list containing each Explainer at most once.
2. WHEN an Explainer appears in both result sets, THE Search_Service SHALL mark it with `source` equal to `both`; otherwise THE Search_Service SHALL mark it `direct` or `ai`.
3. THE Search_Service SHALL order merged results by a combined score descending, where the combined score is computed by one pure function in `api/lib/` from the Direct_Match score category and the AI relevance value.
4. THE combined score function SHALL give an Explainer with `source` equal to `both` a score greater than or equal to the score it would have with either source alone.
5. WHEN several merged results have equal combined scores, THE Search_Service SHALL order them by title ascending, then by identifier ascending.
6. THE Search_Service SHALL return at most 20 merged results.
7. WHEN AI_Match items exist, THE Search_Service SHALL include the AI `reason` string on the corresponding result.
8. THE merge function SHALL be deterministic: identical inputs SHALL produce an identical ordered output.
9. WHEN the same query is searched twice against unchanged data and identical AI output, THE Search_Service SHALL return identical results.
10. THE API SHALL return, for each result, the explainer identifier, slug, title, Lens of the latest version, summary, Tags, `source`, and combined score.

### Requirement 13: Search Endpoint Contract

**User Story:** As a frontend developer, I want a clear search contract, so that the UI can render results and states reliably.

#### Acceptance Criteria

1. THE API SHALL accept search requests on `api/search.php` using HTTP GET with the query in parameter `q`.
2. WHEN a search succeeds, THE API SHALL return in the Envelope data the normalized query, the merged results list, the `ai_status` value, and a boolean `has_existing_match` that is true when the results list is non-empty.
3. THE API SHALL serve search without an active User.
4. THE API SHALL create no Ledger_Entry in any search request.
5. IF a request to `api/search.php` uses a method other than GET, THEN THE API SHALL respond with HTTP 405.
6. WHEN a search completes, THE API SHALL respond within 12 seconds including the Gemini timeout.

### Requirement 14: Minimal Frontend

**User Story:** As a learner, I want a clean page to search, switch personas, and see my credits, so that I can use the core flow immediately.

#### Acceptance Criteria

1. THE Frontend SHALL provide a search page in `public/` with a text input limited to 200 characters and a submit control.
2. WHEN the user submits a search, THE Frontend SHALL call `api/search.php` and render each result with title, Lens label, summary, Tags, and a source indicator.
3. WHEN a search returns no results, THE Frontend SHALL display a message that no existing explainer matched.
4. WHILE a search request is pending, THE Frontend SHALL display a loading indicator and disable the submit control.
5. IF a search request returns an Envelope error, THEN THE Frontend SHALL display the error message text.
6. WHEN `ai_status` is not `ok`, THE Frontend SHALL display a notice that smart matching was unavailable and only direct matches are shown.
7. WHEN the user selects a result, THE Frontend SHALL display the explainer detail loaded from `api/explainers.php`, including a version selector when more than one version exists.
8. THE Frontend SHALL display the active User's name, Persona, and credit balance on every page, and SHALL refresh them after each persona switch.
9. WHEN no active User exists, THE Frontend SHALL prompt the user to choose a demo persona and SHALL still allow search and viewing.
10. THE Frontend SHALL render all API-supplied text with escaping to prevent script injection.
11. THE Frontend SHALL communicate only with `api/*.php` endpoints.
12. THE Frontend SHALL show the credits ledger list for the active User with amount, Entry_Type, and timestamp.

### Requirement 15: Correctness Properties for Credit Math

**User Story:** As a maintainer, I want testable invariants for credit math, so that balances stay correct under any sequence of operations.

#### Acceptance Criteria

1. FOR ALL sequences of valid credit operations applied to a Wallet that starts at a non-negative balance, THE Credit_Service SHALL keep the Wallet balance greater than or equal to zero after every operation (non-negative invariant).
2. FOR ALL sequences of credit operations, including rejected ones, THE Credit_Service SHALL keep the Wallet balance equal to the sum of all Ledger_Entry amounts for that User (ledger-sum invariant).
3. FOR ALL operations rejected for insufficient credits, THE Credit_Service SHALL leave the Wallet balance and the Ledger row count unchanged (rejection atomicity).
4. FOR ALL operations applied twice with the same Idempotency_Key, THE Credit_Service SHALL produce the same balance and the same Ledger row count as applying the operation once (idempotence).
5. FOR ALL pairs of concurrent debit operations on one Wallet whose total exceeds the balance, THE Credit_Service SHALL commit at most the debits whose cumulative total does not exceed the balance (no double spend).
6. FOR ALL Ledger_Entries of one User ordered by creation, THE Credit_Service SHALL satisfy: the resulting balance of each entry equals the resulting balance of the previous entry plus its amount (running-balance consistency).
7. FOR ALL operations applying amount `a` then `-a` to a Wallet with sufficient balance, THE Credit_Service SHALL return the balance to its original value (round trip).
8. FOR ALL permutations of a set of credit-only operations, THE Credit_Service SHALL produce the same final balance (commutativity of credits).
9. FOR ALL amounts outside the allowed range, non-integer amounts, zero amounts, and unregistered Entry_Types, THE Credit_Service SHALL reject the operation with no balance or Ledger change (error conditions).

### Requirement 16: Correctness Properties for Validation and Search

**User Story:** As a maintainer, I want testable properties for validation, search, and merging, so that edge cases are caught automatically.

#### Acceptance Criteria

1. FOR ALL strings, THE query normalization function SHALL be idempotent: normalizing a normalized query yields the same string.
2. FOR ALL strings, THE LIKE-escape function SHALL produce output that, when used as a LIKE pattern, matches only strings containing the original text literally.
3. FOR ALL integers and non-integers supplied as `limit` or `offset`, THE validation helpers SHALL accept exactly the values within the ranges defined in Requirements 6, 8, and 9 and reject all others.
4. FOR ALL Gemini response payloads, THE Search_Service SHALL return only items whose `explainer_id` belongs to the candidate list and whose `relevance` lies in the range 0.5 to 1 (response filtering).
5. FOR ALL pairs of Direct_Match results and AI_Match results, THE merge function SHALL return a list with no duplicate explainer identifiers and length no greater than 20 (uniqueness and bound).
6. FOR ALL pairs of Direct_Match results and AI_Match results, THE merge function SHALL return the union of the explainer identifiers from both inputs, truncated only by the 20-item cap (completeness).
7. FOR ALL merge outputs, THE merge function SHALL return results sorted by combined score descending with ties broken by title and identifier (ordering).
8. FOR ALL Direct_Match inputs with empty AI input, THE merge function SHALL return the same ordering as direct scoring alone (degradation equivalence).
9. FOR ALL Gemini failure modes in the set timeout, non-2xx, malformed JSON, schema violation, and missing key, THE Search_Service SHALL return the same results list as a search with AI matching disabled (graceful degradation).
10. FOR ALL valid and invalid Lens values, THE Lens validation function SHALL accept exactly `visual_analogy`, `eli12`, and `technical_deep_dive`.
11. FOR ALL Envelope-building calls with a data value, decoding the produced JSON SHALL yield an object with `ok` true and the original data (round trip).

### Requirement 17: Extensibility for Later Specs

**User Story:** As a maintainer, I want the foundations to accept later features cleanly, so that generation, collab, grading, and the ghost quest do not require reworking the wallet or ledger.

#### Acceptance Criteria

1. THE Ledger SHALL include a nullable reference type column and a nullable reference identifier column so that later specs link Ledger_Entries to explainers, collabs, gradings, or quest runs.
2. THE Credit_Service SHALL accept an optional reference type and reference identifier on each operation and store them on the Ledger_Entry.
3. THE Credit_Service SHALL run inside a caller-supplied Database transaction when one is open, and SHALL open its own transaction otherwise, so that later specs compose several balance changes atomically.
4. THE Credit_Service SHALL support operations on a User other than the active User when called from server code, so that later specs settle transfers between a Creator and a Collaborator.
5. THE `xit_explainers` table SHALL include a nullable parent-explainer reference and a `status` column that accepts additional values added by later migrations, without altering existing rows.
6. THE System SHALL document the reserved MVP rules for later specs, namely collab fulfillment by the Collaborator persona and deterministic Ghost Side Quest bonus awards inside a Database transaction, in `sql/README.md` or the design document without implementing them in this spec.

### Requirement 18: Automated Tests

**User Story:** As a maintainer, I want automated tests in `tests/`, so that regressions in credit math, validation, and search are detected.

#### Acceptance Criteria

1. THE System SHALL provide tests under `tests/` that mirror the `api/lib/` files they cover, including the Credit_Service, validation helpers, Envelope helper, Search_Service, and merge function.
2. THE System SHALL provide property-based or randomized-input tests for each property listed in Requirements 15 and 16 that is a pure function of its inputs.
3. THE System SHALL test the Gemini_Client behavior using a mocked HTTP transport and no live Gemini calls.
4. THE System SHALL test Credit_Service concurrency and rollback properties against a MySQL test database.
5. WHEN the test suite runs, THE System SHALL make no network call to the Gemini API.

### Requirement 19: Hostinger Shared-Hosting Deployment Layout

**User Story:** As a project owner, I want to deploy by uploading files manually to Hostinger, so that the app runs on shared hosting without a build server or Composer.

#### Acceptance Criteria

1. THE System SHALL define a deployment mapping in which the contents of `public/` are uploaded to the Web_Root root, the `api/` directory is uploaded to `<Web_Root>/api/` so that endpoints are reachable at `/api/search.php`, `/api/explainers.php`, `/api/credits.php`, and `/api/health.php`, and `api/lib/` is uploaded to `<Web_Root>/api/lib/`.
2. THE System SHALL keep `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, Config files, and Dev_Tooling files outside the Production_Bundle.
3. THE System SHALL provide an `.htaccess` file in `api/lib/` that denies all HTTP access to that directory with Deny_Rules.
4. THE System SHALL provide a Web_Root `.htaccess` file whose Deny_Rules return HTTP 403 for requests to `.env`, `config.local.php`, `*.sql`, `*.md`, `composer.json`, `composer.lock`, `vendor/`, `tests/`, and `sql/`, so that the files stay protected if uploaded to the Web_Root by mistake.
5. THE System SHALL load Config in this order: real environment variables, then `.env` or `config.local.php` in the Private_Root, then `.env` or `config.local.php` in a fallback location inside `api/` that the Deny_Rules protect.
6. THE System SHALL place no secret, Config file, or Database credential under `public/` or `public/uploads/`.
7. IF no Config source supplies a required Database key, THEN THE API SHALL respond as defined in Requirement 2, acceptance criterion 7.
8. THE System SHALL require PHP 8.1 or later, the `pdo_mysql` extension, the `curl` extension, the `json` extension, and the `mbstring` extension on the Hostinger_Host.
9. THE Production_Bundle SHALL run without a `vendor/` directory and without autoloading from Composer, using only `require` statements of files in `api/lib/`.
10. THE System SHALL treat Composer, Eris, and PHPUnit as Dev_Tooling declared in `require-dev` only.
11. THE System SHALL place a `public/uploads/` directory in the Production_Bundle with an `.htaccess` that denies execution of PHP files in that directory.
12. THE System SHALL read the Database host from Config with a default of `localhost`, to match Hostinger_Host conventions.

### Requirement 20: phpMyAdmin-Compatible SQL Files

**User Story:** As a project owner, I want SQL files that import cleanly through phpMyAdmin on Hostinger, so that I can set up the database without command-line access.

#### Acceptance Criteria

1. THE `sql/schema.sql` file and every numbered migration file under `sql/` SHALL contain no `CREATE DATABASE` statement and no `USE` statement.
2. THE `sql/schema.sql` file, every migration file, and `sql/seed.sql` SHALL contain no `DELIMITER` directive, no stored procedure, no trigger, and no event.
3. THE `sql/schema.sql` file SHALL declare every table with `ENGINE=InnoDB`, `DEFAULT CHARSET=utf8mb4`, and an explicit utf8mb4 collation.
4. THE `sql/schema.sql` file SHALL create every table with `CREATE TABLE IF NOT EXISTS`, so that importing the file twice produces no error and no data loss.
5. WHEN a migration file adds a column, index, or constraint, THE migration file SHALL be re-runnable without error by using only statements supported by MySQL 8.0 and MariaDB 10.4 or later, with an existence check expressed in plain SQL and not in a stored procedure.
6. THE `sql/seed.sql` file SHALL insert each seeded row with `INSERT IGNORE` or `INSERT ... ON DUPLICATE KEY UPDATE` keyed on a unique column, so that importing the file twice leaves exactly one copy of each seeded row, as required by Requirement 1, acceptance criterion 7.
7. THE `sql/schema.sql` file SHALL use only syntax accepted by both MySQL 8.0 and MariaDB 10.4 or later, including enforcement of the CHECK constraints required by Requirements 1 and 7.
8. THE `sql/seed.sql` and `sql/schema.sql` files SHALL each be at most 2 MB, so that the files fit the phpMyAdmin default upload limit.
9. THE System SHALL provide an automated check in `tests/` that scans every file under `sql/` and fails when a file contains `CREATE DATABASE`, `USE `, `DELIMITER`, or a table definition lacking `IF NOT EXISTS`, `InnoDB`, or `utf8mb4`.
10. THE System SHALL provide an automated check that imports `schema.sql` and `seed.sql` twice in sequence into an empty local test database and asserts that the second import raises no error and leaves the row counts unchanged.

### Requirement 21: Health Diagnostic Endpoint

**User Story:** As a project owner, I want a diagnostic endpoint, so that I can verify a manual deployment worked and find misconfiguration without reading server logs.

#### Acceptance Criteria

1. WHEN a client sends an HTTP GET request to `api/health.php` and the Health_Endpoint is enabled, THE Health_Endpoint SHALL respond with HTTP 200 and an Envelope whose data contains the PHP version string, the availability of each required extension from Requirement 19 as a boolean, Database connectivity as a boolean, `public/uploads/` writability as a boolean, whether `GEMINI_API_KEY` is configured as a boolean, and Gemini reachability as one of `ok`, `unreachable`, `unauthorized`, `not_configured`, or `skipped`.
2. THE Health_Endpoint SHALL include a boolean `ready` in its data that is true only when the PHP version satisfies Requirement 19, every required extension is available, Database connectivity is true, and uploads writability is true.
3. THE Health_Endpoint SHALL return no secret, no Gemini API key value, no Database credential, no filesystem path, and no Database or Gemini error text in any response or log line.
4. THE Health_Endpoint SHALL build every response through the shared Envelope helper from Requirement 3.
5. THE Health_Endpoint SHALL perform the Gemini probe as one non-generative metadata request that does not invoke a text, image, video, or narration generation method, and that incurs no per-token charge.
6. THE Health_Endpoint SHALL send the Gemini probe with a timeout of 5 seconds, with no retry, and with the key supplied in a request header and not in the URL.
7. THE Health_Endpoint SHALL probe Gemini only when the request includes the query parameter `probe=gemini`, and SHALL otherwise set the Gemini reachability value to `skipped`.
8. THE Health_Endpoint SHALL cache the last Gemini probe result for 60 seconds and return the cached result for probe requests inside that window, so that repeated requests cause at most one Gemini request per 60 seconds.
9. THE Health_Endpoint SHALL create no Ledger_Entry and change no Wallet balance.
10. WHERE the Config key `HEALTH_ENABLED` is not set to a true value, THE Health_Endpoint SHALL respond with HTTP 404 and an Envelope error identical to the 404 response for an unknown endpoint, and SHALL run no check.
11. THE System SHALL set `HEALTH_ENABLED` to false in `.env.example`.
12. WHERE the Config key `HEALTH_TOKEN` is set, THE Health_Endpoint SHALL require a matching token in the `X-Health-Token` request header and SHALL respond with HTTP 403 and an Envelope error when the token is missing or does not match, comparing the values in constant time.
13. IF a request to `api/health.php` uses a method other than GET, THEN THE Health_Endpoint SHALL respond with HTTP 405 and an Envelope error.
14. THE System SHALL keep the Health_Endpoint self-contained in `api/health.php` plus helpers in `api/lib/`, so that deleting `api/health.php` removes the feature without affecting any other endpoint.
15. THE System SHALL document in `DEPLOY.md` that the Health_Endpoint is to be disabled or deleted after deployment verification.
16. THE System SHALL justify the Health_Endpoint as an operational exception to the one-endpoint-per-domain rule of `structure.md` in the design document.

### Requirement 22: Local Development and Test Environment

**User Story:** As a developer, I want a reproducible local setup, so that I can run the app and the full test suite before uploading to Hostinger.

#### Acceptance Criteria

1. THE System SHALL provide a Docker Compose file that starts a MySQL 8.0 or MariaDB 10.4 or later service for the Local_Dev_Environment with a development database, a separate test database, and credentials that appear only in `.env.example` placeholders or in the Compose file as non-secret local defaults.
2. THE System SHALL document in `README.md` how to start the Local_Dev_Environment web server with `php -S` serving `public/` with `api/` reachable at `/api/*.php`, using a router script when required.
3. THE System SHALL document that the Local_Dev_Environment requires PHP 8.1 or later with `pdo_mysql`, `curl`, `json`, and `mbstring` enabled, and SHALL provide a command that lists the missing extensions.
4. WHEN the test suite runs, THE System SHALL import `sql/schema.sql` and `sql/seed.sql` into the test database and run all tests against that database, as required by Requirement 18, acceptance criterion 4.
5. IF the test database is unreachable, THEN THE test suite SHALL fail with a message naming the missing connection setting and SHALL not skip the Credit_Service concurrency and rollback tests silently.
6. THE test suite SHALL refuse to run Database tests against a Database whose name does not end in `_test`.
7. WHERE `GEMINI_API_KEY` is present in the local Config, THE System SHALL provide an optional live-call test group that is excluded from the default test run and runs only when explicitly selected.
8. WHILE `GEMINI_API_KEY` is absent from the local Config, THE test suite SHALL run every Gemini-dependent test against a stubbed Gemini_Client transport and SHALL make no network call.
9. THE System SHALL provide one documented command that runs the default test suite, and one documented command that runs the optional live-call group.
10. THE System SHALL declare PHPUnit and Eris in `composer.json` under `require-dev` and SHALL commit `composer.json` and `composer.lock`.

### Requirement 23: Manual Deployment Guide

**User Story:** As a project owner, I want a step-by-step deployment guide, so that I can upload, import, and verify the app on Hostinger without guessing.

#### Acceptance Criteria

1. THE System SHALL provide `DEPLOY.md` at the repository root.
2. THE `DEPLOY.md` file SHALL list the prerequisites: a Hostinger_Host plan with PHP 8.1 or later, a created MySQL database with its user and password, and the required extensions from Requirement 19.
3. THE `DEPLOY.md` file SHALL give ordered steps for selecting the PHP version and enabling extensions in the Hostinger control panel.
4. THE `DEPLOY.md` file SHALL give ordered steps for importing `schema.sql`, then `seed.sql`, then each numbered migration in order, through phpMyAdmin, and SHALL state that re-importing is safe.
5. THE `DEPLOY.md` file SHALL give ordered steps for uploading the Production_Bundle through the Hostinger File Manager or FTP, with a table mapping each repository path to its destination on the Hostinger_Host.
6. THE `DEPLOY.md` file SHALL give ordered steps for creating the Config file in the Private_Root, listing every key from `.env.example`, and SHALL state that no real value is to be committed or placed under `public_html`.
7. THE `DEPLOY.md` file SHALL give ordered verification steps: open `/api/health.php` with `HEALTH_ENABLED` temporarily true, confirm `ready` is true, optionally confirm Gemini reachability with `?probe=gemini`, run a search at `/api/search.php?q=test`, and switch personas.
8. THE `DEPLOY.md` file SHALL give steps to confirm that Deny_Rules work by requesting `/api/lib/` files, `/.env`, and `/config.local.php` and observing HTTP 403 or 404.
9. THE `DEPLOY.md` file SHALL give a final step that disables or deletes the Health_Endpoint and removes `HEALTH_TOKEN` from any shared notes.
10. THE `DEPLOY.md` file SHALL include a troubleshooting section covering a blank page or HTTP 500, a Database connection failure, a missing PHP extension, a non-writable `uploads/` directory, and a Gemini reachability failure, each mapped to the corresponding Health_Endpoint field.
