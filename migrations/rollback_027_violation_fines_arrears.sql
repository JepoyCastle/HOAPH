-- Rollback for migration 027
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'source_fine_id'
);

SET @sql := IF(@col_exists = 1,
  'ALTER TABLE arrears
     DROP INDEX idx_arr_source_fine,
     DROP COLUMN source_fine_id',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

DELETE FROM schema_migrations WHERE version = '027_violation_fines_arrears';
