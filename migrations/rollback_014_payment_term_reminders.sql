-- Rollback: 014_payment_term_reminders
-- Run this to undo the migration if needed

DROP TABLE IF EXISTS payment_term_reminders;

DELETE FROM settings WHERE setting_key = 'payment_term_reminder_days';
