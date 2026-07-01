#!/usr/bin/env bash
set -euo pipefail
DBS=(hoaph_demo_db hoaph_nuvista_la_bubu hoaph_nuvista_lipa_la_belle hoaph_verify_hoa)
for db in "${DBS[@]}"; do
    echo "── Applying migration 018 to ${db} ──"
    mysql "${db}" < /tmp/018_module_settings_defaults.sql
    CHK=$(sha256sum /tmp/018_module_settings_defaults.sql | awk '{print $1}')
    mysql "${db}" -e "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES ('018_module_settings_defaults.sql', '${CHK}')"
    COUNT=$(mysql "${db}" -N -e "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'module_%_enabled' OR setting_key LIKE 'mod_%'")
    echo "  ${db}: ${COUNT} module/behavior settings present."
done
echo "── Done ──"
