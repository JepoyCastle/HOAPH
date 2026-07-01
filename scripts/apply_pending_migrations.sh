#!/usr/bin/env bash
# Apply ANY migrations 001..NNN to all tenant DBs that haven't recorded them yet.
# Generic runner: enumerates production tenant DBs, walks every migrations/NNN_*.sql
# file in numerical order, skips ones already in schema_migrations, and self-records
# the rest. Idempotent.
#
# Excludes:
#   - hoaph_test, hoaph_wizard_*  (transient test DBs)
#   - hoaph_saas_db                (control plane Ã¢â‚¬â€ uses its own migrations)
#
# Usage on VPS:
#   bash /var/www/hoaph-app/scripts/apply_pending_migrations.sh
#
# After every deploy or whenever a new migration lands, run this script to keep
# every existing tenant in sync. New tenants are seeded from the provisioning
# schema dump (see /opt/hoaph-saas/provisioning/schema.sql), which should be
# regenerated from a fully-migrated reference DB after every release.
set -euo pipefail

MIGRATIONS_DIR=/var/www/hoaph-app/migrations
BACKUP_DIR=/var/backups/hoaph
mkdir -p "$BACKUP_DIR"

# Enumerate tenant DBs (exclude control plane and test DBs).
TENANT_DBS=$(mysql -N -B -e "SHOW DATABASES LIKE 'hoaph_%'" \
    | grep -Ev '^(hoaph_saas_db|hoaph_test|hoaph_wizard_test_db|hoaph_wizard_ext_test_db)$' \
    || true)

if [ -z "$TENANT_DBS" ]; then
    echo "No tenant databases found. Exiting."
    exit 0
fi

ts=$(date +%Y%m%d_%H%M%S)
applied_total=0

for db in $TENANT_DBS; do
    echo "==================================================="
    echo "[$db]"
    echo "==================================================="

    # Ensure schema_migrations exists
    mysql "$db" -e "CREATE TABLE IF NOT EXISTS schema_migrations (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        migration VARCHAR(255) NOT NULL UNIQUE,
        applied_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        checksum CHAR(64) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"

    pending=()
    for path in "$MIGRATIONS_DIR"/*.sql; do
        fname=$(basename "$path")
        # Skip rollback scripts and non-numbered helpers
        case "$fname" in
            rollback_*|add_*|create_*) continue ;;
        esac
        # Only NNN_ prefixed files
        [[ "$fname" =~ ^[0-9]{3}_ ]] || continue
        # Skip SaaS control-plane migrations (they target hoaph_saas_db, not tenants)
        case "$fname" in
            *saas_*|*pricing_revamp*) continue ;;
        esac

        already=$(mysql -N -B "$db" -e "SELECT COUNT(*) FROM schema_migrations WHERE migration='$fname'")
        if [ "$already" = "1" ]; then continue; fi
        pending+=("$fname")
    done

    if [ "${#pending[@]}" -eq 0 ]; then
        echo "  Up to date Ã¢â‚¬â€ no pending migrations."
        continue
    fi

    backup="$BACKUP_DIR/${db}_pre_apply_${ts}.sql.gz"
    echo "  Backing up -> $backup"
    mysqldump --single-transaction --routines --triggers "$db" | gzip > "$backup"

    for fname in "${pending[@]}"; do
        path="$MIGRATIONS_DIR/$fname"
        chk=$(sha256sum "$path" | awk '{print $1}')
        echo "  [apply] $fname"
        if mysql "$db" < "$path"; then
            mysql "$db" -e "INSERT IGNORE INTO schema_migrations (migration, checksum) VALUES ('$fname', '$chk')"
            applied_total=$((applied_total + 1))
        else
            echo "  [FAIL]  $fname Ã¢â‚¬â€ see error above. Aborting $db."
            break
        fi
    done
done

echo ""
echo "DONE. Applied $applied_total migration(s) total."
