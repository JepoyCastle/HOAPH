-- 040: Tenant dashboard — payment-history enrichment + account self-service.
-- Applies to hoaph_saas_db. Applied manually (this DB has no schema_migrations table).

-- 1. Allow QR Ph and migration-credit payment methods.
--    The webhook and migration-credit path already insert these values, but the
--    enum did not include them (silent truncation / strict-mode failure risk).
ALTER TABLE saas_payments
  MODIFY COLUMN payment_method
  ENUM('card','gcash','maya','grab_pay','bank_transfer','over_the_counter','manual','qrph','migration_credit')
  COLLATE utf8mb4_unicode_ci NOT NULL;

-- 2. Store the property count each invoice was billed for, so payment history
--    can show "properties covered" with historical accuracy.
--    NULL for non-subscription invoices (e.g. card validation).
ALTER TABLE saas_invoices
  ADD COLUMN property_count INT NULL DEFAULT NULL
  COMMENT 'Property count this invoice was billed for (NULL = not a subscription charge)';

-- 3. Pending email-change flow: verify ownership of the new address before
--    switching the login email (no lockout).
ALTER TABLE saas_users
  ADD COLUMN pending_email VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN pending_email_token VARCHAR(64) NULL DEFAULT NULL,
  ADD COLUMN pending_email_expires DATETIME NULL DEFAULT NULL;

-- Backfill property_count on historical subscription invoices from their
-- subscription's recorded count (best-effort; leaves NULL where unknown).
UPDATE saas_invoices i
  JOIN saas_subscriptions s ON s.id = i.subscription_id
   SET i.property_count = s.property_count
 WHERE i.property_count IS NULL
   AND i.subscription_id IS NOT NULL
   AND s.property_count IS NOT NULL
   AND s.property_count > 0;
