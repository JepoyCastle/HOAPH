-- Migration 023: Setup Wizard onboarding extensions
--
-- Seeds new SETTINGS keys that the redesigned 10-step setup wizard
-- (#98 Setup Wizard Onboarding Overhaul) reads & writes. All inserts
-- are INSERT IGNORE so reapplying never overwrites admin choices and
-- existing tenants get sane defaults without losing customisation.
--
-- Schema is unchanged — this migration only seeds the key/value
-- `settings` table that already exists in every tenant DB.

-- ─── Step 1 (extended) — structured HOA address + locale ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('hoa_address_street',              ''),
    ('hoa_address_barangay',            ''),
    ('hoa_address_city',                ''),
    ('hoa_address_province',            ''),
    ('hoa_address_zip',                 ''),
    ('hoa_fiscal_year_start_month',     '1'),     -- 1 = January
    ('hoa_timezone',                    'Asia/Manila');

-- ─── Step 4 (Billing extras) — due-date offset ───
-- Number of days AFTER soa_cutoff_day that the SOA is "due".
-- Drives penalty engine + reminder timing.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('dues_due_day_offset',             '15');

-- ─── Step 5 (Penalties extra) — effective date ───
-- ISO date (YYYY-MM-DD). Empty = retroactive (current behaviour).
-- Penalty engine should refuse to assess for cycles starting
-- before this date if it is set.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('penalty_effective_date',          '');

-- ─── Step 6 (Email extras) — sender + deliverability ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('smtp_from_name',                  ''),
    ('smtp_reply_to',                   '');

-- ─── Step 7 (Reminders extra) — language ───
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('reminder_language',               'en');    -- en | fil

-- ─── Step 10 (Review & Launch) — RA 10173 (DPA) + Terms acceptance ───
-- DATETIME ISO strings + acknowledging user id. Empty = not yet accepted.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('dpa_consent_accepted_at',         ''),
    ('dpa_consent_accepted_by',         ''),
    ('terms_accepted_at',               ''),
    ('terms_accepted_by',               ''),
    ('terms_version',                   '2026.04');

-- ─── Onboarding stage tracking (per-step completion timestamps) ───
-- Empty = not yet completed for that step. Helps the wizard resume.
INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('wizard_step_identity_completed_at',     ''),
    ('wizard_step_officers_completed_at',     ''),
    ('wizard_step_team_completed_at',         ''),
    ('wizard_step_billing_completed_at',      ''),
    ('wizard_step_penalties_completed_at',    ''),
    ('wizard_step_email_completed_at',        ''),
    ('wizard_step_reminders_completed_at',    ''),
    ('wizard_step_modules_completed_at',      ''),
    ('wizard_step_properties_completed_at',   ''),
    ('wizard_step_review_completed_at',       '');
