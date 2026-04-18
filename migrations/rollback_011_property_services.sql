-- Rollback: 011_property_services
-- Run this to undo the migration if needed

DROP TABLE IF EXISTS property_services;

DELETE FROM schema_migrations WHERE migration = '011_property_services.sql';
