-- Rollback for migration 022
-- Drops the hoa_officers table. Destructive — run a backup first.
DROP TABLE IF EXISTS `hoa_officers`;
