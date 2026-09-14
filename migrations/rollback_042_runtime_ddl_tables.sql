-- Rollback: 042_runtime_ddl_tables
-- Drops tables introduced for least-privilege (keeps users.session_epoch — dropping
-- that column can break force-logout; leave it in place).

DROP TABLE IF EXISTS guard_rate_limits;
DROP TABLE IF EXISTS letter_templates;
-- Do not drop user_remember_tokens / user_sessions / integration_credentials if
-- tenants already rely on them in production; comment out if a hard rollback is required.
-- DROP TABLE IF EXISTS user_remember_tokens;
-- DROP TABLE IF EXISTS user_sessions;
-- DROP TABLE IF EXISTS integration_credentials;
