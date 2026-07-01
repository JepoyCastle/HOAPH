-- Rollback for 035_dashboard_widgets.sql
DROP TABLE IF EXISTS user_dashboard_layouts;
DELETE FROM settings WHERE setting_key = 'mod_dashboard_designer_enabled';
DELETE FROM schema_migrations WHERE filename = '035_dashboard_widgets.sql';
