-- ════════════════════════════════════════════════════════════════════════════
-- 035: User Dashboard Layouts (Dashboard Designer)
-- ════════════════════════════════════════════════════════════════════════════
-- Per-user customizable dashboard. layout_json holds an ordered widget array:
--   [ {"key":"collections", "size":"col-md-6"}, ... ]
-- Idempotent.
-- ════════════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS user_dashboard_layouts (
    user_id      INT             NOT NULL PRIMARY KEY,
    layout_json  TEXT            NOT NULL,
    updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (setting_key, setting_value)
VALUES ('mod_dashboard_designer_enabled', '1')
ON DUPLICATE KEY UPDATE setting_value = setting_value;

INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('035_dashboard_widgets.sql', SHA2('035_dashboard_widgets', 256));
