-- Rollback: 008_facility_calendar
-- Removes all objects added by 008_facility_calendar.sql

-- Remove FK first (references facilities which is being dropped)
ALTER TABLE bookings DROP FOREIGN KEY IF EXISTS fk_bk_facility;

ALTER TABLE bookings
    DROP COLUMN IF EXISTS deposit_refunded,
    DROP COLUMN IF EXISTS deposit_paid,
    DROP COLUMN IF EXISTS computed_fee,
    DROP COLUMN IF EXISTS booking_type,
    DROP COLUMN IF EXISTS facility_id;

DROP TABLE IF EXISTS facility_blocked_dates;
DROP TABLE IF EXISTS facilities;

DELETE FROM schema_migrations WHERE migration = '008_facility_calendar.sql';
