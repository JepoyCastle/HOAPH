-- Rollback: 007_qr_gate_pass
-- Removes all objects added by 007_qr_gate_pass.sql

DROP TABLE IF EXISTS gate_pass_scans;
DROP TABLE IF EXISTS gate_passes;

DELETE FROM settings WHERE setting_key IN ('gate_pass_auto_approve_types', 'gate_pass_advance_hours');

DELETE FROM schema_migrations WHERE migration = '007_qr_gate_pass.sql';
