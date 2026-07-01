-- Migration 029: Maintenance → Expense + Journal Entry auto-post (M5)
-- Adds linked_expense_id audit FK on maintenance_requests so completing a
-- ticket can atomically create an expense + JE without double-posting on
-- subsequent saves.

SET @col_exists := (
  SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'maintenance_requests'
    AND COLUMN_NAME = 'linked_expense_id'
);
SET @sql := IF(@col_exists = 0,
  'ALTER TABLE maintenance_requests
     ADD COLUMN linked_expense_id INT NULL DEFAULT NULL
       COMMENT ''FK to expenses.id when actual_cost was auto-posted on completion'',
     ADD INDEX idx_mr_expense (linked_expense_id)',
  'SELECT 1');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

INSERT IGNORE INTO schema_migrations (migration, checksum, applied_at) VALUES ('029_maintenance_expense_link', SHA2('029_maintenance_expense_link', 256), NOW());
