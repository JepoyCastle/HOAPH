-- Rollback: Remove platform_admin_username column
-- Run against: hoaph_saas_db

ALTER TABLE saas_users DROP INDEX idx_su_pa_username;
ALTER TABLE saas_users DROP COLUMN platform_admin_username;
