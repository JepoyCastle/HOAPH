-- Rollback: 015_product_variants
-- Run this to undo the product_variants migration if needed.

-- Remove seeded variants
DELETE FROM product_variants WHERE code IN ('CAR_STICKER_4WHEEL', 'CAR_STICKER_2WHEEL');

-- Remove seeded product
DELETE FROM products_services WHERE code = 'CAR_STICKER';

-- Drop the table
DROP TABLE IF EXISTS product_variants;

-- Remove the has_variants column
ALTER TABLE products_services DROP COLUMN IF EXISTS has_variants;
