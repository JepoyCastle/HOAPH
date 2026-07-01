-- 030_audit_log_hash_chain.sql
-- H3: Tamper-evident audit log via SHA-256 hash chain.
--
-- Adds prev_hash + row_hash columns to audit_log. Backfill computes the
-- chain over existing rows in id order. New inserts must go through
-- audit_chain_insert() in app/php/audit_chain.php which sets row_hash
-- inside a serialized transaction.
--
-- Idempotent: safe to re-run. No data loss.
-- MySQL 8 compatible (does NOT use MariaDB-only "ADD COLUMN IF NOT EXISTS").

-- ── 1. Schema additions (conditional via stored procedure) ──────────────
DROP PROCEDURE IF EXISTS _add_audit_chain_cols;
DELIMITER //
CREATE PROCEDURE _add_audit_chain_cols()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = DATABASE()
                     AND table_name = 'audit_log'
                     AND column_name = 'prev_hash') THEN
        ALTER TABLE audit_log ADD COLUMN prev_hash CHAR(64) NULL AFTER created_at;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.columns
                   WHERE table_schema = DATABASE()
                     AND table_name = 'audit_log'
                     AND column_name = 'row_hash') THEN
        ALTER TABLE audit_log ADD COLUMN row_hash CHAR(64) NULL AFTER prev_hash;
    END IF;
    IF NOT EXISTS (SELECT 1 FROM information_schema.statistics
                   WHERE table_schema = DATABASE()
                     AND table_name = 'audit_log'
                     AND index_name = 'idx_audit_row_hash') THEN
        ALTER TABLE audit_log ADD INDEX idx_audit_row_hash (row_hash);
    END IF;
END//
DELIMITER ;
CALL _add_audit_chain_cols();
DROP PROCEDURE IF EXISTS _add_audit_chain_cols;

-- ── 2. Backfill existing rows in id order ───────────────────────────────
-- Genesis prev_hash = 64 zeros. Canonical form mirrors PHP helper:
--   SHA2(prev_hash || '|' || id || '|' || user_id || '|' || action ||
--        '|' || IFNULL(details,'') || '|' || created_at, 256)
--
-- Only rows with row_hash IS NULL are touched, so re-running this
-- migration is a no-op once chained.

DROP PROCEDURE IF EXISTS _backfill_audit_chain;
DELIMITER //
CREATE PROCEDURE _backfill_audit_chain()
BEGIN
    DECLARE done INT DEFAULT 0;
    DECLARE v_id BIGINT;
    DECLARE v_user_id INT;
    DECLARE v_action VARCHAR(255);
    DECLARE v_details TEXT;
    DECLARE v_created_at DATETIME;
    DECLARE v_prev CHAR(64);
    DECLARE v_canon TEXT;

    DECLARE cur CURSOR FOR
        SELECT id, user_id, action, IFNULL(details,''), created_at
        FROM audit_log
        WHERE row_hash IS NULL
        ORDER BY id ASC;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    -- Seed prev_hash from the chain tail (or genesis if none yet).
    SELECT IFNULL(
        (SELECT row_hash FROM audit_log
         WHERE row_hash IS NOT NULL
         ORDER BY id DESC LIMIT 1),
        REPEAT('0', 64)
    ) INTO v_prev;

    OPEN cur;
    read_loop: LOOP
        FETCH cur INTO v_id, v_user_id, v_action, v_details, v_created_at;
        IF done = 1 THEN LEAVE read_loop; END IF;

        SET v_canon = CONCAT_WS('|',
            v_prev, v_id, v_user_id, v_action, v_details,
            DATE_FORMAT(v_created_at, '%Y-%m-%d %H:%i:%s')
        );
        UPDATE audit_log
            SET prev_hash = v_prev,
                row_hash  = SHA2(v_canon, 256)
            WHERE id = v_id;
        SET v_prev = SHA2(v_canon, 256);
    END LOOP;
    CLOSE cur;
END//
DELIMITER ;

CALL _backfill_audit_chain();
DROP PROCEDURE IF EXISTS _backfill_audit_chain;

-- ── 3. Feature flag (off by default; service layer also checks) ─────────
INSERT INTO `settings` (`setting_key`, `setting_value`)
VALUES ('mod_audit_chain_enabled', '1')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
