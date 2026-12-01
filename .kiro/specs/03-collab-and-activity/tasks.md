# Implementation Plan: Collab and Activity (Spec 03)

## Overview

The plan builds the feature from the database up. It starts with the additive migration and the frozen-credit functions, then adds the activity service, config and email templates, the Gemini collab prompt, the collab service, the version-visibility changes, the `collabs.php` endpoint, and finally the frontend and docs. Implementation language is PHP 8.x (PDO, PHPUnit) and plain JavaScript, as in the design. Each step ends wired into the previous ones. Tests that make no network call use injected Gemini and mail test doubles. Property tests use Eris on top of PHPUnit.

## Tasks

- [x] 1. Database migration and test tooling
  - [x] 1.1 Write `sql/migrations/003_collab_and_activity.sql`
    - Add `xit_wallets.frozen_balance` with CHECK, and `status`, `collab_request_id`, `collaborator_user_id` (with FK) on `xit_explainer_versions`, each guarded by `information_schema` checks
    - Create `xit_collab_requests` (with the `pending_key` generated column and unique index, CHECK, FKs, indexes) and `xit_activity_log` (no FK on `explainer_id`)
    - Backfill one `explainer_generated` event per `explainer_generation` ledger row without a matching event; contain only DDL and that backfill
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 1.6, 1.7, 1.8, 1.9, 1.11, 1.12_

  - [x] 1.2 Mirror the migration in `sql/schema.sql` and keep `sql/seed.sql` valid
    - Add the same tables and columns so a fresh install needs no migration
    - Confirm `sql/seed.sql` stays idempotent without change
    - _Requirements: 1.10_

  - [x] 1.3 Add the Eris property-testing dev dependency
    - Add `giorgiosironi/eris` to `composer.json` require-dev and update `composer.lock`
    - Make sure `tests/bootstrap.php` can load the new collab, activity and email files once they exist
    - _Requirements: 17.1_

- [x] 2. Frozen credit accounting
  - [x] 2.1 Implement freeze, release and settle in `api/lib/credit_service.php`
    - Add `COLLAB_FREEZE_CREDITS`, `COLLAB_CREATOR_SHARE`, `credit_freeze()`, `credit_release_frozen()`, `credit_settle_frozen()` and `FrozenBalanceError` (409)
    - Lock the wallet row, reuse the `$ownsTransaction` pattern, and support idempotency keys on freeze and release
    - Register `collab_freeze`, `collab_refund`, `collab_share` in `api/lib/entry_types.php`
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 2.8, 2.13, 15.9_

  - [ ]* 2.2 Write property test for frozen-credit bookkeeping
    - **Property 1: Frozen-credit bookkeeping is always consistent**
    - **Validates: Requirements 2.2, 2.3, 2.4, 2.5, 2.6, 2.9**

  - [ ]* 2.3 Write property test for freeze and release idempotency
    - **Property 2: Freeze and release are idempotent under a repeated key**
    - **Validates: Requirements 2.7**

  - [ ]* 2.4 Write property test for frozen balance tracking
    - **Property 3: Frozen balance never exceeds what was frozen and not yet released or settled**
    - **Validates: Requirements 2.10**

  - [ ]* 2.5 Write unit tests in `tests/CreditServiceCollabTest.php`
    - Cover happy paths, `InsufficientCreditsError`, `FrozenBalanceError`, no-change-on-failure, and the new entry types
    - _Requirements: 2.2, 2.3, 2.4, 2.5, 2.6, 2.8_

- [x] 3. Activity service
  - [x] 3.1 Create `api/lib/activity_service.php`
    - Add `ACTIVITY_EVENT_TYPES`, `activity_record()` (throws `InvalidArgumentException` before insert, never opens a transaction) and `activity_list()` (newest first, `explainer_id` only when it still exists and is visible, no emails)
    - _Requirements: 3.1, 3.2, 3.8, 3.9, 13.1, 13.3_

  - [ ]* 3.2 Write property test for event type validation
    - **Property 4: Activity event type validation**
    - **Validates: Requirements 3.2**

  - [ ]* 3.3 Write property test for activity pagination
    - **Property 9: Activity pagination covers the list exactly once**
    - **Validates: Requirements 13.9**

- [x] 4. Config and email templates
  - [x] 4.1 Add `config_app_base_url()` to `api/lib/config.php` and `APP_BASE_URL` to `.env.example`
    - Return the trimmed value without trailing slash, or null when unset or not http(s)
    - _Requirements: 6.4, 6.10_

  - [x] 4.2 Extend `api/lib/email_templates.php`
    - Add the optional `action` field to `email_render()` without changing existing code emails
    - Add `email_collab_request_message()` and `email_collab_expired_message()`, escaping every dynamic value, with plain-text parts
    - _Requirements: 6.2, 6.3, 6.5, 6.6, 6.7, 12.7_

  - [ ]* 4.3 Write property test for email escaping
    - **Property 11: Email message escaping**
    - **Validates: Requirements 6.7**

- [x] 5. Gemini collab version generation
  - [x] 5.1 Add the collab prompt and client function
    - Add `gemini_collab_prompt()` in `api/lib/gemini_explainer_prompt.php` that fixes title and lens and quotes the Proposal_Text as data only
    - Add `gemini_generate_collab_version()` in `api/lib/gemini_client.php` reusing `gemini_post_generate()` and the existing response schema, with an injectable transport
    - _Requirements: 8.6, 8.7, 8.8, 8.9, 15.5, 16.1_

- [x] 6. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 7. Collab service
  - [x] 7.1 Implement `collab_clean_proposal()` and `collab_request()` in `api/lib/collab_service.php`
    - Validate input, rate limit (5 per 60 minutes), check published and not-creator, replay by key `collab_freeze:<request_id>`, balance pre-check
    - One transaction: lock explainer, re-check duplicate, `credit_freeze()`, insert request with `expires_at`, record the three events; map unique-index violations to 409
    - After commit send the Creator email through `mail_send()`; log mail failures without recipient or proposal text
    - _Requirements: 3.6, 3.7, 5.1, 5.3, 5.4, 5.5, 5.6, 5.7, 5.8, 5.9, 5.10, 5.11, 5.12, 5.13, 6.1, 6.8, 6.9, 15.4, 15.7_

  - [ ]* 7.2 Write property test for proposal text acceptance
    - **Property 5: Proposal text acceptance**
    - **Validates: Requirements 5.3**

  - [x] 7.3 Implement `collab_list()`, `collab_activity()` and `collab_decline()`
    - List incoming and outgoing with server-computed `seconds_left`, `can_afford`, `draft_explainer_id`, `pending_incoming`, and no emails
    - Decline: same 404 for missing and not-yours, 409 with current status, scoped expiry when overdue, release credits and record events in one transaction, 503 on failure
    - _Requirements: 7.1, 7.2, 7.3, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10, 10.1, 10.2, 10.3, 10.4, 10.5, 10.6, 13.1, 13.2, 15.8_

  - [ ]* 7.4 Write property test for the countdown
    - **Property 8: Countdown is a pure function of the two timestamps**
    - **Validates: Requirements 10.3**

  - [x] 7.5 Implement `collab_expire_overdue()`
    - Batch select overdue pending rows, one transaction per row, release credits, record events, continue after per-row failure, email the Requester after commit
    - Leave `accepted` rows untouched and read no session
    - _Requirements: 12.1, 12.2, 12.3, 12.4, 12.5, 12.6, 12.7, 12.8, 12.10, 12.11, 12.12_

  - [ ]* 7.6 Write property test for idempotent expiry
    - **Property 7: Overdue expiry is idempotent and refunds exactly once**
    - **Validates: Requirements 12.10, 12.11, 12.12**

  - [x] 7.7 Implement `collab_accept()`
    - Pre-checks (ownership, status, expiry, `creator_needs_credits`, other accepted request), idempotent replay for `accepted`
    - Gemini text and optional TTS before any transaction, validate with existing generator validators, discard `image_url`, make no image call
    - One transaction: lock request, lock wallets in ascending user id, `credit_settle_frozen()`, `credit_apply()` as `collab_share`, insert the Collab_Draft at `MAX+1`, set request `accepted`, record events; roll back and delete narration file on failure
    - _Requirements: 8.1, 8.2, 8.3, 8.4, 8.5, 8.6, 8.9, 8.10, 8.11, 8.12, 8.13, 8.14, 8.15, 8.16, 8.17, 8.20, 15.6_

  - [ ]* 7.8 Write property test for settlement
    - **Property 10: Settlement moves exactly 10 and 10, and creates exactly one version**
    - **Validates: Requirements 8.18**

  - [ ]* 7.9 Write flow tests for request, decline, accept and expiry
    - Cover status codes, ledger rows, wallet changes and Activity_Events for each precondition, with Gemini, TTS and mail test doubles and no network call
    - Include a test that a mail failure does not fail the request
    - Files: `tests/CollabRequestTest.php`, `tests/CollabDeclineTest.php`, `tests/CollabAcceptTest.php`, `tests/CollabExpireTest.php`
    - _Requirements: 17.2, 17.4, 17.5, 17.7, 5.7, 5.11, 6.8, 7.4, 8.4, 8.10, 12.4_

- [x] 8. Version visibility, publish and My Space changes
  - [x] 8.1 Restrict public reads to published versions
    - Add `v.status = 'published'` to `explainers_list`, `explainers_detail`, SQL search and semantic search in `api/lib/search_service.php`, and the embedding scan in `api/lib/embedding_service.php`
    - Return 404 for a draft version number for every viewer; keep `generator_load_owned()` and the `draft` action loading the highest version for the Creator
    - _Requirements: 9.1, 9.2, 9.3, 14.7_

  - [x] 8.2 Extend the explainer detail and list responses
    - Add `creator`, `collaborator`, `viewer` (`is_creator`, `open_request`) and `co_authors`; expose no email or user id
    - _Requirements: 4.1, 4.2, 14.8_

  - [x] 8.3 Record activity in generation and publish, and publish Draft_Versions
    - Record `explainer_generated` in `generator_generate()` inside the charge transaction
    - Let `generator_publish()` publish a Draft_Version of a published explainer, require a saved video when it has scenes (409), record `explainer_published` once, and avoid duplicate events on repeat
    - Add `collab_complete()` in `api/lib/collab_service.php`: set request `completed`, record `collab_completed` for both Co_Authors, refresh the embedding, delete the narration file, keep scene images and earlier media; keep `generator_delete_draft()` refusing published explainers
    - _Requirements: 3.3, 3.4, 3.5, 9.4, 9.5, 9.6, 9.7, 9.8, 9.9, 9.10, 14.3_

  - [x] 8.4 Update `generator_my_space()` Drafts, Created and Collaborated tabs
    - Drafts: add the "v2 draft" branch with the Requester username; Created: Published_Versions only; Collaborated: explainers with a published version by the session user, with `collab_version` and `creator_username`
    - _Requirements: 9.11, 9.12, 14.1, 14.2_

  - [ ]* 8.5 Write visibility tests and property test
    - **Property 6: Only published versions are ever visible to a reader**
    - **Validates: Requirements 9.1, 9.2**
    - Example tests that list, detail, SQL search and semantic search never expose a Draft_Version (`tests/CollabVisibilityTest.php`)
    - _Requirements: 17.6_

- [x] 9. Wallet endpoint and expiry hooks
  - [x] 9.1 Return `frozen` from `credits.php` and call expiry before reads
    - Add `frozen` to `balance` and `me`; call `collab_expire_overdue()` with the session user id before `balance`, `me`, `ledger` and `explainers.php` `my_space`, ignoring its failure
    - _Requirements: 2.11, 12.9_

- [x] 10. Collab endpoint
  - [x] 10.1 Create `api/collabs.php`
    - Add `collabs_handle()` with the verb and action allow-list (405 otherwise), 4096-byte JSON bodies, session-derived user id, expiry call before each action, Envelope responses with status codes from the allowed set
    - Wire `request`, `list`, `accept`, `decline` and `activity` to `collab_service.php`
    - _Requirements: 5.1, 5.2, 5.13, 7.1, 7.2, 8.1, 10.1, 10.5, 12.9, 13.1, 13.2, 15.1, 15.2, 15.3, 16.2_

  - [ ]* 10.2 Write endpoint tests
    - Cover 401, 400, 405, forged `user_id` in the body, probing another user's request id, and absence of emails in responses
    - _Requirements: 15.1, 15.2, 15.3, 15.8, 13.2_

  - [ ]* 10.3 Write concurrency integration tests
    - `tests/CollabConcurrencyTest.php` in the style of `CreditConcurrencyTest` and `CreditConcurrencyWorker`: simultaneous `request` calls (one request, one freeze), simultaneous `accept` calls (one settlement, one draft), and an `accept`/`decline` race
    - _Requirements: 17.3, 2.13, 5.14, 7.9, 8.19_

- [x] 11. Checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

- [x] 12. Frontend
  - [x] 12.1 Show frozen credits and ledger labels
    - Show `frozen` next to the balance when greater than 0 (in `public/js/auth.js`) and label the three new entry types in `public/js/ledger.js`
    - _Requirements: 2.11, 2.12_

  - [x] 12.2 Create `public/js/collab.js`
    - Request Collab form modal (live count, balance and shortfall message, Submit disabled below 10 credits), and the Collab Requests panel with Incoming and Outgoing lists, per-second countdown driven by `seconds_left`, reload at 0, status wording, confirm dialogs, deep-link highlight, completed-version link
    - Use `textContent` for all API text, `Cards.renderPager`, and ARIA tab roles
    - _Requirements: 4.8, 4.9, 4.10, 4.11, 10.7, 10.8, 10.9, 10.10, 10.11, 10.12, 10.13, 10.14, 10.15, 16.3, 16.6_

  - [x] 12.3 Create `public/js/activity.js`
    - Activity tab with one sentence per event type, generic fallback, amount and date, pagination with `Cards.renderPager`, empty state, links that open explainers like ledger links
    - _Requirements: 13.4, 13.5, 13.6, 13.7, 16.3, 16.6_

  - [x] 12.4 Wire the new tabs in `public/js/myspace.js`
    - Add Collab Requests (with the `pending_incoming` badge) and Activity tabs, keyboard navigation, and the Collaborated tab data and v2 draft label
    - _Requirements: 10.7, 14.1, 9.11, 16.3, 16.6_

  - [x] 12.5 Update `public/js/player.js`
    - Show Request Collab, the disabled pending state, or no button per viewer and version; open login for Guests; show the co-author line; one version button per Published_Version, latest preselected, with v1 still playing its own file
    - _Requirements: 4.3, 4.4, 4.5, 4.6, 4.7, 14.4, 14.5, 14.6_

  - [x] 12.6 Wire the accept flow to the existing pipeline
    - On accept: confirmation text, Loader with `hideLoader()` on all exits, disable buttons, handle `creator_needs_credits`, run the existing illustrate step (max 2 concurrent) when enabled, then open the Studio with the draft; reuse `generator.js` and `studio.js` without copying
    - Offer "Publish v<N>" only with a saved video, refresh balance, My Space and catalog after publish, and let the Drafts tab open a "v2 draft" in the Studio
    - _Requirements: 11.1, 11.2, 11.3, 11.4, 11.5, 11.6, 11.7, 11.8, 11.9, 11.10_

  - [x] 12.7 Add styles to `public/css/styles.css`
    - Neo-Brutalist styles for the form modal, panel, badge, countdown and activity list, usable down to 360px wide
    - _Requirements: 16.5_

  - [x] 12.8 Bump cache-busting versions and add script tags
    - In `public/index.html` and `public/catalog.html`, add `collab.js?v=1.0` and `activity.js?v=1.0` after `myspace.js`
    - Bump `?v=` by 0.1 for each changed file only: `styles.css`, `myspace.js`, `player.js`, `auth.js`, `ledger.js`, and `generator.js` or `studio.js` if edited
    - _Requirements: 16.4_

- [x] 13. Documentation
  - [x] 13.1 Update docs
    - Describe the migration, `APP_BASE_URL` and the collab flow in `README.md`, `sql/README.md` and `DEPLOY.md`
    - Update `.kiro/steering/tech.md` and `product.md` only where they conflict with the frozen-balance design
    - _Requirements: 6.10, 16.7_

- [x] 14. Final checkpoint - Ensure all tests pass
  - Ensure all tests pass, ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP
- Each task references specific requirements for traceability
- Property tests use Eris with at least 100 iterations; concurrency tests use a small fixed number of scenarios
- All tests use test doubles for Gemini text, TTS and mail, so none makes a network call
- Spec 04 (leaderboard, CRON, side quest) is out of scope

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1", "1.3", "4.1"] },
    { "id": 1, "tasks": ["1.2", "2.1", "3.1", "4.2", "5.1"] },
    { "id": 2, "tasks": ["2.2", "2.3", "2.4", "2.5", "3.2", "3.3", "4.3"] },
    { "id": 3, "tasks": ["6"] },
    { "id": 4, "tasks": ["7.1"] },
    { "id": 5, "tasks": ["7.2", "7.3"] },
    { "id": 6, "tasks": ["7.4", "7.5"] },
    { "id": 7, "tasks": ["7.6", "7.7"] },
    { "id": 8, "tasks": ["7.8", "8.1"] },
    { "id": 9, "tasks": ["8.2"] },
    { "id": 10, "tasks": ["8.3"] },
    { "id": 11, "tasks": ["8.4", "9.1"] },
    { "id": 12, "tasks": ["7.9", "8.5", "10.1"] },
    { "id": 13, "tasks": ["10.2", "10.3"] },
    { "id": 14, "tasks": ["11"] },
    { "id": 15, "tasks": ["12.1", "12.2", "12.3", "12.7"] },
    { "id": 16, "tasks": ["12.4", "12.5"] },
    { "id": 17, "tasks": ["12.6"] },
    { "id": 18, "tasks": ["12.8", "13.1"] },
    { "id": 19, "tasks": ["14"] }
  ]
}
```
