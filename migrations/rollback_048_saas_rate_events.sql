-- ============================================================
-- Rollback of 048_saas_rate_events.sql (HOAPH-18)
-- Database: hoaph_saas_db (platform). Idempotent.
--
-- Restore the previous code first. The table only holds short-lived rate-limit
-- counters (events older than 2 days are pruned), so dropping it loses nothing
-- that matters.
-- ============================================================

DROP TABLE IF EXISTS saas_rate_events;
