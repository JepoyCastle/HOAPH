-- ============================================================
-- SaaS Billing Schema Migration
-- Database: hoaph_saas_db
-- Date: 2026-04-17
-- ============================================================

-- ── 1. Update saas_tenants plan enum to match new pricing ──
ALTER TABLE saas_tenants
    MODIFY COLUMN `plan` ENUM('trial','standard','professional','enterprise')
    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'trial';

-- Migrate any 'basic' plans to 'standard'
UPDATE saas_tenants SET plan = 'standard' WHERE plan = 'basic';

-- ── 2. Subscriptions table ──
CREATE TABLE IF NOT EXISTS `saas_subscriptions` (
    `id`                    INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`             INT NOT NULL COMMENT 'FK → saas_tenants.id',
    `plan`                  ENUM('standard','professional','enterprise') COLLATE utf8mb4_unicode_ci NOT NULL,
    `billing_cycle`         ENUM('monthly','quarterly','annual') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'monthly',
    `status`                ENUM('trialing','active','past_due','cancelled','expired') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'trialing',
    `amount`                DECIMAL(12,2) NOT NULL COMMENT 'Amount per billing cycle in PHP',
    `currency`              CHAR(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PHP',
    `trial_ends_at`         DATETIME DEFAULT NULL,
    `current_period_start`  DATETIME NOT NULL,
    `current_period_end`    DATETIME NOT NULL,
    `cancelled_at`          DATETIME DEFAULT NULL,
    `cancel_reason`         VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `gateway_subscription_id` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'PayMongo subscription ref',
    `created_at`            DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at`            DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_sub_tenant` (`tenant_id`),
    KEY `idx_sub_status` (`status`),
    KEY `idx_sub_period_end` (`current_period_end`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. Invoices table ──
CREATE TABLE IF NOT EXISTS `saas_invoices` (
    `id`                INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`         INT NOT NULL COMMENT 'FK → saas_tenants.id',
    `subscription_id`   INT NOT NULL COMMENT 'FK → saas_subscriptions.id',
    `invoice_number`    VARCHAR(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'e.g. INV-2026-0001',
    `amount`            DECIMAL(12,2) NOT NULL,
    `currency`          CHAR(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PHP',
    `status`            ENUM('draft','pending','paid','overdue','cancelled','refunded') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'draft',
    `description`       VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `billing_period_start` DATE NOT NULL,
    `billing_period_end`   DATE NOT NULL,
    `due_date`          DATE NOT NULL,
    `paid_at`           DATETIME DEFAULT NULL,
    `gateway_invoice_id` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'PayMongo checkout ref',
    `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_invoice_number` (`invoice_number`),
    KEY `idx_inv_tenant` (`tenant_id`),
    KEY `idx_inv_subscription` (`subscription_id`),
    KEY `idx_inv_status` (`status`),
    KEY `idx_inv_due_date` (`due_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 4. Payments table ──
CREATE TABLE IF NOT EXISTS `saas_payments` (
    `id`                INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`         INT NOT NULL COMMENT 'FK → saas_tenants.id',
    `invoice_id`        INT DEFAULT NULL COMMENT 'FK → saas_invoices.id',
    `amount`            DECIMAL(12,2) NOT NULL,
    `currency`          CHAR(3) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PHP',
    `payment_method`    ENUM('card','gcash','maya','grab_pay','bank_transfer','over_the_counter','manual') COLLATE utf8mb4_unicode_ci NOT NULL,
    `status`            ENUM('pending','processing','paid','failed','refunded') COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'pending',
    `gateway_payment_id` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'PayMongo payment intent ref',
    `gateway_source_id` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `receipt_url`       VARCHAR(1000) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `failure_reason`    VARCHAR(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `paid_at`           DATETIME DEFAULT NULL,
    `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_pay_tenant` (`tenant_id`),
    KEY `idx_pay_invoice` (`invoice_id`),
    KEY `idx_pay_status` (`status`),
    KEY `idx_pay_gateway` (`gateway_payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 5. Payment methods (saved cards/wallets) ──
CREATE TABLE IF NOT EXISTS `saas_payment_methods` (
    `id`                INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`         INT NOT NULL COMMENT 'FK → saas_tenants.id',
    `type`              ENUM('card','gcash','maya') COLLATE utf8mb4_unicode_ci NOT NULL,
    `label`             VARCHAR(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'e.g. Visa ending 4242',
    `last4`             CHAR(4) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
    `brand`             VARCHAR(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'visa, mastercard, etc.',
    `exp_month`         TINYINT UNSIGNED DEFAULT NULL,
    `exp_year`          SMALLINT UNSIGNED DEFAULT NULL,
    `is_default`        TINYINT(1) NOT NULL DEFAULT 0,
    `gateway_method_id` VARCHAR(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'PayMongo payment method ref',
    `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY `idx_pm_tenant` (`tenant_id`),
    KEY `idx_pm_default` (`tenant_id`, `is_default`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 6. Webhook events log (idempotency) ──
CREATE TABLE IF NOT EXISTS `saas_webhook_events` (
    `id`            BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `event_id`      VARCHAR(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT 'Gateway event ID for dedup',
    `event_type`    VARCHAR(100) COLLATE utf8mb4_unicode_ci NOT NULL,
    `payload`       JSON DEFAULT NULL,
    `processed_at`  DATETIME DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_event_id` (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
