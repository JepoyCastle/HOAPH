-- ============================================================
-- Rollback of 046_saas_async_provisioning.sql (HOAPH-23)
-- Database: hoaph_saas_db (platform). Idempotent.
--
-- Only roll back AFTER restoring the previous code: the old verify_email and
-- dashboard do not use these columns, but the new code fails without them.
-- The columns are additive, so leaving them in place is also safe.
-- ============================================================

SET @db = DATABASE();

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND INDEX_NAME = 'idx_ten_provision_queue') > 0,
    'ALTER TABLE saas_tenants DROP INDEX `idx_ten_provision_queue`',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_attempts') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_attempts`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_stage') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_stage`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_started_at') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_started_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_next_attempt_at') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_next_attempt_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_last_error') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_last_error`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_import_done_at') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provision_import_done_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provisioned_at') > 0,
    'ALTER TABLE saas_tenants DROP COLUMN `provisioned_at`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
