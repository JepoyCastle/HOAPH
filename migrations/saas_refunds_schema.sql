-- ============================================================
-- SaaS Refunds Schema Migration
-- Database: hoaph_saas_db
-- Date: 2026-04-17
-- ============================================================

CREATE TABLE IF NOT EXISTS `saas_refunds` (
    `id`                INT AUTO_INCREMENT PRIMARY KEY,
    `tenant_id`         INT NOT NULL COMMENT 'FK → saas_tenants.id',
    `payment_id`        INT NOT NULL COMMENT 'FK → saas_payments.id',
    `invoice_id`        INT NOT NULL COMMENT 'FK → saas_invoices.id',
    `amount`            DECIMAL(12,2) NOT NULL COMMENT 'Refund amount (prorated or full)',
    `original_amount`   DECIMAL(12,2) NOT NULL COMMENT 'Original payment amount',
    `days_used`         INT NOT NULL DEFAULT 0 COMMENT 'Days consumed before refund request',
    `total_days`        INT NOT NULL DEFAULT 0 COMMENT 'Total days in the billing period',
    `currency`          VARCHAR(3) NOT NULL DEFAULT 'PHP',
    `reason`            ENUM('requested_by_customer','duplicate','fraudulent','others')
                        NOT NULL DEFAULT 'requested_by_customer',
    `notes`             VARCHAR(255) DEFAULT NULL,
    `status`            ENUM('pending','processing','succeeded','failed')
                        NOT NULL DEFAULT 'pending',
    `gateway_refund_id` VARCHAR(255) DEFAULT NULL COMMENT 'PayMongo ref_xxx ID',
    `created_at`        DATETIME DEFAULT CURRENT_TIMESTAMP,
    `updated_at`        DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_ref_tenant`  (`tenant_id`),
    INDEX `idx_ref_payment` (`payment_id`),
    INDEX `idx_ref_status`  (`status`),
    INDEX `idx_ref_gateway` (`gateway_refund_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
