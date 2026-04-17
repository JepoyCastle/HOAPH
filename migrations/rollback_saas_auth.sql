-- Rollback: saas_auth
-- Run this to undo the SaaS registration schema migration
-- WARNING: This permanently drops all SaaS user and tenant data

USE hoaph_saas_db;
DROP TABLE IF EXISTS saas_email_verifications;
DROP TABLE IF EXISTS saas_users;
DROP TABLE IF EXISTS saas_tenants;
DROP DATABASE IF EXISTS hoaph_saas_db;
