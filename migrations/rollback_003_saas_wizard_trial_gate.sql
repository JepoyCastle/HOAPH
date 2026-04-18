-- Rollback: 003_saas_wizard_trial_gate
-- Run this to undo the migration if needed

ALTER TABLE saas_tenants DROP COLUMN IF EXISTS wizard_completed;
ALTER TABLE saas_tenants DROP COLUMN IF EXISTS trial_ends_at;
