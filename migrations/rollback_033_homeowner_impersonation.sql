-- rollback_033_homeowner_impersonation.sql
-- Drops the impersonation sessions table. Safe at any time — leaf table, no FKs.

SET FOREIGN_KEY_CHECKS = 0;
DROP TABLE IF EXISTS `portal_impersonation_sessions`;
SET FOREIGN_KEY_CHECKS = 1;

DELETE FROM `settings` WHERE `setting_key` = 'mod_impersonation_enabled';
