# Requirements Document

## Introduction

This spec replaces the "Demo Creator" and "Demo Collaborator" header buttons with a real sign-up and log-in flow. Today the Session stores a user id chosen from the `credits.php?action=users` list, and anyone can switch to any user through `credits.php?action=switch`. This makes the site look like an internal test tool and lets any visitor act as any seeded user.

After this spec, a visitor lands as a Guest and can search and read Published_Explainers without an account. When a Guest starts an action that earns or spends credits, generates an explainer, or collaborates, the Frontend opens an Onboarding_Dialog. The Onboarding_Dialog creates a Member account and a starter Wallet. Every Member can both create explainers and collaborate on explainers by other Members, so the user-facing Creator and Collaborator split disappears.

The demo Persona_Switcher stays available for local development and testing only. It is gated by Config, hidden in the Frontend, and rejected by the API when the gate is closed.

Proposed approach, for review:
- Authentication is email plus password. Passwords are stored only as hashes produced by PHP `password_hash`. Email verification and password reset are out of scope because Hostinger shared hosting does not guarantee outbound mail. They are listed under Out of Scope for a later spec.
- The new auth actions (`signup`, `login`, `logout`) extend `api/credits.php`, the existing identity and wallet domain, instead of adding a new endpoint file. Logic lives in a new `api/lib/auth_service.php`.
- Schema changes are one additive migration file, `sql/002_user_accounts.sql`. Existing rows in `xit_users`, `xit_wallets`, and `xit_credit_ledger` are not modified except for flagging the two seeded users as demo accounts.
- The starter credit amount defaults to 50 credits and is configurable. This default is an assumption to confirm during review.
- Starter credits are granted with the new Entry_Type `signup_grant` through the existing `credit_apply` function, so the Ledger remains the single source of balance history.

Out of scope: email verification, password reset, OAuth, account deletion, profile editing, and admin tooling.

## Glossary

- **System**: The xplain it! web application, comprising the Frontend, the API, and the Database.
- **API**: The PHP 8.x JSON endpoints under `api/`. Identity actions are hosted in `credits.php`.
- **Frontend**: The HTML, CSS, and JavaScript pages served from `public/`.
- **Database**: The MySQL database accessed through PDO prepared statements.
- **Guest**: A visitor whose Session holds no active user id.
- **Member**: A User created through sign-up, with an email, a Password_Hash, and a Wallet. A Member can create explainers and collaborate on explainers by other Members.
- **Demo_Account**: A User row flagged `is_demo = 1`, created by `sql/seed.sql`. A Demo_Account has no Password_Hash and cannot log in through the Auth_Service.
- **User**: A row in `xit_users`, either a Member or a Demo_Account.
- **Session**: A server-side PHP session that identifies the active User.
- **Auth_Service**: The helper in `api/lib/auth_service.php` that validates credentials, creates Members, verifies passwords, and enforces Login_Throttle.
- **Credit_Service**: The helper in `api/lib/credit_service.php` that performs all balance changes inside Database transactions.
- **Password_Hash**: The one-way hash of a password produced by the PHP `password_hash` function.
- **Credentials**: An email address and a password submitted to sign up or log in.
- **Starter_Credits**: The number of credits granted to a new Member's Wallet at sign-up. Config key `STARTER_CREDITS`, default 50, allowed range 0 to 1000.
- **Signup_Grant**: The Ledger_Entry of Entry_Type `signup_grant` that records the Starter_Credits.
- **Gated_Action**: Any action that earns or spends credits, generates an explainer, or collaborates on an explainer. Viewing the catalog, searching, and reading explainers are not Gated_Actions.
- **Onboarding_Dialog**: The Frontend dialog that offers sign-up and log-in to a Guest who attempts a Gated_Action.
- **Auth_Header_Control**: The Frontend header element that shows "Log in" and "Sign up" buttons to a Guest, and the credit pill with an account menu to a Member.
- **Persona_Switcher**: The demo control and API operations (`users`, `switch`) that change the active User of the Session to a Demo_Account.
- **Demo_Mode**: The state in which the Persona_Switcher is available. Demo_Mode is on only when Config key `DEMO_MODE` equals `1` and Config key `APP_ENV` is not `production`.
- **Login_Throttle**: A limit of 5 failed login attempts per rolling 15 minutes per email address and per client IP address, recorded in the Database.
- **Wallet**: The per-User record holding the current credit balance as a non-negative integer.
- **Ledger**: The append-only `xit_credit_ledger` table.
- **Ledger_Entry**: One row of the Ledger.
- **Entry_Type**: A string classifying a Ledger_Entry, drawn from the registry in `api/lib/entry_types.php`.
- **Envelope**: The standard JSON response shape: `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`.
- **Config**: Server-side settings loaded from environment variables or an untracked local config file.

## Requirements

### Requirement 1: Guest Access to Search and Reading

**User Story:** As a visitor, I want to search and read explainers without creating an account, so that I can judge the app's value before signing up.

#### Acceptance Criteria

1. WHILE the Session holds no active user id, THE API SHALL serve `search.php` and `explainers.php` read requests with the same results and the same Envelope shape as for a Member.
2. WHILE the Session holds no active user id, THE Frontend SHALL display the search box, search results, and explainer detail without any dialog, redirect, or sign-in prompt.
3. WHEN a search request is made, THE API SHALL deduct no credits from any Wallet.
4. WHILE the Session holds no active user id, THE API SHALL apply the existing search rate limit keyed on the Session id.
5. WHEN the Session holds an active user id, THE API SHALL apply the existing search rate limit keyed on the user id.

### Requirement 2: Account Schema and Migration

**User Story:** As a developer, I want an additive migration for account data, so that existing users, wallets, and ledger rows keep working.

#### Acceptance Criteria

1. THE System SHALL provide the file `sql/002_user_accounts.sql` containing every schema change of this spec, and no schema change SHALL appear in an API endpoint file.
2. THE migration SHALL add to `xit_users` a nullable `email` column with a unique index, a nullable `password_hash` column, an `is_demo` column of type TINYINT defaulting to 0, and a nullable `last_login_at` column.
3. THE migration SHALL allow the value `member` in the `persona` column of `xit_users` while retaining the values `creator` and `collaborator`.
4. THE migration SHALL set `is_demo = 1` for the users whose `display_name` is `Demo Creator` or `Demo Collaborator`.
5. THE migration SHALL create a table `xit_auth_attempts` recording the attempt type, email, client IP address, and timestamp for Login_Throttle.
6. WHEN `sql/002_user_accounts.sql` is executed more than once against the same Database, THE System SHALL leave the schema and data in the same state as after the first execution.
7. WHEN `sql/002_user_accounts.sql` is executed against a Database containing existing users, wallets, and Ledger_Entries, THE System SHALL preserve every existing `xit_wallets.balance` value and every existing Ledger_Entry unchanged.
8. THE Auth_Service SHALL store email addresses in lowercase and treat email uniqueness as case-insensitive.

### Requirement 3: Member Sign-Up

**User Story:** As a visitor, I want to create an account with an email and password, so that I get my own wallet and starter credits.

#### Acceptance Criteria

1. WHEN a POST request to `credits.php?action=signup` contains a valid email, a valid password, and a valid display name, THE Auth_Service SHALL create a User with Persona `member`, a Password_Hash, and a Wallet in one Database transaction.
2. THE Auth_Service SHALL accept an email of 3 to 254 characters that passes PHP `FILTER_VALIDATE_EMAIL`.
3. THE Auth_Service SHALL accept a password of 8 to 72 bytes.
4. THE Auth_Service SHALL accept a display name of 2 to 40 characters that is unique in `xit_users`, compared case-insensitively.
5. WHEN a Member is created, THE Credit_Service SHALL apply the Signup_Grant of Starter_Credits inside the same Database transaction as the user and Wallet creation, with idempotency key `signup_grant`.
6. WHEN `STARTER_CREDITS` is 0, THE Auth_Service SHALL create the Wallet with balance 0 and insert no Signup_Grant.
7. WHEN sign-up succeeds, THE API SHALL start an authenticated Session for the new Member, regenerate the Session id, and return the Member's id, display name, and balance in the Envelope.
8. IF the email already belongs to a User, THEN THE API SHALL return HTTP 409 with an Envelope error and create no User, Wallet, or Ledger_Entry.
9. IF the display name already belongs to a User, THEN THE API SHALL return HTTP 409 with an Envelope error and create no User, Wallet, or Ledger_Entry.
10. IF any field fails validation, THEN THE API SHALL return HTTP 400 with an Envelope error naming the failing field and create no User, Wallet, or Ledger_Entry.
11. IF any step of the sign-up transaction fails, THEN THE Auth_Service SHALL roll back the transaction so that no partial User, Wallet, or Ledger_Entry remains.
12. FOR ALL newly created Members, THE Credit_Service SHALL satisfy that the Wallet balance equals the sum of that Member's Ledger_Entry amounts.
13. WHEN two sign-up requests with the same email arrive concurrently, THE Database SHALL accept exactly one and THE API SHALL return HTTP 409 for the other.

### Requirement 4: Member Log-In and Log-Out

**User Story:** As a returning member, I want to log in and out securely, so that I can reach my own wallet and work from any visit.

#### Acceptance Criteria

1. WHEN a POST request to `credits.php?action=login` contains an email and password matching a Member, THE Auth_Service SHALL start an authenticated Session, regenerate the Session id, update `last_login_at`, and return the Member's id, display name, and balance in the Envelope.
2. IF the email is unknown, the password is wrong, or the User is a Demo_Account, THEN THE API SHALL return HTTP 401 with the same Envelope error text "Invalid email or password" in all three cases.
3. WHEN verifying a password for an unknown email, THE Auth_Service SHALL perform a hash verification against a fixed dummy hash so that response time does not reveal whether the email exists.
4. WHEN a stored Password_Hash needs rehashing under the current `password_hash` default, THE Auth_Service SHALL replace the Password_Hash after a successful login.
5. WHEN a POST request to `credits.php?action=logout` is received, THE API SHALL remove the active user id from the Session, destroy the Session, and return an Envelope success.
6. WHEN a logout request is received from a Guest, THE API SHALL return an Envelope success.
7. IF the Login_Throttle limit is reached for the submitted email or the client IP address, THEN THE API SHALL return HTTP 429 with an Envelope error and SHALL NOT verify the password.
8. WHEN a login succeeds, THE Auth_Service SHALL delete the failed-attempt records for that email.
9. THE Auth_Service SHALL NOT include a password or Password_Hash in any Envelope, log line, or error message.

### Requirement 5: Request Safety for Identity Actions

**User Story:** As a project owner, I want identity requests hardened against cross-site and automated abuse, so that accounts and wallets stay safe.

#### Acceptance Criteria

1. THE API SHALL accept `signup`, `login`, and `logout` only through HTTP POST and SHALL return HTTP 405 for any other method.
2. THE API SHALL accept `signup`, `login`, and `logout` only when the request `Content-Type` is `application/json`, and SHALL return HTTP 415 otherwise.
3. THE API SHALL set the Session cookie with the HttpOnly and SameSite=Lax attributes, and with the Secure attribute when the request uses HTTPS.
4. IF a request body exceeds 4096 bytes on `signup` or `login`, THEN THE API SHALL return HTTP 413 with an Envelope error.
5. THE Frontend SHALL send passwords only in the JSON body of a POST request and SHALL NOT place a password in a URL, in `localStorage`, or in `sessionStorage`.
6. THE API SHALL read each identity request using PDO prepared statements for every Database access.

### Requirement 6: Session State and Identity Lookup

**User Story:** As a returning visitor, I want the app to recognize my session on page load, so that my credit balance appears without logging in again.

#### Acceptance Criteria

1. WHEN a GET request to `credits.php?action=me` is received, THE API SHALL return the active User's id, display name, balance, and a `demo_mode` boolean, or `user: null` and the `demo_mode` boolean for a Guest.
2. THE API SHALL NOT include `email` or `password_hash` of any other User in any response.
3. WHEN the Session holds a user id that no longer exists in `xit_users`, THE API SHALL clear the user id from the Session and treat the request as from a Guest.
4. WHILE the Session holds no active user id, THE API SHALL respond HTTP 401 to `balance` and `ledger` requests, and the Envelope error text SHALL read "Please log in to continue" instead of "choose a persona first".
5. THE API SHALL NOT expose the list of Users to a Guest or a Member.

### Requirement 7: Gated Actions and Onboarding Flow

**User Story:** As a guest, I want to be asked to sign up only when I try to earn or spend credits, so that onboarding feels natural and not like a barrier.

#### Acceptance Criteria

1. WHILE the Session holds no active user id, THE Auth_Header_Control SHALL display a "Log in" button and a "Sign up" button, and no persona or demo label.
2. WHEN a Guest activates a Gated_Action, THE Frontend SHALL open the Onboarding_Dialog and SHALL NOT send the Gated_Action request to the API.
3. WHEN a Guest activates the credit ledger control, THE Frontend SHALL open the Onboarding_Dialog.
4. THE Onboarding_Dialog SHALL offer a sign-up form with email, password, and display name fields, and a log-in form with email and password fields, with a visible control to switch between the two forms.
5. THE Onboarding_Dialog SHALL state the Starter_Credits amount returned by the API when the sign-up form is displayed.
6. WHEN sign-up or log-in succeeds, THE Frontend SHALL close the Onboarding_Dialog, update the Auth_Header_Control to show the credit pill, dispatch the `auth:changed` event with the active user, and resume the Gated_Action that opened the dialog.
7. IF the API returns an error to a sign-up or log-in request, THEN THE Onboarding_Dialog SHALL stay open, show the error text next to the form, and preserve the entered email and display name.
8. WHILE a sign-up or log-in request is in progress, THE Onboarding_Dialog SHALL disable the submit control.
9. THE Onboarding_Dialog SHALL be keyboard operable, trap focus while open, close on the Escape key, return focus to the triggering control on close, and label every field with a visible label.
10. WHEN a Member activates "Log out" in the Auth_Header_Control account menu, THE Frontend SHALL call the logout action, dispatch the `auth:changed` event with `user: null`, and return the interface to the Guest state.
11. WHEN the `auth:changed` event is dispatched, THE ledger widget and credit pill SHALL reload for the new active user or clear for a Guest.
12. THE Frontend SHALL NOT display the words "persona", "Demo Creator", or "Demo Collaborator" to a Guest or a Member while Demo_Mode is off.

### Requirement 8: Unified Member Role

**User Story:** As a member, I want one account that can both create and collaborate, so that I do not have to pick a role.

#### Acceptance Criteria

1. THE System SHALL assign Persona `member` to every User created through sign-up.
2. THE API SHALL authorize create and collaborate actions by the presence of an authenticated Session and not by the value of the `persona` column.
3. THE Frontend SHALL NOT show a role choice, role label, or role-specific control to a Member.
4. WHEN a later spec checks that a collaborator differs from the creator of an explainer, THE System SHALL compare user ids and not Persona values.

### Requirement 9: Demo Persona Switcher Isolation

**User Story:** As a developer, I want the demo switcher available only in dev and test, so that I can verify two-user flows without exposing test accounts to real users.

#### Acceptance Criteria

1. THE Auth_Service SHALL report Demo_Mode as on only when Config key `DEMO_MODE` equals `1` and Config key `APP_ENV` is not `production`.
2. IF `DEMO_MODE` is missing, empty, or any value other than `1`, THEN THE Auth_Service SHALL report Demo_Mode as off.
3. IF Demo_Mode is off, THEN THE API SHALL return HTTP 404 with an Envelope error for the `users` and `switch` actions.
4. WHILE Demo_Mode is on, THE `users` action SHALL list only Demo_Accounts, and SHALL return only id, display name, and Persona.
5. WHILE Demo_Mode is on, THE `switch` action SHALL accept only the id of a Demo_Account, and SHALL return HTTP 404 for the id of a Member.
6. WHILE Demo_Mode is off, THE Frontend SHALL NOT load or render the Persona_Switcher control.
7. WHILE Demo_Mode is on, THE Frontend SHALL render the Persona_Switcher as a clearly marked "DEV" control separate from the Auth_Header_Control.
8. THE `.env.example` file SHALL list `DEMO_MODE=0`, `APP_ENV=production`, and `STARTER_CREDITS=50` with placeholder comments, and `docker-compose.yml` or the local development setup SHALL set `DEMO_MODE=1` and `APP_ENV=local`.
9. THE Production_Bundle build SHALL exclude any file that enables Demo_Mode.
10. WHEN a Demo_Account is active, THE API SHALL continue to serve `balance`, `ledger`, and `me` for that Demo_Account unchanged.

### Requirement 10: Credit Ledger Integrity for Accounts

**User Story:** As a project owner, I want every starter credit to be auditable and safe under concurrency, so that balances stay correct.

#### Acceptance Criteria

1. THE System SHALL register the Entry_Type `signup_grant` in `api/lib/entry_types.php`.
2. THE Auth_Service SHALL change a Wallet balance only through `credit_apply` in the Credit_Service.
3. THE Signup_Grant SHALL have reference type `user` and reference id equal to the new Member's id.
4. FOR ALL Members, THE Credit_Service SHALL satisfy that no Wallet balance is below zero after any sequence of sign-ups, logins, and logouts.
5. WHEN the sign-up transaction is replayed for the same Member id with the same idempotency key, THE Credit_Service SHALL return the original Signup_Grant and add no second Ledger_Entry.
6. THE `credits.php` actions `balance`, `ledger`, and `me` SHALL return the same data shapes for existing users as before this spec, with the addition of the `demo_mode` field in `me`.

### Requirement 11: Search and Existing Data Compatibility

**User Story:** As a project owner, I want search and the seeded catalog to keep working unchanged, so that the new login flow adds no regressions.

#### Acceptance Criteria

1. WHEN the migration has been applied, THE API SHALL return the same search results for the seeded catalog as before the migration for the same queries.
2. THE seeded Published_Explainers SHALL keep `Demo Creator` as creator, and THE System SHALL show the creator's display name without a persona label.
3. WHEN `sql/seed.sql` is executed after `sql/002_user_accounts.sql`, THE System SHALL leave exactly one copy of each seeded row and SHALL set `is_demo = 1` on the two demo users.
4. THE existing PHPUnit tests for search, credits, and envelope behavior SHALL pass after updates limited to the removed `switch` and `users` behavior when Demo_Mode is off.

### Requirement 12: Automated Verification

**User Story:** As a developer, I want automated tests for the new account logic, so that credit and security rules stay correct as the app grows.

#### Acceptance Criteria

1. THE System SHALL provide tests in `tests/` for the Auth_Service covering email, password, and display name validation, including boundary lengths.
2. THE System SHALL provide tests in `tests/` covering sign-up atomicity, including rollback when the Signup_Grant fails.
3. THE System SHALL provide a concurrency test in `tests/` showing that two simultaneous sign-ups with the same email create exactly one User.
4. THE System SHALL provide tests in `tests/` covering Login_Throttle, the uniform 401 error text, and the 429 response.
5. THE System SHALL provide tests in `tests/` covering Demo_Mode gating, including the 404 responses for `users` and `switch` and the Member-id rejection in `switch`.
6. THE System SHALL provide a property test in `tests/` showing that for any valid Credentials, a new Member's Wallet balance equals the sum of that Member's Ledger_Entry amounts.
7. THE System SHALL provide a test in `tests/` showing that `sql/002_user_accounts.sql` is idempotent and preserves existing balances and Ledger_Entries.
8. THE System SHALL provide a test in `tests/` showing that no Envelope returned by an identity action contains a password or Password_Hash.
