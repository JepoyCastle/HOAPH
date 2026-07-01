-- 021: Pricing revamp — unified Community plan, flat ₱349/mo + tail, migration credit.
-- Applies to hoaph_saas_db.

-- Expand plan ENUM to include 'community' (keep legacy values for safe in-flight data).
ALTER TABLE saas_tenants
  MODIFY COLUMN plan ENUM('trial','standard','professional','enterprise','community')
  NOT NULL DEFAULT 'community';

ALTER TABLE saas_subscriptions
  MODIFY COLUMN plan ENUM('trial','standard','professional','enterprise','community')
  NOT NULL DEFAULT 'community';

-- One-time migration credit (3 free months for switchers from competing platforms).
ALTER TABLE saas_tenants
  ADD COLUMN migration_credit_months TINYINT UNSIGNED NOT NULL DEFAULT 0
    COMMENT 'Free months granted via migration promo (one-time, decrements per invoice)',
  ADD COLUMN migration_credit_used_at DATETIME NULL
    COMMENT 'When the migration credit was first applied to an invoice';

-- Auto-migrate every existing tenant + subscription to the unified plan.
UPDATE saas_tenants
   SET plan = 'community'
 WHERE plan IN ('standard','professional','enterprise');

UPDATE saas_subscriptions
   SET plan = 'community'
 WHERE plan IN ('standard','professional','enterprise');

-- Stamp this migration in the registry (idempotent).
INSERT INTO schema_migrations (filename) VALUES ('021_pricing_revamp.sql')
  ON DUPLICATE KEY UPDATE applied_at = CURRENT_TIMESTAMP;
