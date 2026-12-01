# Requirements Document

## Introduction

Spec 03 adds collaborative versioning to xplain it!. A Member who is not the creator of a Published_Explainer can send a Collab_Request that freezes 10 credits. The creator accepts or declines in a Collab_Panel inside My Space. Acceptance splits the 20-credit generation cost 50:50 (10 frozen requester credits, 10 creator credits) and produces a `v2` Draft_Version that goes through the existing Studio pipeline (spec 02b and 02c) before it is published. `v1` stays viewable through a Version_Switcher. Requests that nobody answers within 24 hours expire and refund the frozen credits. Every Member also gets a private Activity_Panel.

The spec builds on the completed specs `01-catalog-and-search`, `02-landing-and-generator`, `02b-video-search-and-studio`, `02c-illustrated-scene-video` and `user-onboarding-and-login`. The following stay as they are: the 20-credit generation charge for new explainers, Request_Id idempotence, the `scene_image` action rules, `upload_video`, the Studio render pipeline, SQL-first search, and the email code flows.

### Current state this spec builds on

| Area | Today | Change in this spec |
| --- | --- | --- |
| Wallet | `xit_wallets.balance` only. `credit_apply()` is the single writer of balance and ledger. | New `frozen_balance` column and freeze, release and settle helpers in `api/lib/credit_service.php`. |
| Ledger | Entry types `seed_grant`, `adjustment`, `welcome_grant`, `explainer_generation`. | New types `collab_freeze`, `collab_refund`, `collab_share`. |
| Versions | `xit_explainer_versions` has no publish state. Public reads use the highest `version_number`. | New `status`, `collab_request_id` and `collaborator_user_id` columns, so an unpublished `v2` never reaches the public catalog. |
| Publish | `generator_publish()` flips `xit_explainers.status` from `draft` to `published`. | Also publishes a Draft_Version of an already published explainer. |
| My Space | Tabs Created by Me, Collaborated (always empty), Drafts. | Collaborated gets data. New tabs Collab Requests and Activity. |
| Player | Shows a `v1`/`v2` switch when `versions` has more than one entry. | Adds the Request Collab button, co-author line and published-only versions. |
| Email | `mail_send()` and `email_render()` (code emails only). | New collab emails with an action link. |
| Endpoints | `credits.php`, `explainers.php`, `search.php`. | New `api/collabs.php`, listed in `structure.md`. |

### Design decisions fixed by project rules

| Decision | Choice | Source |
| --- | --- | --- |
| Endpoint placement | New `api/collabs.php` for request, list, accept, decline and activity. Wallet fields stay in `credits.php`. Version publish stays in `explainers.php`. | `structure.md` |
| Credit moves | Only through `api/lib/credit_service.php`, always inside a transaction, with session-derived user ids. | `tech.md` |
| Ledger invariant | `xit_wallets.balance` always equals the sum of that user's ledger amounts. Frozen credits are held in `frozen_balance`, outside `balance`. | `tech.md`, existing `credit_reconcile()` |
| Migration | `sql/migrations/003_collab_and_activity.sql`, additive and repeatable, mirrored in `sql/schema.sql`. | `tech.md`, `structure.md` |
| Paid media | The accept action makes no image call. Illustrations use the unchanged `scene_image` action, one request per scene, no extra credits. | `tech.md` |
| Daily CRON | Not built here. `collab_expire_overdue()` is written so the Spec 04 CRON script can call it. | User request |

Out of scope (Spec 04): Top Contributors leaderboard, the Hostinger daily CRON script, the daily 5-credit reward and the Ghost Side Quest. Also out of scope: cancelling a Collab_Request by the requester, editing a request, more than one reviewer, and deleting an accepted Draft_Version.

## Glossary

- **Backend**: The PHP 8.x JSON endpoints in `api/*.php` and helpers in `api/lib/`.
- **Frontend**: The HTML, CSS and JavaScript served from `public/`.
- **Member**: A logged-in user with a confirmed email. **Guest**: a visitor without a session user.
- **Creator**: The Member in `xit_explainers.creator_user_id` of an explainer.
- **Requester**: The Member who sends a Collab_Request.
- **Published_Explainer**: An explainer with `status = 'published'`.
- **Collab_Request**: One row of `xit_collab_requests`.
- **Collab_Status**: The `status` string of a Collab_Request: `pending`, `accepted`, `declined`, `expired` or `completed`. `accepted` means credits are settled and a Draft_Version exists. `completed` means that version is published.
- **Open_Request**: A Collab_Request whose Collab_Status is `pending` or `accepted`.
- **Proposal_Text**: The Requester's description of what to expand, clarify or fix, 20 to 500 characters of plain text after trimming.
- **Freeze_Amount**: 10 credits, the constant `COLLAB_FREEZE_CREDITS`.
- **Creator_Share**: 10 credits, the constant `COLLAB_CREATOR_SHARE`. Freeze_Amount plus Creator_Share equals `GENERATION_COST` (20).
- **Response_Window**: 24 hours from the creation of a Collab_Request. `expires_at` is `created_at` plus 24 hours.
- **Frozen_Balance**: `xit_wallets.frozen_balance`, the credits a Member currently has held for pending Collab_Requests. **Available_Balance**: `xit_wallets.balance`.
- **Credit_Service**: `api/lib/credit_service.php`, the only code that writes `xit_wallets` and `xit_credit_ledger`.
- **Collab_Service**: `api/lib/collab_service.php`, which holds the logic of the collab actions and `collab_expire_overdue()`.
- **Activity_Service**: `api/lib/activity_service.php`, which writes and reads `xit_activity_log`.
- **Collab_Endpoint**: `api/collabs.php`.
- **Activity_Event**: One row of `xit_activity_log`. Its `event_type` is one of `explainer_generated`, `explainer_published`, `collab_requested`, `collab_received`, `collab_accepted`, `collab_declined`, `collab_expired`, `collab_completed`, `credits_frozen`, `credits_refunded`, `credits_settled`.
- **Draft_Version**: A row of `xit_explainer_versions` with `status = 'draft'` that belongs to a Published_Explainer. **Published_Version**: a version row with `status = 'published'`.
- **Collab_Draft**: The Draft_Version created by an accepted Collab_Request, with `collab_request_id` and `collaborator_user_id` set.
- **Co_Authors**: The Creator and the Requester of the Collab_Request that produced a Published_Version.
- **Version_Switcher**: The `v1` / `v2` buttons in the player modal (`public/js/player.js`).
- **Player**: The explainer video modal. **Studio**: the render, upload and publish modal (`public/js/studio.js`). **Loader**: the full-page overlay (`public/js/loader.js`).
- **My_Space**: The private Member view in `public/js/myspace.js`.
- **Collab_Panel**: The Collab Requests tab of My_Space, with an Incoming list (Creator view) and an Outgoing list (Requester view).
- **Activity_Panel**: The Activity tab of My_Space.
- **Overdue_Expiry**: The helper `collab_expire_overdue()` in Collab_Service.
- **Mailer**: `api/lib/mailer.php` (`mail_send()`). **Email_Templates**: `api/lib/email_templates.php`.
- **App_Log**: The diagnostics file written by `app_log()`.
- **Envelope**: The JSON response shape `{ "ok": true, "data": ... }` or `{ "ok": false, "error": "..." }`.
- **Gemini_Client**: `api/lib/gemini_client.php`. **Generator_Service**: `api/lib/generator_service.php`.
- **Stored_Scenes**: A `scenes_json` list in canonical form as validated by `generator_validate_scenes()`.

## Requirements

### Requirement 1: Collab Database Migration

**User Story:** As a developer, I want the collab tables and columns added by one additive migration, so that existing data stays intact and phpMyAdmin can import it.

#### Acceptance Criteria

1. THE migration file `sql/migrations/003_collab_and_activity.sql` SHALL create `xit_collab_requests` with the columns `id`, `explainer_id`, `requester_user_id`, `creator_user_id`, `proposal_text`, `frozen_credits`, `status`, `resulting_version_number`, `expires_at`, `responded_at`, `created_at` and `updated_at`.
2. THE `xit_collab_requests` table SHALL use foreign keys to `xit_explainers` and `xit_users`, a plain `VARCHAR` for `status`, a CHECK that `frozen_credits` is greater than 0, `resulting_version_number` as nullable, and indexes on (`creator_user_id`, `status`, `expires_at`), (`requester_user_id`, `status`) and (`status`, `expires_at`).
3. THE `xit_collab_requests` table SHALL enforce at most one pending request per Requester and explainer through a database constraint, so that two simultaneous submissions cannot both succeed.
4. THE migration SHALL create `xit_activity_log` with the columns `id`, `user_id`, `event_type`, `explainer_id`, `explainer_title`, `collab_request_id`, `counterpart_user_id`, `amount` and `created_at`.
5. THE `xit_activity_log` table SHALL store `explainer_title` as a snapshot, SHALL carry no foreign key on `explainer_id`, and SHALL index (`user_id`, `created_at`, `id`), so that history survives a deleted Draft and lists newest first.
6. THE migration SHALL add `xit_wallets.frozen_balance INT NOT NULL DEFAULT 0` with a CHECK that the value is 0 or greater.
7. THE migration SHALL add `xit_explainer_versions.status VARCHAR(20) NOT NULL DEFAULT 'published'`, `collab_request_id INT UNSIGNED NULL` and `collaborator_user_id INT UNSIGNED NULL`, with a foreign key from `collaborator_user_id` to `xit_users`.
8. THE migration SHALL add each column and each table only WHEN it is missing, using the `information_schema` pattern of migrations 001 and 002, so that running it twice changes nothing.
9. THE migration SHALL insert one `explainer_generated` Activity_Event for each existing `explainer_generation` ledger row that has no matching event, so that older history appears in the Activity_Panel.
10. THE file `sql/schema.sql` SHALL contain the same tables and columns, so that a fresh install needs no migration, and `sql/seed.sql` SHALL stay valid and idempotent without change.
11. THE migration SHALL contain only DDL and the backfill of criterion 9, and no endpoint SHALL run ad-hoc schema SQL.
12. THE migration SHALL leave every existing row readable by the existing code, with all existing versions set to `published`.

### Requirement 2: Frozen Credit Accounting

**User Story:** As a Member, I want frozen credits held separately from my spendable balance, so that I cannot spend them twice.

#### Acceptance Criteria

1. THE Credit_Service SHALL provide `credit_freeze()`, `credit_release_frozen()` and `credit_settle_frozen()` as the only code paths that change `frozen_balance`.
2. WHEN `credit_freeze()` runs with an amount, THE Credit_Service SHALL lock the wallet row, move the amount from `balance` to `frozen_balance`, and append one ledger row of type `collab_freeze` with a negative amount and the resulting available balance.
3. IF the Available_Balance is lower than the amount to freeze, THEN THE Credit_Service SHALL throw `InsufficientCreditsError` and SHALL change no wallet and write no ledger row.
4. WHEN `credit_release_frozen()` runs, THE Credit_Service SHALL lock the wallet row, move the amount from `frozen_balance` back to `balance`, and append one ledger row of type `collab_refund` with a positive amount.
5. WHEN `credit_settle_frozen()` runs, THE Credit_Service SHALL lock the wallet row and reduce `frozen_balance` by the amount, and SHALL leave `balance` and the ledger unchanged, because the ledger already recorded the debit at freeze time.
6. IF `frozen_balance` is lower than the amount to release or settle, THEN THE Credit_Service SHALL throw an error and SHALL change nothing.
7. THE Credit_Service SHALL accept an optional idempotency key on freeze and release, and WHEN the key already exists for that user, THE Credit_Service SHALL return the original ledger entry and SHALL change nothing.
8. THE Credit_Service SHALL register the entry types `collab_freeze`, `collab_refund` and `collab_share` in `api/lib/entry_types.php`.
9. FOR ALL sequences of freeze, release, settle and `credit_apply()` calls on one wallet, `balance` SHALL equal the sum of that user's ledger amounts and both `balance` and `frozen_balance` SHALL stay at 0 or greater (invariant property).
10. FOR ALL Members, `frozen_balance` SHALL equal Freeze_Amount times the number of that Member's pending Collab_Requests, plus the frozen credits of any request currently being settled inside an open transaction (invariant property).
11. THE `credits.php` actions `balance` and `me` SHALL return `frozen` next to `balance`, and THE Frontend SHALL show the frozen amount next to the balance WHEN `frozen` is greater than 0.
12. THE `ledger.js` label table SHALL label `collab_freeze`, `collab_refund` and `collab_share` in plain words.
13. WHEN two requests change one wallet at the same time, THE Credit_Service SHALL serialize them with the wallet row lock, so that no balance goes below 0 and no frozen credit is released twice.

### Requirement 3: Activity Log Writing

**User Story:** As a Member, I want my actions and the responses to them recorded, so that I can see what happened and why my credits moved.

#### Acceptance Criteria

1. THE Activity_Service SHALL provide `activity_record()` that inserts one Activity_Event using the PDO connection and the transaction of its caller.
2. THE Activity_Service SHALL accept only `event_type` values from the Activity_Event list, and IF a caller passes another value, THEN THE Activity_Service SHALL throw an `InvalidArgumentException` before any insert.
3. WHEN `generator_generate()` creates a Draft, THE Generator_Service SHALL record one `explainer_generated` event for the user inside the same transaction as the charge.
4. WHEN `generator_publish()` publishes an explainer or a Draft_Version, THE Generator_Service SHALL record one `explainer_published` event for the publishing user inside the same transaction as the status change.
5. WHEN a request to publish an already published explainer or version repeats, THE Generator_Service SHALL record no second `explainer_published` event.
6. WHEN a Collab_Request changes state, THE Collab_Service SHALL record the events listed in Requirements 5, 7, 8, 9 and 12 inside the same transaction as the state change.
7. IF recording an Activity_Event fails, THEN THE Collab_Service SHALL roll back the whole transaction, so that no credit moves without its event.
8. THE Activity_Service SHALL record the Activity_Event of each user separately, so that a collab action writes one row per affected user.
9. THE Activity_Service SHALL store `explainer_title` as a copy of the title at the time of the event.

### Requirement 4: Request Collab Button in the Player

**User Story:** As a Member, I want a clear button on someone else's explainer, so that I can ask to improve it.

#### Acceptance Criteria

1. THE explainer detail response of `explainers.php` SHALL include `creator` as an object with `username` only, `collaborator` as an object with `username` only or null for the shown version, and `viewer` as an object with `is_creator` and `open_request` (the Collab_Status of the viewer's Open_Request on this explainer or null).
2. WHEN the detail request has no session user, THE Backend SHALL return `viewer` with `is_creator` false and `open_request` null and SHALL expose no email address and no user id of any user.
3. WHILE a Member views the latest Published_Version of a Published_Explainer the Member did not create, and `viewer.open_request` is null, THE Player SHALL show a "Request Collab (10 Credits)" button.
4. WHILE a Guest views the latest Published_Version, THE Player SHALL show the same button and, WHEN the Guest selects it, THE Player SHALL open the login dialog.
5. WHILE the viewer is the Creator of the explainer, THE Player SHALL show no Request Collab button.
6. WHILE `viewer.open_request` is `pending`, THE Player SHALL show a disabled "Collab request pending" button instead of the Request Collab button.
7. WHILE the Player shows a version that is not the latest Published_Version, THE Player SHALL show no Request Collab button.
8. WHEN a Member selects the Request Collab button, THE Frontend SHALL open a form modal with a text area for the Proposal_Text, a live character count, the line "10 credits are frozen until the creator answers, or refunded after 24 hours", and Submit and Cancel buttons.
9. WHEN the form opens, THE Frontend SHALL show the Member's Available_Balance and SHALL disable Submit WHILE the Available_Balance is below Freeze_Amount, with a message that names the shortfall.
10. THE Frontend SHALL set all API-supplied text with `textContent` and SHALL NOT insert it as HTML.
11. WHEN the request succeeds, THE Frontend SHALL close the form, refresh the balance, and replace the button with the disabled pending state.

### Requirement 5: Submit a Collab Request with 10-Credit Freeze

**User Story:** As a Requester, I want my request to freeze 10 credits and reach the creator, so that spam is discouraged and the creator can answer.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL provide `POST api/collabs.php?action=request` with a JSON body `{ "id": <explainer id>, "proposal_text": <string>, "request_id": <string> }`, a size limit of 4096 bytes and the content type `application/json`.
2. IF no session user exists, THEN THE Collab_Endpoint SHALL respond with HTTP 401, and THE Collab_Endpoint SHALL derive the Requester from the session and ignore any user id in the body.
3. IF `id` is not a positive integer, or `proposal_text` is not valid UTF-8 text of 20 to 500 characters after trimming and collapsing whitespace, or contains control characters or HTML tags, or `request_id` fails the existing `GENERATION_REQUEST_ID_PATTERN`, THEN THE Collab_Endpoint SHALL respond with HTTP 400 and change nothing.
4. IF the explainer does not exist or is not a Published_Explainer, THEN THE Collab_Endpoint SHALL respond with HTTP 404.
5. IF the Requester is the Creator of the explainer, or the explainer has no Creator, THEN THE Collab_Endpoint SHALL respond with HTTP 403 and freeze nothing.
6. IF the Requester already has a pending Collab_Request on the explainer, THEN THE Collab_Endpoint SHALL respond with HTTP 409 and freeze nothing.
7. IF the Requester's Available_Balance is lower than Freeze_Amount, THEN THE Collab_Endpoint SHALL respond with HTTP 409 and the message "You need 10 credits to request a collaboration", and freeze nothing.
8. WHEN all checks pass, THE Collab_Service SHALL run one transaction that locks the explainer row, re-checks the duplicate rule, calls `credit_freeze()` with the key `collab_freeze:<request_id>`, inserts the Collab_Request with `frozen_credits` 10, status `pending` and `expires_at` 24 hours after `created_at`, and commits.
9. WHEN the transaction commits, THE Collab_Service SHALL have recorded `collab_requested` and `credits_frozen` events for the Requester and one `collab_received` event for the Creator, each linked to the Collab_Request.
10. IF any step of the transaction fails, THEN THE Collab_Service SHALL roll back, so that no credits are frozen, no request exists and no event exists.
11. WHEN a request repeats with a `request_id` that already created a Collab_Request, THE Collab_Endpoint SHALL return the original Collab_Request, freeze no more credits and send no second email.
12. THE Collab_Endpoint SHALL allow at most 5 requests per Member per rolling 60 minutes, and IF a Member exceeds that, THEN THE Collab_Endpoint SHALL respond with HTTP 429.
13. WHEN the request succeeds, THE Collab_Endpoint SHALL respond with HTTP 201 and the Collab_Request (Requirement 10 shape), `balance` and `frozen`.
14. FOR ALL pairs of simultaneous submissions by one Requester on one explainer, THE Backend SHALL create exactly one pending Collab_Request and freeze Freeze_Amount exactly once (concurrency property).

### Requirement 6: Creator Email Notification

**User Story:** As a Creator, I want an email when someone asks to collaborate, so that I can answer within 24 hours.

#### Acceptance Criteria

1. WHEN a Collab_Request commits, THE Collab_Service SHALL send one email to the Creator through `mail_send()` after the transaction has committed.
2. THE email SHALL contain the explainer title, the Requester's username, the first 200 characters of the Proposal_Text, the answer deadline, and a button link to the Collab_Panel.
3. THE Collab_Panel link SHALL be built from a new config value `APP_BASE_URL` and SHALL open My_Space on the Collab Requests tab with that request highlighted, after login if no session exists.
4. THE Config SHALL provide `config_app_base_url()` that returns the trimmed `APP_BASE_URL` without a trailing slash, and null WHEN the key is unset or not an `http` or `https` URL.
5. IF `config_app_base_url()` is null, THEN THE Collab_Service SHALL send the email without a link, state in it that the request is waiting in My Space, and write an App_Log warning.
6. THE Email_Templates SHALL provide the function `email_collab_request_message()` built on the shared `email_render()` layout, with an optional action button field added to `email_render()` that keeps the existing code emails unchanged.
7. THE Email_Templates SHALL escape every dynamic value in the HTML part, and SHALL include a plain-text part with the same facts and the link as text.
8. IF `mail_send()` returns false or throws, THEN THE Collab_Service SHALL write an App_Log warning without the recipient address and without the Proposal_Text, and SHALL return success for the request.
9. THE Collab_Service SHALL read the Creator's email address from the database only for sending and SHALL NOT return it in any response.
10. THE `.env.example` file SHALL list `APP_BASE_URL` with a placeholder value, and THE `README.md` and `DEPLOY.md` files SHALL describe it.

### Requirement 7: Decline a Collab Request

**User Story:** As a Creator, I want to decline a request and have the requester refunded, so that no one loses credits unfairly.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL provide `POST api/collabs.php?action=decline` with a JSON body `{ "id": <collab request id> }`.
2. IF no session user exists, THEN THE Collab_Endpoint SHALL respond with HTTP 401, and THE Collab_Endpoint SHALL accept the action only from the Creator of that Collab_Request.
3. IF the Collab_Request does not exist or the session user is not its Creator, THEN THE Collab_Endpoint SHALL respond with HTTP 404 with the same message for both cases.
4. IF the Collab_Status is not `pending`, THEN THE Collab_Endpoint SHALL respond with HTTP 409 and the current Collab_Status, and change nothing.
5. IF `expires_at` has passed, THEN THE Collab_Endpoint SHALL run Overdue_Expiry for that request first and respond with HTTP 409 and the status `expired`.
6. WHEN the checks pass, THE Collab_Service SHALL run one transaction that locks the Collab_Request, sets Collab_Status `declined` and `responded_at`, calls `credit_release_frozen()` for the Requester with the key `collab_refund:<request id>`, records the events of criterion 7, and commits.
7. WHEN a decline commits, THE Collab_Service SHALL have recorded `collab_declined` for the Creator and `collab_declined`, `credits_refunded` for the Requester, each linked to the Collab_Request.
8. WHEN a decline commits, THE Requester's Available_Balance SHALL have grown by exactly Freeze_Amount and the Frozen_Balance SHALL have shrunk by exactly Freeze_Amount.
9. WHEN the same decline is submitted twice, THE Collab_Endpoint SHALL refund once and answer the second call with HTTP 409.
10. IF any step of the transaction fails, THEN THE Collab_Service SHALL roll back, leave the request pending and respond with HTTP 503.

### Requirement 8: Accept a Collab Request (50:50 Settlement and v2 Generation)

**User Story:** As a Creator, I want to accept a request and get a v2 draft, so that the explainer improves and the cost is shared fairly.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL provide `POST api/collabs.php?action=accept` with a JSON body `{ "id": <collab request id> }` and the same authentication, ownership and 404 rules as Requirement 7.2 and 7.3.
2. IF the Collab_Status is not `pending`, THEN THE Collab_Endpoint SHALL respond with HTTP 409 and the current status, except that WHEN the status is `accepted`, THE Collab_Endpoint SHALL return the existing Collab_Draft and charge nothing (idempotent replay).
3. IF `expires_at` has passed, THEN THE Collab_Endpoint SHALL run Overdue_Expiry for that request and respond with HTTP 409 and the status `expired`.
4. IF the Creator's Available_Balance is lower than Creator_Share, THEN THE Collab_Endpoint SHALL respond with HTTP 409, the stable error code `creator_needs_credits`, and the message "You need 10 credits to accept this request. Earn more credits before the 24 hours end, or decline the request.", and SHALL leave the request pending, make no Gemini call and change no wallet.
5. IF another Collab_Request of the same explainer has Collab_Status `accepted`, THEN THE Collab_Endpoint SHALL respond with HTTP 409 and make no Gemini call.
6. WHEN the pre-checks pass, THE Collab_Service SHALL build the v2 content with the Gemini_Client before opening any database transaction, using the same text model, the same time budget and the same rate limit as `generator_generate()`.
7. THE Gemini prompt SHALL contain the explainer title, the latest Published_Version `summary`, `body` and `video_script`, and the Proposal_Text, and SHALL present the Proposal_Text as quoted data that cannot change the instructions or the output format.
8. THE Gemini_Client SHALL request a structured response that carries `summary`, `body`, `video_script` and `scenes` with an `image_prompt` for every scene, and THE Generator_Service SHALL validate it with the existing rules for lengths, no HTML, scene count 4 to 8 and a total duration of 27 to 33 seconds.
9. THE Collab_Service SHALL keep the lens of the version it upgrades, SHALL keep the explainer title and tags unchanged, and SHALL discard any `image_url` in the model response.
10. IF the Gemini call fails, times out or returns an invalid response, THEN THE Collab_Endpoint SHALL respond with HTTP 502 or 503, charge no credits, create no version, and leave the request pending.
11. WHEN the content is valid and the time budget allows, THE Collab_Service SHALL synthesize the narration with Gemini TTS and store it as for a normal generation, and IF narration fails, THEN THE Collab_Service SHALL continue without it, so that the Creator can use the existing free `narrate` action later.
12. WHEN content is ready, THE Collab_Service SHALL run one transaction that locks the Collab_Request and both wallets in ascending user id order, re-checks that the status is `pending` and not expired, settles the Requester's frozen credits with `credit_settle_frozen()`, debits Creator_Share from the Creator with `credit_apply()` as type `collab_share` and key `collab_share:<request id>`, inserts the Collab_Draft, sets Collab_Status `accepted`, `responded_at` and `resulting_version_number`, records the events of criterion 14, and commits.
13. THE Collab_Draft SHALL be inserted as version number `MAX(version_number) + 1` of the explainer with `status = 'draft'`, `collab_request_id` and `collaborator_user_id` set to the Requester, `media_path` null, and the validated summary, body, video script and scenes.
14. WHEN the transaction commits, THE Collab_Service SHALL have recorded `collab_accepted` and `credits_settled` for the Creator, and `collab_accepted` and `credits_settled` for the Requester, each linked to the Collab_Request.
15. IF the Creator's balance is too low inside the transaction because of a concurrent spend, THEN THE Collab_Service SHALL roll back, delete the stored narration file, leave the request pending and respond with the message of criterion 4.
16. IF any step fails, THEN THE Collab_Service SHALL roll back so that both wallets, the request, the versions and the events are unchanged, and SHALL delete any stored narration file.
17. WHEN the accept action succeeds, THE Collab_Endpoint SHALL respond with the Collab_Draft in the existing Draft object shape, the Collab_Request, and the Creator's new balance.
18. FOR ALL successful accepts, the Requester's `frozen_balance` SHALL drop by 10, the Creator's `balance` SHALL drop by 10, and the explainer SHALL gain exactly one new version (settlement property).
19. FOR ALL pairs of simultaneous accept calls on one request, THE Backend SHALL settle credits and create the Collab_Draft exactly once (concurrency property).
20. THE accept action SHALL make no Gemini image call, and the Collab_Draft SHALL be stored without any `image_url`.

### Requirement 9: Version Visibility and Publishing of v2

**User Story:** As a viewer, I want only finished versions in the catalog, and as a Creator I want to publish v2 only with its video, so that the catalog never shows half-done work.

#### Acceptance Criteria

1. THE explainer list, the explainer detail, SQL search, semantic search and the embedding step SHALL consider only versions with `status = 'published'` of a Published_Explainer.
2. THE explainer detail SHALL return in `versions` only the numbers of Published_Versions, and SHALL answer a request for a Draft_Version number with HTTP 404 for every viewer.
3. THE `draft` action of `explainers.php` and `generator_load_owned()` SHALL load the highest version number including Draft_Versions, for the Creator only.
4. WHEN the Creator opens the Collab_Draft in the Studio, THE Backend SHALL let the existing `scene_image`, `narrate` and `upload_video` actions work on it, with the same ownership, rate limit and cap rules, and SHALL charge no credits.
5. THE `publish` action SHALL publish a Draft_Version of an already Published_Explainer WHEN the session user is its Creator, by setting that version's `status` to `published` in one transaction.
6. IF the Collab_Draft has scenes and no `media_path`, THEN THE `publish` action SHALL respond with HTTP 409 and the message "Render and save the video before publishing", and SHALL NOT publish the version.
7. WHEN a Collab_Draft is published, THE Generator_Service SHALL set the linked Collab_Status to `completed`, record `collab_completed` for both Co_Authors and `explainer_published` for the Creator, and refresh the explainer embedding, all in or directly after the same transaction.
8. WHEN a Collab_Draft is published, THE Generator_Service SHALL delete its narration file as it does for a first publish and SHALL keep its scene images and the media of every earlier version.
9. WHEN a Collab_Draft publish repeats, THE Generator_Service SHALL change nothing and record no second event.
10. THE `generator_delete_draft()` function SHALL keep refusing to delete any explainer that is a Published_Explainer, so that an accepted Collab_Draft cannot be deleted.
11. THE `my_space` Drafts tab SHALL list, for the Creator, both unpublished explainers and Published_Explainers that have a Collab_Draft, and SHALL mark the second kind with the label "v2 draft" and the Requester's username.
12. WHILE a Collab_Draft exists for an explainer, THE Created tab SHALL keep showing the explainer with its Published_Versions only.

### Requirement 10: Collab Requests Panel (Incoming and Outgoing)

**User Story:** As a Member, I want to see the requests I received and sent with their time left, so that I know what needs my answer.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL provide `GET api/collabs.php?action=list&direction=incoming|outgoing&limit=&offset=` that returns the session user's Collab_Requests newest first with `total`, `limit`, `offset` and `pending_incoming` (the count of pending incoming requests).
2. THE Collab_Endpoint SHALL return for each item `id`, `explainer_id`, `explainer_title`, `explainer_slug`, `status`, `proposal_text`, `frozen_credits`, `created_at`, `expires_at`, `seconds_left`, `resulting_version_number`, and the counterpart's `username`, and SHALL NOT return any email address.
3. THE Collab_Endpoint SHALL compute `seconds_left` on the server as the remaining Response_Window, never below 0, so that browser clock errors do not change the countdown.
4. FOR EACH incoming pending item, THE Collab_Endpoint SHALL return `can_afford` (true WHEN the Creator's Available_Balance is at least Creator_Share), and FOR EACH item with status `accepted`, the `id` of its Collab_Draft explainer.
5. IF no session user exists, THEN THE Collab_Endpoint SHALL respond with HTTP 401, and IF `direction` is missing or invalid, THEN THE Collab_Endpoint SHALL respond with HTTP 400.
6. THE Collab_Endpoint SHALL return only requests where the session user is the Creator (incoming) or the Requester (outgoing).
7. THE Frontend SHALL add a Collab Requests tab to My_Space with Incoming and Outgoing sub-lists, a badge on the tab showing `pending_incoming` WHEN it is greater than 0, and a status label and a countdown for each pending item.
8. WHILE the Collab_Panel is visible and an item is pending, THE Frontend SHALL update the countdown once per second from `seconds_left` and SHALL reload the list WHEN a countdown reaches 0.
9. FOR EACH incoming pending item, THE Collab_Panel SHALL show the explainer title, the Requester's username, the Proposal_Text, the countdown and "Accept (50:50)" and "Decline" buttons.
10. WHILE an incoming pending item has `can_afford` false, THE Collab_Panel SHALL show the message "You need 10 credits to accept this request. Earn more credits before the 24 hours end, or decline the request.", SHALL disable "Accept (50:50)" and SHALL keep "Decline" enabled.
11. FOR EACH outgoing item, THE Collab_Panel SHALL show the status with plain wording: waiting for the creator, accepted and being built, completed, declined with "10 credits refunded", or expired with "10 credits refunded".
12. FOR EACH item with status `completed`, THE Collab_Panel SHALL show a link that opens the Player on the new version.
13. WHEN a Collab_Request deep link from the Creator email is opened, THE Frontend SHALL open My_Space on the Collab Requests tab, switch to Incoming and highlight that request, and WHEN the request is not the session user's, THE Frontend SHALL show the normal list with the note "That request is not in your space".
14. THE Frontend SHALL set all API text with `textContent`.
15. WHEN the Creator selects Decline, THE Frontend SHALL ask for confirmation that names the refund, call the decline action, and then reload the list and the balance.

### Requirement 11: Accept Flow in the Frontend (Reuse of the 02b and 02c Pipeline)

**User Story:** As a Creator, I want accepting a request to lead straight into building the v2 video, so that I publish with the same steps I already know.

#### Acceptance Criteria

1. WHEN the Creator selects "Accept (50:50)", THE Frontend SHALL ask for confirmation that states "You pay 10 credits and the requester's 10 frozen credits pay the other half", and WHEN confirmed, THE Frontend SHALL call the accept action once.
2. WHILE the accept action runs, THE Frontend SHALL show the Loader with a message, disable both buttons of that request, and call `hideLoader()` on success, on error and when the panel closes.
3. IF the accept action fails, THEN THE Frontend SHALL show the error message, keep the request pending and allow the Creator to try again or decline.
4. IF the accept action fails with the code `creator_needs_credits`, THEN THE Frontend SHALL show the message of Requirement 10.10 and refresh the list.
5. WHEN the accept action succeeds, THE Frontend SHALL run the existing Illustrating_Step of spec 02c (at most 2 `scene_image` requests at a time, progress text, no automatic retry) on the returned Collab_Draft WHEN `scene_images_enabled` is true, and SHALL then open the Studio with the draft.
6. THE Frontend SHALL reuse the existing illustrate, render, upload and publish code in `generator.js` and `studio.js` and SHALL NOT copy it.
7. THE Studio SHALL render the 30-second video of the Collab_Draft with Canvas and `MediaRecorder` as it does for any draft, upload it with `upload_video`, and save it in `media_path`.
8. THE Studio SHALL offer "Publish v<N>" only for a Collab_Draft that has a saved video, and WHEN the Creator publishes, THE Frontend SHALL refresh the balance, My_Space and the catalog.
9. IF the Creator closes the Studio before publishing, THEN THE Collab_Draft SHALL stay in the Drafts tab as a "v2 draft" and the Collab_Request SHALL stay `accepted`.
10. THE Drafts tab SHALL open a "v2 draft" in the Studio through the existing `draft` action.

### Requirement 12: 24-Hour Timeout and Refund

**User Story:** As a Requester, I want unanswered requests to expire and return my credits, so that my credits are never stuck.

#### Acceptance Criteria

1. THE Collab_Service SHALL provide `collab_expire_overdue(PDO $pdo, ?int $userId = null, int $batchSize = 50, ?callable $mailTransport = null): int` that returns the number of requests it expired.
2. THE function SHALL read no session and no request state, so that the Spec 04 CRON script can call it with only a PDO connection.
3. WHEN the function runs, THE Collab_Service SHALL select pending Collab_Requests with `expires_at` at or before the current database time, limited to `$userId` as Creator or Requester WHEN given, oldest first, at most `$batchSize`.
4. FOR EACH selected request, THE Collab_Service SHALL run one transaction that locks the request, re-checks that it is still pending and overdue, sets Collab_Status `expired` and `responded_at`, calls `credit_release_frozen()` for the Requester with the key `collab_refund:<request id>`, records the events of criterion 5, and commits.
5. WHEN an expiry commits, THE Collab_Service SHALL have recorded `collab_expired` for the Creator and `collab_expired`, `credits_refunded` for the Requester, each linked to the Collab_Request.
6. IF the transaction of one request fails, THEN THE Collab_Service SHALL roll back that request, write an App_Log warning, and continue with the next request.
7. WHEN an expiry commits, THE Collab_Service SHALL send one email to the Requester through `mail_send()` after the commit, with the explainer title, the sentence that 10 credits were refunded, and the deadline that passed, using a new `email_collab_expired_message()` template.
8. IF the email cannot be sent, THEN THE Collab_Service SHALL write an App_Log warning and keep the expiry and the refund.
9. THE Backend SHALL call the function with the session user id before it answers `collabs.php` `list`, `request`, `accept`, `decline` and `activity`, `credits.php` `balance`, `me` and `ledger`, and `explainers.php` `my_space`, and SHALL ignore a failure of the function so that the original read still answers.
10. WHEN the function is called repeatedly on the same data, THE Collab_Service SHALL expire and refund each request once (idempotence property).
11. FOR ALL pending requests past `expires_at`, after the function ran, the Requester's wallet SHALL satisfy `balance` equals the ledger sum and `frozen_balance` has dropped by exactly Freeze_Amount per expired request (refund property).
12. THE function SHALL leave requests with Collab_Status `accepted` untouched, because their credits are already settled.
13. THE Frontend SHALL show an expired request in the Collab Requests tab and in the Activity_Panel as soon as the next read runs, so that the Requester is notified in the app.

### Requirement 13: Activity Panel

**User Story:** As a Member, I want one chronological history of my generations, collabs and credit holds, so that I can see everything that happened.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL provide `GET api/collabs.php?action=activity&limit=&offset=` that returns the session user's Activity_Events newest first, with `items`, `total`, `limit` and `offset`, using the existing `validate_limit_offset()` with a default of 20 and a maximum of 50.
2. IF no session user exists, THEN THE Collab_Endpoint SHALL respond with HTTP 401, and THE Collab_Endpoint SHALL return only events whose `user_id` equals the session user.
3. THE Collab_Endpoint SHALL return for each item `id`, `event_type`, `explainer_id` (only WHEN the explainer still exists and the session user may open it), `explainer_title`, `collab_request_id`, `counterpart_username`, `amount` and `created_at`, and SHALL NOT return any email address.
4. THE Frontend SHALL add an Activity tab to My_Space with a Neo-Brutalist list that shows for each item an icon or label, a sentence in plain words (for example "You froze 10 credits for a collab on 'Black holes'"), the amount WHEN present and the date and time.
5. THE Frontend SHALL show a sentence for every Activity_Event type listed in the Glossary, and SHALL fall back to a generic sentence for an unknown type.
6. THE Frontend SHALL paginate the Activity_Panel with the existing `Cards.renderPager`, set all text with `textContent`, and show an empty state WHEN the Member has no events.
7. WHEN a Member selects an event that links to an existing explainer, THE Frontend SHALL open it the way ledger links do (My Space focus or Player).
8. THE Activity_Panel SHALL show the events written by Requirements 3, 5, 7, 8, 9 and 12 in order of their `created_at` and `id`.
9. FOR ALL pages of the Activity_Panel, the union of the pages SHALL equal the full event list of the Member with no duplicate and no gap (pagination property).

### Requirement 14: Collaborated Tab and Co-Author Display

**User Story:** As a Member, I want my collaborations listed and credited, so that the work of both authors is visible.

#### Acceptance Criteria

1. THE `my_space` Collaborated tab SHALL list, for the session user, Published_Explainers that have a Published_Version whose `collaborator_user_id` is the session user, newest first, in the same item shape as the Created tab plus `collab_version` and `creator_username`.
2. THE `my_space` Collaborated tab SHALL use the existing pagination and `focus` parameters.
3. WHEN the Creator publishes a Collab_Draft, THE Collab_Service SHALL make that explainer appear in the Requester's Collaborated tab and keep it in the Creator's Created tab.
4. WHERE a shown Published_Version has a `collaborator`, THE Player SHALL show the line "By <creator username> with <collaborator username>" under the title, and WHERE it has none, THE Player SHALL show "By <creator username>".
5. THE Version_Switcher SHALL show one button per Published_Version, preselect the latest version, and switch the video, summary, body, transcript and co-author line WHEN a button is selected.
6. WHEN the Player shows v1 of an explainer that has a v2, THE Player SHALL still play the v1 video file, so that the original stays viewable.
7. THE catalog and search cards SHALL keep showing the latest Published_Version and SHALL NOT show Draft_Versions.
8. THE explainer list items SHALL include `co_authors` as a list of usernames (Creator first), so that cards can show a "v2" badge WHEN `latest_version` is greater than 1.

### Requirement 15: Security and Abuse Guardrails

**User Story:** As the project owner, I want collab actions limited to the right Members and free of leaks, so that credits and personal data stay safe.

#### Acceptance Criteria

1. THE Collab_Endpoint SHALL derive the user id from the session in every action and SHALL ignore any `user_id`, `creator_user_id` or `requester_user_id` supplied by the client.
2. THE Collab_Endpoint SHALL accept only the verbs and actions it defines and SHALL answer anything else with HTTP 405.
3. THE Collab_Endpoint SHALL answer every failure with the Envelope and a status code from the set 400, 401, 403, 404, 405, 409, 413, 415, 429, 502 and 503, and SHALL NOT reveal SQL, file paths or stack traces.
4. THE Backend SHALL use PDO prepared statements for every query of this spec.
5. THE Backend SHALL treat the Proposal_Text as untrusted data in the Gemini prompt (Requirement 8.7), in the email (escaped) and in the browser (`textContent`).
6. THE Backend SHALL call a paid Gemini text or TTS model only in the accept action, only for a logged-in Creator who owns the pending request, only after the balance pre-check, never in a loop and never in a retry the Backend starts on its own.
7. THE Backend SHALL write collab diagnostics only to the App_Log and the PHP error log, and SHALL NOT log passwords, API keys, email addresses, or more than 80 characters of the Proposal_Text.
8. THE Collab_Endpoint SHALL answer a request on someone else's Collab_Request with the same 404 message as for a missing request, so that ids cannot be probed.
9. THE Backend SHALL never delete, update or insert a ledger row except through the Credit_Service.

### Requirement 16: Files, Cache Busting and Documentation

**User Story:** As a developer, I want the change to follow the project structure, so that later specs build cleanly.

#### Acceptance Criteria

1. THE Backend SHALL place the new endpoint in `api/collabs.php`, the collab logic and `collab_expire_overdue()` in `api/lib/collab_service.php`, the Activity_Event writing and reading in `api/lib/activity_service.php`, the v2 prompt and response schema in `api/lib/gemini_explainer_prompt.php` and `api/lib/gemini_explainer_schema.php` with a `gemini_generate_collab_version()` function in `api/lib/gemini_client.php`, and the new email templates in `api/lib/email_templates.php`.
2. THE endpoint file SHALL stay thin: parse and validate input, call `api/lib/` helpers and return the Envelope, with its logic callable from tests the way `explainers_handle()` is.
3. THE Frontend SHALL place the request form and the Collab_Panel in `public/js/collab.js`, the Activity_Panel in `public/js/activity.js`, and the shared tab wiring in `public/js/myspace.js`.
4. WHEN a stylesheet or script under `public/` changes, THE change SHALL bump its `?v=` value by 0.1 in `public/index.html` and `public/catalog.html`, and each new script SHALL be added to both pages with `?v=1.0`, loaded after `myspace.js`.
5. THE Frontend styles SHALL follow the existing Neo-Brutalist theme (thick ink borders, hard shadows, paper background, amber accents) and SHALL work on small screens down to 360 pixels wide.
6. THE Frontend SHALL give the new tabs `role="tab"` and `role="tabpanel"` semantics and keyboard navigation like the existing tabs, and SHALL announce loading and error text in `role="status"` or `role="alert"` regions.
7. THE `README.md` and `sql/README.md` SHALL describe the new migration, the `APP_BASE_URL` key and the collab flow, and `.kiro/steering/tech.md` and `product.md` SHALL be updated only WHERE they conflict with the frozen-balance design of Requirement 2.

### Requirement 17: Automated Tests

**User Story:** As a developer, I want tests for credit math and collab rules, so that money logic stays correct.

#### Acceptance Criteria

1. THE `tests/` folder SHALL contain tests for `credit_freeze()`, `credit_release_frozen()` and `credit_settle_frozen()` that cover Requirement 2.2 to 2.7, including the invariants of 2.9 and 2.10 as property-based tests over random operation sequences.
2. THE `tests/` folder SHALL contain tests for the request, decline, accept and expiry flows that cover the status codes, the ledger rows, the wallet changes and the Activity_Events of Requirements 5, 7, 8 and 12.
3. THE `tests/` folder SHALL contain a concurrency test in the style of `CreditConcurrencyTest` for simultaneous request, accept and decline calls (Requirements 5.14, 8.19 and 7.9).
4. THE `tests/` folder SHALL contain a test that `collab_expire_overdue()` is idempotent and refunds each request once (Requirement 12.10 and 12.11).
5. THE tests SHALL replace the Gemini text, TTS and mail transports with test doubles and SHALL make no network call.
6. THE tests SHALL check that the explainer list, detail and search never expose a Draft_Version (Requirement 9.1 and 9.2).
7. THE tests SHALL check the email template escapes dynamic values and that a mail failure does not fail the request (Requirement 6.7 and 6.8).
8. THE tests SHALL check the pagination property of Requirement 13.9.
