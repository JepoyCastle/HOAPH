-- rollback_024_event_bus.sql
-- Drops the event bus tables. Safe at any time — no FKs from existing tables.
-- Feature flag setting row is left in place (harmless key/value).

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `event_subscriber_runs`;
DROP TABLE IF EXISTS `event_log`;
SET FOREIGN_KEY_CHECKS = 1;

DELETE FROM `settings` WHERE `setting_key` = 'mod_event_bus_enabled';
