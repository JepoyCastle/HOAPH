#!/bin/bash
# Regenerate /opt/hoaph-saas/provisioning/schema.sql from the demo DB.
# Includes: structure of every table + seed data for the settings table only.
# Demo data (users, properties, payments, audit_log, event_log, etc.) excluded.
set -eu

DEMO_DB="hoaph_demo_db"
SCHEMA="/opt/hoaph-saas/provisioning/schema.sql"
BACKUP="/opt/hoaph-saas/provisioning/backups/schema_$(date +%Y%m%d_%H%M%S).sql"

# Backup current schema
cp "$SCHEMA" "$BACKUP"
echo "Backed up to $BACKUP"

# Tables we want seed data for in new tenants (structure-only for all others).
SEED_TABLES="settings"

# Dump structure (no data) for all tables.
mysqldump -uroot --no-data --single-transaction --set-gtid-purged=OFF \
    --skip-comments \
    "$DEMO_DB" > "$SCHEMA"

# Append INSERT rows for seed tables only.
# Use --complete-insert so column order is explicit and safe.
mysqldump -uroot --no-create-info --skip-triggers \
    --complete-insert --single-transaction --set-gtid-purged=OFF \
    --skip-comments \
    "$DEMO_DB" $SEED_TABLES >> "$SCHEMA"

echo "schema.sql regenerated: $(wc -l < "$SCHEMA") lines"
echo "Tables with seed data: $SEED_TABLES"

# Quick sanity check: event_log + audit chain columns must be present
grep -q "CREATE TABLE.*event_log" "$SCHEMA" && echo "OK: event_log present" || echo "ERROR: event_log missing"
grep -q "prev_hash" "$SCHEMA" && echo "OK: prev_hash present" || echo "ERROR: prev_hash missing"
grep -q "mod_event_bus_enabled" "$SCHEMA" && echo "OK: mod_event_bus_enabled seed present" || echo "WARN: mod_event_bus_enabled not found in seed"
grep -q "mod_audit_chain_enabled" "$SCHEMA" && echo "OK: mod_audit_chain_enabled seed present" || echo "WARN: mod_audit_chain_enabled not found in seed"
