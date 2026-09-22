-- Migration: 043_officer_password_reset
-- Database:  Tenant DB (hoaph_{slug}) — run per-tenant.
-- Purpose:   Columns for officer forgot-password OTP (hashed code + expiry).
-- Date:      2026-09-20

DELIMITER $$
DROP PROCEDURE IF EXISTS _mk_password_reset_cols $$
CREATE PROCEDURE _mk_password_reset_cols()
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'password_reset_hash'
    ) THEN
        ALTER TABLE users
            ADD COLUMN password_reset_hash VARCHAR(255) NULL DEFAULT NULL
            AFTER otp_expires_at;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'users'
          AND COLUMN_NAME = 'password_reset_expires_at'
    ) THEN
        ALTER TABLE users
            ADD COLUMN password_reset_expires_at DATETIME NULL DEFAULT NULL
            AFTER password_reset_hash;
    END IF;
END $$
DELIMITER ;

CALL _mk_password_reset_cols();
DROP PROCEDURE IF EXISTS _mk_password_reset_cols;
