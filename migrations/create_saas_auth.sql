-- Migration: saas_auth
-- Creates the SaaS registration, user, and email verification tables
-- Database: hoaph_saas_db

CREATE DATABASE IF NOT EXISTS hoaph_saas_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE hoaph_saas_db;

CREATE TABLE IF NOT EXISTS saas_tenants (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    hoa_name        VARCHAR(200)    NOT NULL,
    slug            VARCHAR(100)    NOT NULL UNIQUE,
    plan            ENUM('trial','basic','professional','enterprise') NOT NULL DEFAULT 'trial',
    status          ENUM('pending_verification','pending_provisioning','active','suspended','cancelled') NOT NULL DEFAULT 'pending_verification',
    db_name         VARCHAR(100)    DEFAULT NULL,
    db_user         VARCHAR(100)    DEFAULT NULL,
    instance_url    VARCHAR(500)    DEFAULT NULL,
    created_at      DATETIME        DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_ten_slug   (slug),
    INDEX idx_ten_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saas_users (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    tenant_id           INT             NOT NULL,
    full_name           VARCHAR(200)    NOT NULL,
    email               VARCHAR(255)    NOT NULL UNIQUE,
    password_hash       VARCHAR(255)    NOT NULL,
    role                ENUM('owner','admin') NOT NULL DEFAULT 'owner',
    is_email_verified   TINYINT(1)      DEFAULT 0,
    email_verified_at   DATETIME        DEFAULT NULL,
    last_login_at       DATETIME        DEFAULT NULL,
    created_at          DATETIME        DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME        DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_su_tenant_id (tenant_id),
    INDEX idx_su_email     (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saas_email_verifications (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    user_id     INT             NOT NULL,
    token_hash  CHAR(64)        NOT NULL UNIQUE,    -- SHA-256 hash of the raw token
    expires_at  DATETIME        NOT NULL,
    is_used     TINYINT(1)      DEFAULT 0,
    created_at  DATETIME        DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sev_user_id   (user_id),
    INDEX idx_sev_token_hash (token_hash)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS saas_login_attempts (
    id           BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ip_address   VARCHAR(45)  NOT NULL,
    email        VARCHAR(255) NOT NULL DEFAULT '',
    attempted_at DATETIME     NOT NULL,
    INDEX idx_ip_time    (ip_address, attempted_at),
    INDEX idx_email_time (email, attempted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
