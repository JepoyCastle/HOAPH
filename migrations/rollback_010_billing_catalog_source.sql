-- Rollback: 010_billing_catalog_source
--
-- This rollback is NON-DESTRUCTIVE. The products_services rows created by the
-- forward migration are NOT deleted because:
--   1. They may have been manually edited by the admin after migration.
--   2. They may be referenced by invoice_items or discount_rules.
--   3. The forward migration used ON DUPLICATE KEY UPDATE, so the rows may
--      have existed before the migration.
--
-- To fully revert: roll back the backend PHP code so billing functions read
-- from the settings table again (the settings rows are never deleted).
--
-- If you truly need to remove the seeded products (destructive):
--   DELETE FROM products_services WHERE code IN
--     ('MONTHLY_DUES','MEMBERSHIP_FEE','BOND_NR_INTERIOR','BOND_NR_EXTERIOR');

SELECT 'Rollback 010: No destructive DB changes. Revert PHP code to restore settings-based billing reads.' AS info;
