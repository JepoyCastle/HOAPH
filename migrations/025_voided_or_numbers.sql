-- ─────────────────────────────────────────────────────────────────────────────
-- Migration 025 — Voided OR/AR Number Gap Log  (L5 fix)
-- Keeps a BIR-audit-linearity record every time an OR/AR number is skipped
-- because the associated payment was voided/deleted.
-- ─────────────────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS voided_or_numbers (
    id          INT          AUTO_INCREMENT PRIMARY KEY,
    prefix      VARCHAR(20)  NOT NULL                    COMMENT 'OR or AR prefix (e.g. OR, AR)',
    or_number   VARCHAR(50)  NOT NULL                    COMMENT 'The number that was voided / skipped',
    voided_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason      VARCHAR(100) NOT NULL DEFAULT 'payment_deleted',
    payment_id  INT          DEFAULT NULL                COMMENT 'Original payments.id that was voided',
    voided_by   INT          DEFAULT NULL                COMMENT 'FK → users.id of actor',
    notes       TEXT         DEFAULT NULL,
    INDEX idx_von_prefix    (prefix),
    INDEX idx_von_number    (or_number),
    INDEX idx_von_voided_at (voided_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='BIR audit trail for OR/AR numbers that were voided — prevents unexplained gaps';
