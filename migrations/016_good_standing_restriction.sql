-- Migration 016: Good Standing Restriction for Products & Variants
-- Adds requires_good_standing flag to products_services and product_variants
--
-- products_services: TINYINT(1) NOT NULL DEFAULT 0
--   0 = anyone can purchase, 1 = only good-standing homeowners
--
-- product_variants: TINYINT(1) DEFAULT NULL (three-state)
--   NULL = inherit from parent product
--   0    = anyone can purchase (override parent)
--   1    = only good-standing (override parent)

ALTER TABLE products_services
    ADD COLUMN requires_good_standing TINYINT(1) NOT NULL DEFAULT 0
    AFTER has_variants;

ALTER TABLE product_variants
    ADD COLUMN requires_good_standing TINYINT(1) DEFAULT NULL
    AFTER status;
