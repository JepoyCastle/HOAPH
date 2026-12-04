-- ============================================================
-- Rollback of 049_saas_email_normalized.sql (HOAPH-17)
-- Database: hoaph_saas_db (platform). Idempotent.
--
-- Restore the previous code first: the new registration code reads and writes this
-- column and fails without it. The column is derived data (it can be rebuilt from
-- saas_users.email with php/cron_backfill_email_normalized.php), so dropping it
-- loses nothing.
-- ============================================================

SET @db = DATABASE();

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND INDEX_NAME = 'idx_su_email_normalized') > 0,
    'ALTER TABLE saas_users DROP INDEX `idx_su_email_normalized`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'email_normalized') > 0,
    'ALTER TABLE saas_users DROP COLUMN `email_normalized`', 'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
