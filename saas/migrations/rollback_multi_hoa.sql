-- Rollback: Multi-HOA support
-- Run only to undo add_multi_hoa.sql

ALTER TABLE saas_subscriptions DROP COLUMN IF EXISTS max_linked_hoas;
ALTER TABLE saas_tenants DROP INDEX IF EXISTS idx_tenant_parent;
ALTER TABLE saas_tenants DROP COLUMN IF EXISTS is_child_hoa;
ALTER TABLE saas_tenants DROP COLUMN IF EXISTS parent_tenant_id;
