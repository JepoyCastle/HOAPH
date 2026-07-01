-- Rollback: 012_construction_permit_pipeline
-- Run this to undo the construction permit pipeline migration
-- WARNING: This will drop new tables and remove new columns.

-- ─── Drop new tables ─────────────────────────────────────────────────────────
DROP TABLE IF EXISTS worker_permit_scans;
DROP TABLE IF EXISTS permit_damage_tickets;
DROP TABLE IF EXISTS permit_stage_clearances;
DROP TABLE IF EXISTS permit_document_requirements;

-- ─── Remove new columns from construction_permits ────────────────────────────
ALTER TABLE construction_permits
  DROP COLUMN permit_type,
  DROP COLUMN delinquency_checked_at,
  DROP COLUMN delinquency_clear,
  DROP COLUMN neighbor_consent_required,
  DROP COLUMN neighbor_consent_received,
  DROP COLUMN gate_passes_generated,
  DROP COLUMN working_hours_start,
  DROP COLUMN working_hours_end,
  DROP COLUMN working_days,
  DROP COLUMN completion_inspected,
  DROP COLUMN completion_inspected_at,
  DROP COLUMN completion_certificate_path;

-- ─── Remove new columns from construction_workers ────────────────────────────
DROP INDEX idx_cw_pass_code ON construction_workers;
DROP INDEX idx_cw_status ON construction_workers;
ALTER TABLE construction_workers
  DROP COLUMN pass_code,
  DROP COLUMN permit_card_number,
  DROP COLUMN valid_from,
  DROP COLUMN valid_until,
  DROP COLUMN status;

-- ─── Restore original workflow steps ─────────────────────────────────────────
DELETE FROM permit_workflow_steps;

-- Restore original ENUMs
ALTER TABLE permit_workflow_steps
  MODIFY COLUMN step_type ENUM('manual','approval','payment','auto','terminal')
    NOT NULL DEFAULT 'manual';
ALTER TABLE permit_workflow_steps
  MODIFY COLUMN actor ENUM('homeowner','staff','officer','cashier','system','any')
    NOT NULL DEFAULT 'staff';

INSERT INTO permit_workflow_steps
  (step_key, label, color, icon, is_terminal, is_branch, is_enabled,
   requires_signature, actor, step_type, allowed_next_steps, sort_order, is_system)
VALUES
  ('active',             'Active/Ongoing',     '#20c997', 'bi-hammer',               0, 0, 1, 0, 'admin',  'status',     '["inspection","completed"]',                                     1,  1),
  ('inspection',         'For Inspection',     '#fd7e14', 'bi-clipboard-check',      0, 0, 1, 0, 'admin',  'review',     '["completed","active"]',                                         2,  1),
  ('submitted',          'Submitted',          '#0d6efd', 'bi-send',                 0, 0, 1, 0, 'homeowner','status',    '["under_review","cancelled"]',                                   3,  1),
  ('under_review',       'Under Review',       '#6f42c1', 'bi-search',               0, 0, 1, 0, 'admin',  'review',     '["approved","revision_requested","rejected","cancelled"]',        4,  1),
  ('revision_requested', 'Revision Requested', '#ffc107', 'bi-exclamation-triangle',  0, 1, 1, 0, 'homeowner','status',  '["under_review","cancelled"]',                                   5,  1),
  ('approved',           'Approved',           '#198754', 'bi-patch-check',           0, 0, 1, 1, 'admin',  'approval',   '["awaiting_payment","cancelled"]',                               6,  1),
  ('rejected',           'Rejected',           '#dc3545', 'bi-x-octagon',            1, 0, 1, 0, 'admin',  'status',     NULL,                                                              7,  1),
  ('awaiting_payment',   'Awaiting Payment',   '#0dcaf0', 'bi-credit-card',          0, 0, 1, 0, 'treasury','checkpoint','["paid","cancelled"]',                                            8,  1),
  ('paid',               'Bond Paid',          '#198754', 'bi-wallet2',              0, 0, 1, 0, 'treasury','status',    '["in_construction"]',                                             9,  1),
  ('in_construction',    'In Construction',    '#fd7e14', 'bi-cone-striped',         0, 0, 1, 0, 'admin',  'status',     '["completed"]',                                                   10, 1),
  ('completed',          'Completed',          '#198754', 'bi-check-circle',         0, 0, 1, 0, 'admin',  'status',     '["bond_released"]',                                               11, 1),
  ('bond_released',      'Bond Released',      '#0d6efd', 'bi-cash-coin',            1, 0, 1, 0, 'treasury','status',    NULL,                                                              12, 1),
  ('cancelled',          'Cancelled',          '#6c757d', 'bi-dash-circle',          1, 0, 1, 0, 'admin',  'status',     NULL,                                                              13, 1);

-- ─── Remove settings ─────────────────────────────────────────────────────────
DELETE FROM settings WHERE setting_key IN (
  'construction_working_hours_start',
  'construction_working_hours_end',
  'construction_working_days',
  'construction_auto_gate_passes',
  'construction_auto_revoke_on_violation_count'
);

-- ─── Remove migration tracking ──────────────────────────────────────────────
DELETE FROM schema_migrations WHERE migration = '012_construction_permit_pipeline.sql';
