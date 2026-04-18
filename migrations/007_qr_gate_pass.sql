-- Migration: 007_qr_gate_pass
-- Database:  Tenant DB (hoaph_{slug}_db)
-- Purpose:   QR-based gate pass system.
--            Creates gate_passes and gate_pass_scans tables,
--            plus two default settings keys.
-- Date:      2026-04-18

-- ─── Gate passes ─────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS gate_passes (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    pass_code        VARCHAR(64)  NOT NULL UNIQUE   COMMENT 'bin2hex(random_bytes(32)) — immutable QR payload',
    pass_type        ENUM('visitor','delivery','contractor','move_in','move_out','other') NOT NULL DEFAULT 'visitor',
    property_id      INT          NOT NULL           COMMENT 'FK → properties.id',
    requested_by     INT          NOT NULL           COMMENT 'FK → users.id (homeowner or staff)',
    approved_by      INT          DEFAULT NULL       COMMENT 'FK → users.id — required for contractor/move types',
    visitor_name     VARCHAR(200) NOT NULL,
    visitor_id_type  ENUM('id_card','drivers_license','passport','other') DEFAULT NULL,
    visitor_id_ref   VARCHAR(100) DEFAULT NULL       COMMENT 'ID number (not stored if unneeded)',
    vehicle_plate    VARCHAR(20)  DEFAULT NULL,
    purpose          TEXT         DEFAULT NULL,
    valid_from       DATETIME     NOT NULL,
    valid_until      DATETIME     NOT NULL,
    max_entries      TINYINT      NOT NULL DEFAULT 1 COMMENT '0 = unlimited',
    entry_count      INT          NOT NULL DEFAULT 0,
    status           ENUM('pending','approved','active','used','expired','revoked') NOT NULL DEFAULT 'pending',
    revoked_by       INT          DEFAULT NULL       COMMENT 'FK → users.id',
    revoked_reason   TEXT         DEFAULT NULL,
    notes            TEXT         DEFAULT NULL,
    created_at       DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_gp_property  (property_id),
    INDEX idx_gp_status    (status),
    INDEX idx_gp_valid     (valid_from, valid_until),
    INDEX idx_gp_code      (pass_code),
    CONSTRAINT fk_gp_property    FOREIGN KEY (property_id) REFERENCES properties(id),
    CONSTRAINT fk_gp_requested   FOREIGN KEY (requested_by) REFERENCES users(id),
    CONSTRAINT fk_gp_approved    FOREIGN KEY (approved_by)  REFERENCES users(id),
    CONSTRAINT fk_gp_revoked_by  FOREIGN KEY (revoked_by)   REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Scan / entry log ────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS gate_pass_scans (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    gate_pass_id     INT          NOT NULL,
    scan_type        ENUM('entry','exit') NOT NULL DEFAULT 'entry',
    scanned_by       INT          DEFAULT NULL COMMENT 'FK → users.id (guard/officer)',
    scanned_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    scan_location    VARCHAR(100) DEFAULT NULL COMMENT 'e.g. "Gate 1 – North"',
    scan_method      ENUM('qr_scan','manual','api') NOT NULL DEFAULT 'qr_scan',
    photo_path       VARCHAR(500) DEFAULT NULL COMMENT 'Optional visitor snapshot path (relative to uploads/)',
    notes            TEXT         DEFAULT NULL,
    INDEX idx_gps_pass      (gate_pass_id),
    INDEX idx_gps_scanned   (scanned_at),
    INDEX idx_gps_guard     (scanned_by),
    CONSTRAINT fk_gps_pass  FOREIGN KEY (gate_pass_id) REFERENCES gate_passes(id) ON DELETE CASCADE,
    CONSTRAINT fk_gps_guard FOREIGN KEY (scanned_by)   REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Default settings keys ───────────────────────────────────────────────────
INSERT IGNORE INTO settings (setting_key, setting_value)
VALUES
    ('gate_pass_auto_approve_types', 'visitor'),
    ('gate_pass_advance_hours',      '24');

-- ─── Track this migration ─────────────────────────────────────────────────────
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('007_qr_gate_pass.sql', SHA2('007_qr_gate_pass', 256));
