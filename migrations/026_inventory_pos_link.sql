-- Migration 026: Inventory ↔ Products/Services link for POS deduction (M1)
-- Idempotent: adds nullable inventory_item_id FK on products_services.

SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'products_services'
    AND COLUMN_NAME = 'inventory_item_id'
);

SET @sql := IF(@col_exists = 0,
  'ALTER TABLE products_services
     ADD COLUMN inventory_item_id INT NULL DEFAULT NULL
       COMMENT ''FK to inventory.id; when set, sale of this product decrements inventory.quantity'' AFTER gl_account,
     ADD INDEX idx_ps_inventory (inventory_item_id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

INSERT IGNORE INTO schema_migrations (migration, checksum, applied_at) VALUES ('026_inventory_pos_link', SHA2('026_inventory_pos_link', 256), NOW());
