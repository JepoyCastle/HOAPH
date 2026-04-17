-- Migration: saas_password_resets
-- Adds password reset token table for forgot-password flow
-- Run against: hoaph_saas_db

CREATE TABLE IF NOT EXISTS saas_password_resets (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT          NOT NULL,
    token_hash  VARCHAR(64)  NOT NULL,
    expires_at  DATETIME     NOT NULL,
    is_used     TINYINT(1)   DEFAULT 0,
    created_at  DATETIME     DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_spr_token (token_hash),
    INDEX idx_spr_user  (user_id),
    INDEX idx_spr_exp   (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
