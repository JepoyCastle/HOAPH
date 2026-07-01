echo === schema_migrations columns ===
mysql hoaph_demo_db -e "DESCRIBE schema_migrations" 2>&1
echo === recent rows ===
mysql hoaph_demo_db -e "SELECT * FROM schema_migrations ORDER BY 1 DESC LIMIT 10" 2>&1
echo === migrations dir on VPS ===
ls /var/www/hoaph-app/migrations/ | grep ^03 | sort