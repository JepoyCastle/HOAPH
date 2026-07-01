-- Rollback for migration 029
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'maintenance_requests'
    AND COLUMN_NAME = 'linked_expense_id'
);
SET @sql := IF(@col_exists = 1,
  'ALTER TABLE maintenance_requests
     DROP INDEX idx_mr_expense,
     DROP COLUMN linked_expense_id',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

DELETE FROM schema_migrations WHERE version = '029_maintenance_expense_link';
