-- Migration: 041_invoice_payments_unique
-- Database:  Tenant DB (hoaph_{slug}) — run per-tenant.
-- Purpose:   Enforce one link row per (invoice_id, payment_id). Matches test
--            bootstrap UNIQUE KEY idx_ip_inv_pay. Dedupes soft duplicates first
--            (keeps lowest id) so ALTER is safe on live tenants.
-- Date:      2026-09-14

-- Drop duplicate links (same invoice+payment), keep the earliest id.
DELETE ip1 FROM invoice_payments ip1
INNER JOIN invoice_payments ip2
  ON ip1.invoice_id = ip2.invoice_id
 AND ip1.payment_id = ip2.payment_id
 AND ip1.id > ip2.id;

-- Add UNIQUE if missing (MySQL 8-safe via information_schema check procedure).
DELIMITER $$
DROP PROCEDURE IF EXISTS _mk_uq_ip_inv_pay $$
CREATE PROCEDURE _mk_uq_ip_inv_pay()
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'invoice_payments'
          AND INDEX_NAME = 'idx_ip_inv_pay'
    ) THEN
        ALTER TABLE invoice_payments
            ADD UNIQUE KEY idx_ip_inv_pay (invoice_id, payment_id);
    END IF;
END $$
DELIMITER ;

CALL _mk_uq_ip_inv_pay();
DROP PROCEDURE IF EXISTS _mk_uq_ip_inv_pay;
