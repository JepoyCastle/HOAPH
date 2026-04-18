-- Migration: 004_schema_migrations
-- Database:  Both saas (hoaph_saas_db) AND each tenant DB
-- Purpose:   Installs the schema_migrations tracker table so that the
--            migration runner can track which migrations have been applied.
--            Run this manually once on each target database before using runner.php.
-- Date:      2026-04-18

CREATE TABLE IF NOT EXISTS schema_migrations (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    migration   VARCHAR(255) NOT NULL UNIQUE        COMMENT 'Filename of the migration (without path)',
    applied_at  DATETIME DEFAULT CURRENT_TIMESTAMP  COMMENT 'When it was applied',
    checksum    CHAR(64) NOT NULL                   COMMENT 'SHA-256 of the migration file at apply-time'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Record this bootstrap migration as already applied so the runner skips it
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('004_schema_migrations.sql', SHA2('004_schema_migrations', 256));
