-- Rollback: 005_performance_indexes
-- Removes all indexes added by 005_performance_indexes.sql.
-- Note: Dropping an index that doesn't exist causes an error in MySQL < 8.0.
-- On MySQL 8.0+, use DROP INDEX IF EXISTS is supported.

-- properties
ALTER TABLE properties DROP INDEX IF EXISTS idx_prop_status;
ALTER TABLE properties DROP INDEX IF EXISTS idx_prop_consolidated;
ALTER TABLE properties DROP INDEX IF EXISTS idx_prop_block_lot;

-- payments
ALTER TABLE payments DROP INDEX IF EXISTS idx_pay_date_prop;
ALTER TABLE payments DROP INDEX IF EXISTS idx_pay_status;
ALTER TABLE payments DROP INDEX IF EXISTS idx_pay_period;

-- arrears
ALTER TABLE arrears DROP INDEX IF EXISTS idx_arr_prop_status;
ALTER TABLE arrears DROP INDEX IF EXISTS idx_arr_period;
ALTER TABLE arrears DROP INDEX IF EXISTS idx_arr_source;

-- audit_log
ALTER TABLE audit_log DROP INDEX IF EXISTS idx_audit_date;
ALTER TABLE audit_log DROP INDEX IF EXISTS idx_audit_user_action;

-- maintenance_requests
ALTER TABLE maintenance_requests DROP INDEX IF EXISTS idx_maint_status_priority;
ALTER TABLE maintenance_requests DROP INDEX IF EXISTS idx_maint_prop;

-- bookings
ALTER TABLE bookings DROP INDEX IF EXISTS idx_book_dates;
ALTER TABLE bookings DROP INDEX IF EXISTS idx_book_facility_status;

-- concerns
ALTER TABLE concerns DROP INDEX IF EXISTS idx_concern_status;
ALTER TABLE concerns DROP INDEX IF EXISTS idx_concern_prop;

-- violations
ALTER TABLE violations DROP INDEX IF EXISTS idx_viol_prop;
ALTER TABLE violations DROP INDEX IF EXISTS idx_viol_status;

-- expenses
ALTER TABLE expenses DROP INDEX IF EXISTS idx_exp_date;
ALTER TABLE expenses DROP INDEX IF EXISTS idx_exp_category;

-- journal_entries
ALTER TABLE journal_entries DROP INDEX IF EXISTS idx_je_date;
ALTER TABLE journal_entries DROP INDEX IF EXISTS idx_je_status;
