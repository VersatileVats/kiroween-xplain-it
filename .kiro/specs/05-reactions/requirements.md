# Requirements Document

## Introduction

Spec 05 adds Love and Applaud reactions to xplain it!. A logged-in Member can drop a Love and/or an Applaud on any published explainer and remove it later. Everyone, guests included, can see the counts. Reactions are free, change no credits, and do not feed the leaderboard or the daily CRON.

The spec builds on `01-catalog-and-search`, `02-landing-and-generator`, `02b-video-search-and-studio`, `02c-illustrated-scene-video`, `03-collab-and-activity` and `user-onboarding-and-login`. Search, generation, collab, credit and email behavior stay as they are.

## Glossary

- **Reaction**: one row in `xit_reactions` that says a Member gave one Reaction_Kind to one explainer.
- **Reaction_Kind**: `love` or `applaud`. The allow-list lives in `api/lib/reaction_service.php`.
- **Reaction_Summary**: for one explainer, `counts` (a number per kind) and `mine` (a boolean per kind for the session Member, all false for guests).
- **Published_Explainer**: an `xit_explainers` row whose `status` is `published`.
- **Reaction_Service**: `api/lib/reaction_service.php`.
- **Member**: a logged-in user with a verified email.

## Design decisions fixed by project rules

| Decision | Choice | Source |
| --- | --- | --- |
| Endpoint placement | New action `react` in `api/explainers.php`. No new endpoint file. | `structure.md` |
| Logic placement | `api/lib/reaction_service.php`, with tests in `tests/`. | `structure.md` |
| Migration | `sql/migrations/005_reactions.sql`, additive and repeatable, mirrored in `sql/schema.sql`. | `tech.md`, `structure.md` |
| User identity | The Member id comes from the session, never from request input. | `tech.md` |
| Guests | Read-only. Guests see counts and cannot write. | `tech.md`, `product.md` |
| Response shape | The standard `{ "ok": ... }` envelope. | `tech.md` |
| Cache busting | Every changed script or stylesheet gets its `?v=` bumped by 0.1. | `structure.md` |

## Requirements

### Requirement 1: Reaction storage

**User Story:** As a maintainer, I want reactions stored in an additive, constrained table, so that duplicates and orphans cannot occur.

#### Acceptance Criteria

1. THE migration `sql/migrations/005_reactions.sql` SHALL create `xit_reactions` with `explainer_id`, `user_id`, `reaction` and `created_at`, if the table does not already exist.
2. THE `xit_reactions` table SHALL use the composite primary key `(explainer_id, user_id, reaction)`, so a Member holds at most one Reaction of each kind per explainer.
3. THE `xit_reactions` table SHALL have foreign keys to `xit_explainers` and `xit_users` with `ON DELETE CASCADE`.
4. THE `xit_reactions` table SHALL have an index on `user_id`.
5. THE migration SHALL contain only DDL, SHALL be safe to run more than once, and SHALL leave existing data unchanged.
6. THE `sql/schema.sql` file SHALL contain the same table, so a fresh install needs no migration.
7. THE `sql/seed.sql` file SHALL add no Reactions and SHALL stay idempotent.

### Requirement 2: Add and remove a Reaction

**User Story:** As a Member, I want to drop a Love or Applaud on an explainer and remove it later, so that I can show appreciation and change my mind.

#### Acceptance Criteria

1. WHEN a Member sends `react` with `active` true, THE Reaction_Service SHALL store the Reaction for the session Member and the given Reaction_Kind.
2. WHEN a Member sends `react` with `active` false, THE Reaction_Service SHALL delete that Member's Reaction of that kind on that explainer.
3. IF the Reaction already exists, THEN WHEN `active` is true, THE Reaction_Service SHALL succeed and change nothing.
4. IF the Reaction does not exist, THEN WHEN `active` is false, THE Reaction_Service SHALL succeed and change nothing.
5. THE Reaction_Service SHALL treat Love and Applaud as independent, so a Member can hold both on one explainer, and removing one SHALL leave the other.
6. THE Reaction_Service SHALL allow a Member to react to an explainer the Member created.
7. THE Reaction_Service SHALL make no change to `xit_wallets`, `xit_credit_ledger` or `xit_activity_log`.
8. WHEN the request succeeds, THE endpoint SHALL return the fresh Reaction_Summary for that explainer in `{ "ok": true, "data": ... }`.

### Requirement 3: Input validation and eligibility

**User Story:** As a maintainer, I want bad input rejected before it reaches the database, so that the endpoint is safe at the trust boundary.

#### Acceptance Criteria

1. THE `react` action SHALL accept only POST requests with a JSON body and SHALL answer other methods with HTTP 405.
2. THE `react` action SHALL require `explainer_id` as a positive integer, `reaction` as a string and `active` as a boolean, and SHALL answer anything else with HTTP 422.
3. IF `reaction` is not in the Reaction_Kind allow-list, THEN THE `react` action SHALL answer HTTP 422 and SHALL write nothing.
4. IF the explainer does not exist or is not a Published_Explainer, THEN THE `react` action SHALL answer HTTP 404 and SHALL write nothing.
5. THE Reaction_Service SHALL use PDO prepared statements for every query.
6. THE `react` action SHALL ignore any user id in the request body and SHALL use only the session user id.

### Requirement 4: Authentication and rate limit

**User Story:** As a maintainer, I want reaction writes limited to signed-in Members at a sane rate, so that the endpoint cannot be flooded.

#### Acceptance Criteria

1. IF the request has no logged-in session, THEN THE `react` action SHALL answer HTTP 401 and SHALL write nothing.
2. IF the session Member's email is not verified, THEN THE `react` action SHALL answer HTTP 401.
3. THE `react` action SHALL allow at most 60 Reaction writes per Member per minute.
4. IF a Member exceeds the limit, THEN THE `react` action SHALL answer HTTP 429 and SHALL write nothing.
5. THE rate limit SHALL be configurable on the server and SHALL default to 60 per minute.

### Requirement 5: Reaction counts on reads

**User Story:** As a viewer, I want to see how many people loved or applauded an explainer, so that I can find well-liked content.

#### Acceptance Criteria

1. THE explainer list, detail, search results and My Space lists SHALL include a `reactions` field with the Reaction_Summary of each explainer.
2. WHERE the request is from a guest, THE `reactions.mine` values SHALL all be false.
3. WHERE the request is from a Member, THE `reactions.mine` values SHALL reflect only that Member's own Reactions.
4. THE Reaction_Service SHALL fetch the summaries for a page of explainers in a fixed number of queries that does not grow with the page size.
5. THE read responses SHALL contain only counts and the Member's own flags, and SHALL never contain another user's id, username or email.
6. THE `counts` values SHALL always equal the number of matching rows in `xit_reactions`.
7. THE Reaction_Summary SHALL count Reactions per explainer, not per version, so a Reaction stays after an upgrade from `v1` to `v2`.

### Requirement 6: Cascade and cleanup

**User Story:** As a maintainer, I want reactions to disappear with their parent rows, so that no orphans remain.

#### Acceptance Criteria

1. WHEN an explainer row is deleted, THE database SHALL delete its Reactions.
2. WHEN a user row is deleted, THE database SHALL delete that user's Reactions.
3. THE existing draft-deletion code SHALL keep working with no change.

### Requirement 7: Reaction buttons in the video modal

**User Story:** As a viewer, I want Love and Applaud buttons in the video modal, so that I can react while watching.

#### Acceptance Criteria

1. THE video modal SHALL show a Love button and an Applaud button under the player, each with its count.
2. WHEN a Member clicks an inactive button, THE frontend SHALL send `react` with `active` true.
3. WHEN a Member clicks an active button, THE frontend SHALL send `react` with `active` false.
4. THE frontend SHALL update the button state and count at once, then replace them with the server's Reaction_Summary, and SHALL roll back and show the existing error toast if the request fails.
5. WHILE a request for a button is in flight, THE frontend SHALL disable that button.
6. WHERE the viewer is a guest, THE frontend SHALL show the counts and WHEN a button is clicked SHALL open the login drawer and send no request.
7. WHEN the server answers HTTP 404, THE frontend SHALL tell the viewer the explainer is no longer available and SHALL refresh the catalog.
8. WHEN the server answers HTTP 401, THE frontend SHALL open the login drawer.
9. WHEN the server answers HTTP 429, THE frontend SHALL tell the viewer to slow down.
10. THE buttons SHALL expose their state with `aria-pressed`, SHALL be reachable by keyboard, and SHALL show a visible focus ring.
11. THE buttons SHALL match the existing Neo-Brutalist button style.

### Requirement 8: Counts on cards

**User Story:** As a viewer, I want to see reaction counts on catalog cards, so that I can spot popular explainers.

#### Acceptance Criteria

1. EACH catalog, search and My Space card SHALL show the Love and Applaud counts as read-only text.
2. THE card counts SHALL NOT be click targets, so a card click keeps opening the modal.
3. WHEN a count is zero, THE card SHALL still show it, so the layout does not shift.
4. WHEN a Member reacts in the modal, THE matching card SHALL show the new counts without a full reload.

### Requirement 9: Scope limits

**User Story:** As a product owner, I want reactions kept simple, so that they stay a light appreciation signal.

#### Acceptance Criteria

1. THE feature SHALL NOT award, charge or freeze credits.
2. THE feature SHALL NOT write to the Activity_Panel log, the leaderboard scoring or the daily CRON.
3. THE feature SHALL NOT notify the explainer's creator.
4. THE feature SHALL NOT support Reaction_Kinds beyond `love` and `applaud`, though adding one later SHALL need only a change to the allow-list and the frontend.

### Requirement 10: Tests and documentation

**User Story:** As a maintainer, I want the behavior covered by automated tests and documented, so that later changes stay safe.

#### Acceptance Criteria

1. THE `tests/` folder SHALL contain tests for the Reaction_Service that cover the kind allow-list, idempotent add, idempotent remove, holding both kinds, count accuracy, per-Member `mine`, draft rejection, guest summaries and cascade delete.
2. THE tests SHALL cover the rate limit.
3. THE `sql/README.md` SHALL list migration 005 and the new table.
4. THE changed scripts and stylesheet SHALL have their `?v=` values bumped in `public/index.html` in the same change.