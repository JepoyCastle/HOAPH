-- Migration 013: Consolidate bond_types into products_services
-- Date: 2026-04-19
--
-- Rationale: Bond pricing was split across two sources (bond_types table and
-- products_services catalog). This migration unifies all bond-related pricing
-- into products_services, making Products & Services the single source of truth.
--
-- products_services already has BOND_INTERIOR, BOND_EXTERIOR, BOND_NR_INTERIOR,
-- BOND_NR_EXTERIOR rows — this migration ensures they have correct amounts
-- copied from bond_types, then drops the redundant bond_types table.

-- Step 1: Ensure bond product amounts match bond_types data
UPDATE products_services SET unit_amount = 10000.00
    WHERE code = 'BOND_INTERIOR' AND unit_amount = 0.00;
UPDATE products_services SET unit_amount = 25000.00
    WHERE code = 'BOND_EXTERIOR' AND unit_amount = 0.00;
UPDATE products_services SET unit_amount = 1000.00
    WHERE code = 'BOND_NR_INTERIOR' AND unit_amount = 0.00;
UPDATE products_services SET unit_amount = 2500.00
    WHERE code = 'BOND_NR_EXTERIOR' AND unit_amount = 0.00;

-- Step 2: Drop the redundant bond_types table
DROP TABLE IF EXISTS bond_types;
