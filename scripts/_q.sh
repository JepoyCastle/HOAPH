echo === demo saas_plan ===
mysql hoaph_demo_db -e "SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('saas_plan','plan','subscription_plan')"
echo === all tenant DBs ===
mysql -e "SHOW DATABASES LIKE 'hoaph%'"