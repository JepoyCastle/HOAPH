/* Rollback: 050_announcement_draft
   Drafts must not become public when the column goes away, so every draft is recalled (hidden, not deleted) first.
   Same runner rules as the forward migration: no semicolon inside a statement, no line-comment before a statement. */
SET @hoaph_sql = (SELECT IF(COUNT(*) = 1, 'UPDATE announcements SET is_recalled = 1 WHERE is_draft = 1', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft');
PREPARE hoaph_stmt FROM @hoaph_sql;
EXECUTE hoaph_stmt;
DEALLOCATE PREPARE hoaph_stmt;
SET @hoaph_sql = (SELECT IF(COUNT(*) = 1, 'ALTER TABLE announcements DROP COLUMN is_draft', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft');
PREPARE hoaph_stmt FROM @hoaph_sql;
EXECUTE hoaph_stmt;
DEALLOCATE PREPARE hoaph_stmt;
