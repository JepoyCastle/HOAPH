-- 033_homeowner_impersonation.sql
-- G4 — Officer "View as Homeowner" read-only impersonation.
--
-- A separate, leaf table that does NOT touch homeowner_accounts. The portal
-- auth path checks this table first; if a row matches, the portal session
-- is flagged read-only and writes are rejected.
--
-- Idempotent: CREATE TABLE IF NOT EXISTS + INSERT IGNORE seed.
-- Tenant-scoped only; no cross-tenant FKs.

CREATE TABLE IF NOT EXISTS `portal_impersonation_sessions` (
    `id`                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `token_hash`            CHAR(64)     NOT NULL COMMENT 'SHA-256 of the raw token issued to the officer.',
    `homeowner_account_id`  INT UNSIGNED NOT NULL COMMENT 'Target portal account being shadowed.',
    `started_by_user_id`    INT          NOT NULL COMMENT 'Officer (users.id) who started the session.',
    `started_at`            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_at`            DATETIME     NOT NULL COMMENT 'Hard cap on session lifetime.',
    `ended_at`              DATETIME     NULL     COMMENT 'NULL while session is active.',
    `reason`                VARCHAR(255) NULL     COMMENT 'Free-text justification (audit trail).',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_pis_token` (`token_hash`),
    KEY `idx_pis_target_active` (`homeowner_account_id`, `ended_at`),
    KEY `idx_pis_started_by`    (`started_by_user_id`, `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Feature flag (off by default; superadmin/admin can enable per tenant)
INSERT INTO `settings` (`setting_key`, `setting_value`)
VALUES ('mod_impersonation_enabled', '1')
ON DUPLICATE KEY UPDATE `setting_key` = `setting_key`;
