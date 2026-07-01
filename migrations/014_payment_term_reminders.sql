-- Migration 014: Payment Term Reminders
-- Tracks notification emails sent to homeowners about payment terms
-- (term creation notice + periodic payment due reminders)

CREATE TABLE IF NOT EXISTS payment_term_reminders (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    payment_term_id INT NOT NULL,
    property_id     INT NOT NULL,
    reminder_type   ENUM('term_created','payment_due') NOT NULL,
    due_date        DATE DEFAULT NULL COMMENT 'The upcoming payment due date this reminder is for (NULL for term_created)',
    sent_at         DATETIME DEFAULT CURRENT_TIMESTAMP,
    sent_by         INT DEFAULT NULL COMMENT 'User ID who triggered the send (NULL for automated)',
    INDEX idx_ptr_term (payment_term_id),
    INDEX idx_ptr_property (property_id),
    INDEX idx_ptr_type_due (reminder_type, due_date),
    INDEX idx_ptr_sent (sent_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Default setting: remind 7 days before each periodic payment
INSERT INTO settings (setting_key, setting_value)
VALUES ('payment_term_reminder_days', '7')
ON DUPLICATE KEY UPDATE setting_key = setting_key;
