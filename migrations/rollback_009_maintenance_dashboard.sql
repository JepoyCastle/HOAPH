-- Rollback: 009_maintenance_dashboard
-- Removes all objects added by 009_maintenance_dashboard.sql

DROP TABLE IF EXISTS maintenance_activities;

ALTER TABLE maintenance_requests
    DROP COLUMN IF EXISTS sla_hours,
    DROP COLUMN IF EXISTS parent_ticket_id,
    DROP COLUMN IF EXISTS recurrence_interval_days,
    DROP COLUMN IF EXISTS is_recurring,
    DROP COLUMN IF EXISTS satisfaction_comment,
    DROP COLUMN IF EXISTS satisfaction_rating,
    DROP COLUMN IF EXISTS resolved_at,
    DROP COLUMN IF EXISTS due_date;

DELETE FROM settings WHERE setting_key IN (
    'maintenance_sla_emergency_hours',
    'maintenance_sla_urgent_hours',
    'maintenance_sla_normal_hours',
    'maintenance_sla_low_hours'
);

DELETE FROM schema_migrations WHERE migration = '009_maintenance_dashboard.sql';
