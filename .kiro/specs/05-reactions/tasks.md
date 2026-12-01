# Implementation Plan: Reactions (Spec 05)

## Overview

The plan builds the feature from the database up. It starts with the additive migration, then the Reaction_Service, then the `react` action, then the changes to existing read paths, then the frontend, and finally tests and docs. Implementation language is PHP 8.x (PDO, PHPUnit) and plain JavaScript, as in the design. Each step ends wired into the previous ones.

## Tasks

- [x] 1. Database migration
  - [x] 1.1 Write `sql/migrations/005_reactions.sql`
    - Create `xit_reactions` with `CREATE TABLE IF NOT EXISTS`, the primary key `(explainer_id, user_id, reaction)`, an index on `user_id`, and both foreign keys with `ON DELETE CASCADE`
    - Contain only DDL and leave existing data unchanged
    - _Requirements: 1.1, 1.2, 1.3, 1.4, 1.5, 6.1, 6.2_

  - [x] 1.2 Mirror the table in `sql/schema.sql` and keep `sql/seed.sql` valid
    - Add the same table so a fresh install needs no migration
    - Confirm `sql/seed.sql` stays idempotent with no change
    - _Requirements: 1.6, 1.7_

- [x] 2. Reaction service
  - [x] 2.1 Create `api/lib/reaction_service.php` with kinds and validation
    - Add `reaction_kinds()` returning `['love', 'applaud']`, a `reaction_valid_kind()` check, and the `REACTION_RATE_LIMIT` default (60) read from server config in `api/lib/config.php`
    - Load the file where the other services are loaded (and in `tests/bootstrap.php`)
    - _Requirements: 3.3, 4.5, 9.4_

  - [x] 2.2 Implement `reaction_set()`
    - Check the explainer exists and is published, then run `INSERT IGNORE` for `active` true or `DELETE` for `active` false, both with prepared statements
    - Return the fresh summary; write nothing to wallets, ledger or activity tables
    - Throw a typed error for unknown kind (422) and for a missing or unpublished explainer (404)
    - _Requirements: 2.1, 2.2, 2.3, 2.4, 2.5, 2.6, 2.7, 3.3, 3.4, 3.5_

  - [x] 2.3 Implement `reaction_summary()` and `reaction_summaries_for()`
    - Return `counts` and `mine` for one explainer, and a map keyed by explainer id for a list, using one grouped count query and one `mine` query for the whole page
    - Give guests (null user id) all-false `mine`, and return zero counts for explainers with no rows
    - Return only counts and flags, never reactor identities
    - _Requirements: 5.2, 5.3, 5.4, 5.5, 5.6, 5.7_

  - [ ]* 2.4 Write PHPUnit tests in `tests/ReactionServiceTest.php`
    - Cover the kind allow-list, idempotent add, idempotent remove, holding both kinds and removing one, count accuracy, per-Member `mine`, guest summary, rejection of drafts and missing explainers, no wallet or ledger change, and cascade delete of an explainer and of a user
    - Use the existing `tests/support/db_guard.php` approach for database tests
    - _Requirements: 2.3, 2.4, 2.5, 2.7, 3.3, 3.4, 5.2, 5.3, 5.6, 6.1, 6.2, 10.1_

- [x] 3. The `react` action
  - [x] 3.1 Add the `react` action to `api/explainers.php`
    - Add `react` to the POST action list, require a verified session, read `explainer_id`, `reaction` and `active` from the JSON body, validate types, and ignore any user id in the body
    - Call `rate_limit_take()` with key `react:u:<user id>` before writing, and answer 429 when exceeded
    - Map errors: 405 wrong method, 401 no session, 422 bad input, 404 not published, 429 rate limit, and return the summary in the standard envelope
    - _Requirements: 2.8, 3.1, 3.2, 3.3, 3.4, 3.6, 4.1, 4.2, 4.3, 4.4_

  - [ ]* 3.2 Write tests for the action's rate limit and error mapping
    - Cover the limit boundary (60 allowed, 61st refused with nothing written), and the 401, 404 and 422 paths
    - _Requirements: 4.3, 4.4, 10.2_

- [x] 4. Reaction fields on existing reads
  - [x] 4.1 Add `reactions` to list, detail, search and My Space responses
    - Collect the explainer ids of each result page, call `reaction_summaries_for()` once, and attach the summary to each item
    - Pass the session user id when logged in and null for guests
    - Keep every existing field and filter unchanged
    - _Requirements: 5.1, 5.2, 5.3, 5.4, 5.5_

  - [ ]* 4.2 Write tests for read responses
    - Check that list, detail, search and My Space items carry `reactions`, that counts match rows, and that no other user's id or email appears
    - _Requirements: 5.1, 5.5, 5.6, 10.1_

- [x] 5. Checkpoint
  - Run the PHP test suite and make sure all tests pass, and ask the user if questions arise.

- [x] 6. Frontend
  - [x] 6.1 Create `public/js/reactions.js`
    - Render Love and Applaud buttons with counts, `aria-pressed` and a disabled state while a request is in flight
    - Send `react` through `api.js` with the desired state, update optimistically, replace with the server summary, and roll back with the existing toast on failure
    - Handle 401 (open login drawer), 404 (message and catalog refresh) and 429 (slow-down message); for guests open the login drawer and send nothing
    - _Requirements: 7.2, 7.3, 7.4, 7.5, 7.6, 7.7, 7.8, 7.9, 7.10_

  - [x] 6.2 Show the buttons in the video modal
    - Mount the reaction buttons under the player in `public/js/modal.js` or `player.js`, using the `reactions` field from the detail response
    - Keep the current modal behavior for keyboard focus and closing
    - _Requirements: 7.1, 7.10_

  - [x] 6.3 Show read-only counts on cards
    - Add the Love and Applaud counts (zero included) to `public/js/cards.js` for catalog, search and My Space cards, without making them click targets
    - Update the matching card's counts when a Member reacts in the modal
    - _Requirements: 8.1, 8.2, 8.3, 8.4_

  - [x] 6.4 Add styles and bump cache versions
    - Add the reaction button, active state, focus ring and card count styles to `public/css/styles.css` in the existing Neo-Brutalist style
    - Add the `reactions.js` script tag and bump `?v=` by 0.1 for each changed script and for `styles.css` in `public/index.html`
    - _Requirements: 7.10, 7.11, 10.4_

  - [x] 6.5 Use emojis instead of the words Love and Applaud
    - Show ❤️ for Love and 👏 for Applaud, followed by the count, on the modal buttons in `public/js/reactions.js` and on the card counts in `public/js/cards.js`
    - Keep the words as `aria-label` and tooltip (`title`) text so screen readers and hover text still say Love and Applaud; keep `aria-pressed` behavior
    - Adjust `public/css/styles.css` for emoji sizing, then bump `?v=` by 0.1 in `public/index.html` for each changed file
    - _Requirements: 7.10, 7.11, 8.1_

  - [x] 6.6 Move the lens tag to a tilted top-left corner badge on catalog cards
    - In `public/js/cards.js` and `public/css/styles.css`, move the lens label (Simple, Analogy, Deep Dive) out of the card body and onto the top-left corner of the card image as a slightly rotated badge, in the Neo-Brutalist style, so the body has more room for the tags and the reaction counts
    - Keep the label text and lens colors, make sure it stays readable over any scene image, and keep the card click target and keyboard behavior unchanged
    - Bump `?v=` by 0.1 in `public/index.html` for each changed file
    - _Requirements: 8.1_

  - [x] 6.7 Simplify the lens tag and make reactions grayscale until used
    - In `public/js/cards.js` and `public/css/styles.css`, place the lens tag inside the top-left corner of the card image with some padding, untilted, replacing the overhanging rotated badge
    - Card counts (`.xit-reaction-count`) and the modal reaction buttons (`.reaction-btn`) drop their pill backgrounds and borders on cards; the emoji and count render in grayscale (CSS `filter: grayscale(1)` plus muted text) while the count is 0, and in full color once the count is above 0 (including after a live update from `xit:reactions-changed` and after an optimistic click)
    - In the modal the buttons keep a visible focus ring, `aria-pressed` state (for example a bold count or underline) and the disabled state, but no colored background; apply the same grayscale-at-zero and color-above-zero rule using a class or data attribute set from the count in `public/js/reactions.js`
    - Bump `?v=` by 0.1 in `public/index.html` for each changed file
    - _Requirements: 7.10, 7.11, 8.1, 8.3_

- [x] 7. Documentation
  - [x] 7.1 Update `sql/README.md`
    - List migration 005 and the `xit_reactions` table
    - _Requirements: 10.3_

- [x] 8. Final checkpoint
  - Run the full PHP test suite, then check by hand with two accounts in two browser profiles that reacting, removing and counts work, and that guests are sent to login. Ask the user if questions arise.

## Notes

- Tasks marked with `*` are optional and can be skipped for a faster MVP.
- Each task lists the requirements it covers.
- Reactions never touch credits, so no credit tests change.

## Task Dependency Graph

```json
{
  "waves": [
    { "id": 0, "tasks": ["1.1"] },
    { "id": 1, "tasks": ["1.2", "2.1"] },
    { "id": 2, "tasks": ["2.2", "2.3"] },
    { "id": 3, "tasks": ["2.4", "3.1", "4.1"] },
    { "id": 4, "tasks": ["3.2", "4.2"] },
    { "id": 5, "tasks": ["5"] },
    { "id": 6, "tasks": ["6.1"] },
    { "id": 7, "tasks": ["6.2", "6.3"] },
    { "id": 8, "tasks": ["6.4", "7.1"] },
    { "id": 9, "tasks": ["8"] }
  ]
}
```
