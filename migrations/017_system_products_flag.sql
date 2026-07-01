-- Migration 017: Mark mandatory products as system items
--
-- Adds an is_system flag to products_services so the UI can render an
-- explicit "System" pill, the API can guard delete/deactivate from a
-- single source of truth, and future protected codes can be marked
-- without a code change.
--
-- Backfills the 7 mandatory codes that the application has always
-- treated as protected via the PROTECTED_PRODUCT_CODES PHP constant.

ALTER TABLE products_services
    ADD COLUMN is_system TINYINT(1) NOT NULL DEFAULT 0
    COMMENT '1 = system-required item, cannot be deleted; seeded on every new HOA instance.'
    AFTER status;

UPDATE products_services
SET is_system = 1
WHERE code IN (
    'MONTHLY_DUES',
    'MEMBERSHIP_FEE',
    'BOND_INTERIOR',
    'BOND_EXTERIOR',
    'BOND_NR_INTERIOR',
    'BOND_NR_EXTERIOR',
    'CAR_STICKER'
);

CREATE INDEX idx_ps_is_system ON products_services (is_system);
