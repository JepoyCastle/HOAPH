-- Migration: Multi-HOA support for Enterprise plan
-- Adds parent_tenant_id linkage and max_linked_hoas cap on subscriptions
-- Run: mysql -u root -p hoaph_saas_db < add_multi_hoa.sql

-- 1. Link child HOAs to a parent Enterprise tenant
ALTER TABLE saas_tenants
    ADD COLUMN IF NOT EXISTS parent_tenant_id INT NULL DEFAULT NULL
        COMMENT 'Enterprise parent tenant ID; NULL = top-level account',
    ADD COLUMN IF NOT EXISTS is_child_hoa TINYINT(1) NOT NULL DEFAULT 0
        COMMENT '1 = this tenant was provisioned as a linked HOA under a parent';

-- Index for fast child lookups
ALTER TABLE saas_tenants
    ADD INDEX IF NOT EXISTS idx_tenant_parent (parent_tenant_id);

-- 2. Track how many linked HOAs this subscription allows
ALTER TABLE saas_subscriptions
    ADD COLUMN IF NOT EXISTS max_linked_hoas TINYINT NOT NULL DEFAULT 0
        COMMENT '0 = single HOA; Enterprise gets up to 5';

-- 3. Widen plan enum on tenants to ensure enterprise is present (idempotent)
-- (Already has enterprise in enum, this is a no-op safety guard)
-- ALTER TABLE saas_tenants MODIFY plan ENUM('trial','standard','professional','enterprise') NOT NULL DEFAULT 'trial';
