-- Rollback: SaaS Billing Schema
-- Run this to undo the billing migration

DROP TABLE IF EXISTS saas_webhook_events;
DROP TABLE IF EXISTS saas_payment_methods;
DROP TABLE IF EXISTS saas_payments;
DROP TABLE IF EXISTS saas_invoices;
DROP TABLE IF EXISTS saas_subscriptions;

-- Revert plan enum (add 'basic' back, rename 'standard' back to 'basic')
-- Note: Only run this if you need to fully revert.
-- UPDATE saas_tenants SET plan = 'basic' WHERE plan = 'standard';
-- ALTER TABLE saas_tenants
--     MODIFY COLUMN `plan` ENUM('trial','basic','professional','enterprise')
--     COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'trial';
