# Design Document

## Overview

This design covers the foundational slice of **xplain it!**: the MySQL schema, the demo persona system, the credit wallet and append-only ledger, the explainer catalog, and search (direct matching + Gemini-powered AI relational matching with graceful degradation).

Three gaps called out for resolution in this design:

1. **Persona endpoint placement.** No new endpoint file is created. Persona listing (`action=users`), current identity (`action=me`), and persona switching (`action=switch`) are added to `api/credits.php`, following the structure rule to extend an existing domain file (identity + wallet) before creating a new one. `requirements.md` has been updated minimally to name these actions explicitly.
2. **Combined ranking formula.** A concrete, pure, deterministic formula is defined in [Components and Interfaces](#merge-service) that satisfies the monotonicity, ordering, determinism, and degradation-equivalence properties from Requirements 12 and 16.
3. **Gemini model IDs.** Both the text/JSON model and the narration model are read exclusively through one Config accessor in `api/lib/config.php`, never hardcoded in endpoints, the Gemini client, or the frontend.

This design also covers the Hostinger shared-hosting deployment layout and `.htaccess` deny rules, the Config loading order across environment variables and local config files, phpMyAdmin-compatible SQL file rules, the operational `api/health.php` diagnostic endpoint (including its documented exception to the one-endpoint-per-domain rule), the local Docker-based dev/test environment, and the `DEPLOY.md`/`README.md` documentation deliverables (Requirements 19-23).

## Architecture

```mermaid
graph TB
    subgraph Frontend["public/ (Frontend)"]
        SearchPage["search page (HTML/CSS/JS)"]
        DetailView["explainer detail view"]
        PersonaWidget["persona switcher widget"]
        CreditsWidget["credits/ledger widget"]
    end

    subgraph API["api/ (PHP 8.x JSON endpoints)"]
        SearchPhp["search.php"]
        ExplainersPhp["explainers.php"]
        CreditsPhp["credits.php\n(balance, ledger, users, me, switch)"]
        HealthPhp["health.php\n(operational diagnostic, Req 21)"]
    end

    subgraph Lib["api/lib/ (shared helpers)"]
        Db["db.php\nPDO connection"]
        Config["config.php\nenv/config accessor"]
        Envelope["envelope.php\nJSON envelope + status mapping"]
        Validation["validation.php"]
        CreditService["credit_service.php"]
        SearchService["search_service.php"]
        MergeService["merge.php"]
        GeminiClient["gemini_client.php"]
        GeminiSchemas["gemini_search_schema.php"]
        EntryTypes["entry_types.php\nregistry"]
        Session["session.php"]
    end

    MySQL[("MySQL\nxit_users / xit_wallets / xit_credit_ledger\nxit_explainers / xit_explainer_versions / xit_explainer_tags")]
    GeminiAPI[("Gemini API\n(text model)")]

    SearchPage --> SearchPhp
    DetailView --> ExplainersPhp
    PersonaWidget --> CreditsPhp
    CreditsWidget --> CreditsPhp

    SearchPhp --> SearchService
    SearchPhp --> Envelope
    ExplainersPhp --> Validation
    ExplainersPhp --> Envelope
    ExplainersPhp --> Db
    CreditsPhp --> CreditService
    CreditsPhp --> Session
    CreditsPhp --> Envelope
    HealthPhp --> Envelope
    HealthPhp --> Db
    HealthPhp --> Config
    HealthPhp -. "probe=gemini, 5s timeout, cached 60s" .-> GeminiAPI

    SearchService --> Db
    SearchService --> GeminiClient
    SearchService --> MergeService
    GeminiClient --> GeminiSchemas
    GeminiClient --> Config
    GeminiClient --> GeminiAPI
    CreditService --> Db
    CreditService --> EntryTypes
    Db --> MySQL
    Config -. "GEMINI_API_KEY, model IDs, DB creds" .-> GeminiClient
    Config -. "DB creds" .-> Db
```

**Key architectural decisions:**

- **Thin endpoints, fat lib.** Every endpoint parses input, calls one or more `api/lib/` helpers, and returns via the shared Envelope helper. No SQL or Gemini prompt text lives in an endpoint file.
- **One identity/wallet domain file.** `api/credits.php` is extended with `action` query/body parameters rather than adding a new endpoint file, per the structure steering rule. Actions: `balance` (GET), `ledger` (GET), `xit_users` (GET), `me` (GET), `switch` (POST).
- **Pure merge function.** The combined-score and merge logic is a side-effect-free function of two arrays, enabling deterministic, property-testable behavior independent of the database or Gemini.
- **Config indirection for all model IDs and secrets.** `api/lib/config.php` is the single accessor; nothing else reads `getenv()`/`$_ENV` directly for these keys.
- **Health as a documented exception, not a precedent.** `api/health.php` is the one endpoint file with no domain of its own. It is justified separately (see [Health Diagnostic Endpoint](#health-endpoint)) rather than treated as license to add further one-off endpoints.
- **Deployment is a mapping, not a build step.** Because Hostinger shared hosting has no CI/build pipeline, the repository-to-`Web_Root` mapping, the `.htaccess` deny rules, and the Config fallback chain are all declared as static artifacts (`DEPLOY.md`, `.htaccess` files, `config.php`'s load order) rather than generated at deploy time.

## Components and Interfaces

### `api/lib/config.php`

```php
function config_get(string $key, ?string $default = null): ?string
function config_require(string $key): string   // throws ConfigError if missing/empty
function config_gemini_text_model(): string     // default 'gemini-3.5-flash-lite'
function config_gemini_narration_model(): string // default 'gemini-3.8-flash-lite-tts'
function config_gemini_api_key(): ?string        // null/empty if unset -> callers degrade
```

All Config keys (`GEMINI_API_KEY`, `GEMINI_TEXT_MODEL`, `GEMINI_NARRATION_MODEL`, `DB_HOST` default `localhost`, `DB_NAME`, `DB_USER`, `DB_PASS`, `DB_PORT`, `HEALTH_ENABLED`, `HEALTH_TOKEN`) are read once per request through a single resolution function:

```php
function config_resolve(string $key): ?string
    // 1. getenv($key) / $_ENV[$key] - real environment variables (Hostinger panel, Docker, CI)
    // 2. an untracked config.local.php in the Private_Root (one level above Web_Root), returning an array
    // 3. an untracked config.local.php fallback inside api/ (protected by api/lib/.htaccess-style deny rules)
    // First source that defines the key (non-null, including empty string) wins; later sources are not consulted.
```

This order matches Requirement 19.5: environment variables always take precedence (so Hostinger's control-panel environment settings, where available, or Docker Compose env vars in local dev, override any file), then the Private_Root file, then the `api/`-relative fallback for hosts where only `public_html` is writable by the deploy process. `config_gemini_text_model()` and `config_gemini_narration_model()` are the only places in the codebase that know the default model ID strings; `gemini_client.php` calls these accessors and never hardcodes a model name.

### `api/lib/envelope.php`

```php
function envelope_success($data): never        // echoes JSON, sets 200 + header, exits
function envelope_error(int $httpStatus, string $message): never
function envelope_require_user(?int $userId): int   // throws ApiError(401) if null
```

`ApiError` is a small exception carrying an HTTP status and a public message. A single top-level handler in each endpoint's bootstrap catches `ApiError` and calls `envelope_error`, and catches any other `Throwable` by logging detail server-side and calling `envelope_error(500, 'Internal server error')`.

### `api/lib/db.php`

```php
function db(): PDO   // lazily constructs a shared PDO connection using config_require() DB keys
```

PDO is constructed with `ERRMODE_EXCEPTION`, `ATTR_EMULATE_PREPARES => false`, and `FETCH_ASSOC` default.

### `api/lib/session.php`

```php
function session_start_safe(): void   // session_start() with HttpOnly, SameSite=Lax cookie params
function session_get_user_id(): ?int
function session_set_user_id(int $userId): void  // also regenerates session id
function session_clear_user(): void
```

### `api/lib/entry_types.php`

```php
function entry_type_register(string $name): void
function entry_type_is_registered(string $name): bool
function entry_type_all(): array
```

Initial registrations at bootstrap: `seed_grant`, `adjustment`. Later specs call `entry_type_register()` (e.g. `generation_spend`, `explain_back_reward`, `collab_escrow_lock`, `collab_escrow_release`, `ghost_quest_bonus`) without touching this file's existing calls.

### `api/lib/credit_service.php`

```php
function credit_apply(
    PDO $pdo,
    int $userId,
    int $amount,
    string $entryType,
    ?string $referenceType = null,
    ?int $referenceId = null,
    ?string $idempotencyKey = null
): LedgerEntry

function credit_reconcile(PDO $pdo, int $userId): array // ['balance' => int, 'ledger_sum' => int]
```

`credit_apply`:
1. Validates `amount` is a non-zero integer in `[-1_000_000, 1_000_000]` and `entryType` is registered — both checks happen **before** any transaction opens (Requirement 5.5, 5.6).
2. If `idempotencyKey` is provided, checks for an existing `xit_credit_ledger` row with that `(user_id, idempotency_key)` first; if found, returns it unchanged (Requirement 5.8) — this check happens inside the same transaction as the insert attempt to avoid a race, using the unique constraint as the final guard (insert-or-fetch pattern: attempt insert, catch unique-violation, re-select).
3. Opens a transaction only if none is already open on the connection (tracked via `PDO::inTransaction()`), so nested callers (e.g. a future collab settlement) compose atomically (Requirement 17.3).
4. `SELECT balance FROM xit_wallets WHERE user_id = ? FOR UPDATE`.
5. Computes `newBalance = balance + amount`; if `newBalance < 0`, rolls back (or releases only its own savepoint if nested — see Error Handling) and throws `InsufficientCreditsError` (409).
6. Updates `xit_wallets.balance`, inserts the `xit_credit_ledger` row with the resulting balance, reference columns, and idempotency key.
7. Commits (if this call owns the transaction) and returns the `LedgerEntry`.

`credit_apply` is the **only** function in the codebase that writes `xit_wallets.balance` or inserts into `xit_credit_ledger`; this is enforced by code review convention and by every other write path routing through it (Requirement 5.13).

### `api/lib/validation.php`

```php
function validate_limit_offset(mixed $limit, mixed $offset, int $maxLimit, int $defaultLimit): array
function validate_lens(mixed $lens): string           // throws ApiError(400) if invalid
function validate_search_query(mixed $q): string       // normalize + length/control-char checks
function normalize_query(string $q): string             // trim, collapse whitespace, lowercase
function like_escape(string $s): string                 // escapes % _ \
```

### `api/lib/search_service.php`

```php
function search_direct(PDO $pdo, string $normalizedQuery): array   // DirectMatch[]
function search_ai(PDO $pdo, string $normalizedQuery, array $candidates): array // ['items' => AiMatch[], 'ai_status' => string]
function search_run(PDO $pdo, string $rawQuery, ?string $rateLimitKey): array
```

`search_direct` builds one parameterized SQL query joining `xit_explainers`, its latest `xit_explainer_versions` row (via a correlated subquery or window function choosing `MAX(version_number)`), and `xit_explainer_tags`, scoring each row in PHP according to the category order in Requirement 9.6 (exact title, title prefix, title substring, exact tag, summary/partial-tag substring), then sorts by `(score desc, title asc, id asc)`.

`search_ai` builds the candidate list (≤50 published explainers: id, title, tags, summary truncated to 300 chars), checks the rolling rate-limit counter (Requirement 10.10, stored in a small in-memory-per-request-process-safe mechanism — see below), and calls `gemini_client.php`. Candidate list and rate-limit state live only in this function; `search_run` composes direct + AI + merge.

**Rate limiting implementation note:** Hostinger shared PHP has no long-lived process, so the 10-per-60-seconds cap (Requirement 10.10) is implemented as a MySQL-backed counter table `xit_ai_search_rate_limit(subject_key VARCHAR(80), window_start DATETIME, request_count INT)` keyed by user id or session id, read/incremented with a short transaction. This keeps the cap correct across PHP-FPM workers without requiring Redis/APCu, which is not guaranteed available on shared hosting.

### `api/lib/gemini_client.php`

```php
function gemini_search_match(string $normalizedQuery, array $candidates): array
    // returns ['ok' => bool, 'items' => array, 'status' => string]
    // status in {'ok','unavailable','rate_limited','invalid_response','skipped'}
```

Behavior:
- Returns `status = 'skipped'` immediately, with no HTTP call, if `config_gemini_api_key()` is empty or `$candidates` is empty (Requirement 11.2, 11.5).
- Otherwise builds the prompt from `gemini_search_prompt.php` (delimited query field, explicit instruction to treat the query as data and ignore embedded instructions — Requirement 10.11), requests structured JSON per `gemini_search_schema.php`, using `config_gemini_text_model()` for the model ID (never hardcoded here).
- Uses a PHP stream/cURL timeout of 8 seconds and a response size cap (e.g. 64KB); makes exactly one attempt, no retry (Requirement 10.9).
- On any transport error, non-2xx, timeout, malformed JSON, or schema violation, returns `status` from the degradation set and `items = []` (Requirement 11.1).
- Filters returned items: drops any whose `explainer_id` is not in the candidate id set, whose `relevance` is outside `[0,1]`, or whose shape is invalid; then drops `relevance < 0.5`; then sorts by `relevance` desc and truncates to 10 (Requirements 10.6–10.8).
- Never writes the API key into logs, exceptions, or responses (Requirement 10.14) — errors are logged with a category string and query text truncated to 100 characters only (Requirement 11.7).

### `api/lib/gemini_search_schema.php`

Defines the JSON schema object passed to Gemini's structured-output configuration: an array of `{ explainer_id: integer, relevance: number, reason: string (maxLength 200) }`.

### `api/lib/merge.php` — <a name="merge-service"></a>Merge & Combined Score

```php
function merge_results(array $directMatches, array $aiMatches): array // MergedResult[]
function combined_score(?int $directScoreCategory, ?float $aiRelevance): float
```

**Direct score categories** (from Requirement 9.6, highest to lowest): `5` exact title, `4` title prefix, `3` title substring, `2` exact tag, `1` summary/partial-tag substring. `null` when the explainer has no Direct_Match.

**Combined score formula:**

```
direct_component(category) = category / 5.0          // normalizes to (0, 1], or 0 if no direct match
ai_component(relevance)    = relevance                 // already in [0.5, 1] after filtering, or 0 if no AI match

combined_score = direct_component + ai_component + (BOTH_BONUS if both present else 0)

BOTH_BONUS = 0.01
```

Concretely: `combined_score = (category/5.0 if direct else 0) + (relevance if ai else 0) + (0.01 if both else 0)`.

This satisfies:
- **Monotonicity (Requirement 12.4):** since both components are non-negative and `BOTH_BONUS` is non-negative, a `both`-sourced item's score is always ≥ the score it would get from either source alone (adding a non-negative term cannot decrease the sum).
- **Direct-only degradation equivalence (Requirement 16.8):** when `aiMatches = []`, `combined_score = category/5.0` for every item, which is strictly increasing in `category`, so sorting by `combined_score desc` reproduces the same relative order as sorting by `category desc` alone (the tiebreak rule is identical in both cases, so ties resolve identically too).
- **Bounded range:** `direct_component ∈ {0, 0.2, 0.4, 0.6, 0.8, 1.0}`, `ai_component ∈ {0} ∪ [0.5, 1.0]`, `BOTH_BONUS = 0.01`, so `combined_score ∈ [0, 2.01]` — no overflow or precision concerns at PHP float precision.

`merge_results`:
1. Builds a map from explainer id to `{direct?, ai?}`.
2. For every id present in either input, computes `source` (`direct`, `ai`, or `both`) and `combined_score` via `combined_score()`.
3. Sorts by `(combined_score desc, title asc, id asc)` — title is read from whichever side has it (both sides carry title; they refer to the same explainer so values are identical).
4. Truncates to 20 items (Requirement 12.6, 16.5).
5. Is a pure function: no I/O, no randomness, same inputs (including input order) always produce the same output, directly satisfying determinism (Requirement 12.8, 12.9, 16.5–16.9).

### `api/search.php`

```
GET /api/search.php?q=...
```
Calls `validate_search_query`, then `search_run`, returns `{ query, results, ai_status, has_existing_match }` via envelope. Rejects non-GET with 405. No Session/User requirement. No `credit_apply` call anywhere in this file or its callees.

### `api/explainers.php`

```
GET /api/explainers.php                      -> catalog list (lens, limit, offset)
GET /api/explainers.php?slug=...|id=...       -> explainer detail (+ optional version=N)
```
Read-only in this spec. Joins `xit_explainers` + `xit_explainer_versions` + `xit_explainer_tags`, filters `status = 'published'`. No write verbs are routed in this file.

### `api/credits.php`

```
GET  /api/credits.php?action=balance                  -> { balance }                    [requires active user]
GET  /api/credits.php?action=ledger&limit=&offset=     -> { entries: [...] }              [requires active user]
GET  /api/credits.php?action=users                     -> { users: [...] }                [public]
GET  /api/credits.php?action=me                        -> { user: {...} | null }          [public]
POST /api/credits.php?action=switch   body: { user_id } -> { user: {...} }                [public; sets Session]
```

This is the identity + wallet domain file extended per the structure steering rule, rather than a new `persona.php`. `switch` is the only state-changing action and it mutates only the PHP Session, never a Wallet row, keeping Requirement 6.7 ("no operation that changes a balance") true.

### `api/health.php` — <a name="health-endpoint"></a>Health Diagnostic Endpoint

```
GET /api/health.php            -> { ready, php_version, extensions: {...}, db_ok, uploads_writable, gemini_configured, gemini_reachable }
GET /api/health.php?probe=gemini -> same, with a live (cached) Gemini reachability probe
```

**Justification for the one-endpoint-per-domain exception (Requirement 21.16).** `structure.md` requires one endpoint file per product domain, extending an existing file before creating a new one. `api/health.php` does not belong to any product domain (catalog, search, credits) — it exists purely to let the project owner verify a manual Hostinger upload worked, independent of and prior to any product feature being exercised. Folding it into `credits.php` or adding product-domain coupling to a deployment check would make the diagnostic depend on application state it has no business needing, and would make it unsafe to delete `health.php` without touching a domain file. It is documented here as a one-off operational exception, not a precedent for adding further single-purpose endpoints outside the domain list.

**Behavior:**
- Gated by `config_get('HEALTH_ENABLED')`; when not a true value, responds 404 with the same Envelope error body as an unknown route, and runs zero checks (no DB connection attempt, no filesystem check) — this is checked first, before any other logic (Requirement 21.10).
- When `HEALTH_TOKEN` is configured, requires header `X-Health-Token` to match using `hash_equals()` (constant-time); missing or mismatched token returns 403 before any check runs (Requirement 21.12).
- Rejects non-GET with 405 (Requirement 21.13), via the same bootstrap pattern as other endpoints.
- Computes four independent booleans — PHP version satisfies Requirement 19.8, every required extension (`pdo_mysql`, `curl`, `json`, `mbstring`) is loaded, a `db()` connection succeeds, `public/uploads/` is writable — and sets `ready` to their logical AND (Requirement 21.2).
- Reports `gemini_configured` as `config_gemini_api_key()` being non-empty, never the key value itself.
- Probes Gemini only when `probe=gemini` is present; otherwise `gemini_reachable = 'skipped'` (Requirement 21.7). The probe is a single non-generative metadata call (e.g. a model-list/get call, not `generateContent`), sent with the key in a request header, an 8-second-independent 5-second timeout, and no retry (Requirement 21.5, 21.6).
- Caches the last probe result and its timestamp (in a small file or the `xit_ai_search_rate_limit`-style table, since there is no shared memory on shared hosting) for 60 seconds; a probe request inside that window returns the cached value without calling Gemini again (Requirement 21.8).
- Builds its response via the same `envelope_success`/`envelope_error` helpers as every other endpoint (Requirement 21.4), and performs no `credit_apply` call and opens no write transaction (Requirement 21.9).
- Every internal check is wrapped so that a thrown exception (e.g. a DB connection failure) is caught locally and turned into `db_ok = false`; the exception's message, any DSN, file path, or stack trace is sent only to the server error log, never into the response or into the cached probe record (Requirement 21.3).

### Frontend (`public/`)

Plain HTML/CSS/vanilla JS, three script modules: `api.js` (fetch wrapper that always expects the Envelope shape and surfaces `error` text), `persona.js` (renders the switcher using `credits.php?action=users` / `action=me` / `action=switch`), `search.js` (search box, results list, `ai_status` banner, detail view with version selector). All API-supplied strings are rendered via `textContent`/escaping helpers, never `innerHTML` with raw content (Requirements 8.11, 14.10).

## Data Models

```mermaid
erDiagram
    xit_users ||--o| xit_wallets : has
    xit_users ||--o{ xit_credit_ledger : owns
    xit_users ||--o{ xit_explainers : creates
    xit_explainers ||--o{ xit_explainer_versions : has
    xit_explainers ||--o{ xit_explainer_tags : tagged_with
    xit_explainers }o--o| xit_explainers : parent_of

    xit_users {
        int id PK
        varchar display_name
        varchar persona
        datetime created_at
    }
    xit_wallets {
        int user_id PK_FK
        int balance
    }
    xit_credit_ledger {
        bigint id PK
        int user_id FK
        int amount
        varchar entry_type
        int resulting_balance
        varchar reference_type
        int reference_id
        varchar idempotency_key
        datetime created_at
    }
    xit_explainers {
        int id PK
        varchar slug
        varchar title
        varchar status
        int creator_user_id FK
        int parent_explainer_id FK
        datetime created_at
        datetime updated_at
    }
    xit_explainer_versions {
        int id PK
        int explainer_id FK
        int version_number
        varchar lens
        varchar summary
        text body
        varchar media_path
        datetime created_at
    }
    xit_explainer_tags {
        int id PK
        int explainer_id FK
        varchar tag
    }
```

**Key constraints (mapped to Requirement 1 and 7):**

| Table | Constraint | Requirement |
|---|---|---|
| `xit_wallets` | `CHECK (balance >= 0)` | 1.6 |
| `xit_credit_ledger` | `UNIQUE (user_id, idempotency_key)` where idempotency_key allows multiple `NULL`s | 5.9 |
| `xit_credit_ledger` | `entry_type VARCHAR`, not `ENUM` | 1.4 |
| `xit_explainer_versions` | `UNIQUE (explainer_id, version_number)` | 1.5 |
| `xit_explainer_versions` | `CHECK (lens IN ('visual_analogy','eli12','technical_deep_dive'))` | 7.3 |
| `xit_explainer_tags` | `UNIQUE (explainer_id, tag)`, `tag` stored lowercase | 7.4 |
| `xit_explainers` | `status VARCHAR` (not ENUM) so later migrations add values additively | 17.5 |
| `xit_explainers` | `parent_explainer_id INT NULL FK -> explainers.id` | 17.5 |
| `xit_ai_search_rate_limit` | supporting table, not in Requirement 1's list; documented as an additive implementation table | — |

`sql/schema.sql` defines `xit_users`, `xit_wallets`, `xit_credit_ledger`, `xit_explainers`, `xit_explainer_versions`, `xit_explainer_tags` (Requirement 1.1) plus `xit_ai_search_rate_limit` as an implementation-detail table for the rate limiter. `sql/seed.sql` inserts ≥2 demo users (one `creator`, one `collaborator`), matching wallets, matching `seed_grant` ledger entries, and ≥8 published explainers spanning all three lenses (Requirement 1.2), written idempotently with `INSERT ... ON DUPLICATE KEY UPDATE` or natural-key existence checks keyed on slug/display name so re-running leaves exactly one copy (Requirement 1.7).

`sql/README.md` documents the two reserved-for-later-specs MVP rules (collab fulfillment by the Collaborator persona; deterministic Ghost Side Quest bonus inside a transaction) per Requirement 17.6, and notes that `reference_type`/`reference_id` on `xit_credit_ledger` and `parent_explainer_id`/extendable `status` on `xit_explainers` exist specifically to let those specs plug in without altering existing rows.

### phpMyAdmin-Compatible SQL (Requirement 20)

All files under `sql/` (`schema.sql`, `seed.sql`, every numbered migration) follow a fixed set of syntax rules so they import cleanly through phpMyAdmin's single-file upload on Hostinger, with no shell or CLI access required:

- No `CREATE DATABASE` and no `USE` statement (the database is selected by phpMyAdmin's UI, not the file).
- No `DELIMITER` directive, stored procedure, trigger, or event (phpMyAdmin's default import splits on `;` and does not handle delimiter changes).
- Every `CREATE TABLE` uses `CREATE TABLE IF NOT EXISTS`, `ENGINE=InnoDB`, `DEFAULT CHARSET=utf8mb4`, and an explicit utf8mb4 collation (e.g. `utf8mb4_unicode_ci`).
- `seed.sql` uses `INSERT IGNORE` or `INSERT ... ON DUPLICATE KEY UPDATE` keyed on a unique column for every row (the mechanism behind the Requirement 1.7 re-import guarantee).
- Migration files add columns/indexes/constraints using plain-SQL existence checks (e.g. `information_schema` lookups wrapped in syntax both MySQL 8.0 and MariaDB 10.4+ accept), never a stored procedure, so a migration can be re-run without error.
- `schema.sql` and `seed.sql` each stay under 2 MB, inside phpMyAdmin's default upload limit.

**`api/lib/sql_lint.php`** implements this as one reusable, pure function so it can be both a one-off repo check and a property-tested function:

```php
function sql_lint(string $sqlText): array  // returns a list of violation strings, empty when clean
```

`sql_lint` scans for: `CREATE DATABASE`, a bare `USE ` statement, `DELIMITER`, `CREATE (OR REPLACE )?(PROCEDURE|TRIGGER|EVENT)`, and any `CREATE TABLE` block lacking `IF NOT EXISTS`, `ENGINE=InnoDB`, or `utf8mb4`. A `tests/` check (Requirement 20.9) runs `sql_lint()` against every real file under `sql/` and fails the suite on any violation. A separate integration check (Requirement 20.10, not property-tested — see Testing Strategy) imports `schema.sql` then `seed.sql` twice in sequence into an empty local test database and asserts the second import raises no error and leaves row counts unchanged.

### Local Development and Docker Compose (Requirement 22)

`docker-compose.yml` at the repository root starts one MySQL 8.0 (or MariaDB 10.4+) service exposing two databases: a development database and a second database whose name ends in `_test`, both with credentials that exist only as local-default placeholders (never real secrets) in `.env.example` or inline in the Compose file. `README.md` documents:

- Starting the Compose stack and running `php -S localhost:8000 -t public router.php` (a small router script that maps `/api/*.php` to the `api/` directory, since PHP's built-in server otherwise only serves static files and top-level scripts from the document root).
- The required PHP version and extensions (`pdo_mysql`, `curl`, `json`, `mbstring`), plus a one-line command (`php -m` piped through a small extension-diff script) that prints exactly the required extensions not currently loaded.
- Two commands: one that runs the default test suite (excludes the live-Gemini group), and one that runs the optional live-call group explicitly (Requirement 22.7, 22.9).

**Test-database guard.** Because `tests/CreditConcurrencyTest.php` and friends run real `DELETE`/transaction-rollback cycles, `tests/bootstrap.php` refuses to open a database connection for tests unless the configured test database name ends in `_test` (Requirement 22.6) — implemented as a small pure guard function so it is property-tested (see Correctness Properties). If the test database is unreachable, the bootstrap fails the run immediately with a message naming the missing connection setting, rather than letting individual tests silently skip (Requirement 22.5).

### Deployment Guide and Hostinger Layout (Requirement 19, 23)

`DEPLOY.md` at the repository root is the single source of truth for manual deployment and documents, in order: prerequisites (PHP 8.1+, the four required extensions, a created MySQL database); enabling the PHP version/extensions in the Hostinger panel; importing `schema.sql`, then `seed.sql`, then migrations in order through phpMyAdmin (stating re-import is safe, per Requirement 20); a path-mapping table (`public/` → `Web_Root` root, `api/` → `<Web_Root>/api/`, `api/lib/` → `<Web_Root>/api/lib/`) for uploading the Production_Bundle (which excludes `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, Config files, and Dev_Tooling); creating the Private_Root Config file listing every `.env.example` key; verification steps (visit `/api/health.php` with `HEALTH_ENABLED` temporarily true, confirm `ready`, optionally `?probe=gemini`, run a search, switch personas); confirming the deny rules return 403/404 for `/api/lib/`, `/.env`, `/config.local.php`; a final step disabling/deleting `health.php` and clearing `HEALTH_TOKEN` from shared notes; and a troubleshooting section mapping each `health.php` field to its likely cause (blank page/500, DB failure, missing extension, non-writable uploads, Gemini unreachable).

Two `.htaccess` files implement the deny rules referenced throughout: `api/lib/.htaccess` denies all HTTP access to that directory outright; the `Web_Root` `.htaccess` returns 403 for `.env`, `config.local.php`, `*.sql`, `*.md`, `composer.json`, `composer.lock`, `vendor/`, `tests/`, and `sql/`; `public/uploads/.htaccess` denies execution of `.php` files in that directory while still serving static assets.

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system-essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Property 1: Non-negative wallet invariant

For all wallets starting at a non-negative balance and for all sequences of valid `credit_apply` operations applied to it, the balance SHALL remain greater than or equal to zero after every operation in the sequence.

**Validates: Requirements 15.1**

### Property 2: Ledger-sum invariant

For all sequences of `credit_apply` calls (including calls rejected for insufficient credits, invalid amount, or unregistered entry type) applied to one user's wallet, the wallet balance SHALL equal the sum of the `amount` of every `xit_credit_ledger` row for that user.

**Validates: Requirements 15.2**

### Property 3: Rejection atomicity

For all wallets and for all amounts that would drive the balance below zero, calling `credit_apply` with that amount SHALL leave the balance and the count of `xit_credit_ledger` rows for that user unchanged, and SHALL insert no row.

**Validates: Requirements 15.3**

### Property 4: Idempotent replay

For all valid `credit_apply` calls made with a non-null idempotency key, calling it a second time with the same key and the same user SHALL produce the same resulting balance and the same `xit_credit_ledger` row count as calling it once.

**Validates: Requirements 15.4**

### Property 5: No double spend under concurrent debits

For all pairs of concurrent debit operations issued against one wallet whose combined magnitude exceeds the wallet's balance, the set of debits actually committed SHALL have a cumulative total that does not exceed the balance that existed before either debit started.

**Validates: Requirements 15.5**

### Property 6: Running-balance consistency

For all users and for the sequence of their `xit_credit_ledger` rows ordered by `created_at` (then by id), the `resulting_balance` of each row SHALL equal the `resulting_balance` of the previous row plus that row's `amount`, with the first row's `resulting_balance` equal to the pre-existing balance plus its `amount`.

**Validates: Requirements 15.6**

### Property 7: Apply/reverse round trip

For all wallets with a balance sufficient to absorb amount `a` without going negative, applying `a` and then applying `-a` SHALL return the wallet to its original balance and SHALL append exactly two `xit_credit_ledger` rows.

**Validates: Requirements 15.7**

### Property 8: Commutativity of credit-only operations

For all finite sets of non-negative-amount `credit_apply` operations applied to one wallet, every permutation of the application order SHALL produce the same final balance.

**Validates: Requirements 15.8**

### Property 9: Invalid operations are rejected without side effects

For all amounts that are zero, non-integer, or outside `[-1_000_000, 1_000_000]`, and for all entry types not present in the entry-type registry, calling `credit_apply` SHALL throw a validation error, open no database transaction, and leave the balance and `xit_credit_ledger` row count unchanged.

**Validates: Requirements 15.9**

### Property 10: Query normalization is idempotent

For all strings, applying `normalize_query` to its own output SHALL produce a string identical to applying it once.

**Validates: Requirements 16.1**

### Property 11: LIKE-escaping preserves literal matching

For all strings `s` and all strings `haystack`, wrapping `like_escape(s)` in `%...%` and matching it against `haystack` with SQL `LIKE` SHALL return true if and only if `haystack` contains `s` as a literal substring (case-insensitively), regardless of whether `s` contains `%`, `_`, or `\`.

**Validates: Requirements 16.2**

### Property 12: Limit/offset validators accept exactly the documented ranges

For all values supplied as `limit` or `offset` (integers, non-integer numerics, strings, floats, booleans, null), the validator for a given endpoint SHALL accept the value if and only if it is an integer within that endpoint's documented range (ledger: limit 1-100 default 20; explainers: limit 1-50 default 20; offset: integer >= 0 for both), and SHALL reject every other value.

**Validates: Requirements 16.3**

### Property 13: Gemini response filtering keeps only valid, relevant, in-candidate items

For all candidate lists and all Gemini-shaped response payloads (well-formed or adversarial), the filtering step SHALL return only items whose `explainer_id` is a member of the candidate id set and whose `relevance` lies in `[0.5, 1]`, and SHALL discard every other item regardless of how the payload is structured.

**Validates: Requirements 16.4, 10.6, 10.7**

### Property 14: Merge output is a duplicate-free, capped union of its inputs

For all pairs of direct-match and AI-match arrays (including arrays sharing explainer ids, containing duplicate ids within one array, or either being empty), `merge_results` SHALL return a list whose explainer ids are exactly the union of the ids present in both input arrays with no id repeated, truncated only when that union exceeds 20 items, in which case the 20 highest-combined-score items SHALL be kept.

**Validates: Requirements 16.5, 16.6, 12.1, 12.6**

### Property 15: Merge output is sorted by combined score with a deterministic tiebreak

For all merge outputs, the result list SHALL be non-increasing in `combined_score`, and for all adjacent pairs of equal `combined_score`, the earlier item SHALL have a title that is lexicographically less than or equal to the later item's title, with ties on title broken by ascending explainer id.

**Validates: Requirements 16.7, 12.3, 12.5**

### Property 16: Direct-only merge matches direct-only ordering

For all direct-match arrays and an empty AI-match array, the order produced by `merge_results` SHALL be identical to the order produced by sorting the direct-match array alone by `(category desc, title asc, id asc)`.

**Validates: Requirements 16.8**

### Property 17: Gemini failure modes degrade to direct-only results

For all queries, candidate lists, and Gemini failure modes (timeout, non-2xx status, malformed JSON, schema-violating JSON, missing API key), `search_run` SHALL return the same `results` list it would return with AI matching disabled entirely, differing only in `ai_status`.

**Validates: Requirements 16.9, 11.1, 11.2**

### Property 18: Lens validator accepts exactly the three defined values

For all strings, `validate_lens` SHALL accept the value if and only if it is exactly `visual_analogy`, `eli12`, or `technical_deep_dive`, and SHALL reject every other string including near-miss casing or whitespace variants.

**Validates: Requirements 16.10, 7.3**

### Property 19: Envelope success round trip

For all JSON-serializable data values, decoding the JSON string produced by the success envelope builder SHALL yield an object with `ok` equal to `true` and `data` deep-equal to the original value.

**Validates: Requirements 16.11**

### Property 20: Both-source items score at least as high as single-source items

For all explainers present in both a direct-match array and an AI-match array, `combined_score` applied to that explainer's merged entry SHALL be greater than or equal to `combined_score` computed from either source alone.

**Validates: Requirements 12.4**

### Property 21: Config resolution honors source priority

For all keys and for all combinations of presence/absence and value of that key across the environment-variable source, the Private_Root config source, and the `api/`-fallback config source, `config_resolve` SHALL return the value from the highest-priority source that defines the key (environment, then Private_Root, then `api/` fallback), and SHALL return `null` only when none of the three sources define the key.

**Validates: Requirements 19.5**

### Property 22: SQL lint flags exactly the forbidden constructs

For all SQL text, `sql_lint` SHALL report a `CREATE DATABASE` violation if and only if the text contains a `CREATE DATABASE` statement, a `USE` violation if and only if it contains a bare `USE` statement, a `DELIMITER`/procedure/trigger/event violation if and only if it contains one of those constructs, and a table-definition violation for a `CREATE TABLE` block if and only if that block is missing `IF NOT EXISTS`, `ENGINE=InnoDB`, or `utf8mb4` — with no violation reported for text containing none of these patterns.

**Validates: Requirements 20.9, 20.1, 20.2, 20.3, 20.4, 20.6**

### Property 23: Health readiness is the logical AND of its four checks

For all combinations of the four booleans (PHP version ok, required extensions available, database connectivity ok, uploads directory writable), the health endpoint's `ready` value SHALL equal the logical AND of exactly those four booleans, regardless of which combination is true or false.

**Validates: Requirements 21.2**

### Property 24: Health response and logs never contain configured secret values

For all configured secret values (`GEMINI_API_KEY`, database password) and for all simulated internal failure states (including exceptions whose message embeds a DSN, file path, or the secret itself), the serialized health response body SHALL NOT contain the secret value as a substring, and the data passed to the logger from the health endpoint SHALL NOT contain the secret value as a substring.

**Validates: Requirements 21.3**

### Property 25: Gemini probe cache respects the 60-second window

For all elapsed-time values since the last cached probe, requesting `?probe=gemini` SHALL return the cached result without issuing a new Gemini call when the elapsed time is strictly less than 60 seconds, and SHALL issue exactly one new Gemini call and refresh the cache when the elapsed time is 60 seconds or more.

**Validates: Requirements 21.8**

### Property 26: Missing-extension report is exact

For all subsets of the required extension list (`pdo_mysql`, `curl`, `json`, `mbstring`) treated as "currently loaded," the missing-extensions function SHALL report exactly the required extensions not in that subset, and SHALL report none when the subset is the full required list.

**Validates: Requirements 22.3**

### Property 27: Test-database guard accepts exactly names ending in `_test`

For all database name strings, the test-database guard SHALL permit running database tests if and only if the name ends with the literal suffix `_test`, rejecting every other name including names that merely contain `_test` elsewhere or omit the leading underscore.

**Validates: Requirements 22.6**

### Property 28: Health token comparison is exactly string equality

For all pairs of configured token and supplied token strings, the token-comparison function SHALL return true if and only if the two strings are identical, with the comparison implemented via a constant-time primitive so that behavior (not timing) matches plain string equality for every pair, including empty strings and strings differing only in the last character.

**Validates: Requirements 21.12**


## Error Handling

| Condition | Detection point | HTTP status | Envelope error | Requirement |
|---|---|---|---|---|
| Missing/invalid input (query, lens, limit, offset, user id shape) | `validation.php`, before any DB/Gemini call | 400 | Specific validation message | 3.2, 4.5, 6.5, 8.9, 9.8, 9.9 |
| No active user for an endpoint that requires one | `envelope_require_user()` | 401 | Generic auth message | 3.3, 6.6 |
| Explainer / version / user id not found | endpoint, after a `SELECT` returns no row | 404 | Generic not-found message | 3.4, 4.4, 8.7, 8.8 |
| Wrong HTTP method | endpoint bootstrap (`$_SERVER['REQUEST_METHOD']` switch) | 405 | Generic method message | 3.5, 13.5 |
| `credit_apply` would drive balance negative | `credit_service.php`, inside the transaction, before commit | 409 | Insufficient-credits message | 3.6, 5.4 |
| Any uncaught `Throwable` | top-level handler in each endpoint | 500 | Generic `"Internal server error"` | 3.7 |
| Missing required DB config key | `config_require()` call inside `db()` | 500 | Generic message, no key name or value | 2.7 |
| `HEALTH_ENABLED` not true | `api/health.php`, first check before any other logic | 404 | Same body as unknown-route 404 | 21.10 |
| `HEALTH_TOKEN` configured and missing/mismatched `X-Health-Token` | `api/health.php`, before any check runs | 403 | Generic forbidden message | 21.12 |
| Wrong HTTP method on `api/health.php` | endpoint bootstrap | 405 | Generic method message | 21.13 |
| A health sub-check throws (e.g. DB connect failure during the check itself) | caught locally inside `api/health.php`, per-check | 200 (reported as `false`/non-`ok` field, not an HTTP error) | N/A — field value only, no secret or trace in response | 21.1, 21.3 |

**Transaction/rollback discipline.** `credit_apply` tracks whether it opened the transaction itself (`PDO::inTransaction()` was false on entry) or is nested inside a caller's transaction. On any failure path (insufficient credits, unexpected DB error) it always issues `ROLLBACK` if it owns the transaction, which releases the `SELECT ... FOR UPDATE` row lock; if nested, it rethrows and lets the outer owner roll back, never leaving the connection in a half-open state (Requirement 5.12). The idempotency check (`SELECT ... FOR UPDATE` is not needed for the idempotency lookup itself, but the insert attempt relies on the unique index `(user_id, idempotency_key)` to resolve any race between two concurrent callers using the same key — the loser's insert fails with a unique-constraint violation, which is caught and converted into a re-select of the winner's row.

**Gemini error handling.** `gemini_client.php` never throws for ordinary failure modes (timeout, bad status, malformed JSON, schema violation, missing key); it always returns a structured `{ok: false, status, items: []}` so `search_service.php` can degrade without exception-based control flow across a network boundary. Only truly unexpected PHP-level errors (e.g. a bug in the client itself) propagate as exceptions, caught by the endpoint's top-level handler and reported as 500.

**Logging.** Server-side error logs include enough detail to debug (stack trace, SQL state, failure category) but responses never do. AI failure logs cap query text at 100 characters and never include `GEMINI_API_KEY` (Requirements 3.7, 10.14, 11.7).

## Testing Strategy

### Unit and integration tests (`tests/`, mirroring `api/lib/`)

- `tests/CreditServiceTest.*`: example-based tests for the happy path, the 409 rejection path, idempotent replay, reference-column storage, and nested-transaction composition (Requirement 17.3/17.4) — plus the property tests below for Requirement 15.
- `tests/ValidationTest.*`: example/edge-case tests for boundary values (0, 1, 100, 101, 1.5, "20", null) feeding into the limit/offset, lens, and query validators — plus property tests for Requirements 16.1–16.3, 16.10.
- `tests/EnvelopeTest.*`: example tests for each HTTP status mapping in the Error Handling table, plus the round-trip property for Requirement 16.11.
- `tests/SearchServiceTest.*`: example tests for empty-query rejection, control-character rejection, and the `ai_status` values under each degradation mode, using a mocked Gemini transport (no live network calls — Requirement 18.3, 18.5) — plus property tests for Requirements 16.4, 16.9.
- `tests/MergeTest.*`: property tests for Requirements 12 and 16.5–16.8, 16.10 (the merge function is pure, so this suite needs no database or mocks).
- `tests/GeminiClientTest.*`: example tests against a mocked HTTP layer for timeout, non-2xx, malformed JSON, and schema-violation cases, verifying the returned `status` and that no exception escapes.
- `tests/CreditConcurrencyTest.*`: a property/integration test against a real MySQL test database (Requirement 18.4) that spins up concurrent debit attempts via multiple PDO connections (or `pcntl_fork`/parallel requests) to exercise Property 5 (no double spend) and the `SELECT ... FOR UPDATE` lock.
- `tests/ConfigResolveTest.*`: property test for Requirement 19.5 (Property 21), covering every presence/absence combination of a key across the three sources; pure, no I/O needed beyond injecting fake source arrays.
- `tests/SqlLintTest.*`: property test for Requirement 20.9 (Property 22) feeding generated SQL snippets with and without each forbidden construct, plus an example-based check (not a property) that runs `sql_lint()` against every real file in `sql/` and asserts zero violations (Requirement 20.1-20.4, 20.6).
- `tests/SqlImportIdempotencyTest.*`: integration test (Requirement 20.10) that imports `schema.sql` then `seed.sql` twice into an empty local test database and asserts the second import is error-free with unchanged row counts. Not property-tested — the "input" is two fixed files, so randomized iteration adds nothing.
- `tests/HealthEndpointTest.*`: example tests for the 404-when-disabled, 403-token-mismatch, and 405-wrong-method paths (Requirements 21.10, 21.12, 21.13), using a mocked DB/filesystem/Gemini transport — plus property tests for Requirements 21.2 (Property 23), 21.3 (Property 24), and 21.8 (Property 25, with an injectable clock).
- `tests/ExtensionCheckTest.*`: property test for Requirement 22.3 (Property 26) over generated subsets of the required-extension list.
- `tests/TestDbGuardTest.*`: property test for Requirement 22.6 (Property 27) over generated database name strings.
- `tests/HealthTokenCompareTest.*`: property test for Requirement 21.12 (Property 28) over generated string pairs, asserting the comparison matches plain equality for every pair including adversarial near-matches.
- `tests/DeploymentBundleTest.*`: example test (not a property) that scans the intended upload file list and asserts `sql/`, `tests/`, `.kiro/`, `DEPLOY.md`, `.env`, and `config.local.php` are absent (Requirement 19.2, 19.6), and that no `vendor/autoload.php` require exists outside `composer.json`'s `require-dev` section (Requirement 19.9, 19.10).

### Property-based testing library

PHP property-based tests use **[Eris](https://github.com/giorgiosironi/eris)** (a mature QuickCheck-style library for PHP, integrating with PHPUnit) configured for a minimum of 100 iterations per property (`Eris\TestTrait::limitTo(100)` or the equivalent generator-run count). Each property test is tagged with a comment referencing its design property number, e.g.:

```php
// Feature: 01-catalog-and-search, Property 2: Ledger-sum invariant
public function testLedgerSumInvariant()
{
    $this->forAll(Generator\seq(Generator\tuple(Generator\int(), Generator\elements(['adjustment', 'seed_grant']))))
        ->then(function ($ops) { /* ... */ });
}
```

Properties 1–9 (Requirement 15) run against a real MySQL test database transaction per Requirement 18.4, since `credit_apply` is not a pure function (it performs row locking and persistence); each property test opens a fresh transaction-wrapped connection, seeds a wallet, runs the generated operation sequence, asserts the invariant, then rolls back to leave the test database clean. Properties 10–20 (Requirement 16, plus the merge-related Requirement 12 properties) are pure-function properties requiring no database or network and run fully in-memory. Properties 21, 22, 26, 27, and 28 are pure-function properties over generated strings/booleans and run fully in-memory with no database or network. Properties 23, 24, and 25 exercise `api/health.php`'s internal check functions directly (not the full HTTP endpoint) with injected fakes for the DB connection, filesystem check, logger, and clock, so they also require no real database or live Gemini call.

### What is intentionally not property-tested

HTTP wiring (status codes, method dispatch, cookie attributes, session regeneration), frontend rendering, SQL schema constraints, the two-file SQL double-import check (Requirement 20.10), Docker Compose/README/DEPLOY.md documentation content, and static file-list/packaging checks (Requirements 19.2, 19.6, 19.9-19.11, 22.1, 22.2, 22.4, 22.9, 22.10, 23.1-23.10) are example-based, integration-style, or plain documentation-presence checks (see Error Handling table and `tests/` files above) because they do not vary meaningfully with input in a way that benefits from randomized iteration — a handful of representative cases, or a single check of the real repository content, exercises every code path.
