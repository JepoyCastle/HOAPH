-- Rollback for migration 026
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'products_services'
    AND COLUMN_NAME = 'inventory_item_id'
);

SET @sql := IF(@col_exists = 1,
  'ALTER TABLE products_services
     DROP INDEX idx_ps_inventory,
     DROP COLUMN inventory_item_id',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

DELETE FROM schema_migrations WHERE version = '026_inventory_pos_link';
