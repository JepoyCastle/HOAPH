-- ============================================================
-- SaaS Payment Method Locking Migration
-- Database: hoaph_saas_db
-- Date: 2026-04-18
--
-- Adds gateway_customer_id to tenants for PayMongo Customer API,
-- is_locked flag to payment_methods to prevent removal during
-- active subscriptions, and payment_method_id FK on subscriptions.
-- Compatible with MySQL 8.0 (no IF NOT EXISTS for ADD COLUMN).
-- ============================================================

-- ── 1. Add PayMongo Customer ID to tenants ──
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_tenants' AND COLUMN_NAME = 'gateway_customer_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE saas_tenants ADD COLUMN `gateway_customer_id` VARCHAR(255) DEFAULT NULL AFTER `instance_url`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 2. Add locking flag to payment methods ──
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_payment_methods' AND COLUMN_NAME = 'is_locked');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE saas_payment_methods ADD COLUMN `is_locked` TINYINT(1) NOT NULL DEFAULT 0 AFTER `is_default`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3. Link subscription to a specific payment method ──
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_subscriptions' AND COLUMN_NAME = 'payment_method_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE saas_subscriptions ADD COLUMN `payment_method_id` INT DEFAULT NULL AFTER `gateway_subscription_id`',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 4. Index on payment_method_id ──
SET @idx_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'saas_subscriptions' AND INDEX_NAME = 'idx_sub_pm');
SET @sql = IF(@idx_exists = 0,
    'CREATE INDEX `idx_sub_pm` ON saas_subscriptions (`payment_method_id`)',
    'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
