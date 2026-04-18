-- ============================================================
-- SaaS Wizard & Trial Gate Migration
-- Database: hoaph_saas_db
-- Date: 2026-04-18
--
-- Adds wizard_completed flag and trial_ends_at to saas_tenants
-- so the tenant resolver can gate HOA access without querying
-- the tenant database or saas_subscriptions table.
-- ============================================================

-- ── 1. Add wizard_completed flag ──
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'wizard_completed');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `wizard_completed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `gateway_customer_id`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 2. Add trial_ends_at timestamp ──
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'trial_ends_at');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `trial_ends_at` DATETIME DEFAULT NULL AFTER `wizard_completed`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3. Backfill existing tenants with 14-day trial from created_at ──
UPDATE saas_tenants
SET trial_ends_at = DATE_ADD(created_at, INTERVAL 14 DAY)
WHERE trial_ends_at IS NULL;
