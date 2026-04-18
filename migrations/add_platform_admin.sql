-- Migration: Add platform admin flag to saas_users
-- Run against hoaph_saas_db
-- Date: 2026-04-17

ALTER TABLE saas_users
    ADD COLUMN is_platform_admin TINYINT(1) NOT NULL DEFAULT 0 AFTER role;

CREATE INDEX idx_su_platform ON saas_users (is_platform_admin);
