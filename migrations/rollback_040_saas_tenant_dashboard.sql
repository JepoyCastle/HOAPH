-- Rollback for 040_saas_tenant_dashboard.sql (hoaph_saas_db).

ALTER TABLE saas_users
  DROP COLUMN pending_email,
  DROP COLUMN pending_email_token,
  DROP COLUMN pending_email_expires;

ALTER TABLE saas_invoices
  DROP COLUMN property_count;

-- Revert enum (only safe if no rows use qrph/migration_credit; otherwise those
-- rows would be truncated — check before running).
ALTER TABLE saas_payments
  MODIFY COLUMN payment_method
  ENUM('card','gcash','maya','grab_pay','bank_transfer','over_the_counter','manual')
  COLLATE utf8mb4_unicode_ci NOT NULL;
