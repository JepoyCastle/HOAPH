-- Rollback: 006_dhsud_financial_reports
-- Removes all objects added by 006_dhsud_financial_reports.sql

DROP TABLE IF EXISTS receivables_aging_snapshots;
DROP TABLE IF EXISTS dhsud_reports;

ALTER TABLE chart_of_accounts
    DROP COLUMN IF EXISTS dhsud_category,
    DROP COLUMN IF EXISTS dhsud_line_item;

DELETE FROM schema_migrations WHERE migration = '006_dhsud_financial_reports.sql';
