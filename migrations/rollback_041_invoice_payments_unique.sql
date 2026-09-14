-- Rollback: 041_invoice_payments_unique
-- Removes UNIQUE KEY idx_ip_inv_pay from invoice_payments (keeps non-unique indexes).

DELIMITER $$
DROP PROCEDURE IF EXISTS _drop_uq_ip_inv_pay $$
CREATE PROCEDURE _drop_uq_ip_inv_pay()
BEGIN
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
    IF EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'invoice_payments'
          AND INDEX_NAME = 'idx_ip_inv_pay'
    ) THEN
        ALTER TABLE invoice_payments DROP INDEX idx_ip_inv_pay;
    END IF;
END $$
DELIMITER ;

CALL _drop_uq_ip_inv_pay();
DROP PROCEDURE IF EXISTS _drop_uq_ip_inv_pay;
