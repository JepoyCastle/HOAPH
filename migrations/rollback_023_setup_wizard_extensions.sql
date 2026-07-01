-- Rollback for migration 023
-- Removes all settings keys seeded by migration 023. Existing values
-- (if customised by an admin) will be lost.
DELETE FROM settings WHERE setting_key IN (
    'hoa_address_street',
    'hoa_address_barangay',
    'hoa_address_city',
    'hoa_address_province',
    'hoa_address_zip',
    'hoa_fiscal_year_start_month',
    'hoa_timezone',
    'dues_due_day_offset',
    'penalty_effective_date',
    'smtp_from_name',
    'smtp_reply_to',
    'reminder_language',
    'dpa_consent_accepted_at',
    'dpa_consent_accepted_by',
    'terms_accepted_at',
    'terms_accepted_by',
    'terms_version',
    'wizard_step_identity_completed_at',
    'wizard_step_officers_completed_at',
    'wizard_step_team_completed_at',
    'wizard_step_billing_completed_at',
    'wizard_step_penalties_completed_at',
    'wizard_step_email_completed_at',
    'wizard_step_reminders_completed_at',
    'wizard_step_modules_completed_at',
    'wizard_step_properties_completed_at',
    'wizard_step_review_completed_at'
);
