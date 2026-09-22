-- Rollback: 045_portal_notifier
-- Drops notification_log and extended notify_* preference columns.
-- Existing notification preference values are discarded.

DROP TABLE IF EXISTS notification_log;

DELIMITER $$
DROP PROCEDURE IF EXISTS _drop_portal_notify_cols $$
CREATE PROCEDURE _drop_portal_notify_cols()
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_stickers'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_stickers;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_concerns'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_concerns;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_invoices'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_invoices;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_construction'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_construction;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_bond_refunds'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_bond_refunds;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_discounts'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_discounts;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'homeowner_accounts'
          AND COLUMN_NAME = 'notify_property_transfer'
    ) THEN
        ALTER TABLE homeowner_accounts DROP COLUMN notify_property_transfer;
    END IF;
END $$
DELIMITER ;

CALL _drop_portal_notify_cols();
DROP PROCEDURE IF EXISTS _drop_portal_notify_cols;
