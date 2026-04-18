-- Migration: 005_performance_indexes
-- Database:  Tenant DB (hoaph_{slug}_db) — run via runner.php --all-tenants
-- Purpose:   Adds composite and single-column indexes on the most frequently
--            queried tables. Uses ALTER TABLE ... ADD INDEX IF NOT EXISTS
--            (MySQL 8.0+) so the migration is safe to run even if an index
--            already exists manually.
-- Date:      2026-04-18

-- ─── properties ──────────────────────────────────────────────────────────────
-- Filtered by status on every list + standing queries
ALTER TABLE properties ADD INDEX IF NOT EXISTS idx_prop_status (status);
-- Consolidated lot lookups (must always check consolidated_with_id)
ALTER TABLE properties ADD INDEX IF NOT EXISTS idx_prop_consolidated (consolidated_with_id);
-- Block/lot lookups used in forms and SOA generation
ALTER TABLE properties ADD INDEX IF NOT EXISTS idx_prop_block_lot (block_number, lot_number);

-- ─── payments ────────────────────────────────────────────────────────────────
-- Date-range + property combination used by the payments list and reports
ALTER TABLE payments ADD INDEX IF NOT EXISTS idx_pay_date_prop (payment_date, property_id);
-- Status filter (pending, approved, voided) on payment list
ALTER TABLE payments ADD INDEX IF NOT EXISTS idx_pay_status (status);
-- Billing period filter used by arrears reconciliation
ALTER TABLE payments ADD INDEX IF NOT EXISTS idx_pay_period (billing_period);

-- ─── arrears ─────────────────────────────────────────────────────────────────
-- FIFO processing: per-property + status is the primary access pattern
ALTER TABLE arrears ADD INDEX IF NOT EXISTS idx_arr_prop_status (property_id, status);
-- Period-based queries (monthly statement generation)
ALTER TABLE arrears ADD INDEX IF NOT EXISTS idx_arr_period (billing_period);
-- Source arrear linkage added in migration 001
ALTER TABLE arrears ADD INDEX IF NOT EXISTS idx_arr_source (source_arrear_id);

-- ─── audit_log ───────────────────────────────────────────────────────────────
-- Admin queries by date range (audit center, reports)
ALTER TABLE audit_log ADD INDEX IF NOT EXISTS idx_audit_date (created_at);
-- Per-user action history
ALTER TABLE audit_log ADD INDEX IF NOT EXISTS idx_audit_user_action (user_id, action_type);

-- ─── maintenance_requests ────────────────────────────────────────────────────
-- Dashboard card + kanban board: filter by status + priority
ALTER TABLE maintenance_requests ADD INDEX IF NOT EXISTS idx_maint_status_priority (status, priority);
-- Property-level ticket lookup (property detail view)
ALTER TABLE maintenance_requests ADD INDEX IF NOT EXISTS idx_maint_prop (property_id);

-- ─── bookings ────────────────────────────────────────────────────────────────
-- Calendar view: date-range queries per facility
ALTER TABLE bookings ADD INDEX IF NOT EXISTS idx_book_dates (start_date, end_date);
-- Facility availability check (facility_id + status)
ALTER TABLE bookings ADD INDEX IF NOT EXISTS idx_book_facility_status (facility_id, status);

-- ─── concerns ────────────────────────────────────────────────────────────────
-- Concerns list filtered by status (most common filter)
ALTER TABLE concerns ADD INDEX IF NOT EXISTS idx_concern_status (status);
-- Property-level concern lookup
ALTER TABLE concerns ADD INDEX IF NOT EXISTS idx_concern_prop (property_id);

-- ─── violations ──────────────────────────────────────────────────────────────
ALTER TABLE violations ADD INDEX IF NOT EXISTS idx_viol_prop (property_id);
ALTER TABLE violations ADD INDEX IF NOT EXISTS idx_viol_status (status);

-- ─── expenses ────────────────────────────────────────────────────────────────
-- Date-range queries on expense reports
ALTER TABLE expenses ADD INDEX IF NOT EXISTS idx_exp_date (expense_date);
ALTER TABLE expenses ADD INDEX IF NOT EXISTS idx_exp_category (category);

-- ─── journal_entries (accounting) ────────────────────────────────────────────
ALTER TABLE journal_entries ADD INDEX IF NOT EXISTS idx_je_date (entry_date);
ALTER TABLE journal_entries ADD INDEX IF NOT EXISTS idx_je_status (status);
