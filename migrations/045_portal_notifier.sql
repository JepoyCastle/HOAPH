-- Migration: 045_portal_notifier
-- Database:  Tenant DB (hoaph_{slug}) — run per-tenant.
-- Purpose:   notification_log audit table + extended homeowner notify_* prefs.
-- Date:      2026-09-21

CREATE TABLE IF NOT EXISTS notification_log (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    account_id   INT NULL,
    property_id  INT NULL,
    pref_key     VARCHAR(40) NOT NULL,
    email        VARCHAR(255) NOT NULL,
    subject      VARCHAR(255) NOT NULL,
    status       ENUM('sent','skipped_optout','no_email','smtp_failed','error') NOT NULL,
    error_text   VARCHAR(500) NULL,
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_account (account_id),
    KEY idx_property (property_id),
    KEY idx_pref (pref_key),
    KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$
DROP PROCEDURE IF EXISTS _mk_portal_notify_cols $$
CREATE PROCEDURE _mk_portal_notify_cols()
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_stickers'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_stickers TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_concerns'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_concerns TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_invoices'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_invoices TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_construction'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_construction TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_bond_refunds'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_bond_refunds TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_discounts'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_discounts TINYINT(1) NOT NULL DEFAULT 1;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_property_transfer'
    ) THEN
        ALTER TABLE homeowner_accounts
            ADD COLUMN notify_property_transfer TINYINT(1) NOT NULL DEFAULT 1;
    END IF;
END $$
DELIMITER ;

CALL _mk_portal_notify_cols();
DROP PROCEDURE IF EXISTS _mk_portal_notify_cols;
