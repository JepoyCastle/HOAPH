-- ════════════════════════════════════════════════════════════════════════════
-- 034: Bank Reconciliation Imports
-- ════════════════════════════════════════════════════════════════════════════
-- Tenant-scoped only. CSV bank statements live in TENANT_UPLOADS_DIR/bank/.
-- Match status taxonomy:
--   unmatched : line has no proposed payment
--   suggested : auto-match candidate found (1 hit at amount + date±3d)
--   ambiguous : multiple candidates; needs operator pick
--   matched   : operator confirmed (or single suggestion accepted)
--   ignored   : operator marked irrelevant (interest, fee, etc.)
--   reversed  : a previously matched line was unlinked
-- Idempotent.
-- ════════════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS bank_imports (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bank_label      VARCHAR(100)     NOT NULL,
    file_name       VARCHAR(255)     NOT NULL,
    stored_path     VARCHAR(500)     NOT NULL,
    sha256          CHAR(64)         NOT NULL,
    line_count      INT UNSIGNED     NOT NULL DEFAULT 0,
    matched_count   INT UNSIGNED     NOT NULL DEFAULT 0,
    total_credit    DECIMAL(14,2)    NOT NULL DEFAULT 0,
    total_debit     DECIMAL(14,2)    NOT NULL DEFAULT 0,
    period_start    DATE             DEFAULT NULL,
    period_end      DATE             DEFAULT NULL,
    status          VARCHAR(20)      NOT NULL DEFAULT 'open',
    uploaded_by     INT              DEFAULT NULL,
    uploaded_at     DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_bi_sha (sha256),
    INDEX idx_bi_status (status, uploaded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS bank_import_lines (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bank_import_id  INT UNSIGNED     NOT NULL,
    txn_date        DATE             NOT NULL,
    description     VARCHAR(500)     NOT NULL,
    reference       VARCHAR(150)     DEFAULT NULL,
    amount          DECIMAL(12,2)    NOT NULL,
    direction       ENUM('credit','debit') NOT NULL,
    match_status    VARCHAR(20)      NOT NULL DEFAULT 'unmatched',
    matched_payment_id  INT          DEFAULT NULL,
    candidate_ids   TEXT             DEFAULT NULL,
    notes           VARCHAR(500)     DEFAULT NULL,
    matched_by      INT              DEFAULT NULL,
    matched_at      DATETIME         DEFAULT NULL,
    INDEX idx_bil_import (bank_import_id, match_status),
    INDEX idx_bil_payment (matched_payment_id),
    INDEX idx_bil_date_amount (txn_date, amount)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value)
VALUES ('mod_bank_reconciliation_enabled', '1')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('034_bank_imports.sql', SHA2('034_bank_imports', 256));
