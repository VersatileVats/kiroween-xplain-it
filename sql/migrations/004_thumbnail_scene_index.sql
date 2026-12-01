-- Migration 004: creator-chosen thumbnail scene.
-- Additive and repeatable. Import after schema.sql and migrations 001 to 003.
-- NULL means automatic (the first scene with a valid image), so existing versions are unchanged.

-- xit_explainer_versions.thumbnail_scene_index
SET @s = (SELECT IF(COUNT(*) = 0,
  'ALTER TABLE `xit_explainer_versions` ADD COLUMN `thumbnail_scene_index` TINYINT UNSIGNED NULL DEFAULT NULL',
  'SELECT 1')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'xit_explainer_versions' AND COLUMN_NAME = 'thumbnail_scene_index');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
