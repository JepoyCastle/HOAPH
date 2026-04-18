-- Rollback: 004_schema_migrations
-- WARNING: Dropping this table means the runner will re-apply all migrations.
-- Only run this if you are completely resetting migration tracking.

DROP TABLE IF EXISTS schema_migrations;
