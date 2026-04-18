-- Migration: 009_maintenance_dashboard
-- Database:  Tenant DB (hoaph_{slug}_db)
-- Purpose:   Kanban-style maintenance dashboard with SLA tracking,
--            activity timeline, and satisfaction ratings.
-- Date:      2026-04-18
-- NOTE:      maintenance_requests already has: priority, assigned_to,
--            estimated_cost, actual_cost, completed_at, status, category.
--            Only NEW columns are added (all guarded with IF NOT EXISTS).

-- ─── Maintenance activity / timeline log ─────────────────────────────────────
CREATE TABLE IF NOT EXISTS maintenance_activities (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    request_id      INT          NOT NULL,
    activity_type   ENUM(
                        'status_change',
                        'assignment',
                        'comment',
                        'cost_update',
                        'escalation',
                        'photo_upload',
                        'sla_breach',
                        'rating_submitted'
                    ) NOT NULL,
    description     TEXT         NOT NULL,
    old_value       VARCHAR(255) DEFAULT NULL,
    new_value       VARCHAR(255) DEFAULT NULL,
    performed_by    INT          NOT NULL COMMENT 'FK → users.id',
    photo_path      VARCHAR(500) DEFAULT NULL COMMENT 'Relative path under uploads/',
    created_at      DATETIME     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ma_request    (request_id),
    INDEX idx_ma_type       (activity_type),
    INDEX idx_ma_performed  (performed_by),
    CONSTRAINT fk_ma_request   FOREIGN KEY (request_id)   REFERENCES maintenance_requests(id) ON DELETE CASCADE,
    CONSTRAINT fk_ma_performer FOREIGN KEY (performed_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Extend maintenance_requests ─────────────────────────────────────────────
ALTER TABLE maintenance_requests
    ADD COLUMN IF NOT EXISTS due_date              DATE         DEFAULT NULL
        COMMENT 'SLA deadline; auto-set from sla_hours on creation',
    ADD COLUMN IF NOT EXISTS resolved_at           DATETIME     DEFAULT NULL
        COMMENT 'Timestamp when status was set to resolved',
    ADD COLUMN IF NOT EXISTS satisfaction_rating   TINYINT      DEFAULT NULL
        COMMENT '1-5 star rating submitted by the homeowner after resolution',
    ADD COLUMN IF NOT EXISTS satisfaction_comment  TEXT         DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS is_recurring          TINYINT(1)   NOT NULL DEFAULT 0
        COMMENT '1 if this ticket recurs on a schedule',
    ADD COLUMN IF NOT EXISTS recurrence_interval_days SMALLINT  DEFAULT NULL
        COMMENT 'Days between auto-created repeat tickets when is_recurring=1',
    ADD COLUMN IF NOT EXISTS parent_ticket_id      INT          DEFAULT NULL
        COMMENT 'FK → maintenance_requests.id for recurring children',
    ADD COLUMN IF NOT EXISTS sla_hours             SMALLINT     DEFAULT NULL
        COMMENT 'Override the global SLA for this specific ticket';

-- ─── Default settings for SLA tiers ──────────────────────────────────────────
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('maintenance_sla_emergency_hours',  '4'),
    ('maintenance_sla_urgent_hours',     '24'),
    ('maintenance_sla_normal_hours',     '72'),
    ('maintenance_sla_low_hours',        '168');

-- ─── Track this migration ─────────────────────────────────────────────────────
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('009_maintenance_dashboard.sql', SHA2('009_maintenance_dashboard', 256));
