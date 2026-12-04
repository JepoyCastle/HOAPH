-- ============================================================
-- One trial per mailbox (HOAPH-17)
-- Database: hoaph_saas_db  (PLATFORM database only; the file name contains
--           "saas_" so scripts/apply_pending_migrations.sh skips tenant DBs)
--
-- Adds saas_users.email_normalized: the mailbox an address really delivers to, so
-- Jo.Smith+hoa2@Gmail.com and josmith@gmail.com cannot each start a free trial.
-- The rule lives in PHP (saas_normalize_email: lower-case, text after the first
-- "+" dropped, split on the LAST "@", and dots ignored only for gmail.com /
-- googlemail.com) and is applied by registration and by the email-change
-- confirmation. Platform admins keep NULL on purpose: they are looked up by their
-- exact address and must never be matched through an alias.
--
-- The index is deliberately NOT unique: accounts that already share a mailbox
-- (for example two QA tenants owned by one person) must keep working. The rule is
-- enforced at sign-up, not by the database.
--
-- This file only adds the column and index. Existing rows are filled by
--   sudo -u www-data php /var/www/hoaph/php/cron_backfill_email_normalized.php
-- (idempotent; run it after this migration and again after the code deploy, to
-- catch accounts registered in between).
--
-- Idempotent: every statement is guarded, so running it twice is a no-op.
-- Apply BEFORE deploying the code that reads and writes the column.
-- Rollback: rollback_049_saas_email_normalized.sql
-- ============================================================

SET @db = DATABASE();

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'email_normalized') = 0,
    'ALTER TABLE saas_users ADD COLUMN `email_normalized` VARCHAR(255) NULL DEFAULT NULL AFTER `email`',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND INDEX_NAME = 'idx_su_email_normalized') = 0,
    'ALTER TABLE saas_users ADD INDEX `idx_su_email_normalized` (`email_normalized`)',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
