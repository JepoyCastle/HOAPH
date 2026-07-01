-- 032_event_log_actor_user_id_signed.sql
-- H1 Flag #3: change event_log.actor_user_id from INT UNSIGNED NULL
-- to INT NULL (signed) so negative test/edge values don't throw
-- SQLSTATE[22003] Out of range errors.
--
-- This is a no-op for all existing rows (no value will overflow INT signed).
-- Idempotent: safe to re-run (MODIFY COLUMN on an already-signed INT is
-- a no-op on MySQL 8).

ALTER TABLE event_log
    MODIFY COLUMN actor_user_id INT NULL COMMENT 'Authenticated user id; NULL for system events.';
