-- ============================================================
-- Consent recorded at registration (HOAPH-13)
-- Database: hoaph_saas_db  (PLATFORM database only; the file name contains
--           "saas_" so scripts/apply_pending_migrations.sh skips tenant DBs)
--
-- Until now, acceptance of the Terms and the Data Privacy Notice was recorded only
-- at wizard step 10 (in the TENANT database), so an account that never launched an
-- HOA had personal data on file and no record of any agreement. Registration now
-- requires both boxes and stores the evidence on the platform account:
--
--   terms_accepted_at / terms_version       the Terms of Service the user agreed to
--   privacy_accepted_at / privacy_version   the Data Privacy Notice (RA 10173) they confirmed
--   consent_ip / consent_user_agent         where the agreement came from (control
--                                           characters stripped, user agent cut to 255)
--
-- No backfill: accounts created before this change did not accept anything at
-- sign-up, and their evidence (if any) is the wizard step 10 rows in their tenant
-- settings. Faking a timestamp for them would be a false record.
--
-- Idempotent: every statement is guarded, so running it twice is a no-op.
-- Apply BEFORE deploying the code that writes these columns.
-- Rollback: rollback_047_saas_signup_consent.sql
-- ============================================================

SET @db = DATABASE();

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'terms_accepted_at') = 0,
    'ALTER TABLE saas_users ADD COLUMN `terms_accepted_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'terms_version') = 0,
    'ALTER TABLE saas_users ADD COLUMN `terms_version` VARCHAR(20) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'privacy_accepted_at') = 0,
    'ALTER TABLE saas_users ADD COLUMN `privacy_accepted_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'privacy_version') = 0,
    'ALTER TABLE saas_users ADD COLUMN `privacy_version` VARCHAR(20) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'consent_ip') = 0,
    'ALTER TABLE saas_users ADD COLUMN `consent_ip` VARCHAR(45) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_users' AND COLUMN_NAME = 'consent_user_agent') = 0,
    'ALTER TABLE saas_users ADD COLUMN `consent_user_agent` VARCHAR(255) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
