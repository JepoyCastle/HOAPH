#!/usr/bin/env bash
set -euo pipefail
DB=hoaph_verify_hoa
mysql "${DB}" -e "CREATE TABLE IF NOT EXISTS schema_migrations (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255) NOT NULL UNIQUE, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP, checksum CHAR(64) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
mysql "${DB}" < /tmp/018_module_settings_defaults.sql
CHK=$(sha256sum /tmp/018_module_settings_defaults.sql | awk '{print $1}')
mysql "${DB}" -e "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES ('018_module_settings_defaults.sql', '${CHK}')"
COUNT=$(mysql "${DB}" -N -e "SELECT COUNT(*) FROM settings WHERE setting_key LIKE 'module_%_enabled' OR setting_key LIKE 'mod_%'")
echo "${DB}: ${COUNT} module/behavior settings present."
