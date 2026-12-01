# SQL: schema and seed data

MySQL 8.0 files for xplain it!. Plain SQL that can be imported through phpMyAdmin on Hostinger shared hosting. There are exactly two files.

## Files

| File | Purpose |
| --- | --- |
| `schema.sql` | Final schema for a fresh install: `xit_users`, `xit_auth_attempts`, `xit_wallets`, `xit_credit_ledger`, `xit_explainers`, `xit_explainer_versions`, `xit_explainer_tags`, `xit_ai_search_rate_limit`, `xit_reactions`, `xit_ghost_sessions`. |
| `seed.sql` | Catalog data only: published explainers with one version and tags each. No users, wallets or ledger rows. Seeded explainers have no owner (`creator_user_id` is NULL). |

## Import order

**Fresh install** (empty database):

1. `schema.sql` (already includes the video and search columns)
2. `seed.sql`

**Existing database** (installed before the video/search/studio spec):

1. `migrations/001_video_search_and_studio.sql` (additive: adds `embedding`, `video_script`, `scenes_json`, `media_path` and related columns/tables)
2. `migrations/002_email_verification.sql` (additive: adds `xit_users.email_verified_at` and `auth_version` and the `xit_email_codes` table; accounts that already exist are marked verified once)
3. `migrations/003_collab_and_activity.sql` (additive: adds `xit_wallets.frozen_balance`, `xit_explainer_versions.status`, `collab_request_id`, `collaborator_user_id`, and the `xit_collab_requests` and `xit_activity_log` tables)
4. `migrations/004_thumbnail_scene_index.sql` (additive: adds the nullable `xit_explainer_versions.thumbnail_scene_index`; NULL keeps the automatic thumbnail)
5. `migrations/005_reactions.sql` (additive: adds the `xit_reactions` table for Love and Applaud reactions, one row per explainer, member and kind)
6. `migrations/006_ghost_sessions.sql` (additive: adds the `xit_ghost_sessions` table, one row per Ghost Busters run, with `credits_awarded` limited to 0 or 10)
7. `migrations/007_puzzle_rounds.sql` (additive: adds the `xit_puzzle_rounds` table, one row per Puzzled Pixels round, with `credits_awarded` limited to 0 to 3)
8. `seed.sql`

**Frozen credits.** `xit_wallets.frozen_balance` holds credits reserved for pending collab requests. They are held outside `balance`, so `balance` still equals the sum of the user's ledger rows, and `balance + frozen_balance` is the user's total. Freeze, refund and settlement all go through `xit_credit_ledger` inside transactions.

**Collab flow.** Request freezes 10 credits (one pending request per explainer and requester). Decline or the 24-hour expiry refunds them. Accept spends the requester's 10 frozen credits and charges the creator the other 10 (the 20-credit `v2` cost split 50:50); `v2` publishes after the creator approves and `v1` stays viewable. Every step writes a row to `xit_activity_log`, which feeds the activity panel. `collab_expire_overdue()` expires overdue requests; the daily CRON (Spec 04) can call it.

Each migration skips changes that are already present, so importing one that was already applied is safe.

Do not run the migration on a fresh install; `schema.sql` already contains its changes. `deploy/bundle-manifest.json` lists the migrations under `manual_import_sql`; import these files by hand in phpMyAdmin, they are not uploaded to the web root.

**Warning: demo account.** `seed.sql` creates a demo member (`Vats`) whose database row stores only a `password_hash()` hash. On any public production deployment, change this password or remove the Vats user (and its wallet and ledger rows) after importing.

Both files are safe to re-import. Re-running leaves one copy of each table and row. Create accounts through sign-up in the app (email, username, password; `xit_users.email` is stored lowercase and is unique); each new account gets a wallet and a 100-credit `welcome_grant` ledger entry when it confirms the 6-digit code emailed at sign-up.

## Changing the schema

- `schema.sql` is the single source of truth. Edit it directly and keep it re-runnable (`CREATE TABLE IF NOT EXISTS`). Existing databases need a manual `ALTER` or a fresh install, because `IF NOT EXISTS` does not modify existing tables. An older install without `xit_users.email` (and with `xit_auth_attempts.username` instead of `identifier`) must be reinstalled or altered by hand.
- No ad-hoc SQL in endpoints. Endpoints call helpers in `api/lib/`, and all DDL lives in this directory.
- Extensible values use `VARCHAR` rather than `ENUM`: `xit_explainers.status` and `xit_credit_ledger.entry_type`. New values need no schema change.
- Later specs plug in through existing columns: `xit_credit_ledger.reference_type` / `reference_id` and `xit_explainers.parent_explainer_id`.

## phpMyAdmin-compatibility rules

- Use `CREATE TABLE IF NOT EXISTS`, `ENGINE=InnoDB`, and `DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
- Do not use `CREATE DATABASE`, `USE`, `DELIMITER`, stored procedures, triggers, or events.
- Seed rows use `INSERT IGNORE`, keyed on a unique column.
- Seed joins that compare a table column with a literal-built derived table must add an explicit `COLLATE utf8mb4_unicode_ci` to the derived side. MySQL 8 defaults the connection collation to `utf8mb4_0900_ai_ci`, and a plain comparison fails with error 1267 (illegal mix of collations).
- Keep each file under 2 MB so it fits the phpMyAdmin upload limit.

## Reserved MVP rules for later specs

1. **Collab fulfillment by a second member.** A collaboration request is fulfilled by another registered member, so a single tester can use two accounts (for example in two browser profiles) to verify the 50:50 escrow lock, acceptance, approval, and settlement. The collab spec uses `xit_explainers.parent_explainer_id`, new `xit_explainers.status` values, and `xit_credit_ledger` entries with `reference_type` / `reference_id`.
2. **Deterministic Ghost Busters quest reward inside a transaction.** The reward is a flat +10 credits, decided deterministically from the recorded session (no randomness, no AI). It is granted inside one database transaction (`BEGIN` / `COMMIT` / `ROLLBACK`) that writes the ledger row (`quest_reward`) and updates the wallet. A unique `(user_id, idempotency_key)` prevents a double grant under concurrent requests.