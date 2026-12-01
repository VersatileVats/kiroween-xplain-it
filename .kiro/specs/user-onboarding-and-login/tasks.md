# Implementation Plan: User Onboarding and Login

## Overview

Implementation is in PHP 8.x (the design uses concrete PHP). The plan builds bottom-up: migration and registry changes, then `api/lib/auth_service.php` (validation, signup, login, throttle), then `api/lib/session.php`, then `api/credits.php` wiring, then the frontend (`auth.js`, trimmed `persona.js`, header and dialog). Each stage ends with its tests close to the code. Balance changes go only through the existing `credit_apply()`.

## Tasks

- [x] 1. Migration, entry type, and configuration
  - [x] 1.1 Create `sql/002_user_accounts.sql`
    - Add `email` (unique, nullable), `password_hash`, `is_demo`, `last_login_at` to `xit_users` using `ADD COLUMN IF NOT EXISTS`
    - Drop and recreate the `persona` CHECK to allow `member`, `creator`, `collaborator` (re-runnable)
    - Set `is_demo = 1` for `Demo Creator` and `Demo Collaborator`
    - Create `xit_auth_attempts` with indexes on `(email, created_at)` and `(ip_address, created_at)`
    - Confirm `sql/seed.sql` run after the migration leaves one copy of each seeded row and `is_demo = 1`
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 11.3_

  - [x] 1.2 Register the `signup_grant` entry type
    - Add `entry_type_register('signup_grant');` in `api/lib/entry_types.php`
    - _Requirements: 10.1_

  - [x] 1.3 Update environment, docker, and bundle configuration
    - Add `DEMO_MODE=0`, `APP_ENV=production`, `STARTER_CREDITS=50` with placeholder comments to `.env.example`
    - Set `DEMO_MODE=1` and `APP_ENV=local` in `docker-compose.yml`
    - Ensure `scripts/make-bundle.php` and `deploy/bundle-manifest.json` exclude any file that enables Demo_Mode, and include `sql/002_user_accounts.sql`
    - _Requirements: 9.8, 9.9_

  - [ ]* 1.4 Write migration idempotency test
    - Create `tests/SqlUserAccountsMigrationTest.php` following the scratch-database pattern of `SqlImportIdempotencyTest.php`
    - Import schema and seed, snapshot balances and ledger, apply the migration twice, assert nothing changed; also import seed after the migration
    - _Requirements: 2.6, 2.7, 11.3, 12.7_

  - [ ]* 1.5 Write property test for migration idempotence and data preservation
    - **Property 24: The migration is idempotent and preserves pre-existing data**
    - Create `tests/AuthServiceProperty24Test.php`
    - **Validates: Requirements 2.6, 2.7**

- [x] 2. Auth service: validation and Demo_Mode
  - [x] 2.1 Create `api/lib/auth_service.php` with pure helpers
    - Implement `auth_demo_mode_is_on()`, `auth_starter_credits()` (clamped 0 to 1000, default 50)
    - Implement `auth_validate_email()` (lowercase, 3 to 254, `FILTER_VALIDATE_EMAIL`), `auth_validate_password()` (8 to 72 bytes), `auth_validate_display_name()` (trimmed, 2 to 40 chars); throw `ApiError(400)` naming the field
    - Use `config_get()` for config values
    - _Requirements: 2.8, 3.2, 3.3, 3.4, 3.10, 9.1, 9.2_

  - [ ]* 2.2 Write property test for email validation
    - **Property 2: Email validation accepts exactly well-formed, length-bounded addresses**
    - Create `tests/AuthServiceProperty2Test.php`
    - **Validates: Requirements 2.8, 3.2, 3.8**

  - [ ]* 2.3 Write property test for password length validation
    - **Property 5: Password length validation accepts exactly the 8-to-72-byte range**
    - Create `tests/AuthServiceProperty5Test.php`
    - **Validates: Requirements 3.3**

  - [ ]* 2.4 Write property test for the Demo_Mode formula
    - **Property 18: Demo_Mode is on exactly when the configuration formula holds**
    - Create `tests/AuthServiceProperty18Test.php`
    - **Validates: Requirements 9.1, 9.2**

  - [ ]* 2.5 Write unit tests for validation and Demo_Mode
    - Create `tests/AuthServiceValidationTest.php` (boundaries 2, 3, 40, 72, 73, 254, 255) and `tests/AuthServiceDemoModeTest.php` (missing, empty, "0", "1", whitespace, production override)
    - _Requirements: 9.1, 9.2, 12.1_

- [x] 3. Session helpers and signup
  - [x] 3.1 Update `api/lib/session.php`
    - Add `session_destroy_safe()` (unset, destroy, clear cookie)
    - Set session cookie HttpOnly, SameSite=Lax, and Secure on HTTPS
    - Add a helper to regenerate the session id when a user id is stored
    - _Requirements: 3.7, 4.1, 4.5, 5.3_

  - [x] 3.2 Implement `auth_signup()` in `api/lib/auth_service.php`
    - Validate input, pre-check duplicate email and display name (409), hash with `password_hash`
    - In one transaction (join an active one if present): insert user with persona `member`, insert wallet, call `credit_apply()` for the Signup_Grant (key `signup_grant`, reference `user`/new id) when starter credits > 0
    - Map unique-index violations to 409, roll back on any failure, return `{id, display_name, balance}`
    - _Requirements: 3.1, 3.4, 3.5, 3.6, 3.8, 3.9, 3.10, 3.11, 3.13, 10.2, 10.3_

  - [ ]* 3.3 Write property test for signup consistency
    - **Property 3: Successful signup produces a consistent Member, Wallet, and Signup_Grant**
    - Create `tests/AuthServiceProperty3Test.php`
    - **Validates: Requirements 3.1, 3.5, 3.6, 10.3**

  - [ ]* 3.4 Write property test for display name validation and uniqueness
    - **Property 6: Display name validation accepts exactly length-bounded, case-insensitively-unique names**
    - Create `tests/AuthServiceProperty6Test.php`
    - **Validates: Requirements 3.4, 3.9**

  - [ ]* 3.5 Write property test for invalid or duplicate signup
    - **Property 7: Invalid or duplicate signup input creates nothing**
    - Create `tests/AuthServiceProperty7Test.php`
    - **Validates: Requirements 3.8, 3.9, 3.10**

  - [ ]* 3.6 Write property test for signup atomicity
    - **Property 8: Signup transaction failure leaves no partial state**
    - Create `tests/AuthServiceProperty8Test.php` (inject failure at user insert, wallet insert, and grant)
    - **Validates: Requirements 3.11**

  - [ ]* 3.7 Write property test for wallet and ledger reconciliation
    - **Property 9: Wallet balance equals the sum of that Member's ledger amounts**
    - Create `tests/AuthServiceProperty9Test.php`
    - **Validates: Requirements 3.12**

  - [ ]* 3.8 Write property test for Signup_Grant replay
    - **Property 23: Replaying the Signup_Grant idempotency key returns the original, never a duplicate**
    - Create `tests/AuthServiceProperty23Test.php`
    - **Validates: Requirements 10.5**

  - [ ]* 3.9 Write concurrency test for same-email signups
    - Create `tests/AuthServiceConcurrencyTest.php` using the `CreditConcurrencyWorker.php` pattern; assert one success and one 409
    - _Requirements: 3.13, 12.3_

- [x] 4. Login, logout, throttle, and demo listing
  - [x] 4.1 Implement login flow in `api/lib/auth_service.php`
    - `auth_throttle_check()` (429 at 5 failures per email or IP in 15 minutes, before any password verification), `auth_throttle_record_failure()` (errors logged and swallowed), `auth_throttle_clear()` (by email)
    - `auth_login()`: dummy-hash verification for unknown email, uniform 401 "Invalid email or password" for unknown, wrong password, or Demo_Account; rehash when needed; update `last_login_at`; clear failures; return `{id, display_name, balance}`
    - `auth_logout()` delegating to `session_destroy_safe()`
    - `auth_list_demo_users()` returning only `is_demo = 1` rows with `id`, `display_name`, `persona`
    - _Requirements: 4.1, 4.2, 4.3, 4.4, 4.5, 4.6, 4.7, 4.8, 4.9, 9.4_

  - [ ]* 4.2 Write property test for uniform login outcome
    - **Property 10: Login succeeds exactly for correct, enabled credentials and always reports one uniform error otherwise**
    - Create `tests/AuthServiceProperty10Test.php`
    - **Validates: Requirements 4.1, 4.2**

  - [ ]* 4.3 Write property test for the login throttle
    - **Property 11: Login Throttle blocks the sixth attempt within the window regardless of credentials**
    - Create `tests/AuthServiceProperty11Test.php`
    - **Validates: Requirements 4.7**

  - [ ]* 4.4 Write property test for clearing failures on success
    - **Property 12: Successful login clears prior failures for that email**
    - Create `tests/AuthServiceProperty12Test.php`
    - **Validates: Requirements 4.8**

  - [ ]* 4.5 Write unit tests for login and throttle
    - Create `tests/AuthServiceLoginTest.php` (uniform 401 text, dummy hash, rehash with weak-cost hash) and `tests/AuthServiceThrottleTest.php` (429, clear after success)
    - _Requirements: 4.2, 4.3, 4.4, 4.7, 4.8, 12.4_

- [x] 5. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 6. Wire identity actions into `api/credits.php`
  - [x] 6.1 Add `signup`, `login`, `logout` actions
    - Add `case` branches to `credits_dispatch()` using `credits_require_method` (405 unless POST)
    - Add `credits_require_json_content_type()` (415) and `credits_require_body_size_limit()` (413, check `CONTENT_LENGTH` and re-check `strlen` after reading) for `signup` and `login`; apply the 415 check to `logout` too
    - Pass client IP, content type, and content length into the dispatcher alongside the existing session callables
    - On signup and login success, regenerate the session id and store the user id; `logout` returns success for a Guest
    - _Requirements: 3.7, 4.1, 4.5, 4.6, 5.1, 5.2, 5.4, 5.6_

  - [x] 6.2 Update `me`, `users`, `switch`, `balance`, and `ledger`
    - `me` adds `demo_mode`, drops `persona`, never returns `email` or `password_hash`; a stale session user id is cleared and treated as a Guest
    - `users` and `switch` return 404 when Demo_Mode is off; `users` uses `auth_list_demo_users()`; `switch` returns 404 for a non-demo target
    - `balance` and `ledger` return 401 "Please log in to continue" for a Guest
    - _Requirements: 6.1, 6.2, 6.3, 6.4, 6.5, 9.3, 9.4, 9.5, 9.10, 10.6_

  - [ ]* 6.3 Write property test for the signup output contract
    - **Property 4: Signup's output contract**
    - Create `tests/CreditsIdentityProperty4Test.php`
    - **Validates: Requirements 3.7**

  - [ ]* 6.4 Write property test and test for no secret leakage
    - **Property 13: No identity response ever contains a password or password hash**
    - Create `tests/AuthServiceProperty13Test.php` and `tests/AuthServiceNoSecretLeakTest.php` covering 200, 400, 401, 409, 413, 415, 429
    - **Validates: Requirements 4.9, 5.4**

  - [ ]* 6.5 Write property test for rejected request shapes
    - **Property 14: Oversized or wrongly-typed signup/login bodies are rejected before processing**
    - Create `tests/AuthServiceProperty14Test.php`
    - **Validates: Requirements 5.2, 5.4**

  - [ ]* 6.6 Write property test for `me`
    - **Property 16: `me` reports exactly the active user's public fields and the current Demo_Mode flag, and never another user's secrets**
    - Create `tests/AuthServiceProperty16Test.php`
    - **Validates: Requirements 6.1, 6.2**

  - [ ]* 6.7 Write property test for stale sessions
    - **Property 17: A stale session user id is treated as a guest and cleared**
    - Create `tests/AuthServiceProperty17Test.php`
    - **Validates: Requirements 6.3**

  - [ ]* 6.8 Write property test for Demo_Mode gating
    - **Property 19: Demo_Mode gates `users` and `switch` regardless of request parameters**
    - Create `tests/AuthServiceProperty19Test.php`
    - **Validates: Requirements 9.3**

  - [ ]* 6.9 Write property test for the `users` listing
    - **Property 20: `users` lists exactly the Demo_Accounts with only public fields**
    - Create `tests/AuthServiceProperty20Test.php`
    - **Validates: Requirements 9.4**

  - [ ]* 6.10 Write property test for `switch`
    - **Property 21: `switch` accepts exactly Demo_Account ids when Demo_Mode is on**
    - Create `tests/AuthServiceProperty21Test.php`
    - **Validates: Requirements 9.5**

  - [ ]* 6.11 Write property test for Demo_Account behavior
    - **Property 22: Activating a Demo_Account leaves its balance/ledger/me behavior unchanged**
    - Create `tests/AuthServiceProperty22Test.php`
    - **Validates: Requirements 9.10**

  - [ ]* 6.12 Write property test for guest-equivalent search
    - **Property 1: Search is read-only and guest-equivalent**
    - Create `tests/AuthServiceProperty1Test.php`
    - **Validates: Requirements 1.1, 1.3**

  - [ ]* 6.13 Write property test for non-negative balances
    - **Property 15: No sequence of signup, login, and logout drives a wallet negative**
    - Create `tests/AuthServiceProperty15Test.php`
    - **Validates: Requirements 10.4**

  - [ ]* 6.14 Write endpoint unit tests
    - Create `tests/CreditsIdentityEndpointTest.php` following `EndpointsDbTest.php`: 405, 413, 415, logout as Guest, `me`/`users`/`switch` gating 404s, Member id rejected by `switch`, Guest 401 text on `balance`/`ledger`
    - _Requirements: 5.1, 5.2, 5.4, 4.6, 6.4, 9.3, 9.5, 12.5_

  - [x] 6.15 Update existing tests for changed `users` and `switch` behavior
    - Adjust `tests/EndpointsTest.php`, `tests/EndpointsDbTest.php`, and any others that rely on open `users`/`switch`, enabling Demo_Mode in the test setup
    - Confirm search, credits, and envelope tests pass otherwise unchanged
    - _Requirements: 11.1, 11.4_

- [x] 7. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 8. Frontend onboarding and header
  - [x] 8.1 Update `public/index.html`
    - Replace the persona bar with `#auth-bar` and a separate `#persona-dev-bar`; remove "persona" wording
    - Load `js/auth.js` before `js/persona.js`
    - _Requirements: 7.1, 7.12, 9.7_

  - [x] 8.2 Create `public/js/auth.js`
    - Auth_Header_Control: "Log in"/"Sign up" for a Guest, credit pill and account menu with "Log out" for a Member
    - Onboarding_Dialog using `<dialog>`: sign-up form (email, password, display name) and log-in form with a toggle, Starter_Credits text, visible labels, focus trap, Escape to close, focus return, submit disabled while in flight, errors shown with email and display name preserved
    - `Auth.current()`, `Auth.requireMember(fn)` that opens the dialog for a Guest and resumes `fn` after success, `auth:changed` event with `detail.user`
    - Load session via `me` on page load; send passwords only in POST JSON bodies, never in URLs or web storage
    - _Requirements: 5.5, 7.1, 7.2, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10, 8.3_

  - [x] 8.3 Trim `public/js/persona.js` to a DEV-only control
    - Call `me`; when `demo_mode` is false render nothing and never call `users`
    - When on, render a marked "DEV" control, list Demo_Accounts, call `switch`, and dispatch `auth:changed`
    - _Requirements: 9.6, 9.7, 7.12_

  - [x] 8.4 Wire Gated_Actions and `auth:changed` into other scripts
    - Update `public/js/ledger.js` to listen for `auth:changed` and wrap its open trigger in `Auth.requireMember`
    - Update `public/js/drawer.js` and `public/js/search.js` to use `auth:changed`; keep search and explainer reading free of any prompt
    - _Requirements: 1.2, 7.2, 7.3, 7.11_

  - [x] 8.5 Add styles in `public/css/styles.css`
    - Style the header buttons, account menu, dialog, form errors, and DEV block
    - _Requirements: 7.4, 7.9, 9.7_

  - [x] 8.6 Add a manual QA checklist to `DEPLOY.md`
    - Cover dialog keyboard behavior, focus trap, Guest-to-Member gated flow, logout, and Demo_Mode off in production, since no JS test runner exists
    - _Requirements: 7.9, 9.6_

- [x] 9. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP
- Each task references specific requirements for traceability
- Property tests use the project's existing property-testing library with at least 100 iterations
- Frontend behavior is verified through the manual checklist in task 8.6

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "1.2", "1.3", "2.1", "3.1"] },
    { "id": 1, "tasks": ["1.4", "1.5", "2.2", "2.3", "2.4", "2.5", "3.2"] },
    { "id": 2, "tasks": ["3.3", "3.4", "3.5", "3.6", "3.7", "3.8", "3.9", "4.1"] },
    { "id": 3, "tasks": ["4.2", "4.3", "4.4", "4.5"] },
    { "id": 4, "tasks": ["5"] },
    { "id": 5, "tasks": ["6.1"] },
    { "id": 6, "tasks": ["6.2"] },
    { "id": 7, "tasks": ["6.3", "6.4", "6.5", "6.6", "6.7", "6.8", "6.9", "6.10", "6.11", "6.12", "6.13", "6.14", "6.15"] },
    { "id": 8, "tasks": ["7"] },
    { "id": 9, "tasks": ["8.1", "8.2", "8.3", "8.5", "8.6"] },
    { "id": 10, "tasks": ["8.4"] },
    { "id": 11, "tasks": ["9"] }
  ]
}
```

- [x] 10. Refactor to username auth per updated steering (supersedes email/demo-mode design)

  - [x] 10.1 Add username migration `sql/003_username_auth.sql`
    - phpMyAdmin-compatible, re-runnable (information_schema checks with prepared statements, no DELIMITER)
    - Add unique `username` and `password_hash` (if missing) to `xit_users`; relax the persona CHECK so regular members are allowed (no creator/collaborator restriction); keep existing rows valid (backfill usernames from display_name where needed)
    - Register `welcome_grant` entry type in `api/lib/entry_types.php`
    - _Steering: tech.md Authentication & Sessions_

  - [x] 10.2 Backend: username session auth, remove persona switching
    - In `api/lib/auth_service.php` and `api/credits.php`: `signup` (username + password; one transaction creates user, wallet and 100 credits via a `welcome_grant` ledger entry), `login`, `logout`, `me` returning `{user:{id,username,balance}}` or null for guests, all using the `{ok:true/false}` envelope
    - Remove `users`/`switch` actions, Demo_Mode, `is_demo`, email handling and starter-credit config; starter credits fixed at 100
    - Keep password_hash/password_verify, uniform login error, throttle, session id regeneration; update affected tests and `.env.example`/docker/DEPLOY.md references
    - _Steering: product.md Identity & Access Model_

  - [x] 10.3 Frontend: remove persona switcher, add Sign In / Join modal
    - Delete `public/js/persona.js` and its script tag, `#persona-dev-bar` and related CSS
    - Guest: `Sign In / Join` header button, credit pill hidden, search and reading stay free
    - Member: clickable credit pill (opens ledger drawer), `@username` and `Log Out` button
    - Sign In / Join modal (username + password, toggle between modes, inline validation, Neo-Brutalist styling matching `styles.css`); update `public/js/auth.js`, `ledger.js`, `drawer.js`
    - _Steering: product.md Identity & Access Model_
- [x] 11. Consolidate SQL into one schema and one seed file

  - [x] 11.1 Merge migrations into `sql/schema.sql` and trim `sql/seed.sql`
    - Delete `sql/002_user_accounts.sql` and `sql/003_username_auth.sql` (and any other extra .sql files in `sql/`)
    - `sql/schema.sql` must define the final `xit_users` shape directly: unique `username`, `password_hash`, `display_name`, no email, no demo flag, no persona restriction (drop persona or keep a non-restrictive column only if code needs it); include `xit_auth_attempts`, wallets, ledger and all other tables; register nothing that is not used
    - `sql/seed.sql` seeds catalog data only (no users, no wallets, no ledger rows for users); remove demo-user inserts
    - Update tests/bootstrap.php, SQL lint/idempotency tests, `scripts/make-bundle.php`, `deploy/bundle-manifest.json`, `sql/README.md`, `DEPLOY.md`, `README.md` and the code in `api/` so nothing references the deleted files or removed columns
    - Keep phpMyAdmin-compatible import (schema then seed)
- [x] 12. Email back, dialog focus fix, stronger password rules

  - [x] 12.1 Add email to schema, backend and dialog
    - `sql/schema.sql`: add unique NOT NULL `email` (VARCHAR(254), lowercase) to `xit_users`; update `sql/README.md`/docs and tests that insert users
    - `api/lib/auth_service.php` and `api/credits.php`: signup takes email, username, password (validate email format, 409 on duplicate email or username); login accepts one `identifier` (email or username) plus password with the same uniform 401 and throttle; `me`/signup/login responses keep `{user:{id, username, balance}}` (never return email to other users)
    - `public/js/auth.js`: Join form has email, username, password; Sign In has "Email or username"
    - _Steering: product.md Identity & Access Model_

  - [x] 12.2 Fix dialog validation timing and strengthen password rules
    - Switching between Join and Sign In (or opening the dialog) must show no errors and no invalid-field styling; errors only appear after a failed submit attempt or after the user has typed in or left that field
    - Password rule (server and client, same rules): 8-72 bytes, at least one letter and one digit, not equal to the username or email local part, and not in a small list of very common passwords; implement in `api/lib/auth_service.php` and mirror in `public/js/auth.js`
    - Replace the bullet checklist with a single line of requirements (e.g. "8+ characters · a letter · a number") where each requirement turns green as it is met; keep Neo-Brutalist styling and accessibility (aria-live)
    - Update tests for the new rules