-- Migration 007: Puzzled Pixels rounds (server-verified scoring and credit rewards).
-- Additive and repeatable. Import after schema.sql and migrations 001 to 006.
-- DDL only: CREATE TABLE IF NOT EXISTS leaves existing data and an existing table unchanged.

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
