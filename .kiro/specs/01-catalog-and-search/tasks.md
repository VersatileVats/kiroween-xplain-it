# Implementation Plan: Catalog and Search

## Overview

Implementation language is PHP 8.x (PDO, MySQL), as specified in the design. The plan builds bottom-up: scaffolding and config, schema, pure helpers (validation, merge), the credit service, the Gemini client and search service, then thin endpoints and the plain HTML/CSS/JS frontend. Property tests use PHPUnit with Eris (minimum 100 iterations). Properties 1-9 run against a MySQL test database; Properties 10-28 are pure or use injected fakes and run in memory (Property 11 needs MySQL `LIKE`). No test makes a live Gemini call.

## Tasks

- [x] 1. Project scaffolding, config, envelope, and shared bootstrap
  - [x] 1.1 Create project scaffolding and test tooling
    - Add `.gitignore` listing `.env` and `config.local.php` (not `/.kiro/`)
    - Add `.env.example` with every Config key and placeholder values: `GEMINI_API_KEY`, `GEMINI_TEXT_MODEL`, `GEMINI_NARRATION_MODEL`, `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PORT`
    - Add `composer.json` (PHPUnit, `giorgiosironi/eris` as dev dependencies), `phpunit.xml`, and `tests/bootstrap.php`
    - Create empty directories `api/lib/`, `public/`, `public/uploads/`, `sql/`, `tests/`
    - _Requirements: 2.3, 2.4, 2.5, 18.1_

  - [x] 1.2 Implement `api/lib/config.php`
    - `config_get`, `config_require`, `config_gemini_text_model` (default `gemini-3.5-flash-lite`), `config_gemini_narration_model` (default `gemini-3.8-flash-lite-tts`), `config_gemini_api_key`
    - Read environment variables first, then untracked `config.local.php`, loaded once per request
    - Missing required keys throw an error that never includes the key value
    - _Requirements: 2.1, 2.2, 2.7_

  - [x] 1.3 Implement `api/lib/envelope.php` and `ApiError`
    - `envelope_success`, `envelope_error`, `envelope_require_user`, and a shared bootstrap/top-level handler mapping `ApiError` to its status and any other `Throwable` to a generic 500 (detail logged server-side only)
    - Set `Content-Type: application/json; charset=utf-8`
    - Support a testable mode that returns the encoded payload instead of echoing and exiting
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7, 3.8_

  - [x] 1.4 Implement `api/lib/db.php` and `api/lib/session.php`
    - `db()` creates a lazy shared PDO using `ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`, `FETCH_ASSOC`
    - Session helpers: `session_start_safe` (HttpOnly, SameSite=Lax), `session_get_user_id`, `session_set_user_id` (regenerates id), `session_clear_user`
    - _Requirements: 2.7, 4.8, 4.9_

  - [x] 1.5 Write property test for envelope round trip
    - **Property 19: Envelope success round trip**
    - **Validates: Requirements 16.11**
    - Also add example tests for each status mapping (400, 401, 404, 405, 409, 500) in `tests/EnvelopeTest.php`
    - _Requirements: 3.1, 3.2, 3.3, 3.4, 3.5, 3.6, 3.7_

- [x] 2. MySQL schema, seed data, and migration documentation
  - [x] 2.1 Write `sql/schema.sql`
    - Tables `xit_users`, `xit_wallets` (`CHECK (balance >= 0)`), `xit_credit_ledger` (string `entry_type`, nullable `reference_type`/`reference_id`, `UNIQUE (user_id, idempotency_key)`), `xit_explainers` (string `status`, nullable `parent_explainer_id`, unique slug), `xit_explainer_versions` (`UNIQUE (explainer_id, version_number)`, lens CHECK), `xit_explainer_tags` (`UNIQUE (explainer_id, tag)`)
    - Add the supporting `xit_ai_search_rate_limit` table
    - _Requirements: 1.1, 1.4, 1.5, 1.6, 5.9, 7.1, 7.2, 7.3, 7.4, 7.7, 10.10, 17.1, 17.5_

  - [x] 2.2 Write idempotent `sql/seed.sql`
    - At least two demo users (`creator`, `collaborator`), one wallet each, and a matching `seed_grant` ledger row whose amount equals the seeded balance
    - At least eight published explainers covering all three lenses, with tags, using upsert or natural-key existence checks so re-runs leave one copy
    - _Requirements: 1.2, 1.7, 1.8_

  - [x] 2.3 Write `sql/README.md`
    - Document the additive-migration rule (numbered migration files, no ad-hoc SQL in endpoints)
    - Document the reserved MVP rules for later specs: collab fulfillment by the Collaborator persona, and deterministic Ghost Side Quest bonus inside a transaction
    - _Requirements: 1.3, 17.6_

- [x] 3. Validation helpers
  - [x] 3.1 Implement `api/lib/validation.php`
    - `validate_limit_offset`, `validate_lens`, `validate_search_query`, `normalize_query`, `like_escape`
    - Query rules: required, at most 200 characters after normalization, no control characters
    - Strict integer handling: reject floats, non-numeric strings, booleans, null (except when absent and a default applies)
    - _Requirements: 6.3, 6.4, 6.5, 7.3, 8.5, 8.9, 9.1, 9.4, 9.8, 9.9_

  - [x] 3.2 Write property test for query normalization
    - **Property 10: Query normalization is idempotent**
    - **Validates: Requirements 16.1**
    - File: `tests/ValidationNormalizeTest.php`

  - [x] 3.3 Write property test for LIKE escaping
    - **Property 11: LIKE-escaping preserves literal matching**
    - **Validates: Requirements 16.2**
    - File: `tests/ValidationLikeEscapeTest.php` (uses a MySQL test database for the `LIKE` comparison)

  - [x] 3.4 Write property test for limit/offset validators
    - **Property 12: Limit/offset validators accept exactly the documented ranges**
    - **Validates: Requirements 16.3**
    - File: `tests/ValidationLimitOffsetTest.php`

  - [x] 3.5 Write property test for lens validator
    - **Property 18: Lens validator accepts exactly the three defined values**
    - **Validates: Requirements 16.10**
    - File: `tests/ValidationLensTest.php`; add boundary example tests (0, 1, 100, 101, 1.5, "20", null)

- [x] 4. Credit service and entry-type registry
  - [x] 4.1 Implement `api/lib/entry_types.php`
    - `entry_type_register`, `entry_type_is_registered`, `entry_type_all`
    - Register `seed_grant` and `adjustment` at bootstrap
    - _Requirements: 5.6, 5.7_

  - [x] 4.2 Implement `api/lib/credit_service.php`
    - `credit_apply` validates amount (non-zero integer in -1,000,000..1,000,000) and entry type before opening any transaction
    - Open a transaction only if none is open; `SELECT ... FOR UPDATE` on the wallet; reject negative results with `InsufficientCreditsError` (409) and roll back only when owning the transaction
    - Insert-or-fetch idempotency using the `(user_id, idempotency_key)` unique index
    - Store resulting balance and optional reference type/id; work for any user id
    - `credit_reconcile` returns balance and ledger sum
    - Provide no update or delete operation on ledger rows; this is the only code path writing `xit_wallets.balance`
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5, 5.6, 5.8, 5.9, 5.10, 5.11, 5.12, 5.13, 17.2, 17.3, 17.4_

  - [x] 4.3 Write property test for non-negative wallet invariant
    - **Property 1: Non-negative wallet invariant**
    - **Validates: Requirements 15.1**
    - File: `tests/CreditServiceProperty1Test.php` (MySQL test DB, transaction-wrapped)

  - [x] 4.4 Write property test for ledger-sum invariant
    - **Property 2: Ledger-sum invariant**
    - **Validates: Requirements 15.2**
    - File: `tests/CreditServiceProperty2Test.php`

  - [x] 4.5 Write property test for rejection atomicity
    - **Property 3: Rejection atomicity**
    - **Validates: Requirements 15.3**
    - File: `tests/CreditServiceProperty3Test.php`

  - [x] 4.6 Write property test for idempotent replay
    - **Property 4: Idempotent replay**
    - **Validates: Requirements 15.4**
    - File: `tests/CreditServiceProperty4Test.php`

  - [x] 4.7 Write concurrency test for no double spend
    - **Property 5: No double spend under concurrent debits**
    - **Validates: Requirements 15.5**
    - File: `tests/CreditConcurrencyTest.php` using multiple PDO connections against a real MySQL test database

  - [x] 4.8 Write property test for running-balance consistency
    - **Property 6: Running-balance consistency**
    - **Validates: Requirements 15.6**
    - File: `tests/CreditServiceProperty6Test.php`

  - [x] 4.9 Write property test for apply/reverse round trip
    - **Property 7: Apply/reverse round trip**
    - **Validates: Requirements 15.7**
    - File: `tests/CreditServiceProperty7Test.php`

  - [x] 4.10 Write property test for commutativity of credits
    - **Property 8: Commutativity of credit-only operations**
    - **Validates: Requirements 15.8**
    - File: `tests/CreditServiceProperty8Test.php`

  - [x] 4.11 Write property test for invalid operation rejection
    - **Property 9: Invalid operations are rejected without side effects**
    - **Validates: Requirements 15.9**
    - File: `tests/CreditServiceProperty9Test.php`; assert no transaction was opened

  - [x] 4.12 Write unit tests for credit service
    - Happy path, 409 rejection, reference-column storage, nested-transaction composition, operation on a non-active user, reconcile
    - File: `tests/CreditServiceTest.php`
    - _Requirements: 5.1, 5.4, 5.11, 17.2, 17.3, 17.4_

- [x] 5. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 6. Merge and combined score
  - [x] 6.1 Implement `api/lib/merge.php`
    - `combined_score(?int $directCategory, ?float $aiRelevance)`: `category/5.0` + `relevance` + `0.01` when both present
    - `merge_results`: union by explainer id (tolerating duplicate ids within an input), `source` of `direct`/`ai`/`both`, carry AI `reason`, sort by `(combined_score desc, title asc, id asc)`, cap at 20; pure and deterministic
    - Result items carry id, slug, title, lens, summary, tags, `source`, combined score
    - _Requirements: 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.8, 12.10_

  - [x] 6.2 Write property test for merge union and cap
    - **Property 14: Merge output is a duplicate-free, capped union of its inputs**
    - **Validates: Requirements 16.5, 16.6, 12.1, 12.6**
    - File: `tests/MergeUnionTest.php`

  - [x] 6.3 Write property test for merge ordering
    - **Property 15: Merge output is sorted by combined score with a deterministic tiebreak**
    - **Validates: Requirements 16.7, 12.3, 12.5**
    - File: `tests/MergeOrderingTest.php`

  - [x] 6.4 Write property test for direct-only degradation equivalence
    - **Property 16: Direct-only merge matches direct-only ordering**
    - **Validates: Requirements 16.8**
    - File: `tests/MergeDirectOnlyTest.php`

  - [x] 6.5 Write property test for both-source score monotonicity
    - **Property 20: Both-source items score at least as high as single-source items**
    - **Validates: Requirements 12.4**
    - File: `tests/MergeBothSourceTest.php`

- [x] 7. Gemini client
  - [x] 7.1 Implement `api/lib/gemini_search_schema.php` and `api/lib/gemini_search_prompt.php`
    - Response schema: array of `{explainer_id: integer, relevance: number 0..1, reason: string maxLength 200}`
    - Prompt builder puts the query in a delimited field and instructs the model to treat it as data and ignore embedded instructions
    - _Requirements: 10.4, 10.5, 10.11_

  - [x] 7.2 Implement `api/lib/gemini_client.php`
    - `gemini_search_match` returns `{ok, items, status}` with status in `ok|unavailable|rate_limited|invalid_response|skipped`
    - Skip with no HTTP call when API key empty or candidates empty
    - Model ID from `config_gemini_text_model()`; 8 second timeout; response size cap; single attempt, no retry
    - Injectable HTTP transport so tests can mock it
    - Filter items: drop ids not in candidate set, relevance outside 0..1, invalid structure; drop relevance below 0.5; sort by relevance desc; keep at most 10
    - Never log or return the API key; log failure category and query truncated to 100 characters
    - Make no image, video, or narration calls
    - _Requirements: 10.2, 10.3, 10.5, 10.6, 10.7, 10.8, 10.9, 10.13, 10.14, 11.1, 11.2, 11.5, 11.7_

  - [x] 7.3 Write property test for Gemini response filtering
    - **Property 13: Gemini response filtering keeps only valid, relevant, in-candidate items**
    - **Validates: Requirements 16.4, 10.6, 10.7**
    - File: `tests/GeminiClientFilterTest.php`

  - [x] 7.4 Write unit tests for Gemini client with mocked transport
    - Timeout, non-2xx, malformed JSON, schema violation, missing key, empty candidates; assert returned status and that no exception escapes and no live network call occurs
    - File: `tests/GeminiClientTest.php`
    - _Requirements: 10.9, 11.1, 11.2, 11.5, 18.3, 18.5_

- [x] 8. Search service
  - [x] 8.1 Implement `search_direct` in `api/lib/search_service.php`
    - One parameterized query over published explainers, latest version (highest `version_number`), and tags, using `like_escape`
    - Include exact-tag matching for words of at least 2 characters in multi-word queries
    - Score categories 5 exact title, 4 title prefix, 3 title substring, 2 exact tag, 1 summary/partial-tag substring; sort by `(score desc, title asc, id asc)`; cap at 20
    - _Requirements: 9.2, 9.3, 9.4, 9.5, 9.6, 9.7, 9.10, 9.11, 7.6, 7.7_

  - [x] 8.2 Implement `search_ai` and `search_run` in `api/lib/search_service.php`
    - Build candidate list (at most 50 published explainers: id, title, tags, summary truncated to 300 characters)
    - MySQL-backed rate limit of 10 AI requests per 60 seconds per user id or session id, returning `rate_limited` when exceeded
    - `search_run` composes direct, AI, and `merge_results`; returns `{query, results, ai_status, has_existing_match}`; on any AI failure returns the direct-only results
    - Create no ledger entry and change no wallet
    - _Requirements: 10.1, 10.3, 10.10, 10.12, 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 12.9, 13.2, 13.4_

  - [x] 8.3 Write property test for graceful degradation
    - **Property 17: Gemini failure modes degrade to direct-only results**
    - **Validates: Requirements 16.9, 11.1, 11.2**
    - File: `tests/SearchServiceDegradationTest.php` using a mocked transport

  - [x] 8.4 Write unit tests for search service
    - Empty and control-character query rejection, `ai_status` under each degradation mode, direct-match score ordering, LIKE wildcard literal handling, rate-limit cap, empty results with AI failure
    - File: `tests/SearchServiceTest.php`
    - _Requirements: 9.4, 9.6, 9.8, 9.9, 10.10, 11.3, 11.6, 18.5_

- [x] 9. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 10. API endpoints
  - [x] 10.1 Implement `api/credits.php`
    - Actions `balance` (GET), `ledger` (GET, limit 1-100 default 20, offset >= 0, newest first), `xit_users` (GET), `me` (GET, `null` user when none), `switch` (POST, validates integer id, 404 on unknown, regenerates session id)
    - 401 for balance/ledger without an active user; 405 for wrong methods; only the active user's data is returned
    - No action changes a wallet balance
    - _Requirements: 3.3, 3.5, 4.2, 4.3, 4.4, 4.5, 4.6, 4.7, 4.8, 6.1, 6.2, 6.3, 6.4, 6.5, 6.6, 6.7, 6.8_

  - [x] 10.2 Implement `api/explainers.php`
    - GET list with `lens`, `limit` (1-50, default 20), `offset`, newest first; GET detail by `slug` or `id` with optional `version`, returning latest version plus all version numbers
    - Published only; 404 for missing/draft explainer or version; 400 for invalid params; no user required; no write verbs; no ledger entries
    - _Requirements: 7.5, 7.6, 7.7, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.7, 8.8, 8.9, 8.10_

  - [x] 10.3 Implement `api/search.php`
    - GET only (405 otherwise), `q` parameter, validated via `validate_search_query`, delegates to `search_run`, no user required, no `credit_apply` call
    - _Requirements: 13.1, 13.2, 13.3, 13.4, 13.5, 13.6, 9.8, 9.9_

  - [x] 10.4 Write endpoint integration tests
    - Method dispatch (405), 400/401/404 paths, search without session, no ledger rows created by search or explainer viewing, persona switch leaves wallets unchanged
    - File: `tests/EndpointsTest.php`
    - _Requirements: 3.3, 3.4, 3.5, 4.4, 4.5, 6.7, 8.6, 13.4, 13.5_

- [x] 11. Frontend
  - [x] 11.1 Build page shell, `public/js/api.js`, and persona switcher
    - `public/index.html` and CSS; `api.js` fetch wrapper that expects the Envelope and surfaces `error` text
    - `persona.js` lists users, switches with one click, shows name, Persona, and balance on every page, refreshes after switch, and prompts to choose a persona when none is active
    - Render all API text via `textContent` or an escaping helper; no secrets or direct DB/Gemini calls
    - _Requirements: 2.6, 4.10, 14.8, 14.9, 14.10, 14.11_

  - [x] 11.2 Build search page and explainer detail view (`public/js/search.js`)
    - Search input limited to 200 characters, submit control disabled with a loading indicator while pending
    - Render results with title, Lens label, summary, tags, source indicator; empty-state message; error message display; notice when `ai_status` is not `ok`
    - Detail view loaded from `api/explainers.php` with a version selector when more than one version exists; body rendered as escaped text
    - _Requirements: 8.11, 14.1, 14.2, 14.3, 14.4, 14.5, 14.6, 14.7, 14.10, 14.11_

  - [x] 11.3 Build credits ledger widget (`public/js/ledger.js`)
    - Show the active user's ledger entries with amount, Entry_Type, and timestamp from `credits.php?action=ledger`; refresh after persona switch
    - _Requirements: 14.8, 14.10, 14.12_

- [x] 12. Checkpoint - Core catalog, credits, and search complete
  - Ensure all tests pass, ask the user if questions arise.

- [x] 13. Config resolution order and local development environment
  - [x] 13.1 Extend `api/lib/config.php` with `config_resolve` and add health keys
    - Add `config_resolve(string $key)`: environment variables first, then untracked `config.local.php` or `.env` in the Private_Root (one level above Web_Root), then the fallback file inside `api/`; first source defining the key wins, `null` only when none define it
    - Make the source list injectable so tests can pass fake source arrays
    - Route `config_get`, `config_require`, and the Gemini accessors through `config_resolve`; DB host defaults to `localhost`
    - Add `HEALTH_ENABLED` (set to `false`) and `HEALTH_TOKEN` (placeholder, empty) to `.env.example`
    - _Requirements: 2.1, 2.7, 19.5, 19.7, 19.12, 21.11_

  - [x] 13.2 Write property test for config resolution priority
    - **Property 21: Config resolution honors source priority**
    - **Validates: Requirements 19.5**
    - File: `tests/ConfigResolveTest.php` (in-memory, fake source arrays)

  - [x] 13.3 Add Docker Compose and local web-server router
    - `docker-compose.yml` starting MySQL 8.0 (or MariaDB 10.4+) with a development database and a separate database whose name ends in `_test`; credentials are non-secret local defaults only
    - `router.php` for `php -S localhost:8000 -t public router.php` that maps `/api/*.php` to the `api/` directory
    - _Requirements: 22.1, 22.2_

  - [x] 13.4 Implement the PHP extension check
    - `api/lib/extensions.php` with `required_extensions()` (`pdo_mysql`, `curl`, `json`, `mbstring`) and a pure `missing_extensions(array $loaded): array`
    - `scripts/check-extensions.php` that prints exactly the required extensions not currently loaded (using `get_loaded_extensions()`) and exits non-zero when any are missing
    - _Requirements: 19.8, 22.3_

  - [x] 13.5 Write property test for missing-extension report
    - **Property 26: Missing-extension report is exact**
    - **Validates: Requirements 22.3**
    - File: `tests/ExtensionCheckTest.php`

  - [x] 13.6 Harden the test bootstrap and test commands
    - Pure `test_db_name_allowed(string $name): bool` (true only when the name ends in `_test`) in `tests/support/db_guard.php`; `tests/bootstrap.php` refuses to run database tests otherwise
    - Bootstrap imports `sql/schema.sql` and `sql/seed.sql` into the test database; if the test database is unreachable it fails the run with a message naming the missing connection setting and never skips Credit_Service concurrency and rollback tests silently
    - Exclude the `live` PHPUnit group from the default run; add a live-call group that runs only when selected and only when `GEMINI_API_KEY` is present; without a key all Gemini-dependent tests use the stubbed transport and make no network call
    - Add Composer scripts `test` (default suite) and `test:live` (live group); keep PHPUnit and Eris under `require-dev` only and commit `composer.json` and `composer.lock`
    - _Requirements: 18.4, 18.5, 19.10, 22.4, 22.5, 22.6, 22.7, 22.8, 22.9, 22.10_

  - [x] 13.7 Write property test for test-database guard
    - **Property 27: Test-database guard accepts exactly names ending in `_test`**
    - **Validates: Requirements 22.6**
    - File: `tests/TestDbGuardTest.php`

- [x] 14. SQL lint and phpMyAdmin-compatible SQL files
  - [x] 14.1 Implement `api/lib/sql_lint.php`
    - Pure `sql_lint(string $sqlText): array` returning violation strings, empty when clean
    - Flag `CREATE DATABASE`, a bare `USE ` statement, `DELIMITER`, `CREATE (OR REPLACE )?(PROCEDURE|TRIGGER|EVENT)`, and any `CREATE TABLE` block lacking `IF NOT EXISTS`, `ENGINE=InnoDB`, or `utf8mb4`
    - _Requirements: 20.1, 20.2, 20.3, 20.4, 20.9_

  - [x] 14.2 Write property test for SQL lint
    - **Property 22: SQL lint flags exactly the forbidden constructs**
    - **Validates: Requirements 20.9, 20.1, 20.2, 20.3, 20.4, 20.6**
    - File: `tests/SqlLintTest.php` (generated SQL snippets with and without each construct)

  - [x] 14.3 Make `sql/schema.sql`, `sql/seed.sql`, and `sql/README.md` phpMyAdmin-compatible
    - Revise `schema.sql`: `CREATE TABLE IF NOT EXISTS`, `ENGINE=InnoDB`, `DEFAULT CHARSET=utf8mb4` with explicit `utf8mb4_unicode_ci`, CHECK constraints valid on MySQL 8.0 and MariaDB 10.4+, no `CREATE DATABASE`, `USE`, `DELIMITER`, procedures, triggers, or events
    - Revise `seed.sql`: every row via `INSERT IGNORE` or `INSERT ... ON DUPLICATE KEY UPDATE` keyed on a unique column; both files under 2 MB
    - Document in `sql/README.md` the migration rules: numbered files, re-runnable using plain-SQL `information_schema` existence checks, no stored procedures, import order `schema.sql`, `seed.sql`, then migrations
    - _Requirements: 1.3, 1.7, 1.8, 20.1, 20.2, 20.3, 20.4, 20.5, 20.6, 20.7, 20.8_

  - [x] 14.4 Write SQL file checks
    - `tests/SqlFilesLintTest.php`: run `sql_lint()` over every real file under `sql/` and assert zero violations; assert file sizes are at most 2 MB
    - `tests/SqlImportIdempotencyTest.php`: import `schema.sql` and `seed.sql` twice into an empty `_test` database; assert the second import raises no error and row counts are unchanged
    - _Requirements: 1.7, 20.8, 20.9, 20.10_

- [x] 15. Health diagnostic endpoint
  - [x] 15.1 Implement `api/lib/health.php`
    - `health_compute_ready(bool $phpOk, bool $extensionsOk, bool $dbOk, bool $uploadsWritable): bool` (logical AND of the four)
    - `health_token_matches(string $configured, string $supplied): bool` using `hash_equals`
    - `health_probe_gemini` with injectable HTTP fetcher and clock: one non-generative metadata request (model get or list, not `generateContent`), key in a request header, 5 second timeout, no retry; result one of `ok`, `unreachable`, `unauthorized`, `not_configured`; 60 second cache stored outside the web root (for example under `sys_get_temp_dir()`); cache holds no secret or error text
    - Per-check wrappers that catch exceptions, log detail server-side only, and return a plain boolean; no DSN, path, error text, or secret reaches the response or the logger
    - _Requirements: 21.1, 21.2, 21.3, 21.5, 21.6, 21.8, 21.12_

  - [x] 15.2 Implement `api/health.php`
    - Order of checks: `HEALTH_ENABLED` false returns the same 404 Envelope as an unknown endpoint with no check run; then method must be GET (405); then `X-Health-Token` check when `HEALTH_TOKEN` is set (403)
    - Return `ready`, PHP version, per-extension booleans, `db_ok`, `uploads_writable`, `gemini_configured`, and `gemini_reachable` (`skipped` unless `probe=gemini`)
    - Build every response through the shared Envelope helper; create no Ledger_Entry and open no write transaction
    - Keep the feature self-contained so deleting `api/health.php` affects no other endpoint
    - _Requirements: 21.1, 21.2, 21.4, 21.7, 21.9, 21.10, 21.12, 21.13, 21.14_

  - [x] 15.3 Write property test for readiness AND
    - **Property 23: Health readiness is the logical AND of its four checks**
    - **Validates: Requirements 21.2**
    - File: `tests/HealthReadyTest.php`

  - [x] 15.4 Write property test for secret non-disclosure
    - **Property 24: Health response and logs never contain configured secret values**
    - **Validates: Requirements 21.3**
    - File: `tests/HealthSecretLeakTest.php` (fake DB, filesystem, logger; failures whose messages embed a DSN, path, or the secret)

  - [x] 15.5 Write property test for probe cache window
    - **Property 25: Gemini probe cache respects the 60-second window**
    - **Validates: Requirements 21.8**
    - File: `tests/HealthProbeCacheTest.php` (injectable clock and fetcher)

  - [x] 15.6 Write property test for token comparison
    - **Property 28: Health token comparison is exactly string equality**
    - **Validates: Requirements 21.12**
    - File: `tests/HealthTokenCompareTest.php`

  - [x] 15.7 Write unit tests for the health endpoint
    - 404 when disabled with no check run, 403 on token mismatch, 405 on non-GET, `skipped` without `probe=gemini`, no ledger rows created
    - File: `tests/HealthEndpointTest.php` using mocked DB, filesystem, and Gemini transport
    - _Requirements: 21.7, 21.9, 21.10, 21.12, 21.13_

- [x] 16. Deployment artifacts: deny rules, production bundle, README, DEPLOY
  - [x] 16.1 Add `.htaccess` deny rules
    - `api/lib/.htaccess`: deny all HTTP access to the directory
    - `public/.htaccess` (uploaded to the Web_Root): return 403 for `.env`, `config.local.php`, `*.sql`, `*.md`, `composer.json`, `composer.lock`, `vendor/`, `tests/`, `sql/`
    - `public/uploads/.htaccess`: deny execution of `.php` files while still serving static assets
    - Use syntax valid on Apache 2.4 (`Require all denied`, with `mod_authz_core`)
    - _Requirements: 19.3, 19.4, 19.11_

  - [x] 16.2 Define the production bundle manifest
    - `deploy/bundle-manifest.json` mapping `public/` to the Web_Root root, `api/` to `<Web_Root>/api/`, and `api/lib/` to `<Web_Root>/api/lib/`, with an explicit exclude list: `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, `.env`, `config.local.php`, `vendor/`, `composer.*`, Docker files, `scripts/`, `router.php`
    - `scripts/make-bundle.php` that copies the manifest's files into `dist/` for manual upload; add `dist/` to `.gitignore`
    - Confirm `api/` code loads helpers with plain `require` of `api/lib/` files, with no Composer autoload and no secret or Config file under `public/` or `public/uploads/`
    - _Requirements: 19.1, 19.2, 19.6, 19.9, 19.10_

  - [x] 16.3 Write deployment bundle tests
    - `tests/DeploymentBundleTest.php`: assert the manifest's file list excludes `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, `.env`, `config.local.php`, and `vendor/`; assert no `vendor/autoload.php` require appears in `api/` or `public/`; assert no secret or Config file exists under `public/`; assert the three `.htaccess` files exist and contain the expected deny directives
    - _Requirements: 19.2, 19.3, 19.4, 19.6, 19.9, 19.11_

  - [x] 16.4 Write `README.md`
    - Local setup: PHP 8.1+ with `pdo_mysql`, `curl`, `json`, `mbstring`, the extension-check command, Docker Compose start, `php -S localhost:8000 -t public router.php`
    - Documented commands: default test suite (`composer test`) and optional live Gemini group (`composer test:live`); note that tests refuse non-`_test` databases
    - _Requirements: 22.2, 22.3, 22.9_

  - [x] 16.5 Write `DEPLOY.md`
    - Prerequisites; selecting the PHP version and extensions in the Hostinger panel; phpMyAdmin import order (`schema.sql`, `seed.sql`, migrations) with a note that re-import is safe
    - Table mapping each repository path to its Hostinger destination, upload steps through File Manager or FTP, and Private_Root Config file creation listing every `.env.example` key with a warning not to commit real values or place them under `public_html`
    - Verification steps: `/api/health.php` with `HEALTH_ENABLED` temporarily true, `ready` is true, optional `?probe=gemini`, `/api/search.php?q=test`, persona switch; deny-rule checks for `/api/lib/` files, `/.env`, `/config.local.php`
    - Final step to disable or delete the Health_Endpoint and remove `HEALTH_TOKEN` from shared notes; troubleshooting section mapping blank page or 500, database failure, missing extension, non-writable `uploads/`, and Gemini unreachable to the matching health fields
    - _Requirements: 21.15, 23.1, 23.2, 23.3, 23.4, 23.5, 23.6, 23.7, 23.8, 23.9, 23.10_

- [x] 17. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for faster MVP
- Each task references specific requirements for traceability
- Checkpoints ensure incremental validation
- Property tests validate universal correctness properties (Eris, at least 100 iterations each)
- Properties 1-9 and 5 require a MySQL test database; Properties 10-20 are in-memory except Property 11 (needs MySQL `LIKE`)
- Property tests are split into one file per property so parallel tasks do not write to the same file
- Properties 21-28 (config resolution, SQL lint, health, extension check, test-DB guard) are pure or use injected fakes and need no live database or Gemini call; the SQL import idempotency check (14.4) needs the MySQL test database
- Tasks 13-16 extend the plan for Requirements 19-23; checkpoint 12 closes the core slice and checkpoint 17 closes the deployment work

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1"] },
    { "id": 1, "tasks": ["1.2", "1.3", "2.1"] },
    { "id": 2, "tasks": ["1.4", "2.2", "2.3", "3.1", "4.1"] },
    { "id": 3, "tasks": ["4.2", "1.5", "3.2", "3.3", "3.4", "3.5"] },
    { "id": 4, "tasks": ["4.3", "4.4", "4.5", "4.6", "4.7", "4.8", "4.9", "4.10", "4.11", "4.12"] },
    { "id": 5, "tasks": ["5"] },
    { "id": 6, "tasks": ["6.1", "7.1"] },
    { "id": 7, "tasks": ["6.2", "6.3", "6.4", "6.5", "7.2"] },
    { "id": 8, "tasks": ["7.3", "7.4", "8.1"] },
    { "id": 9, "tasks": ["8.2"] },
    { "id": 10, "tasks": ["8.3", "8.4"] },
    { "id": 11, "tasks": ["9"] },
    { "id": 12, "tasks": ["10.1", "10.2", "10.3"] },
    { "id": 13, "tasks": ["10.4", "11.1"] },
    { "id": 14, "tasks": ["11.2"] },
    { "id": 15, "tasks": ["11.3"] },
    { "id": 16, "tasks": ["12"] },
    { "id": 17, "tasks": ["13.1", "13.3", "13.4", "14.1", "16.1"] },
    { "id": 18, "tasks": ["13.2", "13.5", "13.6", "14.2", "14.3", "15.1", "16.2"] },
    { "id": 19, "tasks": ["13.7", "14.4", "15.2", "15.3", "15.4", "15.5", "15.6", "16.3", "16.4"] },
    { "id": 20, "tasks": ["15.7", "16.5"] },
    { "id": 21, "tasks": ["17"] }
  ]
}
```
