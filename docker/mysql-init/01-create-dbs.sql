-- Local development only. Runs once, on first start of an empty MySQL data volume.
-- The development database (xplainit_dev) and the app user are created by the
-- MYSQL_DATABASE / MYSQL_USER / MYSQL_PASSWORD variables in docker-compose.yml.
-- This script adds the separate test database and grants the app user both.
CREATE DATABASE IF NOT EXISTS `xplainit_dev` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE IF NOT EXISTS `xplainit_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

GRANT ALL PRIVILEGES ON `xplainit_dev`.* TO 'xplainit'@'%';
GRANT ALL PRIVILEGES ON `xplainit_test`.* TO 'xplainit'@'%';
FLUSH PRIVILEGES;
