-- Migration 001: video search and studio (additive, repeatable).
-- Each ALTER runs only when its column is missing, so re-running is safe.

-- xit_explainers.embedding_json
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainers` ADD COLUMN `embedding_json` JSON NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainers' AND COLUMN_NAME = 'embedding_json');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.video_script
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `video_script` TEXT NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'video_script');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.scenes_json
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `scenes_json` JSON NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'scenes_json');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- xit_explainer_versions.narration_path
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `narration_path` VARCHAR(255) NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'narration_path');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- Legacy rows stored narration audio in media_path. Move it to narration_path once.
UPDATE `xit_explainer_versions`
SET `narration_path` = `media_path`, `media_path` = NULL
WHERE `media_path` LIKE 'uploads/narration/%' AND `narration_path` IS NULL;
