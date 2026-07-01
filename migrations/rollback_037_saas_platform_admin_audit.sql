-- Rollback: 037_saas_platform_admin_audit
-- Drops audit log and removes the saas_tenants admin_notes/admin_tags columns.

DROP TABLE IF EXISTS saas_platform_admin_actions;

ALTER TABLE saas_tenants
    DROP COLUMN IF EXISTS admin_notes,
    DROP COLUMN IF EXISTS admin_tags;

DELETE FROM schema_migrations WHERE migration = '037_saas_platform_admin_audit.sql';
