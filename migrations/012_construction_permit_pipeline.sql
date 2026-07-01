-- Migration: 012_construction_permit_pipeline
-- Database:  Tenant DB (hoaph_{slug}_db)
-- Purpose:   Smart Construction Permit & Approval Pipeline
--            - Adds permit_type, delinquency & neighbor consent flags
--            - Adds per-stage clearance tracking
--            - Adds worker permit QR codes & scan logging
--            - Adds damage ticket system for bond deductions
--            - Updates document_type ENUM for comprehensive doc requirements
--            - Replaces workflow steps with 5-stage pipeline
--            - Adds settings for construction working hours
-- Date:      2026-04-19

-- ─── 1. ALTER construction_permits ───────────────────────────────────────────

ALTER TABLE construction_permits
  ADD COLUMN permit_type ENUM('minor_renovation','major_renovation','new_construction')
    NOT NULL DEFAULT 'minor_renovation' AFTER bond_type_code,
  ADD COLUMN delinquency_checked_at DATETIME DEFAULT NULL
    AFTER inspected_at,
  ADD COLUMN delinquency_clear TINYINT(1) NOT NULL DEFAULT 0
    AFTER delinquency_checked_at,
  ADD COLUMN neighbor_consent_required TINYINT(1) NOT NULL DEFAULT 0
    AFTER delinquency_clear,
  ADD COLUMN neighbor_consent_received TINYINT(1) NOT NULL DEFAULT 0
    AFTER neighbor_consent_required,
  ADD COLUMN gate_passes_generated TINYINT(1) NOT NULL DEFAULT 0
    AFTER neighbor_consent_received,
  ADD COLUMN working_hours_start TIME NOT NULL DEFAULT '07:00:00'
    AFTER gate_passes_generated,
  ADD COLUMN working_hours_end TIME NOT NULL DEFAULT '17:00:00'
    AFTER working_hours_start,
  ADD COLUMN working_days VARCHAR(30) NOT NULL DEFAULT 'Mon,Tue,Wed,Thu,Fri,Sat'
    AFTER working_hours_end,
  ADD COLUMN completion_inspected TINYINT(1) NOT NULL DEFAULT 0
    AFTER working_days,
  ADD COLUMN completion_inspected_at DATETIME DEFAULT NULL
    AFTER completion_inspected,
  ADD COLUMN completion_certificate_path VARCHAR(500) DEFAULT NULL
    AFTER completion_inspected_at;

-- Set existing major-looking permits (those with bond > 15000) to major_renovation
UPDATE construction_permits
  SET permit_type = 'major_renovation'
  WHERE bond_amount > 15000 AND permit_type = 'minor_renovation';

-- Auto-set neighbor_consent_required for non-minor
UPDATE construction_permits
  SET neighbor_consent_required = 1
  WHERE permit_type IN ('major_renovation', 'new_construction');

-- Normalize legacy workflow statuses into the new pipeline
UPDATE construction_permits
  SET status = 'awaiting_docs'
  WHERE status IN ('submitted', 'under_review');

UPDATE construction_permits
  SET status = 'awaiting_payment'
  WHERE status = 'approved';

UPDATE construction_permits
  SET status = 'active'
  WHERE status IN ('paid', 'in_construction');

UPDATE construction_permits
  SET status = 'completed'
  WHERE status = 'inspection';

-- ─── 2. ALTER construction_workers — Worker Permit QR ────────────────────────

ALTER TABLE construction_workers
  ADD COLUMN pass_code VARCHAR(64) DEFAULT NULL
    COMMENT 'bin2hex(random_bytes(32)) — QR payload for guard scanning',
  ADD COLUMN permit_card_number VARCHAR(30) DEFAULT NULL
    COMMENT 'WP-2026-0001 — unique worker permit ID printed on card',
  ADD COLUMN valid_from DATE DEFAULT NULL,
  ADD COLUMN valid_until DATE DEFAULT NULL,
  ADD COLUMN status ENUM('active','expired','revoked') NOT NULL DEFAULT 'active';

-- Add unique index on pass_code (allow NULLs)
CREATE INDEX idx_cw_pass_code ON construction_workers(pass_code);
CREATE INDEX idx_cw_status ON construction_workers(status);

-- ─── 3. CREATE permit_stage_clearances ───────────────────────────────────────

CREATE TABLE IF NOT EXISTS permit_stage_clearances (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    permit_id      INT          NOT NULL,
    stage_key      VARCHAR(30)  NOT NULL
      COMMENT 'pre_clearance, doc_verification, technical_review, financial_clearance, final_approval, completion_inspection',
    status         ENUM('pending','cleared','blocked','skipped') NOT NULL DEFAULT 'pending',
    cleared_by     INT          DEFAULT NULL COMMENT 'FK → users.id',
    cleared_at     DATETIME     DEFAULT NULL,
    blocked_reason TEXT         DEFAULT NULL,
    notes          TEXT         DEFAULT NULL,
    auto_cleared   TINYINT(1)   NOT NULL DEFAULT 0
      COMMENT '1 = system-automated (delinquency check, payment confirmation)',
    created_at     DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_psc_permit (permit_id),
    INDEX idx_psc_stage  (stage_key),
    UNIQUE KEY uk_psc_permit_stage (permit_id, stage_key),
    CONSTRAINT fk_psc_permit FOREIGN KEY (permit_id)
      REFERENCES construction_permits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── 4. CREATE permit_damage_tickets ─────────────────────────────────────────

CREATE TABLE IF NOT EXISTS permit_damage_tickets (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    permit_id        INT          NOT NULL,
    description      TEXT         NOT NULL,
    damage_amount    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    photo_path       VARCHAR(500) DEFAULT NULL,
    reported_by      INT          NOT NULL COMMENT 'FK → users.id',
    deducted_from_bond TINYINT(1) NOT NULL DEFAULT 0,
    deducted_at      DATETIME     DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pdt_permit (permit_id),
    CONSTRAINT fk_pdt_permit FOREIGN KEY (permit_id)
      REFERENCES construction_permits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── 5. CREATE worker_permit_scans ───────────────────────────────────────────

CREATE TABLE IF NOT EXISTS worker_permit_scans (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    worker_id        INT          NOT NULL COMMENT 'FK → construction_workers.id',
    scan_type        ENUM('entry','exit') NOT NULL DEFAULT 'entry',
    scanned_by       INT          DEFAULT NULL COMMENT 'FK → users.id (guard)',
    scanned_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scan_location    VARCHAR(100) DEFAULT NULL,
    scan_method      ENUM('qr_scan','manual') NOT NULL DEFAULT 'qr_scan',
    is_within_hours  TINYINT(1)   NOT NULL DEFAULT 1
      COMMENT '0 = scanned outside working hours',
    violation_flag   TINYINT(1)   NOT NULL DEFAULT 0
      COMMENT '1 = worker found roaming outside assigned property',
    violation_notes  TEXT         DEFAULT NULL,
    notes            TEXT         DEFAULT NULL,
    INDEX idx_wps_worker   (worker_id),
    INDEX idx_wps_scanned  (scanned_at),
    INDEX idx_wps_guard    (scanned_by),
    CONSTRAINT fk_wps_worker FOREIGN KEY (worker_id)
      REFERENCES construction_workers(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── 6. CREATE permit_document_requirements ──────────────────────────────────
-- Defines which document types are required for each permit_type

CREATE TABLE IF NOT EXISTS permit_document_requirements (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    document_type   VARCHAR(50)  NOT NULL,
    label           VARCHAR(200) NOT NULL,
    description     VARCHAR(500) DEFAULT NULL,
    required_for    SET('minor_renovation','major_renovation','new_construction') NOT NULL,
    is_required     TINYINT(1)   NOT NULL DEFAULT 1
      COMMENT '0 = optional, shown but not blocking',
    upload_source   ENUM('homeowner','system') NOT NULL DEFAULT 'homeowner'
      COMMENT 'homeowner = uploaded, system = auto-generated',
    sort_order      INT          NOT NULL DEFAULT 0,
    is_active       TINYINT(1)   NOT NULL DEFAULT 1,
    UNIQUE KEY uk_pdr_type (document_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed: Homeowner-uploaded documents (Inputs)
INSERT IGNORE INTO permit_document_requirements
  (document_type, label, description, required_for, is_required, upload_source, sort_order) VALUES
  -- All permit types
  ('valid_id',              'Valid ID of Homeowner',
    'Government-issued ID for identity verification.',
    'minor_renovation,major_renovation,new_construction', 1, 'homeowner', 1),
  ('worker_list',           'List of Contractors/Workers with IDs',
    'Names, roles, and ID numbers of all workers entering the subdivision.',
    'minor_renovation,major_renovation,new_construction', 1, 'homeowner', 2),
  -- Minor only
  ('scope_of_work',         'Scope of Work / Quotation',
    'Detailed description of work to be done, or contractor quotation.',
    'minor_renovation,major_renovation,new_construction', 1, 'homeowner', 3),
  ('floor_plan_sketch',     'Simple Floor Plan / Sketch',
    'Optional sketch showing where work will happen.',
    'minor_renovation', 0, 'homeowner', 4),
  -- Major / New Construction
  ('architectural_plans',   'Architectural & Engineering Plans',
    'Complete plans signed and sealed by licensed Architect, Civil, Electrical, and Sanitary/Plumbing engineers.',
    'major_renovation,new_construction', 1, 'homeowner', 5),
  ('bill_of_materials',     'Bill of Materials & Cost Estimate',
    'Itemized list of materials and cost estimate. Used to calculate the Construction Bond.',
    'major_renovation,new_construction', 1, 'homeowner', 6),
  ('proof_of_ownership',    'Proof of Ownership (TCT / Deed of Sale / CTS)',
    'Transfer Certificate of Title, Deed of Absolute Sale, or Contract to Sell.',
    'major_renovation,new_construction', 1, 'homeowner', 7),
  ('neighbor_consent',      'Neighbor''s Consent Form',
    'Signed consent from adjacent lot owners (left, right, back, front) confirming no objections.',
    'major_renovation,new_construction', 1, 'homeowner', 8),
  ('lgu_building_permit',   'LGU Building Permit (City Hall)',
    'Government building permit obtained from the LGU after HOA issues the Construction Clearance.',
    'major_renovation,new_construction', 1, 'homeowner', 9),

  -- System-generated documents (Outputs)
  ('order_of_payment',      'Order of Payment / Assessment Form',
    'Auto-generated after technical review. Shows processing fee and construction bond amounts.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 20),
  ('hoa_clearance',         'HOA Construction Clearance (Certificate of No Objection)',
    'Formal letter for the homeowner to present to LGU/Barangay for government permits.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 21),
  ('hoa_construction_permit','Official HOA Construction Permit',
    'Printable placard with QR code to be posted at the construction site.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 22),
  ('worker_gate_passes',    'Worker Gate Passes / Digital Badges',
    'Auto-generated for each approved worker. Contains QR code for guard scanning.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 23),
  ('completion_certificate','HOA Certificate of Completion',
    'Issued after final HOA inspection confirms compliance with subdivision rules.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 30),
  ('bond_refund_voucher',   'Bond Refund Voucher',
    'Finance document routing the refundable bond portion back to the homeowner, minus damage penalties.',
    'minor_renovation,major_renovation,new_construction', 0, 'system', 31);

-- ─── 7. UPDATE permit_workflow_steps — New 5-Stage Pipeline ──────────────────

-- Expand the step_type enum to include new step types
ALTER TABLE permit_workflow_steps
  MODIFY COLUMN step_type ENUM('manual','approval','payment','auto','terminal','status','review','checkpoint')
    NOT NULL DEFAULT 'manual';

-- Expand the actor enum to include new actor roles
ALTER TABLE permit_workflow_steps
  MODIFY COLUMN actor ENUM('homeowner','staff','officer','cashier','system','any','admin','engineering','treasury')
    NOT NULL DEFAULT 'staff';

-- Clear existing steps and re-seed with the new pipeline
DELETE FROM permit_workflow_steps;

INSERT INTO permit_workflow_steps
  (step_key, label, description, color, icon, is_terminal, is_branch, is_enabled,
   requires_signature, triggers_pdf, actor, step_type,
   notify_homeowner, notify_admin, allowed_next_steps, sort_order, is_system)
VALUES
  ('draft',             'Draft',
    'Application saved but not yet submitted.',
    '#6c757d', 'bi-pencil-square', 0, 0, 1, 0, 0, 'homeowner', 'status', 0, 0,
    '["pre_clearance"]', 1, 1),

  ('pre_clearance',     'Pre-Clearance',
    'System automatically checks property standing. Delinquent homeowners are blocked.',
    '#0dcaf0', 'bi-shield-check', 0, 0, 1, 0, 0, 'system', 'checkpoint', 0, 1,
    '["awaiting_docs","rejected"]', 2, 1),

  ('awaiting_docs',     'Document & Consent Verification',
    'Admin verifies all required documents are uploaded and complete.',
    '#fd7e14', 'bi-folder-check', 0, 0, 1, 0, 0, 'admin', 'review', 1, 0,
    '["technical_review","awaiting_payment","rejected","revision_requested"]', 3, 1),

  ('technical_review',  'Technical Review',
    'HOA Engineer reviews setbacks, aesthetics, and structural safety per deed of restrictions. Skipped for minor renovations.',
    '#6f42c1', 'bi-rulers', 0, 0, 1, 0, 0, 'engineering', 'review', 0, 1,
    '["awaiting_payment","rejected","revision_requested"]', 4, 1),

  ('revision_requested','Revision Requested',
    'Homeowner must address review feedback and resubmit.',
    '#ffc107', 'bi-exclamation-triangle', 0, 1, 1, 0, 0, 'homeowner', 'status', 1, 0,
    '["awaiting_docs"]', 5, 1),

  ('awaiting_payment',  'Financial Clearance',
    'Processing fee and construction bond must be paid before final approval.',
    '#0d6efd', 'bi-credit-card', 0, 0, 1, 0, 1, 'treasury', 'checkpoint', 1, 1,
    '["final_approval"]', 6, 1),

  ('final_approval',    'Final Board Approval',
    'HOA President or authorized Admin gives final approval and signs.',
    '#198754', 'bi-patch-check', 0, 0, 1, 1, 1, 'admin', 'approval', 1, 1,
    '["active","rejected"]', 7, 1),

  ('active',            'Active (Under Construction)',
    'Construction is underway. Gate passes and worker permits are active.',
    '#20c997', 'bi-hammer', 0, 0, 1, 0, 0, 'system', 'status', 0, 0,
    '["completed"]', 8, 1),

  ('completed',         'Completed',
    'Construction finished. Awaiting final inspection for bond release.',
    '#198754', 'bi-check-circle', 0, 0, 1, 0, 1, 'engineering', 'status', 1, 1,
    '["bond_released"]', 9, 1),

  ('bond_released',     'Bond Released',
    'Construction bond refunded (minus any damage deductions). Permit closed.',
    '#0d6efd', 'bi-wallet2', 1, 0, 1, 0, 1, 'treasury', 'status', 1, 0,
    NULL, 10, 1),

  ('rejected',          'Rejected',
    'Application rejected at any review stage.',
    '#dc3545', 'bi-x-octagon', 1, 0, 1, 0, 0, 'admin', 'status', 1, 1,
    NULL, 11, 1),

  ('cancelled',         'Cancelled',
    'Application cancelled by homeowner or admin.',
    '#6c757d', 'bi-dash-circle', 1, 0, 1, 0, 0, 'system', 'status', 1, 0,
    NULL, 12, 1);

-- ─── 8. Settings for construction module ─────────────────────────────────────

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
  ('construction_working_hours_start', '07:00'),
  ('construction_working_hours_end',   '17:00'),
  ('construction_working_days',        'Mon,Tue,Wed,Thu,Fri,Sat'),
  ('construction_auto_gate_passes',    '1'),
  ('construction_auto_revoke_on_violation_count', '3');

-- ─── 9. Track this migration ─────────────────────────────────────────────────

INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('012_construction_permit_pipeline.sql',
        SHA2('012_construction_permit_pipeline', 256));
