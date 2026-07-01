-- Migration 028: Property transfer balance migration & audit FK (M6)
-- Adds:
--   * property_transfers.assumed_by_buyer  TINYINT(1) DEFAULT 0
--   * property_transfers.outstanding_at_transfer DECIMAL(12,2) NULL (audit snapshot)
--   * arrears.transfer_id INT NULL (audit FK back to property_transfers)
-- Setting `mod_transfer_require_settlement` is read at runtime; default '1' (block transfers with balance).

-- 1. assumed_by_buyer
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'property_transfers'
    AND COLUMN_NAME = 'assumed_by_buyer'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE property_transfers
     ADD COLUMN assumed_by_buyer TINYINT(1) NOT NULL DEFAULT 0
       COMMENT ''When 1, buyer assumes outstanding HOA arrears (re-stamped via transfer_id)''',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. outstanding_at_transfer (audit snapshot)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'property_transfers'
    AND COLUMN_NAME = 'outstanding_at_transfer'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE property_transfers
     ADD COLUMN outstanding_at_transfer DECIMAL(12,2) NULL DEFAULT NULL
       COMMENT ''Snapshot of unpaid arrears total at transfer time (audit)''',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. arrears.transfer_id audit FK
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'transfer_id'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE arrears
     ADD COLUMN transfer_id INT NULL DEFAULT NULL
       COMMENT ''FK to property_transfers.id when this arrear was assumed by a buyer at transfer time'',
     ADD INDEX idx_arr_transfer (transfer_id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 4. Default the new policy setting to "1" so old tenants keep tighter behavior
INSERT INTO settings (setting_key, setting_value)
VALUES ('mod_transfer_require_settlement', '1')
ON DUPLICATE KEY UPDATE setting_key = setting_key;

INSERT IGNORE INTO schema_migrations (migration, checksum, applied_at) VALUES ('028_transfer_balance_migration', SHA2('028_transfer_balance_migration', 256), NOW());
