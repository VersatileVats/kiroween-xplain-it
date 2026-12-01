-- Migration 005: Love and Applaud reactions on explainers.
-- Additive and repeatable. Import after schema.sql and migrations 001 to 004.
-- DDL only: CREATE TABLE IF NOT EXISTS leaves existing data and an existing table unchanged.

-- One row per (explainer, member, kind). The composite primary key lets a member hold at most
-- one of each kind per explainer while allowing both kinds. Rows cascade away with their
-- explainer or user.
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
