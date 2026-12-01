-- xplain it! seed data (phpMyAdmin-compatible, safe to re-import).
-- Import sql/schema.sql and sql/migrations first, with the target database selected in phpMyAdmin.
-- Creates the Vats demo member (wallet with 100 credits and a matching welcome_grant ledger row).
-- No explainers are seeded: create them through the UI. Vats is a demo account with a publicly known
-- password: change it or skip this seed user on any public production deployment.
-- Every row is keyed on a unique column, so re-runs leave exactly one copy and never reset the wallet.

-- Demo member (bcrypt hash only)
INSERT IGNORE INTO `xit_users` (`email`, `username`, `password_hash`, `display_name`, `email_verified_at`)
VALUES ('vats@xplainit.test', 'Vats', '$2y$10$HG2/t3VPLbZSegm3DpkJwObhIw.D6DITbcY9NwfRVBaIUsaN4W5ve', 'Vats', NOW());

-- The demo member already holds its welcome grant, so it counts as verified (no-op once set).
UPDATE `xit_users` SET `email_verified_at` = NOW()
WHERE `email` = 'vats@xplainit.test' AND `email_verified_at` IS NULL;

-- Wallet: INSERT IGNORE keeps any later balance untouched
INSERT IGNORE INTO `xit_wallets` (`user_id`, `balance`)
SELECT u.`id`, 100 FROM `xit_users` u WHERE u.`email` = 'vats@xplainit.test';

-- Welcome grant ledger row (unique on user_id + idempotency_key)
INSERT IGNORE INTO `xit_credit_ledger` (`user_id`, `amount`, `entry_type`, `resulting_balance`, `reference_type`, `reference_id`, `idempotency_key`)
SELECT u.`id`, 100, 'welcome_grant', 100, 'user', u.`id`, 'welcome_grant'
FROM `xit_users` u WHERE u.`email` = 'vats@xplainit.test';

