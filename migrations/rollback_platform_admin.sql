-- Rollback: Remove platform admin flag from saas_users
-- Run against hoaph_saas_db

DROP INDEX idx_su_platform ON saas_users;
ALTER TABLE saas_users DROP COLUMN is_platform_admin;
