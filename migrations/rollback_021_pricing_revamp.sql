-- Rollback 021: Pricing revamp.
-- Reverts every tenant/subscription to the legacy 'standard' plan and drops the credit columns.

UPDATE saas_tenants     SET plan = 'standard' WHERE plan = 'community';
UPDATE saas_subscriptions SET plan = 'standard' WHERE plan = 'community';

ALTER TABLE saas_tenants
  MODIFY COLUMN plan ENUM('trial','standard','professional','enterprise')
  NOT NULL DEFAULT 'standard',
  DROP COLUMN migration_credit_months,
  DROP COLUMN migration_credit_used_at;

ALTER TABLE saas_subscriptions
  MODIFY COLUMN plan ENUM('trial','standard','professional','enterprise')
  NOT NULL DEFAULT 'standard';

DELETE FROM schema_migrations WHERE filename = '021_pricing_revamp.sql';
