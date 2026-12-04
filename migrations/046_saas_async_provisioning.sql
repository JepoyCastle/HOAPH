-- ============================================================
-- Async provisioning bookkeeping (HOAPH-23)
-- Database: hoaph_saas_db  (PLATFORM database only; the file name contains
--           "saas_" so scripts/apply_pending_migrations.sh skips tenant DBs)
--
-- Provisioning a new HOA (create database, import schema, write config, add the
-- TLS certificate name) used to run inside the verify_email request and took
-- 6-20 seconds. It now runs in a background worker, which needs somewhere to
-- record where each tenant is:
--
--   provision_attempts         how many times a run was started (0 = never)
--   provision_stage            queued | starting | database | schema | config |
--                              certificate | finishing | done | failed
--   provision_started_at       when the latest run started
--   provision_next_attempt_at  earliest time the worker may (re)try this tenant
--   provision_last_error       latest failure, secrets redacted, max 500 chars
--   provision_import_done_at   the schema import finished for this tenant, so a
--                              retry never imports twice
--   provisioned_at             when the tenant first became active
--
-- The saas_tenants.status ENUM is NOT changed.
--
-- Idempotent: every statement is guarded, so running it twice is a no-op.
-- MySQL 8.0 has no "ADD COLUMN IF NOT EXISTS", hence INFORMATION_SCHEMA + PREPARE.
-- Apply BEFORE deploying the code that uses these columns.
-- Rollback: rollback_046_saas_async_provisioning.sql
-- ============================================================

SET @db = DATABASE();

-- ── provision_attempts ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_attempts') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provision_stage ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_stage') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_stage` VARCHAR(32) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provision_started_at ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_started_at') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_started_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provision_next_attempt_at ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_next_attempt_at') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_next_attempt_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provision_last_error ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_last_error') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_last_error` VARCHAR(500) NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provision_import_done_at ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provision_import_done_at') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provision_import_done_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── provisioned_at ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'provisioned_at') = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `provisioned_at` DATETIME NULL DEFAULT NULL',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── Queue index: the worker looks for (status = pending_provisioning, due now) ──
SET @s = IF((SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'saas_tenants' AND INDEX_NAME = 'idx_ten_provision_queue') = 0,
    'ALTER TABLE saas_tenants ADD INDEX `idx_ten_provision_queue` (`status`, `provision_next_attempt_at`)',
    'SELECT 1');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- ── Backfill: tenants that already went live ──
-- They already have a database and config, so their import is complete and they
-- must never be re-imported. "updated_at = updated_at" keeps the ON UPDATE
-- CURRENT_TIMESTAMP column from changing.
UPDATE saas_tenants
   SET provisioned_at = COALESCE(provisioned_at, updated_at, created_at),
       provision_import_done_at = COALESCE(provision_import_done_at, updated_at, created_at),
       provision_stage = COALESCE(provision_stage, 'done'),
       updated_at = updated_at
 WHERE db_name IS NOT NULL
   AND status IN ('active', 'suspended', 'cancelled')
   AND provisioned_at IS NULL;
