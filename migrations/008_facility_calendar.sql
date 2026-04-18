-- Migration: 008_facility_calendar
-- Database:  Tenant DB (hoaph_{slug}_db)
-- Purpose:   Structured facility management for the booking calendar.
--            Creates facilities and facility_blocked_dates tables,
--            and extends the bookings table with facility_id + booking_type.
-- Date:      2026-04-18
-- NOTE:      The bookings table already has start_time, end_time, payment_amount.
--            Only NEW columns are added here (all guarded with IF NOT EXISTS).

-- ─── Facilities master ────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS facilities (
    id                   INT AUTO_INCREMENT PRIMARY KEY,
    name                 VARCHAR(150) NOT NULL,
    description          TEXT         DEFAULT NULL,
    capacity             SMALLINT     NOT NULL DEFAULT 0,
    hourly_rate          DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    half_day_rate        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    full_day_rate        DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    deposit_amount       DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    min_advance_hours    SMALLINT      NOT NULL DEFAULT 24  COMMENT 'Minimum booking lead time in hours',
    operating_hours_from TIME          DEFAULT NULL         COMMENT 'NULL = no restriction',
    operating_hours_to   TIME          DEFAULT NULL,
    color                VARCHAR(7)   DEFAULT '#10B981'    COMMENT 'Hex color for calendar display',
    rules                TEXT         DEFAULT NULL,
    is_active            TINYINT(1)   NOT NULL DEFAULT 1,
    created_at           DATETIME     DEFAULT CURRENT_TIMESTAMP,
    updated_at           DATETIME     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_fac_active (is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Facility block-out dates ─────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS facility_blocked_dates (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    facility_id  INT          NOT NULL,
    blocked_date DATE         NOT NULL,
    reason       VARCHAR(255) DEFAULT NULL,
    created_by   INT          NOT NULL COMMENT 'FK → users.id',
    created_at   DATETIME     DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_fbd_fac_date (facility_id, blocked_date),
    CONSTRAINT fk_fbd_facility   FOREIGN KEY (facility_id) REFERENCES facilities(id) ON DELETE CASCADE,
    CONSTRAINT fk_fbd_created_by FOREIGN KEY (created_by)  REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Extend bookings table ────────────────────────────────────────────────────
-- facility_id: nullable FK allows legacy bookings (amenity string) to coexist
ALTER TABLE bookings
    ADD COLUMN IF NOT EXISTS facility_id      INT          DEFAULT NULL
        COMMENT 'FK → facilities.id; NULL for legacy amenity-string bookings',
    ADD COLUMN IF NOT EXISTS booking_type     ENUM('hourly','half_day','full_day') DEFAULT 'full_day',
    ADD COLUMN IF NOT EXISTS computed_fee     DECIMAL(12,2) NOT NULL DEFAULT 0.00
        COMMENT 'Calculated from facility rate × duration',
    ADD COLUMN IF NOT EXISTS deposit_paid     DECIMAL(12,2) NOT NULL DEFAULT 0.00,
    ADD COLUMN IF NOT EXISTS deposit_refunded DECIMAL(12,2) NOT NULL DEFAULT 0.00;

-- FK constraint on facility_id (added separately so it does not fail if column already exists)
-- Safe to run multiple times: IF NOT EXISTS guard on the table column prevents duplicate column errors.
-- The FK is added unconditionally; runner.php wraps each statement in a try; duplicates are benign.
ALTER TABLE bookings
    ADD CONSTRAINT fk_bk_facility FOREIGN KEY (facility_id) REFERENCES facilities(id);

-- ─── Track this migration ─────────────────────────────────────────────────────
INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('008_facility_calendar.sql', SHA2('008_facility_calendar', 256));
