-- Rollback: 016_good_standing_restriction
-- Run this to undo the migration if needed

ALTER TABLE product_variants DROP COLUMN requires_good_standing;
ALTER TABLE products_services DROP COLUMN requires_good_standing;
