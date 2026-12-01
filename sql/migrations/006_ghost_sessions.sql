-- Migration 006: Ghost Busters game sessions.
-- Additive and repeatable. Import after schema.sql and migrations 001 to 005.
-- DDL only: CREATE TABLE IF NOT EXISTS leaves existing data and an existing table unchanged.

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
