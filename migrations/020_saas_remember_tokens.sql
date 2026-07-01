-- Migration 020: SaaS "Remember Me" persistent login tokens
-- Target DB: hoaph_saas_db
-- Run: mysql -u root -p hoaph_saas_db < 020_saas_remember_tokens.sql

CREATE TABLE IF NOT EXISTS saas_remember_tokens (
    id              INT NOT NULL AUTO_INCREMENT,
    user_id         INT NOT NULL,
    selector        CHAR(24) NOT NULL,
    validator_hash  CHAR(64) NOT NULL COMMENT 'SHA-256 of the validator portion of the cookie',
    user_agent      VARCHAR(255) NULL,
    ip_address      VARCHAR(45) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_used_at    DATETIME NULL,
    expires_at      DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_selector (selector),
    KEY idx_user (user_id),
    KEY idx_expires (expires_at),
    CONSTRAINT fk_rem_user FOREIGN KEY (user_id) REFERENCES saas_users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
