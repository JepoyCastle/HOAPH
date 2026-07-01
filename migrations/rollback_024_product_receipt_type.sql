-- Rollback for migration 024: Per-product receipt type
--
-- Drops the receipt_type column from products_services. Existing payments
-- already have a `receipt_type` value (it lives on the payments table itself
-- and is set at INSERT time), so dropping this column does NOT affect any
-- historical receipt data.

DROP INDEX idx_ps_receipt_type ON products_services;

ALTER TABLE products_services
    DROP COLUMN receipt_type;
