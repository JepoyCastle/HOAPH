-- ============================================================
-- Request-rate events for abuse limits (HOAPH-18)
-- Database: hoaph_saas_db  (PLATFORM database only; the file name contains
--           "saas_" so scripts/apply_pending_migrations.sh skips tenant DBs)
--
-- One row per allowed request to a rate-limited public action (resend verification,
-- registration). The limiter counts rows in a sliding window and refuses when the
-- limit is reached.
--
-- PRIVACY: subject_hash is an HMAC-SHA256 keyed with a server secret
-- (config key rate_limit_secret, falling back to a key derived from existing
-- secrets). Raw email addresses and IP addresses are never stored here, and the
-- hashes cannot be reversed by guessing addresses without the key.
--
-- All time comparisons are done in SQL (NOW()), so the limiter cannot disagree with
-- PHP's Asia/Manila time zone.
--
-- Idempotent (CREATE TABLE IF NOT EXISTS). Apply BEFORE deploying the code that
-- uses it; the limiter fails OPEN (allows the request and logs) if the table is
-- missing, so a late migration never blocks sign-ups.
-- Rollback: rollback_048_saas_rate_events.sql
-- ============================================================

CREATE TABLE IF NOT EXISTS saas_rate_events (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    action        VARCHAR(32)  NOT NULL,
    subject_hash  CHAR(64)     NOT NULL COMMENT 'HMAC-SHA256 of action|ip or action|email; raw values are never stored',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_sre_lookup  (action, subject_hash, created_at),
    KEY idx_sre_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
