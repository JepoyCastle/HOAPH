-- Migration 019: Billing Period Offset
-- Introduces `mod_billing_period_offset` (string: prior|current|advance).
-- Default: 'prior' — the most common Philippine HOA practice of billing the
-- previous month's dues in the current month (e.g., February SOA generated
-- and sent in March).
--
-- Idempotent: INSERT IGNORE so re-running this migration never overwrites an
-- admin's chosen value.

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES
    ('mod_billing_period_offset', 'prior');
