-- Rollback for 036_workflows.sql
DROP TABLE IF EXISTS workflow_history;
DROP TABLE IF EXISTS workflow_instances;
DROP TABLE IF EXISTS workflow_steps;
DROP TABLE IF EXISTS workflows;
DELETE FROM settings WHERE setting_key = 'mod_workflow_engine_enabled';
DELETE FROM schema_migrations WHERE filename = '036_workflows.sql';
