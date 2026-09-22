-- Rollback: 044_dhsud_filing
-- Removes filing tables and module/filing settings.
-- Intentionally does NOT drop dhsud_registration_number (shared with other features).

DROP TABLE IF EXISTS dhsud_packet_signatures;
DROP TABLE IF EXISTS dhsud_packets;
DROP TABLE IF EXISTS dhsud_filings;

DELETE FROM settings WHERE setting_key IN (
    'dhsud_to_email',
    'dhsud_cc_email',
    'dhsud_office_name',
    'dhsud_auto_send_enabled',
    'dhsud_election_date',
    'dhsud_fy_end_month',
    'dhsud_fy_end_day',
    'module_dhsud_filing_enabled',
    'dhsud_secretary_name',
    'dhsud_president_name'
);
