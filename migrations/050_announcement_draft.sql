/* Migration: 050_announcement_draft
   Database:  Tenant DB (hoaph_{slug}), run per tenant.
   Purpose:   Draft state for announcements. 1 = officers only, 0 = published. Every existing row stays published.
   Notes:     Guarded and idempotent (safe to run twice). Written for migrations/runner.php, which splits on semicolons:
              no semicolon inside a statement, and no line-comment before a statement. */
SET @hoaph_sql = (SELECT IF(COUNT(*) = 0, 'ALTER TABLE announcements ADD COLUMN is_draft TINYINT(1) NOT NULL DEFAULT 0 AFTER is_recalled', 'DO 0') FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'announcements' AND COLUMN_NAME = 'is_draft');
PREPARE hoaph_stmt FROM @hoaph_sql;
EXECUTE hoaph_stmt;
DEALLOCATE PREPARE hoaph_stmt;
