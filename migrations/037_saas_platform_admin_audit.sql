-- Migration: 037_saas_platform_admin_audit
-- Database:  hoaph_saas_db (control DB only — runner auto-skips files matching *saas_*)
-- Purpose:   Add platform-admin action audit log + per-tenant admin notes/tags
--            for the revamped admin.hoaph.site portal.
-- Date:      2026-05-14

-- 1. Per-tenant operator notes & tags ----------------------------------------
ALTER TABLE saas_tenants
    ADD COLUMN IF NOT EXISTS admin_notes TEXT NULL
        COMMENT 'Free-form notes by platform admins (not visible to tenant)',
    ADD COLUMN IF NOT EXISTS admin_tags VARCHAR(255) NULL
        COMMENT 'Comma-separated tags (e.g. vip,beta,churn-risk)';

-- 2. Audit log of platform-admin actions -------------------------------------
CREATE TABLE IF NOT EXISTS saas_platform_admin_actions (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    admin_id     INT NOT NULL                 COMMENT 'saas_users.id of acting platform admin',
    admin_name   VARCHAR(200) NOT NULL        COMMENT 'Snapshot of full_name at action time',
    tenant_id    INT NULL                     COMMENT 'saas_tenants.id (NULL for global actions)',
    action       VARCHAR(64) NOT NULL         COMMENT 'e.g. suspend, activate, extend_trial, reset_password',
    target_type  VARCHAR(32) NOT NULL DEFAULT 'tenant'
                                              COMMENT 'tenant | user | platform_admin | system',
    target_id    INT NULL                     COMMENT 'ID of the affected entity if not the tenant itself',
    summary      VARCHAR(500) NULL            COMMENT 'Short human-readable description',
    payload      JSON NULL                    COMMENT 'Structured before/after data',
    ip_address   VARCHAR(45) NULL,
    user_agent   VARCHAR(255) NULL,
    created_at   DATETIME DEFAULT CURRENT_TIMESTAMP,
    KEY idx_paa_tenant (tenant_id, created_at),
    KEY idx_paa_admin  (admin_id, created_at),
    KEY idx_paa_action (action, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Track this migration ----------------------------------------------------
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('037_saas_platform_admin_audit.sql', SHA2('037_saas_platform_admin_audit', 256));
