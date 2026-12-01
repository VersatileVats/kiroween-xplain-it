-- xplain it! database schema (fresh install; MySQL 8, phpMyAdmin-compatible, safe to re-import).
-- Select the target database in phpMyAdmin before importing. Then import sql/seed.sql (creates the Vats demo member, its wallet and welcome grant, and the catalog data).
-- Other accounts are created through sign-up in the app (email + username + password).

CREATE TABLE IF NOT EXISTS `xit_users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email` VARCHAR(254) NOT NULL,
  `username` VARCHAR(30) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `display_name` VARCHAR(80) NOT NULL,
  -- NULL until the emailed code is confirmed; the welcome grant is written at that moment.
  `email_verified_at` DATETIME NULL DEFAULT NULL,
  -- Bumped on password reset; sessions carrying an older value are signed out.
  `auth_version` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  UNIQUE KEY `uq_users_username` (`username`),
  UNIQUE KEY `uq_users_display_name` (`display_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One-time 6-digit email codes (purpose: verify_email or reset_password). Only a password_hash()
-- of the code is stored. A code is used up when consumed_at is set (success, or replaced by a newer code).
CREATE TABLE IF NOT EXISTS `xit_email_codes` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `purpose` VARCHAR(20) NOT NULL,
  `code_hash` VARCHAR(255) NOT NULL,
  `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `consumed_at` DATETIME NULL DEFAULT NULL,
  `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_email_codes_user_purpose` (`user_id`, `purpose`, `created_at`),
  CONSTRAINT `fk_xit_email_codes_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Failed-login log for the login throttle. attempt_type is a plain string; identifier holds the
-- normalised (lowercase) email or username that was tried (it need not match an existing user).
CREATE TABLE IF NOT EXISTS `xit_auth_attempts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `attempt_type` VARCHAR(20) NOT NULL,
  `identifier` VARCHAR(254) NOT NULL,
  `ip_address` VARCHAR(45) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_auth_attempts_identifier_created` (`identifier`, `created_at`),
  KEY `idx_auth_attempts_ip_created` (`ip_address`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `xit_wallets` (
  `user_id` INT UNSIGNED NOT NULL,
  `balance` INT NOT NULL DEFAULT 0,
  -- Credits held for pending collab requests; moved only through the ledger inside transactions.
  `frozen_balance` INT NOT NULL DEFAULT 0,
  PRIMARY KEY (`user_id`),
  CONSTRAINT `fk_xit_wallets_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`),
  CONSTRAINT `chk_xit_wallets_balance` CHECK (`balance` >= 0),
  CONSTRAINT `chk_xit_wallets_frozen` CHECK (`frozen_balance` >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only ledger. entry_type is a plain string (not ENUM) so later specs add types without ALTER.
CREATE TABLE IF NOT EXISTS `xit_credit_ledger` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `amount` INT NOT NULL,
  `entry_type` VARCHAR(50) NOT NULL,
  `resulting_balance` INT NOT NULL,
  `reference_type` VARCHAR(50) NULL DEFAULT NULL,
  `reference_id` INT UNSIGNED NULL DEFAULT NULL,
  `idempotency_key` VARCHAR(100) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ledger_user_idempotency` (`user_id`, `idempotency_key`),
  KEY `idx_ledger_user_created` (`user_id`, `created_at`, `id`),
  CONSTRAINT `fk_xit_ledger_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- status is a plain string so later specs can add values; parent_explainer_id supports later versioning/collab flows.
-- creator_user_id is NULL for catalog explainers seeded without an owner.
CREATE TABLE IF NOT EXISTS `xit_explainers` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `slug` VARCHAR(120) NOT NULL,
  `title` VARCHAR(200) NOT NULL,
  `status` VARCHAR(30) NOT NULL DEFAULT 'draft',
  `creator_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `parent_explainer_id` INT UNSIGNED NULL DEFAULT NULL,
  `embedding_json` JSON NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_explainers_slug` (`slug`),
  KEY `idx_explainers_status_created` (`status`, `created_at`, `id`),
  KEY `idx_explainers_creator` (`creator_user_id`),
  KEY `idx_explainers_parent` (`parent_explainer_id`),
  CONSTRAINT `fk_xit_explainers_creator` FOREIGN KEY (`creator_user_id`) REFERENCES `xit_users` (`id`),
  CONSTRAINT `fk_xit_explainers_parent` FOREIGN KEY (`parent_explainer_id`) REFERENCES `xit_explainers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `xit_explainer_versions` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `explainer_id` INT UNSIGNED NOT NULL,
  `version_number` INT UNSIGNED NOT NULL,
  `lens` VARCHAR(30) NOT NULL,
  `summary` VARCHAR(500) NOT NULL,
  `body` TEXT NOT NULL,
  `media_path` VARCHAR(255) NULL DEFAULT NULL,
  `video_script` TEXT NULL,
  `scenes_json` JSON NULL,
  `narration_path` VARCHAR(255) NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  -- Existing and normal versions are 'published'; collab v2 drafts use another value until approved.
  `status` VARCHAR(20) NOT NULL DEFAULT 'published',
  `collab_request_id` INT UNSIGNED NULL DEFAULT NULL,
  `collaborator_user_id` INT UNSIGNED NULL DEFAULT NULL,
  -- Creator-chosen thumbnail scene; NULL means automatic.
  `thumbnail_scene_index` TINYINT UNSIGNED NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_versions_explainer_version` (`explainer_id`, `version_number`),
  CONSTRAINT `fk_xit_versions_explainer` FOREIGN KEY (`explainer_id`) REFERENCES `xit_explainers` (`id`),
  CONSTRAINT `fk_xit_versions_collaborator` FOREIGN KEY (`collaborator_user_id`) REFERENCES `xit_users` (`id`),
  CONSTRAINT `chk_xit_versions_lens` CHECK (`lens` IN ('visual_analogy', 'eli12', 'technical_deep_dive'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tags are stored lowercase (enforced in api/lib validation; a CHECK is useless under a case-insensitive collation).
CREATE TABLE IF NOT EXISTS `xit_explainer_tags` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `explainer_id` INT UNSIGNED NOT NULL,
  `tag` VARCHAR(50) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tags_explainer_tag` (`explainer_id`, `tag`),
  KEY `idx_tags_tag` (`tag`),
  CONSTRAINT `fk_xit_tags_explainer` FOREIGN KEY (`explainer_id`) REFERENCES `xit_explainers` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Supporting table for the AI search rate limiter (10 requests per rolling 60 seconds per subject).
CREATE TABLE IF NOT EXISTS `xit_ai_search_rate_limit` (
  `subject_key` VARCHAR(80) NOT NULL,
  `window_start` DATETIME NOT NULL,
  `request_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`subject_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Collab requests. pending_key is NULL for every non-pending status, so the unique index
-- allows only one pending request per (explainer, requester) while keeping past requests unlimited.
CREATE TABLE IF NOT EXISTS `xit_collab_requests` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `explainer_id` INT UNSIGNED NOT NULL,
  `requester_user_id` INT UNSIGNED NOT NULL,
  `creator_user_id` INT UNSIGNED NOT NULL,
  `proposal_text` VARCHAR(500) NOT NULL,
  `frozen_credits` INT NOT NULL,
  `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
  `resulting_version_number` INT UNSIGNED NULL DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `responded_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `pending_key` VARCHAR(20) GENERATED ALWAYS AS (IF(`status` = 'pending', 'pending', NULL)) VIRTUAL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_collab_one_pending` (`explainer_id`, `requester_user_id`, `pending_key`),
  KEY `idx_collab_creator_status_expires` (`creator_user_id`, `status`, `expires_at`),
  KEY `idx_collab_requester_status` (`requester_user_id`, `status`),
  KEY `idx_collab_status_expires` (`status`, `expires_at`),
  CONSTRAINT `chk_collab_frozen_positive` CHECK (`frozen_credits` > 0),
  CONSTRAINT `fk_collab_explainer` FOREIGN KEY (`explainer_id`) REFERENCES `xit_explainers` (`id`),
  CONSTRAINT `fk_collab_requester` FOREIGN KEY (`requester_user_id`) REFERENCES `xit_users` (`id`),
  CONSTRAINT `fk_collab_creator` FOREIGN KEY (`creator_user_id`) REFERENCES `xit_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Append-only activity history. explainer_id has no foreign key on purpose: history must
-- survive a deleted draft, so the title is snapshotted at event time.
CREATE TABLE IF NOT EXISTS `xit_activity_log` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT UNSIGNED NOT NULL,
  `event_type` VARCHAR(30) NOT NULL,
  `explainer_id` INT UNSIGNED NULL DEFAULT NULL,
  `explainer_title` VARCHAR(200) NULL DEFAULT NULL,
  `collab_request_id` INT UNSIGNED NULL DEFAULT NULL,
  `counterpart_user_id` INT UNSIGNED NULL DEFAULT NULL,
  `amount` INT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_user_created` (`user_id`, `created_at`, `id`),
  CONSTRAINT `fk_activity_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Love and Applaud reactions (mirrors sql/migrations/005_reactions.sql). One row per (explainer, member, kind).
-- The composite primary key lets a member hold at most one of each kind per explainer while allowing both kinds.
-- Rows cascade away with their explainer or user.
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

-- Ghost Busters sessions (mirrors sql/migrations/006_ghost_sessions.sql).
-- One row per Run opened by a logged-in Member. ended_at is NULL while the Run is open.
-- credits_awarded is 0 or 10 (the Quest_Reward). Rows cascade away with their user.
CREATE TABLE IF NOT EXISTS `xit_ghost_sessions` (
  `id`              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED      NULL,
  `session_token`   CHAR(64)          NOT NULL,
  `score`           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `ghosts_busted`   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `misses`          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `max_wave`        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `credits_awarded` TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `started_at`      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ended_at`        DATETIME          NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_ghost_sessions_token` (`session_token`),
  KEY `idx_ghost_sessions_user_ended` (`user_id`, `ended_at`),
  KEY `idx_ghost_sessions_score` (`score`),
  CONSTRAINT `fk_xit_ghost_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_xit_ghost_sessions_credits` CHECK (`credits_awarded` IN (0, 10))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Puzzled Pixels rounds (mirrors sql/migrations/007_puzzle_rounds.sql).
-- One row per Round. user_id is NULL for a Guest_Round. status is open until the Round is
-- finished, invalidated, expired or abandoned. credits_awarded is 0 to 3. Rows cascade away with their user.
CREATE TABLE IF NOT EXISTS `xit_puzzle_rounds` (
  `id`              BIGINT UNSIGNED   NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED      NULL,
  `round_token`     CHAR(64)          NOT NULL,
  `image_url`       VARCHAR(255)      NOT NULL,
  `seed`            INT UNSIGNED      NOT NULL,
  `minimum_turns`   TINYINT UNSIGNED  NOT NULL,
  `status`          VARCHAR(10)       NOT NULL DEFAULT 'open',
  `score`           SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `elapsed_seconds` INT UNSIGNED      NULL DEFAULT NULL,
  `turns`           SMALLINT UNSIGNED NULL DEFAULT NULL,
  `wrong_drops`     SMALLINT UNSIGNED NULL DEFAULT NULL,
  `credits_awarded` TINYINT UNSIGNED  NOT NULL DEFAULT 0,
  `started_at`      DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `ended_at`        DATETIME          NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_puzzle_rounds_token` (`round_token`),
  KEY `idx_puzzle_rounds_user_ended` (`user_id`, `ended_at`),
  KEY `idx_puzzle_rounds_daily` (`status`, `ended_at`, `score`),
  CONSTRAINT `fk_xit_puzzle_rounds_user` FOREIGN KEY (`user_id`) REFERENCES `xit_users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `chk_xit_puzzle_rounds_status` CHECK (`status` IN ('open','finished','invalid','expired','abandoned')),
  CONSTRAINT `chk_xit_puzzle_rounds_credits` CHECK (`credits_awarded` BETWEEN 0 AND 3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
