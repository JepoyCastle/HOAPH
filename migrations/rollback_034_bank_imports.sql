-- Rollback for 034_bank_imports.sql
DROP TABLE IF EXISTS bank_import_lines;
DROP TABLE IF EXISTS bank_imports;
DELETE FROM settings WHERE setting_key = 'mod_bank_reconciliation_enabled';
DELETE FROM schema_migrations WHERE filename = '034_bank_imports.sql';
