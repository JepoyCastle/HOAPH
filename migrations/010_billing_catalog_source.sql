-- Migration 010: Billing Catalog Source of Truth
--
-- Seeds/updates products_services rows from current settings values so the
-- billing engine can read rates from the catalog instead of the settings table.
-- Uses INSERT ... ON DUPLICATE KEY UPDATE keyed on the UNIQUE `code` column
-- for full idempotency (safe to run multiple times).
--
-- Affected product codes:
--   MONTHLY_DUES       — monthly homeowner association dues (per_sqm or fixed)
--   MEMBERSHIP_FEE     — one-time membership fee (per_sqm)
--   BOND_NR_INTERIOR   — non-refundable processing fee for interior construction bond
--   BOND_NR_EXTERIOR   — non-refundable processing fee for exterior construction bond
--
-- Run: php migrations/runner.php up --all-tenants

-- ── 1. MONTHLY_DUES ─────────────────────────────────────────────────────────
-- Reads dues_billing_mode, pesos_per_sqm, flat_rate_amount from settings.
-- Maps dues_billing_mode → pricing_type:  'flat_rate' → 'fixed', else 'per_sqm'.
-- Picks the matching amount based on the mode.

INSERT INTO products_services
    (code, name, description, category, pricing_type, unit_amount,
     tax_inclusive, is_recurring, recurrence_interval, status, sort_order)
SELECT
    'MONTHLY_DUES',
    'Monthly Dues',
    'Regular monthly homeowner association dues calculated per sq meter',
    'dues',
    CASE WHEN COALESCE(s_mode.setting_value, 'per_sqm') = 'flat_rate'
         THEN 'fixed' ELSE 'per_sqm' END,
    CASE WHEN COALESCE(s_mode.setting_value, 'per_sqm') = 'flat_rate'
         THEN CAST(COALESCE(s_flat.setting_value, '0.00') AS DECIMAL(12,2))
         ELSE CAST(COALESCE(s_sqm.setting_value, '0.00') AS DECIMAL(12,2))
    END,
    1, 1, 'monthly', 'active', 0
FROM (SELECT 1 AS dummy) AS t
LEFT JOIN settings s_mode ON s_mode.setting_key = 'dues_billing_mode'
LEFT JOIN settings s_sqm  ON s_sqm.setting_key  = 'pesos_per_sqm'
LEFT JOIN settings s_flat ON s_flat.setting_key  = 'flat_rate_amount'
ON DUPLICATE KEY UPDATE
    pricing_type = VALUES(pricing_type),
    unit_amount  = CASE
        WHEN products_services.unit_amount = 0.00
        THEN VALUES(unit_amount)
        ELSE products_services.unit_amount
    END;

-- ── 2. MEMBERSHIP_FEE ───────────────────────────────────────────────────────
-- Reads membership_fee_per_sqm from settings.
-- Fallback: 4 × pesos_per_sqm if membership_fee_per_sqm is missing or zero.

INSERT INTO products_services
    (code, name, description, category, pricing_type, unit_amount,
     tax_inclusive, is_recurring, recurrence_interval, status, sort_order)
SELECT
    'MEMBERSHIP_FEE',
    'Membership Fee',
    'One-time HOA membership fee calculated per square meter',
    'fee',
    'per_sqm',
    CASE
        WHEN CAST(COALESCE(s_mem.setting_value, '0') AS DECIMAL(12,2)) > 0
        THEN CAST(s_mem.setting_value AS DECIMAL(12,2))
        ELSE CAST(COALESCE(s_sqm.setting_value, '0.00') AS DECIMAL(12,2)) * 4
    END,
    1, 0, NULL, 'active', 10
FROM (SELECT 1 AS dummy) AS t
LEFT JOIN settings s_mem ON s_mem.setting_key = 'membership_fee_per_sqm'
LEFT JOIN settings s_sqm ON s_sqm.setting_key = 'pesos_per_sqm'
ON DUPLICATE KEY UPDATE
    unit_amount = CASE
        WHEN products_services.unit_amount = 0.00
        THEN VALUES(unit_amount)
        ELSE products_services.unit_amount
    END;

-- ── 3. BOND_NR_INTERIOR ─────────────────────────────────────────────────────
-- Reads construction_bond_non_refundable_fee_interior from settings.

INSERT INTO products_services
    (code, name, description, category, pricing_type, unit_amount,
     tax_inclusive, is_recurring, recurrence_interval, status, sort_order)
SELECT
    'BOND_NR_INTERIOR',
    'Non-Refundable Fee - Interior',
    'Non-refundable processing fee for interior construction bond',
    'fee',
    'fixed',
    CAST(COALESCE(s_nr.setting_value, '1000.00') AS DECIMAL(12,2)),
    1, 0, NULL, 'active', 20
FROM (SELECT 1 AS dummy) AS t
LEFT JOIN settings s_nr ON s_nr.setting_key = 'construction_bond_non_refundable_fee_interior'
ON DUPLICATE KEY UPDATE
    unit_amount = CASE
        WHEN products_services.unit_amount = 0.00
        THEN VALUES(unit_amount)
        ELSE products_services.unit_amount
    END;

-- ── 4. BOND_NR_EXTERIOR ─────────────────────────────────────────────────────
-- Reads construction_bond_non_refundable_fee_exterior from settings.

INSERT INTO products_services
    (code, name, description, category, pricing_type, unit_amount,
     tax_inclusive, is_recurring, recurrence_interval, status, sort_order)
SELECT
    'BOND_NR_EXTERIOR',
    'Non-Refundable Fee - Exterior',
    'Non-refundable processing fee for exterior construction bond',
    'fee',
    'fixed',
    CAST(COALESCE(s_nr.setting_value, '2500.00') AS DECIMAL(12,2)),
    1, 0, NULL, 'active', 30
FROM (SELECT 1 AS dummy) AS t
LEFT JOIN settings s_nr ON s_nr.setting_key = 'construction_bond_non_refundable_fee_exterior'
ON DUPLICATE KEY UPDATE
    unit_amount = CASE
        WHEN products_services.unit_amount = 0.00
        THEN VALUES(unit_amount)
        ELSE products_services.unit_amount
    END;
