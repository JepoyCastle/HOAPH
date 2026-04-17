-- Rollback: 001_construction_permits_and_settings
-- Run this to undo the migration if needed

DROP TABLE IF EXISTS construction_workers;
DROP TABLE IF EXISTS construction_documents;
DROP TABLE IF EXISTS construction_comments;
DROP TABLE IF EXISTS permit_workflow_steps;
DROP TABLE IF EXISTS construction_permits;

-- ALTER TABLE arrears DROP COLUMN IF EXISTS source_arrear_id;

DELETE FROM settings WHERE setting_key IN (
    'dhsud_registration_number', 'reserve_fund_percentage',
    'penalty_trigger_day', 'penalty_compounding',
    'legal_dpa_notice', 'legal_soa_disclaimer',
    'legal_delinquency_notice', 'legal_email_confidentiality',
    'construction_monitoring_fee', 'prorate_first_month'
);
