-- rollback_030_audit_log_hash_chain.sql
-- Reverts H3 audit hash chain. Drops the chain columns + index and
-- removes the feature flag. Existing audit rows are preserved.
-- MySQL 8 compatible (no "DROP COLUMN IF EXISTS").

DROP PROCEDURE IF EXISTS _drop_audit_chain_cols;
DELIMITER //
CREATE PROCEDURE _drop_audit_chain_cols()
BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.statistics
               WHERE table_schema = DATABASE()
                 AND table_name = 'audit_log'
                 AND index_name = 'idx_audit_row_hash') THEN
        ALTER TABLE audit_log DROP INDEX idx_audit_row_hash;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = DATABASE()
                 AND table_name = 'audit_log'
                 AND column_name = 'row_hash') THEN
        ALTER TABLE audit_log DROP COLUMN row_hash;
    END IF;
    IF EXISTS (SELECT 1 FROM information_schema.columns
               WHERE table_schema = DATABASE()
                 AND table_name = 'audit_log'
                 AND column_name = 'prev_hash') THEN
        ALTER TABLE audit_log DROP COLUMN prev_hash;
    END IF;
END//
DELIMITER ;
CALL _drop_audit_chain_cols();
DROP PROCEDURE IF EXISTS _drop_audit_chain_cols;

DELETE FROM `settings` WHERE `setting_key` = 'mod_audit_chain_enabled';

DROP PROCEDURE IF EXISTS _backfill_audit_chain;
