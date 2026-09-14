-- Rollback for 039_integration_credentials.sql
-- WARNING: dropping this table permanently deletes all stored provider
-- credentials. The runner removes the schema_migrations record automatically.
DROP TABLE IF EXISTS integration_credentials;
