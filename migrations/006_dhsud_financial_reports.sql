-- Migration: 006_dhsud_financial_reports
-- Database:  Tenant DB (hoaph_{slug}_db)
-- Purpose:   DHSUD-compliant financial transparency report generation.
--            Adds report tracking, aging snapshots, and COA category mapping.
-- Date:      2026-04-18

-- ─── DHSUD report registry ───────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS dhsud_reports (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    report_type      ENUM(
                         'receipts_disbursements',
                         'balance_sheet',
                         'aging_receivables',
                         'budget_vs_actuals',
                         'annual_audit',
                         'quarterly_summary'
                     ) NOT NULL,
    period_start     DATE NOT NULL,
    period_end       DATE NOT NULL,
    fiscal_year      SMALLINT NOT NULL,
    fiscal_quarter   TINYINT  DEFAULT NULL    COMMENT '1-4 for quarterly; NULL for annual',
    status           ENUM('draft','generated','reviewed','submitted','archived') NOT NULL DEFAULT 'draft',
    generated_by     INT NOT NULL             COMMENT 'FK → users.id',
    reviewed_by      INT  DEFAULT NULL        COMMENT 'FK → users.id — treasurer/auditor sign-off',
    submitted_at     DATETIME DEFAULT NULL    COMMENT 'Date formally submitted to DHSUD',
    file_path        VARCHAR(500) DEFAULT NULL COMMENT 'Server path to generated PDF',
    report_data      JSON DEFAULT NULL        COMMENT 'Structured point-in-time snapshot of report figures',
    notes            TEXT DEFAULT NULL,
    created_at       DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_dr_type_period  (report_type, fiscal_year, fiscal_quarter),
    INDEX idx_dr_status       (status),
    INDEX idx_dr_generated_by (generated_by),
    CONSTRAINT fk_dr_generated_by FOREIGN KEY (generated_by) REFERENCES users(id),
    CONSTRAINT fk_dr_reviewed_by  FOREIGN KEY (reviewed_by)  REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Receivables aging snapshots (one row per property per report) ───────────
CREATE TABLE IF NOT EXISTS receivables_aging_snapshots (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    report_id        INT          NOT NULL,
    property_id      INT          NOT NULL,
    current_amount   DECIMAL(12,2) NOT NULL DEFAULT 0.00 COMMENT '0-30 days',
    days_31_60       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_61_90       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_91_120      DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    days_120_plus    DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    total            DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    CONSTRAINT fk_ras_report   FOREIGN KEY (report_id)   REFERENCES dhsud_reports(id) ON DELETE CASCADE,
    CONSTRAINT fk_ras_property FOREIGN KEY (property_id) REFERENCES properties(id),
    INDEX idx_ras_report   (report_id),
    INDEX idx_ras_property (property_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── COA → DHSUD category mapping (add columns to chart_of_accounts) ────────
ALTER TABLE chart_of_accounts
    ADD COLUMN IF NOT EXISTS dhsud_category ENUM(
        'association_dues',
        'penalties_interest',
        'facility_income',
        'other_income',
        'salaries_wages',
        'utilities',
        'maintenance_repairs',
        'security',
        'insurance',
        'administrative',
        'depreciation',
        'other_expenses',
        'capital_expenditure',
        'cash_and_equivalents',
        'receivables',
        'other_assets',
        'current_liabilities',
        'long_term_liabilities',
        'members_equity',
        'reserves'
    ) DEFAULT NULL COMMENT 'DHSUD financial report category',
    ADD COLUMN IF NOT EXISTS dhsud_line_item VARCHAR(120) DEFAULT NULL
        COMMENT 'Descriptive line item label used on the DHSUD report form';

-- ─── Track this migration ─────────────────────────────────────────────────────
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('006_dhsud_financial_reports.sql', SHA2('006_dhsud_financial_reports', 256));
