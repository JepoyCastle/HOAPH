-- 031_audit_chain_utc_rebackfill.sql
-- H3 follow-up: re-compute every audit_log row_hash using UTC timestamps
-- so the chain is timezone-independent.
--
-- Migration 030 backfill ran with whatever the DB session timezone was
-- (Asia/Manila on this server). The PHP helper now pins to UTC. This
-- migration resets all existing hashes and re-derives them in UTC so
-- verify_audit_chain.php (which also pins UTC) passes cleanly.
--
-- Safe to re-run: only rows where row_hash IS NOT NULL (or any row,
-- since we reset first) are touched. No data is lost.
-- Idempotent: if the chain is already in UTC form, hashes simply
-- recompute to the same values.

SET time_zone = '+00:00';

-- Reset all chain hashes so the backfill procedure starts fresh from genesis.
UPDATE audit_log SET prev_hash = NULL, row_hash = NULL;

-- Re-run backfill in UTC session.
DROP PROCEDURE IF EXISTS _rebackfill_audit_chain_utc;
DELIMITER //
CREATE PROCEDURE _rebackfill_audit_chain_utc()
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
        ORDER BY id ASC;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    SET v_prev = REPEAT('0', 64);  -- genesis

    OPEN cur;
    read_loop: LOOP
        FETCH cur INTO v_id, v_user_id, v_action, v_details, v_created_at;
        IF done = 1 THEN LEAVE read_loop; END IF;

        -- created_at is a TIMESTAMP column. With time_zone='+00:00' the
        -- DATE_FORMAT output matches what PHP's UTC-pinned helper reads.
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

CALL _rebackfill_audit_chain_utc();
DROP PROCEDURE IF EXISTS _rebackfill_audit_chain_utc;
