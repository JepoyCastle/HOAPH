-- Migration: 038_performance_indexes
-- Database:  Tenant DB (hoaph_{slug}) — run per-tenant.
-- Purpose:   SUPERSEDES the broken 005_performance_indexes.sql. That migration
--            used `ADD INDEX IF NOT EXISTS` (MariaDB-only syntax — invalid on
--            MySQL 8, so it errored on the first statement and created NOTHING)
--            and referenced columns that don't exist (block_number/lot_number,
--            payments.status, payments/arrears.billing_period, audit_log.action_type,
--            bookings.start_date/end_date).
--
--            This version is idempotent on MySQL 8 via a helper procedure that
--            (a) skips an index that already exists and (b) tolerates a column
--            that is absent on older-schema tenants (CONTINUE HANDLER), so it is
--            always safe to re-run.
--
--            NOTE: For tenants whose `properties.status` is a TEXT column, the
--            status index needs a prefix length; that (and full multi-tenant
--            provisioning) is handled by scripts/apply_perf_indexes.php.
-- Date:      2026-07-01

DELIMITER $$
DROP PROCEDURE IF EXISTS _mk_idx $$
CREATE PROCEDURE _mk_idx(IN p_tbl VARCHAR(64), IN p_idx VARCHAR(64), IN p_cols VARCHAR(255))
BEGIN
    -- Swallow "duplicate key name" / "unknown column" so one bad line on an
    -- older-schema tenant never aborts the rest of the migration.
    DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = p_tbl AND INDEX_NAME = p_idx
    ) THEN
        SET @sql = CONCAT('ALTER TABLE `', p_tbl, '` ADD INDEX `', p_idx, '` (', p_cols, ')');
        PREPARE st FROM @sql; EXECUTE st; DEALLOCATE PREPARE st;
    END IF;
END $$
DELIMITER ;

CALL _mk_idx('properties', 'idx_prop_status',            '`status`(32)');
CALL _mk_idx('properties', 'idx_prop_consolidated',      '`consolidated_with_id`');
CALL _mk_idx('properties', 'idx_prop_block_lot',         '`block`,`lot`');
CALL _mk_idx('payments',   'idx_pay_date_prop',          '`payment_date`,`property_id`');
CALL _mk_idx('payments',   'idx_pay_type',               '`payment_type`');
CALL _mk_idx('payments',   'idx_pay_due',                '`due_date_year`,`due_date_month`');
CALL _mk_idx('arrears',    'idx_arr_prop_status',        '`property_id`,`status`');
CALL _mk_idx('arrears',    'idx_arr_prop_type_status',   '`property_id`,`type`,`status`');
CALL _mk_idx('arrears',    'idx_arr_period',             '`year`,`month`');
CALL _mk_idx('arrears',    'idx_arr_source',             '`source_arrear_id`');
CALL _mk_idx('audit_log',  'idx_audit_date',             '`created_at`');
CALL _mk_idx('audit_log',  'idx_audit_user_action',      '`user_id`,`action`');
CALL _mk_idx('maintenance_requests', 'idx_maint_status_priority', '`status`,`priority`');
CALL _mk_idx('maintenance_requests', 'idx_maint_prop',   '`property_id`');
CALL _mk_idx('bookings',   'idx_book_time',              '`start_time`,`end_time`');
CALL _mk_idx('bookings',   'idx_book_facility_status',   '`facility_id`,`status`');
CALL _mk_idx('bookings',   'idx_book_amenity_time',      '`amenity`,`start_time`');
CALL _mk_idx('concerns',   'idx_concern_status',         '`status`');
CALL _mk_idx('concerns',   'idx_concern_prop',           '`property_id`');
CALL _mk_idx('violations', 'idx_viol_prop',              '`property_id`');
CALL _mk_idx('violations', 'idx_viol_status',            '`status`');
CALL _mk_idx('expenses',   'idx_exp_date',               '`expense_date`');
CALL _mk_idx('expenses',   'idx_exp_category',           '`category`');
CALL _mk_idx('journal_entries', 'idx_je_date',           '`entry_date`');
CALL _mk_idx('journal_entries', 'idx_je_status',         '`status`');

DROP PROCEDURE _mk_idx;
