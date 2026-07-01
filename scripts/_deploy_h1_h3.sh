#!/bin/bash
set -u
for db in hoaph_demo_db hoaph_la_aldea hoaph_nuvista_la_bubu hoaph_test hoaph_verify_hoa hoaph_wizard_ext_test_db; do
  echo "=== ${db} === 024_event_bus"
  mysql -uroot "${db}" < /var/www/hoaph-app/migrations/024_event_bus.sql 2>&1
  echo "=== ${db} === 030_audit_log_hash_chain"
  mysql -uroot "${db}" < /var/www/hoaph-app/migrations/030_audit_log_hash_chain.sql 2>&1
done
echo "DONE"
