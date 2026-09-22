-- Migration 044: DHSUD secretary filing (packets, e-sign, filing history)
-- Apply as MySQL root / migrator. App DB users are DML-only and must not CREATE/ALTER.
-- Table schemas match La Belle 20260914_006 + 20260914_007.

CREATE TABLE IF NOT EXISTS dhsud_filings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    packet_type VARCHAR(40) NOT NULL,
    fiscal_year SMALLINT DEFAULT NULL,
    to_email VARCHAR(255) NOT NULL,
    cc_email VARCHAR(255) DEFAULT NULL,
    subject VARCHAR(500) NOT NULL,
    attachments_json JSON DEFAULT NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'draft_saved',
    mailbox_folder VARCHAR(255) DEFAULT NULL,
    created_by INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_df_created (created_at),
    INDEX idx_df_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dhsud_packets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    token CHAR(32) NOT NULL UNIQUE,
    packet_type VARCHAR(40) NOT NULL,
    fiscal_year SMALLINT NOT NULL,
    status VARCHAR(40) NOT NULL DEFAULT 'awaiting_signatures',
    to_email VARCHAR(255) NOT NULL,
    cc_email VARCHAR(255) DEFAULT NULL,
    subject VARCHAR(500) NOT NULL,
    body_text MEDIUMTEXT,
    auto_send_ok TINYINT(1) NOT NULL DEFAULT 0,
    requires_notary TINYINT(1) NOT NULL DEFAULT 0,
    sent_at DATETIME DEFAULT NULL,
    created_by INT NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_dp_year_type (fiscal_year, packet_type),
    INDEX idx_dp_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS dhsud_packet_signatures (
    id INT AUTO_INCREMENT PRIMARY KEY,
    packet_id INT NOT NULL,
    role VARCHAR(40) NOT NULL,
    user_id INT NOT NULL,
    signer_name VARCHAR(160) NOT NULL,
    signer_title VARCHAR(120) DEFAULT NULL,
    file_path VARCHAR(500) NOT NULL,
    signed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    ip_address VARCHAR(45) DEFAULT NULL,
    UNIQUE KEY uk_packet_role (packet_id, role),
    INDEX idx_dps_packet (packet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Empty destination defaults (tenant configures these). No regional branding.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('dhsud_to_email', ''),
    ('dhsud_cc_email', ''),
    ('dhsud_office_name', ''),
    ('dhsud_auto_send_enabled', '0'),
    ('dhsud_election_date', ''),
    ('dhsud_fy_end_month', '12'),
    ('dhsud_fy_end_day', '31'),
    ('module_dhsud_filing_enabled', '1');
