-- Migration 024: Per-product receipt type (OR vs AR)
--
-- Adds a `receipt_type` column to products_services so each billable item
-- can specify whether collected payments produce an Official Receipt (OR)
-- or an Acknowledgement Receipt (AR).
--
-- Background
-- ----------
-- Until now, get_receipt_type_for_payment() in app/php/database.php picked
-- AR vs OR purely by substring-matching "bond" in the payment_type string.
-- That hardcodes the policy: refundable bonds → AR, everything else → OR.
--
-- Real-world Philippine HOAs need finer control. For example:
--   • Car Stickers      → AR (acknowledged collection, not yet revenue)
--   • Monthly Dues      → OR (immediate revenue)
--   • Refundable Bond   → AR (held for the homeowner)
--   • Non-refundable    → OR (true revenue for the HOA)
--
-- This column is the single source of truth. The runtime helper now does:
--   1. Look up products_services by code (case-insensitive)
--   2. Return its receipt_type
--   3. Fall back to the legacy "bond → AR" substring rule
--
-- Idempotent: ADD COLUMN IF NOT EXISTS is not portable across MySQL <8.0.29,
-- so the runner-friendly pattern is to guard with an information_schema check
-- in PHP. For raw SQL execution this assumes a single-shot apply.

ALTER TABLE products_services
    ADD COLUMN receipt_type ENUM('OR', 'AR') NOT NULL DEFAULT 'OR'
    COMMENT 'Receipt type produced by payments tied to this product. OR=Official Receipt (revenue), AR=Acknowledgement Receipt (held funds).'
    AFTER gl_account;

-- Backfill known system products with the customer-confirmed defaults.
UPDATE products_services SET receipt_type = 'AR'
    WHERE code IN ('CAR_STICKER', 'BOND_INTERIOR', 'BOND_EXTERIOR');

UPDATE products_services SET receipt_type = 'OR'
    WHERE code IN ('MONTHLY_DUES', 'MEMBERSHIP_FEE', 'BOND_NR_INTERIOR', 'BOND_NR_EXTERIOR');

CREATE INDEX idx_ps_receipt_type ON products_services (receipt_type);
