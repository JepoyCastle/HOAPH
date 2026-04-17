-- ═══════════════════════════════════════════════════════════════════════
-- Migration 001: Construction Permits + New Settings + Arrears Penalty Link
-- ═══════════════════════════════════════════════════════════════════════

-- ── 1. Construction Permits ──────────────────────────────────────────

CREATE TABLE IF NOT EXISTS construction_permits (
    id                    INT AUTO_INCREMENT PRIMARY KEY,
    permit_number         VARCHAR(30) NOT NULL,
    property_id           INT NOT NULL,
    bond_type_code        VARCHAR(20) DEFAULT NULL,
    bond_amount           DECIMAL(12,2) DEFAULT 0.00,
    project_description   TEXT,
    contractor_name       VARCHAR(150) DEFAULT NULL,
    contractor_contact    VARCHAR(100) DEFAULT NULL,
    estimated_start_date  DATE DEFAULT NULL,
    estimated_end_date    DATE DEFAULT NULL,
    actual_start_date     DATE DEFAULT NULL,
    actual_end_date       DATE DEFAULT NULL,
    status                VARCHAR(30) NOT NULL DEFAULT 'submitted',
    rejection_reason      TEXT DEFAULT NULL,
    assigned_to           INT DEFAULT NULL,
    approved_by           INT DEFAULT NULL,
    approved_at           DATETIME DEFAULT NULL,
    inspected_by          INT DEFAULT NULL,
    signature_data        MEDIUMTEXT DEFAULT NULL,
    signer_title          VARCHAR(100) DEFAULT NULL,
    submitted_via         VARCHAR(20) DEFAULT 'admin',
    created_by            INT DEFAULT NULL,
    created_at            DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at            DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_cp_number (permit_number),
    INDEX idx_cp_prop (property_id),
    INDEX idx_cp_status (status),
    INDEX idx_cp_bond (bond_type_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS construction_documents (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    permit_id          INT NOT NULL,
    document_type      VARCHAR(50) DEFAULT 'additional',
    label              VARCHAR(200) DEFAULT NULL,
    file_path          VARCHAR(500) NOT NULL,
    original_filename  VARCHAR(255) DEFAULT NULL,
    file_size          INT DEFAULT 0,
    mime_type          VARCHAR(100) DEFAULT NULL,
    uploaded_by_type   VARCHAR(20) DEFAULT 'admin',
    uploaded_by_id     INT DEFAULT 0,
    created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cd_permit (permit_id),
    CONSTRAINT fk_cd_permit FOREIGN KEY (permit_id)
        REFERENCES construction_permits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS construction_comments (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    permit_id     INT NOT NULL,
    author_type   VARCHAR(20) DEFAULT 'admin',
    author_id     INT DEFAULT 0,
    author_name   VARCHAR(100) DEFAULT 'System',
    comment       TEXT NOT NULL,
    is_system     TINYINT(1) DEFAULT 0,
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cc_permit (permit_id),
    CONSTRAINT fk_cc_permit FOREIGN KEY (permit_id)
        REFERENCES construction_permits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS construction_workers (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    permit_id     INT NOT NULL,
    worker_name   VARCHAR(150) NOT NULL,
    id_number     VARCHAR(50) DEFAULT NULL,
    role          VARCHAR(100) DEFAULT NULL,
    created_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cw_permit (permit_id),
    CONSTRAINT fk_cw_permit FOREIGN KEY (permit_id)
        REFERENCES construction_permits(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS permit_workflow_steps (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    step_key           VARCHAR(30) NOT NULL,
    label              VARCHAR(80) NOT NULL,
    description        VARCHAR(255) DEFAULT NULL,
    color              VARCHAR(20) DEFAULT 'secondary',
    icon               VARCHAR(50) DEFAULT NULL,
    is_terminal        TINYINT(1) DEFAULT 0,
    is_enabled         TINYINT(1) DEFAULT 1,
    allowed_next_steps JSON DEFAULT NULL,
    sort_order         INT DEFAULT 0,
    created_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_pws_key (step_key),
    INDEX idx_pws_sort (sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default workflow seed
INSERT IGNORE INTO permit_workflow_steps (step_key, label, color, icon, is_terminal, allowed_next_steps, sort_order) VALUES
    ('submitted',          'Submitted',          'info',      'bi-send',            0, '["under_review","rejected"]',                     1),
    ('under_review',       'Under Review',       'primary',   'bi-search',          0, '["approved","rejected","revision_requested"]',     2),
    ('revision_requested', 'Revision Requested', 'warning',   'bi-pencil-square',   0, '["under_review","rejected"]',                     3),
    ('approved',           'Approved',           'success',   'bi-check-circle',    0, '["awaiting_payment"]',                            4),
    ('awaiting_payment',   'Awaiting Payment',   'warning',   'bi-credit-card',     0, '["active"]',                                      5),
    ('active',             'Active/Ongoing',     'primary',   'bi-hammer',          0, '["inspection","completed"]',                      6),
    ('inspection',         'For Inspection',     'info',      'bi-clipboard-check', 0, '["completed","active"]',                          7),
    ('completed',          'Completed',          'success',   'bi-check-all',       1, NULL,                                              8),
    ('rejected',           'Rejected',           'danger',    'bi-x-circle',        1, NULL,                                              9);

-- ── 2. Arrears penalty link column ───────────────────────────────────

-- source_arrear_id links penalty arrear rows back to the original unpaid arrear
SET @col_exists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'arrears' AND COLUMN_NAME = 'source_arrear_id');
SET @sql = IF(@col_exists = 0,
    'ALTER TABLE arrears ADD COLUMN source_arrear_id INT DEFAULT NULL COMMENT ''FK to arrears.id for penalty line items'' AFTER notes, ADD INDEX idx_arr_source (source_arrear_id)',
    'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ── 3. New settings ──────────────────────────────────────────────────

INSERT INTO settings (setting_key, setting_value) VALUES
    ('dhsud_registration_number', '')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('reserve_fund_percentage', '10')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('penalty_trigger_day', '1')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('penalty_compounding', 'simple')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('legal_dpa_notice', 'In compliance with the Data Privacy Act of 2012 (RA 10173), this system collects and processes personal information solely for the purpose of subdivision management, billing, and security. We implement reasonable technical and organizational measures to protect your data. By using this portal, you consent to the collection and processing of your data for official HOA business.')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('legal_soa_disclaimer', 'This Statement of Account (SOA) is an automated generation based on the current records of the Association. Any discrepancies should be reported to the HOA Office within seven (7) days of receipt. Non-receipt of this notice does not exempt the member from the obligation to pay dues on time.')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('legal_delinquency_notice', 'Our records indicate that your account is now overdue, classifying this property as Delinquent under DHSUD regulations and the Association By-laws. As a consequence: (1) Your Member in Good Standing status is hereby suspended. (2) RFID/Sticker access for vehicles may be deactivated. (3) Access to subdivision amenities is temporarily restricted.')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('legal_email_confidentiality', 'This message and any attachments are intended only for the use of the addressee and may contain confidential information. If you are not the intended recipient, any dissemination or copying is strictly prohibited.')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('construction_monitoring_fee', '500.00')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT INTO settings (setting_key, setting_value) VALUES
    ('prorate_first_month', '1')
ON DUPLICATE KEY UPDATE setting_value = setting_value;
