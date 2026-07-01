#!/bin/bash
set -eu

echo "=== Moving app files ==="
mv /tmp/audit_chain.php /var/www/hoaph-app/php/audit_chain.php
mv /tmp/event_bus.php /var/www/hoaph-app/php/event_bus.php
mv /tmp/test_m1_to_m8.php /var/www/hoaph-app/tests/test_m1_to_m8.php

echo "=== Moving migration files ==="
mv /tmp/031_audit_chain_utc_rebackfill.sql /var/www/hoaph-app/migrations/
mv /tmp/rollback_031_audit_chain_utc_rebackfill.sql /var/www/hoaph-app/migrations/
mv /tmp/032_event_log_actor_user_id_signed.sql /var/www/hoaph-app/migrations/
mv /tmp/rollback_032_event_log_actor_user_id_signed.sql /var/www/hoaph-app/migrations/

echo "=== Running migrations on all tenant DBs ==="
for db in hoaph_demo_db hoaph_la_aldea hoaph_nuvista_la_bubu hoaph_test hoaph_wizard_ext_test_db; do
  echo "--- ${db}: 031"
  mysql -uroot "${db}" < /var/www/hoaph-app/migrations/031_audit_chain_utc_rebackfill.sql 2>&1
  echo "--- ${db}: 032"
  mysql -uroot "${db}" < /var/www/hoaph-app/migrations/032_event_log_actor_user_id_signed.sql 2>&1
done
echo "DONE"
