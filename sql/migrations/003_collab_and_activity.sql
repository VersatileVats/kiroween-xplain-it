-- Migration 003: collaboration (frozen credits, version status, collab requests) and activity log.
-- Additive and repeatable. Import after schema.sql and migrations 001 and 002.
-- Each ALTER / CREATE runs only when its target is missing, so re-running is safe.

-- xit_wallets.frozen_balance
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_wallets` ADD COLUMN `frozen_balance` INT NOT NULL DEFAULT 0 AFTER `balance`',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_wallets' AND COLUMN_NAME = 'frozen_balance');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_wallets` ADD CONSTRAINT `chk_xit_wallets_frozen` CHECK (`frozen_balance` >= 0)',
  'SELECT 1')
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_wallets' AND CONSTRAINT_NAME = 'chk_xit_wallets_frozen');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.status (existing rows take the default 'published', so they stay visible)
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `status` VARCHAR(20) NOT NULL DEFAULT ''published''',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'status');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.collab_request_id
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `collab_request_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'collab_request_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.collaborator_user_id
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `collaborator_user_id` INT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'collaborator_user_id');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD CONSTRAINT `fk_xit_versions_collaborator` FOREIGN KEY (`collaborator_user_id`) REFERENCES `xit_users` (`id`)',
  'SELECT 1')
  FROM information_schema.TABLE_CONSTRAINTS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND CONSTRAINT_NAME = 'fk_xit_versions_collaborator');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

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

-- Backfill: one explainer_generated event per explainer_generation ledger row that has no
-- matching event yet (same user and explainer). Uses the ledger's reference_id and created_at.
INSERT INTO `xit_activity_log` (`user_id`, `event_type`, `explainer_id`, `explainer_title`, `amount`, `created_at`)
SELECT l.`user_id`, 'explainer_generated', l.`reference_id`, e.`title`, ABS(l.`amount`), l.`created_at`
FROM `xit_credit_ledger` l
LEFT JOIN `xit_explainers` e ON e.`id` = l.`reference_id`
WHERE l.`entry_type` = 'explainer_generation'
  AND NOT EXISTS (
    SELECT 1 FROM `xit_activity_log` a
    WHERE a.`user_id` = l.`user_id`
      AND a.`event_type` = 'explainer_generated'
      AND a.`explainer_id` <=> l.`reference_id`
  );
