-- Migration: Add username field for platform admin login
-- Run against: hoaph_saas_db
-- Date: 2026-04-18
--
-- Platform admins can share the same email as a tenant account (e.g. the
-- owner created their own HOA first). A separate username column avoids
-- the ambiguity of email-based lookup.

ALTER TABLE saas_users
    ADD COLUMN platform_admin_username VARCHAR(50) NULL DEFAULT NULL
        COMMENT 'Login username for platform admins only. NULL for regular tenant users.'
        AFTER is_platform_admin;

CREATE UNIQUE INDEX idx_su_pa_username ON saas_users (platform_admin_username);

-- Set the initial platform admin username.
-- Replace 'jepoycastle@gmail.com' with the actual admin email if different.
UPDATE saas_users
SET    platform_admin_username = 'jepoycastle',
       is_platform_admin       = 1,
       is_email_verified       = 1
WHERE  email = 'jepoycastle@gmail.com';
