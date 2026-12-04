-- ============================================================
-- Rollback of 047_saas_signup_consent.sql (HOAPH-13)
-- Database: hoaph_saas_db (platform). Idempotent.
--
-- Restore the previous code first: the new registration code writes these columns
-- and fails without them. DROPPING THESE COLUMNS DESTROYS THE RECORDED CONSENT
-- EVIDENCE for every account created since the change; take a dump first if any
-- real accounts exist.
-- ============================================================

SET @db = DATABASE();

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'terms_accepted_at') > 0,
    'ALTER TABLE saas_users DROP COLUMN `terms_accepted_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'terms_version') > 0,
    'ALTER TABLE saas_users DROP COLUMN `terms_version`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'privacy_accepted_at') > 0,
    'ALTER TABLE saas_users DROP COLUMN `privacy_accepted_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'privacy_version') > 0,
    'ALTER TABLE saas_users DROP COLUMN `privacy_version`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'consent_ip') > 0,
    'ALTER TABLE saas_users DROP COLUMN `consent_ip`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'consent_user_agent') > 0,
    'ALTER TABLE saas_users DROP COLUMN `consent_user_agent`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
