#!/bin/bash
# Apply migration 019 (billing period offset) to all 4 tenant DBs.
set -e
DBS=(hoaph_demo_db hoaph_nuvista_la_bubu hoaph_nuvista_lipa_la_belle hoaph_verify_hoa)
SQL_FILE="/tmp/019_billing_period_offset.sql"
CHECKSUM=$(sha256sum "$SQL_FILE" | awk '{print $1}')

for DB in "${DBS[@]}"; do
    echo "── Applying 019 to $DB ──"
    mysql --defaults-file=/root/.my.cnf "$DB" < "$SQL_FILE"
    mysql --defaults-file=/root/.my.cnf "$DB" -e "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES ('019_billing_period_offset.sql', '$CHECKSUM');"
    COUNT=$(mysql --defaults-file=/root/.my.cnf "$DB" -sN -e "SELECT COUNT(*) FROM settings WHERE setting_key = 'mod_billing_period_offset';")
    echo "  setting present: $COUNT row"
done
echo "── Done ──"
