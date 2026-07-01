#!/usr/bin/env bash
echo "--- in hoaph_demo_db ---"
mysql hoaph_demo_db -N -B -e "SELECT table_name FROM information_schema.tables WHERE table_schema='hoaph_demo_db' AND (table_name LIKE 'bank_import%' OR table_name LIKE 'workflow%' OR table_name LIKE 'dashboard%' OR table_name LIKE 'portal_impers%' OR table_name LIKE 'audit_log%' OR table_name LIKE 'event_log%' OR table_name LIKE 'event_bus%') ORDER BY table_name"
echo "--- in schema.sql ---"
grep -E '^CREATE TABLE `(bank_import|workflow|dashboard|portal_impers|audit_log|event_log|event_bus)' /opt/hoaph-saas/provisioning/schema.sql | sed -E 's/.*`([^`]+)`.*/\1/'
