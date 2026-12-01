-- Migration 002: email verification codes and password reset (additive, repeatable).
-- Import after schema.sql and migration 001, before seed.sql.
-- Each ALTER runs only when its column is missing, so re-running is safe.

-- xit_users.email_verified_at. Accounts that exist before this migration are marked verified
-- exactly once (in the same run that adds the column), so nobody is locked out and later
-- unverified sign-ups are never verified by a re-import.
SET @add_verified = (SELECT COUNT(*) = 0
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_users' AND COLUMN_NAME = 'email_verified_at');

SET @s = IF(@add_verified,
  'ALTER TABLE `xit_users` ADD COLUMN `email_verified_at` DATETIME NULL DEFAULT NULL AFTER `display_name`',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF(@add_verified,
  'UPDATE `xit_users` SET `email_verified_at` = `created_at` WHERE `email_verified_at` IS NULL',
  'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_users.auth_version
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_users` ADD COLUMN `auth_version` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `email_verified_at`',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_users' AND COLUMN_NAME = 'auth_version');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- One-time email codes (same definition as schema.sql).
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
