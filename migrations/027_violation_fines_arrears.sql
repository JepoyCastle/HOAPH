-- Migration 027: Violation → Fine → Arrears auto-post (M4)
-- Adds source_fine_id column to arrears so fine-arrears can be linked back to fines.
-- Also widens arrears.status from ENUM('paid','unpaid','voided') to VARCHAR(20)
-- so 'partial', 'cancelled', 'waived', 'writeoff' values used by the calculation
-- engine no longer error out (Boy Scout — drift fix).
-- Also ensures source_arrear_id exists (some legacy tenants are missing it).

-- 1. Ensure source_arrear_id column exists on arrears (idempotent)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'source_arrear_id'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE arrears ADD COLUMN source_arrear_id INT NULL DEFAULT NULL,
                       ADD INDEX idx_arr_source_arrear (source_arrear_id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 2. Add source_fine_id (FK to fines)
SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'source_fine_id'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE arrears
     ADD COLUMN source_fine_id INT NULL DEFAULT NULL
       COMMENT ''FK to fines.id when this arrear was auto-posted from a violation fine'',
     ADD INDEX idx_arr_source_fine (source_fine_id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- 3. Widen arrears.status to VARCHAR(20) if it is still an ENUM
SET @col_type := (
  SELECT COLUMN_TYPE FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'arrears'
    AND COLUMN_NAME = 'status'
);
SET @sql := IF(@col_type LIKE 'enum%',
  'ALTER TABLE arrears MODIFY COLUMN status VARCHAR(20) NOT NULL DEFAULT ''unpaid''',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

INSERT IGNORE INTO schema_migrations (migration, checksum, applied_at) VALUES ('027_violation_fines_arrears', SHA2('027_violation_fines_arrears', 256), NOW());
