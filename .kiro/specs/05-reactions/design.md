# Design Document: Reactions (Love and Applaud)

## Overview
Any logged-in Member can drop a **Love** and/or an **Applaud** reaction on any published explainer and remove it later. Everyone, guests included, sees the counts. Reactions are free, have no credit effect, and do not feed the leaderboard or the daily CRON, so there is nothing to farm.

## Architecture
```mermaid
flowchart LR
  subgraph Browser
    CARD[cards.js counts] --- RX[reactions.js]
    MOD[modal.js / player.js] --> RX
    RX -->|POST react| API
    RX -->|login needed| AUTH[auth.js drawer]
  end
  subgraph PHP[Hostinger PHP]
    API[api/explainers.php] --> RS[reaction_service.php]
    API --> RL[rate_limit_take]
    RS --> DB[(xit_reactions)]
    READS[list / detail / search / my_space] --> RS
  end
```

The endpoint stays thin: it validates input, checks the session and rate limit, and calls `reaction_service.php`. All SQL lives in the service. The frontend talks only to `api/explainers.php`.
## Decisions
| Decision | Choice | Alternatives | Reason |
| --- | --- | --- | --- |
| Target | The explainer (`xit_explainers.id`), not a version. | Per version. | A `v1` to `v2` upgrade keeps its audience. Reactions describe the explainer as a whole. |
| Reaction kinds | `love` and `applaud`, stored as a `VARCHAR(20)` validated in PHP against an allow-list. | MySQL ENUM. | Matches the existing schema style (`lens`, `status` are VARCHAR) and adds new kinds without `ALTER`. |
| Combination | A Member can hold both kinds on one explainer. Each is independent. | One reaction per Member per explainer. | "Love" and "Applaud" mean different things (liked vs. well made). Primary key `(explainer_id, user_id, reaction)` enforces one of each. |
| Write API | Idempotent "set state": `active: true` inserts, `active: false` deletes. | A toggle endpoint. | A double click or retried request cannot flip the state the wrong way. The UI sends the state it wants. |
| Own explainers | Allowed. | Blocked. | The brief says "any explainer". No credits are involved, so self-reacting gives no advantage. |
| Eligible explainers | Only `status = 'published'`. Drafts return 404. | Any row. | Drafts are private. |
| Counts | Computed with `COUNT` grouped by `(explainer_id, reaction)` and joined into list/detail reads. | Denormalized counter columns on `xit_explainers`. | The primary key already covers the lookup, and counters could drift from the rows. Revisit only if profiling shows a cost. |
| Activity and credits | Not written to `xit_activity_log` or `xit_credit_ledger`. | Log each reaction. | The product spec defines the activity events. Reactions are not among them, and a log row per toggle would add noise. |
| Guests | Counts are visible. Clicking a button opens the login drawer. | Hide the buttons. | Keeps guest browsing intact and gives a clear path to sign in. |

## Data Models
Additive migration `sql/migrations/005_reactions.sql`, mirrored in `sql/schema.sql`:

```sql
CREATE TABLE IF NOT EXISTS `xit_reactions` (
  `explainer_id` INT UNSIGNED NOT NULL,
  `user_id`      INT UNSIGNED NOT NULL,
  `reaction`     VARCHAR(20)  NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`explainer_id`, `user_id`, `reaction`),
  KEY `idx_reactions_user` (`user_id`),
  CONSTRAINT `fk_xit_reactions_explainer` FOREIGN KEY (`explainer_id`) REFERENCES `xit_explainers` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_xit_reactions_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

`ON DELETE CASCADE` on the explainer lets `generator_delete_draft()` keep working with no extra code. The seed adds no reactions.

## Components and Interfaces

### Backend
- **`api/lib/reaction_service.php`** (new, covered by `tests/reaction_service_test.php`):
  - `reaction_kinds(): array` returns `['love', 'applaud']`.
  - `reaction_set(PDO $pdo, int $userId, int $explainerId, string $kind, bool $active): array`. Validates the kind, checks the explainer is published, then runs `INSERT IGNORE` or `DELETE` (both are naturally idempotent) and returns the fresh summary.
  - `reaction_summary(PDO $pdo, int $explainerId, ?int $userId): array` returns `{ counts: {love, applaud}, mine: {love, applaud} }`. `mine` is all false for guests.
  - `reaction_summaries_for(PDO $pdo, array $explainerIds, ?int $userId): array` is the batch form used by list reads, so a page of 9 cards costs two queries and no N+1.
- **`api/explainers.php`**: add `react` to the POST action allow-list (next to `generate`, `publish`, `scene_image`). New action `?action=react` (POST). Input `{ explainer_id, reaction, active }`. It requires a session, takes the user id from the session only, and returns the standard envelope with the summary. Errors: 401 not logged in, 422 unknown reaction or bad id, 404 not published or not found, 429 rate limited.
- **Existing reads** (`list`, `detail`, search results, My Space lists) gain a `reactions` field from `reaction_summaries_for()`. Guests get `mine` all false. No emails or user ids of reactors are ever returned, only counts.
- **Rate limit**: `rate_limit_take($pdo, 'react:u:' . $userId, REACTION_RATE_LIMIT, 60)` from `auth_service.php`, the helper the collab and generation limits already use (`xit_ai_search_rate_limit`). `REACTION_RATE_LIMIT` defaults to 60 and is read from server config. Exceeding it returns 429 before any write.
- Writes are single statements, so no explicit transaction is needed. The composite primary key blocks duplicates under concurrent requests.

### Frontend
- **`public/js/reactions.js`** (new): renders two buttons, `Love` and `Applaud`, each with a count, and wires them to `react`.
  - Shown in the video modal under the player, and as read-only counts on cards (no click target, so card clicks keep opening the modal).
  - Uses `aria-pressed` for the active state, a visible focus ring, and a Neo-Brutalist style that matches the existing buttons.
  - Optimistic update: flip the state and adjust the count at once, send the request, then replace local state with the server summary. On failure, roll back and show the existing toast.
  - Disables the button while its own request is in flight, to avoid out-of-order responses.
  - Guest click: open the login drawer through `auth.js`, then re-apply the click after sign-in is not required. The user taps again.
- Add `reactions.css` rules to the existing stylesheet only if the current one has no suitable button style.
- Cache busting: bump `?v=` for each changed script and stylesheet in `public/index.html` in the same change.

## Security and integrity
- User id comes from the session. The kind is checked against the allow-list. All SQL uses prepared statements.
- Reactor identity is never exposed.
- Reaction rows cascade away with their explainer or user, so no orphans remain.

## Error Handling
| Case | Behavior |
| --- | --- |
| Double click or retry | Same final state, no error. |
| Remove a reaction that is not set | Succeeds, count unchanged. |
| Explainer unpublished or deleted while the modal is open | 404, UI shows "no longer available" and refreshes the catalog. |
| Session expired | 401, login drawer opens. |
| Both kinds set, one removed | The other stays. |

## Testing Strategy
- `tests/reaction_service_test.php`: allow-list rejects unknown kinds, add is idempotent, remove is idempotent, one Member holds both kinds, counts match rows, `mine` is per Member, drafts are rejected, guests get empty `mine`, deleting an explainer cascades.
- Manual check with two accounts in two browser profiles: each sees the other's count change after refresh, and neither sees who reacted.

## Out of scope
Reaction kinds beyond these two, notifications to creators, a "most loved" sort or leaderboard, and credit rewards for reactions. Each can be added later without changing this table.

## Correctness Properties

### Property 1: Idempotent writes
For any Member, explainer, kind and `active` value, applying `reaction_set()` twice leaves the same rows as applying it once.

**Validates: Requirements 2.3, 2.4**

### Property 2: Count equals rows
For every explainer and kind, `counts[kind]` equals the number of `xit_reactions` rows with that explainer and kind.

**Validates: Requirements 5.6**

### Property 3: Kinds are independent
Setting or clearing one kind never changes the other kind for the same Member and explainer, and a Member can hold both.

**Validates: Requirements 2.5**

### Property 4: Writes are isolated per Member
A Member's write changes only that Member's rows, so another Member's `mine` flags are unaffected.

**Validates: Requirements 5.3**

### Property 5: No credit or activity side effects
A reaction write leaves `xit_wallets`, `xit_credit_ledger` and `xit_activity_log` unchanged.

**Validates: Requirements 2.7, 9.1, 9.2**

### Property 6: Published only
A write against a draft or missing explainer, or with an unknown kind, changes no rows.

**Validates: Requirements 3.3, 3.4**
## Requirements traceability
| Design area | Requirements |
| --- | --- |
| Data model, migration, cascade | 1, 6 |
| `reaction_set`, idempotent add/remove, both kinds | 2, 3 |
| `react` action, auth, rate limit | 3, 4 |
| `reaction_summary`, batch summaries, read changes | 5 |
| `reactions.js`, modal buttons, error handling | 7 |
| Card counts | 8 |
| Out of scope | 9 |
| Tests, docs, cache busting | 10 |