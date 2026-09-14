-- ════════════════════════════════════════════════════════════════════════════
-- 039: Integration Credentials (third-party API / secret keys)
-- ════════════════════════════════════════════════════════════════════════════
-- Secure, superadmin-managed store for provider credentials (PayMongo, etc.).
-- Secret values are encrypted at rest by the application (libsodium) before
-- being written to value_encrypted. Non-secret values (public keys, mode) are
-- stored in cleartext with is_encrypted = 0.
--
-- NOTE: the users.session_epoch column used for force-logout is provisioned
-- lazily by the application (ensure_session_epoch_column) to stay idempotent
-- across MySQL/MariaDB versions, so it is intentionally not ALTERed here.
-- Idempotent.
-- ════════════════════════════════════════════════════════════════════════════

CREATE TABLE IF NOT EXISTS integration_credentials (
    id               INT             AUTO_INCREMENT PRIMARY KEY,
    provider         VARCHAR(50)     NOT NULL,
    key_name         VARCHAR(100)    NOT NULL,
    environment      VARCHAR(20)     NOT NULL DEFAULT '',
    value_encrypted  TEXT            DEFAULT NULL,
    is_encrypted     TINYINT(1)      NOT NULL DEFAULT 1,
    last4            VARCHAR(8)      DEFAULT NULL,
    updated_by       INT             DEFAULT NULL,
    updated_at       DATETIME        DEFAULT CURRENT_TIMESTAMP,
    created_at       DATETIME        DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_provider_key_env (provider, key_name, environment),
    KEY idx_ic_provider (provider)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO schema_migrations (migration, checksum)
VALUES ('039_integration_credentials.sql', SHA2('039_integration_credentials', 256));
