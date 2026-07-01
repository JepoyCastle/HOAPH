-- Rollback for Migration 019: Billing Period Offset

DELETE FROM settings WHERE setting_key = 'mod_billing_period_offset';
