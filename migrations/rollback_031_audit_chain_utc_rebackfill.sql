-- rollback_031_audit_chain_utc_rebackfill.sql
-- Re-run the original Asia/Manila backfill (migration 030's procedure).
-- In practice rolling back this migration is rarely useful since the
-- PHP helper already pins UTC. Only do this if also rolling back 030.

SET time_zone = 'Asia/Manila';

UPDATE audit_log SET prev_hash = NULL, row_hash = NULL;

DROP PROCEDURE IF EXISTS _rollback_rebackfill_manila;
DELIMITER //
CREATE PROCEDURE _rollback_rebackfill_manila()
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
        FROM audit_log ORDER BY id ASC;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    SET v_prev = REPEAT('0', 64);

    OPEN cur;
    read_loop: LOOP
        FETCH cur INTO v_id, v_user_id, v_action, v_details, v_created_at;
        IF done = 1 THEN LEAVE read_loop; END IF;

        SET v_canon = CONCAT_WS('|',
            v_prev, v_id, v_user_id, v_action, v_details,
            DATE_FORMAT(v_created_at, '%Y-%m-%d %H:%i:%s')
        );
        UPDATE audit_log SET prev_hash = v_prev, row_hash = SHA2(v_canon, 256) WHERE id = v_id;
        SET v_prev = SHA2(v_canon, 256);
    END LOOP;
    CLOSE cur;
END//
DELIMITER ;

CALL _rollback_rebackfill_manila();
DROP PROCEDURE IF EXISTS _rollback_rebackfill_manila;
