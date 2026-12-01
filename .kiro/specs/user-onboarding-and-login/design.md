# Design Document

## Overview

This design replaces the demo-only `credits.php?action=switch` identity model with real email/password accounts, while keeping every existing data shape and code path that is not explicitly changed by the requirements.

The current system already treats "no active user id in Session" as the Guest case: `credits.php`, `search.php`, and `session.php` never require a user id except on `balance` and `ledger` (Requirement 1 is already satisfied by existing code and needs no change). What is missing is a way for a Guest to *become* a User other than picking a seeded Demo_Account from an open list. This design adds:

- A new `api/lib/auth_service.php` with `signup`, `login`, `logout`, `demo_mode_is_on`, and password/display-name/email validation.
- Three new actions (`signup`, `login`, `logout`) on the existing `api/credits.php`, following its existing `credits_dispatch(...)` pattern.
- An additive migration `sql/002_user_accounts.sql` adding `email`, `password_hash`, `is_demo`, `last_login_at` to `xit_users`, widening the `persona` CHECK to include `member`, and adding `xit_auth_attempts` for Login_Throttle.
- A new Entry_Type `signup_grant` registered in `api/lib/entry_types.php`, applied through the existing `credit_apply()` — no changes to `credit_service.php` itself.
- Frontend changes: a new `public/js/auth.js` owning the Onboarding_Dialog and the Auth_Header_Control, replacing the always-visible persona bar with an auth-aware header; `public/js/persona.js` is cut down to a dev-only control gated by the `demo_mode` flag from `me`.
- `me` gains a `demo_mode` boolean; `users`/`switch` become Demo_Mode-gated (404 when off) and `users` is restricted to Demo_Accounts.

No new endpoint file is added — `credits.php` is the existing identity/wallet domain file, matching `structure.md`'s "extend an existing domain file before creating a new one."

## Architecture

```mermaid
flowchart TD
    subgraph Frontend [public/js]
        AuthJS[auth.js\nOnboarding_Dialog + Auth_Header_Control]
        PersonaJS[persona.js\nDEV-only switcher, gated by demo_mode]
        SearchJS[search.js]
        LedgerJS[ledger.js]
        ApiJS[api.js\nfetch wrapper]
    end

    subgraph API [api/]
        CreditsPHP[credits.php\n+signup +login +logout]
        SearchPHP[search.php]
    end

    subgraph Lib [api/lib]
        AuthService[auth_service.php\nNEW]
        CreditService[credit_service.php\nunchanged]
        Session[session.php\n+session_destroy helper]
        EntryTypes[entry_types.php\n+signup_grant]
        Config[config.php\nunchanged]
    end

    DB[(MySQL\nxit_users, xit_wallets,\nxit_credit_ledger,\nxit_auth_attempts NEW)]

    AuthJS -- "fetch POST/GET" --> ApiJS --> CreditsPHP
    PersonaJS -- "fetch" --> ApiJS
    CreditsPHP --> AuthService
    CreditsPHP --> CreditService
    CreditsPHP --> Session
    AuthService --> CreditService
    AuthService --> Config
    AuthService --> DB
    CreditService --> DB
```

**Why extend `credits.php` instead of a new file:** `credits.php` already owns Session reads/writes and the `xit_users`/`xit_wallets` tables (`structure.md` placement rule: "Extend an existing domain file before creating a new one"). `auth_service.php` holds validation, hashing, and throttle logic so `credits.php` stays a thin dispatcher, matching the existing `credits_dispatch()` structure where each `case` does input shape checking and delegates.

**Why `credit_apply()` is untouched:** it already supports everything the Signup_Grant needs — a transaction-joining write, an idempotency key, and entry-type validation via the registry. Requirement 10.5 (replay returns the original entry) is exactly what `credit_apply()` already does for existing idempotency keys (see `credit_find_by_key`).

## Components and Interfaces

### `api/lib/auth_service.php` (new)

```php
// Config-backed flags
function auth_demo_mode_is_on(): bool;                 // DEMO_MODE==='1' && APP_ENV!=='production'
function auth_starter_credits(): int;                  // STARTER_CREDITS, default 50, clamped [0,1000]

// Validation (throws ApiError(400) naming the field; pure, no DB)
function auth_validate_email(string $email): string;    // lowercases, FILTER_VALIDATE_EMAIL, 3-254 chars
function auth_validate_password(string $password): string; // 8-72 bytes
function auth_validate_display_name(string $name): string; // 2-40 chars, trimmed

// Throttle (xit_auth_attempts)
function auth_throttle_check(PDO $pdo, string $email, string $ip): void;      // throws ApiError(429)
function auth_throttle_record_failure(PDO $pdo, string $email, string $ip): void;
function auth_throttle_clear(PDO $pdo, string $email): void;

// Core flows (each opens/owns its own transaction)
function auth_signup(PDO $pdo, string $email, string $password, string $displayName): array; // {id,display_name,balance}
function auth_login(PDO $pdo, string $email, string $password, string $ip): array;            // {id,display_name,balance}
function auth_logout(): void;                            // delegates to session_destroy()

// Demo-mode-gated user listing
function auth_list_demo_users(PDO $pdo): array;          // only is_demo=1 rows: id, display_name, persona
```

`auth_signup` and `auth_login` take a `PDO` so they are testable against the real test database the same way `credit_apply` tests already work (`tests/CreditTestCase.php` pattern), and so the same connection participates in one transaction with `credit_apply`.

### `api/credits.php` changes

- Add three `case` branches to `credits_dispatch()`: `signup`, `login`, `logout`, following the existing pattern (`credits_require_method`, body-shape checks, delegate, return array for the envelope).
- `me` gains `demo_mode` in its returned array.
- `users` calls `auth_list_demo_users()` instead of selecting all users, and throws `ApiError(404, ...)` up front when `auth_demo_mode_is_on()` is false.
- `switch` throws `ApiError(404, ...)` up front when Demo_Mode is off; when on, it loads the target user and additionally rejects (404) when the target's `is_demo` is not 1 (Requirement 9.5).
- A new helper `credits_require_json_content_type()` and `credits_require_body_size_limit()` run before parsing the body for `signup` and `login` only (Requirement 5.2, 5.4); `switch` and `logout` keep today's form-tolerant body reading since they carry no password.
- `credits_main()` passes the client IP (`$_SERVER['REMOTE_ADDR']`) and the `Content-Type`/`CONTENT_LENGTH` server values into the dispatcher alongside the existing `$getUserId`/`$setUserId` callables, keeping `credits_dispatch()` pure of global state for tests.

### `api/lib/session.php` changes

- Add `session_destroy_safe(): void` — unsets `$_SESSION`, calls `session_destroy()`, and clears the session cookie (used by `logout`). Keeps `session_clear_user()` as-is for other callers (none currently exist outside tests, but it is kept for compatibility since nothing in the requirements asks for its removal).

### `api/lib/entry_types.php` changes

- Add one line: `entry_type_register('signup_grant');` alongside the existing `seed_grant`/`adjustment` bootstrap calls.

### `sql/002_user_accounts.sql` (new)

Additive only, each statement idempotent on re-run:
- `ALTER TABLE xit_users ADD COLUMN IF NOT EXISTS email ...` — MySQL 8.0 (per `docker-compose.yml`, `mysql:8.0`) supports `ADD COLUMN IF NOT EXISTS`, so re-import is safe without the `INSERT IGNORE` idiom `seed.sql` relies on for rows.
- Drop and recreate the `persona` CHECK constraint to add `member` (MySQL CHECK constraints cannot be alterered in place pre-8.0.16 but the project targets MySQL 8.0, which supports `ALTER TABLE ... DROP CHECK ...` / `ADD CONSTRAINT ... CHECK ...`); guarded with a check in the script (see Testing Strategy) so re-running the file does not error when the constraint has already been dropped/recreated with the same definition — statements use `ALTER TABLE ... DROP CHECK IF EXISTS` then unconditionally `ADD CONSTRAINT`.
- `UPDATE xit_users SET is_demo = 1 WHERE display_name IN ('Demo Creator','Demo Collaborator')` — naturally idempotent (same result every run).
- `CREATE TABLE IF NOT EXISTS xit_auth_attempts (...)`.

### Frontend: `public/js/auth.js` (new)

Owns:
- The Auth_Header_Control: renders "Log in"/"Sign up" buttons for a Guest, or the credit pill plus an account menu (with "Log out") for a Member. Replaces the persona-rendering half of today's `persona.js`.
- The Onboarding_Dialog: a `<dialog>`-based modal with a sign-up form (email, password, display name) and a login form (email, password), a toggle between them, focus trap, Escape-to-close, and labelled fields (Requirement 7.9).
- `window.Auth.current()`, exposing the active user the same shape `window.Persona.current()` used to (`{id, display_name, balance}` plus now implicitly Member-only, no `persona` field needed by the UI).
- Dispatches `auth:changed` on `document` with `detail: { user }` — a new event name distinct from `persona:changed` so `ledger.js` and `drawer.js` are updated to listen for the new event (Requirement 7.11). `persona:changed` is kept emitted too, only while Demo_Mode is on, so the DEV switcher's own listeners (if any are added later) keep working; `ledger.js` switches its listener to `auth:changed`.
- `Gated_Action` interception: a small helper `Auth.requireMember(fn)` that callers (`ledger.js`'s "open ledger" trigger, a future "Generate" button) wrap their action in; if no Member is active it opens the Onboarding_Dialog and queues `fn` to run after a successful `auth:changed`, otherwise it calls `fn` immediately.

### Frontend: `public/js/persona.js` (trimmed)

- On init, calls `credits?action=me`. If `data.demo_mode` is false, the module renders nothing and does not call `users` (Requirement 9.6 — no load/render at all, not just hidden).
- If `demo_mode` is true, renders the existing segmented DEV control, calls `users` (now Demo_Account-only), and `switch`, same as today, but labelled as a separate "DEV" block per Requirement 9.7 and wired to also dispatch `auth:changed` on switch so the header/ledger stay in sync with the demo persona.

### `public/index.html` changes

- Replace `#persona-bar`/`#persona-prompt` wording ("Pick a demo persona…") with a generic Auth_Header_Control container (`#auth-bar`) plus a separate `#persona-dev-bar` for the DEV-only control, and add the Onboarding_Dialog markup (or have `auth.js` build it, matching how `ledger.js`/`drawer.js` build their own DOM today). Script tags add `js/auth.js` before `js/persona.js`.

## Data Models

### `xit_users` (altered, additive)

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED PK | unchanged |
| `display_name` | VARCHAR(80) UNIQUE | unchanged; uniqueness already case-sensitive at the index level but the project's default collation `utf8mb4_unicode_ci` is case-insensitive, so the existing unique index already satisfies Requirement 3.4 ("compared case-insensitively") with no change |
| `persona` | VARCHAR(20) | CHECK widened to `('creator','collaborator','member')` |
| `email` | VARCHAR(254) NULL, UNIQUE | new; stored lowercase by `auth_validate_email()`; NULL for Demo_Accounts |
| `password_hash` | VARCHAR(255) NULL | new; NULL for Demo_Accounts |
| `is_demo` | TINYINT(1) NOT NULL DEFAULT 0 | new |
| `last_login_at` | DATETIME NULL | new |
| `created_at` | DATETIME | unchanged |

Because `utf8mb4_unicode_ci` is case-insensitive, the unique index on `email` already enforces Requirement 2.8/3.8's case-insensitive uniqueness without a generated column.

### `xit_auth_attempts` (new)

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED PK AUTO_INCREMENT | |
| `attempt_type` | VARCHAR(20) | `'login_failure'` today; left as a free string like `entry_type` so later specs add types without ALTER |
| `email` | VARCHAR(254) NOT NULL | stored lowercase |
| `ip_address` | VARCHAR(45) NOT NULL | supports IPv6 |
| `created_at` | DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP | |

Indexed on `(email, created_at)` and `(ip_address, created_at)` for the rolling 15-minute Login_Throttle window query. No unique key — intentionally append-only so concurrent failures never collide. `auth_throttle_clear()` deletes rows by email on success (Requirement 4.8); it does not need to delete by IP because the 15-minute window naturally ages old rows out, and deleting by IP from a successful login under a *different* email would be incorrect (the IP might be shared, e.g. NAT).

### `xit_credit_ledger` (no schema change)

The Signup_Grant row:

| Column | Value |
|---|---|
| `amount` | `STARTER_CREDITS` (0 means no row is inserted at all, per Requirement 3.6) |
| `entry_type` | `signup_grant` |
| `reference_type` | `user` |
| `reference_id` | the new Member's id |
| `idempotency_key` | `signup_grant` |

Because `xit_credit_ledger`'s unique key is `(user_id, idempotency_key)`, the literal string `signup_grant` is a safe idempotency key per user without needing the user id embedded in it.

### Config keys (new, read through `api/lib/config.php`'s existing `config_get`/`config_require`)

| Key | Default | Notes |
|---|---|---|
| `STARTER_CREDITS` | `50` | clamped to `[0, 1000]` by `auth_starter_credits()`; an out-of-range configured value is clamped rather than erroring, so a bad deploy config degrades safely instead of breaking signup |
| `DEMO_MODE` | off | already described in `product.md`; `'1'` turns it on, anything else (including unset) is off |
| `APP_ENV` | unset | `'production'` forces Demo_Mode off regardless of `DEMO_MODE` |

No new functions are added to `config.php` itself; `auth_service.php` calls the existing generic `config_get()`/`config_require()`.

## Correctness Properties

*A property is a characteristic or behavior that should hold true across all valid executions of a system — essentially, a formal statement about what the system should do. Properties serve as the bridge between human-readable specifications and machine-verifiable correctness guarantees.*

### Redundancy Review

Before finalizing, the prework's testable items were reviewed for redundancy:

- Requirements 3.1, 3.7, and 10.3 all describe facts about the *same* successful signup transaction (persona, hash presence, wallet presence, the Signup_Grant's reference fields, and the returned envelope contract). These are combined into **Property 3** (signup produces a consistent Member+Wallet+Grant) and **Property 4** (signup's output contract), rather than four separate properties that would all run against the same generated input.
- Requirement 3.5's "grant shape" is folded into Property 3 above instead of standing alone.
- Requirement 10.4 ("no wallet balance below zero after any sequence of sign-ups, logins, logouts") is kept as **Property 15**; it subsumes the narrower observation that login/logout alone cannot change a balance, since a sequence that is all logins/logouts is a special case of the general sequence property.
- Requirement 9.2 ("missing/empty/non-1 `DEMO_MODE` implies off") is the false-branch of the single boolean formula in **Property 11** (9.1) and is not restated separately.
- Requirement 10.2 ("auth_service changes balance only through `credit_apply`") has no independent external signature to assert beyond what **Property 3**'s wallet-equals-ledger-sum clause already guarantees, so it is not a separate property.
- Requirement 10.6 and 6.5 restate shape/exposure guarantees already captured by **Property 13** (`me` shape) and **Property 10** (Demo_Mode user listing), so no new property is added for them.

### Property 1: Search is read-only and guest-equivalent

*For any* search query and *for any* session state (no active user, or an active Member, or an active Demo_Account) with any pre-existing wallet balance, running the search produces the same result set and envelope shape for a given query regardless of session state, and leaves every wallet balance in the database unchanged.

**Validates: Requirements 1.1, 1.3**

### Property 2: Email validation accepts exactly well-formed, length-bounded addresses

*For all* strings, `auth_validate_email` accepts the string if and only if it is 3 to 254 characters long and passes PHP `FILTER_VALIDATE_EMAIL`, and on acceptance returns the lowercased form of the input.

**Validates: Requirements 2.8, 3.2, 3.8**

### Property 3: Successful signup produces a consistent Member, Wallet, and Signup_Grant

*For any* email, password, and display name that independently pass validation and are not already registered, `auth_signup` creates exactly one `xit_users` row with `persona = 'member'` and a non-null `password_hash` that verifies against the submitted password, exactly one `xit_wallets` row for that user, and — when `STARTER_CREDITS` is greater than zero — exactly one `xit_credit_ledger` row with `entry_type = 'signup_grant'`, `idempotency_key = 'signup_grant'`, `reference_type = 'user'`, `reference_id` equal to the new user's id, and `amount` equal to `STARTER_CREDITS`; the resulting wallet balance equals that amount.

**Validates: Requirements 3.1, 3.5, 3.6, 10.3**

### Property 4: Signup's output contract

*For any* successful signup, the returned data has integer `id`, string `display_name`, and integer `balance` fields whose values match the row created in Property 3, and the Session afterward holds that `id` as the active user.

**Validates: Requirements 3.7**

### Property 5: Password length validation accepts exactly the 8-to-72-byte range

*For all* strings, `auth_validate_password` accepts the string if and only if its byte length is between 8 and 72 inclusive.

**Validates: Requirements 3.3**

### Property 6: Display name validation accepts exactly length-bounded, case-insensitively-unique names

*For all* strings and *for any* existing set of display names, `auth_validate_display_name` accepts the string if and only if its length is between 2 and 40 characters and no existing display name matches it case-insensitively.

**Validates: Requirements 3.4, 3.9**

### Property 7: Invalid or duplicate signup input creates nothing

*For any* signup request where at least one field is invalid, or the email already belongs to a User (in any letter case), or the display name already belongs to a User (compared case-insensitively), `auth_signup` creates no new row in `xit_users`, `xit_wallets`, or `xit_credit_ledger`, and the API responds with HTTP 400 naming the invalid field, or HTTP 409 for the duplicate case.

**Validates: Requirements 3.8, 3.9, 3.10**

### Property 8: Signup transaction failure leaves no partial state

*For any* point of injected failure during the signup transaction (user insert, wallet insert, or Signup_Grant application), after the failure no row for that attempted email exists in `xit_users`, `xit_wallets`, or `xit_credit_ledger`.

**Validates: Requirements 3.11**

### Property 9: Wallet balance equals the sum of that Member's ledger amounts

*For all* Members created by `auth_signup`, the `xit_wallets.balance` for that Member equals the sum of `xit_credit_ledger.amount` for that Member's user id.

**Validates: Requirements 3.12**

### Property 10: Login succeeds exactly for correct, enabled credentials and always reports one uniform error otherwise

*For any* email and password, `auth_login` succeeds (starts a Session, updates `last_login_at`, returns the id/display_name/balance contract) if and only if the email belongs to a Member, the password matches that Member's stored hash, and the Member is not flagged `is_demo`; in every other case — unknown email, wrong password, or a Demo_Account's email — `auth_login` fails with the exact same HTTP 401 error text "Invalid email or password".

**Validates: Requirements 4.1, 4.2**

### Property 11: Login Throttle blocks the sixth attempt within the window regardless of credentials

*For any* email and client IP address, once 5 failed login attempts have been recorded for that email or that IP within the rolling 15-minute window, the next login attempt for that email (with any password, including the correct one) returns HTTP 429 and `password_verify` is never invoked.

**Validates: Requirements 4.7**

### Property 12: Successful login clears prior failures for that email

*For any* email with between 0 and 4 recorded failed attempts (staying under the throttle), a subsequent successful login leaves zero failed-attempt rows for that email in `xit_auth_attempts`.

**Validates: Requirements 4.8**

### Property 13: No identity response ever contains a password or password hash

*For any* `signup`, `login`, or `logout` request — successful or not, across every HTTP status this spec introduces (200, 400, 401, 409, 413, 415, 429) — the JSON response body contains neither the raw submitted password nor any value matching a `password_hash`-produced hash pattern (`$2y$`, `$argon2`).

**Validates: Requirements 4.9, 5.4**

### Property 14: Oversized or wrongly-typed signup/login bodies are rejected before processing

*For any* request to `signup` or `login`, if the `Content-Type` is not exactly `application/json`, the API returns HTTP 415; if the request body exceeds 4096 bytes, the API returns HTTP 413; in both cases no row is created and no password is read.

**Validates: Requirements 5.2, 5.4**

### Property 15: No sequence of signup, login, and logout drives a wallet negative

*For any* sequence of signup, login, and logout operations applied to any starting set of Members, every `xit_wallets.balance` remains greater than or equal to zero after every operation in the sequence.

**Validates: Requirements 10.4**

### Property 16: `me` reports exactly the active user's public fields and the current Demo_Mode flag, and never another user's secrets

*For any* session state (guest, an active Member, or an active Demo_Account) and *for any* combination of `DEMO_MODE`/`APP_ENV` configuration, `credits.php?action=me` returns `user: null` for a guest or the active user's `id`/`display_name`/`balance` otherwise, together with a `demo_mode` boolean matching Property 17's formula, and the response never contains an `email` or `password_hash` key for any user.

**Validates: Requirements 6.1, 6.2**

### Property 17: A stale session user id is treated as a guest and cleared

*For any* user id stored in the Session that does not correspond to an existing `xit_users` row, the next request is treated as coming from a guest and the Session no longer holds that id afterward.

**Validates: Requirements 6.3**

### Property 18: Demo_Mode is on exactly when the configuration formula holds

*For all* string values of `DEMO_MODE` and `APP_ENV` (including unset), `auth_demo_mode_is_on()` returns true if and only if `DEMO_MODE` equals the literal string `"1"` and `APP_ENV` does not equal `"production"`.

**Validates: Requirements 9.1, 9.2**

### Property 19: Demo_Mode gates `users` and `switch` regardless of request parameters

*For any* request to the `users` or `switch` action and *for any* configuration under which Property 18 evaluates to false, both actions return HTTP 404 regardless of any other submitted parameter.

**Validates: Requirements 9.3**

### Property 20: `users` lists exactly the Demo_Accounts with only public fields

*For any* set of existing Users mixing Demo_Accounts and Members, when Demo_Mode is on, `auth_list_demo_users` returns exactly the rows with `is_demo = 1`, each with only `id`, `display_name`, and `persona`, and omits every Member.

**Validates: Requirements 9.4**

### Property 21: `switch` accepts exactly Demo_Account ids when Demo_Mode is on

*For any* existing user id and *for any* configuration where Demo_Mode is on, `switch` succeeds if and only if that id's `is_demo` flag is 1; otherwise it returns HTTP 404.

**Validates: Requirements 9.5**

### Property 22: Activating a Demo_Account leaves its balance/ledger/me behavior unchanged

*For any* Demo_Account and its existing wallet and ledger rows, switching the Session to that Demo_Account and then calling `balance`, `ledger`, and `me` returns the same values as before this spec's changes.

**Validates: Requirements 9.10**

### Property 23: Replaying the Signup_Grant idempotency key returns the original, never a duplicate

*For any* Member id created by `auth_signup`, calling `credit_apply` again with that user id, the same amount, entry type `signup_grant`, and idempotency key `signup_grant` returns the original `LedgerEntry` unchanged and inserts no second row.

**Validates: Requirements 10.5**

### Property 24: The migration is idempotent and preserves pre-existing data

*For any* database state produced by applying `sql/schema.sql` and an arbitrary set of existing users, wallets, and ledger entries, applying `sql/002_user_accounts.sql` once or twice in a row leaves identical schema and row counts, and every pre-existing `xit_wallets.balance` value and `xit_credit_ledger` row is unchanged (byte-identical) afterward.

**Validates: Requirements 2.6, 2.7**

### Frontend state shapes

- `GET credits.php?action=me` → `{ user: {id, display_name, balance} | null, demo_mode: boolean }` (adds `demo_mode`; drops `persona` from the public shape per Requirement 8.3 — the Frontend never needs it since there is no role choice to render).
- `POST credits.php?action=signup` body `{ email, password, display_name }` → `{ id, display_name, balance }`, starts Session.
- `POST credits.php?action=login` body `{ email, password }` → `{ id, display_name, balance }`, starts Session.
- `POST credits.php?action=logout` → `{}` on success, always 200 even for a Guest (Requirement 4.6).

## Error Handling

All errors flow through the existing `ApiError`/`envelope_error`/`envelope_handle` machinery in `api/lib/envelope.php` — no new error-handling mechanism is introduced. `auth_service.php` functions throw `ApiError` with the status codes below; `credits_dispatch()` lets them propagate exactly as it already does for `credit_service.php`'s `ApiError`/`InsufficientCreditsError`.

| Condition | Status | Error text | Source |
|---|---|---|---|
| Missing/invalid email, password, or display name on signup | 400 | Names the failing field, e.g. `Invalid email: ...` | `auth_validate_*` |
| Email already registered (any case) | 409 | `Email already registered` | `auth_signup` (unique index + pre-check) |
| Display name already registered (any case) | 409 | `Display name already taken` | `auth_signup` |
| Unknown email, wrong password, or Demo_Account email on login | 401 | `Invalid email or password` (identical text in all three cases) | `auth_login` |
| Login Throttle limit reached | 429 | `Too many attempts. Try again later.` | `auth_throttle_check`, called before any password verification |
| Wrong HTTP method on `signup`/`login`/`logout` | 405 | `Method not allowed: use POST` | `credits_require_method` (existing helper, reused) |
| `Content-Type` not `application/json` on `signup`/`login` | 415 | `Content-Type must be application/json` | new `credits_require_json_content_type` |
| Body exceeds 4096 bytes on `signup`/`login` | 413 | `Request body too large` | new `credits_require_body_size_limit`, checked via `CONTENT_LENGTH` before reading the body, with a defensive re-check of `strlen($raw)` after reading in case the header is absent or wrong |
| `users`/`switch` requested while Demo_Mode is off | 404 | `Not found` | `credits_dispatch`, checked first in both branches |
| `switch` targets a Member id while Demo_Mode is on | 404 | `User not found` (reuses the existing message so Demo_Mode-off and invalid-id look the same to a client probing ids) | `credits_dispatch` |
| Any unexpected `Throwable` inside `auth_*` | 500 | `Internal server error` (generic; detail logged server-side via `error_log`) | existing `envelope_handle` top-level catch, unchanged |

**Transaction safety:** `auth_signup` opens its own transaction (mirroring `credit_apply`'s "own transaction only if none is active" pattern) spanning the `xit_users` insert, the `xit_wallets` insert, and the `credit_apply()` call for the Signup_Grant. A duplicate-key violation on `email` or `display_name` (unique indexes) is caught, mapped to 409, and the transaction is rolled back — this is the DB-level backstop for Property 7/3.13 under races that a pre-check cannot fully prevent (two requests both passing the pre-check, then one losing the unique-index race).

**Login Throttle failure mode:** if the `xit_auth_attempts` insert itself fails (e.g. transient DB error), the login attempt still proceeds rather than being blocked by a logging failure — throttle recording failures are caught, logged via `error_log`, and swallowed, so a degraded throttle log never turns into a denial-of-service against legitimate logins.

## Testing Strategy

**Unit tests** (new files under `tests/`, mirroring `api/lib/` the way `CreditServiceTest.php` mirrors `credit_service.php`):

- `tests/AuthServiceValidationTest.php` — example/boundary tests for `auth_validate_email`, `auth_validate_password`, `auth_validate_display_name` at the exact length boundaries (2, 3, 40, 72, 73, 254, 255 chars) and malformed-email shapes.
- `tests/AuthServiceDemoModeTest.php` — example tests for the `DEMO_MODE`/`APP_ENV` boolean formula edge cases (missing, empty, `"0"`, `"1"`, trailing whitespace) and the `production` override.
- `tests/AuthServiceLoginTest.php` — example tests for the uniform 401 text across the three failure causes, the dummy-hash timing-safety call, and the rehash-on-login scenario (Requirement 4.4), using a hash deliberately generated with weaker `password_hash` cost options.
- `tests/AuthServiceThrottleTest.php` — example tests for the 429 response and for `auth_throttle_clear` after success.
- `tests/CreditsIdentityEndpointTest.php` — example tests for 405/415/413 responses, the `logout`-as-guest 200 case, and the `me`/`users`/`switch` Demo_Mode-gating 404s, following the `EndpointsDbTest.php` pattern of calling `credits_dispatch()` directly with injected callables.
- `tests/SqlUserAccountsMigrationTest.php` — mirrors `tests/SqlImportIdempotencyTest.php`'s scratch-database pattern: import `schema.sql` + `seed.sql`, seed arbitrary extra rows, snapshot row counts and `xit_wallets.balance`/`xit_credit_ledger` values, import `002_user_accounts.sql` twice, and assert the snapshot is unchanged in count and values (covers Requirement 12.7 as a concrete example; Property 24 below covers the generated-data version).
- `tests/AuthServiceNoSecretLeakTest.php` — runs every identity action in every outcome branch (success, 400, 401, 409, 413, 415, 429) and asserts the raw JSON body never contains the submitted password or a `$2y$`/`$argon2` hash substring (Requirement 12.8, concretizing Property 13).
- Concurrency: `tests/AuthServiceConcurrencyTest.php`, following `tests/CreditConcurrencyTest.php` + `tests/CreditConcurrencyWorker.php`'s pattern of spawning a second PHP process against the same test database, asserting two concurrent signups with the same email yield exactly one success and one 409 (Requirement 12.3, Property 3.13 — kept as a low-iteration concurrency test rather than 100-iteration PBT, matching the existing `CreditConcurrencyTest` precedent for the same cost reason).

**Property tests** (PHP, using the project's existing property-testing library — `giorgiosironi/eris`, already used by `CreditServiceProperty*Test.php` per `composer.json`; each test runs a minimum of 100 iterations and is tagged with a comment referencing its design property):

- `tests/AuthServiceProperty1Test.php` — Property 1 (search is read-only and guest-equivalent): generate a session state and a query from the seeded catalog's terms; assert identical envelope and unchanged balances.
- `tests/AuthServiceProperty2Test.php` — Property 2 (email validation): generate random strings including many near-miss email shapes (missing `@`, double `@`, trailing dot, unicode, boundary lengths 2/3/254/255) and assert acceptance matches `FILTER_VALIDATE_EMAIL` plus length bounds.
- `tests/AuthServiceProperty3Test.php` — Property 3 (signup produces consistent Member/Wallet/Grant): generate valid email/password/display-name triples; assert the row and grant invariants.
- `tests/AuthServiceProperty5Test.php` — Property 5 (password length): generate random byte strings of varying length (including multi-byte UTF-8 near the 72-byte boundary) and assert acceptance matches the byte-length bound exactly.
- `tests/AuthServiceProperty6Test.php` — Property 6 (display name validation + case-insensitive uniqueness): generate random name strings and casing variants of an existing name.
- `tests/AuthServiceProperty7Test.php` — Property 7 (invalid/duplicate signup creates nothing): generate invalid field combinations and duplicate-casing emails/names; assert zero new rows and correct status.
- `tests/AuthServiceProperty9Test.php` — Property 9 (wallet equals ledger sum for Members): generate random valid signups and assert the invariant, following the style of the existing `CreditServiceProperty*Test.php` reconciliation tests.
- `tests/AuthServiceProperty10Test.php` — Property 10 (uniform login outcome): generate random email/password pairs against a mix of existing Members and Demo_Accounts.
- `tests/AuthServiceProperty11Test.php` — Property 11 (throttle blocks the 6th attempt): generate 0-10 prior recorded failures and assert the 429 boundary at exactly 5.
- `tests/AuthServiceProperty15Test.php` — Property 15 (no sequence drives a wallet negative): generate random sequences of signup/login/logout and assert the invariant after each step, mirroring `CreditServiceProperty*Test.php`'s sequence-generation style.
- `tests/AuthServiceProperty18Test.php` — Property 18 (Demo_Mode formula): generate random strings (including `null`, empty, mixed case, whitespace) for `DEMO_MODE` and `APP_ENV` and assert the boolean formula.
- `tests/AuthServiceProperty20Test.php` / `Property21Test.php` — generate random mixes of Demo_Accounts and Members and random target ids for `users`/`switch`.
- `tests/AuthServiceProperty24Test.php` — Property 24 (migration idempotence and preservation): generate a random set of pre-existing users/wallets/ledger rows in a scratch database (mirroring `SqlImportIdempotencyTest`'s scratch-DB-per-test pattern), apply the migration twice, and assert the snapshot is unchanged.

Properties describing purely architectural or static facts (e.g. "schema changes live only in the migration file", "DB access uses PDO prepared statements", "frontend never stores a password") are enforced by code review and the existing `tests/SqlFilesLintTest.php`/`DeploymentBundleTest.php`-style static checks rather than by new property tests, per the Prework's "not testable" classifications.

**Frontend tests:** `auth.js`'s Onboarding_Dialog (focus trap, Escape close, field labels, disabled-while-submitting, error display preserving entered email/display name) and the `auth:changed` wiring in `ledger.js`/`persona.js` are covered by targeted DOM-level example tests (no PBT — see Prework §7), consistent with there being no existing JS test runner in `tests/`; these are added as plain browser-run assertions or deferred to manual QA checklist in `DEPLOY.md` if no JS test runner is introduced, since introducing one is outside this spec's scope unless explicitly requested.
