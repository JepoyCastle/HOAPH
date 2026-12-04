-- Migration 004: SOA Templates
-- Allows tenants to customise the payment note and reminder text on SOA PDFs.
-- Each tenant DB gets one default row seeded with the current hardcoded text.

CREATE TABLE IF NOT EXISTS soa_templates (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    standing_type       ENUM('default','delinquent','on_terms') NOT NULL DEFAULT 'default',
    payment_note_line1  VARCHAR(80) NOT NULL DEFAULT '',
    payment_note_line2  VARCHAR(80) NOT NULL DEFAULT '',
    reminder_1          VARCHAR(500) NOT NULL DEFAULT '',
    reminder_2          VARCHAR(500) NOT NULL DEFAULT '',
    reminder_3          VARCHAR(500) NOT NULL DEFAULT '',
    reminder_4          VARCHAR(500) NOT NULL DEFAULT '',
    reminder_5          VARCHAR(500) NOT NULL DEFAULT '',
    reminder_6          VARCHAR(500) NOT NULL DEFAULT '',
    created_by          INT DEFAULT NULL,
    updated_at          DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_soa_standing_type (standing_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Seed a generic default. No office name, account number, or officer name.
-- (ON DUPLICATE KEY keeps a tenant edit that is already stored.)
INSERT INTO soa_templates (
    standing_type,
    payment_note_line1,
    payment_note_line2,
    reminder_1,
    reminder_2,
    reminder_3,
    reminder_4,
    reminder_5,
    reminder_6
) VALUES (
    'default',
    'Pay only through your HOA official payment channels.',
    'Do not pay anyone who is not an authorized officer.',
    'This statement includes payments made until [payment_cutoff_date].',
    'In this statement, a negative balance ( ) reflects an advance payment.',
    'Payment should be made on or before due date to avoid penalties of 1%/annum.',
    'For GCASH Payment, send your confirmation screenshot to HOA Viber.',
    'Accounts with TOTAL AMOUNT DUE equivalent to 4 or more months of the Monthly Association Due are considered DELINQUENT. Accounts with 3 months or less of unpaid dues remain in Good Standing.',
    'Contact the Treasurer to avail Payment Terms for Delinquent Accounts.'
) ON DUPLICATE KEY UPDATE id = id;
