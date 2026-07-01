#!/usr/bin/env bash
# Apply migrations 030..036 to all production tenant DBs.
# - Backs up each DB first.
# - Skips migrations already recorded in schema_migrations.
# - Self-records into schema_migrations (for migrations that don't do it themselves).
set -euo pipefail

MIGRATIONS_DIR=/var/www/hoaph-app/migrations
BACKUP_DIR=/var/backups/hoaph
mkdir -p "$BACKUP_DIR"

TENANT_DBS="hoaph_demo_db hoaph_la_aldea hoaph_nuvista_la_bubu hoaph_verify_hoa"
MIGS="030_audit_log_hash_chain.sql 031_audit_chain_utc_rebackfill.sql 032_event_log_actor_user_id_signed.sql 033_homeowner_impersonation.sql 034_bank_imports.sql 035_dashboard_widgets.sql 036_workflows.sql"

ts=$(date +%Y%m%d_%H%M%S)

for db in $TENANT_DBS; do
    if ! mysql -e "USE $db" 2>/dev/null; then
        echo "[SKIP] $db (does not exist)"
        continue
    fi

    echo "==================================================="
    echo "[$db]"
    echo "==================================================="

    backup="$BACKUP_DIR/${db}_pre_030-036_${ts}.sql.gz"
    echo "  Backing up -> $backup"
    mysqldump --single-transaction --routines --triggers "$db" | gzip > "$backup"

    # Ensure schema_migrations exists
    mysql "$db" -e "CREATE TABLE IF NOT EXISTS schema_migrations (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(255) NOT NULL UNIQUE, applied_at DATETIME DEFAULT CURRENT_TIMESTAMP, checksum CHAR(64) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"

    for mig in $MIGS; do
        already=$(mysql -N -B "$db" -e "SELECT COUNT(*) FROM schema_migrations WHERE migration='$mig'")
        if [ "$already" = "1" ]; then
            echo "  [skip] $mig (already applied)"
            continue
        fi
        path="$MIGRATIONS_DIR/$mig"
        if [ ! -f "$path" ]; then
            echo "  [MISS] $mig (file missing!)"
            continue
        fi
        chk=$(sha256sum "$path" | awk '{print $1}')
        echo "  [apply] $mig"
        mysql "$db" < "$path"
        # Record (idempotent — migrations that self-record will already have inserted)
        mysql "$db" -e "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES ('$mig', '$chk')"
    done

    echo "  Final state:"
    mysql "$db" -e "SELECT migration, applied_at FROM schema_migrations WHERE migration LIKE '03%' ORDER BY migration"
done

echo "DONE."