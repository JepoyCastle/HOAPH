-- Rollback for migration 028

SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'transfer_id'
);
SET @sql := IF(@col_exists = 1,
  'ALTER TABLE arrears
     DROP INDEX idx_arr_transfer,
     DROP COLUMN transfer_id',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'property_transfers'
    AND COLUMN_NAME = 'outstanding_at_transfer'
);
SET @sql := IF(@col_exists = 1,
  'ALTER TABLE property_transfers DROP COLUMN outstanding_at_transfer',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'property_transfers'
    AND COLUMN_NAME = 'assumed_by_buyer'
);
SET @sql := IF(@col_exists = 1,
  'ALTER TABLE property_transfers DROP COLUMN assumed_by_buyer',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

DELETE FROM settings WHERE setting_key = 'mod_transfer_require_settlement';

DELETE FROM schema_migrations WHERE version = '028_transfer_balance_migration';
