-- rollback_032_event_log_actor_user_id_signed.sql
-- Reverts actor_user_id back to UNSIGNED. Only run this if also rolling
-- back migration 032. Will fail if any negative values exist in the column.

ALTER TABLE event_log
    MODIFY COLUMN actor_user_id INT UNSIGNED NULL;
