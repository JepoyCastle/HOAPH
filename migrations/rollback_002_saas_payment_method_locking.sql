-- Rollback: saas_payment_method_locking
-- Run this to undo the migration if needed

ALTER TABLE saas_tenants DROP COLUMN IF EXISTS `gateway_customer_id`;
ALTER TABLE saas_payment_methods DROP COLUMN IF EXISTS `is_locked`;
ALTER TABLE saas_subscriptions DROP COLUMN IF EXISTS `payment_method_id`;
DROP INDEX IF EXISTS `idx_sub_pm` ON saas_subscriptions;
